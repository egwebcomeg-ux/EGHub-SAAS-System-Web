@extends('layouts.admin')
@section('title', __('Restaurants') . ' · EgHub Admin')

@section('content')
@php
    $f = $filters;
    $en = app()->getLocale() === 'en';
    // the chips keep every other filter and change only the business type (back to page 1)
    $chipUrl = fn (string $type) => route('admin.tenants', array_filter([...collect($f)->except('type')->all(), 'type' => $type], fn ($v) => $v !== '' && $v !== 'newest'));
    $allCount = array_sum($typeCounts);
    // the same for the plan chips
    $planUrl = fn (string $plan) => route('admin.tenants', array_filter([...collect($f)->except('plan')->all(), 'plan' => $plan], fn ($v) => $v !== '' && $v !== 'newest'));
    $chip = 'inline-flex min-h-10 shrink-0 items-center gap-1.5 rounded-full border px-3.5 text-sm font-semibold';
    $chipOn = 'border-navy-800 bg-navy-800 text-white';
    $chipOff = 'border-navy-200 bg-white text-navy-700 hover:bg-navy-50';
@endphp
<div class="mb-4 flex flex-wrap items-center justify-between gap-3">
    <div>
        <h1 class="page-title">{{ __('Restaurants') }}</h1>
        <p class="muted">{{ __(':count restaurants', ['count' => number_format($tenants->total())]) }}</p>
    </div>
    <div class="flex flex-wrap gap-2">
        {{-- the same search, filters and sort as the list --}}
        <a href="{{ route('admin.tenants.export', array_filter($f, fn ($v) => $v !== '' && $v !== 'newest')) }}" class="btn-ghost" data-tenants-export>{{ __('Export CSV') }}</a>
        @if (auth('admin')->user()->allows('tenants.manage'))
            <a href="{{ route('admin.tenants.create') }}" class="btn-primary">{{ __('New restaurant') }}</a>
        @endif
    </div>
</div>

{{-- plans: the places on each plan among those that match the other filters --}}
<nav class="-mx-1 mb-2 flex gap-2 overflow-x-auto px-1 pb-1" aria-label="{{ __('Plan') }}" data-plan-chips>
    <a href="{{ $planUrl('') }}" @class([$chip, $chipOn => $f['plan'] === '', $chipOff => $f['plan'] !== ''])>
        {{ __('All plans') }} <span class="tabular-nums opacity-80">{{ number_format(array_sum($planCounts)) }}</span>
    </a>
    @foreach ($plans as $p)
        <a href="{{ $planUrl($p->code) }}" data-plan-chip="{{ $p->code }}" @class([$chip, $chipOn => $f['plan'] === $p->code, $chipOff => $f['plan'] !== $p->code])>
            {{ $p->displayName() }} <span class="tabular-nums opacity-80">{{ number_format($planCounts[$p->code] ?? 0) }}</span>
        </a>
    @endforeach
</nav>

{{-- business types: how many places of each match the other filters --}}
<nav class="-mx-1 mb-3 flex gap-2 overflow-x-auto px-1 pb-1" aria-label="{{ __('Business type') }}" data-type-chips>
    <a href="{{ $chipUrl('') }}" @class(['inline-flex min-h-10 shrink-0 items-center gap-1.5 rounded-full border px-3.5 text-sm font-semibold',
        'border-brand-600 bg-brand-600 text-white' => $f['type'] === '', 'border-navy-200 bg-white text-navy-700 hover:bg-navy-50' => $f['type'] !== ''])>
        {{ __('All') }} <span class="tabular-nums opacity-80">{{ number_format($allCount) }}</span>
    </a>
    @foreach (\App\Support\BusinessType::TYPES as $type => $label)
        <a href="{{ $chipUrl($type) }}" data-type-chip="{{ $type }}" @class(['inline-flex min-h-10 shrink-0 items-center gap-1.5 rounded-full border px-3.5 text-sm font-semibold',
            'border-brand-600 bg-brand-600 text-white' => $f['type'] === $type, 'border-navy-200 bg-white text-navy-700 hover:bg-navy-50' => $f['type'] !== $type])>
            <span aria-hidden="true">{{ \App\Support\BusinessType::emoji($type) }}</span> {{ $en ? $label[1] : $label[0] }}
            <span class="tabular-nums opacity-80">{{ number_format($typeCounts[$type] ?? 0) }}</span>
        </a>
    @endforeach
</nav>

<form class="card mb-4 grid gap-3" method="get" action="{{ route('admin.tenants') }}" data-tenant-filters>
    @if ($f['type'] !== '')<input type="hidden" name="type" value="{{ $f['type'] }}">@endif
    @if ($f['plan'] !== '')<input type="hidden" name="plan" value="{{ $f['plan'] }}">@endif
    <div class="flex flex-col gap-2 sm:flex-row">
        <input class="field flex-1" type="search" name="q" value="{{ $f['q'] }}" placeholder="{{ __('Name, link, email, mobile or domain') }}" aria-label="{{ __('Search') }}">
        <div class="flex gap-2">
            <button class="btn-primary flex-1 sm:flex-none">{{ __('Filter') }}</button>
            @if ($filtered)
                <a href="{{ route('admin.tenants') }}" class="btn-ghost flex-1 sm:flex-none" data-filters-reset>{{ __('Reset') }}</a>
            @endif
        </div>
    </div>
    <div class="grid grid-cols-2 gap-2 md:grid-cols-4 xl:grid-cols-7">
        <label class="grid gap-1 text-xs font-semibold text-navy-600">{{ __('Status') }}
            <select class="field" name="status">
                <option value="">{{ __('All statuses') }}</option>
                @foreach (\App\Models\Subscription::STATUSES as $key => $l)
                    <option value="{{ $key }}" @selected($f['status'] === $key)>{{ $en ? $l[1] : $l[0] }}</option>
                @endforeach
                <option value="suspended" @selected($f['status'] === 'suspended')>{{ __('Suspended') }}</option>
            </select>
        </label>
        <label class="grid gap-1 text-xs font-semibold text-navy-600">{{ __('Paying') }}
            <select class="field" name="paid">
                <option value="">{{ __('Paid and unpaid') }}</option>
                <option value="paid" @selected($f['paid'] === 'paid')>{{ __('Paying (active, not Free)') }}</option>
                <option value="unpaid" @selected($f['paid'] === 'unpaid')>{{ __('Not paying yet') }}</option>
            </select>
        </label>
        <label class="grid gap-1 text-xs font-semibold text-navy-600">{{ __('Paying with no orders') }}
            <select class="field" name="quiet" data-tenants-quiet>
                <option value="">{{ __('All') }}</option>
                <option value="14" @selected($f['quiet'] === '14')>{{ __('For :days days', ['days' => 14]) }}</option>
                <option value="30" @selected($f['quiet'] === '30')>{{ __('For :days days', ['days' => 30]) }}</option>
            </select>
        </label>
        <label class="grid gap-1 text-xs font-semibold text-navy-600">{{ __('Directory') }}
            <select class="field" name="hidden">
                <option value="">{{ __('All places') }}</option>
                <option value="1" @selected($f['hidden'] === '1')>{{ __('Hidden from the directory') }}</option>
                <option value="0" @selected($f['hidden'] === '0')>{{ __('Not hidden') }}</option>
            </select>
        </label>
        <label class="grid gap-1 text-xs font-semibold text-navy-600">{{ __('Created') }}
            <select class="field" name="created" data-created-filter>
                <option value="">{{ __('Any time') }}</option>
                <option value="week" @selected($f['created'] === 'week')>{{ __('This week') }}</option>
                <option value="month" @selected($f['created'] === 'month')>{{ __('This month') }}</option>
                <option value="custom" @selected($f['created'] === 'custom')>{{ __('Between dates') }}</option>
            </select>
        </label>
        <label class="grid gap-1 text-xs font-semibold text-navy-600">{{ __('Sort') }}
            <select class="field" name="sort">
                <option value="newest" @selected($f['sort'] === 'newest')>{{ __('Newest first') }}</option>
                <option value="oldest" @selected($f['sort'] === 'oldest')>{{ __('Oldest first') }}</option>
                <option value="name" @selected($f['sort'] === 'name')>{{ __('Name') }}</option>
                <option value="activity" @selected($f['sort'] === 'activity')>{{ __('Last order') }}</option>
            </select>
        </label>
    </div>
    <div @class(['grid grid-cols-2 gap-2 sm:max-w-md', 'hidden' => $f['created'] !== 'custom']) data-created-dates>
        <label class="grid gap-1 text-xs font-semibold text-navy-600">{{ __('From') }}<input class="field" type="date" name="from" value="{{ $f['from'] }}" dir="ltr"></label>
        <label class="grid gap-1 text-xs font-semibold text-navy-600">{{ __('To') }}<input class="field" type="date" name="to" value="{{ $f['to'] }}" dir="ltr"></label>
    </div>
</form>

<div class="card">
    @include('admin.tenants.table', ['types' => $types])
    <div class="mt-4">{{ $tenants->links() }}</div>
</div>
@endsection

@push('scripts')
<script>
    document.querySelector('[data-created-filter]')?.addEventListener('change', (event) => {
        document.querySelector('[data-created-dates]').classList.toggle('hidden', event.target.value !== 'custom');
    });
</script>
@endpush
