<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * customers.visit_counted_on: the restaurant's day of the last visit that was counted in visits_count. Every counted
 * order is a visit; what staff record by hand (a stamp at the counter, a package use, a reward, a seated reservation)
 * adds one only on a day not counted yet (App\Services\Customers\Visits). Null = none counted since this column exists.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('customers', function (Blueprint $table) {
            $table->date('visit_counted_on')->nullable()->after('last_visit_at');
        });
    }

    public function down(): void
    {
        Schema::table('customers', function (Blueprint $table) {
            $table->dropColumn('visit_counted_on');
        });
    }
};
