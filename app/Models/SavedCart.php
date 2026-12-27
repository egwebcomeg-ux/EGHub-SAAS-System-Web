<?php

namespace App\Models;

use App\Models\Concerns\TenantModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The cart a remembered guest left on the menu (App\Services\Marketing\SavedCarts). Open while order_id is null; a
 * row with an order is the record of a cart that came back after its reminder.
 */
class SavedCart extends TenantModel
{
    protected function casts(): array
    {
        return ['lines' => 'array', 'reminded_at' => 'datetime'];
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }
}
