<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Category;
use App\Models\MenuItem;
use App\Models\Order;
use App\Models\PlatformConversation;
use App\Models\Prospect;
use App\Services\Crm\DailyPulse;
use App\Services\Notify\TeamTelegram;
use App\Services\WhatsApp\PlatformInbox;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Tests\TenantTestCase;

/** EgHub's own Telegram: a person waiting, a new sign-up, and the morning's sales pulse. */
class TeamTelegramTest extends TenantTestCase
{
    private function telegramIsSetUp(): void
    {
        config(['services.telegram.token' => '123:abc', 'services.telegram.chat' => '777']);
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => true])]);
    }

    /** @return list<array<string, mixed>> what was sent to Telegram */
    private function sent(): array
    {
        return Http::recorded(fn (Request $request) => str_contains($request->url(), 'api.telegram.org'))->map(fn (array $pair) => $pair[0]->data())->values()->all();
    }

    public function test_nothing_is_sent_without_a_bot_and_a_failure_never_breaks_the_caller(): void
    {
        Http::fake();
        $this->assertFalse(TeamTelegram::send('hello'));
        Http::assertNothingSent();

        config(['services.telegram.token' => '123:abc', 'services.telegram.chat' => '777']);
        Http::fake(['api.telegram.org/*' => fn () => throw new \RuntimeException('down')]);
        $this->assertFalse(TeamTelegram::send('hello'));
    }

    public function test_a_person_waiting_for_an_answer_reaches_telegram_once_with_a_whatsapp_button(): void
    {
        Notification::fake();
        $this->telegramIsSetUp();
        $conversation = PlatformConversation::factory()->create(['name' => 'Mona', 'phone' => '201001234567', 'last_inbound_at' => now()]);
        $conversation->messages()->create(['direction' => 'in', 'body' => 'عايز أعرف الأسعار', 'status' => 'received']);

        app(PlatformInbox::class)->alertTeam($conversation);
        app(PlatformInbox::class)->alertTeam($conversation);

        $sent = $this->sent();
        $this->assertCount(1, $sent);
        $this->assertSame('777', $sent[0]['chat_id']);
        $this->assertStringContainsString('Mona', $sent[0]['text']);
        $this->assertStringContainsString('+201001234567', $sent[0]['text']);
        $this->assertStringContainsString('عايز أعرف الأسعار', $sent[0]['text']);
        $this->assertSame('https://wa.me/201001234567', $sent[0]['reply_markup']['inline_keyboard'][0][0]['url']);
    }

    public function test_a_new_sign_up_reaches_telegram_with_the_owners_mobile(): void
    {
        $this->telegramIsSetUp();
        $tenant = $this->restaurant('cafe-a', 'free');

        $this->assertTrue(TeamTelegram::signedUp($tenant, $this->owner($tenant), 'cafe'));

        $sent = $this->sent();
        $this->assertStringContainsString($tenant->name, $sent[0]['text']);
        $this->assertStringContainsString('تسجيل جديد', $sent[0]['text']);
        $this->assertStringContainsString('/tenants/cafe-a', $sent[0]['reply_markup']['inline_keyboard'][array_key_last($sent[0]['reply_markup']['inline_keyboard'])][0]['url']);
    }

    public function test_the_morning_pulse_counts_yesterday_and_names_who_is_worth_a_call(): void
    {
        $this->telegramIsSetUp();
        $this->travelTo('2026-06-10 08:00:00');
        // signed up three days ago: one filled its menu and takes orders on the free plan, one did nothing
        $busy = $this->restaurant('busy-free', 'free');
        $empty = $this->restaurant('empty-free', 'free');
        $paying = $this->restaurant('paying', 'pro');
        foreach ([$busy, $empty, $paying] as $tenant) {
            $tenant->forceFill(['created_at' => now()->subDays(3)])->save();
        }
        $this->as($busy, function () {
            MenuItem::query()->create(['name' => 'لاتيه', 'price' => 60, 'category_id' => Category::query()->create(['name' => 'قهوة'])->id]);
            Order::query()->create(['branch_id' => Branch::query()->value('id'), 'number' => 1, 'status' => 'served', 'total' => 100]);
        });
        $this->as($paying, fn () => MenuItem::query()->create(['name' => 'لاتيه', 'price' => 60, 'category_id' => Category::query()->create(['name' => 'قهوة'])->id]));
        $yesterday = $this->restaurant('new-yesterday', 'free');
        $yesterday->forceFill(['created_at' => now()->subDay()])->save();
        Prospect::query()->create(['name' => 'مكان', 'category' => 'cafe', 'source' => 'google', 'stage' => 'new'])->forceFill(['created_at' => now()->subDay()])->save();
        Prospect::query()->create(['name' => 'قديم', 'category' => 'cafe', 'source' => 'google', 'stage' => 'new'])->forceFill(['created_at' => now()->subDays(9)])->save();

        $this->artisan('eghub:sales-pulse')->assertSuccessful();

        $text = $this->sent()[0]['text'];
        $this->assertStringContainsString('2026-06-09', $text);
        $this->assertStringContainsString('أماكن جديدة من الخريطة: 1 (الإجمالي: 2)', $text);
        $this->assertStringContainsString('تسجيلات امبارح: 1 ('.$yesterday->name.')', $text);
        $this->assertStringContainsString('المطاعم: 4، بيدفعوا: 1', $text);
        // who has no menu yet, without the one that filled it, the paying one, or the one from under a day ago
        [$before, $after] = explode('مجاني وعليه طلبات', $text);
        $this->assertStringContainsString($empty->name, $before);
        $this->assertStringNotContainsString($busy->name, $before);
        $this->assertStringContainsString($busy->name.' · ', $after);
        $this->assertStringContainsString('1 طلب في الأسبوع', $after);
        $this->assertStringNotContainsString($paying->name, $after);
        (new DailyPulse)->text();
    }
}
