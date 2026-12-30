<?php

namespace Tests\Feature;

use App\Models\Coupon;
use App\Models\Customer;
use App\Models\GameChampion;
use App\Models\GamePlay;
use App\Models\GamePrize;
use App\Models\Tenant;
use App\Services\Marketing\Games;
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
        $this->assertNull($this->as($a, fn () => Games::crown()));

        // December: the night run gives Omar the prize, as a voucher on his mobile, once
        $this->travelTo('2026-12-01 05:00:00');
        $this->artisan('eghub:game-champions')->assertSuccessful();
        $this->artisan('eghub:game-champions')->assertSuccessful();
        $champion = $this->as($a, fn () => GameChampion::query()->with('coupon.customer')->sole());
        $this->assertSame(['2026-11', 'Omar Adel', 90, 'عشا لفردين'], [$champion->month, $champion->name, $champion->score, $champion->prize_label]);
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
}
