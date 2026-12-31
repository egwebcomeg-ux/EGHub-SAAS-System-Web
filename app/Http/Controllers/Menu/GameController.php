<?php

namespace App\Http\Controllers\Menu;

use App\Http\Controllers\Controller;
use App\Models\GamePlay;
use App\Models\GamePrize;
use App\Services\Marketing\Games;
use App\Services\Settings;
use App\Support\BusinessType;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * «العب واكسب» for the guest (App\Services\Marketing\Games): /play is the restaurant's game page; a round starts with
 * a name and a mobile, and ends with its score. The prize is decided by the server. Never page-cached.
 */
class GameController extends Controller
{
    public function show(Request $request): View
    {
        $try = Games::tried($request->query('try'), $request->query('key'));
        abort_unless($try !== null || Games::on(), 404);
        $settings = Settings::all();
        $kind = $try ?? Games::kind();
        $dayPrize = $try !== null ? null : Games::periodPrize('day');

        return view('menu.play', [
            'settings' => $settings,
            'try' => $try !== null,
            'open' => $try !== null || Games::enabled(),
            'kind' => $kind,
            'gameName' => Games::names()[$kind],
            'prizes' => $try !== null ? collect() : Games::shownPrizes(),
            'board' => $try !== null ? collect() : Games::board(),
            'featured' => Games::featuredItem(),
            'monthPrize' => $try !== null ? null : Games::monthPrize(),
            'monthLeader' => $try !== null ? null : Games::monthLeader(),
            'dayPrize' => $dayPrize,
            'dayLeader' => $dayPrize ? Games::leader('day') : null,
            'weekPrize' => $try !== null ? null : Games::periodPrize('week'),
            'finishPrize' => $try !== null ? null : Games::finishPrize(),
            'site' => Games::siteUrl(),
            'config' => [
                'game' => $kind,
                'try' => $try !== null,
                'seconds' => Games::RULES[$kind]['seconds'],
                'stars' => Games::RULES[$kind]['stars'],
                'cafe' => in_array(BusinessType::current(), ['cafe', 'pastry'], true),
                'food' => array_map(fn (string $key) => Games::ITEMS[$key], Games::items()),
                'logo' => $settings['logo'] ? '/storage/'.$settings['logo'] : null,
                'startUrl' => route('menu.play.start'),
                'finishUrl' => route('menu.play.finish', '__TOKEN__'),
                'completeUrl' => route('menu.play.complete', '__TOKEN__'),
            ],
        ]);
    }

    public function start(Request $request): JsonResponse
    {
        abort_unless(Games::enabled(), 404);
        $data = $request->validate([
            'name' => 'required|string|min:2|max:60',
            'phone' => 'required|string|max:20',
            'consent' => 'nullable|boolean',
            'device' => ['nullable', 'string', 'regex:/^[a-f0-9-]{36}$/'],
        ], [], ['name' => __('Your name'), 'phone' => __('Mobile number')]);
        $phone = normalize_phone($data['phone']);
        if (! $phone) {
            return response()->json(['message' => __('Enter a valid mobile number.'), 'errors' => ['phone' => [__('Enter a valid mobile number.')]]], 422);
        }
        try {
            $play = Games::start(['name' => trim($data['name']), 'phone' => $phone, 'consent' => (bool) ($data['consent'] ?? false), 'device' => $data['device'] ?? null], client_ip());
        } catch (\DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 429);
        }

        return response()->json([
            'token' => $play->token, 'mode' => $play->mode,
            'next' => $play->mode === 'score' ? Games::nextPrizeDay($phone, $play->device) : null,
        ], 200, AccountController::HEADERS);
    }

    public function finish(Request $request, string $token): JsonResponse
    {
        abort_unless(Games::allowed(), 404);
        $data = $request->validate(['score' => 'required|integer|min:0|max:100000000', 'after' => ['nullable', 'string', 'regex:/^'.Games::TOKEN_PATTERN.'$/']]);
        $play = GamePlay::query()->where('token', $token)->firstOrFail();

        return response()->json(Games::finish($play, (int) $data['score'], $data['after'] ?? null) + ['board' => $this->board()], 200, AccountController::HEADERS);
    }

    /** The guest completed every level: the prize of that, or null. */
    public function complete(string $token): JsonResponse
    {
        abort_unless(Games::allowed(), 404);
        $play = GamePlay::query()->where('token', $token)->firstOrFail();

        return response()->json(['prize' => Games::complete($play)], 200, AccountController::HEADERS);
    }

    /** @return list<array{name: string, score: int}> */
    private function board(): array
    {
        return Games::board()->map(fn (array $row) => ['name' => $row['name'], 'score' => $row['score']])->all();
    }

    /** What a prize costs the guest to use, in one line ("on orders from 100 EGP"), or "". */
    public static function condition(GamePrize $prize): string
    {
        return $prize->min_order > 0 ? __('on orders from :amount EGP', ['amount' => money($prize->min_order)]) : '';
    }
}
