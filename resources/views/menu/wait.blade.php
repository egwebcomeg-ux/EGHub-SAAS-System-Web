@extends('layouts.base')
@section('title', __('Waiting list') . ' · ' . (tr($settings['brand_name'], $settings['brand_name_en']) ?: tenant()->name))
@section('body_class', 'm-surface-2 m-text')

@php
    $brand = tr($settings['brand_name'], $settings['brand_name_en']) ?: tenant()->name;
@endphp

@push('head')
@include('menu.partials.reserve-head', ['settings' => $settings])
@endpush

@section('body')
{{-- The waiting list at the door (Menu\WaitlistController): the QR at the entrance opens this; name, mobile, how many. --}}
<header class="m-secondary">
    <div class="mx-auto flex max-w-xl items-center gap-3 px-4 py-4">
        @if ($settings['logo'])<img src="/storage/{{ $settings['logo'] }}" alt="" class="size-12 shrink-0 rounded-xl bg-white object-contain p-1">@endif
        <div class="min-w-0 flex-1">
            <h1 class="truncate text-xl font-black">{{ __('Waiting list') }}</h1>
            <p class="truncate text-sm text-white/75">{{ $brand }}</p>
        </div>
        <a href="{{ route('menu.show') }}" class="shrink-0 rounded-full border border-white/30 px-3 py-1.5 text-sm font-semibold">{{ __('Menu') }}</a>
    </div>
</header>

<main class="mx-auto max-w-xl space-y-4 px-4 py-5">
    <p class="card text-center text-lg font-extrabold" data-wait-count>
        {{ $waiting === 0 ? __('Nobody is waiting right now.') : __('Waiting now: :count', ['count' => $waiting]) }}
    </p>

    <form method="post" action="{{ route('menu.wait.store') }}" class="card space-y-4" data-wait-form>
        @csrf
        <p class="text-sm m-muted">{{ __('Put your name down and keep the next page open: it shows your place in line and rings when your table is ready.') }}</p>
        @if ($branches->count() > 1)
            <label class="block">
                <span class="field-label">{{ __('Branch') }}</span>
                <select class="field" name="branch_id">
                    @foreach ($branches as $b)
                        <option value="{{ $b->id }}" @selected($b->id === $branch->id)>{{ tr($b->name, $b->name_en) }}</option>
                    @endforeach
                </select>
            </label>
        @else
            <input type="hidden" name="branch_id" value="{{ $branch->id }}">
        @endif
        <label class="block">
            <span class="field-label">{{ __('Your name') }}</span>
            <input class="field" name="name" value="{{ old('name') }}" required maxlength="100" autocomplete="name">
            @error('name')<div class="field-error">{{ $message }}</div>@enderror
        </label>
        <label class="block">
            <span class="field-label">{{ __('Mobile number') }}</span>
            <input class="field" name="phone" value="{{ old('phone') }}" required maxlength="20" inputmode="tel" dir="ltr" placeholder="01xxxxxxxxx" autocomplete="tel">
            @error('phone')<div class="field-error">{{ $message }}</div>@enderror
        </label>
        <label class="block">
            <span class="field-label">{{ __('Guests') }}</span>
            <select class="field" name="party_size">
                @for ($n = 1; $n <= $maxParty; $n++)
                    <option value="{{ $n }}" @selected((int) old('party_size', 2) === $n)>{{ $n }}</option>
                @endfor
            </select>
        </label>
        <button class="btn-primary min-h-14 w-full text-lg">{{ __('Put my name down') }}</button>
    </form>
</main>
@endsection
