<?php

namespace App\Services\Push;

use App\Models\PlatformSetting;
use GuzzleHttp\Psr7\HttpFactory;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Minishlink\WebPush\Subscription;
use Minishlink\WebPush\VAPID;
use Minishlink\WebPush\WebPush;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Log\NullLogger;

/**
 * Web Push: notifications to a browser (the dashboard in Chrome / Edge or installed on a computer, an installed app on
 * an iPhone), shown by its service worker even when no page of EgHub is open. The VAPID key pair belongs to the whole
 * platform: made once, on the first subscription, and kept encrypted in platform_settings. Changing it would silence
 * every browser until its next visit, so nothing ever replaces it.
 */
class WebPushClient
{
    private const KEYS = 'webpush.vapid';

    /** The browsers' own push services. A subscription's address comes from the page, and the server never calls any other. */
    private const HOSTS = '/^(fcm\.googleapis\.com|android\.googleapis\.com|([a-z0-9-]+\.)*push\.services\.mozilla\.com|([a-z0-9-]+\.)+notify\.windows\.com|([a-z0-9-]+\.)*push\.apple\.com)$/i';

    /** A late "new order" alert is worth nothing. */
    private const TTL_SECONDS = 600;

    public static function accepts(string $endpoint): bool
    {
        $url = parse_url($endpoint);

        return is_array($url) && ($url['scheme'] ?? '') === 'https' && ! isset($url['port']) && ! isset($url['user'])
            && preg_match(self::HOSTS, $url['host'] ?? '') === 1;
    }

    /** What the browser needs to subscribe (the public half of the key pair). */
    public function publicKey(): string
    {
        return $this->keys()['publicKey'];
    }

    /**
     * @param  string  $subscription  device_tokens.token of a browser: JSON of endpoint, p256dh and auth
     * @param  array<string,string>  $data
     * @return string FcmClient::SENT | INVALID (the browser is gone: delete it) | FAILED
     */
    public function send(string $subscription, string $title, string $body, array $data = []): string
    {
        try {
            $to = json_decode($subscription, true, 4, JSON_THROW_ON_ERROR);
            if (! self::accepts((string) $to['endpoint'])) {
                return FcmClient::INVALID;
            }
            $factory = new HttpFactory;
            $push = new WebPush(
                ['VAPID' => ['subject' => 'https://'.central_domain()] + $this->keys()],
                ['TTL' => self::TTL_SECONDS, 'urgency' => 'high'],
                $this->http(), $factory, $factory, logger: new NullLogger,
            );
            $report = $push->sendOneNotification(
                new Subscription($to['endpoint'], $to['p256dh'], $to['auth'], 'aes128gcm'),
                json_encode(['title' => mb_substr($title, 0, 120), 'body' => mb_substr($body, 0, 400)] + $data, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            );
        } catch (\Throwable $e) {
            Log::warning('Web push failed: '.$e->getMessage());

            return FcmClient::FAILED;
        }
        if ($report->isSuccess()) {
            return FcmClient::SENT;
        }
        if ($report->isSubscriptionExpired()) {
            return FcmClient::INVALID;
        }
        Log::warning('Web push refused', ['status' => $report->getResponse()?->getStatusCode()]);

        return FcmClient::FAILED;
    }

    /** @return array{publicKey:string, privateKey:string} */
    private function keys(): array
    {
        $saved = PlatformSetting::get(self::KEYS);
        if ($saved === null) {
            // two first visitors at once: the row written first is the pair everyone uses
            PlatformSetting::query()->insertOrIgnore(['key' => self::KEYS, 'value' => Crypt::encryptString(json_encode($this->newKeys(), JSON_THROW_ON_ERROR))]);
            $saved = PlatformSetting::get(self::KEYS);
        }

        return json_decode(Crypt::decryptString((string) $saved), true, 4, JSON_THROW_ON_ERROR);
    }

    /** @return array{publicKey:string, privateKey:string} */
    protected function newKeys(): array
    {
        return VAPID::createVapidKeys();
    }

    /** The library's requests go out through Laravel's HTTP client: its time limit, no redirects, and its fakes in tests. */
    private function http(): ClientInterface
    {
        return new class implements ClientInterface
        {
            public function sendRequest(RequestInterface $request): ResponseInterface
            {
                $headers = collect($request->getHeaders())->except(['Host', 'Content-Length', 'Content-Type'])->map(fn (array $v) => implode(', ', $v))->all();

                return Http::withHeaders($headers)->withBody((string) $request->getBody(), $request->getHeaderLine('Content-Type') ?: 'application/octet-stream')
                    ->timeout(10)->withoutRedirecting()->post((string) $request->getUri())->toPsrResponse();
            }
        };
    }
}
