<?php

namespace App\Models;

use App\Models\Concerns\TenantModel;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A discount code of the shop's own website, handed out once by the game with its prize (Games::voucher). */
class GameCode extends TenantModel
{
    protected function casts(): array
    {
        return ['given_at' => 'datetime'];
    }

    public function prize(): BelongsTo
    {
        return $this->belongsTo(GamePrize::class, 'game_prize_id');
    }

    public function coupon(): BelongsTo
    {
        return $this->belongsTo(Coupon::class);
    }

    /** Not given to anybody yet. */
    public function scopeLeft(Builder $query): void
    {
        $query->whereNull('given_at');
    }
}
