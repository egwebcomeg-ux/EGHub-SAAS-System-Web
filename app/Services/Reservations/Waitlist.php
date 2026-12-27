<?php

namespace App\Services\Reservations;

use App\Models\Branch;
use App\Models\Customer;
use App\Models\User;
use App\Models\WaitlistEntry;
use App\Services\Customers\Visits;
use App\Services\Entitlements;
use App\Services\Settings;
use Illuminate\Database\Eloquent\Builder;

/**
 * The waiting list at the door (plan feature reservations, setting waitlist_enabled). A party puts its name down from
 * the QR at the entrance (or staff add it), follows its place in line on its own page, and that page rings when staff
 * call it. Seating a party whose mobile is a known guest counts their visit (Visits). A party nobody closed stops
 * counting after STALE_HOURS, so yesterday's list never holds up today's. Always inside the current restaurant.
 */
final class Waitlist
{
    public const STALE_HOURS = 6;

    public static function enabled(): bool
    {
        return Entitlements::current()->allows('reservations') && Settings::get('waitlist_enabled') === '1';
    }

    /**
     * Parties still at the door of a branch, first come first.
     *
     * @return Builder<WaitlistEntry>
     */
    public static function open(int $branchId): Builder
    {
        return WaitlistEntry::query()->where('branch_id', $branchId)->whereIn('status', WaitlistEntry::OPEN)
            ->where('created_at', '>=', now()->subHours(self::STALE_HOURS))->orderBy('id');
    }

    /**
     * Puts a party on the list. A mobile already waiting at this branch keeps its place (the same entry comes back).
     *
     * @param  array{name: string, phone: string, party_size: int}  $data  phone already normalized
     */
    public static function join(array $data, Branch $branch, ?User $by = null): WaitlistEntry
    {
        $waiting = self::open($branch->id)->where('phone', $data['phone'])->first();

        return $waiting ?? WaitlistEntry::query()->create([
            'branch_id' => $branch->id, 'token' => random_token(12), 'name' => mb_substr(trim($data['name']), 0, 100),
            'phone' => $data['phone'], 'party_size' => max(1, min(100, (int) $data['party_size'])), 'created_by' => $by?->id,
        ]);
    }

    /** How many parties are ahead of this one in line. */
    public static function ahead(WaitlistEntry $entry): int
    {
        return $entry->isOpen() ? self::open($entry->branch_id)->where('id', '<', $entry->id)->count() : 0;
    }

    /** Staff call the party: its page rings. */
    public static function call(WaitlistEntry $entry): void
    {
        if ($entry->isOpen()) {
            $entry->update(['status' => 'called', 'called_at' => now()]);
        }
    }

    /** The party sat down: a known guest's visit is counted. */
    public static function seat(WaitlistEntry $entry): void
    {
        if (! $entry->isOpen()) {
            return;
        }
        $entry->update(['status' => 'seated', 'closed_at' => now()]);
        Visits::record(Customer::findByAnyPhone($entry->phone)?->id);
    }

    /** The party gave up or did not show (the guest's own button, or staff). */
    public static function leave(WaitlistEntry $entry): void
    {
        if ($entry->isOpen()) {
            $entry->update(['status' => 'left', 'closed_at' => now()]);
        }
    }

    /** A party nobody closed and too old to count reads as gone. */
    public static function status(WaitlistEntry $entry): string
    {
        return $entry->isOpen() && $entry->created_at->lt(now()->subHours(self::STALE_HOURS)) ? 'left' : $entry->status;
    }

    /**
     * What the party's page shows and polls.
     *
     * @return array{status: string, ahead: int, headline: string, hint: string}
     */
    public static function state(WaitlistEntry $entry): array
    {
        $status = self::status($entry);
        $ahead = $status === 'waiting' ? self::ahead($entry) : 0;

        return [
            'status' => $status,
            'ahead' => $ahead,
            'headline' => match ($status) {
                'called' => __('Your table is ready!'),
                'seated' => __('Enjoy your meal!'),
                'left' => __('You are no longer on the list.'),
                default => $ahead === 0 ? __('You are next!') : __(':count ahead of you', ['count' => $ahead]),
            },
            'hint' => match ($status) {
                'called' => __('Come to the entrance and tell them your name.'),
                'waiting' => __('Stay close. This page rings when your table is ready.'),
                default => '',
            },
        ];
    }
}
