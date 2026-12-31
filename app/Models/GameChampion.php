<?php

namespace App\Models;

use App\Models\Concerns\TenantModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The guest with the highest score of a day, a week or a month (period, period_key) on the restaurant's game, and
 * what they won for it (Games::crown).
 */
class GameChampion extends TenantModel
{
    protected function casts(): array
    {
        return ['score' => 'integer'];
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function coupon(): BelongsTo
    {
        return $this->belongsTo(Coupon::class);
    }
}
