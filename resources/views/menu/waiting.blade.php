@extends('layouts.base')
@section('title', __('Waiting list') . ' · ' . (tr($settings['brand_name'], $settings['brand_name_en']) ?: tenant()->name))
@section('body_class', 'm-surface-2 m-text')

@php
    $brand = tr($settings['brand_name'], $settings['brand_name_en']) ?: tenant()->name;
    $open = in_array($state['status'], \App\Models\WaitlistEntry::OPEN, true);
@endphp

@push('head')
@include('menu.partials.reserve-head', ['settings' => $settings])
<style>
    .wl-called { background: var(--menu-accent); color: var(--menu-accent-text); }
    @media (prefers-reduced-motion: no-preference) { .wl-called [data-bell] { display: inline-block; animation: wl-ring 1s ease-in-out infinite; } }
    @keyframes wl-ring { 0%, 100% { transform: rotate(0); } 25% { transform: rotate(-18deg); } 75% { transform: rotate(18deg); } }
</style>
@endpush

@section('body')
{{--
    A party's own page on the waiting list (Menu\WaitlistController): its place in line, asked again every few seconds;
    when staff call it the page turns to the restaurant's colour, chimes and vibrates. The sound needs one tap first
    (phones only play it after a tap), so the "test the sound" button comes first.
--}}
<header class="m-secondary">
    <div class="mx-auto flex max-w-xl items-center gap-3 px-4 py-4">
        @if ($settings['logo'])<img src="/storage/{{ $settings['logo'] }}" alt="" class="size-12 shrink-0 rounded-xl bg-white object-contain p-1">@endif
        <div class="min-w-0 flex-1">
            <h1 class="truncate text-xl font-black">{{ __('Waiting list') }}</h1>
            <p class="truncate text-sm text-white/75">{{ $brand }}@if ($entry->branch) · {{ tr($entry->branch->name, $entry->branch->name_en) }}@endif</p>
        </div>
    </div>
</header>

<main class="mx-auto max-w-xl space-y-4 px-4 py-5" data-waiting-page data-state-url="{{ route('menu.wait.state', $entry->token) }}" data-status="{{ $state['status'] }}">
    <section @class(['card space-y-3 text-center', 'wl-called' => $state['status'] === 'called']) aria-live="polite" data-wait-card>
        <div class="text-5xl" aria-hidden="true" data-bell>{{ $state['status'] === 'called' ? '🔔' : ($state['status'] === 'waiting' ? '⏳' : '✓') }}</div>
        <h2 class="text-3xl font-black" data-headline>{{ $state['headline'] }}</h2>
        <p class="text-base font-semibold opacity-80" data-hint @if ($state['hint'] === '') hidden @endif>{{ $state['hint'] }}</p>
        <dl class="grid grid-cols-2 gap-3 text-start text-sm m-text">
            <div class="rounded-xl m-surface-2 p-3"><dt class="m-muted">{{ __('Name') }}</dt><dd class="truncate text-lg font-extrabold">{{ $entry->name }}</dd></div>
            <div class="rounded-xl m-surface-2 p-3"><dt class="m-muted">{{ __('Guests') }}</dt><dd class="text-lg font-extrabold">{{ $entry->party_size }}</dd></div>
        </dl>
    </section>

    <section class="space-y-3" data-wait-tools @if (! $open) hidden @endif>
        <button type="button" class="btn-primary min-h-14 w-full text-lg" data-test-sound>🔔 {{ __('Test the sound') }}</button>
        <p class="rounded-2xl m-surface-2 p-4 text-sm leading-relaxed m-muted">{{ __('Turn the volume up, tap “Test the sound” once and leave this page open.') }}</p>
        <form method="post" action="{{ route('menu.wait.leave', $entry->token) }}" onsubmit="return confirm(@js(__('Take your name off the list?')))">
            @csrf
            <button class="w-full rounded-2xl border border-red-200 m-surface py-3 font-bold text-red-600" data-wait-leave>{{ __('Take my name off the list') }}</button>
        </form>
    </section>

    <a href="{{ route('menu.show') }}" class="btn-ghost w-full">{{ __('Look at the menu while you wait') }}</a>
</main>

<script>
(() => {
    const page = document.querySelector('[data-waiting-page]');
    const card = page.querySelector('[data-wait-card]');
    let status = page.dataset.status;
    let audio = null;
    let ringing = null;
    const chime = () => {
        if (!audio) return;
        [880, 1175, 1568].forEach((freq, i) => {
            const osc = audio.createOscillator();
            const gain = audio.createGain();
            osc.frequency.value = freq;
            gain.gain.setValueAtTime(0.0001, audio.currentTime + i * 0.22);
            gain.gain.exponentialRampToValueAtTime(0.5, audio.currentTime + i * 0.22 + 0.03);
            gain.gain.exponentialRampToValueAtTime(0.0001, audio.currentTime + i * 0.22 + 0.2);
            osc.connect(gain).connect(audio.destination);
            osc.start(audio.currentTime + i * 0.22);
            osc.stop(audio.currentTime + i * 0.22 + 0.22);
        });
        navigator.vibrate?.([300, 150, 300]);
    };
    const unlock = () => {
        try { audio = audio || new (window.AudioContext || window.webkitAudioContext)(); audio.resume?.(); } catch {}
    };
    page.querySelector('[data-test-sound]')?.addEventListener('click', () => { unlock(); chime(); });
    document.addEventListener('click', unlock, { once: true });
    const show = (s) => {
        page.querySelector('[data-headline]').textContent = s.headline;
        const hint = page.querySelector('[data-hint]');
        hint.textContent = s.hint;
        hint.hidden = s.hint === '';
        page.querySelector('[data-bell]').textContent = s.status === 'called' ? '🔔' : s.status === 'waiting' ? '⏳' : '✓';
        card.classList.toggle('wl-called', s.status === 'called');
        page.querySelector('[data-wait-tools]').hidden = !['waiting', 'called'].includes(s.status);
        if (s.status === 'called' && !ringing) { chime(); ringing = setInterval(chime, 4000); }
        if (s.status !== 'called' && ringing) { clearInterval(ringing); ringing = null; }
        status = s.status;
    };
    if (status === 'called') show({ status, headline: page.querySelector('[data-headline]').textContent, hint: page.querySelector('[data-hint]').textContent });
    const poll = async () => {
        if (!['waiting', 'called'].includes(status)) return;
        try {
            const res = await fetch(page.dataset.stateUrl, { headers: { Accept: 'application/json' }, cache: 'no-store' });
            if (res.ok) show(await res.json());
        } catch {}
        setTimeout(poll, 8000);
    };
    setTimeout(poll, 8000);
})();
</script>
@endsection
