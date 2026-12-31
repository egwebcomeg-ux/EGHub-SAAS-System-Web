<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * «العب واكسب»: the winners of a day and of a week live with the month's champions. A row is one restaurant, one
 * period (month | week | day) and its key: "2026-12" for a month, the first day of the week ("2026-12-26", a
 * Saturday) for a week, the business day ("2026-12-31") for a day. The rows that were there are monthly ones.
 */
return new class extends Migration
{
    /**
     * The new unique index is added before the old one goes: the restaurant's foreign key always has an index to
     * lean on (MySQL refuses to drop the only one).
     */
    public function up(): void
    {
        Schema::table('game_champions', function (Blueprint $table) {
            $table->string('period', 5)->default('month');
            $table->renameColumn('month', 'period_key');
        });
        Schema::table('game_champions', function (Blueprint $table) {
            $table->string('period_key', 10)->change();
            $table->unique(['tenant_id', 'period', 'period_key'], 'game_champions_period_unique');
        });
        Schema::table('game_champions', function (Blueprint $table) {
            $table->dropUnique('game_champions_month_unique');
        });
    }

    public function down(): void
    {
        // a month's key is the only one that fits the old column
        DB::table('game_champions')->where('period', '!=', 'month')->delete();
        Schema::table('game_champions', function (Blueprint $table) {
            $table->unique(['tenant_id', 'period_key'], 'game_champions_month_unique');
        });
        Schema::table('game_champions', function (Blueprint $table) {
            $table->dropUnique('game_champions_period_unique');
        });
        Schema::table('game_champions', function (Blueprint $table) {
            $table->dropColumn('period');
        });
        Schema::table('game_champions', function (Blueprint $table) {
            $table->renameColumn('period_key', 'month');
        });
        Schema::table('game_champions', function (Blueprint $table) {
            $table->string('month', 7)->change();
        });
    }
};
