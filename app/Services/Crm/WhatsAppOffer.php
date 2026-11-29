<?php

namespace App\Services\Crm;

use App\Models\PlatformAdmin;
use App\Models\PlatformConversationMessage;
use App\Models\Prospect;
use App\Models\ProspectEvent;
use App\Services\TenantProvisioner;
use App\Services\WhatsApp\PlatformInbox;
use App\Services\WhatsApp\PlatformTemplates;
use Illuminate\Support\Str;

/**
 * The trial menu offer. A sales person sends it by hand from their own WhatsApp: the message opens ready on their phone
 * and they press send; the place answers them there (a yes, or a photo of its menu) and they build the trial menu. A
 * place that agreed on the phone to hear from us can get it from the EgHub number itself (an approved Marketing
 * template, Meta's opt-in rule): its answer lands in «المحادثات». Each person has a daily limit on their own number so it
 * stays safe.
 */
final class WhatsAppOffer
{
    public const DAILY_LIMIT = 20;

    /** The body of the template config whatsapp.templates.sales_offer, as submitted to Meta. */
    public const TEMPLATE_TEXT = "أهلًا، معاك {{1}} من EgHub، زي ما اتكلمنا في التليفون 👋\nهنعمل لـ {{2}} منيو QR كامل، تجربة ببلاش لمدة {{3}} يوم ومن غير أي التزام.\nابعت صورة المنيو هنا في رد على الرسالة دي، وإحنا نجهزه ونبعتلك اللينك تشوفه.\nومفيش عمولة على الطلبات.";

    /** A place is not offered again for this long. */
    public const RESEND_AFTER_DAYS = 30;

    /** Days until a place that got the offer comes back to the recommended calls. */
    public const FOLLOW_UP_DAYS = 3;

    public function canBeSentTo(Prospect $prospect): bool
    {
        return filled($prospect->phone) && $prospect->isOpen();
    }

    public function sentRecently(Prospect $prospect): bool
    {
        return $prospect->events()->where('type', 'whatsapp')->where('meta->offer', true)
            ->where('created_at', '>=', now()->subDays(self::RESEND_AFTER_DAYS))->exists();
    }

    /** Offers sent today from this person's own number (the EgHub number has Meta's limits, not theirs). */
    public function sentToday(PlatformAdmin $admin): int
    {
        return ProspectEvent::query()->where('admin_id', $admin->id)->where('type', 'whatsapp')->where('meta->offer', true)
            ->where(fn ($query) => $query->whereNull('meta->via')->orWhere('meta->via', '!=', 'eghub'))
            ->where('created_at', '>=', local_day_start(local_at()->toDateString()))->count();
    }

    /** The EgHub number sends and Meta approved the offer's template. */
    public static function fromEgHubIsReady(): bool
    {
        return (bool) config('whatsapp.platform_sending') && filled(config('whatsapp.meta.phone_id')) && filled(config('whatsapp.meta.token'))
            && PlatformTemplates::isApproved((string) config('whatsapp.templates.sales_offer'));
    }

    /** Sends the offer from the EgHub number; the row says whether Meta took it. */
    public function sendFromEgHub(Prospect $prospect, PlatformAdmin $sender): PlatformConversationMessage
    {
        return app(PlatformInbox::class)->startWithTemplate(whatsapp_number((string) $prospect->phone), $prospect->name, 'sales_offer',
            [Str::before(trim($sender->name), ' '), $prospect->name, (string) TenantProvisioner::TRIAL_DAYS], self::TEMPLATE_TEXT, $sender);
    }

    /** The link that opens the place's WhatsApp chat with the message written. */
    public function url(Prospect $prospect, PlatformAdmin $sender): string
    {
        return 'https://wa.me/'.whatsapp_number((string) $prospect->phone).'?text='.rawurlencode($this->text($prospect, $sender));
    }

    public function text(Prospect $prospect, PlatformAdmin $sender): string
    {
        return strtr(self::WORDINGS[$this->wording($prospect)], [
            '{sender}' => Str::before(trim($sender->name), ' '), '{place}' => $prospect->name, '{days}' => (string) TenantProvisioner::TRIAL_DAYS,
        ]);
    }

    /**
     * Which opening this place gets. One whose menu photos are on Google Maps is asked whether we may build its menu
     * from them; any other is asked for a photo of its menu. Each has two wordings, so a number never sends the same
     * text to everyone, and a place keeps the wording it got.
     */
    public function wording(Prospect $prospect): string
    {
        return ($prospect->has_menu ? 'menu' : 'ask').'-'.($prospect->id % 2);
    }

    /**
     * The openings: short, a question the place answers, a way out, and no link (a first message with a link from a
     * number the place does not know is what WhatsApp and people report). The link goes after they answer.
     */
    private const WORDINGS = [
        'menu-0' => "أهلاً، معاك {sender} من EgHub 👋\nشفنا صور منيو {place} على خرائط جوجل، وحابين نعملكم منها منيو QR بالصور، تجربة ببلاش {days} يوم ومن غير أي التزام.\nأجهزه وأبعت لحضرتك اللينك تشوفه؟\nولو مش مهتمين قولولي ومش هبعت تاني 🙏",
        'menu-1' => "أهلاً بحضرتك، أنا {sender} من EgHub.\nبنعمل منيو QR للمطاعم والكافيهات، ولقينا صور منيو {place} على جوجل.\nينفع أجهزه لحضرتك وتجربه {days} يوم ببلاش؟ هبعتلك اللينك أول ما يخلص.\nولو مش مناسب قولي ومش هبعت تاني 🙏",
        'ask-0' => "أهلاً، معاك {sender} من EgHub 👋\nحابين نعمل لـ {place} منيو QR كامل بالصور، تجربة ببلاش {days} يوم ومن غير أي التزام.\nممكن تبعتلي صورة المنيو هنا، وأجهزه وأبعتلك اللينك تشوفه؟\nولو مش مهتمين قولولي ومش هبعت تاني 🙏",
        'ask-1' => "أهلاً بحضرتك، أنا {sender} من EgHub.\nبنعمل منيو QR للمطاعم والكافيهات، وحابين نجهز واحد لـ {place} تجربه {days} يوم ببلاش.\nلو تمام ابعتلي صورة المنيو هنا وهبعتلك اللينك أول ما يخلص.\nولو مش مناسب قولي ومش هبعت تاني 🙏",
    ];

    /** The place that got the offer, or came from one of our ads, and whose owner writes from this number. */
    public function placeWritingFrom(string $phone): ?Prospect
    {
        $mobile = normalize_phone($phone);
        if ($mobile === null) {
            return null;
        }

        return Prospect::query()->where(fn ($query) => $query->where('phone', $mobile)->orWhere('phone2', $mobile))
            ->where(fn ($query) => $query->where('source', 'ad')
                ->orWhereHas('events', fn ($events) => $events->where('type', 'whatsapp')->where('meta->offer', true)))->first();
    }

    public function gotTheOffer(Prospect $prospect): bool
    {
        return $prospect->events()->where('type', 'whatsapp')->where('meta->offer', true)->exists();
    }
}
