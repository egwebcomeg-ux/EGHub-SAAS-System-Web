<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\DiningTable;
use App\Models\MenuItem;
use App\Models\Order;
use App\Models\Tenant;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Tests\TenantTestCase;

/** A branch's last online order time: from it until the branch opens again takeaway / delivery stop; tables go on. */
class LastOrderTest extends TenantTestCase
{
    private function onlineOrder(Tenant $tenant)
    {
        $item = $this->as($tenant, fn () => MenuItem::query()->firstOrFail());

        return $this->postJson($this->subUrl($tenant->id, 'order'), [
            'client_uuid' => (string) Str::uuid(), 'items' => [['item_id' => $item->id, 'qty' => 1]],
            'type' => 'takeaway', 'customer_name' => 'Mona', 'customer_phone' => '01012345678',
        ]);
    }

    private function tableOrder(Tenant $tenant)
    {
        $table = $this->as($tenant, fn () => DiningTable::query()->firstOrFail());
        $item = $this->as($tenant, fn () => MenuItem::query()->firstOrFail());
        $this->get($this->subUrl($tenant->id, "t/{$table->qr_token}"));

        return $this->postJson($this->subUrl($tenant->id, 'order'), ['client_uuid' => (string) Str::uuid(), 'items' => [['item_id' => $item->id, 'qty' => 1]]]);
    }

    public function test_online_orders_close_after_midnight_until_the_branch_opens(): void
    {
        $a = $this->restaurant('cafe-a', 'pro');
        $this->item($a, 'Latte', 60);
        $this->as($a, fn () => Branch::query()->firstOrFail()->update(['working_hours' => '12:00 - 02:00', 'last_order_at' => '00:30']));

        // 00:15 after midnight: still before the last order
        $this->travelTo(Carbon::parse('2026-12-12 00:15', local_timezone()));
        $this->onlineOrder($a)->assertOk();
        $this->get($this->subUrl('cafe-a'))->assertOk()->assertDontSee('data-orders-closed', false);

        // 00:30: closed, the menu says until when, the order is refused; a table still orders
        $this->travelTo(Carbon::parse('2026-12-12 00:30', local_timezone()));
        $this->get($this->subUrl('cafe-a'))->assertOk()->assertSee('data-orders-closed', false)->assertSee('12:00')
            ->assertDontSee('data-otype="takeaway"', false);
        $this->onlineOrder($a)->assertStatus(422);
        $this->tableOrder($a)->assertOk();

        // still closed in the morning, open again at noon
        $this->travelTo(Carbon::parse('2026-12-12 11:59', local_timezone()));
        $this->onlineOrder($a)->assertStatus(422);
        $this->travelTo(Carbon::parse('2026-12-12 12:00', local_timezone()));
        $this->onlineOrder($a)->assertOk();
        $this->get($this->subUrl('cafe-a'))->assertOk()->assertDontSee('data-orders-closed', false);
        $this->assertSame(3, $this->as($a, fn () => Order::query()->count()));
    }

    public function test_without_a_last_order_time_or_readable_hours_nothing_closes(): void
    {
        $a = $this->restaurant('cafe-a', 'pro');
        $this->item($a, 'Latte', 60);
        $this->travelTo(Carbon::parse('2026-12-12 03:00', local_timezone()));

        $this->as($a, fn () => Branch::query()->firstOrFail()->update(['working_hours' => '12:00 - 02:00', 'last_order_at' => null]));
        $this->onlineOrder($a)->assertOk();
        $this->as($a, fn () => Branch::query()->firstOrFail()->update(['working_hours' => 'من الضهر لآخر الليل', 'last_order_at' => '00:30']));
        $this->onlineOrder($a)->assertOk();
    }

    public function test_the_owner_sets_it_on_the_branch_with_readable_hours(): void
    {
        $a = $this->restaurant('cafe-a', 'pro');
        $owner = $this->owner($a);
        $branch = $this->as($a, fn () => Branch::query()->firstOrFail());

        $this->actingAs($owner)->post($this->dashUrl("/branches/{$branch->id}"), [
            'name' => $branch->name, 'is_active' => 1, 'working_hours' => '12 PM – 2 AM', 'last_order_at' => '00:30',
        ])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('00:30', $this->as($a, fn () => $branch->fresh()->last_order_at));

        // hours that cannot be read give no opening time to reopen at
        $this->actingAs($owner)->post($this->dashUrl("/branches/{$branch->id}"), [
            'name' => $branch->name, 'is_active' => 1, 'working_hours' => 'طول اليوم تقريباً', 'last_order_at' => '00:30',
        ])->assertSessionHasErrors('last_order_at');

        // emptied: no limit
        $this->actingAs($owner)->post($this->dashUrl("/branches/{$branch->id}"), [
            'name' => $branch->name, 'is_active' => 1, 'working_hours' => '12 PM – 2 AM', 'last_order_at' => '',
        ])->assertSessionHasNoErrors();
        $this->assertNull($this->as($a, fn () => $branch->fresh()->last_order_at));
    }
}
