<?php

namespace App\Models;

use App\Models\Concerns\TenantModel;
use App\Services\Entitlements;
use App\Services\Settings;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A group order on the menu: a guest shares its link, friends send their lines to it, and the guest who started it
 * takes them into their own cart and sends one order (Menu\GroupOrderController). Open for OPEN_HOURS.
 */
class GroupOrder extends TenantModel
{
    public const OPEN_HOURS = 6;

    public const MAX_MEMBERS = 30;

    protected $hidden = ['host_key'];

    protected function casts(): array
    {
        return ['closed_at' => 'datetime'];
    }

    public function members(): HasMany
    {
        return $this->hasMany(GroupOrderMember::class);
    }

    /** Group orders exist where online ordering does, unless the restaurant turned them off. */
    public static function enabled(): bool
    {
        return Entitlements::current()->allows('online_ordering') && Settings::get('group_orders_enabled') === '1';
    }

    public function isOpen(): bool
    {
        return $this->closed_at === null && $this->created_at->gte(now()->subHours(self::OPEN_HOURS));
    }
}
