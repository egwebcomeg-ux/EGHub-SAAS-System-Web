<?php

namespace App\Models;

use App\Models\Concerns\TenantModel;

/** One friend's lines in a group order (GroupOrder). */
class GroupOrderMember extends TenantModel
{
    protected $hidden = ['member_key'];

    protected function casts(): array
    {
        return ['lines' => 'array', 'taken_at' => 'datetime'];
    }
}
