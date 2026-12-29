<?php

namespace App\Models;

use App\Models\Concerns\TenantModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One round a guest played on the restaurant's game (App\Services\Marketing\Games). */
class GamePlay extends TenantModel
{
    protected function casts(): array
    {
        return ['score' => 'integer', 'stars' => 'integer', 'finished_at' => 'datetime'];
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function prize(): BelongsTo
    {
        return $this->belongsTo(GamePrize::class, 'game_prize_id');
    }

    public function coupon(): BelongsTo
    {
        return $this->belongsTo(Coupon::class);
    }

    /** "Mona A." — what the week's board shows of a guest. */
    public function publicName(): string
    {
        $parts = preg_split('/\s+/u', trim($this->name)) ?: [];
        $first = (string) ($parts[0] ?? '');
        $second = isset($parts[1]) ? ' '.mb_substr($parts[1], 0, 1).'.' : '';

        return mb_substr($first, 0, 14).$second;
    }
}
