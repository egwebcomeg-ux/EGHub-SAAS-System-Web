<?php

namespace App\Services\Marketing;

use App\Models\Coupon;
use App\Models\Customer;
use App\Models\GameChampion;
use App\Models\GameCode;
use App\Models\GamePlay;
use App\Models\GamePrize;
use App\Models\MenuItem;
use App\Services\Entitlements;
use App\Services\Settings;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * «العب واكسب»: a short skill game on the restaurant's own link (/play), in its name and colours. The restaurant picks
 * one game and its prizes. A guest gives a name and a mobile, plays one prize round every game_every_days days and
 * gets a prize picked HERE (never in the browser): by chance among the prizes still left, the stars of the round
 * opening the better ones. A prize is a single-use voucher held by that guest (coupons.source = voucher), redeemed like
 * any voucher. After the prize round the guest keeps playing for the week's board.
 *
 * What stops cheating: the round's start is kept on the server and a score can't be more than the game makes in that
 * time; one prize per mobile and per phone (device) in the period; a few started rounds only; a daily cap per address.
 */
final class Games
{
    /**
     * game => seconds of the prize round, the score of one / two / three stars, and the most points a second a
     * player can really make (anything above is cut).
     */
    public const RULES = [
        'invade' => ['seconds' => 30, 'stars' => [40, 80, 120], 'rate' => 14],
        'run' => ['seconds' => 40, 'stars' => [70, 110, 150], 'rate' => 10],
        'catch' => ['seconds' => 30, 'stars' => [40, 80, 120], 'rate' => 14],
        'grill' => ['seconds' => 45, 'stars' => [80, 160, 240], 'rate' => 18],
        'caravan' => ['seconds' => 45, 'stars' => [70, 120, 170], 'rate' => 14],
    ];

    /**
     * Games made for particular restaurants: game => the config key that lists the restaurants (their ids) it is
     * offered to. Everyone else neither sees it nor can pick or open it.
     */
    public const PRIVATE = ['grill' => 'services.games.grill_tenants', 'caravan' => 'services.games.caravan_tenants'];

    /**
     * What a guest can be given to collect in a game, each by the sign the game knows it by (the 3D scenes have a model
     * for every one). A restaurant picks its own; with none picked the game goes by the kind of business.
     */
    public const ITEMS = [
        'burger' => '🍔', 'fries' => '🍟', 'kofta' => '🍢', 'hawawshi' => '🥙', 'sausage' => '🌭', 'pizza' => '🍕',
        'wrap' => '🌯', 'chicken' => '🍗', 'coffee' => '☕', 'croissant' => '🥐', 'donut' => '🍩', 'cupcake' => '🧁', 'cookie' => '🍪',
    ];

    /** The games with a last level: game => the seconds of play, all rounds together, it cannot be reached in less than. */
    public const LEVELED = ['caravan' => 100];

    /** The period a champion is kept under for completing every level: once for each guest (period_key = the customer). */
    public const DONE = 'done';

    /** How often a guest gets a prize round: every day, every week, every month. */
    public const EVERY_DAYS = [1, 7, 30];

    /** Prize rounds a guest may start (and leave unfinished) in the period before only the board is left. */
    public const ATTEMPTS = 3;

    /** Rounds started from one address in 24 hours. */
    public const IP_DAILY = 60;

    /** From this many stars a round never ends in "better luck next time" while a real prize is left. */
    public const SURE_STARS = 2;

    public const NOTE = 'العب واكسب';

    /** What a restaurant can put a prize on the highest score of, given by itself when it ends (crown). */
    public const PERIODS = ['day', 'week', 'month'];

    /** The winner of a day's prize is out of the daily prize until this many days have passed since that day. */
    public const DAY_WINNER_REST = 7;

    public const TOKEN_PATTERN = '[a-f0-9]{24}';

    public static function allowed(): bool
    {
        return self::inPlan() || self::gifted();
    }

    /** The restaurant's plan has the games. */
    public static function inPlan(): bool
    {
        return Entitlements::current()->allows('customers') && Entitlements::current()->allows('loyalty_stamps');
    }

    /** A game was made for this restaurant and given to it whatever its plan is: that game alone, nothing else of the plan. */
    public static function gifted(): bool
    {
        return self::madeFor('caravan');
    }

    /** This restaurant is on the list of the ones a private game was made for. */
    private static function madeFor(string $kind): bool
    {
        return tenant() !== null && in_array((string) tenant()->getTenantKey(), (array) config(self::PRIVATE[$kind]), true);
    }

    /** Turned on by the restaurant, in its plan: the menu shows the game's link. */
    public static function on(): bool
    {
        return Settings::get('game_enabled') === '1' && self::allowed();
    }

    /** On, and at least one real prize is still left: rounds can start. */
    public static function enabled(): bool
    {
        return self::on() && GamePrize::query()->available()->where('kind', '!=', 'none')->exists();
    }

    public static function kind(): string
    {
        $kind = Settings::get('game_kind');

        if (self::offers((string) $kind)) {
            return $kind;
        }

        return self::offers('invade') ? 'invade' : 'caravan';
    }

    public static function everyDays(): int
    {
        $days = (int) Settings::get('game_every_days');

        return in_array($days, self::EVERY_DAYS, true) ? $days : 7;
    }

    public static function voucherDays(): int
    {
        return min(365, max(1, (int) Settings::get('game_voucher_days')));
    }

    /** @return array<string,string> game => its name */
    public static function names(): array
    {
        $names = ['invade' => __('Chicken invasion'), 'run' => __('Delivery run'), 'catch' => __('Catch the order'), 'grill' => __('Burger shop'), 'caravan' => __('Valley caravan')];

        return array_filter($names, fn (string $kind) => self::offers($kind), ARRAY_FILTER_USE_KEY);
    }

    /** Whether this restaurant may have the game: every game, but a private one only where it is listed. */
    public static function offers(string $kind): bool
    {
        if (! isset(self::RULES[$kind])) {
            return false;
        }
        if (isset(self::PRIVATE[$kind])) {
            return self::madeFor($kind);
        }

        // given a game of its own outside its plan: that game only
        return tenant() === null || self::inPlan() || ! self::gifted();
    }

    /** @return array<string,string> what can be collected => its name */
    public static function itemNames(): array
    {
        return [
            'burger' => __('Burger'), 'fries' => __('Fries'), 'kofta' => __('Kofta'), 'hawawshi' => __('Hawawshi'), 'sausage' => __('Sausage'),
            'pizza' => __('Pizza'), 'wrap' => __('Wrap'), 'chicken' => __('Chicken'), 'coffee' => __('Coffee'), 'croissant' => __('Croissant'),
            'donut' => __('Donut'), 'cupcake' => __('Cupcake'), 'cookie' => __('Cookie'),
        ];
    }

    /** @return list<string> the keys of what the restaurant picked to be collected (none: the game goes by the kind of business) */
    public static function items(): array
    {
        return array_values(array_intersect(array_keys(self::ITEMS), explode(',', (string) Settings::get('game_items'))));
    }

    /** "every day" / "every week" / "every month" */
    public static function everyLabel(?int $days = null): string
    {
        return [1 => __('every day'), 7 => __('every week'), 30 => __('every month')][$days ?? self::everyDays()];
    }

    public static function url(): string
    {
        return tenant()->url('play');
    }

    /**
     * The owner's link to try one of the games, whether the game is on or off: nothing is asked, nothing is kept and
     * nothing is won. Guests never see it (the key is the restaurant's own).
     */
    public static function tryUrl(string $kind): string
    {
        return self::url().'?try='.$kind.'&key='.self::tryKey();
    }

    public static function tryKey(): string
    {
        return substr(hash_hmac('sha256', 'game-try|'.tenant()->getTenantKey(), (string) config('app.key')), 0, 16);
    }

    /** The game a try link asks for, or null when it is not a valid try link. */
    public static function tried(?string $kind, ?string $key): ?string
    {
        return $kind !== null && self::offers($kind) && self::allowed() && hash_equals(self::tryKey(), (string) $key) ? $kind : null;
    }

    /**
     * The business day the guest's next prize round opens (null = it is open now). A prize round counts for the mobile
     * and for the phone it was played on.
     */
    public static function nextPrizeDay(string $phone, ?string $device, ?int $exceptPlayId = null): ?string
    {
        $last = GamePlay::query()->where('mode', 'prize')->whereNotNull('finished_at')
            ->when($exceptPlayId, fn ($q) => $q->whereKeyNot($exceptPlayId))
            ->where(fn ($q) => $q->where('phone', $phone)->when($device, fn ($q) => $q->orWhere('device', $device)))
            ->latest('finished_at')->first();
        if (! $last) {
            return null;
        }
        $next = local_at($last->finished_at)->startOfDay()->addDays(self::everyDays())->toDateString();

        return $next > local_today() ? $next : null;
    }

    /**
     * A round starts: the guest is kept as a customer, and the round is a prize round when one is open for them.
     *
     * @param  array{name: string, phone: string, consent?: bool, device?: ?string}  $guest
     *
     * @throws \DomainException too many rounds from this address today
     */
    public static function start(array $guest, string $ip): GamePlay
    {
        if (GamePlay::query()->where('ip', $ip)->where('created_at', '>', now()->subDay())->count() >= self::IP_DAILY) {
            throw new \DomainException(__('Too many rounds from here today. Try again tomorrow.'));
        }
        $device = $guest['device'] ?? null;
        $customer = Customer::firstOrCreateByAnyPhone($guest['phone'], ['name' => $guest['name']]);
        if (($guest['consent'] ?? false) && ! $customer->marketing_opt_in) {
            $customer->update(['marketing_opt_in' => true]);
        }
        $started = GamePlay::query()->where('mode', 'prize')->whereNull('finished_at')
            ->where('created_at', '>', now()->subDays(self::everyDays()))
            ->where(fn ($q) => $q->where('phone', $guest['phone'])->when($device, fn ($q) => $q->orWhere('device', $device)))->count();
        $prize = self::nextPrizeDay($guest['phone'], $device) === null && $started < self::ATTEMPTS;

        return GamePlay::query()->create([
            'token' => random_token(12), 'customer_id' => $customer->id, 'name' => $guest['name'], 'phone' => $guest['phone'],
            'device' => $device, 'ip' => $ip, 'game' => self::kind(), 'mode' => $prize ? 'prize' : 'score',
        ]);
    }

    /**
     * The round is over: the score is cut to what the game makes in the time since it started, and a prize round
     * gets its prize. Sent twice, the round answers the same. A board round played on straight after a prize round
     * ($after, its token) counts for the board with that round's score: it was one run for the guest.
     *
     * @return array{mode: string, score: int, stars: int, prize: ?array{label: string, win: bool, code: ?string, until: ?string, url: ?string, shop: bool, via: ?string}, next: ?string, rank: ?int}
     */
    public static function finish(GamePlay $play, int $score, ?string $after = null): array
    {
        return DB::transaction(function () use ($play, $score, $after) {
            $play = GamePlay::query()->lockForUpdate()->findOrFail($play->id);
            if ($play->finished_at) {
                return self::result($play);
            }
            // one prize round at a time for a guest: the customer row is the lock
            if ($play->customer_id) {
                Customer::query()->whereKey($play->customer_id)->lockForUpdate()->first();
            }
            $rules = self::RULES[$play->game] ?? self::RULES['invade'];
            $seconds = max(0, (int) $play->created_at->diffInSeconds(now()));
            if ($play->mode === 'prize') {
                $seconds = min($seconds, $rules['seconds'] + 3);
            }
            $play->score = max(0, min($score, $rules['rate'] * ($seconds + 2), 1_000_000));
            if ($play->mode === 'score' && $after) {
                $play->score += (int) GamePlay::query()->where('token', $after)->where('mode', 'prize')->where('game', $play->game)->where('phone', $play->phone)
                    ->where('finished_at', '>=', $play->created_at->copy()->subMinute())->value('score');
            }
            $play->stars = self::stars($play->game, $play->score);
            if ($play->mode === 'prize' && self::nextPrizeDay($play->phone, $play->device, $play->id) !== null) {
                $play->mode = 'score';
            }
            if ($play->mode === 'prize') {
                $prize = self::pick($play->stars);
                $play->game_prize_id = $prize?->id;
                $play->prize_label = $prize?->label;
                $play->coupon_id = $prize && $play->customer_id ? self::voucher($prize, $play->customer_id)?->id : null;
            }
            $play->finished_at = now();
            $play->save();

            return self::result($play);
        });
    }

    /**
     * Every level of the game was completed: the prize the restaurant put on it, as a voucher on the guest's mobile,
     * once for each guest; asked again, the same voucher as long as it can be used. Null when there is no such prize,
     * or the guest has not played long enough to have got there.
     *
     * @return ?array{label: string, win: bool, code: ?string, until: ?string, url: ?string, shop: bool, via: ?string}
     */
    public static function complete(GamePlay $play): ?array
    {
        $prize = self::finishPrize();
        if (! $prize || ! $play->customer_id || ! isset(self::LEVELED[$play->game])) {
            return null;
        }
        $played = GamePlay::query()->where('customer_id', $play->customer_id)->where('game', $play->game)->whereKeyNot($play->id)->whereNotNull('finished_at')
            ->latest('id')->limit(100)->get(['created_at', 'finished_at'])->sum(fn (GamePlay $p) => min(600, $p->created_at->diffInSeconds($p->finished_at)));
        if ($played + min(600, $play->created_at->diffInSeconds(now())) < self::LEVELED[$play->game]) {
            return null;
        }

        return DB::transaction(function () use ($play, $prize) {
            Customer::query()->whereKey($play->customer_id)->lockForUpdate()->first();
            $given = GameChampion::query()->with('coupon')->where('period', self::DONE)->where('period_key', (string) $play->customer_id)->first();
            if (! $given) {
                $given = GameChampion::query()->create([
                    'period' => self::DONE, 'period_key' => (string) $play->customer_id, 'customer_id' => $play->customer_id, 'name' => $play->name, 'phone' => $play->phone,
                    'score' => 0, 'game_prize_id' => $prize->id, 'prize_label' => $prize->label, 'coupon_id' => self::voucher($prize, $play->customer_id)?->id,
                ]);
                $given->load('coupon');
            }
            $coupon = $given->coupon;

            return $coupon && $coupon->uses < 1 && ! $coupon->expires_at?->isPast() ? self::won($coupon, $given->prize_label) : null;
        });
    }

    /** The prize of whoever completes every level, when the restaurant's game has levels and it picked one. */
    public static function finishPrize(): ?GamePrize
    {
        return isset(self::LEVELED[self::kind()]) ? self::prizeOf('game_finish_prize_id') : null;
    }

    public static function stars(string $game, int $score): int
    {
        $stars = 0;
        foreach (self::RULES[$game]['stars'] ?? [] as $at) {
            $stars += $score >= $at ? 1 : 0;
        }

        return $stars;
    }

    /**
     * One prize by chance (its weight) among those still left that this many stars open (from SURE_STARS, a real
     * one); the one taken is counted at once, so a stock never goes below zero. Null when nothing is left.
     */
    public static function pick(int $stars): ?GamePrize
    {
        $prizes = GamePrize::query()->available()->where('min_stars', '<=', $stars)->where('weight', '>', 0)->get()
            ->filter(fn (GamePrize $p) => $p->kind !== 'item' || $p->menu_item_id !== null)->values();
        // a good round (two stars or more) always wins something while a real prize is left
        if ($stars >= self::SURE_STARS && $prizes->contains(fn (GamePrize $p) => $p->isWin())) {
            $prizes = $prizes->filter(fn (GamePrize $p) => $p->isWin())->values();
        }
        while ($prizes->isNotEmpty()) {
            $roll = random_int(1, (int) $prizes->sum('weight'));
            $prize = $prizes->first(function (GamePrize $p) use (&$roll) {
                $roll -= $p->weight;

                return $roll <= 0;
            });
            if (GamePrize::query()->whereKey($prize->id)->available()->increment('won') === 1) {
                return $prize;
            }
            $prizes = $prizes->reject(fn (GamePrize $p) => $p->id === $prize->id)->values();
        }

        return null;
    }

    /**
     * The prize as a single-use voucher held by the guest (nothing for "better luck next time"). While codes of the
     * shop's own website are left for this prize the voucher is one of them, given to nobody else. Called inside a
     * transaction.
     */
    private static function voucher(GamePrize $prize, int $customerId, ?int $days = null): ?Coupon
    {
        if (! $prize->isWin()) {
            return null;
        }
        $item = $prize->kind === 'item' ? MenuItem::query()->find($prize->menu_item_id) : null;
        if ($prize->kind === 'item' && ! $item) {
            return null;
        }

        $code = GameCode::query()->left()->where('game_prize_id', $prize->id)->orderBy('id')->lockForUpdate()->first();
        $coupon = Coupon::query()->create([
            'code' => $code ? $code->code : Coupon::generateCode(), 'source' => 'voucher', 'customer_id' => $customerId,
            'type' => $prize->kind === 'amount' ? 'amount' : 'percent',
            'value' => $item ? 100 : $prize->value,
            'max_discount' => $item ? max(0.01, (float) $item->price) : null,
            'qualifying' => $item ? ['categories' => [], 'items' => [$item->id]] : null,
            'min_order' => $prize->min_order,
            'expires_at' => local_day_end(local_at()->addDays($days ?? self::voucherDays())), 'max_uses' => 1, 'once_per_customer' => true,
            // a code of their website is spent there, never on an order here
            'note' => self::NOTE.': '.$prize->label, 'shop_only' => $prize->shop_only || $code !== null,
        ]);
        $code?->update(['coupon_id' => $coupon->id, 'given_at' => now()]);

        return $coupon;
    }

    /**
     * A voucher as the guest's page shows it. Where it is used: `via` = "site" (a code of the shop's website, the
     * link puts it in the cart), "menu" (an order here), "whatsapp" (a shop that takes no orders here: the code is
     * sent to it), or null (handed over at the counter).
     *
     * @return array{label: string, win: bool, code: ?string, until: ?string, url: ?string, shop: bool, via: ?string}
     */
    private static function won(Coupon $coupon, string $label): array
    {
        $via = null;
        $url = null;
        $site = self::siteUrl();
        if ($site !== null && GameCode::query()->where('coupon_id', $coupon->id)->exists()) {
            $via = 'site';
            $url = $site.'/discount/'.rawurlencode($coupon->code);
        } elseif (! $coupon->shop_only) {
            $via = 'menu';
            $url = $coupon->menuUrl();
        } elseif (! self::inPlan() && ($phone = trim((string) Settings::get('whatsapp'))) !== '') {
            $via = 'whatsapp';
            $url = 'https://wa.me/'.whatsapp_number($phone).'?text='.rawurlencode(__('I won “:prize” in your game. My code: :code', ['prize' => $label, 'code' => $coupon->code]));
        }

        return [
            'label' => $label, 'win' => true, 'code' => $coupon->code,
            'until' => $coupon->expires_at ? local_time($coupon->expires_at, 'Y/m/d') : null,
            'url' => $url, 'shop' => (bool) $coupon->shop_only, 'via' => $via,
        ];
    }

    /** The shop's own website ("https://shop.com", no slash at the end), or null. */
    public static function siteUrl(): ?string
    {
        $url = rtrim(trim((string) Settings::get('game_site_url')), '/');

        return str_starts_with($url, 'https://') ? $url : null;
    }

    /**
     * @return array{mode: string, score: int, stars: int, prize: ?array{label: string, win: bool, code: ?string, until: ?string, url: ?string, shop: bool, via: ?string}, next: ?string, rank: ?int}
     */
    public static function result(GamePlay $play): array
    {
        $prize = null;
        if ($play->mode === 'prize' && $play->finished_at) {
            $coupon = $play->coupon_id ? Coupon::query()->find($play->coupon_id) : null;
            $won = $play->game_prize_id ? GamePrize::query()->find($play->game_prize_id) : null;
            $label = $won ? $won->displayLabel() : ($play->prize_label ?: __('Better luck next time'));
            $prize = $coupon ? self::won($coupon, $label) : ['label' => $label, 'win' => false, 'code' => null, 'until' => null, 'url' => null, 'shop' => false, 'via' => null];
        }

        return [
            'mode' => $play->mode, 'score' => $play->score, 'stars' => $play->stars, 'prize' => $prize,
            'next' => self::nextPrizeDay($play->phone, $play->device),
            'rank' => $play->finished_at ? self::rank($play->phone) : null,
        ];
    }

    /** The first moment of the week on the board (it starts on Saturday), as a UTC instant. */
    public static function weekStart(int $weeksAgo = 0): Carbon
    {
        return local_day_start(local_at()->startOfWeek(Carbon::SATURDAY)->subWeeks($weeksAgo)->toDateString());
    }

    /**
     * The week's board: each guest's best finished round.
     *
     * @return Collection<int, array{name: string, full_name: string, phone: string, score: int, customer_id: ?int}>
     */
    public static function board(int $limit = 10, int $weeksAgo = 0): Collection
    {
        $best = GamePlay::query()->whereNotNull('finished_at')->where('finished_at', '>=', self::weekStart($weeksAgo))
            ->when($weeksAgo > 0, fn ($q) => $q->where('finished_at', '<', self::weekStart($weeksAgo - 1)))
            ->where('score', '>', 0)->selectRaw('phone, max(score) as best, max(id) as last_id')->groupBy('phone')
            ->orderByDesc('best')->orderBy('last_id')->limit($limit)->get();
        $plays = GamePlay::query()->whereIn('id', $best->pluck('last_id'))->get()->keyBy('id');

        return $best->map(fn ($row) => [
            'name' => (string) $plays->get($row->last_id)?->publicName(), 'full_name' => (string) $plays->get($row->last_id)?->name,
            'phone' => (string) $row->phone, 'score' => (int) $row->best, 'customer_id' => $plays->get($row->last_id)?->customer_id,
        ])->values()->toBase();
    }

    /** The guest's place on this week's board (null before a finished round with points). */
    public static function rank(string $phone): ?int
    {
        $week = fn () => GamePlay::query()->whereNotNull('finished_at')->where('finished_at', '>=', self::weekStart());
        $best = (int) $week()->where('phone', $phone)->max('score');
        if ($best <= 0) {
            return null;
        }

        return 1 + DB::query()->fromSub($week()->selectRaw('phone, max(score) as best')->groupBy('phone'), 'b')->where('best', '>', $best)->count();
    }

    /** The first moment of a month of the restaurant's own calendar, as a UTC instant. */
    public static function monthStart(int $monthsAgo = 0): Carbon
    {
        return local_day_start(local_at()->startOfMonth()->subMonthsNoOverflow($monthsAgo)->toDateString());
    }

    /**
     * The guest with the highest score of a month so far (the earlier round wins a tie).
     *
     * @return ?array{name: string, full_name: string, phone: string, score: int, customer_id: ?int}
     */
    public static function monthLeader(int $monthsAgo = 0): ?array
    {
        return self::leader('month', $monthsAgo);
    }

    /** The first moment of a business day of the restaurant, as a UTC instant. */
    public static function dayStart(int $daysAgo = 0): Carbon
    {
        return local_day_start(local_at()->subDays($daysAgo)->toDateString());
    }

    /**
     * A day, a week or a month of the restaurant's own calendar, the running one or one that is over ($ago = 1:
     * yesterday, last week, last month): the key its winner is kept under ("2026-12-31", the week's first day
     * "2026-12-26", "2026-12"), its first moment and the first moment after it, as UTC instants.
     *
     * @return array{key: string, from: Carbon, to: Carbon}
     */
    public static function period(string $period, int $ago = 0): array
    {
        return match ($period) {
            'day' => ['key' => local_at()->subDays($ago)->toDateString(), 'from' => self::dayStart($ago), 'to' => self::dayStart($ago - 1)],
            'week' => ['key' => local_today(self::weekStart($ago)), 'from' => self::weekStart($ago), 'to' => self::weekStart($ago - 1)],
            'month' => ['key' => local_at()->startOfMonth()->subMonthsNoOverflow($ago)->format('Y-m'), 'from' => self::monthStart($ago), 'to' => self::monthStart($ago - 1)],
        };
    }

    /**
     * The guest who wins a period's prize as it stands: its highest score. A week goes by its board (the first on
     * the board is the one who wins); a day and a month by the highest round, the earlier one on a tie. A day
     * leaves out whoever won a daily prize in the days just before it (DAY_WINNER_REST): the next best wins.
     *
     * @return ?array{name: string, full_name: string, phone: string, score: int, customer_id: ?int}
     */
    public static function leader(string $period, int $ago = 0): ?array
    {
        if ($period === 'week') {
            return self::board(1, $ago)->first();
        }
        $span = self::period($period, $ago);
        $play = GamePlay::query()->whereNotNull('finished_at')->where('score', '>', 0)
            ->where('finished_at', '>=', $span['from'])->where('finished_at', '<', $span['to'])
            ->when($period === 'day', fn ($q) => $q->whereNotIn('phone', self::restingPhones($span['key'])))
            ->orderByDesc('score')->orderBy('id')->first();

        return $play ? ['name' => $play->publicName(), 'full_name' => (string) $play->name, 'phone' => (string) $play->phone, 'score' => (int) $play->score, 'customer_id' => $play->customer_id] : null;
    }

    /**
     * The mobiles that cannot win the daily prize of a day: they won one of the days just before it.
     *
     * @return list<string>
     */
    private static function restingPhones(string $day): array
    {
        return GameChampion::query()->where('period', 'day')->where('period_key', '<', $day)
            ->where('period_key', '>', Carbon::parse($day)->subDays(self::DAY_WINNER_REST)->toDateString())
            ->pluck('phone')->all();
    }

    /** How many days the voucher of a period's prize is good for (3 unless the restaurant says otherwise). */
    public static function periodDays(string $period): int
    {
        return max(1, min(365, (int) Settings::get("game_{$period}_days") ?: 3));
    }

    /** The prize the restaurant put on the highest score of each day, week or month (one of its own prizes), or null. */
    public static function periodPrize(string $period): ?GamePrize
    {
        return self::prizeOf("game_{$period}_prize_id");
    }

    /** The restaurant's own real prize a setting points to, or null. */
    private static function prizeOf(string $setting): ?GamePrize
    {
        $id = (int) Settings::get($setting);

        // a prize the restaurant switched off is not given, whatever was picked
        return $id > 0 ? GamePrize::query()->whereKey($id)->where('kind', '!=', 'none')->where('is_active', true)->first() : null;
    }

    /** The item of the menu the restaurant puts forward on the game's page (still on the menu), or null. */
    public static function featuredItem(): ?MenuItem
    {
        $id = (int) Settings::get('game_item_id');

        return $id > 0 ? MenuItem::query()->whereKey($id)->where('is_active', true)->first() : null;
    }

    public static function monthPrize(): ?GamePrize
    {
        return self::periodPrize('month');
    }

    /**
     * Whatever is due is given: yesterday's highest score gets the day's prize, last week's first the week's and
     * last month's champion the month's, each as a voucher on the guest's mobile, good for the days the restaurant
     * set. Each once: run again (every night, and when the owner opens the game's page) it gives nothing more.
     * A period with no prize chosen, or that nobody played, has no winner.
     *
     * @return list<GameChampion> the winners crowned by this call
     */
    public static function crown(): array
    {
        if (! self::allowed()) {
            return [];
        }

        return array_values(array_filter(array_map(fn (string $period) => self::crownPeriod($period), self::PERIODS)));
    }

    /** The winner of the day, week or month that just ended, when it has a prize and was not given yet. */
    private static function crownPeriod(string $period): ?GameChampion
    {
        $key = self::period($period, 1)['key'];
        $given = fn (): bool => GameChampion::query()->where('period', $period)->where('period_key', $key)->exists();
        $prize = self::periodPrize($period);
        if (! $prize || $given()) {
            return null;
        }
        $leader = self::leader($period, 1);
        if (! $leader) {
            return null;
        }

        return DB::transaction(function () use ($period, $key, $given, $prize, $leader) {
            // the restaurant's row is the lock: two runs at the same moment give one prize
            DB::table('tenants')->where('id', tenant()->getTenantKey())->lockForUpdate()->first();
            if ($given()) {
                return null;
            }

            return GameChampion::query()->create([
                'period' => $period, 'period_key' => $key, 'customer_id' => $leader['customer_id'], 'name' => $leader['full_name'], 'phone' => $leader['phone'],
                'score' => $leader['score'], 'game_prize_id' => $prize->id, 'prize_label' => $prize->label,
                'coupon_id' => $leader['customer_id'] ? self::voucher($prize, $leader['customer_id'], self::periodDays($period))?->id : null,
            ]);
        });
    }

    /**
     * The last winners the owner's page lists, newest first: a week of days, four weeks, six months.
     *
     * @return Collection<string, \Illuminate\Database\Eloquent\Collection<int, GameChampion>> period => its winners
     */
    public static function champions(): Collection
    {
        $done = GameChampion::query()->with('coupon')->where('period', self::DONE)->latest('id')->limit(10)->get();
        $since = ['day' => self::period('day', 7)['key'], 'week' => self::period('week', 4)['key'], 'month' => self::period('month', 6)['key']];

        return GameChampion::query()->with('coupon')->where(function ($query) use ($since) {
            foreach ($since as $period => $key) {
                $query->orWhere(fn ($q) => $q->where('period', $period)->where('period_key', '>=', $key));
            }
        })->orderByDesc('period_key')->get()->groupBy('period')->toBase()->when($done->isNotEmpty(), fn (Collection $all) => $all->put(self::DONE, $done));
    }

    /** The prizes a round can end in, as the game's page lists them: the real ones still left (chance 0 = given to winners only). */
    public static function shownPrizes(): Collection
    {
        return GamePrize::query()->available()->where('kind', '!=', 'none')->where('weight', '>', 0)->orderBy('min_stars')->orderByDesc('weight')->get();
    }

    /** A first set of prizes for a restaurant that has none: small discounts, a better one for a good round. */
    public static function addSuggestedPrizes(): void
    {
        foreach ([
            ['label' => 'خصم 5% على طلبك الجاي', 'label_en' => '5% off your next order', 'kind' => 'percent', 'value' => 5, 'weight' => 40, 'min_stars' => 0],
            ['label' => 'خصم 10% على طلبك الجاي', 'label_en' => '10% off your next order', 'kind' => 'percent', 'value' => 10, 'weight' => 25, 'min_stars' => 1],
            ['label' => 'خصم 15% على طلبك الجاي', 'label_en' => '15% off your next order', 'kind' => 'percent', 'value' => 15, 'weight' => 10, 'min_stars' => 2],
            ['label' => 'حظ أوفر المرة الجاية', 'label_en' => 'Better luck next time', 'kind' => 'none', 'value' => 0, 'weight' => 25, 'min_stars' => 0],
        ] as $prize) {
            GamePrize::query()->create($prize);
        }
    }
}
