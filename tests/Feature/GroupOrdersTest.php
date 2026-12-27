<?php

namespace Tests\Feature;

use App\Models\GroupOrder;
use App\Services\Settings;
use Tests\TenantTestCase;

/** Group orders on the menu: a guest shares a link, friends send their lines, only the guest who started it reads them. */
class GroupOrdersTest extends TenantTestCase
{
    private const FRIEND = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    public function test_friends_send_their_lines_and_only_the_host_reads_and_takes_them(): void
    {
        $a = $this->restaurant('cafe-a', 'business');
        $b = $this->restaurant('cafe-b', 'business');
        $latte = $this->item($a, 'Latte', 50);
        $tea = $this->item($b, 'Tea', 20);
        $this->get($this->pathUrl('cafe-a'))->assertOk()->assertSee('data-group-box', false);

        $started = $this->postJson($this->pathUrl('cafe-a', 'group'), ['name' => 'Mona'])->assertCreated()->json();
        $token = $started['token'];
        $this->assertStringContainsString("group=$token", $started['url']);

        // another restaurant's item is not a line; nothing valid = refused
        $this->postJson($this->pathUrl('cafe-a', "group/$token/join"), ['key' => self::FRIEND, 'name' => 'Omar', 'items' => [['item_id' => $tea->id, 'qty' => 1]]])->assertStatus(422);
        $this->postJson($this->pathUrl('cafe-a', "group/$token/join"), ['key' => self::FRIEND, 'name' => '', 'items' => [['item_id' => $latte->id, 'qty' => 1]]])->assertStatus(422);
        $this->postJson($this->pathUrl('cafe-a', "group/$token/join"), ['key' => self::FRIEND, 'name' => 'Omar', 'items' => [['item_id' => $latte->id, 'qty' => 1]]])->assertOk();
        // the same phone sends again: its lines are replaced
        $this->postJson($this->pathUrl('cafe-a', "group/$token/join"), ['key' => self::FRIEND, 'name' => 'Omar', 'items' => [['item_id' => $latte->id, 'qty' => 2, 'notes' => 'no sugar']]])->assertOk();

        // a friend (no key, a wrong key) sees who started it, never the others' lines; the link means nothing elsewhere
        $this->getJson($this->pathUrl('cafe-a', "group/$token"))->assertOk()->assertExactJson(['open' => true, 'host' => 'Mona', 'members' => null]);
        $this->getJson($this->pathUrl('cafe-a', "group/$token?key=".str_repeat('b', 32)))->assertOk()->assertJsonPath('members', null);
        $this->getJson($this->pathUrl('cafe-b', "group/$token"))->assertNotFound();

        $members = $this->getJson($this->pathUrl('cafe-a', "group/$token?key=".$started['host_key']))->assertOk()->json('members');
        $this->assertCount(1, $members);
        $this->assertSame(['Omar', false, [['item_id' => $latte->id, 'option_ids' => [], 'qty' => 2, 'notes' => 'no sugar']]], [$members[0]['name'], $members[0]['taken'], $members[0]['lines']]);

        // only the host marks lines as taken; after that the friend cannot change them
        $this->postJson($this->pathUrl('cafe-a', "group/$token/taken"), ['key' => str_repeat('b', 32), 'ids' => [$members[0]['id']]])->assertForbidden();
        $this->postJson($this->pathUrl('cafe-a', "group/$token/taken"), ['key' => $started['host_key'], 'ids' => [$members[0]['id']]])->assertOk();
        $this->postJson($this->pathUrl('cafe-a', "group/$token/join"), ['key' => self::FRIEND, 'name' => 'Omar', 'items' => [['item_id' => $latte->id, 'qty' => 9]]])->assertStatus(422);

        // closed by the host: no more lines
        $this->postJson($this->pathUrl('cafe-a', "group/$token/close"), ['key' => $started['host_key']])->assertOk();
        $this->getJson($this->pathUrl('cafe-a', "group/$token"))->assertJsonPath('open', false);
        $this->postJson($this->pathUrl('cafe-a', "group/$token/join"), ['key' => str_repeat('c', 32), 'name' => 'Late', 'items' => [['item_id' => $latte->id, 'qty' => 1]]])->assertStatus(422);
    }

    public function test_a_group_stops_after_some_hours_and_the_restaurant_can_turn_group_orders_off(): void
    {
        $a = $this->restaurant('cafe-a', 'business');
        $latte = $this->item($a, 'Latte', 50);
        $token = $this->postJson($this->pathUrl('cafe-a', 'group'), [])->assertCreated()->json('token');
        $this->travel(GroupOrder::OPEN_HOURS + 1)->hours();
        $this->getJson($this->pathUrl('cafe-a', "group/$token"))->assertJsonPath('open', false);
        $this->postJson($this->pathUrl('cafe-a', "group/$token/join"), ['key' => self::FRIEND, 'name' => 'Omar', 'items' => [['item_id' => $latte->id, 'qty' => 1]]])->assertStatus(422);

        $this->as($a, fn () => Settings::put(['group_orders_enabled' => '0']));
        $this->postJson($this->pathUrl('cafe-a', 'group'), [])->assertNotFound();
        $this->get($this->pathUrl('cafe-a'))->assertOk()->assertDontSee('data-group-box', false);
    }
}
