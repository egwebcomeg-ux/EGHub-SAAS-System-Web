<?php

namespace App\Services\Crm;

use App\Models\Prospect;
use App\Models\Tenant;
use App\Services\Entitlements;
use App\Services\Notify\TeamTelegram;
use App\Services\WhatsApp\PlatformSending;
use Illuminate\Support\Facades\DB;

/**
 * The morning's sales pulse on Telegram (eghub:sales-pulse, 09:00): what yesterday brought (places from the map,
 * sign-ups), where the restaurants stand by plan, and the few people worth a call today: who signed up in the last
 * days and has no item on the menu yet, and who is on the free plan and takes orders. Counts only, read across
 * restaurants the way the admin's own lists do; nothing of a restaurant's guests is in it.
 */
final class DailyPulse
{
    /** People named in one list. */
    private const NAMED = 5;

    public function send(): bool
    {
        return TeamTelegram::send($this->text(), [TeamTelegram::say('Open the admin') => platform_url('admin', '/tenants')]);
    }

    public function text(): string
    {
        $say = TeamTelegram::say(...);
        $yesterday = [local_day_start(local_at()->subDay()->toDateString()), local_day_start(local_at()->toDateString())];
        $signedUp = Tenant::query()->whereBetween('created_at', $yesterday)->orderBy('created_at')->pluck('name');
        $paid = Tenant::query()->whereHas('subscription', fn ($s) => $s->where('status', 'active')->whereHas('plan', fn ($p) => $p->where('code', '!=', Entitlements::FALLBACK_PLAN)))->count();
        $auto = PlaceAutoImport::status();

        $lines = [
            $say('EgHub pulse, :day', ['day' => local_at()->subDay()->toDateString()]),
            '',
            $say('New places from the map: :new (all: :all)', ['new' => number_format(Prospect::query()->whereBetween('created_at', $yesterday)->count()), 'all' => number_format(Prospect::query()->count())]),
            $auto['on'] ? $say('Daily import: :done of :areas areas', ['done' => $auto['done'], 'areas' => $auto['areas']]).($auto['area'] ? ' · '.$auto['area'] : '') : null,
            $say('Sign-ups yesterday: :n', ['n' => $signedUp->count()]).($signedUp->isNotEmpty() ? ' ('.$signedUp->take(self::NAMED)->implode('، ').')' : ''),
            $say('Restaurants: :all, paying: :paid', ['all' => Tenant::query()->count(), 'paid' => $paid]),
        ];
        $waiting = PlatformSending::unanswered();
        if ($waiting > 0) {
            $lines[] = $say('Conversations with no answer: :n', ['n' => $waiting]);
        }
        foreach ([$say('Signed up and no menu yet') => $this->noMenuYet(), $say('On the free plan and taking orders') => $this->freeAndBusy()] as $title => $rows) {
            if ($rows !== []) {
                $lines[] = '';
                $lines[] = $title.':';
                array_push($lines, ...$rows);
            }
        }

        return implode("\n", array_filter($lines, fn ($line) => $line !== null));
    }

    /**
     * Signed up in the last two weeks, more than a day ago, and the menu is still empty.
     *
     * @return list<string>
     */
    private function noMenuYet(): array
    {
        return $this->named(Tenant::query()->whereBetween('created_at', [now()->subDays(14), now()->subDay()])
            ->whereNotExists(fn ($items) => $items->from('menu_items')->whereColumn('menu_items.tenant_id', 'tenants.id'))
            ->orderByDesc('created_at')->limit(self::NAMED)->get());
    }

    /**
     * On the free plan with orders in the last seven days, the busiest first.
     *
     * @return list<string>
     */
    private function freeAndBusy(): array
    {
        $orders = DB::table('orders')->selectRaw('count(*)')->whereColumn('orders.tenant_id', 'tenants.id')->where('orders.created_at', '>=', now()->subDays(7));

        return $this->named(Tenant::query()->select('tenants.*')->selectSub($orders, 'week_orders')
            ->whereHas('subscription.plan', fn ($p) => $p->where('code', Entitlements::FALLBACK_PLAN))
            ->whereExists(fn ($o) => $o->from('orders')->whereColumn('orders.tenant_id', 'tenants.id')->where('orders.created_at', '>=', now()->subDays(7)))
            ->orderByDesc('week_orders')->limit(self::NAMED)->get(), true);
    }

    /**
     * "the place · its owner's mobile" for each, the owner being the restaurant's first account.
     *
     * @param  iterable<Tenant>  $tenants
     * @return list<string>
     */
    private function named(iterable $tenants, bool $withOrders = false): array
    {
        $rows = [];
        foreach ($tenants as $tenant) {
            $phone = (string) DB::table('users')->where('tenant_id', $tenant->id)->orderBy('id')->value('phone');
            $rows[] = '• '.$tenant->name.($phone !== '' ? ' · '.$phone : '')
                .($withOrders ? ' · '.TeamTelegram::say(':n orders this week', ['n' => (int) $tenant->week_orders]) : '');
        }

        return $rows;
    }
}
