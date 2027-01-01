@extends('layouts.dashboard')
@section('title', __('Notifications'))

@section('content')
<x-dash.page-header :title="__('Notifications')" />
<p class="muted mb-4 max-w-3xl">{{ __('These alerts reach you even when EgHub is closed: on the computer through the browser, and on an Android phone through the EgHub app. Each person picks their own.') }}</p>

<section class="card mb-4 max-w-3xl" data-desk-card hidden>
    <h2 class="section-title">{{ __('This device') }}</h2>
    <div data-desk-state="off" hidden>
        <p class="mt-2 text-sm text-navy-500">{{ __('Press the button, then choose Allow in the browser\'s question. A trial notification arrives at once.') }}</p>
        <button type="button" class="btn-primary mt-3" data-desk-on>{{ __('Turn on notifications') }}</button>
    </div>
    <div data-desk-state="on" hidden>
        <p class="mt-2 text-sm font-semibold text-emerald-700">{{ __('Notifications are on for this device.') }}</p>
        <div class="mt-3 flex flex-wrap gap-2">
            <button type="button" class="btn-primary" data-desk-test>{{ __('Send a trial notification') }}</button>
            <button type="button" class="btn-ghost min-h-11 px-3" data-desk-off>{{ __('Turn off here') }}</button>
        </div>
    </div>
    <p class="mt-2 text-sm font-semibold text-red-700" data-desk-state="blocked" hidden>{{ __('The browser is blocking notifications from EgHub. Press the icon beside the address, allow Notifications, then reload the page.') }}</p>
    <p class="mt-2 text-sm text-navy-500" data-desk-state="none" hidden>{{ __('This browser cannot get notifications. On an iPhone, add EgHub to the home screen first and open it from there.') }}</p>
    <p class="mt-3 text-sm font-semibold text-red-700" data-desk-failed hidden>{{ __('It did not work. Check the internet and try again.') }}</p>
</section>

@unless ($configured)
    <p class="mb-4 max-w-3xl rounded-xl bg-amber-50 p-3 text-sm font-semibold text-amber-900" data-push-off>{{ __('Phone notifications are not switched on for EgHub yet. Your choices are saved and work as soon as they are.') }}</p>
@endunless

<section class="card mb-4 max-w-3xl">
    <h2 class="section-title">{{ __('What should alert you?') }}</h2>
    @if ($preferences === [])
        <p class="mt-2 text-sm text-navy-500">{{ __('Your role has no notifications on the phone.') }}</p>
    @else
        <form method="post" action="{{ route('dash.push.update') }}" class="mt-3 space-y-3" data-push-form>
            @csrf
            @foreach ($preferences as $event => $on)
                <label class="flex min-h-11 items-center gap-3 text-sm font-semibold">
                    <input type="checkbox" class="size-5" name="events[]" value="{{ $event }}" @checked($on)>
                    {{ \App\Services\Push\StaffPush::label($event) }}
                </label>
            @endforeach
            <button class="btn-primary">{{ __('Save') }}</button>
        </form>
    @endif
</section>

<section class="card max-w-3xl">
    <h2 class="section-title">{{ __('Your devices') }}</h2>
    @forelse ($devices as $device)
        <div class="flex flex-wrap items-center justify-between gap-2 border-b border-navy-100 py-3 last:border-0" data-push-device>
            <div class="min-w-0">
                <div class="font-semibold">{{ $device->device ?: ($device->platform === \App\Models\DeviceToken::WEB ? __('A browser') : __('Android phone')) }}</div>
                <div class="text-xs text-navy-500">{{ $device->platform === \App\Models\DeviceToken::WEB ? __('Browser notifications') : __('EgHub :app app', ['app' => $device->app]) }} @if ($device->app_version) · {{ $device->app_version }}@endif · {{ __('Last seen :time', ['time' => local_time($device->last_seen_at)]) }}</div>
            </div>
            <form method="post" action="{{ route('dash.push.devices.delete', $device->id) }}">
                @csrf
                <button class="btn-ghost min-h-11 px-3 text-red-700">{{ __('Remove') }}</button>
            </form>
        </div>
    @empty
        <p class="mt-2 text-sm text-navy-500">{{ __('No device yet. Turn on notifications above, or install the EgHub app on an Android phone and sign in with your account.') }}</p>
    @endforelse
</section>
@endsection
