<?php

namespace App\Services\Marketing;

use App\Models\Coupon;
use App\Models\Customer;
use App\Models\Order;
use App\Services\Entitlements;
use App\Services\Notify\GuestNotifier;
use App\Services\Settings;
use Illuminate\Support\Facades\DB;

/**
 * «اعزم صاحبك»: a guest shares their own menu link (?invite=CODE, on their account page). A friend who is new here
 * gets the gift off their first online order by itself (one hidden coupon of source "referral", checked like the
 * welcome gift: a mobile's first online order only, never the inviter's own mobile); when that order is counted
 * (LoyaltyService::orderCompleted) the guest who invited gets a single-use voucher of the same value, held by them
 * for VOUCHER_DAYS, and a WhatsApp message when the restaurant sends reward messages. Settings referral_*, set on the
 * rewards page; everything stays inside the current restaurant (tenant scope).
 */
final class Referrals
{
    public const SOURCE = 'referral';

    public const TYPES = ['percent', 'amount'];

    /** How long the inviter's voucher is good for. */
    public const VOUCHER_DAYS = 60;

    public const CODE_PATTERN = '[a-f0-9]{10}';

    public static function enabled(): bool
    {
        $s = Settings::all();

        return ($s['referral_enabled'] ?? '0') === '1' && (float) ($s['referral_value'] ?? 0) > 0
            && Entitlements::current()->allows('customers') && Entitlements::current()->allows('loyalty_stamps');
    }

    public static function type(): string
    {
        return Settings::get('referral_type') === 'amount' ? 'amount' : 'percent';
    }

    public static function value(): float
    {
        return round((float) Settings::get('referral_value'), 2);
    }

    /** "10% off" / "50 EGP off". */
    public static function label(): string
    {
        return self::type() === 'amount'
            ? __(':value EGP off', ['value' => money(self::value())])
            : __(':value% off', ['value' => money(self::value())]);
    }

    /** The hidden coupon that takes the gift off the friend's first online order (null when off). */
    public static function coupon(): ?Coupon
    {
        return self::enabled() ? Coupon::query()->where('source', self::SOURCE)->where('is_active', true)->first() : null;
    }

    /** Keeps the hidden coupon in step with the settings (called when the owner saves them). */
    public static function sync(): void
    {
        $coupon = Coupon::query()->where('source', self::SOURCE)->first();
        $on = self::enabled();
        if (! $coupon && ! $on) {
            return;
        }
        $attributes = ['type' => self::type(), 'value' => self::value(), 'is_active' => $on, 'once_per_customer' => true, 'note' => 'اعزم صاحبك'];
        $coupon ? $coupon->update($attributes) : Coupon::query()->create($attributes + ['code' => Coupon::generateCode('FRIEND'), 'source' => self::SOURCE]);
    }

    /** The guest's invite code, made the first time it is needed. */
    public static function code(Customer $customer): string
    {
        if (! is_string($customer->invite_code) || preg_match('/^'.self::CODE_PATTERN.'$/', $customer->invite_code) !== 1) {
            do {
                $code = random_token(5);
            } while (Customer::query()->where('invite_code', $code)->exists());
            $customer->forceFill(['invite_code' => $code])->save();
        }

        return $customer->invite_code;
    }

    /** The link the guest shares: the restaurant's menu with their code. */
    public static function link(Customer $customer): string
    {
        return tenant()->url('?invite='.self::code($customer));
    }

    /** The guest behind an invite code, unless $phone (the friend ordering) is that guest's own mobile. */
    public static function inviter(mixed $code, ?string $phone): ?Customer
    {
        if (! is_string($code) || preg_match('/^'.self::CODE_PATTERN.'$/', $code) !== 1 || ! $phone) {
            return null;
        }
        $inviter = Customer::query()->where('invite_code', $code)->first();

        return $inviter && ! in_array($phone, array_filter([$inviter->phone, $inviter->phone_2]), true) ? $inviter : null;
    }

    /**
     * The friend's order was counted: the guest who invited them gets their voucher, once per order. Called inside the
     * loyalty transaction (the order row is locked).
     */
    public static function orderCounted(Order $order): ?Coupon
    {
        if (! $order->referred_by_customer_id || $order->referral_rewarded_at || ! self::enabled()) {
            return null;
        }
        $inviter = Customer::query()->find($order->referred_by_customer_id);
        if (! $inviter) {
            return null;
        }
        $voucher = Coupon::query()->create([
            'code' => Coupon::generateCode(), 'source' => 'voucher', 'customer_id' => $inviter->id,
            'type' => self::type(), 'value' => self::value(), 'min_order' => 0,
            'expires_at' => local_day_end(local_at()->addDays(self::VOUCHER_DAYS)), 'max_uses' => 1, 'once_per_customer' => true,
            'note' => 'اعزم صاحبك: طلب #'.$order->number,
        ]);
        $order->forceFill(['referral_rewarded_at' => now()])->save();
        $reward = __(':gift on your next order with the code :code (a friend you invited ordered)', ['gift' => $voucher->headline(), 'code' => $voucher->code]);
        DB::afterCommit(fn () => app(GuestNotifier::class)->rewardEarned($inviter, $reward));

        return $voucher;
    }

    /**
     * What the guest's account page shows: the link, the gift, how many friends ordered and the vouchers still unused.
     *
     * @return array{link: string, gift: string, friends: int, vouchers: list<array{code: string, label: string, until: ?string}>}|null
     */
    public static function forAccount(Customer $customer): ?array
    {
        if (! self::enabled()) {
            return null;
        }
        $vouchers = Coupon::query()->where('source', 'voucher')->where('customer_id', $customer->id)->where('is_active', true)
            ->where('note', 'like', 'اعزم صاحبك%')->whereColumn('uses', '<', 'max_uses')
            ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()))->latest('id')->limit(10)->get();

        return [
            'link' => self::link($customer),
            'gift' => self::label(),
            'friends' => Order::query()->where('referred_by_customer_id', $customer->id)->whereNotNull('referral_rewarded_at')->count(),
            'vouchers' => $vouchers->map(fn (Coupon $c) => ['code' => $c->code, 'label' => $c->headline(), 'until' => $c->expires_at ? local_time($c->expires_at, 'Y/m/d') : null])->all(),
        ];
    }
}
