<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * How much of a cashback line the guest already spent. Expiry takes back only what is left of the line, so money the
 * guest paid in later is never taken for cashback that was spent long ago.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('wallet_transactions', function (Blueprint $t) {
            $t->decimal('used', 10, 2)->default(0)->after('balance_after');
        });
    }

    public function down(): void
    {
        Schema::table('wallet_transactions', function (Blueprint $t) {
            $t->dropColumn('used');
        });
    }
};
