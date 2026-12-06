<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * An add-on bought outside a paid period (on the free plan, or in the trial) is paid for one month: it ends on its own
 * date. An add-on bought in a paid period has no date and follows the subscription, as before.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('subscription_addons', function (Blueprint $t) {
            $t->timestamp('expires_at')->nullable()->index();
        });
    }

    public function down(): void
    {
        Schema::table('subscription_addons', function (Blueprint $t) {
            $t->dropColumn('expires_at');
        });
    }
};
