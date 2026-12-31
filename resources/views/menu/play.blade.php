@extends('layouts.base', ['viteEntries' => ['resources/js/play.js']])
@section('title', __('Play & win') . ' · ' . (tr($settings['brand_name'], $settings['brand_name_en']) ?: tenant()->name))
@section('body_class', 'm-surface-2 m-text')

@php
    $brand = tr($settings['brand_name'], $settings['brand_name_en']) ?: tenant()->name;
    $how = [
        'invade' => __('Drag left and right: the ship fires by itself. Shoot the chickens, collect what they drop and stay away from the eggs.'),
        'run' => __('Swipe left and right to change lane, up to jump and down to slide under the gate. Collect the orders and deliver to the customers.'),
        'catch' => __('Drag left and right to catch what falls. Stay away from the chili: it costs a heart.'),
        'grill' => __('Read the ticket: put a patty on the grill and take it off in the green, then tap the toppings in the ticket’s order. Do not keep the customer waiting.'),
        'caravan' => __('Swipe left and right to steer the camel, and up to jump the rocks and the sand. Collect what the order asks for, and hold ⚡ to run.'),
    ][$kind];
    // a game given to a shop outside the plan sells on its own website and WhatsApp: nothing is collected at a counter
    $counter = \App\Services\Marketing\Games::inPlan();
    $every = \App\Services\Marketing\Games::everyLabel();
    $texts = [
        'go' => __('Go!'), 'score' => __('Points'), 'best' => __('Your best'),
        'prizeRound' => __('Prize round'), 'scoreRound' => __('Playing for the board'),
        'sending' => __('One moment…'), 'failed' => __('Could not reach the restaurant. Check your connection and try again.'),
        'won' => __('You won'), 'how' => __('Type the code when you order from the menu, or show it to the cashier. It works with your mobile number only.'),
        'shop' => __('You collect it in the shop: show this code at the counter with your mobile number. It is not used on an order.'), 'luck' => __('Better luck next time'), 'code' => __('Your code'), 'until' => __('Good until :date', ['date' => '__D__']),
        'completed' => __('You completed every level!'), 'use' => __('Use it now'),
        'useSite' => __('Shop with the discount'), 'howSite' => __('The button opens our website with the discount already in your cart. The code works once.'),
        'useWhatsapp' => __('Send it to us on WhatsApp'), 'howWhatsapp' => __('Send us the code on WhatsApp with your order and the discount is taken off. It works once, with your mobile number.'),
        'scoreOnly' => __('Your score is on this week’s board.'), 'next' => __('Your next prize round: :date', ['date' => '__D__']),
        'rank' => __('You are number :rank this week', ['rank' => '__R__']), 'copied' => __('Copied'),
        'tried' => __('This was a try: nothing was recorded.'),
        'grill' => [
            'raw' => __('Raw!'), 'burnt' => __('Burnt!'), 'late' => __('Too late!'), 'wrong' => __('Not that one!'), 'double' => __('Double order!'), 'level' => __('Level :n'), 'mission' => __('Task'), 'missionDone' => __('Task done!'),
            'missions' => ['perfect' => __(':n patties just right in a row'), 'clean' => __(':n orders in a row without a mistake'), 'happy' => __(':n orders while the customer is happy'), 'cheese' => __(':n cheeseburgers'), 'double' => __('A double order')],
            'patty' => __('Patty'), 'cheese' => __('Cheese'), 'lettuce' => __('Lettuce'), 'tomato' => __('Tomato'), 'onion' => __('Onion'), 'sauce' => __('Sauce'),
            'burger' => __('Classic burger'), 'cheeseburger' => __('Classic cheeseburger'),
        ],
        'caravan' => ['level' => __('Level :n'), 'order' => __('Collect the order'), 'farm' => __('The palm farm'), 'oasis' => __('The oasis'), 'dunes' => __('The dunes'), 'road' => __('The caravan road'), 'market' => __('The valley market'),
            'goods' => ['dates' => __('Valley dates'), 'medjool' => __('Medjool dates'), 'almond' => __('Dates with almonds'), 'cashew' => __('Dates with cashews'), 'walnut' => __('Dates with walnuts'), 'honey' => __('Bee honey'), 'nuts' => __('Honey with nuts'), 'chocolate' => __('Dates with chocolate'), 'gift' => __('The gift box')],
            'box' => __('The gift box is complete!'), 'double' => __('Golden date: double points!'), 'water' => __('A drink of water!')],
        'playOn' => __('Prize round done 🎁 Keep playing!'), 'more' => __('You played on and made :points more points for the board.', ['points' => '__N__']), 'combo' => __('Combo'), 'cold' => __('Cold!'), 'ouch' => __('Ouch!'),
    ];
@endphp

@push('head')
@include('menu.partials.reserve-head', ['settings' => $settings])
<style>
    .play-stage { position: fixed; inset: 0; z-index: 60; background: var(--menu-secondary); color: #fff; display: flex; flex-direction: column; touch-action: none; user-select: none; -webkit-user-select: none; -webkit-touch-callout: none; -webkit-tap-highlight-color: transparent; }
    .play-stage * { user-select: none; -webkit-user-select: none; -webkit-touch-callout: none; }
    .play-stage canvas { flex: 1; min-height: 0; width: 100%; display: block; touch-action: none; }
    .play-hud { display: flex; align-items: center; gap: .75rem; padding: max(.6rem, env(safe-area-inset-top)) .9rem .6rem; font-weight: 900; font-variant-numeric: tabular-nums; }
    .play-count { position: absolute; inset: 0; display: grid; place-items: center; font-size: 6rem; font-weight: 900; pointer-events: none; text-shadow: 0 4px 24px rgba(0,0,0,.4); }
    .play-star { font-size: 2.75rem; line-height: 1; filter: grayscale(1); opacity: .3; }
    .play-star.on { filter: none; opacity: 1; }
    @media (prefers-reduced-motion: no-preference) {
        .play-star.on { animation: play-pop .45s cubic-bezier(.2, 1.6, .4, 1) both; }
        .play-star.on:nth-child(2) { animation-delay: .15s; }
        .play-star.on:nth-child(3) { animation-delay: .3s; }
    }
    @keyframes play-pop { from { transform: scale(.2); opacity: 0; } to { transform: scale(1); opacity: 1; } }
</style>
@endpush

@section('body')
{{--
    «العب واكسب» (Menu\GameController, resources/js/play.js): the restaurant's game. Three screens in one page: the
    start (prizes, name and mobile), the round (a full-screen canvas) and the result (stars, the prize and its code,
    the week's board). The prize comes from the server when the round ends.
--}}
<header class="m-secondary">
    <div class="mx-auto flex max-w-xl items-center gap-3 px-4 py-4">
        @if ($settings['logo'])<img src="/storage/{{ $settings['logo'] }}" alt="" class="size-12 shrink-0 rounded-xl bg-white object-contain p-1">@endif
        <div class="min-w-0 flex-1">
            <h1 class="truncate text-xl font-black">{{ __('Play & win') }}</h1>
            <p class="truncate text-sm text-white/75">{{ $brand }}</p>
        </div>
        <a href="{{ route('menu.show') }}" class="shrink-0 rounded-full border border-white/30 px-3 py-1.5 text-sm font-semibold">{{ __('Menu') }}</a>
    </div>
</header>

<main class="mx-auto max-w-xl space-y-4 px-4 py-5" data-play data-config="{{ json_encode($config + ['texts' => $texts, 'brand' => $brand]) }}">
    {{-- the start --}}
    <div class="space-y-4" data-play-intro>
        <section class="card space-y-2 text-center">
            <p class="text-5xl" aria-hidden="true">{{ ['invade' => '🐔', 'run' => '🏃', 'catch' => '🧺', 'grill' => '🍔', 'caravan' => '🐪'][$kind] }}</p>
            <h2 class="text-2xl font-black">{{ $gameName }}</h2>
            <p class="text-sm m-muted">{{ $how }}</p>
        </section>

        @if ($featured)
            <a href="{{ route('menu.show') }}" class="card flex items-center gap-3" data-play-featured>
                @if ($featured->image)<img src="/storage/{{ $featured->image }}" alt="" class="size-20 shrink-0 rounded-2xl object-cover" loading="lazy">@endif
                <span class="min-w-0 flex-1">
                    <span class="block text-xs font-bold m-muted">{{ __('Item of the week') }}</span>
                    <span class="block truncate text-lg font-black">{{ tr($featured->name, $featured->name_en) }}</span>
                    <span class="block text-sm font-bold m-primary-text">{{ __('See it on the menu') }}</span>
                </span>
            </a>
        @endif

        @if ($try)
            {{-- the owner's try link: no name, no round kept, no prize --}}
            <section class="card space-y-3 text-center" data-play-try>
                <p class="text-sm font-semibold m-muted">{{ __('A try for the restaurant only: nothing is recorded and no prize comes out. Guests do not see this link.') }}</p>
                <button type="button" class="btn-primary min-h-14 w-full text-lg" data-play-start>▶ {{ __('Play now') }}</button>
            </section>
        @elseif ($open)
            <section class="card" data-play-prizes>
                <h2 class="text-lg font-extrabold">🎁 {{ __('What you can win') }}</h2>
                <ul class="m-divide mt-2 divide-y">
                    @foreach ($prizes as $prize)
                        <li class="flex items-center gap-3 py-2.5">
                            <span class="min-w-0 flex-1 font-bold">{{ $prize->displayLabel() }}
                                @if ($prize->shop_only && $counter)<span class="block text-xs font-semibold m-muted">{{ __('Collected in the shop.') }}</span>@endif
                                @if (\App\Http\Controllers\Menu\GameController::condition($prize) !== '')<span class="block text-xs font-semibold m-muted">{{ \App\Http\Controllers\Menu\GameController::condition($prize) }}</span>@endif
                            </span>
                            @if ($prize->min_stars > 0)<span class="shrink-0 text-sm" title="{{ trans_choice('{1} from one star|[2,*] from :count stars', $prize->min_stars, ['count' => $prize->min_stars]) }}" aria-label="{{ trans_choice('{1} from one star|[2,*] from :count stars', $prize->min_stars, ['count' => $prize->min_stars]) }}">{{ str_repeat('⭐', $prize->min_stars) }}</span>@endif
                        </li>
                    @endforeach
                </ul>
                <p class="mt-2 text-xs m-muted">{{ __('One prize round :every for each mobile number. The better you play in its :seconds seconds, the better the prizes you can get. When they are up you play on for the board.', ['every' => $every, 'seconds' => $config['seconds']]) }}</p>
                @if ($finishPrize)
                    <p class="m-primary mt-3 rounded-2xl px-3 py-2 text-center text-sm font-extrabold" data-play-finish-prize>🏁 {{ __('Complete every level and win: :prize', ['prize' => $finishPrize->displayLabel()]) }}
                        <span class="block text-xs font-semibold opacity-90">{{ __('Once for each mobile. Your phone remembers the level you reached.') }}</span>
                    </p>
                @endif
                @if ($dayPrize)
                    <p class="m-primary mt-3 rounded-2xl px-3 py-2 text-center text-sm font-extrabold" data-play-day>🥇 {{ __('Highest score of the day wins: :prize', ['prize' => $dayPrize->displayLabel()]) }}
                        @if ($dayPrize->shop_only && $counter)<span class="block text-xs font-semibold opacity-90">{{ __('Collected in the shop.') }}</span>@endif
                        @if ($dayLeader)<span class="block text-xs font-semibold opacity-90" data-play-day-leader>{{ __('In the lead today: :name with :score', ['name' => $dayLeader['name'], 'score' => $dayLeader['score']]) }}</span>@endif
                        <span class="block text-xs font-semibold opacity-90">{{ __('A new winner every day: one daily prize for each mobile in :days days.', ['days' => \App\Services\Marketing\Games::DAY_WINNER_REST]) }}</span>
                    </p>
                @endif
                @if ($monthPrize)
                    <p class="m-primary mt-3 rounded-2xl px-3 py-2 text-center text-sm font-extrabold" data-play-month>🏅 {{ __('Highest score of the month wins: :prize', ['prize' => $monthPrize->displayLabel()]) }}
                        @if ($monthLeader)<span class="block text-xs font-semibold opacity-90">{{ __('In the lead: :name with :score', ['name' => $monthLeader['name'], 'score' => $monthLeader['score']]) }}</span>@endif
                    </p>
                @endif
                @if ($weekPrize)
                    <p class="m-primary mt-3 rounded-2xl px-3 py-2 text-center text-sm font-extrabold" data-play-week>🏆 {{ __('First of the week: :prize', ['prize' => $weekPrize->displayLabel()]) }}
                        @if ($weekPrize->shop_only && $counter)<span class="block text-xs font-semibold opacity-90">{{ __('Collected in the shop.') }}</span>@endif
                    </p>
                @elseif ($settings['game_top_prize'] !== '')
                    <p class="m-primary mt-3 rounded-2xl px-3 py-2 text-center text-sm font-extrabold" data-play-top>🏆 {{ __('First of the week: :prize', ['prize' => $settings['game_top_prize']]) }}</p>
                @endif
            </section>

            <form class="card space-y-4" data-play-form novalidate>
                <label class="block">
                    <span class="field-label">{{ __('Your name') }}</span>
                    <input class="field" name="name" required minlength="2" maxlength="60" autocomplete="name">
                </label>
                <label class="block">
                    <span class="field-label">{{ __('Mobile number') }}</span>
                    <input class="field" name="phone" required maxlength="20" inputmode="tel" dir="ltr" placeholder="01xxxxxxxxx" autocomplete="tel">
                    <span class="mt-1 block text-xs m-muted">{{ __('Your prize is kept on this number: you use it with it.') }}</span>
                </label>
                <label class="flex items-start gap-2 text-sm">
                    <input type="checkbox" name="consent" value="1" class="mt-0.5 size-5 shrink-0">
                    <span>{{ __('Send me :brand’s offers on WhatsApp.', ['brand' => $brand]) }}</span>
                </label>
                <p class="field-error" data-play-error hidden></p>
                <button class="btn-primary min-h-14 w-full text-lg" data-play-start>▶ {{ __('Play now') }}</button>
            </form>
        @else
            <section class="card text-center" data-play-closed>
                <p class="text-lg font-extrabold">{{ __('All the prizes are gone for now.') }}</p>
                <p class="mt-1 text-sm m-muted">{{ __('Come back soon: new prizes are on the way.') }}</p>
            </section>
        @endif
    </div>

    {{-- the result --}}
    <div class="space-y-4" data-play-result hidden>
        <section class="card space-y-3 text-center">
            <div class="flex justify-center gap-2" data-play-stars aria-hidden="true"><span class="play-star">⭐</span><span class="play-star">⭐</span><span class="play-star">⭐</span></div>
            <p class="text-4xl font-black tabular-nums"><span data-play-score>0</span> <span class="text-base font-bold m-muted">{{ __('Points') }}</span></p>
            <p class="text-sm font-semibold m-muted" data-play-more hidden></p>
            <p class="text-sm font-semibold m-muted" data-play-rank hidden></p>
        </section>
        <section class="card space-y-3 text-center" data-play-prize hidden>
            <p class="text-sm font-bold m-muted" data-play-prize-head></p>
            <p class="text-2xl font-black" data-play-prize-label></p>
            <div data-play-code-box hidden>
                <button type="button" class="m-surface-2 m-border mx-auto block rounded-2xl border-2 border-dashed px-5 py-3 text-2xl font-black tracking-widest" dir="ltr" data-play-code></button>
                <p class="mt-2 text-xs m-muted" data-play-until></p>
                <p class="mt-1 text-xs m-muted" data-play-how>{{ __('Type the code when you order from the menu, or show it to the cashier. It works with your mobile number only.') }}</p>
                <a class="btn-primary mt-3 min-h-12 w-full" data-play-use>{{ __('Use it now') }}</a>
            </div>
        </section>
        <p class="card text-center text-sm font-semibold" data-play-note hidden></p>
        @if ($featured)
            <a href="{{ route('menu.show') }}" class="card flex items-center gap-3" data-play-featured>
                @if ($featured->image)<img src="/storage/{{ $featured->image }}" alt="" class="size-20 shrink-0 rounded-2xl object-cover" loading="lazy">@endif
                <span class="min-w-0 flex-1">
                    <span class="block text-xs font-bold m-muted">{{ __('Item of the week') }}</span>
                    <span class="block truncate text-lg font-black">{{ tr($featured->name, $featured->name_en) }}</span>
                    <span class="block text-sm font-bold m-primary-text">{{ __('See it on the menu') }}</span>
                </span>
            </a>
        @endif
        @if ($kind === 'caravan' && $site)
            <a href="{{ $site }}" target="_blank" rel="noopener" class="card block space-y-2 text-center" data-play-site>
                <span class="flex justify-center gap-2" aria-hidden="true">
                    @foreach (['medjool', 'almond', 'honey', 'gift'] as $picture)<img src="/img/games/caravan/{{ $picture }}.webp" alt="" class="size-16 object-contain" loading="lazy" width="64" height="64">@endforeach
                </span>
                <span class="block font-black">{{ __('What you collected is on our website') }}</span>
                <span class="block text-sm font-bold m-primary-text">{{ __('Shop now') }}</span>
            </a>
        @endif
        <button type="button" class="btn-primary min-h-14 w-full text-lg" data-play-again>🔁 {{ $try ? __('Play again') : __('Play again for the board') }}</button>
        <a href="{{ route('menu.show') }}" class="btn-ghost min-h-12 w-full">{{ __('Back to the menu') }}</a>
    </div>

    {{-- the week's board --}}
    <section class="card" data-play-board @if ($try && $board->isEmpty()) hidden @endif>
        <h2 class="text-lg font-extrabold">🏆 {{ __('This week’s board') }}</h2>
        <ol class="m-divide mt-2 divide-y" data-play-board-list>
            @if ($board->isEmpty())<li class="py-2 text-sm m-muted">{{ __('Nobody played this week yet: the first place is yours.') }}</li>@endif
            @foreach ($board as $i => $row)
                <li class="flex items-center gap-3 py-2"><span class="w-6 shrink-0 text-center font-black">{{ $i + 1 }}</span><span class="min-w-0 flex-1 truncate font-bold">{{ $row['name'] }}</span><span class="shrink-0 font-black tabular-nums">{{ $row['score'] }}</span></li>
            @endforeach
        </ol>
    </section>
</main>

{{-- the round --}}
<div class="play-stage" data-play-stage hidden>
    <div class="play-hud">
        <span class="text-2xl" data-play-hud-score>0</span>
        <span class="rounded-full bg-white/15 px-2 py-0.5 text-xs" data-play-hud-combo hidden></span>
        <span class="flex-1 text-center text-xs font-bold text-white/70" data-play-hud-mode></span>
        <span class="text-lg" data-play-hud-hearts aria-hidden="true"></span>
        <span class="min-w-12 rounded-full bg-white/15 px-2 py-0.5 text-center text-lg" data-play-hud-time></span>
        <button type="button" class="grid size-10 place-items-center rounded-full bg-white/15 text-lg" data-play-mute aria-label="{{ __('Sound') }}">🔊</button>
    </div>
    <canvas data-play-canvas></canvas>
    <div class="play-count" data-play-count hidden></div>
</div>
@endsection
