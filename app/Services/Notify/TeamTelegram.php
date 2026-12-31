<?php

namespace App\Services\Notify;

use App\Models\PlatformConversation;
use App\Models\Tenant;
use App\Models\User;
use App\Support\BusinessType;
use Illuminate\Support\Facades\Http;

/**
 * EgHub's own Telegram: what the owner of the platform hears at once on the phone (a person waiting for an answer, a
 * new sign-up) and the morning's sales pulse (App\Services\Crm\DailyPulse). One bot and one chat, from
 * TELEGRAM_BOT_TOKEN and TELEGRAM_CHAT_ID; without them nothing is sent. Sending never throws: an alert that does not
 * go out must not break a sign-up or an incoming message. The texts are Arabic whatever the request's language.
 */
final class TeamTelegram
{
    public static function isConfigured(): bool
    {
        return filled(config('services.telegram.token')) && filled(config('services.telegram.chat'));
    }

    /**
     * @param  array<string, string>  $buttons  label => https link, shown under the message
     */
    public static function send(string $text, array $buttons = []): bool
    {
        if (! self::isConfigured()) {
            return false;
        }
        $keyboard = [];
        foreach ($buttons as $label => $url) {
            $keyboard[] = [['text' => $label, 'url' => $url]];
        }
        try {
            return Http::timeout(8)->asJson()->post('https://api.telegram.org/bot'.config('services.telegram.token').'/sendMessage', array_filter([
                'chat_id' => (string) config('services.telegram.chat'), 'text' => mb_substr($text, 0, 4000), 'disable_web_page_preview' => true,
                'reply_markup' => $keyboard !== [] ? ['inline_keyboard' => $keyboard] : null,
            ]))->successful();
        } catch (\Throwable) {
            return false;
        }
    }

    /** A restaurant just signed up. */
    public static function signedUp(Tenant $tenant, User $owner, string $businessType): bool
    {
        $phone = (string) $owner->phone;

        return self::send(
            self::say('New sign-up: :restaurant (:type)', ['restaurant' => $tenant->name, 'type' => BusinessType::label($businessType)])
            ."\n".$owner->name.($phone !== '' ? "\n".$phone : ''),
            array_filter([
                self::say('WhatsApp them') => $phone !== '' ? 'https://wa.me/'.whatsapp_number($phone) : null,
                self::say('Open in the admin') => platform_url('admin', '/tenants/'.$tenant->id),
            ]),
        );
    }

    /** A person wrote to EgHub and waits for someone from the team. */
    public static function waiting(PlatformConversation $conversation): bool
    {
        $last = (string) $conversation->messages()->where('direction', 'in')->latest('id')->value('body');

        return self::send(
            self::say(':name is waiting for an answer on :channel', ['name' => $conversation->displayName(), 'channel' => $conversation->channelLabel()])
            .($conversation->isWhatsApp() ? "\n+".$conversation->phone : '')
            .($last !== '' ? "\n«".mb_substr($last, 0, 300).'»' : ''),
            array_filter([
                self::say('WhatsApp them') => $conversation->isWhatsApp() ? 'https://wa.me/'.$conversation->phone : null,
                self::say('Open the conversation') => platform_url('admin', '/inbox/'.$conversation->id),
            ]),
        );
    }

    /** @param array<string, string|int> $replace */
    public static function say(string $key, array $replace = []): string
    {
        return (string) __($key, $replace, 'ar');
    }
}
