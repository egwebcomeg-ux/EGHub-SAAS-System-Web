<?php

namespace Tests\Feature;

use App\Models\PlatformAdmin;
use App\Models\PlatformConversation;
use App\Models\PlatformSetting;
use App\Notifications\WhatsAppSendingBlocked;
use App\Services\Assistant;
use App\Services\WhatsApp\PlatformInbox;
use App\Services\WhatsApp\PlatformSending;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Tests\TenantTestCase;

/**
 * Meta locks the EgHub number: the team hears of it once, the admin pages say so with the conversations left without
 * an answer, and the site's WhatsApp links open the backup number until an answer goes out again.
 */
class WhatsAppSendingBlockedTest extends TenantTestCase
{
    private const PLATFORM_NUMBER = '201289500020';

    private const BACKUP_NUMBER = '01271133655';

    protected function setUp(): void
    {
        parent::setUp();
        config(['whatsapp.meta.phone_id' => '999000999', 'whatsapp.meta.token' => 'tok', 'whatsapp.number' => self::PLATFORM_NUMBER]);
        PlatformSetting::put('sales_whatsapp', '01289500020');
    }

    private function admin(): PlatformAdmin
    {
        return PlatformAdmin::query()->create(['name' => 'Sara', 'email' => 'support@egweb.test', 'password' => 'Secret-pass-123', 'role' => 'support']);
    }

    private function metaLocksTheAccount(): void
    {
        Http::fake(['*' => Http::response(['error' => ['message' => 'Business Account locked', 'code' => 131031]], 403)]);
    }

    public function test_a_locked_account_tells_the_team_once_and_the_site_links_the_backup_number(): void
    {
        Notification::fake();
        $this->metaLocksTheAccount();
        PlatformSetting::put(PlatformSending::BACKUP, self::BACKUP_NUMBER);
        $admin = $this->admin();
        $conversation = PlatformConversation::factory()->create(['last_inbound_at' => now()]);

        app(PlatformInbox::class)->reply($conversation, null, 'أهلًا');
        app(PlatformInbox::class)->reply($conversation, null, 'الأسعار');

        Notification::assertSentToTimes($admin, WhatsAppSendingBlocked::class, 1);
        $this->assertNotNull(PlatformSending::blockedSince());
        $this->assertSame('201271133655', Assistant::salesWhatsApp());
        $this->actingAs($admin, 'admin')->get($this->adminUrl('/inbox'))->assertOk()
            ->assertSee('data-whatsapp-blocked', false)->assertSee('Business Account locked')->assertSee('data-whatsapp-unanswered', false);
    }

    public function test_an_answer_that_goes_out_ends_it(): void
    {
        Notification::fake();
        PlatformSetting::put(PlatformSending::BACKUP, self::BACKUP_NUMBER);
        PlatformSetting::put(PlatformSending::SINCE, now()->subDay()->toIso8601String());
        Http::fake(['*' => Http::response(['messages' => [['id' => 'wamid.out1']]])]);
        $conversation = PlatformConversation::factory()->create(['last_inbound_at' => now()]);

        app(PlatformInbox::class)->reply($conversation, null, 'أهلًا');
        // Meta took it, which a locked account gets too: it is the delivery news that ends it
        $this->assertNotNull(PlatformSending::blockedSince());
        app(PlatformInbox::class)->recordStatus('wamid.out1', 'sent', null);

        $this->assertNull(PlatformSending::blockedSince());
        $this->assertSame(self::PLATFORM_NUMBER, Assistant::salesWhatsApp());
        $this->assertSame(0, PlatformSending::unanswered());
        $this->actingAs($this->admin(), 'admin')->get($this->adminUrl('/inbox'))->assertOk()->assertDontSee('data-whatsapp-blocked', false);
    }

    public function test_a_message_meta_takes_and_then_fails_as_locked_is_a_blocked_account(): void
    {
        Notification::fake();
        PlatformSetting::put(PlatformSending::BACKUP, self::BACKUP_NUMBER);
        Http::fake(['*' => Http::sequence()->push(['messages' => [['id' => 'wamid.a']]])->push(['messages' => [['id' => 'wamid.b']]])]);
        $admin = $this->admin();
        $conversation = PlatformConversation::factory()->create(['last_inbound_at' => now()]);
        app(PlatformInbox::class)->reply($conversation, null, 'أهلًا');
        app(PlatformInbox::class)->reply($conversation, null, 'الأسعار');
        $this->assertNull(PlatformSending::blockedSince());

        // the webhook brings each failure with Meta's code; a failure about one message (131047) would not count
        app(PlatformInbox::class)->recordStatus('wamid.a', 'failed', 'Business Account locked', 131031);
        app(PlatformInbox::class)->recordStatus('wamid.b', 'failed', 'Business Account locked', 131031);

        Notification::assertSentToTimes($admin, WhatsAppSendingBlocked::class, 1);
        $this->assertNotNull(PlatformSending::blockedSince());
        $this->assertSame('201271133655', Assistant::salesWhatsApp());
        $this->assertSame(1, PlatformSending::unanswered());
    }

    public function test_a_refusal_about_one_message_is_not_a_blocked_account(): void
    {
        Notification::fake();
        Http::fake(['*' => Http::response(['error' => ['message' => 'Re-engagement message', 'code' => 131047]], 400)]);
        $this->admin();

        app(PlatformInbox::class)->reply(PlatformConversation::factory()->create(), null, 'أهلًا');

        Notification::assertNothingSent();
        $this->assertNull(PlatformSending::blockedSince());
    }

    public function test_without_a_backup_number_the_site_keeps_the_eghub_number(): void
    {
        Notification::fake();
        $this->metaLocksTheAccount();

        app(PlatformInbox::class)->reply(PlatformConversation::factory()->create(), null, 'أهلًا');

        $this->assertSame(self::PLATFORM_NUMBER, Assistant::salesWhatsApp());
    }

    public function test_a_persons_own_phone_in_the_settings_is_never_swapped(): void
    {
        PlatformSetting::put('sales_whatsapp', '01000000001');
        PlatformSetting::put(PlatformSending::BACKUP, self::BACKUP_NUMBER);
        PlatformSetting::put(PlatformSending::SINCE, now()->toIso8601String());

        $this->assertSame('201000000001', Assistant::salesWhatsApp());
    }
}
