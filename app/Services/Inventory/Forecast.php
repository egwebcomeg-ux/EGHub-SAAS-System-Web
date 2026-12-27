<?php

namespace App\Services\Inventory;

use App\Models\Branch;
use App\Models\Ingredient;
use App\Models\IngredientStock;
use App\Models\MenuItem;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\StockMovement;
use Carbon\CarbonImmutable;

/**
 * What a branch should get ready for a coming day, from its own past: the same weekday of the last WEEKS weeks (a
 * Friday is compared with Fridays). For each item, the portions sold on those days and their average; for each
 * ingredient, what those days' orders took from the shelf (the movement log, net of returns), its average, what is on
 * the shelf now and what is missing. A plain average of real days, not a guess about weather or events: a week with no
 * orders at all (closed, or before opening) is left out of the average.
 */
final class Forecast
{
    public const WEEKS = 4;

    /** @var list<CarbonImmutable>|null */
    private ?array $days = null;

    public function __construct(private Branch $branch, private CarbonImmutable $day) {}

    /**
     * The past days compared, newest first: only those the branch sold something on.
     *
     * @return list<CarbonImmutable>
     */
    public function days(): array
    {
        if ($this->days !== null) {
            return $this->days;
        }
        $this->days = [];
        for ($week = 1; $week <= self::WEEKS; $week++) {
            $past = $this->day->subWeeks($week);
            if ($this->orders($past)->exists()) {
                $this->days[] = $past;
            }
        }

        return $this->days;
    }

    /**
     * Portions to expect per item, most first.
     *
     * @return list<array{id: int, name: string, expected: int, average: float, past: list<int>}>
     */
    public function items(): array
    {
        $days = $this->days();
        if ($days === []) {
            return [];
        }
        $sold = [];
        foreach ($days as $i => $past) {
            $rows = OrderItem::query()->whereIn('order_id', $this->orders($past)->select('id'))->whereNotNull('menu_item_id')
                ->selectRaw('menu_item_id, SUM(quantity) as qty')->groupBy('menu_item_id')->pluck('qty', 'menu_item_id');
            foreach ($rows as $itemId => $qty) {
                $sold[$itemId] ??= array_fill(0, count($days), 0);
                $sold[$itemId][$i] = (int) $qty;
            }
        }
        $names = MenuItem::query()->whereIn('id', array_keys($sold))->get(['id', 'name', 'name_en'])->keyBy('id');
        $rows = [];
        foreach ($sold as $itemId => $past) {
            if (! $names->has($itemId)) {
                continue;
            }
            $average = array_sum($past) / count($days);
            $rows[] = ['id' => (int) $itemId, 'name' => tr($names[$itemId]->name, $names[$itemId]->name_en), 'expected' => (int) ceil($average),
                'average' => round($average, 1), 'past' => $past];
        }
        usort($rows, fn (array $a, array $b) => $b['average'] <=> $a['average']);

        return $rows;
    }

    /**
     * What the day should take of each ingredient against the shelf, the biggest shortage first.
     *
     * @return list<array{ingredient: Ingredient, expected: float, stock: float, short: float}>
     */
    public function ingredients(): array
    {
        $days = $this->days();
        if ($days === []) {
            return [];
        }
        $used = [];
        foreach ($days as $past) {
            $rows = StockMovement::query()->where('branch_id', $this->branch->id)->whereIn('type', ['sale', 'return'])
                ->whereBetween('created_at', [local_day_start($past->toDateString()), local_day_end($past->toDateString())])
                ->selectRaw('ingredient_id, SUM(quantity) as qty')->groupBy('ingredient_id')->pluck('qty', 'ingredient_id');
            foreach ($rows as $ingredientId => $qty) {
                $used[$ingredientId] = ($used[$ingredientId] ?? 0) - (float) $qty; // a sale takes stock out (negative)
            }
        }
        $ingredients = Ingredient::query()->whereIn('id', array_keys($used))->where('is_active', true)->get()->keyBy('id');
        $stock = IngredientStock::query()->where('branch_id', $this->branch->id)->whereIn('ingredient_id', array_keys($used))->pluck('quantity', 'ingredient_id');
        $rows = [];
        foreach ($used as $ingredientId => $total) {
            $expected = round(max(0.0, $total) / count($days), 3);
            if (! $ingredients->has($ingredientId) || $expected <= 0) {
                continue;
            }
            $have = (float) ($stock[$ingredientId] ?? 0);
            $rows[] = ['ingredient' => $ingredients[$ingredientId], 'expected' => $expected, 'stock' => $have, 'short' => round(max(0.0, $expected - max(0.0, $have)), 3)]; // a shelf below zero is an uncounted shelf, not a debt
        }
        usort($rows, fn (array $a, array $b) => [$b['short'] * $b['ingredient']->cost_per_unit, $b['expected']] <=> [$a['short'] * $a['ingredient']->cost_per_unit, $a['expected']]);

        return $rows;
    }

    /** The branch's orders of one past day that were not cancelled. */
    private function orders(CarbonImmutable $day)
    {
        return Order::query()->where('branch_id', $this->branch->id)->where('status', '!=', 'cancelled')
            ->whereBetween('created_at', [local_day_start($day->toDateString()), local_day_end($day->toDateString())]);
    }
}
