{{--
    «اعزم صاحبك» (App\Services\Marketing\Referrals, saved by LoyaltyController::referral): a guest shares their own menu
    link from their account page; the friend gets the gift off their first online order and the guest who invited gets
    a voucher of the same value when that order is counted.
--}}
<section class="scroll-mt-4" id="referral" data-rewards-section="referral">
    <h2 class="text-xl font-extrabold">🤝 {{ __('Invite a friend') }}</h2>
    <p class="dash-help">{{ __('Your guests bring you new guests. Each guest has their own link on their account page; a friend who orders online with it for the first time gets the gift, and the guest who invited them gets a voucher of the same value for their next order once the friend’s order is done.') }}</p>

    <form method="post" action="{{ route('dash.loyalty.referral') }}" class="card mt-4 space-y-4" data-referral-form>
        @csrf
        <div class="flex flex-wrap items-start justify-between gap-3">
            <div>
                <h3 class="text-lg font-extrabold">🎁 {{ __('The gift for both') }}</h3>
                <p class="mt-1 text-sm text-navy-500">{{ __('It costs you only when a new guest really orders. The same mobile never gets it twice, and nobody can invite themselves.') }}</p>
            </div>
            <label class="flex min-h-11 items-center gap-2 font-bold">
                <input type="checkbox" name="referral_enabled" value="1" class="size-5" @checked($settings['referral_enabled'] === '1') data-referral-on> {{ __('Turned on') }}
            </label>
        </div>
        <div class="grid gap-3 sm:grid-cols-3">
            <div>
                <label class="field-label" for="rf-type">{{ __('The gift') }}</label>
                <select class="field" id="rf-type" name="referral_type">
                    <option value="percent" @selected(old('referral_type', $settings['referral_type']) === 'percent')>{{ __('% off the order') }}</option>
                    <option value="amount" @selected(old('referral_type', $settings['referral_type']) === 'amount')>{{ __('An amount off the order') }}</option>
                </select>
                @error('referral_type')<div class="field-error">{{ $message }}</div>@enderror
            </div>
            <div>
                <label class="field-label" for="rf-value">{{ __('Value') }}</label>
                <input class="field" id="rf-value" type="number" name="referral_value" min="1" max="100000" step="1" value="{{ old('referral_value', $settings['referral_value']) }}" dir="ltr" required>
                @error('referral_value')<div class="field-error">{{ $message }}</div>@enderror
            </div>
            <div class="flex items-end">
                <button class="btn-primary min-h-11 w-full">{{ __('Save') }}</button>
            </div>
        </div>
        <p class="text-xs text-navy-500">{{ __('The invited guest’s voucher is good for :days days and shows on their account page. Guests see the invite only where online ordering is on.', ['days' => \App\Services\Marketing\Referrals::VOUCHER_DAYS]) }}</p>
    </form>
</section>
