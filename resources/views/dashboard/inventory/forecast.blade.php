@extends('layouts.dashboard')
@section('title', __('Prep forecast'))

@section('content')
{{-- What to get ready for a coming day (App\Services\Inventory\Forecast): the same weekday of the last weeks, averaged. --}}
@php
    $qty = fn ($n) => rtrim(rtrim(number_format((float) $n, 3, '.', ''), '0'), '.') ?: '0';
    $unit = fn ($i) => (\App\Models\Ingredient::UNITS[$i->unit] ?? [$i->unit, $i->unit])[app()->getLocale() === 'en' ? 1 : 0];
    $dayName = fn ($d) => $d->locale(app()->getLocale())->translatedFormat('l j/n');
    $short = collect($ingredients)->where('short', '>', 0);
@endphp
<x-dash.page-header :title="__('Prep forecast')" :help="__('What to get ready for a coming day, from your own sales: the average of the same weekday in the last :n weeks. It is an average of real days, so a holiday or an offer can still change the day.', ['n' => \App\Services\Inventory\Forecast::WEEKS])" />
@include('dashboard.inventory.tabs')

<form class="mb-3 flex flex-wrap items-end gap-2">
    <div>
        <label class="field-label" for="fc-day">{{ __('Day') }}</label>
        <select class="field min-h-9 py-0" id="fc-day" name="day" onchange="this.form.submit()">
            @foreach ($choices as $choice)
                <option value="{{ $choice->toDateString() }}" @selected($choice->equalTo($day))>{{ $dayName($choice) }}</option>
            @endforeach
        </select>
    </div>
</form>

@if ($days === [])
    <p class="card text-navy-500" data-forecast-empty>{{ __('No sales yet on this weekday in the last :n weeks, so there is nothing to average.', ['n' => \App\Services\Inventory\Forecast::WEEKS]) }}</p>
@else
    <p class="muted mb-3" data-forecast-days>{{ __('Averaged from:') }} {{ collect($days)->map($dayName)->implode(app()->getLocale() === 'ar' ? '، ' : ', ') }}</p>

    @if ($short->isNotEmpty())
        <p class="mb-4 rounded-xl bg-red-50 p-3 text-sm font-semibold text-red-700" data-forecast-short>
            {{ __('Not enough on the shelf for :day:', ['day' => $dayName($day)]) }}
            {{ $short->map(fn ($r) => $r['ingredient']->name . ' (' . $qty($r['short']) . ' ' . $unit($r['ingredient']) . ')')->implode(app()->getLocale() === 'ar' ? '، ' : ', ') }}
        </p>
    @endif

    <div class="grid gap-4 xl:grid-cols-2">
        <section class="card overflow-x-auto" data-forecast-items>
            <h2 class="section-title mb-2">{{ __('Portions to expect') }}</h2>
            <table class="table-base">
                <thead><tr><th>{{ __('Item') }}</th><th>{{ __('Expect') }}</th><th>{{ __('Sold on those days') }}</th></tr></thead>
                <tbody>
                @foreach ($items as $r)
                    <tr>
                        <td class="font-semibold">{{ $r['name'] }}</td>
                        <td class="text-lg font-extrabold">{{ $r['expected'] }}</td>
                        <td class="text-sm text-navy-500" dir="ltr">{{ implode(' · ', $r['past']) }}</td>
                    </tr>
                @endforeach
                </tbody>
            </table>
        </section>

        <section class="card overflow-x-auto" data-forecast-ingredients>
            <h2 class="section-title mb-2">{{ __('Ingredients it takes') }}</h2>
            <table class="table-base">
                <thead><tr><th>{{ __('Ingredient') }}</th><th>{{ __('Needed') }}</th><th>{{ __('On the shelf') }}</th><th>{{ __('To buy') }}</th></tr></thead>
                <tbody>
                @forelse ($ingredients as $r)
                    <tr>
                        <td class="font-semibold">{{ $r['ingredient']->name }}</td>
                        <td dir="ltr">{{ $qty($r['expected']) }} {{ $unit($r['ingredient']) }}</td>
                        <td dir="ltr">{{ $qty($r['stock']) }}</td>
                        <td @class(['font-bold', 'text-red-600' => $r['short'] > 0, 'text-emerald-700' => $r['short'] <= 0]) dir="ltr">{{ $r['short'] > 0 ? $qty($r['short']) . ' ' . $unit($r['ingredient']) : '✓' }}</td>
                    </tr>
                @empty
                    <tr><td colspan="4" class="py-6 text-center text-navy-500">{{ __('No recipe usage on those days. Add recipes so each order takes its ingredients.') }}</td></tr>
                @endforelse
                </tbody>
            </table>
            @if ($short->isNotEmpty())
                <a href="{{ route('dash.inventory.purchases.create') }}" class="btn-primary mt-3">{{ __('New purchase') }}</a>
            @endif
        </section>
    </div>
@endif
@endsection
