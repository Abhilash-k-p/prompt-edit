<?php

namespace App\Http\Controllers;

use App\Models\Generation;
use App\Services\Pixelforge\PixelforgeClient;
use App\Support\Money;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Operator report: credit spend (what users were charged), provider cost (what Pixelforge charged
 * us) and profit, broken down by UTC day and user.
 *
 * Correctness: only succeeded generations are billed; failed ones are free. Days are grouped by the
 * UTC completion day (completed_at is stored in UTC), matching how Pixelforge bills on GET /v1/usage.
 * Provider cost is summed exactly (bcmath), so the daily totals reconcile against /v1/usage, which
 * sums the day's tokens then multiplies.
 */
class AdminReportController extends Controller
{
    public function index(Request $request, PixelforgeClient $client): Response
    {
        abort_unless($request->user()->is_admin, 403);

        $end = $request->date('end_date') ?? now();
        $start = $request->date('start_date') ?? $end->copy()->subDays(13);
        $startDate = $start->toDateString();
        $endDate = $end->toDateString();

        $generations = Generation::query()
            ->with('user:id,name,email')
            ->where('status', Generation::STATUS_SUCCEEDED)
            ->whereNotNull('completed_at')
            ->whereBetween('completed_at', [$start->copy()->startOfDay(), $end->copy()->endOfDay()])
            ->get();

        [$rows, $daily, $totals] = $this->aggregate($generations);

        return Inertia::render('AdminReport', [
            'startDate' => $startDate,
            'endDate' => $endDate,
            'rows' => $rows,
            'daily' => $this->reconcile($daily, $client, $startDate, $endDate),
            'totals' => $totals,
        ]);
    }

    /**
     * Aggregate per (day, user), per day, and overall — all in bcmath for exactness.
     *
     * @param  Collection<int, Generation>  $generations
     * @return array{0: array<int, array<string, mixed>>, 1: array<string, array<string, string>>, 2: array<string, string>}
     */
    private function aggregate($generations): array
    {
        $rows = [];
        $daily = [];
        $totalSpend = Money::zero();
        $totalCost = Money::zero();

        foreach ($generations as $gen) {
            $date = $gen->completed_at->utc()->toDateString();
            $key = $date.'|'.$gen->user_id;

            $rows[$key] ??= [
                'date' => $date,
                'user_id' => $gen->user_id,
                'user_name' => $gen->user?->name ?? 'Unknown',
                'user_email' => $gen->user?->email ?? '',
                'generations' => 0,
                'spend' => Money::zero(),
                'cost' => Money::zero(),
                'profit' => Money::zero(),
            ];

            $rows[$key]['generations']++;
            $rows[$key]['spend'] = Money::add($rows[$key]['spend'], (string) $gen->user_charge);
            $rows[$key]['cost'] = Money::add($rows[$key]['cost'], (string) $gen->provider_cost);
            $rows[$key]['profit'] = Money::sub($rows[$key]['spend'], $rows[$key]['cost']);

            $daily[$date] ??= ['date' => $date, 'generations' => 0, 'spend' => Money::zero(), 'cost' => Money::zero()];
            $daily[$date]['generations']++;
            $daily[$date]['spend'] = Money::add($daily[$date]['spend'], (string) $gen->user_charge);
            $daily[$date]['cost'] = Money::add($daily[$date]['cost'], (string) $gen->provider_cost);

            $totalSpend = Money::add($totalSpend, (string) $gen->user_charge);
            $totalCost = Money::add($totalCost, (string) $gen->provider_cost);
        }

        // Sort rows newest day first, then by spend desc.
        $rowList = array_values($rows);
        usort($rowList, fn ($a, $b) => [$b['date'], Money::compare($b['spend'], $a['spend'])] <=> [$a['date'], 0]);

        return [
            $rowList,
            $daily,
            [
                'spend' => $totalSpend,
                'cost' => $totalCost,
                'profit' => Money::sub($totalSpend, $totalCost),
                'generations' => $generations->count(),
            ],
        ];
    }

    /**
     * Attach Pixelforge's own reported cost per day (GET /v1/usage) so the operator can confirm our
     * provider-cost figures match Pixelforge's records to the cent.
     *
     * @param  array<string, array<string, string>>  $daily
     * @return array<int, array<string, mixed>>
     */
    private function reconcile(array $daily, PixelforgeClient $client, string $start, string $end): array
    {
        $providerByDate = [];
        $usageAvailable = false;

        try {
            $usage = $client->usage($start, $end);
            $usageAvailable = true;
            foreach ($usage['data'] ?? [] as $day) {
                $providerByDate[$day['date']] = (string) $day['cost_usd'];
            }
        } catch (\Throwable) {
            // Usage endpoint unavailable (e.g. no API key configured) — show our figures only.
        }

        $out = [];
        foreach ($daily as $date => $d) {
            $pixelforgeCost = $providerByDate[$date] ?? null;
            $out[] = [
                'date' => $date,
                'generations' => $d['generations'],
                'spend' => $d['spend'],
                'cost' => $d['cost'],
                'profit' => Money::sub($d['spend'], $d['cost']),
                'pixelforge_cost' => $pixelforgeCost,
                'matches' => $usageAvailable && $pixelforgeCost !== null
                    ? Money::compare($d['cost'], $pixelforgeCost) === 0
                    : null,
            ];
        }

        usort($out, fn ($a, $b) => strcmp($b['date'], $a['date']));

        return $out;
    }
}
