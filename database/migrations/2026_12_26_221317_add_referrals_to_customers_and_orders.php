<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * «اعزم صاحبك» (App\Services\Marketing\Referrals): the code of a guest's invite link, the guest whose link a friend's
 * first online order came from, and when that guest got their voucher for it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('customers', function (Blueprint $table) {
            $table->string('invite_code', 10)->nullable()->after('scan_code');
            $table->unique(['tenant_id', 'invite_code'], 'customers_invite_code_unique');
        });
        Schema::table('orders', function (Blueprint $table) {
            $table->foreignId('referred_by_customer_id')->nullable()->constrained('customers')->nullOnDelete();
            $table->timestamp('referral_rewarded_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropConstrainedForeignId('referred_by_customer_id');
            $table->dropColumn('referral_rewarded_at');
        });
        Schema::table('customers', function (Blueprint $table) {
            $table->dropUnique('customers_invite_code_unique');
            $table->dropColumn('invite_code');
        });
    }
};
