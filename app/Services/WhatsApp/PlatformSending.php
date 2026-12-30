<?php

namespace App\Services\WhatsApp;

use App\Models\PlatformAdmin;
use App\Models\PlatformConversation;
use App\Models\PlatformSetting;
use App\Notifications\WhatsAppSendingBlocked;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Notification;

/**
 * Whether Meta lets the EgHub number send at all. Meta says so either at once, refusing the message, or after taking
 * it, in the delivery news of the webhook (how a locked account answered in December 2026); a message whose delivery
 * news says it went out ends it. When Meta locks or restricts the account every answer fails while
 * messages keep arriving, so the team is told once, the admin pages say so until an answer goes out again, and the
 * site's WhatsApp links open the backup number (admin › settings) instead of a number nobody can answer from.
 */
final class PlatformSending
{
    public const SINCE = 'whatsapp_blocked_since';

    public const REASON = 'whatsapp_blocked_reason';

    public const BACKUP = 'backup_whatsapp';

    /** Meta's answers about the account itself: locked (131031), blocked for policy (368), payment issue (131042). */
    public const ACCOUNT_ERRORS = [131031, 368, 131042];

    /** A message from the EgHub number was refused: the first refusal about the account itself tells the team. */
    public static function failed(WhatsAppException $e): void
    {
        if (! in_array($e->getCode(), self::ACCOUNT_ERRORS, true) || self::blockedSince() !== null) {
            return;
        }
        PlatformSetting::put(self::SINCE, now()->toIso8601String());
        PlatformSetting::put(self::REASON, mb_substr($e->getMessage(), 0, 200));
        Notification::send(PlatformAdmin::notifiable('inbox.manage'), new WhatsAppSendingBlocked($e->getMessage(), self::backupNumber()));
    }

    /** A message from the EgHub number went out: sending works again. */
    public static function succeeded(): void
    {
        if (self::blockedSince() !== null) {
            PlatformSetting::put(self::SINCE, null);
            PlatformSetting::put(self::REASON, null);
        }
    }

    public static function blockedSince(): ?CarbonImmutable
    {
        $since = (string) PlatformSetting::get(self::SINCE);

        return $since !== '' ? CarbonImmutable::parse($since) : null;
    }

    public static function reason(): string
    {
        return (string) PlatformSetting::get(self::REASON);
    }

    public static function backupNumber(): string
    {
        return trim((string) PlatformSetting::get(self::BACKUP));
    }

    /**
     * The first filled contact setting, as the site should link it: while sending is blocked, the EgHub number gives way
     * to the backup number. A number that is not the EgHub number (a person's phone) stays as it is.
     */
    public static function contact(string ...$keys): string
    {
        $number = '';
        foreach ($keys as $key) {
            $number = trim((string) PlatformSetting::get($key));
            if ($number !== '') {
                break;
            }
        }
        $platform = trim((string) config('whatsapp.number'));
        if ($number === '' || $platform === '' || whatsapp_number($number) !== whatsapp_number($platform)) {
            return $number;
        }
        $backup = self::backupNumber();

        return $backup !== '' && self::blockedSince() !== null ? $backup : $number;
    }

    /** Open WhatsApp conversations whose last message from the person got no answer that went out. */
    public static function unanswered(): int
    {
        return PlatformConversation::query()->where('channel', PlatformConversation::WHATSAPP)->where('status', 'open')
            ->whereNotNull('last_inbound_at')
            ->whereDoesntHave('messages', fn (Builder $messages) => $messages->where('direction', 'out')->where('status', '!=', 'failed')
                ->whereColumn('platform_conversation_messages.created_at', '>=', 'platform_conversations.last_inbound_at'))
            ->count();
    }
}
