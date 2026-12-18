<?php

namespace App\Billing;

use App\Models\AddonPrice;
use App\Models\Branch;
use App\Models\Invoice;
use App\Models\Lead;
use App\Models\Payment;
use App\Models\Plan;
use App\Models\PlatformAdmin;
use App\Models\Subscription;
use App\Models\SubscriptionAddon;
use App\Models\SubscriptionChange;
use App\Models\Tenant;
use App\Models\TenantDiscount;
use App\Notifications\PaymentClaimed;
use App\Notifications\PaymentConfirmed;
use App\Services\Audit;
use App\Services\Entitlements;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;

/**
 * Subscription money rules in one place (adapted from Davaya):
 *  - choosing a plan restarts the period today; the unused value of a paid period is credited;
 *  - renewing the same plan extends the period from its end;
 *  - a payment is applied exactly once (payments.idempotency_key is unique);
 *  - manual transfers (InstaPay / Vodafone Cash) are "claimed" by the restaurant and confirmed by EgWeb;
 *  - online payments (App\Billing\OnlinePayments) are confirmed by the gateway's signed webhook through markPaid.
 */
final class Billing
{
    public const GRACE_DAYS = 5;

    /** Unused value of the current paid period (0 during trial or when nothing was paid). */
    public function credit(Subscription $sub): float
    {
        if ($sub->status !== 'active' || ! $sub->current_period_end || ! $sub->current_period_start || ! $sub->period_value) {
            return 0.0;
        }
        $total = max(1, $sub->current_period_start->diffInSeconds($sub->current_period_end));
        $left = max(0, now()->diffInSeconds($sub->current_period_end, false));

        return round((float) $sub->period_value * min(1, $left / $total), 2);
    }

    /**
     * What a plan invoice bills. $packKeys is the set of module packs a custom plan is bought with (CustomPlan): they
     * replace the add-ons on the subscription. Moving to another plan leaves out the packs whose features the new
     * plan already has, and prices the rest for it.
     *
     * @param  list<string>|null  $packKeys
     * @return array{lines: list<array{label:string, amount:float}>, subtotal: float, discount: float, total: float, renewal: bool, tenant_discount_id: ?int}
     */
    public function quote(Tenant $tenant, Plan $plan, int $months, ?array $packKeys = null): array
    {
        $months = in_array($months, Plan::CYCLES, true) ? $months : 1;
        $sub = $tenant->subscription()->with('plan', 'addons')->first();
        $switching = $sub && $sub->plan_id !== $plan->id;
        $addons = $packKeys !== null ? $this->packsAsAddons($packKeys) : $this->keptAddons($sub, $plan);
        // the same custom plan bought again with other modules is a new period, not a renewal
        $samePacks = $packKeys === null || ($sub && collect($packKeys)->sort()->values()->all() === $sub->addons->pluck('key')->sort()->values()->all());
        $renewal = $sub && $sub->status === 'active' && $sub->plan_id === $plan->id && $sub->cycle_months === $months && $samePacks;

        $full = round($plan->monthly_price * $months, 2);
        $price = $plan->priceFor($months);
        $lines = [['label' => __(':plan plan — :cycle', ['plan' => $plan->displayName(), 'cycle' => cycle_label($months)]), 'amount' => $full]];
        if ($full - $price > 0) {
            $lines[] = ['label' => __(':pct% discount for :cycle', ['pct' => money($plan->cycle_discounts[(string) $months] ?? 0), 'cycle' => cycle_label($months)]), 'amount' => -round($full - $price, 2)];
        }
        // add-ons already on the subscription are billed with the plan for the same cycle, with the cycle's discount
        $pct = (float) ($plan->cycle_discounts[(string) $months] ?? 0);
        $from = $renewal && $sub->current_period_end?->isFuture() ? $sub->current_period_end : now();
        $offerUntil = LaunchOffer::until($sub, $plan);
        $modulesMonthly = 0.0;
        foreach ($addons as $addon) {
            $price = AddonPrice::query()->where('key', $addon->key)->first();
            // per-branch packs follow the current number of branches; a new plan or a new pick is priced for that plan
            $unit = $price && ($price->per_branch || $switching || $packKeys !== null) ? $price->priceFor($tenant, $plan) : $addon->unit_price;
            $modulesMonthly += $unit * $addon->quantity;
            $free = $addon->key === LaunchOffer::ADDON ? LaunchOffer::freeMonths($offerUntil, $from, $months) : 0;
            $charged = $addon->quantity * $months - $free;
            $full += round($unit * $addon->quantity * $months, 2);
            // the extra branch of a subscription whose launch offer is over says so on the first invoice that bills it
            $offerEnded = $addon->key === LaunchOffer::ADDON && $sub?->branch_offer_until && ! $sub->branch_offer_until->greaterThan($from);
            if ($charged > 0) {
                $lines[] = ['label' => ($offerEnded ? __('Extra branch — launch offer ended') : ($price?->displayName() ?? $addon->key))
                    .($addon->quantity > 1 ? " × {$addon->quantity}" : '').' — '.cycle_label($months)
                    .($pct > 0 ? ' ('.__(':pct% off', ['pct' => money($pct)]).')' : ''),
                    'amount' => round($unit * $charged * (1 - $pct / 100), 2)];
            }
            if ($free > 0) {
                $lines[] = ['label' => __('Extra branch: launch offer, free until :date', ['date' => local_time($offerUntil, 'Y/m/d')]), 'amount' => 0.0];
            }
        }
        // a custom plan costs at least its minimum a month, whatever is ticked
        if ($plan->isCustom() && $modulesMonthly < PricingRules::customMinimum()) {
            $topUp = (PricingRules::customMinimum() - $modulesMonthly) * $months;
            $full += round($topUp, 2);
            $lines[] = ['label' => __('Up to your plan\'s minimum of :amount EGP a month', ['amount' => money(PricingRules::customMinimum())]).' — '.cycle_label($months)
                .($pct > 0 ? ' ('.__(':pct% off', ['pct' => money($pct)]).')' : ''), 'amount' => round($topUp * (1 - $pct / 100), 2)];
        }
        // a discount given on a sales call (admin › متابعة العملاء) takes its % off what this invoice bills
        $teamDiscount = TenantDiscount::usableFor($tenant);
        $teamDiscountId = null;
        if ($teamDiscount) {
            $off = round(max(0, array_sum(array_column($lines, 'amount'))) * $teamDiscount->percent / 100);
            if ($off > 0) {
                $lines[] = ['label' => __('EgHub team discount :pct%', ['pct' => money($teamDiscount->percent)]), 'amount' => -$off];
                $teamDiscountId = $teamDiscount->id;
            }
        }
        $credit = $sub && ! $renewal ? $this->credit($sub) : 0.0;
        if ($credit > 0) {
            $lines[] = ['label' => __('Unused balance of your current plan'), 'amount' => -$credit];
        }
        $total = round(max(0, array_sum(array_column($lines, 'amount'))), 2);

        return ['lines' => $lines, 'subtotal' => $full, 'discount' => round($full - $total, 2), 'total' => $total, 'renewal' => $renewal,
            'tenant_discount_id' => $teamDiscountId];
    }

    /**
     * Open invoice for a plan/cycle; an identical open one is reused, other open plan invoices are voided. A custom
     * plan comes with the module packs it is bought with ($packKeys, kept on the invoice and switched on when paid).
     *
     * @param  list<string>|null  $packKeys
     */
    public function invoiceForPlan(Tenant $tenant, Plan $plan, int $months, ?array $packKeys = null): Invoice
    {
        if ($plan->isCustom() && $packKeys === null) {
            // renewing a custom plan: the modules it has now
            $packKeys = $tenant->subscription()->first()?->addons()->pluck('key')->all() ?? [];
        }
        $packKeys = $packKeys === null ? null : collect($packKeys)->unique()->sort()->values()->all();
        if ($plan->isArchived()) {
            throw new \DomainException('The '.$plan->code.' plan is archived and no longer sold.');
        }
        if ($plan->isContactSales()) {
            // Enterprise is agreed with sales and set by EgWeb from the super admin, never invoiced from the dashboard
            throw new \DomainException('The '.$plan->code.' plan is sold through sales only.');
        }
        $q = $this->quote($tenant, $plan, $months, $packKeys);

        return DB::transaction(function () use ($tenant, $plan, $months, $q, $packKeys) {
            $open = Invoice::query()->where('tenant_id', $tenant->id)->where('status', 'open')->where('kind', 'subscription')->get();
            $same = $open->first(fn (Invoice $i) => $i->plan_id === $plan->id && $i->cycle_months === $months && abs($i->total - $q['total']) < 0.01
                && ($i->meta['packs'] ?? null) === $packKeys);
            if ($same) {
                return $same;
            }
            $this->voidUnclaimed($open);

            $invoice = Invoice::query()->create([
                'tenant_id' => $tenant->id, 'number' => 'TMP-'.random_token(6), 'kind' => 'subscription',
                'plan_id' => $plan->id, 'cycle_months' => $months, 'lines' => $q['lines'], 'subtotal' => $q['subtotal'],
                'discount' => $q['discount'], 'total' => $q['total'], 'status' => 'open', 'due_at' => now()->addDays(3),
                'meta' => array_filter(['renewal' => $q['renewal'], 'tenant_discount_id' => $q['tenant_discount_id'], 'packs' => $packKeys], fn ($v) => $v !== null),
            ]);
            $invoice->update(['number' => 'EGM-'.local_at()->format('Ym').'-'.str_pad((string) $invoice->id, 5, '0', STR_PAD_LEFT)]);

            return $invoice->fresh();
        });
    }

    /**
     * Invoice for adding a pack (POS, kitchen display...) or extra branch/staff. During a paid period it is prorated
     * to the period end (the next renewal then bills it for the whole cycle); otherwise one month.
     */
    public function invoiceForAddon(Tenant $tenant, AddonPrice $addon, int $quantity = 1): Invoice
    {
        $sub = $tenant->subscription()->with('plan')->first();
        $paidPeriod = $sub && $sub->status === 'active' && $sub->current_period_end?->isFuture();
        $months = $paidPeriod ? max(0.1, round(now()->diffInDays($sub->current_period_end) / 30, 2)) : 1;
        // a paid 6 or 12 months cycle gives its discount to what is added during it
        $pct = $paidPeriod ? (float) ($sub->plan?->cycle_discounts[(string) $sub->cycle_months] ?? 0) : 0.0;
        $monthly = $addon->priceFor($tenant, $sub?->plan) * $quantity;
        // on a custom plan below its minimum, what the minimum already pays for is not billed again
        $covered = $sub?->plan?->isCustom() && $addon->isFeaturePack() ? $this->coveredByMinimum($tenant, $sub, $monthly) : 0.0;
        $amount = round(($monthly - $covered) * $months * (1 - $pct / 100));
        $label = $addon->displayName().($quantity > 1 ? " × $quantity" : '').' — '
            .($paidPeriod ? __('until :date', ['date' => local_time($sub->current_period_end, 'Y/m/d')]) : cycle_label(1))
            .($pct > 0 ? ' ('.__(':pct% off', ['pct' => money($pct)]).')' : '')
            .($covered > 0 ? ' — '.__(':amount EGP of it is in your plan\'s minimum', ['amount' => money($covered)]) : '');
        if ($addon->isCreditPack()) {
            // message credits are bought once, whatever the subscription period
            $amount = round((float) $addon->monthly_price * $quantity);
            $label = $addon->displayName().($quantity > 1 ? " × $quantity" : '');
        } elseif ($this->launchOfferCoversNextBranch($sub, $addon)) {
            // the first extra branch of a Complete subscription is free while its launch offer lasts
            $until = $sub->branch_offer_until;
            $paidMonths = $until->greaterThanOrEqualTo($sub->current_period_end) ? 0 : round($until->diffInDays($sub->current_period_end) / 30, 2);
            $amount = round($addon->priceFor($tenant) * $paidMonths * (1 - $pct / 100));
            $label = __('Extra branch: launch offer, free until :date', ['date' => local_time($until, 'Y/m/d')]);
        }

        return DB::transaction(function () use ($tenant, $addon, $quantity, $amount, $label) {
            $this->voidUnclaimed(Invoice::query()->where('tenant_id', $tenant->id)->where('status', 'open')->where('kind', 'addon')
                ->where('meta->addon', $addon->key)->get());
            $invoice = Invoice::query()->create([
                'tenant_id' => $tenant->id, 'number' => 'TMP-'.random_token(6), 'kind' => 'addon',
                'lines' => [['label' => $label, 'amount' => $amount]], 'subtotal' => $amount, 'discount' => 0, 'total' => $amount,
                'status' => 'open', 'due_at' => now()->addDays(3), 'meta' => ['addon' => $addon->key, 'quantity' => $quantity],
            ]);
            $invoice->update(['number' => 'EGM-'.local_at()->format('Ym').'-'.str_pad((string) $invoice->id, 5, '0', STR_PAD_LEFT)]);

            return $invoice->fresh();
        });
    }

    /**
     * Modules added to a custom plan during its paid period (the builder on the billing page) in one invoice,
     * prorated to the period end like invoiceForAddon. $remove are packs that leave when it is paid (a module swapped
     * for a bundle that covers it), so nothing stops before what replaces it is on. What the plan's minimum, or the
     * packs that leave, already paid for is taken off.
     *
     * @param  Collection<int, AddonPrice>  $add
     * @param  list<string>  $remove
     */
    public function invoiceForCustomPacks(Tenant $tenant, Collection $add, array $remove = []): Invoice
    {
        $sub = $tenant->subscription()->with('plan', 'addons')->firstOrFail();
        $months = max(0.1, round(now()->diffInDays($sub->current_period_end) / 30, 2));
        $pct = (float) ($sub->plan->cycle_discounts[(string) $sub->cycle_months] ?? 0);
        $until = __('until :date', ['date' => local_time($sub->current_period_end, 'Y/m/d')]).($pct > 0 ? ' ('.__(':pct% off', ['pct' => money($pct)]).')' : '');
        $lines = [];
        foreach ($add as $pack) {
            $lines[] = ['label' => $pack->displayName().' — '.$until, 'amount' => round($pack->priceFor($tenant, $sub->plan) * $months * (1 - $pct / 100))];
        }
        // the monthly price after the change against before it, both at least the minimum
        $before = $sub->addons->sum(fn (SubscriptionAddon $a) => $this->monthlyOf($tenant, $sub->plan, $a));
        $staying = $sub->addons->reject(fn (SubscriptionAddon $a) => in_array($a->key, $remove, true))->sum(fn (SubscriptionAddon $a) => $this->monthlyOf($tenant, $sub->plan, $a));
        $after = $staying + $add->sum(fn (AddonPrice $p) => $p->priceFor($tenant, $sub->plan));
        $due = round(max(0, max(PricingRules::customMinimum(), $after) - max(PricingRules::customMinimum(), $before)) * $months * (1 - $pct / 100));
        $sum = array_sum(array_column($lines, 'amount'));
        if ($sum - $due > 0) {
            $lines[] = ['label' => __('Already paid in your plan (its minimum, or the modules that leave)'), 'amount' => -round($sum - $due, 2)];
        }
        $total = round(max(0, array_sum(array_column($lines, 'amount'))), 2);

        return DB::transaction(function () use ($tenant, $add, $remove, $lines, $total) {
            $this->voidUnclaimed(Invoice::query()->where('tenant_id', $tenant->id)->where('status', 'open')->where('kind', 'addon')
                ->whereNotNull('meta->custom_add')->get());
            $invoice = Invoice::query()->create([
                'tenant_id' => $tenant->id, 'number' => 'TMP-'.random_token(6), 'kind' => 'addon',
                'lines' => $lines, 'subtotal' => $total, 'discount' => 0, 'total' => $total, 'status' => 'open', 'due_at' => now()->addDays(3),
                'meta' => ['custom_add' => $add->pluck('key')->values()->all(), 'custom_remove' => array_values($remove)],
            ]);
            $invoice->update(['number' => 'EGM-'.local_at()->format('Ym').'-'.str_pad((string) $invoice->id, 5, '0', STR_PAD_LEFT)]);

            return $invoice->fresh();
        });
    }

    /** Whether the next extra branch this subscription buys is its first one, inside its launch offer. */
    public function launchOfferCoversNextBranch(?Subscription $sub, AddonPrice $addon): bool
    {
        if ($addon->key !== LaunchOffer::ADDON || ! $sub || $sub->status !== 'active' || ! $sub->branch_offer_until?->isFuture()
            || ! $sub->current_period_end?->isFuture() || $sub->plan?->code !== LaunchOffer::PLAN) {
            return false;
        }

        return (int) $sub->addons()->where('key', LaunchOffer::ADDON)->value('quantity') === 0;
    }

    /**
     * A Complete subscription that becomes paid inside its launch offer while it already runs more active branches
     * than its plan includes (the free second branch counted in its limit, LaunchOffer::coversBranchNow): that branch
     * becomes its first `branches` add-on. quote() bills it at 0 until branch_offer_until and at its price from the
     * first renewal after it. Nothing happens once the subscription has a branch add-on, so paying again adds nothing.
     */
    public function claimLaunchOfferBranch(Tenant $tenant): bool
    {
        $sub = $tenant->subscription()->with('plan', 'addons')->first();
        if (! LaunchOffer::coversBranchNow($sub) || $sub->status !== 'active' || (int) $sub->addons->firstWhere('key', LaunchOffer::ADDON)?->quantity > 0) {
            return false;
        }
        $included = $sub->plan->entitlements()['limits']['branches'] ?? null;
        $active = Branch::query()->withoutGlobalScopes()->where('tenant_id', $tenant->id)->where('is_active', true)->count();
        $covered = $included === null ? 0 : min(1, $active - (int) $included);
        if ($covered <= 0 || ! AddonPrice::query()->where('key', LaunchOffer::ADDON)->exists()) {
            return false;
        }
        $this->setAddon($tenant, LaunchOffer::ADDON, $covered);
        $tenant->run(fn () => Audit::record('billing.launch_offer_branch_added', LaunchOffer::ADDON, [
            'quantity' => $covered, 'branches' => $active, 'free_until' => local_today($sub->branch_offer_until),
        ]));

        return true;
    }

    /** Switches an add-on on or off for a restaurant (paid invoice, or EgWeb granting it by hand). */
    public function setAddon(Tenant $tenant, string $key, int $quantity): void
    {
        $sub = $tenant->subscription()->firstOrFail();
        if ($quantity <= 0) {
            $sub->addons()->where('key', $key)->delete();
        } else {
            $price = AddonPrice::query()->where('key', $key)->firstOrFail();
            $sub->addons()->updateOrCreate(['key' => $key], ['quantity' => $quantity, 'unit_price' => $price->priceFor($tenant, $sub->plan)]);
            // a pack that covers smaller packs replaces them (e.g. the full operations bundle)
            if ($price->isFeaturePack() && $price->features) {
                $covered = AddonPrice::query()->where('type', 'feature')->where('key', '!=', $key)->get()
                    ->filter(fn (AddonPrice $p) => $p->features && array_diff($p->features, $price->features) === [])->pluck('key');
                $sub->addons()->whereIn('key', $covered)->delete();
            }
        }
        Entitlements::flush();
    }

    /**
     * An add-on paid outside a paid period (the free plan has no end, a trial is not paid) was billed one month
     * (invoiceForAddon): it ends a month from now, or a month after its date when it is paid again before it ends.
     * In a paid period it has no date of its own and follows the subscription.
     */
    private function datePaidMonth(Tenant $tenant, string $key, bool $boughtOnce): void
    {
        $sub = $tenant->subscription()->first();
        $addon = $sub?->addons()->where('key', $key)->first();
        if (! $addon || $boughtOnce) {
            return;
        }
        $paidPeriod = $sub->status === 'active' && $sub->current_period_end?->isFuture();
        $from = $addon->expires_at?->isFuture() ? $addon->expires_at : now();
        $addon->update(['expires_at' => $paidPeriod ? null : $from->copy()->addMonthNoOverflow()]);
        Entitlements::flush($tenant->getTenantKey());
    }

    /**
     * A new invoice replaces the open ones of its kind, except one the restaurant already said it paid by transfer
     * (a pending claim): that one stays open until EgWeb confirms or refuses the transfer, so the money is never lost.
     *
     * @param  Collection<int, Invoice>  $open
     */
    private function voidUnclaimed(Collection $open): void
    {
        $claimed = Payment::query()->whereIn('invoice_id', $open->modelKeys())->where('status', 'pending')
            ->whereNotIn('gateway', Payment::ONLINE_GATEWAYS)->pluck('invoice_id')->all();
        $open->reject(fn (Invoice $i) => in_array($i->id, $claimed, true))->each->update(['status' => 'void']);
    }

    /** The restaurant says it transferred the money: recorded as a pending payment for EgWeb to confirm. */
    public function claimManualPayment(Invoice $invoice, string $method, string $reference, ?string $sender): Payment
    {
        // one open claim per invoice; an online checkout left pending (Payment::ONLINE_GATEWAYS) is a separate attempt
        $payment = Payment::query()->where('invoice_id', $invoice->id)->where('status', 'pending')
            ->whereNotIn('gateway', Payment::ONLINE_GATEWAYS)->first() ?? new Payment(['invoice_id' => $invoice->id, 'status' => 'pending']);
        $payment->fill(['gateway' => $method, 'reference' => $reference, 'idempotency_key' => 'claim:'.$invoice->id.':'.random_token(4),
            'amount' => $invoice->total, 'payload' => ['sender' => $sender]])->save();
        Notification::send(PlatformAdmin::notifiable('billing.manage'), new PaymentClaimed($payment));

        return $payment;
    }

    /**
     * Records a successful payment and applies the invoice. Idempotent: the same key (gateway transaction id,
     * or the admin confirmation) is applied once; later deliveries return false and change nothing.
     * $attempt is the online checkout being settled (its row becomes the succeeded payment); without it the pending
     * manual claim is the one confirmed, or a new payment row is written.
     *
     * @param  array<string, mixed>  $extra  more payment columns to store (method, installments ...)
     */
    public function markPaid(Invoice $invoice, string $gateway, ?string $reference, float $amount, string $idempotencyKey, ?int $recordedBy = null,
        ?Payment $attempt = null, array $extra = []): bool
    {
        $applied = DB::transaction(function () use ($invoice, $gateway, $reference, $amount, $idempotencyKey, $recordedBy, $attempt, $extra) {
            $invoice = Invoice::query()->lockForUpdate()->find($invoice->id);
            if ($invoice->status !== 'open' || Payment::query()->where('idempotency_key', $idempotencyKey)->exists()) {
                return false;
            }
            $pending = $attempt && $attempt->invoice_id === $invoice->id
                ? Payment::query()->lockForUpdate()->find($attempt->id)
                : Payment::query()->where('invoice_id', $invoice->id)->where('status', 'pending')
                    ->whereNotIn('gateway', Payment::ONLINE_GATEWAYS)->first();
            if ($pending) {
                $pending->update(['status' => 'succeeded', 'gateway' => $gateway, 'reference' => $reference ?? $pending->reference,
                    'amount' => $amount, 'idempotency_key' => $idempotencyKey, 'recorded_by' => $recordedBy, 'failure_reason' => null] + $extra);
            } else {
                Payment::query()->create(['invoice_id' => $invoice->id, 'gateway' => $gateway, 'reference' => $reference,
                    'idempotency_key' => $idempotencyKey, 'amount' => $amount, 'status' => 'succeeded', 'recorded_by' => $recordedBy] + $extra);
            }
            $invoice->update(['status' => 'paid', 'paid_at' => now()]);
            $this->apply($invoice);
            $this->settleSales($invoice);

            return true;
        });
        if ($applied) {
            Notification::send($invoice->tenant->owners(), new PaymentConfirmed($invoice->fresh()));
        }

        return $applied;
    }

    /**
     * The sales side of a paid invoice: the team discount it carried uses one of its invoices, and a restaurant that
     * paid for a plan or a monthly add-on is a won lead of the follow-up. A pack of WhatsApp credits alone is not a
     * subscription: the lead stays open, and the deal is counted when the restaurant subscribes.
     */
    private function settleSales(Invoice $invoice): void
    {
        if ($id = $invoice->meta['tenant_discount_id'] ?? null) {
            TenantDiscount::query()->whereKey($id)->whereColumn('invoices_used', '<', 'invoices')->increment('invoices_used');
        }
        $creditsOnly = $invoice->kind === 'addon' && AddonPrice::query()->where('key', $invoice->meta['addon'] ?? '')->first()?->isCreditPack();
        if ($invoice->total > 0 && ! $creditsOnly) {
            Lead::markWon($invoice->tenant, $invoice);
        }
    }

    /**
     * A paid plan invoice: new period (or extension on renewal), restaurant back online. A paid add-on: switched on.
     * A paid credit pack: its messages are added to the restaurant's WhatsApp credits.
     */
    private function apply(Invoice $invoice): void
    {
        $tenant = $invoice->tenant;
        if ($invoice->kind === 'addon' && ($pack = AddonPrice::query()->where('key', $invoice->meta['addon'] ?? '')->first())?->isCreditPack()) {
            // WhatsApp credits go to the wallet; the subscription is not touched
            app(Credits::class)->add($tenant, (int) $pack->credits * (int) ($invoice->meta['quantity'] ?? 1), 'purchase', $invoice->number);

            return;
        }
        if ($invoice->kind === 'addon' && isset($invoice->meta['custom_add'])) {
            foreach ($invoice->meta['custom_remove'] ?? [] as $key) {
                $this->setAddon($tenant, $key, 0);
            }
            foreach ($invoice->meta['custom_add'] as $key) {
                $this->setAddon($tenant, $key, 1);
            }

            return;
        }
        if ($invoice->kind === 'addon') {
            $current = (int) $tenant->subscription()->first()?->addons()->where('key', $invoice->meta['addon'])->value('quantity');
            $price = AddonPrice::query()->where('key', $invoice->meta['addon'])->first();
            $this->setAddon($tenant, $invoice->meta['addon'], $price?->isFeaturePack() ? 1 : $current + (int) ($invoice->meta['quantity'] ?? 1));
            $this->datePaidMonth($tenant, $invoice->meta['addon'], (bool) $price?->isCreditPack());

            return;
        }
        $sub = $tenant->subscription()->first();
        $months = (int) $invoice->cycle_months;
        $renewal = (bool) ($invoice->meta['renewal'] ?? false) && $sub && $sub->current_period_end?->isFuture();

        $start = $renewal ? $sub->current_period_start : now();
        $end = ($renewal ? $sub->current_period_end->copy() : now())->addMonthsNoOverflow($months);

        // moving to another plan: the packs it already includes go, the others are priced for it (decided before the move)
        $kept = $sub && $sub->plan_id !== $invoice->plan_id && ! isset($invoice->meta['packs'])
            ? $this->keptAddons($sub->load('addons'), $invoice->plan)->pluck('quantity', 'key')->all() : null;
        SubscriptionChange::because('payment', fn () => Subscription::query()->updateOrCreate(['tenant_id' => $tenant->id], [
            'plan_id' => $invoice->plan_id, 'status' => 'active', 'cycle_months' => $months, 'trial_ends_at' => null,
            'current_period_start' => $start, 'current_period_end' => $end, 'grace_ends_at' => null, 'reminded_at' => null,
            'period_value' => $invoice->total,
        ]));
        if (isset($invoice->meta['packs'])) {
            // a custom plan: exactly the module packs it was bought with
            $this->syncPacks($tenant, array_fill_keys($invoice->meta['packs'], 1));
        } elseif ($kept !== null) {
            $this->syncPacks($tenant, $kept);
        }
        // what was bought by the month before this period now follows the subscription, like every add-on of a paid period
        $tenant->subscription()->first()?->addons()->whereNotNull('expires_at')->update(['expires_at' => null]);
        LaunchOffer::grant($tenant->subscription()->first(), $start);
        $this->claimLaunchOfferBranch($tenant);
        if ($tenant->isSuspended()) {
            $tenant->update(['status' => 'active', 'suspended_at' => null]);
        }
        Entitlements::flush();
    }

    /**
     * The add-ons a subscription keeps on $plan: all of them on its own plan; on another plan, not the feature packs
     * whose features that plan already has.
     *
     * @return Collection<int, SubscriptionAddon>
     */
    private function keptAddons(?Subscription $sub, Plan $plan): Collection
    {
        $addons = collect($sub?->addons ?? []);
        if (! $sub || $sub->plan_id === $plan->id) {
            return $addons;
        }
        $features = $plan->entitlements()['features'];
        $packs = AddonPrice::query()->whereIn('key', $addons->pluck('key'))->get()->keyBy('key');

        return $addons->reject(function (SubscriptionAddon $addon) use ($packs, $features) {
            $pack = $packs->get($addon->key);

            return $pack && $pack->isFeaturePack() && $pack->features && collect($pack->features)->every(fn (string $f) => ! empty($features[$f]));
        })->values();
    }

    /**
     * @param  list<string>  $keys
     * @return Collection<int, SubscriptionAddon> unsaved add-on rows, one of each pack
     */
    private function packsAsAddons(array $keys): Collection
    {
        return collect($keys)->unique()->values()->map(fn (string $key) => new SubscriptionAddon(['key' => $key, 'quantity' => 1, 'unit_price' => 0]));
    }

    /**
     * Makes the subscription's add-ons exactly these (key => quantity), each priced for its plan now.
     *
     * @param  array<string, int>  $packs
     */
    private function syncPacks(Tenant $tenant, array $packs): void
    {
        $sub = $tenant->subscription()->firstOrFail();
        $sub->addons()->whereNotIn('key', array_keys($packs))->delete();
        foreach ($packs as $key => $quantity) {
            if (AddonPrice::query()->where('key', $key)->exists()) {
                $this->setAddon($tenant, (string) $key, (int) $quantity);
            }
        }
    }

    /** What one add-on of the subscription costs a month on its plan now. */
    private function monthlyOf(Tenant $tenant, Plan $plan, SubscriptionAddon $addon): float
    {
        $price = AddonPrice::query()->where('key', $addon->key)->first();

        return ($price && $price->per_branch ? $price->priceFor($tenant, $plan) : (float) $addon->unit_price) * $addon->quantity;
    }

    /** The part of a pack added to a custom plan that the plan's minimum already pays for. */
    private function coveredByMinimum(Tenant $tenant, Subscription $sub, float $monthly): float
    {
        $before = $sub->addons()->get()->sum(fn (SubscriptionAddon $a) => $this->monthlyOf($tenant, $sub->plan, $a));

        return min($monthly, max(0, PricingRules::customMinimum() - $before));
    }
}
