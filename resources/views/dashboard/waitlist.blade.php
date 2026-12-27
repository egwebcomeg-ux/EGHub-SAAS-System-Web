@extends('layouts.dashboard')
@section('title', __('Waiting list'))

@section('content')
{{--
    The waiting list at the door (Dashboard\WaitlistController): who waits and for how long, call / seat / remove, a
    walk-in added by hand, and the link for the QR at the entrance. The list is asked again every 20 seconds while
    nobody is typing in the form.
--}}
<div class="dash-head">
    <div>
        <h1 class="page-title">{{ __('Waiting list') }}</h1>
        <p class="dash-help">
            @if ($enabled)
                {{ __('Print this link as a QR at the entrance; guests put their own name down:') }}
                <a href="{{ $guestUrl }}" target="_blank" rel="noopener" class="inline-block break-all font-semibold text-brand-700" dir="ltr">{{ $guestUrl }}</a>
            @else
                <span class="font-semibold text-amber-700">{{ __('Guests can’t put their own name down right now; you can still add parties by hand.') }}</span>
            @endif
        </p>
    </div>
    <div class="flex flex-wrap items-end gap-2">
        @if ($branches->count() > 1)
            <form>
                <select name="branch" class="field min-h-11 w-auto" onchange="this.form.submit()">
                    @foreach ($branches as $b)<option value="{{ $b->id }}" @selected($b->id === $branch?->id)>{{ tr($b->name, $b->name_en) }}</option>@endforeach
                </select>
            </form>
        @endif
        <a href="{{ route('dash.reservations') }}" class="btn-ghost min-h-11">{{ __('Reservations') }}</a>
    </div>
</div>

<div class="grid gap-4 xl:grid-cols-3">
    <section class="card xl:col-span-2" data-waitlist>
        <h2 class="text-lg font-extrabold">{{ __('At the door now') }} <span class="badge bg-navy-100 text-navy-700">{{ $entries->count() }}</span></h2>
        @forelse ($entries as $i => $entry)
            <div @class(['mt-3 flex flex-wrap items-center gap-3 rounded-2xl border p-3', 'border-emerald-300 bg-emerald-50' => $entry->status === 'called', 'border-navy-100' => $entry->status !== 'called']) data-waitlist-entry="{{ $entry->id }}">
                <div class="grid size-10 shrink-0 place-items-center rounded-full bg-navy-100 text-lg font-black">{{ $i + 1 }}</div>
                <div class="min-w-0 flex-1">
                    <div class="truncate font-extrabold">{{ $entry->name }} <span class="font-semibold text-navy-500">· {{ trans_choice('{1} one guest|[2,*] :count guests', $entry->party_size, ['count' => $entry->party_size]) }}</span></div>
                    <div class="text-xs text-navy-500">
                        <span dir="ltr">{{ $entry->phone }}</span> · {{ __('waiting :time', ['time' => $entry->created_at->diffForHumans(null, true)]) }}
                        @if ($entry->status === 'called') · <b class="text-emerald-700">{{ __('called :time ago', ['time' => $entry->called_at->diffForHumans(null, true)]) }}</b>@endif
                    </div>
                </div>
                <div class="flex flex-wrap gap-2">
                    <form method="post" action="{{ route('dash.waitlist.status', $entry) }}">
                        @csrf <input type="hidden" name="status" value="called">
                        <button class="btn-primary min-h-11 px-4">🔔 {{ $entry->status === 'called' ? __('Call again') : __('Call') }}</button>
                    </form>
                    <a href="https://wa.me/{{ whatsapp_number($entry->phone) }}?text={{ rawurlencode(__('Your table at :place is ready, :name. We are waiting for you at the entrance.', ['place' => $brand, 'name' => $entry->name])) }}"
                        target="_blank" rel="noopener noreferrer" class="btn-ghost min-h-11 border px-3" aria-label="{{ __('WhatsApp') }}">WhatsApp</a>
                    <form method="post" action="{{ route('dash.waitlist.status', $entry) }}">
                        @csrf <input type="hidden" name="status" value="seated">
                        <button class="btn-ghost min-h-11 border px-3 font-bold text-emerald-700">✓ {{ __('Seated') }}</button>
                    </form>
                    <form method="post" action="{{ route('dash.waitlist.status', $entry) }}">
                        @csrf <input type="hidden" name="status" value="left">
                        <button class="btn-ghost min-h-11 border px-3 text-red-600">{{ __('Remove') }}</button>
                    </form>
                </div>
            </div>
        @empty
            <p class="mt-3 text-navy-500">{{ __('Nobody is waiting right now.') }}</p>
        @endforelse

        @if ($doneToday->isNotEmpty())
            <details class="mt-4">
                <summary class="cursor-pointer text-sm font-semibold text-navy-600">{{ __('Done today') }} ({{ $doneToday->count() }})</summary>
                <ul class="mt-2 space-y-1 text-sm text-navy-600">
                    @foreach ($doneToday as $entry)
                        <li>{{ $entry->name }} · {{ $entry->party_size }} · <span dir="ltr">{{ $entry->phone }}</span> · {{ $entry->statusLabel() }}</li>
                    @endforeach
                </ul>
            </details>
        @endif
    </section>

    <div class="space-y-4">
        @if ($branch)
            <form method="post" action="{{ route('dash.waitlist.store') }}" class="card space-y-3" data-waitlist-add>
                @csrf
                <h2 class="text-lg font-extrabold">{{ __('Add a party') }}</h2>
                <input type="hidden" name="branch_id" value="{{ $branch->id }}">
                <div>
                    <label class="field-label" for="wl-name">{{ __('Name') }}</label>
                    <input class="field" id="wl-name" name="name" value="{{ old('name') }}" maxlength="100" required>
                </div>
                <div>
                    <label class="field-label" for="wl-phone">{{ __('Mobile number') }}</label>
                    <input class="field" id="wl-phone" name="phone" value="{{ old('phone') }}" maxlength="20" inputmode="tel" dir="ltr" required>
                    @error('phone')<div class="field-error">{{ $message }}</div>@enderror
                </div>
                <div>
                    <label class="field-label" for="wl-party">{{ __('Guests') }}</label>
                    <input class="field" id="wl-party" name="party_size" type="number" min="1" max="100" value="{{ old('party_size', 2) }}" dir="ltr" required>
                </div>
                <button class="btn-primary w-full">{{ __('Add') }}</button>
            </form>
        @endif

        @if ($canSettings)
            <form method="post" action="{{ route('dash.waitlist.settings') }}" class="card space-y-3">
                @csrf
                <label class="flex min-h-11 items-center gap-2 font-bold">
                    <input type="checkbox" name="waitlist_enabled" value="1" class="size-5" @checked($enabled)> {{ __('Guests put their own name down from the link') }}
                </label>
                <button class="btn-ghost w-full border">{{ __('Save') }}</button>
            </form>
        @endif
    </div>
</div>

<script>
// asks for the list again every 20 seconds, unless the host is typing a new party
setInterval(() => {
    const form = document.querySelector('[data-waitlist-add]');
    const typing = form && (form.contains(document.activeElement) || [...form.querySelectorAll('input[name=name], input[name=phone]')].some((f) => f.value !== ''));
    if (!typing && !document.hidden) location.reload();
}, 20000);
</script>
@endsection
