<?php

namespace Tests\Feature;

use App\Billing\Credits;
use App\Models\Branch;
use App\Models\CampaignAutomation;
use App\Models\Customer;
use App\Models\SavedCart;
use App\Models\Tenant;
use App\Models\WhatsAppMessage;
use App\Services\Marketing\Automations;
use App\Services\Orders\OrderService;
use Illuminate\Support\Facades\Artisan;
use Tests\TenantTestCase;

/** A cart left on the menu by a remembered guest: kept, reminded once by WhatsApp, put back by the link, closed by an order. */
class SavedCartsTest extends TenantTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(local_at()->setTime(12, 0));
    }

    private function guest(Tenant $t, string $phone = '01000000001'): Customer
    {
        return $this->as($t, fn () => Customer::query()->create(['phone' => $phone, 'name' => 'Mona', 'card_token' => random_token(12)]));
    }

    private function enableCart(Tenant $t): void
    {
        app(Credits::class)->add($t, 10, 'adjustment');
        $this->as($t, fn () => app(Automations::class)->all()->get('cart')->update(['is_enabled' => true, 'message' => 'Hi {name}: {link}']));
    }

    /** @return list<SavedCart> */
    private function carts(Tenant $t): array
    {
        return $this->as($t, fn () => SavedCart::query()->orderBy('id')->get()->all());
    }

    private function sendCart(Tenant $t, ?Customer $guest, array $items)
    {
        $slug = $t->getTenantKey();
        $request = $guest ? $this->withCookie("card_$slug", $guest->card_token) : $this->withCookies([]);

        return $request->withCredentials()->postJson($this->pathUrl($slug, 'cart'), ['items' => $items]);
    }

    public function test_only_a_remembered_guests_cart_is_kept_and_an_empty_cart_forgets_it(): void
    {
        $a = $this->restaurant('cafe-a', 'business');
        $b = $this->restaurant('cafe-b', 'business');
        $latte = $this->item($a, 'Latte', 50);
        $other = $this->item($b, 'Tea', 20);
        $mona = $this->guest($a);

        // a phone that remembers nobody: the same answer, nothing kept
        $this->sendCart($a, null, [['item_id' => $latte->id, 'qty' => 2]])->assertNoContent();
        $this->assertCount(0, $this->carts($a));

        // another restaurant's item is not a line of this menu
        $this->sendCart($a, $mona, [['item_id' => $latte->id, 'qty' => 2, 'option_ids' => [], 'notes' => 'hot'], ['item_id' => $other->id, 'qty' => 1]])->assertNoContent();
        $carts = $this->carts($a);
        $this->assertCount(1, $carts);
        $this->assertSame($mona->id, $carts[0]->customer_id);
        $this->assertSame([['item_id' => $latte->id, 'option_ids' => [], 'qty' => 2, 'notes' => 'hot']], $carts[0]->lines);
        $this->assertCount(0, $this->carts($b));

        // the link gives the lines back at this restaurant only
        $this->getJson($this->pathUrl('cafe-a', 'cart/'.$carts[0]->token))->assertOk()->assertJsonPath('lines.0.item_id', $latte->id);
        $this->getJson($this->pathUrl('cafe-b', 'cart/'.$carts[0]->token))->assertOk()->assertJsonPath('lines', []);

        $this->sendCart($a, $mona, [])->assertNoContent();
        $this->assertCount(0, $this->carts($a));
    }

    public function test_a_cart_left_for_an_hour_is_reminded_once_with_a_link_that_puts_it_back(): void
    {
        $a = $this->restaurant('cafe-a', 'business');
        $latte = $this->item($a, 'Latte', 50);
        $mona = $this->guest($a);
        $this->enableCart($a);
        $this->sendCart($a, $mona, [['item_id' => $latte->id, 'qty' => 1]]);

        // too soon
        $this->travel(30)->minutes();
        Artisan::call('eghub:automations');
        $this->assertSame(0, $this->as($a, fn () => WhatsAppMessage::query()->count()));

        $this->travel(45)->minutes();
        Artisan::call('eghub:automations');
        Artisan::call('eghub:automations');
        $messages = $this->as($a, fn () => WhatsAppMessage::query()->get());
        $this->assertCount(1, $messages);
        $this->assertSame($mona->id, $messages[0]->customer_id);
        $token = $this->carts($a)[0]->token;
        $this->assertStringContainsString("Hi Mona: http://egmenu.test/cafe-a?cart=$token", $messages[0]->body);
        $this->assertSame(9, app(Credits::class)->balance($a));

        // the guest changes the cart and leaves again the same week: no second message
        $this->sendCart($a, $mona, [['item_id' => $latte->id, 'qty' => 3]]);
        $this->travel(2)->hours();
        Artisan::call('eghub:automations');
        $this->assertSame(1, $this->as($a, fn () => WhatsAppMessage::query()->count()));
    }

    public function test_a_cart_older_than_a_day_or_of_a_guest_who_ordered_is_not_reminded(): void
    {
        $a = $this->restaurant('cafe-a', 'business');
        $latte = $this->item($a, 'Latte', 50);
        $old = $this->guest($a, '01000000001');
        $bought = $this->guest($a, '01000000002');
        $this->enableCart($a);
        $this->sendCart($a, $old, [['item_id' => $latte->id, 'qty' => 1]]);
        $this->travelTo(local_at()->addDay()->setTime(11, 0));
        $this->sendCart($a, $bought, [['item_id' => $latte->id, 'qty' => 1]]);
        $this->as($a, fn () => app(OrderService::class)->place([
            'items' => [['item_id' => $latte->id, 'qty' => 1]], 'customer_phone' => '01000000002', 'source' => 'menu', 'type' => 'takeaway',
        ], Branch::query()->first()));
        $this->assertSame([$old->id], array_map(fn (SavedCart $c) => $c->customer_id, $this->carts($a)));

        $this->travel(2)->hours();
        Artisan::call('eghub:automations');
        $this->assertSame(0, $this->as($a, fn () => WhatsAppMessage::query()->whereNotNull('automation_id')->count()));
    }

    public function test_an_order_after_the_reminder_counts_as_the_cart_coming_back(): void
    {
        $a = $this->restaurant('cafe-a', 'business');
        $latte = $this->item($a, 'Latte', 50);
        $mona = $this->guest($a);
        $this->enableCart($a);
        $this->sendCart($a, $mona, [['item_id' => $latte->id, 'qty' => 2]]);
        $this->travel(90)->minutes();
        Artisan::call('eghub:automations');

        $order = $this->as($a, fn () => app(OrderService::class)->place([
            'items' => [['item_id' => $latte->id, 'qty' => 2]], 'customer_phone' => '01000000001', 'source' => 'menu', 'type' => 'takeaway',
        ], Branch::query()->first()));
        $cart = $this->carts($a)[0];
        $this->assertSame($order->id, $cart->order_id);
        $results = $this->as($a, fn () => app(Automations::class)->results(CampaignAutomation::query()->where('kind', 'cart')->sole()));
        $this->assertSame(['sent' => 1, 'redeemed' => 1, 'revenue' => 100.0], $results);
        // a closed cart's link gives nothing back
        $this->getJson($this->pathUrl('cafe-a', 'cart/'.$cart->token))->assertOk()->assertJsonPath('lines', []);
    }
}
