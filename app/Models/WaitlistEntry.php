<?php

namespace App\Models;

use App\Models\Concerns\TenantModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A party on the waiting list at the door (App\Services\Reservations\Waitlist). */
class WaitlistEntry extends TenantModel
{
    /** status => [arabic, english] */
    public const STATUSES = [
        'waiting' => ['مستني', 'Waiting'],
        'called' => ['اتنادى عليه', 'Called'],
        'seated' => ['قعد', 'Seated'],
        'left' => ['مشي', 'Left'],
    ];

    /** Still at the door. */
    public const OPEN = ['waiting', 'called'];

    protected function casts(): array
    {
        return ['party_size' => 'integer', 'called_at' => 'datetime', 'closed_at' => 'datetime'];
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function statusLabel(): string
    {
        $l = self::STATUSES[$this->status] ?? [$this->status, $this->status];

        return app()->getLocale() === 'en' ? $l[1] : $l[0];
    }

    public function isOpen(): bool
    {
        return in_array($this->status, self::OPEN, true);
    }
}
