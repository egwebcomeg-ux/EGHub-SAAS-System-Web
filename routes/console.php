<?php

use App\Billing\Lifecycle;
use App\Models\CorporateBooking;
use App\Models\GroupOrder;
use App\Models\Order;
use App\Models\PlatformAdmin;
use App\Models\Tenant;
use App\Models\TenantSetting;
use App\Notifications\ScheduledTaskFailed;
use App\Notifications\WhatsAppTemplatesChanged;
use App\Services\Corporate\CorporateBookings;
use App\Services\Crm\DailyPulse;
use App\Services\Crm\PlaceAutoImport;
use App\Services\Crm\ProspectContacts;
use App\Services\Entitlements;
use App\Services\ErrorAlert;
use App\Services\Loyalty\LoyaltyService;
use App\Services\Loyalty\Packages;
use App\Services\Marketing\Automations;
use App\Services\Marketing\Campaigns;
use App\Services\Marketing\Games;
use App\Services\Marketing\SavedCarts;
use App\Services\Orders\AutoCancel;
use App\Services\Orders\OrderFlow;
use App\Services\Orders\OrderService;
use App\Services\Reports\DailyDigest;
use App\Services\Reports\WeeklyReportMailer;
use App\Services\Settings;
use App\Services\Wallet\WalletService;
use App\Services\WhatsApp\PlatformInbox;
use App\Services\WhatsApp\PlatformTemplates;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schedule;

/**
 * Runs $fn inside each restaurant's tenant context. One restaurant's failure is logged and skipped so it never stops
 * the others, and the context and per-restaurant caches are always cleared. Returns how many restaurants failed.
 *
 * @param  iterable<Tenant>  $tenants
 */
$forEachTenant = function (string $command, iterable $tenants, Closure $fn): int {
    $failed = 0;
    foreach ($tenants as $tenant) {
        try {
            tenancy()->initialize($tenant);
            $fn();
        } catch (Throwable $e) {
            $failed++;
            Log::error('scheduled tenant run failed', ['command' => $command, 'tenant' => $tenant->id, 'error' => $e->getMessage()]);
        } finally {
            if (tenancy()->initialized) {
                tenancy()->end();
            }
            Settings::flush();
            Entitlements::forgetMemo();
        }
    }

    return $failed;
};

Artisan::command('eghub:billing', function (Lifecycle $lifecycle) {
    $r = $lifecycle->run();
    $this->info("past_due: {$r['past_due']} · downgraded to free: {$r['downgraded']} · reminded: {$r['reminded']} · launch offer reminders: {$r['offer_reminded']}");
})->purpose('Daily subscription lifecycle: trial/period end → grace → suspension, reminders');

Artisan::command('eghub:auto-serve', function (OrderFlow $flow, OrderService $orders) use ($forEachTenant) {
    // only restaurants with a paid order left ready (no table, not a delivery): the rest have nothing to close
    $tenants = Tenant::query()->where('status', 'active')->whereIn('id', Order::query()->withoutGlobalScopes()->where('status', 'ready')
        ->where('payment_status', 'paid')->whereNull('dining_table_id')->where('type', '!=', 'delivery')->select('tenant_id'))->orderBy('id')->get();
    $n = 0;
    $failed = $forEachTenant('eghub:auto-serve', $tenants, function () use ($flow, $orders, &$n) {
        $n += $flow->autoServe($orders);
    });
    $this->info("closed ready orders: $n · failed restaurants: $failed");
})->purpose('Close paid orders left ready past each restaurant\'s order_auto_serve_minutes');

Artisan::command('eghub:corporate-visits', function (CorporateBookings $bookings) use ($forEachTenant) {
    $n = 0;
    $failed = $forEachTenant('eghub:corporate-visits', Tenant::query()->where('status', 'active')->whereIn('id', CorporateBooking::query()->withoutGlobalScopes()
        ->where('status', 'confirmed')->select('tenant_id'))->orderBy('id')->get(), function () use ($bookings, &$n) {
            // even when the plan no longer has the feature: what is left of the meals is the company's money
            $n += $bookings->closePast();
        });
    $this->info("closed company visits: $n · failed restaurants: $failed");
})->purpose('Close the company visits of past days: what the meals did not use goes onto the company\'s voucher');

Artisan::command('eghub:loyalty-expire', function (LoyaltyService $loyalty, Packages $packages, WalletService $wallet) use ($forEachTenant) {
    // runs per restaurant so the tenant scope and plan rights apply
    $n = $p = $c = 0;
    $failed = $forEachTenant('eghub:loyalty-expire', Tenant::query()->where('status', 'active')->orderBy('id')->get(), function () use ($loyalty, $packages, $wallet, &$n, &$p, &$c) {
        $n += $loyalty->expireStamps();
        $p += $packages->expire();
        $c += $wallet->expireCashback();
    });
    $this->info("expired cards: $n · expired packages: $p · expired cashback lines: $c · failed restaurants: $failed");
})->purpose('Clear loyalty stamps older than each program allows, close prepaid packages past their date, take back expired cashback');

Artisan::command('eghub:game-champions', function () use ($forEachTenant) {
    $n = 0;
    $failed = $forEachTenant('eghub:game-champions', Tenant::query()->where('status', 'active')->orderBy('id')->get(), function () use (&$n) {
        $n += count(Games::crown());
    });
    $this->info("champions crowned: $n · failed restaurants: $failed");
})->purpose('Play & win: give the highest score of yesterday, of last week and of last month the prize its restaurant put on each (once each)');

Artisan::command('eghub:campaigns', function (Campaigns $campaigns) {
    $this->info('campaigns started: '.$campaigns->startDue());
})->purpose('Start the WhatsApp campaigns scheduled until now');
Artisan::command('eghub:daily-digest', function (DailyDigest $digest) {
    $this->info('daily digests sent: '.$digest->run());
})->purpose('Send owners and managers yesterday\'s digest: sales, cancellations, refunds, cash, open orders, visits, low stock');

Artisan::command('eghub:weekly-report', function (WeeklyReportMailer $mailer) {
    $this->info('weekly reports sent: '.$mailer->run());
})->purpose('Email last week\'s numbers to the owners who turned the weekly report on (advanced reports)');

Artisan::command('eghub:auto-cancel', function (AutoCancel $autoCancel) use ($forEachTenant) {
    // every minute, so only the restaurants that set online_auto_cancel_minutes (0 = off, the default) are visited
    $tenantIds = TenantSetting::query()->withoutGlobalScopes()->where('key', 'online_auto_cancel_minutes')
        ->whereNotIn('value', ['', '0'])->pluck('tenant_id');
    $n = 0;
    $failed = $forEachTenant('eghub:auto-cancel', Tenant::query()->whereIn('id', $tenantIds)->where('status', 'active')->orderBy('id')->get(), function () use ($autoCancel, &$n) {
        $n += $autoCancel->run();
    });
    $this->info("auto-cancelled orders: $n · failed restaurants: $failed");
})->purpose('Cancel the online orders nobody accepted within the restaurant\'s time limit (wallet money goes back)');

// One cron line on the server runs everything: * * * * * php artisan schedule:run
// Times of day are restaurant time (app.schedule_timezone, Cairo): 03:00 stays 03:00 through daylight saving.
// withoutOverlapping(N): the lock expires after N minutes, so a run killed half-way (deploy, OOM) never blocks the
// command for the default 24 hours. Daily/weekly jobs get a lock as long as they can reasonably take.
Schedule::command('eghub:billing')->dailyAt('03:00')->withoutOverlapping(60);
Schedule::command('eghub:auto-serve')->everyFiveMinutes()->withoutOverlapping(10);
Schedule::command('eghub:corporate-visits')->dailyAt('04:00')->withoutOverlapping(60);
Schedule::command('eghub:loyalty-expire')->dailyAt('03:30')->withoutOverlapping(60);
// every night, not only on the 1st: a night missed is made up the next one (a month is crowned once)
Schedule::command('eghub:game-champions')->dailyAt('04:20')->withoutOverlapping(60);
Schedule::command('eghub:backup')->dailyAt('02:30')->withoutOverlapping(120)->runInBackground();
// per-restaurant backup zips the owners download (plans with the `backups` feature), Sunday night after the platform backup
Schedule::command('eghub:tenant-backups')->weeklyOn(0, '03:30')->withoutOverlapping(180)->runInBackground();
Schedule::command('eghub:campaigns')->everyMinute()->withoutOverlapping(10);
Schedule::command('eghub:auto-cancel')->everyMinute()->withoutOverlapping(10);
Schedule::command('eghub:daily-digest')->dailyAt('07:40')->withoutOverlapping(60);
Schedule::command('eghub:weekly-report')->weeklyOn(1, '08:00')->withoutOverlapping(60);
// background jobs without a separate worker process: drained every minute by the same cron, in the background so the
// minute's other entries (and the heartbeat) are not held up. Two lines: the guests' and staff's messages (default)
// never wait behind a campaign of thousands, a backup or a translation (the jobs that put themselves on `low`).
// Each job says how often it is retried ($tries); the lock outlives the longest job of its queue.
Schedule::command('queue:work --queue=default --stop-when-empty --max-time=55')->everyMinute()->withoutOverlapping(5)->runInBackground();
Schedule::command('queue:work --queue=low --stop-when-empty --max-time=55')->everyMinute()->withoutOverlapping(20)->runInBackground();
// the database cache store (rate limits, locks, heartbeats) only drops an expired row when that same key is read
// again: the one-off keys of every guest and address seen are swept here
Schedule::call(fn () => DB::table('cache')->where('expiration', '<', time())->delete())->dailyAt('04:10')->name('cache-gc')->withoutOverlapping(30);
// the rows nobody reads any more (delivery trails, spent sign-in steps, audit trails older than two years)
Schedule::command('model:prune')->dailyAt('04:20')->withoutOverlapping(60);
// heartbeat read by eghub:doctor to confirm the cron line is installed
Schedule::call(fn () => cache()->put('eghub:scheduler_at', now()->timestamp, now()->addDay()))->everyMinute()->name('scheduler-heartbeat');

// Marketing automations (welcome / winback / birthday / cart left): every 15 minutes, per restaurant, inside each one's send window
Artisan::command('eghub:automations', function (Automations $automations) {
    SavedCarts::prune(); // carts left over a week ago, never ordered
    GroupOrder::query()->withoutGlobalScopes()->where('created_at', '<', now()->subDays(2))->delete(); // group orders long over
    $this->info('automation messages sent: '.$automations->runAll());
})->purpose('Send the due welcome, winback and birthday WhatsApp messages of every restaurant');
Schedule::command('eghub:automations')->everyFifteenMinutes()->withoutOverlapping(10);

// Meta's answers on the EgHub number's templates: the team hears of a change once, and new restaurants get their welcome
Artisan::command('eghub:whatsapp-templates', function (PlatformTemplates $templates) {
    $changed = $templates->refresh();
    if ($changed) {
        Notification::send(PlatformAdmin::notifiable('inbox.manage'), new WhatsAppTemplatesChanged($changed));
    }
    $submitted = $changed === null ? 0 : $templates->submitMissing();
    $this->info($changed === null ? 'could not read Meta' : 'changed: '.count($changed).', submitted: '.$submitted);
})->purpose('Read the status of the EgHub number\'s templates at Meta, submit ours it does not know, and tell the team what changed');
Schedule::command('eghub:whatsapp-templates')->hourly()->withoutOverlapping(10);
Artisan::command('eghub:welcome-new-restaurants', function (PlatformInbox $inbox) {
    $this->info('welcomed: '.$inbox->welcomeNewRestaurants());
})->purpose('Send the WhatsApp welcome to restaurants that signed up and were not welcomed yet');
Schedule::command('eghub:welcome-new-restaurants')->everyFiveMinutes()->withoutOverlapping(10);
Artisan::command('eghub:prospect-contacts {--limit=30 : Places per step in one run}', function (ProspectContacts $contacts) {
    $r = $contacts->run(max(1, (int) $this->option('limit')));
    $this->info("asked Google: {$r['asked']} · websites: {$r['websites']} · sites read: {$r['read']} · emails: {$r['emails']}");
})->purpose('Sales places: ask Google Maps for the website of places imported without one, and read an email from each website');
Schedule::command('eghub:prospect-contacts')->dailyAt('05:10')->withoutOverlapping(30);
Artisan::command('eghub:import-places', function (PlaceAutoImport $import) {
    $run = $import->run();
    $this->info($run === null ? 'eghub:import-places: nothing to do' : "eghub:import-places: {$run['area']}, {$run['requests']} request(s), {$run['added']} added of {$run['found']} found");
})->purpose('Imports the share of a day of restaurants, cafes and sweets shops from Google Maps, area after area, inside the limit of the month');
Schedule::command('eghub:import-places')->dailyAt('04:40')->withoutOverlapping(60);
Artisan::command('eghub:sales-pulse', function (DailyPulse $pulse) {
    $this->info('eghub:sales-pulse: '.($pulse->send() ? 'sent' : 'not sent (Telegram is not set up, or did not answer)'));
})->purpose('Sends the morning sales pulse to the Telegram of EgHub: places, sign-ups, plans and who is worth a call');
Schedule::command('eghub:sales-pulse')->dailyAt('09:00')->withoutOverlapping(30);
// jobs waiting too long mean the queue is stuck: orders' messages and emails are not going out
Schedule::call(function () {
    $oldest = DB::table('jobs')->min('created_at');
    if ($oldest && $oldest < now()->subMinutes(20)->timestamp) {
        ErrorAlert::notice('The queue is stuck', 'The oldest job has been waiting since '.date('H:i', (int) $oldest).'.');
    }
})->everyTenMinutes()->name('queue-stuck-alert');

// a scheduled command that fails emails the team (at most once in 6 hours per command); a dead cron cannot, System health shows that
foreach (Schedule::events() as $event) {
    $event->onFailure(fn () => ScheduledTaskFailed::alert((string) ($event->command ?? $event->description)));
}
