<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\Category;
use App\Models\Coupon;
use App\Models\Customer;
use App\Models\GameChampion;
use App\Models\GameCode;
use App\Models\GamePlay;
use App\Models\GamePrize;
use App\Models\MenuItem;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Marketing\Games;
use App\Services\Orders\OrderException;
use App\Services\Orders\OrderService;
use App\Services\Settings;
use Tests\TenantTestCase;

/** «العب واكسب»: a guest plays the restaurant's game, the server decides the prize and hands it out as a voucher. */
class GamesTest extends TenantTestCase
{
    private const DEVICE_A = 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa';

    private const DEVICE_B = 'bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb';

    /** @param array<string,mixed> $settings */
    private function turnOn(Tenant $t, array $settings = []): void
    {
        $this->actingAs($this->owner($t))->post($this->dashUrl('/game'), $settings + [
            'game_enabled' => 1, 'game_kind' => 'invade', 'game_every_days' => 7, 'game_voucher_days' => 14,
        ])->assertSessionHasNoErrors()->assertRedirect();
    }

    /** @param array<string,mixed> $prize */
    private function prize(Tenant $t, array $prize = []): GamePrize
    {
        return $this->as($t, fn () => GamePrize::query()->create($prize + ['label' => 'خصم 10%', 'kind' => 'percent', 'value' => 10, 'weight' => 10]));
    }

    /** @return array<string,mixed> the round as the page gets it */
    private function begin(string $slug, string $phone, string $device = self::DEVICE_A, string $name = 'Mona Ali'): array
    {
        return $this->postJson($this->pathUrl($slug, 'play/start'), ['name' => $name, 'phone' => $phone, 'device' => $device, 'consent' => true])
            ->assertOk()->json();
    }

    /** @return array<string,mixed> */
    private function end(string $slug, string $token, int $score): array
    {
        return $this->postJson($this->pathUrl($slug, "play/$token/finish"), ['score' => $score])->assertOk()->json();
    }

    public function test_a_guest_plays_a_prize_round_and_wins_a_voucher_held_by_their_mobile(): void
    {
        $a = $this->restaurant('cafe-a', 'business');
        $this->get($this->pathUrl('cafe-a', 'play'))->assertNotFound();
        $this->turnOn($a);
        // on, but nothing to win yet
        $this->get($this->pathUrl('cafe-a', 'play'))->assertOk()->assertSee('data-play-closed', false)->assertDontSee('data-play-form', false);
        $this->postJson($this->pathUrl('cafe-a', 'play/start'), ['name' => 'Mona', 'phone' => '01000000001'])->assertNotFound();

        $this->prize($a);
        $this->get($this->pathUrl('cafe-a', 'play'))->assertOk()->assertSee('data-play-form', false)->assertSee('خصم 10%');
        $this->get($this->pathUrl('cafe-a'))->assertOk()->assertSee('data-play-link', false);

        $this->postJson($this->pathUrl('cafe-a', 'play/start'), ['name' => 'Mona', 'phone' => '123'])->assertStatus(422)->assertJsonValidationErrors('phone');
        $round = $this->begin('cafe-a', '01000000001');
        $this->assertSame('prize', $round['mode']);
        // another restaurant never sees this round
        $this->restaurant('cafe-b', 'business');
        $this->postJson($this->pathUrl('cafe-b', "play/{$round['token']}/finish"), ['score' => 10])->assertNotFound();

        $this->travel(30)->seconds();
        $result = $this->end('cafe-a', $round['token'], 90);
        $this->assertSame(['mode' => 'prize', 'score' => 90, 'stars' => 2], array_intersect_key($result, ['mode' => 1, 'score' => 1, 'stars' => 1]));
        $this->assertTrue($result['prize']['win']);
        $this->assertSame(1, $result['rank']);
        $this->assertSame([['name' => 'Mona A.', 'score' => 90]], $result['board']);

        $this->as($a, function () use ($result) {
            $guest = Customer::query()->where('phone', '01000000001')->firstOrFail();
            $this->assertTrue($guest->marketing_opt_in);
            $voucher = Coupon::query()->where('code', $result['prize']['code'])->firstOrFail();
            $this->assertSame([$guest->id, 'voucher', 'percent', 10.0, 1], [$voucher->customer_id, $voucher->source, $voucher->type, $voucher->value, $voucher->max_uses]);
            $this->assertSame(local_today(now()->addDays(14)), local_today($voucher->expires_at));
            $this->assertSame(1, GamePrize::query()->value('won'));
        });

        // sent again, the round answers the same and nothing more is handed out
        $this->assertSame($result['prize']['code'], $this->end('cafe-a', $round['token'], 500)['prize']['code']);
        $this->assertSame(1, $this->as($a, fn () => Coupon::query()->count()));
    }

    public function test_one_prize_round_in_the_period_for_a_mobile_and_for_a_phone_then_only_the_board(): void
    {
        $a = $this->restaurant('cafe-a', 'business');
        $this->turnOn($a);
        $this->prize($a);

        $first = $this->begin('cafe-a', '01000000001');
        $this->travel(30)->seconds();
        $this->end('cafe-a', $first['token'], 50);

        // the same mobile on another phone, and another mobile on the same phone: the board only
        $again = $this->begin('cafe-a', '01000000001', self::DEVICE_B);
        $this->assertSame('score', $again['mode']);
        $this->assertSame(local_today(now()->addDays(7)), $again['next']);
        $this->assertSame('score', $this->begin('cafe-a', '01000000002')['mode']);
        $this->travel(20)->seconds();
        $result = $this->end('cafe-a', $again['token'], 120);
        $this->assertNull($result['prize']);
        $this->assertSame(120, $result['score']);
        $this->assertSame(1, $this->as($a, fn () => Coupon::query()->count()));

        // a week later the prize round is open again
        $this->travel(7)->days();
        $this->assertSame('prize', $this->begin('cafe-a', '01000000001')['mode']);
    }

    public function test_a_score_is_cut_to_what_the_time_played_allows_and_stars_open_the_better_prizes(): void
    {
        $a = $this->restaurant('cafe-a', 'business');
        $this->turnOn($a);
        $big = $this->prize($a, ['label' => 'خصم 50%', 'value' => 50, 'min_stars' => 3]);

        // a made-up score sent the moment the round starts: cut, no stars, so the three-star prize stays
        $cheat = $this->begin('cafe-a', '01000000001');
        $result = $this->end('cafe-a', $cheat['token'], 100000);
        $this->assertLessThanOrEqual(Games::RULES['invade']['rate'] * 3, $result['score']);
        $this->assertSame(0, $result['stars']);
        $this->assertFalse($result['prize']['win']);
        $this->assertSame(0, $this->as($a, fn () => $big->fresh()->won));

        // a full round with a three-star score gets it
        $fair = $this->begin('cafe-a', '01000000002', self::DEVICE_B);
        $this->travel(31)->seconds();
        $result = $this->end('cafe-a', $fair['token'], 130);
        $this->assertSame(3, $result['stars']);
        $this->assertTrue($result['prize']['win']);
        $this->assertSame('خصم 50%', $result['prize']['label']);

        // from two stars a round never ends in "better luck next time" while a real prize is left
        $this->prize($a, ['label' => 'حظ أوفر', 'kind' => 'none', 'value' => 0, 'weight' => 1000]);
        $this->prize($a, ['label' => 'خصم 5%', 'value' => 5, 'weight' => 1]);
        $good = $this->begin('cafe-a', '01000000003', 'cccccccc-cccc-4ccc-8ccc-cccccccccccc');
        $this->travel(31)->seconds();
        $this->assertSame('خصم 5%', $this->end('cafe-a', $good['token'], 85)['prize']['label']);
    }

    public function test_a_prize_stops_when_its_stock_runs_out_and_a_free_item_is_a_voucher_for_that_item(): void
    {
        $a = $this->restaurant('cafe-a', 'business');
        $latte = $this->item($a, 'Latte', 65);
        $this->turnOn($a);
        $this->prize($a, ['label' => 'لاتيه هدية', 'kind' => 'item', 'value' => 0, 'menu_item_id' => $latte->id, 'stock' => 1]);

        $one = $this->begin('cafe-a', '01000000001');
        $this->travel(30)->seconds();
        $won = $this->end('cafe-a', $one['token'], 50);
        $this->assertTrue($won['prize']['win']);
        $this->as($a, function () use ($won, $latte) {
            $voucher = Coupon::query()->where('code', $won['prize']['code'])->firstOrFail();
            $this->assertSame(['percent', 100.0, 65.0, [$latte->id]], [$voucher->type, $voucher->value, $voucher->max_discount, $voucher->qualifying['items']]);
        });

        // the only one is gone: the page says so and no new round starts
        $this->get($this->pathUrl('cafe-a', 'play'))->assertOk()->assertSee('data-play-closed', false);
        $this->postJson($this->pathUrl('cafe-a', 'play/start'), ['name' => 'Omar', 'phone' => '01000000002', 'device' => self::DEVICE_B])->assertNotFound();
        $this->assertSame(1, $this->as($a, fn () => GamePrize::query()->value('won')));
    }

    public function test_the_owner_sets_the_game_and_its_prizes_and_sees_the_board_with_the_mobiles(): void
    {
        $a = $this->restaurant('cafe-a', 'business');
        $owner = $this->owner($a);
        $this->actingAs($owner)->get($this->dashUrl('/game'))->assertOk()->assertSee('data-game-suggested', false);

        $this->actingAs($owner)->post($this->dashUrl('/game/prizes/suggested'))->assertRedirect();
        $this->assertSame(4, $this->as($a, fn () => GamePrize::query()->count()));
        $this->turnOn($a, ['game_kind' => 'run', 'game_every_days' => 1, 'game_top_prize' => 'عشا لفردين']);
        $this->assertSame(['run', 1], $this->as($a, fn () => [Games::kind(), Games::everyDays()]));
        $this->get($this->pathUrl('cafe-a', 'play'))->assertOk()->assertSee('عشا لفردين')->assertSee('خصم 5%');

        // a prize needs its value; a good one is saved, changed and removed
        $this->actingAs($owner)->post($this->dashUrl('/game/prizes'), ['label' => 'خصم', 'kind' => 'percent', 'weight' => 5, 'min_stars' => 0])->assertSessionHasErrors('value');
        $this->actingAs($owner)->post($this->dashUrl('/game/prizes'), ['label' => '50 جنيه', 'kind' => 'amount', 'value' => 50, 'min_order' => 200, 'weight' => 5, 'min_stars' => 2, 'stock' => 20, 'is_active' => 1])
            ->assertSessionHasNoErrors()->assertRedirect();
        $prize = $this->as($a, fn () => GamePrize::query()->where('kind', 'amount')->firstOrFail());
        $this->assertSame([50.0, 200.0, 2, 20], [$prize->value, $prize->min_order, $prize->min_stars, $prize->stock]);
        $this->actingAs($owner)->post($this->dashUrl("/game/prizes/{$prize->id}"), ['label' => '60 جنيه', 'kind' => 'amount', 'value' => 60, 'weight' => 5, 'min_stars' => 2, 'is_active' => 0])->assertRedirect();
        $this->assertSame([60.0, false, null], $this->as($a, fn () => [$prize->fresh()->value, $prize->fresh()->is_active, $prize->fresh()->stock]));

        // another restaurant's owner can't touch it; a cashier has no way in
        $b = $this->restaurant('cafe-b', 'business');
        $this->actingAs($this->owner($b))->post($this->dashUrl("/game/prizes/{$prize->id}/delete"))->assertNotFound();
        $this->actingAs($this->staff($a, 'cashier', 'cashier@cafe-a.test'))->get($this->dashUrl('/game'))->assertForbidden();
        $this->actingAs($owner)->post($this->dashUrl("/game/prizes/{$prize->id}/delete"))->assertRedirect();
        $this->assertSame(4, $this->as($a, fn () => GamePrize::query()->count()));

        // a played round shows on the owner's page with the mobile
        $round = $this->begin('cafe-a', '01000000001');
        $this->travel(40)->seconds();
        $this->end('cafe-a', $round['token'], 75);
        $this->actingAs($owner)->get($this->dashUrl('/game'))->assertOk()->assertSee('Mona Ali')->assertSee('01000000001');
        $this->assertSame(1, $this->as($a, fn () => GamePlay::query()->whereNotNull('finished_at')->count()));
    }

    public function test_the_owner_tries_a_game_that_is_off_and_nothing_is_kept_or_shown_to_guests(): void
    {
        $a = $this->restaurant('cafe-a', 'business');
        $b = $this->restaurant('cafe-b', 'business');
        $key = $this->as($a, fn () => Games::tryKey());
        $this->actingAs($this->owner($a))->get($this->dashUrl('/game'))->assertOk()->assertSee('try=run&amp;key='.$key, false);
        auth()->logout();

        // the game is off: the try link opens the asked game with no form; guests still have no page and no button
        $this->get($this->pathUrl('cafe-a', 'play')."?try=run&key=$key")->assertOk()
            ->assertSee('data-play-try', false)->assertSee('&quot;game&quot;:&quot;run&quot;', false)->assertDontSee('data-play-form', false);
        $this->get($this->pathUrl('cafe-a', 'play'))->assertNotFound();
        $this->get($this->pathUrl('cafe-a'))->assertOk()->assertDontSee('data-play-link', false);
        $this->postJson($this->pathUrl('cafe-a', 'play/start'), ['name' => 'Mona', 'phone' => '01000000001'])->assertNotFound();

        // a wrong key, an unknown game or another restaurant's key opens nothing
        $this->get($this->pathUrl('cafe-a', 'play').'?try=run&key=0000000000000000')->assertNotFound();
        $this->get($this->pathUrl('cafe-a', 'play')."?try=wheel&key=$key")->assertNotFound();
        $this->get($this->pathUrl('cafe-b', 'play')."?try=run&key=$key")->assertNotFound();
        $this->assertSame(0, $this->as($a, fn () => GamePlay::query()->count()));
    }

    public function test_the_highest_score_of_last_month_gets_the_months_prize_once(): void
    {
        $this->travelTo('2026-11-10 12:00:00');
        $a = $this->restaurant('cafe-a', 'business');
        $b = $this->restaurant('cafe-b', 'business');
        $this->turnOn($a);
        $this->prize($a);
        $month = $this->prize($a, ['label' => 'عشا لفردين', 'kind' => 'amount', 'value' => 300]);
        $this->actingAs($this->owner($a))->post($this->dashUrl('/game'), ['game_enabled' => 1, 'game_kind' => 'invade', 'game_every_days' => 7, 'game_voucher_days' => 14, 'game_month_prize_id' => $month->id])
            ->assertSessionHasNoErrors()->assertRedirect();
        auth()->logout();
        $this->get($this->pathUrl('cafe-a', 'play'))->assertOk()->assertSee('data-play-month', false)->assertSee('عشا لفردين');

        // November: Mona makes 60, Omar 90
        foreach ([['01000000001', self::DEVICE_A, 'Mona Ali', 60], ['01000000002', self::DEVICE_B, 'Omar Adel', 90]] as [$phone, $device, $name, $score]) {
            $round = $this->begin('cafe-a', $phone, $device, $name);
            $this->travel(20)->seconds();
            $this->end('cafe-a', $round['token'], $score);
        }
        $this->assertSame(90, $this->as($a, fn () => Games::monthLeader()['score']));
        // nothing is given while the month is still running
        $this->assertSame([], $this->as($a, fn () => Games::crown()));

        // December: the night run gives Omar the prize, as a voucher on his mobile, once
        $this->travelTo('2026-12-01 05:00:00');
        $this->artisan('eghub:game-champions')->assertSuccessful();
        $this->artisan('eghub:game-champions')->assertSuccessful();
        $champion = $this->as($a, fn () => GameChampion::query()->with('coupon.customer')->sole());
        $this->assertSame(['2026-11', 'Omar Adel', 90, 'عشا لفردين'], [$champion->period_key, $champion->name, $champion->score, $champion->prize_label]);
        $this->assertSame(['amount', 300.0, 1, 'voucher'], [$champion->coupon->type, (float) $champion->coupon->value, $champion->coupon->max_uses, $champion->coupon->source]);
        $this->assertSame($champion->customer_id, $champion->coupon->customer_id);
        // good for three days unless the restaurant says otherwise
        $this->assertSame('2026-12-04', local_time($champion->coupon->expires_at, 'Y-m-d'));
        $this->assertSame(0, $this->as($b, fn () => GameChampion::query()->count()));
        $this->actingAs($this->owner($a))->get($this->dashUrl('/game'))->assertOk()->assertSee('data-game-champion', false)->assertSee('Omar Adel')->assertSee($champion->coupon->code);

        // another restaurant's prize cannot be chosen
        $foreign = $this->prize($b);
        $this->actingAs($this->owner($a))->post($this->dashUrl('/game'), ['game_kind' => 'invade', 'game_every_days' => 7, 'game_voucher_days' => 14, 'game_month_prize_id' => $foreign->id])->assertSessionHasErrors('game_month_prize_id');
    }

    public function test_a_restaurant_picks_what_is_collected_in_its_game(): void
    {
        $a = $this->restaurant('grill-a', 'business');
        $this->turnOn($a);
        $this->prize($a);
        // nothing picked: the game goes by the kind of business
        $this->assertSame([], $this->as($a, fn () => Games::items()));
        $this->get($this->pathUrl('grill-a', 'play'))->assertOk()->assertViewHas('config', fn (array $config) => $config['food'] === []);

        $this->turnOn($a, ['game_items' => ['sausage', 'kofta', 'burger']]);
        $this->assertSame(['burger', 'kofta', 'sausage'], $this->as($a, fn () => Games::items()));
        $this->get($this->pathUrl('grill-a', 'play'))->assertOk()->assertViewHas('config', fn (array $config) => $config['food'] === ['🍔', '🍢', '🌭']);
        $this->actingAs($this->owner($a))->get($this->dashUrl('/game'))->assertOk()->assertSee('name="game_items[]" value="kofta"', false);

        $this->actingAs($this->owner($a))->post($this->dashUrl('/game'), ['game_kind' => 'catch', 'game_every_days' => 7, 'game_voucher_days' => 14, 'game_items' => ['sushi']])
            ->assertSessionHasErrors('game_items.0');
        $this->assertSame(['burger', 'kofta', 'sausage'], $this->as($a, fn () => Games::items()));
    }

    /** @return string the message the hand-over was refused with, on that field */
    private function refusedHandOver(User $by, string $code, string $phone, string $field): string
    {
        $this->actingAs($by)->post($this->dashUrl('/loyalty/vouchers/handover'), ['code' => $code, 'phone' => $phone])
            ->assertRedirect()->assertSessionHasErrors($field)->assertSessionMissing('ok');

        return (string) session('errors')->first($field);
    }

    /** One finished round of a guest, now. */
    private function round(string $slug, string $phone, string $device, string $name, int $score): void
    {
        $round = $this->begin($slug, $phone, $device, $name);
        $this->travel(20)->seconds();
        $this->end($slug, $round['token'], $score);
    }

    public function test_a_prize_handed_over_in_the_shop_is_refused_on_every_order_and_handed_over_once_by_the_staff(): void
    {
        $a = $this->restaurant('cafe-a', 'business');
        $b = $this->restaurant('cafe-b', 'business');
        $owner = $this->owner($a);
        $sandwich = $this->item($a, 'Sandwich', 80);
        $this->turnOn($a);
        $this->actingAs($owner)->post($this->dashUrl('/game/prizes'), ['label' => 'ساندوتش هدية', 'kind' => 'item', 'menu_item_id' => $sandwich->id, 'weight' => 10, 'min_stars' => 0, 'is_active' => 1, 'shop_only' => 1])
            ->assertSessionHasNoErrors()->assertRedirect();
        $this->assertTrue($this->as($a, fn () => GamePrize::query()->sole()->shop_only));
        auth()->logout();

        // the guest wins it: collected in the shop, so no link to the menu
        $round = $this->begin('cafe-a', '01000000001');
        $this->travel(30)->seconds();
        $won = $this->end('cafe-a', $round['token'], 50)['prize'];
        $this->assertSame([true, true, null], [$won['win'], $won['shop'], $won['url']]);
        $code = $won['code'];
        $this->assertTrue($this->as($a, fn () => Coupon::query()->where('code', $code)->sole()->shop_only));

        // an online order of any type refuses it, and it stays unused
        [$refusals, $expected] = $this->as($a, function () use ($sandwich, $code) {
            $refusals = [];
            foreach (['delivery', 'takeaway', 'dine_in'] as $type) {
                try {
                    app(OrderService::class)->place(['items' => [['item_id' => $sandwich->id, 'qty' => 1]], 'customer_phone' => '01000000001', 'coupon' => $code, 'source' => 'online', 'type' => $type], Branch::query()->first());
                    $refusals[] = 'placed';
                } catch (OrderException $e) {
                    $refusals[] = $e->getMessage();
                }
            }

            return [$refusals, array_fill(0, 3, __('This prize is collected in the shop, not used on an order: show the code at the counter.'))];
        });
        $this->assertSame($expected, $refusals);

        // each refusal at the counter has its own message; another restaurant's code is a code that does not exist
        $this->as($a, fn () => Coupon::query()->create(['code' => 'ORDER10', 'source' => 'voucher', 'type' => 'percent', 'value' => 10, 'customer_id' => Customer::query()->value('id'), 'max_uses' => 1]));
        $unknown = $this->refusedHandOver($owner, 'NOPE-1234', '01000000001', 'code');
        $this->assertSame($unknown, $this->refusedHandOver($this->owner($b), $code, '01000000001', 'code'));
        $this->assertSame($unknown, $this->refusedHandOver($owner, 'ORDER10', '01000000001', 'code'));
        $wrongMobile = $this->refusedHandOver($owner, $code, '01000000002', 'phone');
        $this->assertSame(0, $this->as($a, fn () => Coupon::query()->where('code', $code)->value('uses')));
        $this->actingAs($this->staff($a, 'cashier', 'cashier@cafe-a.test'))->post($this->dashUrl('/loyalty/vouchers/handover'), ['code' => $code, 'phone' => '01000000001'])->assertForbidden();

        // the right code with the guest's mobile: handed over, the page says what to give, and it is written down
        $this->actingAs($owner)->post($this->dashUrl('/loyalty/vouchers/handover'), ['code' => strtolower($code), 'phone' => '01000000001'])
            ->assertRedirect()->assertSessionHasNoErrors()->assertSessionHas('ok', fn (string $ok) => str_contains($ok, 'ساندوتش هدية'));
        $this->assertSame(1, $this->as($a, fn () => Coupon::query()->where('code', $code)->value('uses')));
        $this->assertSame(1, $this->as($a, fn () => AuditLog::query()->where('action', 'voucher.handed_over')->where('subject', $code)->count()));
        $this->assertSame(0, $this->as($b, fn () => AuditLog::query()->where('action', 'voucher.handed_over')->count()));

        // never twice
        $used = $this->refusedHandOver($owner, $code, '01000000001', 'code');
        $this->assertSame(1, $this->as($a, fn () => Coupon::query()->where('code', $code)->value('uses')));

        // one that ran out of time
        $this->as($a, fn () => Coupon::query()->create(['code' => 'LATE-1', 'source' => 'voucher', 'type' => 'percent', 'value' => 100, 'customer_id' => Customer::query()->value('id'), 'max_uses' => 1, 'shop_only' => true, 'expires_at' => now()->addDay()]));
        $this->travel(2)->days();
        $expired = $this->refusedHandOver($owner, 'LATE-1', '01000000001', 'code');
        $this->assertCount(4, array_unique([$unknown, $wrongMobile, $used, $expired]));
        $this->actingAs($owner)->get($this->dashUrl('/coupons'))->assertOk()->assertSee('data-handover-form', false);
    }

    public function test_the_highest_score_of_each_day_wins_the_daily_prize_once_and_not_again_for_a_week(): void
    {
        $this->travelTo('2026-12-07 12:00:00');
        $a = $this->restaurant('cafe-a', 'business');
        $b = $this->restaurant('cafe-b', 'business');
        $this->prize($a);
        // three stars keep it out of the rounds below: it only comes out as the day's prize
        $daily = $this->prize($a, ['label' => 'ساندوتش اليوم', 'kind' => 'amount', 'value' => 80, 'shop_only' => true, 'min_stars' => 3]);
        $this->turnOn($a, ['game_day_prize_id' => $daily->id]);
        auth()->logout();
        $champions = fn () => $this->as($a, fn () => GameChampion::query()->where('period', 'day')->orderBy('period_key')->get()->map(fn (GameChampion $c) => [$c->period_key, $c->name])->all());

        // the 7th: Mona makes 60, Omar 90; the page shows the prize and who leads, by the first name
        $this->round('cafe-a', '01000000001', self::DEVICE_A, 'Mona Ali', 60);
        $this->round('cafe-a', '01000000002', self::DEVICE_B, 'Omar Adel', 90);
        $this->get($this->pathUrl('cafe-a', 'play'))->assertOk()->assertSee('data-play-day', false)->assertSee('ساندوتش اليوم')
            ->assertViewHas('dayLeader', fn (array $leader) => $leader['name'] === 'Omar A.' && $leader['score'] === 90);
        // nothing is given while the day is still running
        $this->assertSame([], $this->as($a, fn () => Games::crown()));

        // the night after: Omar gets it as a voucher on his mobile, once however many times the night run goes
        $this->travelTo('2026-12-08 05:00:00');
        $this->artisan('eghub:game-champions')->assertSuccessful();
        $this->artisan('eghub:game-champions')->assertSuccessful();
        $this->assertSame([['2026-12-07', 'Omar Adel']], $champions());
        $first = $this->as($a, fn () => GameChampion::query()->with('coupon')->sole());
        $this->assertSame([$first->customer_id, 'voucher', 1, true, '2026-12-11'], [$first->coupon->customer_id, $first->coupon->source, $first->coupon->max_uses, $first->coupon->shop_only, local_time($first->coupon->expires_at, 'Y-m-d')]);
        $this->assertSame(1, $this->as($a, fn () => Coupon::query()->where('note', 'like', '%ساندوتش اليوم%')->count()));

        // the 8th: Omar is the best again, but he won yesterday: Mona, the next best, gets it
        $this->round('cafe-a', '01000000002', self::DEVICE_B, 'Omar Adel', 100);
        $this->round('cafe-a', '01000000001', self::DEVICE_A, 'Mona Ali', 70);
        $this->get($this->pathUrl('cafe-a', 'play'))->assertOk()->assertViewHas('dayLeader', fn (array $leader) => $leader['name'] === 'Mona A.');
        $this->travelTo('2026-12-09 05:00:00');
        $this->artisan('eghub:game-champions')->assertSuccessful();
        $this->assertSame([['2026-12-07', 'Omar Adel'], ['2026-12-08', 'Mona Ali']], $champions());

        // the 9th nobody plays: no winner
        $this->travelTo('2026-12-10 05:00:00');
        $this->artisan('eghub:game-champions')->assertSuccessful();
        $this->assertCount(2, $champions());

        // the 13th Omar plays alone, six days after the day he won: no winner; the 14th he can win again
        $this->travelTo('2026-12-13 12:00:00');
        $this->round('cafe-a', '01000000002', self::DEVICE_B, 'Omar Adel', 50);
        $this->travelTo('2026-12-14 12:00:00');
        $this->artisan('eghub:game-champions')->assertSuccessful();
        $this->assertCount(2, $champions());
        $this->round('cafe-a', '01000000002', self::DEVICE_B, 'Omar Adel', 50);
        $this->travelTo('2026-12-15 05:00:00');
        $this->artisan('eghub:game-champions')->assertSuccessful();
        $this->assertSame(['2026-12-14', 'Omar Adel'], $champions()[2]);

        // the owner sees today's leader and the last week's winners with the mobile and the code; the other restaurant has none
        $this->round('cafe-a', '01000000001', self::DEVICE_A, 'Mona Ali', 40);
        $last = $this->as($a, fn () => GameChampion::query()->with('coupon')->where('period_key', '2026-12-14')->sole());
        $this->actingAs($this->owner($a))->get($this->dashUrl('/game'))->assertOk()
            ->assertSee('data-game-leader="day"', false)->assertSee('data-game-champion="day"', false)->assertSee('01000000002')
            ->assertSee($last->coupon->code)->assertDontSee($first->coupon->code);
        $this->assertSame(0, $this->as($b, fn () => GameChampion::query()->count()));
    }

    public function test_the_first_of_the_week_gets_the_weeks_prize_by_itself_when_the_week_ends(): void
    {
        // a Saturday: the board's week starts
        $this->travelTo('2026-12-05 12:00:00');
        $a = $this->restaurant('cafe-a', 'business');
        $this->prize($a);
        $weekly = $this->prize($a, ['label' => 'عشا لفردين', 'kind' => 'amount', 'value' => 300]);
        $this->turnOn($a, ['game_week_prize_id' => $weekly->id, 'game_week_days' => 5, 'game_top_prize' => 'وعد قديم']);
        auth()->logout();
        // the prize given by itself is the one the page promises
        $this->get($this->pathUrl('cafe-a', 'play'))->assertOk()->assertSee('data-play-week', false)->assertSee('عشا لفردين')->assertDontSee('data-play-top', false);

        $this->round('cafe-a', '01000000001', self::DEVICE_A, 'Mona Ali', 60);
        $this->travelTo('2026-12-08 12:00:00');
        $this->round('cafe-a', '01000000002', self::DEVICE_B, 'Omar Adel', 90);
        // Friday night, the week still runs
        $this->travelTo('2026-12-11 20:00:00');
        $this->assertSame([], $this->as($a, fn () => Games::crown()));

        // Saturday: last week's first gets it, once
        $this->travelTo('2026-12-12 05:00:00');
        $this->artisan('eghub:game-champions')->assertSuccessful();
        $this->artisan('eghub:game-champions')->assertSuccessful();
        $champion = $this->as($a, fn () => GameChampion::query()->with('coupon')->sole());
        $this->assertSame(['week', '2026-12-05', 'Omar Adel', 90, 'عشا لفردين'], [$champion->period, $champion->period_key, $champion->name, $champion->score, $champion->prize_label]);
        $this->assertSame([$champion->customer_id, 'amount', 300.0, false, '2026-12-17'], [$champion->coupon->customer_id, $champion->coupon->type, (float) $champion->coupon->value, $champion->coupon->shop_only, local_time($champion->coupon->expires_at, 'Y-m-d')]);
        $this->actingAs($this->owner($a))->get($this->dashUrl('/game'))->assertOk()->assertSee('data-game-champion="week"', false)->assertSee($champion->coupon->code);
        $this->assertSame(1, $this->as($a, fn () => GameChampion::query()->count()));
    }

    public function test_a_period_prize_is_one_of_the_restaurants_own_real_prizes(): void
    {
        $a = $this->restaurant('cafe-a', 'business');
        $b = $this->restaurant('cafe-b', 'business');
        $own = $this->prize($a);
        $none = $this->prize($a, ['label' => 'حظ أوفر', 'kind' => 'none', 'value' => 0]);
        $foreign = $this->prize($b);
        $settings = ['game_kind' => 'invade', 'game_every_days' => 7, 'game_voucher_days' => 14];

        foreach (['game_day_prize_id', 'game_week_prize_id', 'game_month_prize_id'] as $key) {
            $this->actingAs($this->owner($a))->post($this->dashUrl('/game'), $settings + [$key => $foreign->id])->assertSessionHasErrors($key);
            $this->actingAs($this->owner($a))->post($this->dashUrl('/game'), $settings + [$key => $none->id])->assertSessionHasErrors($key);
            $this->assertSame('', $this->as($a, fn () => Settings::get($key)));
            $this->actingAs($this->owner($a))->post($this->dashUrl('/game'), $settings + [$key => $own->id])->assertSessionHasNoErrors();
            $this->assertSame((string) $own->id, $this->as($a, fn () => Settings::get($key)));
        }
        $this->actingAs($this->owner($a))->post($this->dashUrl('/game'), $settings + ['game_day_days' => 0])->assertSessionHasErrors('game_day_days');
    }

    public function test_a_game_made_for_one_restaurant_is_offered_to_it_alone(): void
    {
        $a = $this->restaurant('grill-house', 'business');
        $b = $this->restaurant('cafe-b', 'business');
        config(['services.games.grill_tenants' => ['grill-house']]);

        $this->assertArrayHasKey('grill', $this->as($a, fn () => Games::names()));
        $this->assertArrayNotHasKey('grill', $this->as($b, fn () => Games::names()));
        // the other restaurant cannot pick it, and a stored choice of it falls back
        $this->actingAs($this->owner($b))->post($this->dashUrl('/game'), ['game_kind' => 'grill', 'game_every_days' => 7, 'game_voucher_days' => 14])->assertSessionHasErrors('game_kind');
        $this->as($b, fn () => Settings::put(['game_kind' => 'grill']));
        $this->assertSame('invade', $this->as($b, fn () => Games::kind()));
        $this->assertNull($this->as($b, fn () => Games::tried('grill', Games::tryKey())));

        $this->turnOn($a, ['game_kind' => 'grill']);
        $this->prize($a);
        $this->assertSame('grill', $this->as($a, fn () => Games::kind()));
        $this->get($this->pathUrl('grill-house', 'play'))->assertOk()->assertViewHas('config', fn (array $config) => $config['game'] === 'grill' && $config['seconds'] === 45);
        $this->actingAs($this->owner($a))->get($this->dashUrl('/game'))->assertOk()->assertSee('value="grill"', false);
        $this->assertNotNull($this->as($a, fn () => Games::tried('grill', Games::tryKey())));
    }

    public function test_the_restaurant_puts_an_item_of_its_menu_forward_on_the_games_page(): void
    {
        $a = $this->restaurant('cafe-a', 'business');
        $b = $this->restaurant('cafe-b', 'business');
        $item = fn (Tenant $t, string $name) => $this->as($t, fn () => MenuItem::query()->create(['name' => $name, 'price' => 90, 'category_id' => Category::query()->create(['name' => 'برجر'])->id]));
        $own = $item($a, 'برجر كلاسيك جبنة');
        $foreign = $item($b, 'سر المطعم التاني');
        $this->prize($a);

        $this->actingAs($this->owner($a))->post($this->dashUrl('/game'), ['game_kind' => 'invade', 'game_every_days' => 7, 'game_voucher_days' => 14, 'game_item_id' => $foreign->id])
            ->assertSessionHasErrors('game_item_id');
        $this->turnOn($a, ['game_item_id' => $own->id]);

        $this->get($this->pathUrl('cafe-a', 'play'))->assertOk()->assertSee('data-play-featured', false)->assertSee('برجر كلاسيك جبنة')->assertDontSee('سر المطعم التاني');
        // taken off the menu: it is no longer put forward
        $this->as($a, fn () => $own->update(['is_active' => false]));
        $this->get($this->pathUrl('cafe-a', 'play'))->assertOk()->assertDontSee('data-play-featured', false);
    }

    public function test_a_game_given_to_a_restaurant_outside_its_plan_opens_that_game_and_nothing_else(): void
    {
        $dates = $this->restaurant('dates-shop', 'free');
        $other = $this->restaurant('cafe-b', 'free');
        config(['services.games.caravan_tenants' => ['dates-shop']]);

        $this->assertSame(['caravan'], array_keys($this->as($dates, fn () => Games::names())));
        $this->assertSame('caravan', $this->as($dates, fn () => Games::kind()));
        $this->actingAs($this->owner($dates))->get($this->dashUrl('/game'))->assertOk()->assertSee('value="caravan"', false)->assertDontSee('value="invade"', false);
        $this->actingAs($this->owner($dates))->get($this->dashUrl('/loyalty'))->assertForbidden();

        $this->turnOn($dates, ['game_kind' => 'caravan']);
        $this->prize($dates);
        $this->get($this->pathUrl('dates-shop', 'play'))->assertOk()->assertViewHas('config', fn (array $config) => $config['game'] === 'caravan');

        // another restaurant on the same plan: the page stays locked and the game is not offered
        $this->actingAs($this->owner($other))->get($this->dashUrl('/game'))->assertForbidden();
        $this->assertFalse($this->as($other, fn () => Games::offers('caravan')));
        $this->assertFalse(Games::offers('caravan'));
        $this->assertTrue(Games::offers('invade'));
    }

    /** The dates shop on the free plan with its own game on, its website and its WhatsApp. */
    private function datesShop(array $settings = []): Tenant
    {
        config(['services.games.caravan_tenants' => ['dates-shop']]);
        $t = $this->restaurant('dates-shop', 'free');
        $this->as($t, fn () => Settings::put($settings + ['game_enabled' => '1', 'game_kind' => 'caravan', 'game_site_url' => 'https://dates.test', 'whatsapp' => '01000000099']));

        return $t;
    }

    public function test_codes_of_the_shops_website_go_one_to_a_guest_and_open_it_with_the_discount_and_then_the_games_own_go_on(): void
    {
        $t = $this->datesShop();
        $prize = $this->prize($t, ['label' => 'خصم 5%', 'value' => 5, 'shop_only' => true]);
        $this->as($t, fn () => GameCode::query()->create(['game_prize_id' => $prize->id, 'code' => 'WADI-1']));

        $round = $this->begin('dates-shop', '01000000001');
        $this->travel(45)->seconds();
        $first = $this->end('dates-shop', $round['token'], 100)['prize'];
        $this->assertSame(['WADI-1', 'site', 'https://dates.test/discount/WADI-1'], [$first['code'], $first['via'], $first['url']]);

        // no codes left: a code of the game's own, sent to the shop on WhatsApp
        $round = $this->begin('dates-shop', '01000000002', self::DEVICE_B);
        $this->travel(45)->seconds();
        $second = $this->end('dates-shop', $round['token'], 100)['prize'];
        $this->assertNotSame('WADI-1', $second['code']);
        $this->assertSame('whatsapp', $second['via']);
        $this->assertStringContainsString($second['code'], urldecode($second['url']));
        $this->as($t, function () {
            $this->assertSame(0, GameCode::query()->left()->count());
            // neither can be spent on an order here
            $this->assertSame(2, Coupon::query()->where('shop_only', true)->count());
        });

        // the owner checks the code the guest sent: once, with the guest's mobile
        $owner = $this->owner($t);
        $this->actingAs($owner)->post($this->dashUrl('/game/handover'), ['code' => $second['code'], 'phone' => '01000000001'])->assertSessionHasErrors('phone');
        $this->actingAs($owner)->post($this->dashUrl('/game/handover'), ['code' => $second['code'], 'phone' => '01000000002'])->assertSessionHasNoErrors();
        $this->actingAs($owner)->post($this->dashUrl('/game/handover'), ['code' => $second['code'], 'phone' => '01000000002'])->assertSessionHasErrors('code');
    }

    public function test_the_owner_adds_codes_to_a_prize_and_a_known_or_a_bad_code_is_not_added(): void
    {
        $t = $this->datesShop();
        $prize = $this->prize($t);
        $owner = $this->owner($t);

        $this->actingAs($owner)->post($this->dashUrl("/game/prizes/{$prize->id}/codes"), ['codes' => "wadi-1\nWADI-2\nWADI-2"])->assertSessionHasNoErrors();
        $this->actingAs($owner)->post($this->dashUrl("/game/prizes/{$prize->id}/codes"), ['codes' => "WADI-2\nWADI-3"])->assertSessionHasNoErrors();
        $this->actingAs($owner)->post($this->dashUrl("/game/prizes/{$prize->id}/codes"), ['codes' => "WADI-4\nخصم"])->assertSessionHasErrors('codes');
        $this->assertSame(['WADI-1', 'WADI-2', 'WADI-3'], $this->as($t, fn () => GameCode::query()->orderBy('id')->pluck('code')->all()));
        $this->actingAs($owner)->get($this->dashUrl('/game'))->assertOk()->assertSee('data-game-codes', false)->assertSee('data-game-handover', false);

        // another restaurant neither reaches the prize nor sees the codes
        $other = $this->restaurant('cafe-b', 'business');
        $this->actingAs($this->owner($other))->post($this->dashUrl("/game/prizes/{$prize->id}/codes"), ['codes' => 'WADI-9'])->assertNotFound();
        $this->assertSame(0, $this->as($other, fn () => GameCode::query()->count()));
    }

    public function test_completing_every_level_wins_its_prize_once_and_not_before_there_was_time_to_get_there(): void
    {
        $t = $this->datesShop();
        $this->prize($t, ['label' => 'خصم 5%', 'value' => 5]);
        $ten = $this->prize($t, ['label' => 'خصم 10%', 'value' => 10, 'weight' => 0, 'shop_only' => true]);
        $complete = fn (string $token) => $this->postJson($this->pathUrl('dates-shop', "play/$token/complete"))->assertOk()->json('prize');

        $round = $this->begin('dates-shop', '01000000001');
        $this->travel(200)->seconds();
        // no prize is put on it yet
        $this->assertNull($complete($round['token']));
        $this->as($t, fn () => Settings::put(['game_finish_prize_id' => (string) $ten->id]));
        $this->get($this->pathUrl('dates-shop', 'play'))->assertOk()->assertSee('data-play-finish-prize', false);

        $quick = $this->begin('dates-shop', '01000000002', self::DEVICE_B);
        $this->travel(20)->seconds();
        $this->assertNull($complete($quick['token']));

        $won = $complete($round['token']);
        $this->assertSame(['خصم 10%', true], [$won['label'], $won['win']]);
        // asked again, and after another journey: the same voucher
        $this->assertSame($won['code'], $complete($round['token'])['code']);
        $this->assertSame(1, $this->as($t, fn () => GameChampion::query()->where('period', Games::DONE)->count()));
        // chance 0: never the prize of a round
        $this->assertSame('خصم 5%', $this->end('dates-shop', $round['token'], 500)['prize']['label']);
        // used: it is not given again
        $this->as($t, fn () => Coupon::query()->where('code', $won['code'])->update(['uses' => 1]));
        $this->assertNull($complete($round['token']));
    }

    public function test_a_board_round_played_straight_after_the_prize_round_counts_with_its_score(): void
    {
        $a = $this->restaurant('cafe-a', 'business');
        $this->turnOn($a);
        $this->prize($a);

        $prize = $this->begin('cafe-a', '01000000001');
        $this->travel(30)->seconds();
        $this->end('cafe-a', $prize['token'], 100);
        $board = $this->begin('cafe-a', '01000000001');
        $this->assertSame('score', $board['mode']);
        $this->travel(30)->seconds();
        $finish = fn (string $token, string $after) => $this->postJson($this->pathUrl('cafe-a', "play/$token/finish"), ['score' => 50, 'after' => $after])->assertOk()->json();
        $this->assertSame(150, $finish($board['token'], $prize['token'])['score']);

        // another guest's round, or one that ended long before, adds nothing
        $other = $this->begin('cafe-a', '01000000001');
        $this->travel(5)->minutes();
        $late = $this->begin('cafe-a', '01000000001');
        $this->travel(30)->seconds();
        $this->assertSame(50, $finish($late['token'], $prize['token'])['score']);
        $this->assertSame(50, $finish($other['token'], str_repeat('a', 24))['score']);
    }
}
