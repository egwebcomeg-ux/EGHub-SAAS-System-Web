<?php

namespace App\Jobs;

use App\Models\Customer;
use App\Services\Loyalty\CardState;
use App\Services\Loyalty\GoogleWalletApi;
use App\Services\Loyalty\WalletPasses;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Puts a guest's card as it is now (stamps or points, balance, tier) into the pass they saved in Google Wallet.
 * Queued a few seconds after the change, once per guest (a paid order that stamps the card and moves the balance
 * sends one update). Tenant context is restored by stancl's QueueTenancyBootstrapper, so only this restaurant's
 * guest is read. A guest who opened "Save" but never saved has no pass at Google: their mark is cleared.
 */
class SyncGoogleWalletCard implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 3;

    public int $timeout = 60;

    /** @var list<int> */
    public array $backoff = [60, 300];

    public int $uniqueFor = 60;

    public function __construct(public string $tenantId, public int $customerId)
    {
        $this->delay(now()->addSeconds(10))->afterCommit();
    }

    /** Whether the platform has Google Wallet set up (checked before any guest is loaded). */
    public static function enabled(): bool
    {
        return filled(config('services.wallet.google.issuer_id'));
    }

    public function uniqueId(): string
    {
        return $this->tenantId.':'.$this->customerId;
    }

    /** Queues the update when Google Wallet is set up and this guest opened "Save to Google Wallet". */
    public static function forCustomer(?Customer $customer): void
    {
        if ($customer === null || $customer->google_wallet_at === null || ! self::enabled()) {
            return;
        }
        self::dispatch((string) $customer->tenant_id, (int) $customer->getKey());
    }

    public function handle(CardState $cards, WalletPasses $passes, GoogleWalletApi $api): void
    {
        $customer = Customer::query()->find($this->customerId);
        if ($customer === null || $customer->google_wallet_at === null) {
            return;
        }
        // a queue worker serves no address: the pass carries the restaurant's own links
        $state = $cards->for($customer, canonical: true);
        $object = $state ? $passes->googleObjectFor($state) : null;
        if ($object === null) {
            return;
        }
        $result = $api->updateObject($object);
        if ($result === GoogleWalletApi::NOT_SAVED && $customer->google_wallet_at->lt(now()->subDay())) {
            $customer->forceFill(['google_wallet_at' => null])->saveQuietly();
        } elseif ($result === GoogleWalletApi::FAILED) {
            $this->release($this->backoff[min($this->attempts() - 1, count($this->backoff) - 1)]);
        }
    }
}
