<?php

namespace App\Services\Customers;

use App\Models\Customer;
use App\Models\LoyaltyTransaction;
use App\Models\Order;
use Illuminate\Support\Facades\DB;

/**
 * One definition of a guest's visit for every way it is recorded. Every counted order is a visit: a guest who buys
 * three times in a day came three times. What staff record by hand (a stamp at the counter, a use of a prepaid
 * package, a reward taken, a reservation seated) says the guest came that day, once: it adds a visit only on a day
 * with none yet, and the first order of that day is that same visit. So a day counts as many visits as its counted
 * orders, and one when there were none but the guest was recorded by hand. customers.visit_counted_on remembers the
 * last day counted; every record moves last_visit_at to now.
 */
class Visits
{
    /**
     * The guest came now. With `$order` (a counted order) its total is added to what they spent and it is a visit of
     * its own; without one, the record is by hand.
     */
    public static function record(?int $customerId, ?Order $order = null): void
    {
        if (! $customerId) {
            return;
        }
        DB::transaction(function () use ($customerId, $order) {
            $customer = Customer::query()->lockForUpdate()->find($customerId);
            if (! $customer) {
                return;
            }
            $today = local_today();
            $countedToday = $customer->visit_counted_on === $today;
            // an order after a record by hand with no order yet today: the same coming, already counted
            $adds = $order === null ? ! $countedToday : ! $countedToday || self::ordersCountedOn($customer->id, $today, $order->id) > 0;
            $customer->forceFill([
                'last_visit_at' => now(),
                'visits_count' => $customer->visits_count + ($adds ? 1 : 0),
                'visit_counted_on' => $today,
                'total_spent' => round($customer->total_spent + max(0.0, (float) $order?->total), 2),
            ])->save();
        });
    }

    /** How many of the guest's orders were counted on that day of the restaurant, leaving `$exceptOrderId` out. */
    private static function ordersCountedOn(int $customerId, string $day, int $exceptOrderId): int
    {
        return Order::query()->where('customer_id', $customerId)->whereKeyNot($exceptOrderId)
            ->whereBetween('loyalty_applied_at', [local_day_start($day), local_day_end($day)])->count();
    }

    /**
     * A counted order was cancelled or refunded in full: its total leaves what the guest spent and its visit leaves
     * the count, unless it was the day's only order and staff recorded the guest by hand that day (a stamp or a reward
     * given at the counter): the guest came anyway.
     */
    public static function orderReversed(Order $order, ?\DateTimeInterface $countedAt): void
    {
        if (! $order->customer_id) {
            return;
        }
        DB::transaction(function () use ($order, $countedAt) {
            $customer = Customer::query()->lockForUpdate()->find($order->customer_id);
            if (! $customer) {
                return;
            }
            $day = local_today($countedAt);
            $range = [local_day_start($day), local_day_end($day)];
            $otherOrders = self::ordersCountedOn($customer->id, $day, $order->id);
            $cameAnyway = $otherOrders === 0 && ($customer->visit_counted_on !== $day
                || LoyaltyTransaction::query()->whereNull('order_id')->whereNotNull('user_id')->whereBetween('created_at', $range)
                    ->whereHas('card', fn ($q) => $q->where('customer_id', $customer->id))->exists());
            $customer->forceFill([
                'total_spent' => round(max(0.0, $customer->total_spent - (float) $order->total + (float) $order->refunded_amount), 2),
            ] + ($cameAnyway ? [] : ['visits_count' => max(0, $customer->visits_count - 1)] + ($otherOrders === 0 ? ['visit_counted_on' => null] : [])))->save();
        });
    }

    /** Part of a counted order was refunded: that money leaves what the guest spent. */
    public static function spentLess(?int $customerId, float $amount): void
    {
        if ($customerId && $amount > 0) {
            Customer::query()->whereKey($customerId)->update(['total_spent' => DB::raw('CASE WHEN total_spent > '.round($amount, 2).' THEN total_spent - '.round($amount, 2).' ELSE 0 END')]);
        }
    }
}
