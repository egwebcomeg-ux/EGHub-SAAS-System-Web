<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * «العب واكسب»: a prize that is handed over in the shop only. The prize carries the mark and so does the voucher it
 * gives: such a voucher is refused on an order (App\Services\Orders\Coupons) and handed over once by the staff
 * (Dashboard\VouchersController::handOver).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('game_prizes', function (Blueprint $table) {
            $table->boolean('shop_only')->default(false);
        });
        Schema::table('coupons', function (Blueprint $table) {
            $table->boolean('shop_only')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('coupons', function (Blueprint $table) {
            $table->dropColumn('shop_only');
        });
        Schema::table('game_prizes', function (Blueprint $table) {
            $table->dropColumn('shop_only');
        });
    }
};
