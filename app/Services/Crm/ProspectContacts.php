<?php

namespace App\Services\Crm;

use App\Models\Prospect;
use App\Services\DomainDns;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * A second way to reach a place besides its mobile. Google Maps gives no email, only the place's website, so the email
 * is read from that website (a mailto link or an address written on the home page or its contact page). Most small
 * places list a Facebook or Instagram page as their website: that is kept as a link for the sales person and not read.
 * Places imported before the website was asked for are asked a few a day (eghub:prospect-contacts), the ones without a
 * mobile first, inside Google's monthly limit (GooglePlacesSearch::website).
 */
final class ProspectContacts
{
    /** Hosts that are a page on someone else's site: nothing of the place's own to read an email from. */
    private const NOT_ITS_OWN_SITE = ['facebook.com', 'fb.com', 'fb.me', 'instagram.com', 'tiktok.com', 'wa.me', 'whatsapp.com', 'linktr.ee',
        'twitter.com', 'x.com', 'youtube.com', 'youtu.be', 'google.com', 'goo.gl', 'talabat.com', 'elmenus.com', 'menuegypt.com', 'tripadvisor.com'];

    /** Addresses that are in a page's code and are not the place's. */
    private const NOT_A_CONTACT = '/(sentry|wixpress|example\.|domain\.com|email\.com|\.(png|jpe?g|gif|webp|svg|css|js)$)/i';

    private const MOST_BYTES = 400_000;

    private const MOST_REDIRECTS = 3;

    public function __construct(private GooglePlacesSearch $google, private DomainDns $dns) {}

    /**
     * One run over at most $limit places for each step.
     *
     * @return array{asked: int, websites: int, read: int, emails: int}
     */
    public function run(int $limit): array
    {
        $done = ['asked' => 0, 'websites' => 0, 'read' => 0, 'emails' => 0];
        $waiting = Prospect::query()->open()->where('external_ref', 'like', 'google:%')->whereNull('website_checked_at')
            ->orderByRaw('phone is not null')->orderByDesc('score')->orderBy('id')->limit($limit)->get();
        foreach ($waiting as $prospect) {
            $answer = $this->google->website((string) $prospect->external_ref);
            if ($answer === null) {
                break; // no key, the monthly limit or Google is down: the rest waits for another day
            }
            // a place the cheaper search brought has no phone yet; one another place already has is left out
            $phone = $prospect->phone === null ? normalize_phone($answer['phone']) : null;
            $taken = $phone !== null && Prospect::query()->where(fn ($w) => $w->where('phone', $phone)->orWhere('phone2', $phone))->exists();
            $prospect->update(['website' => $prospect->website ?? $answer['website'], 'website_checked_at' => now()] + ($phone !== null && ! $taken ? ['phone' => $phone] : []));
            $done['asked']++;
            $done['websites'] += $answer['website'] !== null ? 1 : 0;
        }

        $unread = Prospect::query()->open()->whereNotNull('website')->whereNull('email')->whereNull('email_checked_at')
            ->orderByDesc('score')->orderBy('id')->limit($limit)->get();
        foreach ($unread as $prospect) {
            $email = self::isItsOwnSite((string) $prospect->website) ? $this->emailOn((string) $prospect->website) : null;
            $prospect->update(['email' => $email, 'email_checked_at' => now()]);
            $done['read']++;
            $done['emails'] += $email !== null ? 1 : 0;
        }

        return $done;
    }

    /** False for a Facebook, Instagram or delivery-app page. */
    public static function isItsOwnSite(string $url): bool
    {
        $host = preg_replace('/^(www|m|web|ar-ar|l)\./', '', mb_strtolower((string) parse_url($url, PHP_URL_HOST))) ?? '';
        foreach (self::NOT_ITS_OWN_SITE as $other) {
            if ($host === $other || str_ends_with($host, '.'.$other)) {
                return false;
            }
        }

        return $host !== '';
    }

    public static function cleanEmail(string $email): ?string
    {
        $email = mb_strtolower(trim($email));

        return $email !== '' && mb_strlen($email) <= 150 && filter_var($email, FILTER_VALIDATE_EMAIL) && ! preg_match(self::NOT_A_CONTACT, $email) ? $email : null;
    }

    /** The email written on the site's home page, or on the contact page it links to. */
    public function emailOn(string $website): ?string
    {
        $home = $this->page($website);
        if ($home === null) {
            return null;
        }
        if ($email = $this->emailIn($home['html'])) {
            return $email;
        }
        if (preg_match('/href=["\']([^"\'#]*(?:contact|اتصل|تواصل)[^"\']*)["\']/iu', $home['html'], $m)) {
            $contact = $this->page($this->absolute(html_entity_decode($m[1]), $home['url']));

            return $contact === null ? null : $this->emailIn($contact['html']);
        }

        return null;
    }

    private function emailIn(string $html): ?string
    {
        preg_match_all('/mailto:([^"\'?\s>]+)/i', $html, $links);
        preg_match_all('/[A-Za-z0-9._%+-]+@[A-Za-z0-9.-]+\.[A-Za-z]{2,}/', $html, $written);
        foreach ([...$links[1], ...$written[0]] as $found) {
            if ($email = self::cleanEmail(rawurldecode($found))) {
                return $email;
            }
        }

        return null;
    }

    /**
     * Reads one public page, following its redirects by hand so each hop is checked.
     *
     * @return array{url: string, html: string}|null
     */
    private function page(string $url): ?array
    {
        for ($hop = 0; $hop <= self::MOST_REDIRECTS; $hop++) {
            if (! $this->isPublic($url)) {
                return null;
            }
            try {
                $response = Http::withHeaders(['User-Agent' => 'EgHub-Sales/1.0 (+https://eghub.app; info@eghub.app)'])
                    ->withoutRedirecting()->timeout(8)->get($url);
            } catch (Throwable) {
                return null;
            }
            if ($response->redirect() && $response->header('Location') !== '') {
                $url = $this->absolute($response->header('Location'), $url);

                continue;
            }

            return $response->successful() ? ['url' => $url, 'html' => substr($response->body(), 0, self::MOST_BYTES)] : null;
        }

        return null;
    }

    /** An http(s) address whose host is on the internet, never this server or a private network. */
    private function isPublic(string $url): bool
    {
        $parts = parse_url($url);
        $host = (string) ($parts['host'] ?? '');
        if (! in_array(mb_strtolower((string) ($parts['scheme'] ?? '')), ['http', 'https'], true) || $host === '') {
            return false;
        }
        $ip = filter_var(trim($host, '[]'), FILTER_VALIDATE_IP) ?: $this->dns->resolve($host);

        return $ip !== null && filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false;
    }

    private function absolute(string $link, string $base): string
    {
        if (preg_match('#^https?://#i', $link)) {
            return $link;
        }
        $parts = parse_url($base);
        $origin = ($parts['scheme'] ?? 'https').'://'.($parts['host'] ?? '').(isset($parts['port']) ? ':'.$parts['port'] : '');
        if (str_starts_with($link, '//')) {
            return ($parts['scheme'] ?? 'https').':'.$link;
        }

        return $origin.'/'.ltrim($link, '/');
    }
}
