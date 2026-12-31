<?php

namespace App\Models;

use App\Models\Concerns\TenantModel;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** A prize on the restaurant's game (App\Services\Marketing\Games): its chance, its stars and how many are left. */
class GamePrize extends TenantModel
{
    /** percent / amount off the next order, one piece of a menu item for free, or nothing ("better luck next time"). */
    public const KINDS = ['percent', 'amount', 'item', 'none'];

    protected function casts(): array
    {
        return [
            'value' => 'float', 'min_order' => 'float', 'weight' => 'integer', 'min_stars' => 'integer',
            'stock' => 'integer', 'won' => 'integer', 'is_active' => 'boolean', 'shop_only' => 'boolean',
        ];
    }

    public function menuItem(): BelongsTo
    {
        return $this->belongsTo(MenuItem::class);
    }

    /** The codes of the shop's own website this prize hands out. */
    public function codes(): HasMany
    {
        return $this->hasMany(GameCode::class);
    }

    /** On, and something is still left of it. */
    public function scopeAvailable(Builder $query): void
    {
        $query->where('is_active', true)->where(fn ($q) => $q->whereNull('stock')->orWhereColumn('won', '<', 'stock'));
    }

    public function isWin(): bool
    {
        return $this->kind !== 'none';
    }

    public function displayLabel(): string
    {
        return tr($this->label, $this->label_en);
    }

    public function left(): ?int
    {
        return $this->stock === null ? null : max(0, $this->stock - $this->won);
    }
}
