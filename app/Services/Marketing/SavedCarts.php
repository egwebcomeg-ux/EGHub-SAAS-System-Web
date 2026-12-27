<?php

namespace App\Services\Marketing;

use App\Models\Customer;
use App\Models\MenuItem;
use App\Models\Order;
use App\Models\SavedCart;

/**
 * Carts left on the menu. The menu page of a guest this phone remembers (the card cookie: they ordered from it before
 * or signed in) sends its cart here whenever it changes; a guest the phone does not know is never recorded. The "cart"
 * automation (Automations) reminds the guest once the cart sat untouched for REMIND_AFTER_MINUTES, with a link that
 * puts the lines back. An order by the guest closes the cart: after a reminder it is kept as the order that came back,
 * otherwise the row is removed. Everything is read inside the current restaurant (tenant scope).
 */
final class SavedCarts
{
    /** A cart is reminded once it was left alone this long… */
    public const REMIND_AFTER_MINUTES = 60;

    /** …and never when it is older than this (the guest moved on). */
    public const REMIND_WITHIN_HOURS = 24;

    /** An order this long after the reminder counts as the cart coming back. */
    public const RECOVERY_HOURS = 48;

    public const MAX_LINES = 50;

    /**
     * Keeps the guest's cart as it is now; an empty cart (or one whose items all left the menu) forgets it.
     *
     * @param  list<array{item_id?: mixed, option_ids?: mixed, qty?: mixed, notes?: mixed}>  $lines
     */
    public static function keep(Customer $customer, array $lines, ?int $branchId = null): ?SavedCart
    {
        $lines = self::clean($lines);
        if ($lines === []) {
            self::forget($customer);

            return null;
        }
        $cart = self::open($customer) ?? new SavedCart(['customer_id' => $customer->id, 'token' => random_token(12)]);
        $cart->fill(['lines' => $lines, 'branch_id' => $branchId]);
        // the same cart sent again (a page reload) does not restart the wait
        $cart->timestamps = ! $cart->exists || $cart->isDirty('lines');
        $cart->save();

        return $cart;
    }

    public static function forget(Customer $customer): void
    {
        SavedCart::query()->where('customer_id', $customer->id)->whereNull('order_id')->delete();
    }

    /** The guest's cart that no order closed yet. */
    public static function open(Customer $customer): ?SavedCart
    {
        return SavedCart::query()->where('customer_id', $customer->id)->whereNull('order_id')->latest('id')->first();
    }

    /** The guest ordered: a reminded cart becomes "came back with this order", any other is simply gone. */
    public static function ordered(Order $order): void
    {
        if (! $order->customer_id) {
            return;
        }
        SavedCart::query()->where('customer_id', $order->customer_id)->whereNull('order_id')->get()
            ->each(function (SavedCart $cart) use ($order) {
                if ($cart->reminded_at !== null && $cart->reminded_at->gte(now()->subHours(self::RECOVERY_HOURS))) {
                    $cart->timestamps = false;
                    $cart->forceFill(['order_id' => $order->id])->save();
                } else {
                    $cart->delete();
                }
            });
    }

    /**
     * The lines of the reminder link, for the menu to put back (it skips what is sold out or changed).
     *
     * @return list<array{item_id:int, option_ids:list<int>, qty:int, notes:string}>|null
     */
    public static function linesOf(string $token): ?array
    {
        $cart = SavedCart::query()->where('token', $token)->whereNull('order_id')->first();

        return $cart ? array_values((array) $cart->lines) : null;
    }

    /** Carts with no order that nobody will be reminded of any more. */
    public static function prune(): int
    {
        return SavedCart::query()->withoutGlobalScopes()->whereNull('order_id')->where('updated_at', '<', now()->subDays(7))->delete();
    }

    /**
     * Only lines of items on this restaurant's menu, in the cart's own shape (also a friend's lines in a group order).
     *
     * @param  list<mixed>  $lines
     * @return list<array{item_id:int, option_ids:list<int>, qty:int, notes:string}>
     */
    public static function clean(array $lines): array
    {
        $lines = array_slice(array_values(array_filter($lines, 'is_array')), 0, self::MAX_LINES);
        $known = MenuItem::query()->whereIn('id', array_map(fn (array $l) => (int) ($l['item_id'] ?? 0), $lines))->pluck('id')->flip();
        $clean = [];
        foreach ($lines as $line) {
            $itemId = (int) ($line['item_id'] ?? 0);
            if (! $known->has($itemId)) {
                continue;
            }
            $clean[] = [
                'item_id' => $itemId,
                'option_ids' => array_slice(array_values(array_unique(array_map('intval', array_filter((array) ($line['option_ids'] ?? []), 'is_numeric')))), 0, 40),
                'qty' => min(30, max(1, (int) ($line['qty'] ?? 1))),
                'notes' => mb_substr(is_string($line['notes'] ?? null) ? $line['notes'] : '', 0, 200),
            ];
        }

        return $clean;
    }
}
