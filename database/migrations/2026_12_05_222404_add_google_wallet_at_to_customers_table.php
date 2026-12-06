<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** When the guest last opened "Save to Google Wallet": only those cards are kept up to date in Google Wallet. */
    public function up(): void
    {
        Schema::table('customers', function (Blueprint $table) {
            $table->timestamp('google_wallet_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('customers', function (Blueprint $table) {
            $table->dropColumn('google_wallet_at');
        });
    }
};
