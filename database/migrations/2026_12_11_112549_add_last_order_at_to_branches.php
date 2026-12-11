<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * branches.last_order_at: the last time of the day a guest can order online from the menu ("00:30"), read on the
 * restaurant's clock (App\Services\Orders\LastOrder). From it until the branch opens again (its working hours)
 * takeaway and delivery from the menu link are closed. Null = no limit (as before).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('branches', function (Blueprint $table) {
            $table->string('last_order_at', 5)->nullable()->after('working_hours');
        });
    }

    public function down(): void
    {
        Schema::table('branches', function (Blueprint $table) {
            $table->dropColumn('last_order_at');
        });
    }
};
