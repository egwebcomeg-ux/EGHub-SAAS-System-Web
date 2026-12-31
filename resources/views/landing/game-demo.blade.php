@extends('layouts.landing')
@section('title', __('Try your restaurant’s game | EgHub'))
@section('description', __('Type the name of your restaurant or café, pick its colour and play a 3D game with your name on it right away. This is what your guests play to win a voucher for their next order. No sign-up.'))
@section('canonical', route('tools.game'))

@php
    $how = [
        'invade' => __('Drag left and right: the ship fires by itself. Shoot the chickens, collect what they drop and stay away from the eggs.'),
        'run' => __('Swipe left and right to change lane, up to jump and down to slide under the gate. Collect the orders and deliver to the customers.'),
        'catch' => __('Drag left and right to catch what falls. Stay away from the chili: it costs a heart.'),
    ];
    $texts = [
        'go' => __('Go!'), 'score' => __('Points'), 'best' => __('Your best'),
        'prizeRound' => __('Prize round'), 'scoreRound' => __('Playing for the board'),
        'sending' => __('One moment…'), 'failed' => '', 'won' => '', 'luck' => '', 'code' => '', 'until' => '', 'scoreOnly' => '', 'next' => '', 'rank' => '', 'copied' => '',
        'tried' => __('This is how :name’s guests play. With EgHub the round ends in a voucher for their next order.', ['name' => $name]),
        'playOn' => __('Prize round done 🎁 Keep playing!'), 'more' => __('You played on and made :points more points for the board.', ['points' => '__N__']),
        'combo' => __('Combo'), 'cold' => __('Cold!'), 'ouch' => __('Ouch!'),
    ];
    $link = fn (array $change) => route('tools.game', array_filter(['name' => $name, 'colour' => $colour, 'kind' => $kind, 'game' => $game, ...$change]));
@endphp

@push('head')
    @if ($ready)
        <meta name="robots" content="noindex">
        @vite('resources/js/play.js')
    @endif
    <style>
        :root { --menu-accent: {{ $colour }}; --menu-accent-text: {{ $onColour }}; --menu-secondary: #0A2540; }
        .play-stage { position: fixed; inset: 0; z-index: 60; background: var(--menu-secondary); color: #fff; display: flex; flex-direction: column; touch-action: none; user-select: none; -webkit-user-select: none; -webkit-touch-callout: none; -webkit-tap-highlight-color: transparent; }
        .play-stage * { user-select: none; -webkit-user-select: none; -webkit-touch-callout: none; }
        .play-stage canvas { flex: 1; min-height: 0; width: 100%; display: block; touch-action: none; }
        .play-hud { display: flex; align-items: center; gap: .75rem; padding: max(.6rem, env(safe-area-inset-top)) .9rem .6rem; font-weight: 900; font-variant-numeric: tabular-nums; }
        .play-count { position: absolute; inset: 0; display: grid; place-items: center; font-size: 6rem; font-weight: 900; pointer-events: none; text-shadow: 0 4px 24px rgba(0,0,0,.4); }
        .play-star { font-size: 2.75rem; line-height: 1; filter: grayscale(1); opacity: .3; }
        .play-star.on { filter: none; opacity: 1; }
        .demo-swatch:has(input:checked) { outline: 3px solid var(--eg-navy, #1E2D4F); outline-offset: 3px; }
        .demo-swatch:has(input:focus-visible) { outline: 3px solid var(--eg-orange, #E8642C); outline-offset: 3px; }
        .demo-pick:has(input:checked) { border-color: var(--eg-navy, #1E2D4F); background: var(--eg-navy, #1E2D4F); color: #fff; }
    </style>
@endpush

@section('page')
{{--
    «جرّب لعبة مطعمك» (Platform\GameDemoController): the form builds a link with the name, the colour, the kind and the
    game in it; with a name in the link the page is the guest's game page in its try mode (resources/js/play.js): the
    start, the round on a full-screen canvas, and the result with the invitation to sign up.
--}}
<section data-hero class="lp-hero">
    <div class="mx-auto max-w-2xl px-4 pt-8 pb-6 text-center sm:px-6 lg:pt-12">
        <h1 class="text-[1.9rem] leading-[1.3] font-black tracking-tight sm:text-5xl sm:leading-[1.2]">{{ __('Try your restaurant’s game') }}</h1>
        <p class="lp-lead mx-auto mt-3 max-w-xl">{{ __('Type your place’s name and play it now. Your guests play the same game and win a voucher for their next order.') }}</p>
    </div>
</section>

<section class="pb-12" aria-label="{{ __('Try your restaurant’s game') }}">
    <div class="mx-auto max-w-xl space-y-4 px-4 sm:px-6">
        @if ($ready)
            <div class="scroll-mt-28 space-y-4" id="play" data-play data-config="{{ json_encode($config + ['texts' => $texts], JSON_UNESCAPED_UNICODE) }}">
                {{-- the start --}}
                <div class="rounded-3xl border border-navy-100 bg-white p-5 text-center sm:p-6" data-play-intro>
                    <p class="text-sm font-bold text-navy-600">{{ $games[$game] }}</p>
                    <h2 class="mt-1 text-2xl font-black break-words" data-demo-name>{{ __(':name’s game is ready', ['name' => $name]) }}</h2>
                    <p class="mt-2 text-sm text-navy-600">{{ $how[$game] }}</p>
                    <div class="mt-4" data-play-try>
                        <button type="button" class="btn-primary min-h-14 w-full text-lg" data-play-start>{{ __('Play now') }}</button>
                    </div>
                    <ul class="mt-4 flex flex-wrap justify-center gap-2" aria-label="{{ __('The game') }}">
                        @foreach ($games as $key => $label)
                            <li><a href="{{ $link(['game' => $key]) }}#play" @class(['inline-flex min-h-11 items-center rounded-full border px-4 text-sm font-bold', 'border-navy-800 bg-navy-800 text-white' => $key === $game, 'border-navy-200 bg-white text-navy-700 hover:bg-navy-50' => $key !== $game]) @if ($key === $game) aria-current="true" @endif data-demo-game="{{ $key }}">{{ $label }}</a></li>
                        @endforeach
                    </ul>
                </div>

                {{-- the result --}}
                <div class="space-y-4" data-play-result hidden>
                    <div class="rounded-3xl border border-navy-100 bg-white p-5 text-center sm:p-6">
                        <div class="flex justify-center gap-2" data-play-stars aria-hidden="true"><span class="play-star">⭐</span><span class="play-star">⭐</span><span class="play-star">⭐</span></div>
                        <p class="mt-2 text-4xl font-black tabular-nums"><span data-play-score>0</span> <span class="text-base font-bold text-navy-600">{{ __('Points') }}</span></p>
                        <p class="mt-1 text-sm font-semibold text-navy-600" data-play-more hidden></p>
                        <p hidden data-play-rank></p>
                        <p class="mt-3 text-base font-bold" data-play-note hidden></p>
                    </div>
                    <div class="rounded-3xl bg-navy-800 p-5 text-center text-white sm:p-6" data-demo-invite>
                        <h2 class="text-xl font-black">{{ __('Want it for your guests, with real prizes?') }}</h2>
                        <p class="mt-2 text-sm text-white/80">{{ __('You choose the game and the prizes. Every guest who plays leaves a name and a mobile, and comes back to use the voucher.') }}</p>
                        <a href="{{ route('register') }}" class="btn-primary mt-4 min-h-14 w-full text-lg" data-demo-register>{{ __('Start free') }}</a>
                    </div>
                    <button type="button" class="btn-ghost min-h-12 w-full" data-play-again>{{ __('Play again') }}</button>
                </div>
                <div hidden data-play-prize><span data-play-prize-head></span><span data-play-prize-label></span><span data-play-code-box><span data-play-code></span><span data-play-until></span><a data-play-use></a></span></div>
                <div hidden data-play-board><ol data-play-board-list></ol></div>
            </div>
        @endif

        {{-- the name, the colour, the kind and the game: a plain GET form, so the answer is a link that can be sent --}}
        <form method="get" action="{{ route('tools.game') }}#play" class="space-y-5 rounded-3xl border border-navy-100 bg-white p-5 sm:p-6" data-demo-form>
            @if ($ready)<h2 class="text-lg font-extrabold">{{ __('Another name or another look') }}</h2>@endif
            <label class="block">
                <span class="field-label">{{ __('The name of your restaurant or café') }}</span>
                <input class="field" name="name" value="{{ $name }}" required maxlength="{{ \App\Http\Controllers\Platform\GameDemoController::NAME_LENGTH }}" autocomplete="organization" placeholder="{{ __('For example: Koshary El-Omda') }}">
            </label>
            <fieldset>
                <legend class="field-label">{{ __('Its colour') }}</legend>
                <div class="flex flex-wrap gap-3">
                    @foreach (\App\Http\Controllers\Platform\GameDemoController::COLOURS as $swatch)
                        <label class="demo-swatch size-11 cursor-pointer rounded-full" style="background: {{ $swatch }}">
                            <input type="radio" name="colour" value="{{ $swatch }}" class="sr-only" @checked($swatch === $colour) aria-label="{{ $swatch }}">
                        </label>
                    @endforeach
                </div>
            </fieldset>
            <fieldset>
                <legend class="field-label">{{ __('Kind of business') }}</legend>
                <div class="flex flex-wrap gap-2">
                    @foreach (['restaurant' => __('Restaurant'), 'cafe' => __('Café')] as $key => $label)
                        <label class="demo-pick inline-flex min-h-11 cursor-pointer items-center rounded-full border border-navy-200 px-4 text-sm font-bold has-[:focus-visible]:outline has-[:focus-visible]:outline-2">
                            <input type="radio" name="kind" value="{{ $key }}" class="sr-only" @checked($key === $kind)> {{ $label }}
                        </label>
                    @endforeach
                </div>
            </fieldset>
            <fieldset>
                <legend class="field-label">{{ __('The game') }}</legend>
                <div class="flex flex-wrap gap-2">
                    @foreach ($games as $key => $label)
                        <label class="demo-pick inline-flex min-h-11 cursor-pointer items-center rounded-full border border-navy-200 px-4 text-sm font-bold has-[:focus-visible]:outline has-[:focus-visible]:outline-2">
                            <input type="radio" name="game" value="{{ $key }}" class="sr-only" @checked($key === $game)> {{ $label }}
                        </label>
                    @endforeach
                </div>
            </fieldset>
            <button class="{{ $ready ? 'btn-ghost' : 'btn-primary' }} min-h-14 w-full text-lg">{{ $ready ? __('Change it') : __('Make my game') }}</button>
            <p class="text-center text-xs text-navy-600">{{ __('No sign-up, and nothing you type is kept.') }}</p>
        </form>
    </div>
</section>

@if ($ready)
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
@endif
@endsection
