<?php

namespace App\Services\Orders;

use App\Models\Branch;
use App\Support\OpeningHours;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * The last time of the day a branch takes online orders (branches.last_order_at, "00:30"). From that time until the
 * branch opens again (the start of its working hours) takeaway and delivery from the menu link are closed, like
 * busy mode; orders from a table QR, the POS and the call center go on. Without a last-order time, or with working
 * hours that cannot be read (no opening time to reopen at), nothing is closed.
 */
final class LastOrder
{
    /** Closed for online orders at $at (now when null)? */
    public static function closed(Branch $branch, ?CarbonInterface $at = null): bool
    {
        $span = self::span($branch);
        if ($span === null) {
            return false;
        }
        [$last, $open] = $span;
        $now = local_at($at)->format('H:i');

        return $last < $open ? $now >= $last && $now < $open : $now >= $last || $now < $open;
    }

    /** When online orders come in again (the next opening time), while closed. */
    public static function reopensAt(Branch $branch, ?CarbonInterface $at = null): ?Carbon
    {
        return self::closed($branch, $at) ? self::next(self::span($branch)[1], $at) : null;
    }

    /** @return array{until:string, until_iso:string, last:string}|null for the public menu */
    public static function state(Branch $branch): ?array
    {
        $reopens = self::reopensAt($branch);
        if ($reopens === null) {
            return null;
        }

        return ['until' => local_time($reopens, 'h:i A'), 'until_iso' => $reopens->toIso8601String(), 'last' => self::lastLabel($branch)];
    }

    /** What the guest reads when sending while closed: the last-order time and when orders open again. */
    public static function message(Branch $branch): string
    {
        $reopens = self::reopensAt($branch);

        return __('Online orders are closed now: the last order is at :last. They open again at :time.', [
            'last' => self::lastLabel($branch), 'time' => $reopens ? local_time($reopens, 'h:i A') : '—',
        ]);
    }

    /** "12:30 ص" */
    private static function lastLabel(Branch $branch): string
    {
        return local_time(Carbon::parse((string) $branch->last_order_at, local_timezone()), 'h:i A');
    }

    /**
     * The next moment any of these branches closes or opens for online orders, for how long a cached menu may live.
     *
     * @param  Collection<int, Branch>  $branches
     */
    public static function nextChange(Collection $branches, ?CarbonInterface $at = null): ?Carbon
    {
        return $branches->map(fn (Branch $b) => self::span($b))->filter()
            ->flatMap(fn (array $span) => [self::next($span[0], $at), self::next($span[1], $at)])
            ->sort()->first();
    }

    /** ["00:30", "12:00"]: the last-order time and the opening time, or null when there is nothing to close. */
    private static function span(Branch $branch): ?array
    {
        $last = (string) $branch->last_order_at;
        $window = OpeningHours::window($branch->working_hours);
        if (! preg_match('/^\d{2}:\d{2}$/', $last) || $window === null || $last === $window[0]) {
            return null;
        }

        return [$last, $window[0]];
    }

    /** The next time the wall clock shows $time ("12:00") after $at, as a UTC instant. */
    private static function next(string $time, ?CarbonInterface $at = null): Carbon
    {
        $from = local_at($at);
        [$h, $m] = array_map('intval', explode(':', $time));
        $next = $from->copy()->setTime($h, $m);
        if ($next->lessThanOrEqualTo($from)) {
            $next->addDay();
        }

        return $next->utc();
    }
}
