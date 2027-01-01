<?php

namespace App\Models;

use App\Models\Concerns\TenantModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The push token (FCM) of a staff member's phone in an EgHub app (restaurant, waiter), or a browser's Web Push
 * subscription (platform = web: the token is its JSON, the hash is of its address). Unique by token_hash across every
 * restaurant: a phone that signs in with another account takes its token along (App\Services\Push\DeviceTokens).
 */
class DeviceToken extends TenantModel
{
    /** The platform of a browser's subscription (App\Services\Push\WebPushClient); the phones' is android. */
    public const WEB = 'web';

    protected $hidden = ['token'];

    protected function casts(): array
    {
        return [
            'last_seen_at' => 'datetime',
        ];
    }

    public static function hashOf(string $token): string
    {
        return hash('sha256', $token);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
