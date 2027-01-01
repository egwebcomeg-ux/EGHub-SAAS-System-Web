<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\DeviceToken;
use App\Models\Order;
use App\Models\PlatformSetting;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Orders\OrderService;
use App\Services\Push\WebPushClient;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TenantTestCase;

/** Notifications to the browser of a computer (Web Push), without the phones' apps (FCM is not configured here). */
class WebPushTest extends TenantTestCase
{
    private const ENDPOINT = 'https://fcm.googleapis.com/fcm/send/';

    /** A pair made for these tests only (PHP on Windows has no openssl.cnf to make one with). */
    private const KEYS = [
        'publicKey' => 'BFcKOC5b8XhPFDIevFVUfpO-nFU8OfFzlorxN3Hai2Gx6TXR5SsEJMO8D6OjUmbW0xvE3hIowgyLWAgxmk3bSDo',
        'privateKey' => 'ZLNKRfkmOlvOFjYd93FPym9RkRgg2If6ozQk-_wITGg',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.fcm.project_id' => null, 'services.fcm.credentials' => null]);
        $this->app->bind(WebPushClient::class, fn () => new class(self::KEYS) extends WebPushClient
        {
            public function __construct(private array $pair) {}

            protected function newKeys(): array
            {
                return $this->pair;
            }
        });
    }

    private function subscribe(User $user, string $name, ?string $endpoint = null)
    {
        return $this->actingAs($user)->postJson($this->dashUrl('/devices/web-push'), [
            'endpoint' => $endpoint ?? self::ENDPOINT.$name, 'p256dh' => self::KEYS['publicKey'], 'auth' => 'AAAAAAAAAAAAAAAAAAAAAA', 'device' => 'Chrome · Windows',
        ]);
    }

    private function order(Tenant $tenant, string $source): Order
    {
        $item = $this->item($tenant, 'Pizza', 100);

        return $this->as($tenant, fn () => app(OrderService::class)->place([
            'items' => [['item_id' => $item->id, 'qty' => 1]], 'customer_name' => 'Mona', 'customer_phone' => '01012345678', 'source' => $source, 'type' => 'takeaway',
        ], Branch::query()->first()));
    }

    public function test_one_key_pair_is_made_for_the_platform_and_kept_encrypted(): void
    {
        $a = $this->restaurant('cafe-a');
        $b = $this->restaurant('cafe-b');

        $this->getJson($this->dashUrl('/devices/web-push'))->assertUnauthorized();
        $this->actingAs($this->owner($a))->getJson($this->dashUrl('/devices/web-push'))->assertOk()->assertExactJson(['key' => self::KEYS['publicKey']]);
        $saved = PlatformSetting::get('webpush.vapid');
        $this->assertStringNotContainsString(self::KEYS['privateKey'], (string) $saved);
        $this->actingAs($this->owner($b))->getJson($this->dashUrl('/devices/web-push'))->assertOk();
        $this->assertSame($saved, PlatformSetting::get('webpush.vapid'));
    }

    public function test_the_real_key_pair_can_be_made_on_the_server(): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            $this->markTestSkipped('PHP on Windows has no default openssl.cnf.');
        }

        $this->assertMatchesRegularExpression('/^[A-Za-z0-9_-]{87}$/', (new WebPushClient)->publicKey());
    }

    public function test_an_online_order_reaches_this_restaurants_browsers_and_a_dead_one_is_removed(): void
    {
        Http::preventStrayRequests();
        Http::fake([self::ENDPOINT.'dead' => Http::response('', 410), self::ENDPOINT.'*' => Http::response('', 201)]);
        $a = $this->restaurant('cafe-a');
        $b = $this->restaurant('cafe-b');
        $this->subscribe($this->owner($a), 'desk')->assertOk();
        $this->subscribe($this->owner($a), 'desk')->assertOk(); // refreshed, not added
        $this->subscribe($this->owner($a), 'dead')->assertOk();
        $this->subscribe($this->owner($b), 'other')->assertOk();

        $this->order($a, 'online');

        $sent = Http::recorded()->map(fn (array $pair) => $pair[0])->values();
        $this->assertEqualsCanonicalizing([self::ENDPOINT.'desk', self::ENDPOINT.'dead'], $sent->map(fn (Request $r) => $r->url())->all());
        $this->assertSame('aes128gcm', $sent[0]->header('Content-Encoding')[0]);
        $this->assertSame('high', $sent[0]->header('Urgency')[0]);
        $this->assertStringStartsWith('vapid t=', $sent[0]->header('Authorization')[0]);
        $this->assertStringNotContainsString('Mona', $sent[0]->body()); // encrypted for that browser
        $this->assertSame(['web'], $this->as($a, fn () => DeviceToken::query()->pluck('platform')->all()));
    }

    public function test_only_the_browsers_own_push_services_are_accepted(): void
    {
        $owner = $this->owner($this->restaurant('cafe-a'));

        foreach (['https://evil.test/x', 'http://fcm.googleapis.com/x', 'https://127.0.0.1/x', 'https://fcm.googleapis.com.evil.test/x', 'https://fcm.googleapis.com:8080/x', 'https://a@fcm.googleapis.com/x'] as $endpoint) {
            $this->subscribe($owner, '', $endpoint)->assertUnprocessable()->assertJsonValidationErrors('endpoint');
        }
        foreach (['https://updates.push.services.mozilla.com/wpush/v2/x', 'https://wns2-db5p.notify.windows.com/w/?token=x', 'https://web.push.apple.com/x'] as $endpoint) {
            $this->subscribe($owner, '', $endpoint)->assertOk();
        }
    }

    public function test_the_trial_notification_goes_to_the_persons_own_browser_only(): void
    {
        Http::preventStrayRequests();
        Http::fake([self::ENDPOINT.'*' => Http::response('', 201)]);
        $a = $this->restaurant('cafe-a');
        $owner = $this->owner($a);
        $this->subscribe($owner, 'desk');

        $this->actingAs($this->staff($a, 'cashier', 'c@cafe-a.test'))->postJson($this->dashUrl('/devices/web-push/test'), ['endpoint' => self::ENDPOINT.'desk'])->assertNotFound();
        $this->actingAs($owner)->postJson($this->dashUrl('/devices/web-push/test'), ['endpoint' => self::ENDPOINT.'desk'])->assertOk();
        Http::assertSentCount(1);

        $this->actingAs($owner)->postJson($this->dashUrl('/devices/push-token/delete'), ['token' => self::ENDPOINT.'desk'])->assertOk();
        $this->assertSame(0, $this->as($a, fn () => DeviceToken::query()->count()));
    }

    public function test_the_bell_rings_for_a_guests_order_and_not_for_the_tills(): void
    {
        $a = $this->restaurant('cafe-a');
        $online = $this->order($a, 'online');
        $till = $this->order($a, 'pos');

        $items = collect($this->actingAs($this->owner($a))->getJson($this->dashUrl('/notifications'))->assertOk()->assertJsonStructure(['now', 'items'])->json('items'))->keyBy('key');

        $this->assertTrue($items["order-{$online->id}"]['ring']);
        $this->assertFalse($items["order-{$till->id}"]['ring']);
        $this->actingAs($this->owner($a))->get($this->dashUrl('/'))->assertOk()->assertSee('name="eg-desk"', false)->assertSee('data-desk-banner', false);
        $this->actingAs($this->owner($a))->get($this->dashUrl('/notifications/push'))->assertOk()->assertSee('data-desk-test', false);
    }
}
