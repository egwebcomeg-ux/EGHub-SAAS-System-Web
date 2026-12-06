<?php

namespace App\Services\Loyalty;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * The Google Wallet REST API (walletobjects v1) with the same service account as the "Save" links
 * (config services.wallet.google). A card saved by a guest is a loyalty object Google keeps; replacing it here makes
 * the pass on the phone show the new stamps, points or balance within minutes. The OAuth2 access token comes from a
 * JWT signed here (RS256, scope wallet_object.issuer) and is cached until shortly before it expires.
 */
class GoogleWalletApi
{
    public const SCOPE = 'https://www.googleapis.com/auth/wallet_object.issuer';

    public const TOKEN_URI = 'https://oauth2.googleapis.com/token';

    public const OBJECTS_URL = 'https://walletobjects.googleapis.com/walletobjects/v1/loyaltyObject/';

    /** An update's outcome: replaced, no such pass at Google (never saved), or anything else (logged). */
    public const UPDATED = 'updated';

    public const NOT_SAVED = 'not_saved';

    public const FAILED = 'failed';

    public function __construct(private WalletPasses $passes) {}

    /**
     * Replaces the guest's saved pass with $object (WalletPasses::googleObject).
     *
     * @param  array<string,mixed>  $object
     */
    public function updateObject(array $object): string
    {
        $account = $this->passes->googleAccount();
        $access = $account ? $this->accessToken($account) : null;
        if ($access === null) {
            return self::FAILED;
        }
        try {
            $response = Http::withToken($access)->acceptJson()->timeout(10)
                ->put(self::OBJECTS_URL.rawurlencode((string) $object['id']), $object);
        } catch (\Throwable $e) {
            Log::warning('Google Wallet update failed: '.$e->getMessage());

            return self::FAILED;
        }
        if ($response->successful()) {
            return self::UPDATED;
        }
        if ($response->status() === 404) {
            return self::NOT_SAVED;
        }
        if ($response->status() === 401) {
            Cache::forget($this->cacheKey($account)); // revoked: a fresh token next time
        }
        Log::warning('Google Wallet update refused', ['status' => $response->status(), 'error' => $response->json('error.message')]);

        return self::FAILED;
    }

    /** @param array{client_email:string, private_key:string} $account */
    private function accessToken(array $account): ?string
    {
        $cached = Cache::get($this->cacheKey($account));
        if (is_string($cached) && $cached !== '') {
            return $cached;
        }
        $assertion = $this->assertion($account);
        if ($assertion === null) {
            return null;
        }
        try {
            $response = Http::asForm()->acceptJson()->timeout(10)->post(self::TOKEN_URI, [
                'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer', 'assertion' => $assertion,
            ]);
        } catch (\Throwable $e) {
            Log::warning('Google Wallet access token failed: '.$e->getMessage());

            return null;
        }
        $token = (string) $response->json('access_token', '');
        if (! $response->successful() || $token === '') {
            Log::warning('Google Wallet access token refused', ['status' => $response->status(), 'error' => $response->json('error')]);

            return null;
        }
        Cache::put($this->cacheKey($account), $token, max(60, (int) $response->json('expires_in', 3600) - 300));

        return $token;
    }

    /** @param array{client_email:string, private_key:string} $account */
    private function assertion(array $account): ?string
    {
        $now = now()->getTimestamp();
        $segments = [
            self::base64url((string) json_encode(['alg' => 'RS256', 'typ' => 'JWT'])),
            self::base64url((string) json_encode([
                'iss' => $account['client_email'], 'scope' => self::SCOPE, 'aud' => self::TOKEN_URI,
                'iat' => $now, 'exp' => $now + 3600,
            ], JSON_UNESCAPED_SLASHES)),
        ];
        $key = openssl_pkey_get_private($account['private_key']);
        if ($key === false || ! openssl_sign(implode('.', $segments), $signature, $key, OPENSSL_ALGO_SHA256)) {
            return null;
        }
        $segments[] = self::base64url($signature);

        return implode('.', $segments);
    }

    /** @param array{client_email:string, private_key:string} $account */
    private function cacheKey(array $account): string
    {
        return 'google-wallet.access.'.md5($account['client_email']);
    }

    private static function base64url(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }
}
