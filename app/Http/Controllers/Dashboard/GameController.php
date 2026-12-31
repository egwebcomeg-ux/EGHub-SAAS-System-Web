<?php

namespace App\Http\Controllers\Dashboard;

use App\Http\Controllers\Controller;
use App\Models\Coupon;
use App\Models\GamePlay;
use App\Models\GamePrize;
use App\Models\MenuItem;
use App\Services\Audit;
use App\Services\Marketing\Games;
use App\Services\Qr;
use App\Services\Settings;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * «العب واكسب» for the restaurant (App\Services\Marketing\Games): which game, how often a guest gets a prize round,
 * the prizes with their chance, stars and stock, the link and QR of the game, and what came out of it: rounds,
 * guests, vouchers won and used, the week's board with the mobiles.
 */
class GameController extends Controller
{
    public function index(): View
    {
        // the winners of yesterday, last week and last month are crowned every night; the owner who looks first does not wait for it
        Games::crown();
        $settings = Settings::all();
        $week = Games::weekStart();
        $plays = fn () => GamePlay::query()->whereNotNull('finished_at');
        $wonCoupons = fn () => Coupon::query()->whereIn('id', GamePlay::query()->whereNotNull('coupon_id')->select('coupon_id'));

        return view('dashboard.game', [
            'settings' => $settings,
            'prizes' => GamePrize::query()->with('menuItem')->orderBy('min_stars')->orderByDesc('weight')->orderBy('id')->get(),
            'items' => MenuItem::query()->where('is_active', true)->orderBy('name')->get(['id', 'name', 'name_en', 'price']),
            'enabled' => Games::enabled(),
            'url' => Games::url(),
            'qr' => Qr::dataUrl(Games::url(), 320),
            'stats' => [
                'rounds' => $plays()->count(),
                'guests' => (int) $plays()->distinct()->count('phone'),
                'won' => $wonCoupons()->count(),
                'used' => $wonCoupons()->where('uses', '>', 0)->count(),
                'week_rounds' => $plays()->where('finished_at', '>=', $week)->count(),
            ],
            'board' => Games::board(10),
            'lastBoard' => Games::board(3, 1),
            'leaders' => ['day' => Games::leader('day'), 'month' => Games::leader('month')],
            'champions' => Games::champions(),
            'recent' => GamePlay::query()->where('mode', 'prize')->whereNotNull('finished_at')->with('coupon')->latest('finished_at')->limit(15)->get(),
        ]);
    }

    public function settings(Request $request): RedirectResponse
    {
        // a prize on the highest score of a day, a week or a month is one of the restaurant's own real prizes
        $ownPrize = ['nullable', Rule::exists('game_prizes', 'id')->where('tenant_id', tenant()->getTenantKey())->whereNot('kind', 'none')];
        $data = $request->validate([
            'game_kind' => ['required', Rule::in(array_keys(Games::names()))],
            'game_every_days' => ['required', Rule::in(Games::EVERY_DAYS)],
            'game_voucher_days' => 'required|integer|min:1|max:365',
            'game_top_prize' => 'nullable|string|max:80',
            'game_month_days' => 'nullable|integer|min:1|max:365',
            'game_week_days' => 'nullable|integer|min:1|max:365',
            'game_day_days' => 'nullable|integer|min:1|max:365',
            'game_items' => 'nullable|array',
            'game_items.*' => ['string', Rule::in(array_keys(Games::ITEMS))],
            'game_item_id' => ['nullable', Rule::exists('menu_items', 'id')->where('tenant_id', tenant()->getTenantKey())],
            'game_month_prize_id' => $ownPrize,
            'game_week_prize_id' => $ownPrize,
            'game_day_prize_id' => $ownPrize,
        ], [], ['game_month_prize_id' => __('Prize'), 'game_week_prize_id' => __('Prize'), 'game_day_prize_id' => __('Prize')]);
        Settings::put([
            'game_enabled' => $request->boolean('game_enabled') ? '1' : '0',
            'game_kind' => $data['game_kind'],
            'game_every_days' => (string) $data['game_every_days'],
            'game_voucher_days' => (string) $data['game_voucher_days'],
            'game_top_prize' => (string) ($data['game_top_prize'] ?? ''),
            'game_item_id' => (string) ($data['game_item_id'] ?? ''),
            'game_month_prize_id' => (string) ($data['game_month_prize_id'] ?? ''),
            'game_month_days' => (string) ($data['game_month_days'] ?? 3),
            'game_week_prize_id' => (string) ($data['game_week_prize_id'] ?? ''),
            'game_week_days' => (string) ($data['game_week_days'] ?? 3),
            'game_day_prize_id' => (string) ($data['game_day_prize_id'] ?? ''),
            'game_day_days' => (string) ($data['game_day_days'] ?? 3),
            'game_items' => implode(',', $data['game_items'] ?? []),
        ]);
        Audit::record('game.settings', $data['game_kind'], ['enabled' => $request->boolean('game_enabled'), 'every_days' => (int) $data['game_every_days']]);

        return redirect()->route('dash.game')->with('ok', __('Saved.'));
    }

    public function storePrize(Request $request): RedirectResponse
    {
        $prize = GamePrize::query()->create($this->prizeData($request));
        Audit::record('game.prize_added', $prize->label, ['kind' => $prize->kind, 'value' => $prize->value]);

        return redirect()->to(route('dash.game').'#prizes')->with('ok', __('Prize added.'));
    }

    public function updatePrize(Request $request, GamePrize $prize): RedirectResponse
    {
        $prize->update($this->prizeData($request));
        Audit::record('game.prize_changed', $prize->label, ['kind' => $prize->kind, 'value' => $prize->value]);

        return redirect()->to(route('dash.game').'#prizes')->with('ok', __('Saved.'));
    }

    public function destroyPrize(GamePrize $prize): RedirectResponse
    {
        $prize->delete();
        Audit::record('game.prize_removed', $prize->label);

        return redirect()->to(route('dash.game').'#prizes')->with('ok', __('Prize removed.'));
    }

    /** A first set of prizes, for a restaurant that has none yet. */
    public function suggested(): RedirectResponse
    {
        if (! GamePrize::query()->exists()) {
            Games::addSuggestedPrizes();
        }

        return redirect()->to(route('dash.game').'#prizes')->with('ok', __('Prizes added. Change them as you like.'));
    }

    /** @return array<string,mixed> */
    private function prizeData(Request $request): array
    {
        $kind = (string) $request->input('kind');
        $data = $request->validate([
            'label' => 'required|string|max:80',
            'label_en' => 'nullable|string|max:80',
            'kind' => ['required', Rule::in(GamePrize::KINDS)],
            'value' => [Rule::requiredIf(in_array($kind, ['percent', 'amount'], true)), 'nullable', 'numeric', 'min:1', $kind === 'percent' ? 'max:100' : 'max:100000'],
            'min_order' => 'nullable|numeric|min:0|max:1000000',
            'menu_item_id' => [Rule::requiredIf($kind === 'item'), 'nullable', Rule::exists('menu_items', 'id')->where('tenant_id', tenant()->getTenantKey())],
            'weight' => 'required|integer|min:1|max:1000',
            'min_stars' => 'required|integer|min:0|max:3',
            'stock' => 'nullable|integer|min:0|max:1000000',
        ], [], ['label' => __('Prize'), 'value' => __('Value'), 'menu_item_id' => __('Item'), 'weight' => __('Chance'), 'stock' => __('How many')]);
        $valued = in_array($kind, ['percent', 'amount'], true);

        return [
            'label' => $data['label'], 'label_en' => $data['label_en'] ?? null, 'kind' => $kind,
            'value' => $valued ? round((float) $data['value'], 2) : 0,
            'min_order' => $kind === 'none' ? 0 : round((float) ($data['min_order'] ?? 0), 2),
            'menu_item_id' => $kind === 'item' ? (int) $data['menu_item_id'] : null,
            'weight' => (int) $data['weight'], 'min_stars' => (int) $data['min_stars'],
            'stock' => $kind === 'none' || ($data['stock'] ?? null) === null ? null : (int) $data['stock'],
            'is_active' => $request->boolean('is_active', true),
            'shop_only' => $kind !== 'none' && $request->boolean('shop_only'),
        ];
    }
}
