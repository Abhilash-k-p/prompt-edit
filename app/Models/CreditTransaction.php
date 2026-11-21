<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property int $user_id
 * @property string|null $generation_id
 * @property string $type
 * @property string $amount
 * @property string $balance_after
 * @property string|null $description
 */
class CreditTransaction extends Model
{
    use HasFactory;

    public const TYPE_GRANT = 'grant';

    public const TYPE_PURCHASE = 'purchase';

    public const TYPE_HOLD = 'hold';

    public const TYPE_RELEASE = 'release';

    public const TYPE_SETTLE = 'settle';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:9',
            'balance_after' => 'decimal:9',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function generation(): BelongsTo
    {
        return $this->belongsTo(Generation::class);
    }
}
