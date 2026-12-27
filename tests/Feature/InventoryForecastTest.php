<?php

namespace Tests\Feature;

use App\Billing\Billing;
use App\Models\Branch;
use App\Models\Ingredient;
use App\Models\MenuItem;
use App\Models\RecipeLine;
use App\Models\Tenant;
use App\Services\Inventory\StockService;
use App\Services\Orders\OrderService;
use Tests\TenantTestCase;

/** The prep forecast: the same weekday of the last weeks, averaged per item and per ingredient, against the shelf. */
class InventoryForecastTest extends TenantTestCase
{
    private function withInventory(string $slug): Tenant
    {
        $tenant = $this->restaurant($slug, 'basic');
        app(Billing::class)->setAddon($tenant, 'inventory_pack', 1);

        return $tenant;
    }

    private function sell(Tenant $t, MenuItem $item, int $qty): void
    {
        $this->as($t, fn () => app(OrderService::class)->place(['items' => [['item_id' => $item->id, 'qty' => $qty]], 'source' => 'pos', 'type' => 'takeaway'], Branch::query()->first()));
    }

    public function test_tomorrow_is_the_average_of_the_same_weekday_and_shows_what_the_shelf_lacks(): void
    {
        $start = local_at()->setTime(13, 0);
        $a = $this->withInventory('cafe-a');
        $b = $this->withInventory('cafe-b');
        $latte = $this->item($a, 'Latte', 60);
        $cake = $this->item($a, 'Cake', 40);
        $other = $this->item($b, 'Other', 10);
        $milk = $this->as($a, function () use ($latte) {
            $milk = Ingredient::query()->create(['name' => 'Milk', 'unit' => 'ml', 'cost_per_unit' => 0.04]);
            RecipeLine::query()->create(['menu_item_id' => $latte->id, 'ingredient_id' => $milk->id, 'quantity' => 200]);
            app(StockService::class)->purchase($milk, Branch::query()->first(), 5000, 200, null, null);

            return $milk;
        });

        // tomorrow's weekday, two weeks ago: 4 lattes; one week ago: 6 lattes and 1 cake; another weekday is not counted
        $this->travelTo($start->copy()->addDay()->subWeeks(2));
        $this->sell($a, $latte, 4);
        $this->sell($b, $other, 9);
        $this->travelTo($start->copy()->addDay()->subWeeks(1));
        $this->sell($a, $latte, 6);
        $this->sell($a, $cake, 1);
        $this->travelTo($start->copy()->subDays(2));
        $this->sell($a, $latte, 30);
        $this->travelTo($start);

        $page = $this->actingAs($this->owner($a))->get($this->dashUrl('/inventory/forecast'))->assertOk()->assertDontSee('Other');
        $this->assertCount(2, $page->viewData('days'));
        $items = collect($page->viewData('items'))->keyBy('name');
        $this->assertSame([5, [6, 4]], [$items['Latte']['expected'], $items['Latte']['past']]);
        $this->assertSame([1, [1, 0]], [$items['Cake']['expected'], $items['Cake']['past']]);
        // 5000 bought − 40 lattes × 200 = nothing left; tomorrow takes 1000 on average
        $row = $page->viewData('ingredients')[0];
        $this->assertSame([$milk->id, 1000.0, -3000.0, 1000.0], [$row['ingredient']->id, $row['expected'], $row['stock'], $row['short']]);
        $page->assertSee('data-forecast-short', false);

        // a weekday never sold on has nothing to average
        $this->actingAs($this->owner($a))->get($this->dashUrl('/inventory/forecast?day='.$start->copy()->addDays(3)->toDateString()))->assertOk()
            ->assertSee('data-forecast-empty', false);
    }
}
