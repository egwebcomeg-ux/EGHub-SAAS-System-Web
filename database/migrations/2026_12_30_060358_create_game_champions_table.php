<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * «العب واكسب»: the guest with the highest score of a month, one row a month a restaurant, with the prize the
 * restaurant had put on it and the voucher that carried it (App\Services\Marketing\Games::crown).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('game_champions', function (Blueprint $table) {
            $table->id();
            $table->string('tenant_id');
            $table->foreign('tenant_id')->references('id')->on('tenants')->cascadeOnUpdate()->cascadeOnDelete();
            // the restaurant's own month, "2026-12"
            $table->string('month', 7);
            $table->foreignId('customer_id')->nullable()->constrained()->nullOnDelete();
            $table->string('name', 60);
            $table->string('phone', 20);
            $table->unsignedInteger('score');
            $table->foreignId('game_prize_id')->nullable()->constrained()->nullOnDelete();
            $table->string('prize_label', 80);
            $table->foreignId('coupon_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamps();
            $table->unique(['tenant_id', 'month'], 'game_champions_month_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('game_champions');
    }
};
