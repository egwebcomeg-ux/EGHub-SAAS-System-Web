{{--
    One prize of «العب واكسب» (Dashboard\GameController): a new one ($prize null) or one being changed. The fields a
    kind does not use are hidden by the small script on the page (data-prize-kind).
--}}
@php
    $p = $prize ?? null;
    $id = $p ? 'gp-' . $p->id : 'gp-new';
    $value = fn (string $key, mixed $default = '') => $p ? $p->{$key} : old($key, $default);
@endphp
<form method="post" action="{{ $p ? route('dash.game.prizes.update', $p) : route('dash.game.prizes.store') }}" class="space-y-3" data-prize-form>
    @csrf
    <div class="grid gap-3 sm:grid-cols-2 xl:grid-cols-4">
        <div class="sm:col-span-2">
            <label class="field-label" for="{{ $id }}-label">{{ __('What the guest reads') }}</label>
            <input class="field" id="{{ $id }}-label" name="label" value="{{ $value('label') }}" maxlength="80" required placeholder="خصم 10% على طلبك الجاي">
            @if (! $p) @error('label')<div class="field-error">{{ $message }}</div>@enderror @endif
        </div>
        <div class="sm:col-span-2">
            <label class="field-label" for="{{ $id }}-label-en">{{ __('In English (optional)') }}</label>
            <input class="field" id="{{ $id }}-label-en" name="label_en" value="{{ $value('label_en') }}" maxlength="80" dir="ltr">
        </div>
        <div>
            <label class="field-label" for="{{ $id }}-kind">{{ __('The prize') }}</label>
            <select class="field" id="{{ $id }}-kind" name="kind" data-prize-kind>
                <option value="percent" @selected($value('kind', 'percent') === 'percent')>{{ __('% off the order') }}</option>
                <option value="amount" @selected($value('kind') === 'amount')>{{ __('An amount off the order') }}</option>
                <option value="item" @selected($value('kind') === 'item')>{{ __('A free item from the menu') }}</option>
                <option value="none" @selected($value('kind') === 'none')>{{ __('Nothing (better luck next time)') }}</option>
            </select>
        </div>
        <div data-prize-for="percent amount">
            <label class="field-label" for="{{ $id }}-value">{{ __('Value') }}</label>
            <input class="field" id="{{ $id }}-value" type="number" name="value" min="1" max="100000" step="1" value="{{ $value('value') ? (float) $value('value') : '' }}" dir="ltr">
            @if (! $p) @error('value')<div class="field-error">{{ $message }}</div>@enderror @endif
        </div>
        <div data-prize-for="item">
            <label class="field-label" for="{{ $id }}-item">{{ __('Item') }}</label>
            <select class="field" id="{{ $id }}-item" name="menu_item_id">
                <option value="">—</option>
                @foreach ($items as $item)
                    <option value="{{ $item->id }}" @selected((int) $value('menu_item_id') === $item->id)>{{ $item->displayName() }} · {{ money($item->price) }}</option>
                @endforeach
            </select>
            @if (! $p) @error('menu_item_id')<div class="field-error">{{ $message }}</div>@enderror @endif
        </div>
        <div data-prize-for="percent amount item">
            <label class="field-label" for="{{ $id }}-min">{{ __('Minimum order (EGP)') }}</label>
            <input class="field" id="{{ $id }}-min" type="number" name="min_order" min="0" step="1" value="{{ (float) $value('min_order', 0) ?: '' }}" dir="ltr" placeholder="0">
        </div>
        <div>
            <label class="field-label" for="{{ $id }}-weight">{{ __('Chance') }}</label>
            <input class="field" id="{{ $id }}-weight" type="number" name="weight" min="0" max="1000" value="{{ $value('weight', 10) }}" dir="ltr" required>
            <p class="mt-1 text-xs text-navy-500">{{ __('0 = never by chance: for winners only.') }}</p>
        </div>
        <div>
            <label class="field-label" for="{{ $id }}-stars">{{ __('Comes out from') }}</label>
            <select class="field" id="{{ $id }}-stars" name="min_stars">
                <option value="0" @selected((int) $value('min_stars', 0) === 0)>{{ __('Any round') }}</option>
                @foreach ([1, 2, 3] as $n)
                    <option value="{{ $n }}" @selected((int) $value('min_stars', 0) === $n)>{{ str_repeat('⭐', $n) }} {{ trans_choice('{1} one star|[2,*] :count stars', $n, ['count' => $n]) }}</option>
                @endforeach
            </select>
        </div>
        <div data-prize-for="percent amount item">
            <label class="field-label" for="{{ $id }}-stock">{{ __('How many in all') }}</label>
            <input class="field" id="{{ $id }}-stock" type="number" name="stock" min="0" value="{{ $value('stock') }}" dir="ltr" placeholder="{{ __('No limit') }}">
        </div>
    </div>
    <div class="flex flex-wrap items-center gap-3">
        <input type="hidden" name="is_active" value="0">
        <label class="flex min-h-11 items-center gap-2 font-bold"><input type="checkbox" name="is_active" value="1" class="size-5" @checked(! $p || $p->is_active)> {{ __('Turned on') }}</label>
        <label class="flex min-h-11 items-center gap-2 font-bold" data-prize-for="percent amount item" title="{{ __('The guest shows the code at the counter and you hand the prize over from “Coupons & vouchers”. It is refused on every order.') }}"><input type="checkbox" name="shop_only" value="1" class="size-5" @checked($p ? $p->shop_only : old('shop_only'))> {{ __('Handed over in the shop only') }}</label>
        <button class="btn-primary min-h-11 px-5">{{ $p ? __('Save') : __('Add the prize') }}</button>
        @if ($p)
            <button class="btn-ghost min-h-11 border px-4 text-red-600" form="{{ $id }}-delete">{{ __('Remove') }}</button>
        @endif
    </div>
</form>
@if ($p && $p->kind !== 'none')
    {{-- the shop's own website: codes made there, handed out one to a guest --}}
    <form method="post" action="{{ route('dash.game.prizes.codes', $p) }}" class="mt-4 space-y-2 border-t border-navy-100 pt-3" data-game-codes>
        @csrf
        <label class="field-label" for="{{ $id }}-codes">{{ __('Discount codes of your own website (optional)') }}</label>
        <p class="text-xs text-navy-500">{{ __('Make single-use codes with this discount on your website (Shopify: Discounts), and paste them here, one to a line. Each winner gets a code of their own; when they run out the game goes on with codes of its own.') }}</p>
        <textarea class="field" id="{{ $id }}-codes" name="codes" rows="3" dir="ltr" required placeholder="WADI-7KQ2"></textarea>
        <div class="flex flex-wrap items-center gap-3">
            <button class="btn-ghost min-h-11 border px-4">{{ __('Add the codes') }}</button>
            <span class="text-sm text-navy-500">{{ __('Left: :left of :all', ['left' => $p->codes_left_count, 'all' => $p->codes_count]) }}</span>
        </div>
    </form>
@endif
@if ($p)
    <form method="post" action="{{ route('dash.game.prizes.destroy', $p) }}" id="{{ $id }}-delete" onsubmit="return confirm(@js(__('Remove this prize?')))">@csrf</form>
@endif
