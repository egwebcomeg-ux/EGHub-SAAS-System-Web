@extends('layouts.dashboard')
@section('title', __('Play & win'))

@section('content')
{{--
    «العب واكسب» (Dashboard\GameController, App\Services\Marketing\Games): the game on the restaurant's link, its
    prizes, the link and QR to print, and what came out of it.
--}}
@php
    $games = \App\Services\Marketing\Games::names();
    $about = [
        'invade' => __('Like Chicken Invaders: a ship in your colour with your logo shoots at waves of chickens and dodges their eggs. 30 seconds.'),
        'run' => __('A delivery runner on a street like ours: dodge the cars, jump the cones and the manholes, slide under the gate and deliver to the customers. 40 seconds.'),
        'catch' => __('A chef holds a box in your colour to catch the food that falls, and stays away from the chili. 30 seconds.'),
        'grill' => __('A burger station in black and red: grill the patty just right and build the burger the ticket asks for before the customer runs out of patience. 45 seconds.'),
        'caravan' => __('A camel carries crates with your logo across the desert: collect the dates, jump the rocks and the sand, and drink on the way. 45 seconds.'),
    ];
    $icons = ['invade' => '🐔', 'run' => '🏃', 'catch' => '🧺', 'grill' => '🍔', 'caravan' => '🐪'];
    $weights = (int) $prizes->where('is_active', true)->sum('weight');
@endphp
<x-dash.page-header :title="__('Play & win')" :help="__('A short game on your own link, in your name and colours. A guest leaves a name and a mobile, plays, and wins a voucher for the next order. You choose the game and the prizes.')">
    <x-slot:actions>
        @if (\App\Services\Marketing\Games::inPlan())
            <a href="{{ route('dash.coupons') }}" class="btn-ghost">{{ __('Coupons & vouchers') }}</a>
        @endif
        @if ($settings['game_enabled'] === '1')<a href="{{ $url }}" target="_blank" rel="noopener" class="btn-primary">{{ __('Open the game') }}</a>@endif
    </x-slot:actions>
</x-dash.page-header>

@if ($settings['game_enabled'] === '1' && ! $enabled)
    <p class="mb-4 rounded-2xl bg-amber-50 px-4 py-3 text-sm font-semibold text-amber-900 ring-1 ring-amber-200" data-game-warning>{{ __('The game is on but no prize is left: guests see “all the prizes are gone”. Add a prize or raise a stock below.') }}</p>
@endif

<div class="grid gap-4 xl:grid-cols-3">
    <div class="space-y-4 xl:col-span-2">
        {{-- the game and its rules --}}
        <form method="post" action="{{ route('dash.game.settings') }}" class="card space-y-4" data-game-settings>
            @csrf
            <div class="flex flex-wrap items-start justify-between gap-3">
                <div>
                    <h2 class="text-lg font-extrabold">🎮 {{ __('The game') }}</h2>
                    <p class="mt-1 text-sm text-navy-500">{{ __('Pick one. You can change it any time; the prizes and the board stay.') }}</p>
                </div>
                <label class="flex min-h-11 items-center gap-2 font-bold">
                    <input type="checkbox" name="game_enabled" value="1" class="size-5" @checked($settings['game_enabled'] === '1')> {{ __('Turned on') }}
                </label>
            </div>
            <div class="grid gap-3 sm:grid-cols-3">
                @foreach ($games as $key => $name)
                    <label class="flex cursor-pointer flex-col gap-1 rounded-2xl border border-navy-100 p-3 has-[:checked]:border-brand-500 has-[:checked]:bg-brand-50">
                        <span class="flex items-center gap-2 font-extrabold"><input type="radio" name="game_kind" value="{{ $key }}" class="size-4" @checked($settings['game_kind'] === $key || ($loop->first && ! isset($games[$settings['game_kind']])))> <span aria-hidden="true">{{ $icons[$key] }}</span> {{ $name }}</span>
                        <span class="text-xs text-navy-500">{{ $about[$key] }}</span>
                        <a href="{{ \App\Services\Marketing\Games::tryUrl($key) }}" target="_blank" rel="noopener" class="mt-auto pt-1 text-sm font-bold text-brand-700 underline" data-game-try="{{ $key }}">▶ {{ __('Try it') }}</a>
                    </label>
                @endforeach
            </div>
            <p class="text-xs text-navy-500">{{ __('“Try it” opens the game for you only, on or off: nothing is recorded and no prize comes out.') }}</p>
            <div>
                <label class="field-label" for="g-item">{{ __('Item of the week (optional)') }}</label>
                <select class="field" id="g-item" name="game_item_id">
                    <option value="">{{ __('No item') }}</option>
                    @foreach ($items as $item)
                        <option value="{{ $item->id }}" @selected((string) old('game_item_id', $settings['game_item_id']) === (string) $item->id)>{{ $item->name }}</option>
                    @endforeach
                </select>
                @error('game_item_id')<div class="field-error">{{ $message }}</div>@enderror
                <p class="mt-1 text-xs text-navy-500">{{ __('Shown with its photo on the game’s page and after every round, with a link to your menu. Change it whenever you like.') }}</p>
            </div>
            <fieldset>
                <legend class="field-label">{{ __('What the guest collects in the game') }}</legend>
                <div class="flex flex-wrap gap-2">
                    @foreach (\App\Services\Marketing\Games::itemNames() as $key => $name)
                        <label class="flex min-h-11 cursor-pointer items-center gap-2 rounded-full border border-navy-100 px-3 text-sm font-bold has-[:checked]:border-brand-500 has-[:checked]:bg-brand-50">
                            <input type="checkbox" name="game_items[]" value="{{ $key }}" class="size-4" @checked(in_array($key, old('game_items', \App\Services\Marketing\Games::items()), true))>
                            <span aria-hidden="true">{{ \App\Services\Marketing\Games::ITEMS[$key] }}</span> {{ $name }}
                        </label>
                    @endforeach
                </div>
                @error('game_items.*')<div class="field-error">{{ $message }}</div>@enderror
                <p class="mt-1 text-xs text-navy-500">{{ __('Pick what you sell, three or more is best. With nothing picked the game picks by your kind of business.') }}</p>
            </fieldset>
            <div class="grid gap-3 sm:grid-cols-3">
                <div>
                    <label class="field-label" for="g-every">{{ __('A prize round for each mobile') }}</label>
                    <select class="field" id="g-every" name="game_every_days">
                        @foreach (\App\Services\Marketing\Games::EVERY_DAYS as $days)
                            <option value="{{ $days }}" @selected((int) $settings['game_every_days'] === $days)>{{ \App\Services\Marketing\Games::everyLabel($days) }}</option>
                        @endforeach
                    </select>
                </div>
                <div>
                    <label class="field-label" for="g-days">{{ __('The voucher is good for (days)') }}</label>
                    <input class="field" id="g-days" type="number" name="game_voucher_days" min="1" max="365" value="{{ old('game_voucher_days', $settings['game_voucher_days']) }}" dir="ltr" required>
                    @error('game_voucher_days')<div class="field-error">{{ $message }}</div>@enderror
                </div>
                <div>
                    <label class="field-label" for="g-top">{{ __('Prize for the first of the week (optional)') }}</label>
                    <input class="field" id="g-top" name="game_top_prize" maxlength="80" value="{{ old('game_top_prize', $settings['game_top_prize']) }}" placeholder="عشا لفردين">
                </div>
            </div>
            <p class="text-xs text-navy-500">{{ __('After the prize round the guest keeps playing for the week’s board (Saturday to Friday). The first of the week’s prize written here is yours to hand over: the board below shows the mobile. To have it given by itself, pick a weekly prize below.') }}</p>
            @if (isset(\App\Services\Marketing\Games::LEVELED[\App\Services\Marketing\Games::kind()]))
                <div>
                    <label class="field-label" for="g-finish">🏁 {{ __('Prize for completing every level (once for each mobile)') }}</label>
                    <select class="field" id="g-finish" name="game_finish_prize_id">
                        <option value="">{{ __('No prize') }}</option>
                        @foreach ($prizes->where('kind', '!=', 'none') as $prize)
                            <option value="{{ $prize->id }}" @selected((string) old('game_finish_prize_id', $settings['game_finish_prize_id']) === (string) $prize->id)>{{ $prize->label }}</option>
                        @endforeach
                    </select>
                    @error('game_finish_prize_id')<div class="field-error">{{ $message }}</div>@enderror
                </div>
            @endif
            <div>
                <label class="field-label" for="g-site">{{ __('Your website (optional)') }}</label>
                <input class="field" id="g-site" type="url" name="game_site_url" maxlength="150" dir="ltr" value="{{ old('game_site_url', $settings['game_site_url']) }}" placeholder="https://">
                @error('game_site_url')<div class="field-error">{{ $message }}</div>@enderror
                <p class="mt-1 text-xs text-navy-500">{{ __('For a shop that sells on its own Shopify website: the codes you add to a prize below open it with the discount applied.') }}</p>
            </div>
            {{-- a prize given by itself to the highest score of each day, week and month --}}
            @foreach ([
                'day' => ['🥇', __('Prize for the highest score of each day'), __('No daily prize')],
                'week' => ['🏆', __('Prize for the first of the week, given by itself'), __('No weekly prize given by itself')],
                'month' => ['🏅', __('Prize for the highest score of the month'), __('No monthly prize')],
            ] as $period => [$icon, $label, $none])
                <div class="grid gap-3 sm:grid-cols-3" data-game-period="{{ $period }}">
                    <div class="sm:col-span-2">
                        <label class="field-label" for="g-{{ $period }}">{{ $icon }} {{ $label }}</label>
                        <select class="field" id="g-{{ $period }}" name="game_{{ $period }}_prize_id">
                            <option value="">{{ $none }}</option>
                            @foreach ($prizes->where('kind', '!=', 'none') as $prize)
                                <option value="{{ $prize->id }}" @selected((string) old("game_{$period}_prize_id", $settings["game_{$period}_prize_id"]) === (string) $prize->id)>{{ $prize->label }}@if ($prize->shop_only) · {{ __('in the shop') }}@endif</option>
                            @endforeach
                        </select>
                        @error("game_{$period}_prize_id")<div class="field-error">{{ $message }}</div>@enderror
                    </div>
                    <div>
                        <label class="field-label" for="g-{{ $period }}-days">{{ __('Its voucher is good for (days)') }}</label>
                        <input class="field" id="g-{{ $period }}-days" type="number" name="game_{{ $period }}_days" min="1" max="365" value="{{ old("game_{$period}_days", $settings["game_{$period}_days"]) }}" dir="ltr">
                        @error("game_{$period}_days")<div class="field-error">{{ $message }}</div>@enderror
                    </div>
                </div>
            @endforeach
            <p class="text-xs text-navy-500">{{ __('Pick one of your prizes below for each. Every night the guest with the highest score of the day that ended gets the day’s prize by itself, as a voucher on their mobile; the first of the week gets the week’s when the week ends (Friday night), and the highest score of the month gets the month’s on the first day of the next. A guest wins the daily prize once in :days days: the next best gets it. Each winner shows here with the mobile so you can tell them.', ['days' => \App\Services\Marketing\Games::DAY_WINNER_REST]) }}</p>
            <button class="btn-primary min-h-11 px-6">{{ __('Save') }}</button>
        </form>

        {{-- the prizes --}}
        <section class="card scroll-mt-4 space-y-4" id="prizes" data-game-prizes>
            <div>
                <h2 class="text-lg font-extrabold">🎁 {{ __('Prizes') }}</h2>
                <p class="mt-1 text-sm text-navy-500">{{ __('At the end of a prize round one prize comes out by chance. A bigger chance number comes out more often; “comes out from” keeps the better prizes for the better rounds; “how many in all” stops a prize when it runs out. Each one is a voucher for one use, held by the guest’s mobile.') }}</p>
                <p class="mt-1 text-sm text-navy-500">{{ __('A round of two stars or more never ends in “better luck next time” while a real prize is left.') }}</p>
                <p class="mt-1 text-sm text-navy-500">{{ __('A prize marked “handed over in the shop only” is not used on an order: the guest shows the code at the counter and you hand it over from “Coupons & vouchers”.') }}</p>
            </div>
            @if ($prizes->isEmpty())
                <form method="post" action="{{ route('dash.game.prizes.suggested') }}" class="rounded-2xl border border-dashed border-navy-200 p-4 text-center" data-game-suggested>
                    @csrf
                    <p class="font-semibold">{{ __('No prizes yet. Start from a ready set (5%, 10% and 15% off, and “better luck next time”) and change it as you like.') }}</p>
                    <button class="btn-primary mt-3 min-h-11 px-5">{{ __('Add the ready set') }}</button>
                </form>
            @endif
            @error('codes')<div class="field-error">{{ $message }}</div>@enderror
            @foreach ($prizes as $prize)
                <details class="rounded-2xl border border-navy-100" data-game-prize="{{ $prize->id }}">
                    <summary class="flex cursor-pointer flex-wrap items-center gap-x-3 gap-y-1 p-3">
                        <span class="min-w-0 flex-1 font-extrabold">{{ $prize->label }}</span>
                        @if ($prize->shop_only)<span class="badge bg-amber-100 text-amber-800">{{ __('in the shop') }}</span>@endif
                        @if (! $prize->is_active)<span class="badge bg-navy-100 text-navy-600">{{ __('Off') }}</span>@endif
                        @if ($prize->min_stars > 0)<span class="text-sm">{{ str_repeat('⭐', $prize->min_stars) }}</span>@endif
                        @if ($prize->is_active && $weights > 0)<span class="badge bg-navy-100 text-navy-700" title="{{ __('Its share when every prize can come out') }}">≈ {{ round($prize->weight * 100 / $weights) }}%</span>@endif
                        <span class="text-sm text-navy-500">{{ __('Won: :count', ['count' => $prize->won]) }}@if ($prize->stock !== null) · {{ __('Left: :count', ['count' => $prize->left()]) }}@endif</span>
                    </summary>
                    <div class="border-t border-navy-100 p-3">
                        @include('dashboard.partials.game-prize-form', ['prize' => $prize])
                    </div>
                </details>
            @endforeach
            <details class="rounded-2xl border border-navy-100" @if ($errors->hasAny(['label', 'value', 'menu_item_id', 'weight', 'stock'])) open @endif data-game-prize-new>
                <summary class="cursor-pointer p-3 font-extrabold text-brand-700">+ {{ __('Add a prize') }}</summary>
                <div class="border-t border-navy-100 p-3">
                    @include('dashboard.partials.game-prize-form', ['prize' => null])
                </div>
            </details>
        </section>

        {{-- a game given outside the plan: the codes its guests send are marked used here --}}
        @unless (\App\Services\Marketing\Games::inPlan())
            <section class="card" data-game-handover>
                <h2 class="text-lg font-extrabold">✅ {{ __('A guest sent you a code?') }}</h2>
                <p class="mt-1 text-sm text-navy-500">{{ __('Check it here before you give the discount: it works once, with the mobile the guest played with.') }}</p>
                <form method="post" action="{{ route('dash.game.handover') }}" class="mt-3 grid gap-3 sm:grid-cols-3">
                    @csrf
                    <div><label class="field-label" for="h-code">{{ __('Voucher code') }}</label><input class="field uppercase" id="h-code" name="code" maxlength="30" required value="{{ old('code') }}" dir="ltr" autocomplete="off">@error('code')<div class="field-error">{{ $message }}</div>@enderror</div>
                    <div><label class="field-label" for="h-phone">{{ __('Guest mobile') }}</label><input class="field" id="h-phone" name="phone" maxlength="20" required value="{{ old('phone') }}" dir="ltr" inputmode="tel">@error('phone')<div class="field-error">{{ $message }}</div>@enderror</div>
                    <div class="flex items-end"><button class="btn-primary min-h-11 w-full">{{ __('Check and use it') }}</button></div>
                </form>
            </section>
        @endunless

        {{-- the last prizes that came out --}}
        @if ($recent->isNotEmpty())
            <section class="card" data-game-recent>
                <h2 class="text-lg font-extrabold">{{ __('Last prize rounds') }}</h2>
                <div class="mt-2 overflow-x-auto">
                    <table class="w-full min-w-[32rem] text-sm">
                        <thead class="text-start text-navy-500"><tr><th class="py-2 text-start">{{ __('Guest') }}</th><th class="text-start">{{ __('Points') }}</th><th class="text-start">{{ __('Prize') }}</th><th class="text-start">{{ __('Voucher') }}</th><th class="text-start">{{ __('When') }}</th></tr></thead>
                        <tbody>
                            @foreach ($recent as $play)
                                <tr class="border-t border-navy-100">
                                    <td class="py-2"><span class="font-bold">{{ $play->name }}</span> <span class="text-navy-500" dir="ltr">{{ $play->phone }}</span></td>
                                    <td class="tabular-nums">{{ $play->score }} {{ str_repeat('⭐', $play->stars) }}</td>
                                    <td>{{ $play->prize_label ?: '—' }}</td>
                                    <td>@if ($play->coupon)<span dir="ltr" class="font-semibold">{{ $play->coupon->code }}</span> · {{ $play->coupon->uses > 0 ? __('used') : ($play->coupon->state() === 'expired' ? __('expired') : __('not used yet')) }}@else — @endif</td>
                                    <td class="text-navy-500">{{ local_time($play->finished_at, 'm/d h:i A') }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </section>
        @endif
    </div>

    <div class="space-y-4">
        {{-- the link and its QR --}}
        <section class="card space-y-3 text-center" data-game-link>
            <h2 class="text-lg font-extrabold">{{ __('The game’s link') }}</h2>
            <img src="{{ $qr }}" alt="" class="mx-auto size-44 rounded-xl bg-white p-2 ring-1 ring-navy-100">
            <a href="{{ $url }}" target="_blank" rel="noopener" class="block break-all font-semibold text-brand-700" dir="ltr">{{ $url }}</a>
            <p class="text-xs text-navy-500">{{ __('Put the QR on the tables, the bags and your posts. While the game is on, the menu shows a “Play & win” button too.') }}</p>
        </section>

        {{-- what came out of it --}}
        <section class="card" data-game-stats>
            <h2 class="text-lg font-extrabold">{{ __('So far') }}</h2>
            <dl class="mt-2 grid grid-cols-2 gap-3 text-center">
                @foreach ([[__('Rounds played'), $stats['rounds']], [__('Guests'), $stats['guests']], [__('Vouchers won'), $stats['won']], [__('Vouchers used'), $stats['used']]] as [$label, $number])
                    <div class="rounded-2xl bg-navy-50 p-3"><dd class="text-2xl font-black tabular-nums">{{ $number }}</dd><dt class="text-xs font-semibold text-navy-500">{{ $label }}</dt></div>
                @endforeach
            </dl>
            <p class="mt-2 text-xs text-navy-500">{{ __('Rounds this week: :count', ['count' => $stats['week_rounds']]) }}</p>
        </section>

        {{-- the day's and the month's highest score so far, and who won the days, weeks and months before --}}
        @foreach ([
            'day' => ['🥇', __('Highest score today'), __('Nobody played today yet.'), __('No daily prize is chosen: pick one in the game’s settings.')],
            'week' => ['🏆', __('First of the week'), '', ''],
            'done' => ['🏁', __('Completed every level'), '', ''],
            'month' => ['🏅', __('Highest score of the month'), __('Nobody played this month yet.'), __('No monthly prize is chosen: pick one in the game’s settings.')],
        ] as $period => [$icon, $title, $nobody, $noPrize])
            @php
                $winners = $champions->get($period, collect());
            @endphp
            {{-- the running week has its board below: this card is for the weeks that were given a prize --}}
            @continue(in_array($period, ['week', 'done'], true) && $winners->isEmpty())
            <section class="card" data-game-{{ $period }}>
                <h2 class="text-lg font-extrabold">{{ $icon }} {{ $title }}</h2>
                @if (! in_array($period, ['week', 'done'], true))
                    @if ($leaders[$period])
                        <p class="mt-2 text-sm" data-game-leader="{{ $period }}"><span class="font-bold">{{ $leaders[$period]['full_name'] }}</span> <span dir="ltr" class="text-navy-500">{{ $leaders[$period]['phone'] }}</span> · <span class="font-black tabular-nums">{{ $leaders[$period]['score'] }}</span></p>
                    @else
                        <p class="mt-2 text-sm text-navy-500">{{ $nobody }}</p>
                    @endif
                    @if ($settings["game_{$period}_prize_id"] === '')
                        <p class="mt-1 text-xs text-navy-500">{{ $noPrize }}</p>
                    @endif
                @endif
                @foreach ($winners as $champion)
                    <div class="mt-3 border-t border-navy-100 pt-3 text-sm" data-game-champion="{{ $period }}">
                        <p class="text-xs font-semibold text-navy-500" dir="ltr">{{ $period === 'done' ? local_time($champion->created_at, 'Y-m-d') : $champion->period_key }}</p>
                        <p><span class="font-bold">{{ $champion->name }}</span> <span dir="ltr" class="text-navy-500">{{ $champion->phone }}</span>@if ($period !== 'done') · <span class="font-black tabular-nums">{{ $champion->score }}</span>@endif</p>
                        <p class="text-xs text-navy-500">{{ $champion->prize_label }}
                            @if ($champion->coupon) · <span dir="ltr" class="font-bold">{{ $champion->coupon->code }}</span> · {{ $champion->coupon->uses > 0 ? ($champion->coupon->shop_only ? __('handed over') : __('used')) : ($champion->coupon->expires_at && $champion->coupon->expires_at->isPast() ? __('expired') : ($champion->coupon->shop_only ? __('not collected yet') : __('not used yet'))) }} @endif
                        </p>
                    </div>
                @endforeach
            </section>
        @endforeach

        {{-- the week's board, with the mobiles --}}
        <section class="card" data-game-board>
            <h2 class="text-lg font-extrabold">🏆 {{ __('This week’s board') }}</h2>
            @forelse ($board as $i => $row)
                <div class="flex items-center gap-3 border-t border-navy-100 py-2 first:border-t-0">
                    <span class="w-6 shrink-0 text-center font-black">{{ $i + 1 }}</span>
                    <span class="min-w-0 flex-1"><span class="block truncate font-bold">{{ $row['full_name'] }}</span><span class="text-xs text-navy-500" dir="ltr">{{ $row['phone'] }}</span></span>
                    <span class="shrink-0 font-black tabular-nums">{{ $row['score'] }}</span>
                </div>
            @empty
                <p class="mt-2 text-sm text-navy-500">{{ __('Nobody played this week yet.') }}</p>
            @endforelse
            @if ($lastBoard->isNotEmpty())
                <p class="mt-3 border-t border-navy-100 pt-3 text-xs font-semibold text-navy-500">{{ __('Last week’s first:') }}
                    <span class="font-bold text-navy-800">{{ $lastBoard[0]['full_name'] }}</span> <span dir="ltr">{{ $lastBoard[0]['phone'] }}</span> · {{ $lastBoard[0]['score'] }}
                </p>
            @endif
        </section>
    </div>
</div>

<script>
// a prize form shows only the fields its kind uses
document.querySelectorAll('[data-prize-form]').forEach((form) => {
    const kind = form.querySelector('[data-prize-kind]');
    const paint = () => form.querySelectorAll('[data-prize-for]').forEach((box) => { box.hidden = !box.dataset.prizeFor.split(' ').includes(kind.value); });
    kind.addEventListener('change', paint);
    paint();
});
</script>
@endsection
