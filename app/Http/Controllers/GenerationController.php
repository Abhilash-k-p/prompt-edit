<?php

namespace App\Http\Controllers;

use App\Actions\SettleGeneration;
use App\Http\Requests\StoreGenerationRequest;
use App\Http\Resources\GenerationResource;
use App\Jobs\SubmitGenerationJob;
use App\Models\Generation;
use App\Models\User;
use App\Services\CreditLedger;
use App\Services\Pixelforge\PixelforgeClient;
use App\Services\Pixelforge\PixelforgeException;
use App\Services\Pixelforge\Pricing;
use App\Support\Money;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class GenerationController extends Controller
{
    public function __construct(private readonly Pricing $pricing) {}

    /** The "generate" page: form + instant client-side estimate from the pricing tables. */
    public function create(Request $request): Response
    {
        return Inertia::render('Generate', [
            'pricing' => $this->pricing->tables(),
            'markup' => (string) config('pixelforge.markup', '0.25'),
            'sizes' => Generation::SIZES,
            'qualities' => Generation::QUALITIES,
            'maxReferenceImages' => Generation::MAX_REFERENCE_IMAGES,
            'maxPromptLength' => Generation::MAX_PROMPT_LENGTH,
            'balance' => (string) $request->user()->credit_balance,
            'recent' => GenerationResource::collection(
                $request->user()->generations()->latest()->limit(5)->get()
            ),
        ]);
    }

    public function store(StoreGenerationRequest $request, CreditLedger $ledger): RedirectResponse
    {
        $user = $request->user();
        $data = $request->validated();
        $referenceImages = $request->referenceImages();

        // Server is authoritative on price — never trust anything the client computed.
        $estimate = $this->pricing->estimate(
            (string) $data['prompt'],
            (string) $data['size'],
            (string) $data['quality'],
            count($referenceImages),
        );

        $generation = DB::transaction(function () use ($user, $data, $referenceImages, $estimate, $ledger) {
            // Lock the user row before checking affordability so two concurrent submits can't both
            // pass the check against the same balance and overspend. The later hold() re-locks the
            // same row within this transaction, which is fine.
            $locked = User::whereKey($user->getKey())->lockForUpdate()->firstOrFail();

            // Affordability gate: hold the conservative (max) estimate so a user can never overspend.
            if (! Money::gte((string) $locked->credit_balance, $estimate['max'])) {
                throw ValidationException::withMessages([
                    'prompt' => 'Not enough credits for this generation. Estimated up to '
                        .Money::format($estimate['max']).'. Buy more credits to continue.',
                ]);
            }

            $id = (string) Str::orderedUuid();

            $generation = Generation::create([
                'id' => $id,
                'idempotency_key' => $id,
                'user_id' => $user->id,
                'status' => Generation::STATUS_QUEUED,
                'prompt' => $data['prompt'],
                'size' => $data['size'],
                'quality' => $data['quality'],
                'reference_images' => $referenceImages,
                'metadata' => [],
                'estimated_cost_min' => $estimate['min'],
                'estimated_cost_max' => $estimate['max'],
                'queued_at' => now(),
            ]);

            $ledger->hold($user, $generation, $estimate['max']);

            return $generation;
        });

        SubmitGenerationJob::dispatch($generation->id);

        return back()
            ->with('status', 'Generation queued.')
            ->with('generationId', $generation->id);
    }

    /** Lightweight JSON status for the frontend to poll while a generation is in flight. */
    public function status(Request $request, Generation $generation): GenerationResource
    {
        abort_unless($generation->user_id === $request->user()->id, 403);

        return GenerationResource::make($generation);
    }

    /**
     * Manually reconcile one generation by polling Pixelforge. Useful when a webhook was missed
     * (e.g. the webhook URL was configured after the generation started). Owner-scoped + throttled;
     * settling is idempotent, so this is safe to click repeatedly.
     */
    public function refresh(
        Request $request,
        Generation $generation,
        PixelforgeClient $client,
        SettleGeneration $settle,
    ): RedirectResponse {
        abort_unless($generation->user_id === $request->user()->id, 403);

        if (! $generation->isTerminal()) {
            if ($generation->pixelforge_id !== null) {
                // Ask Pixelforge for the current state and settle from it.
                try {
                    $settle->applyFromPayload($generation, $client->getGeneration($generation->pixelforge_id));
                } catch (PixelforgeException $e) {
                    report($e);
                }
            } else {
                // Submit never produced an id — try again (the sync queue runs it inline).
                SubmitGenerationJob::dispatch($generation->id);
            }
        }

        return back();
    }

    /** History page with live status, cost and image. Searchable via Typesense (Postgres fallback). */
    public function index(Request $request): Response
    {
        $search = trim((string) $request->query('search', ''));

        $generations = $search !== ''
            ? $this->search($request, $search)
            : $request->user()->generations()->latest()->limit(100)->get();

        return Inertia::render('History', [
            'generations' => GenerationResource::collection($generations),
            'balance' => (string) $request->user()->credit_balance,
            'search' => $search,
        ]);
    }

    /**
     * Search this user's generations. Prefer Typesense; if it's unavailable, fall back to a
     * Postgres prompt filter so History keeps working either way.
     *
     * @return Collection<int, Generation>
     */
    private function search(Request $request, string $term)
    {
        try {
            return Generation::search($term)
                ->where('user_id', $request->user()->id)
                ->take(100)
                ->get();
        } catch (\Throwable $e) {
            report($e);

            return $request->user()->generations()
                ->where('prompt', 'ilike', '%'.$term.'%')
                ->latest()
                ->limit(100)
                ->get();
        }
    }
}
