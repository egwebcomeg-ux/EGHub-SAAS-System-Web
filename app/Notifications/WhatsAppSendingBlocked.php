<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** To the team: Meta refuses every message from the EgHub number, so people who write get no answer («المحادثات»). */
class WhatsAppSendingBlocked extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(public string $reason, public string $backupNumber) {}

    /** @return array<int, string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->error()
            ->subject(__('WhatsApp: answers from the EgHub number are not going out'))
            ->line(__('Meta refused a message from the EgHub number. People can still write, but they get no answer until Meta lifts the restriction.'))
            ->line(__('What Meta said: :reason', ['reason' => $this->reason]))
            ->line($this->backupNumber !== ''
                ? __('Until then the site\'s WhatsApp links open the backup number :number.', ['number' => "\u{2066}{$this->backupNumber}\u{2069}"])
                : __('No backup number is set, so the site still links the EgHub number. Add one in the settings.'))
            ->line(__('Answer the people who are waiting from another phone, and check the account status in Meta Business Support.'))
            ->action(__('Open the conversations'), platform_url('admin', '/inbox'))
            ->salutation('EgHub');
    }
}
