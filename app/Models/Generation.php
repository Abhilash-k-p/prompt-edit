<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Laravel\Scout\Searchable;

/**
 * @property string $id
 * @property int $user_id
 * @property string|null $pixelforge_id
 * @property string $status
 * @property string $prompt
 * @property string $size
 * @property string $quality
 * @property array $reference_images
 * @property array|null $metadata
 * @property string $estimated_cost_min
 * @property string $estimated_cost_max
 * @property string|null $provider_cost
 * @property string|null $user_charge
 * @property array|null $rates
 * @property int|null $total_tokens
 * @property string|null $image_url
 * @property \Illuminate\Support\Carbon|null $image_url_expires_at
 * @property array|null $error
 * @property \Illuminate\Support\Carbon|null $completed_at
 * @property \Illuminate\Support\Carbon|null $settled_at
 */
class Generation extends Model
{
    use HasFactory, HasUuids, Searchable;

    public const STATUS_QUEUED = 'queued';
    public const STATUS_PROCESSING = 'processing';
    public const STATUS_SUCCEEDED = 'succeeded';
    public const STATUS_FAILED = 'failed';

    public const SIZES = ['1024x1024', '1536x1024', '1024x1536'];
    public const QUALITIES = ['low', 'medium', 'high'];
    public const MAX_REFERENCE_IMAGES = 4;
    public const MAX_PROMPT_LENGTH = 4000;

    /**
     * Monotonic rank used to reject out-of-order / backward webhook transitions.
     */
    public const STATUS_RANK = [
        self::STATUS_QUEUED => 0,
        self::STATUS_PROCESSING => 1,
        self::STATUS_FAILED => 2,
        self::STATUS_SUCCEEDED => 2,
    ];

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'reference_images' => 'array',
            'metadata' => 'array',
            'rates' => 'array',
            'error' => 'array',
            'estimated_cost_min' => 'decimal:9',
            'estimated_cost_max' => 'decimal:9',
            'provider_cost' => 'decimal:9',
            'user_charge' => 'decimal:9',
            'image_url_expires_at' => 'datetime',
            'queued_at' => 'datetime',
            'started_at' => 'datetime',
            'completed_at' => 'datetime',
            'settled_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function transactions(): HasMany
    {
        return $this->hasMany(CreditTransaction::class);
    }

    public function isTerminal(): bool
    {
        return in_array($this->status, [self::STATUS_SUCCEEDED, self::STATUS_FAILED], true);
    }

    public function isSettled(): bool
    {
        return $this->settled_at !== null;
    }

    public function imageExpired(): bool
    {
        return $this->image_url_expires_at !== null && $this->image_url_expires_at->isPast();
    }

    /**
     * Fields indexed in Typesense for history search. Search is non-critical: it never touches the
     * money path, and History degrades to Postgres filtering if the index is unavailable.
     *
     * @return array<string, mixed>
     */
    public function toSearchableArray(): array
    {
        return [
            'id' => (string) $this->id,
            'user_id' => (int) $this->user_id,
            'prompt' => $this->prompt,
            'status' => $this->status,
            'created_at' => $this->created_at?->getTimestamp() ?? 0,
        ];
    }
}
