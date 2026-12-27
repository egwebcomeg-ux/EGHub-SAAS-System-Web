<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Coupon;
use App\Models\Customer;
use App\Models\Order;
use App\Models\Tenant;
use App\Services\Loyalty\LoyaltyService;
use App\Services\Marketing\Referrals;
use App\Services\Orders\OrderService;
use Tests\TenantTestCase;

/** «اعزم صاحبك»: a friend's first online order gets the gift, the guest who invited gets a voucher when it is counted. */
class ReferralsTest extends TenantTestCase
{
    private function turnOn(Tenant $t, string $type = 'percent', int $value = 10): void
    {
        $this->actingAs($this->owner($t))->post($this->dashUrl('/loyalty/referral'), [
            'referral_enabled' => 1, 'referral_type' => $type, 'referral_value' => $value,
        ])->assertSessionHasNoErrors()->assertRedirect();
    }

    private function inviter(Tenant $t, string $phone = '01000000001'): Customer
    {
        return $this->as($t, function () use ($phone) {
            $customer = Customer::query()->create(['phone' => $phone, 'name' => 'Mona', 'card_token' => random_token(12)]);
            Referrals::code($customer);

            return $customer;
        });
    }

    private function order(Tenant $t, int $itemId, string $phone, ?string $invite, string $source = 'online'): Order
    {
        return $this->as($t, fn () => app(OrderService::class)->place([
            'items' => [['item_id' => $itemId, 'qty' => 1]], 'customer_phone' => $phone, 'customer_name' => 'Friend',
            'source' => $source, 'type' => 'takeaway', 'invite' => $invite,
        ], Branch::query()->first()));
    }

    public function test_a_friends_first_online_order_gets_the_gift_and_the_inviter_a_voucher_when_it_is_counted(): void
    {
        $a = $this->restaurant('cafe-a', 'business');
        $latte = $this->item($a, 'Latte', 100);
        $this->turnOn($a);
        $mona = $this->inviter($a);

        $order = $this->order($a, $latte->id, '01000000002', $mona->invite_code);
        $this->assertSame(90.0, (float) $order->total);
        $this->assertSame($mona->id, $order->referred_by_customer_id);
        // nothing for the inviter until the friend's order is counted
        $this->assertSame(0, $this->as($a, fn () => Coupon::query()->where('customer_id', $mona->id)->count()));

        $this->as($a, fn () => app(LoyaltyService::class)->orderCompleted($order));
        $this->as($a, fn () => app(LoyaltyService::class)->orderCompleted($order->fresh()));
        $vouchers = $this->as($a, fn () => Coupon::query()->where('customer_id', $mona->id)->get());
        $this->assertCount(1, $vouchers);
        $this->assertSame(['voucher', 'percent', 10.0, 1], [$vouchers[0]->source, $vouchers[0]->type, $vouchers[0]->value, $vouchers[0]->max_uses]);

        // the inviter uses it on their next order; the friend cannot
        $this->assertSame(90.0, (float) $this->as($a, fn () => app(OrderService::class)->place([
            'items' => [['item_id' => $latte->id, 'qty' => 1]], 'customer_phone' => '01000000001', 'coupon' => $vouchers[0]->code, 'source' => 'online', 'type' => 'takeaway',
        ], Branch::query()->first()))->total);

        // the friend's second order with the link is a normal order
        $second = $this->order($a, $latte->id, '01000000002', $mona->invite_code);
        $this->assertSame([100.0, null], [(float) $second->total, $second->referred_by_customer_id]);
    }

    public function test_no_gift_for_the_inviter_themselves_a_known_guest_another_restaurant_or_when_off(): void
    {
        $a = $this->restaurant('cafe-a', 'business');
        $b = $this->restaurant('cafe-b', 'business');
        $latte = $this->item($a, 'Latte', 100);
        $tea = $this->item($b, 'Tea', 100);
        $mona = $this->inviter($a);

        // off: the link is a plain menu link
        $this->assertSame(100.0, (float) $this->order($a, $latte->id, '01000000009', $mona->invite_code)->total);

        $this->turnOn($a, 'amount', 20);
        // their own mobile
        $this->assertSame(100.0, (float) $this->order($a, $latte->id, '01000000001', $mona->invite_code)->total);
        // a mobile that already ordered online here
        $this->assertSame(100.0, (float) $this->order($a, $latte->id, '01000000009', $mona->invite_code)->total);
        // an order taken by staff is not an online order
        $this->assertSame(100.0, (float) $this->order($a, $latte->id, '01000000003', $mona->invite_code, 'pos')->total);
        // the code means nothing at another restaurant, even with its own invites on
        $this->turnOn($b);
        $other = $this->order($b, $tea->id, '01000000004', $mona->invite_code);
        $this->assertSame([100.0, null], [(float) $other->total, $other->referred_by_customer_id]);
        // a new mobile at the right restaurant
        $this->assertSame(80.0, (float) $this->order($a, $latte->id, '01000000005', $mona->invite_code)->total);
    }

    public function test_the_account_page_shows_the_invite_link_only_when_invites_are_on(): void
    {
        $a = $this->restaurant('cafe-a', 'business');
        $mona = $this->inviter($a);

        $this->get($this->subUrl('cafe-a', "me/{$mona->card_token}"))->assertOk()->assertDontSee('data-account-invite', false);
        $this->turnOn($a);
        $this->get($this->subUrl('cafe-a', "me/{$mona->card_token}"))->assertOk()
            ->assertSee('data-account-invite', false)->assertSee('?invite='.$mona->invite_code, false);
        $this->actingAs($this->owner($a))->get($this->dashUrl('/rewards'))->assertOk()->assertSee('data-referral-form', false);
    }
}
