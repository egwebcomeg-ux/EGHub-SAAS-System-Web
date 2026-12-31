<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Discount codes a shop made on its own website and gave the game to hand out: each belongs to a prize and goes to
 * one guest (the coupon it became).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('game_codes', function (Blueprint $table) {
            $table->id();
            $table->string('tenant_id');
            $table->foreign('tenant_id')->references('id')->on('tenants')->cascadeOnUpdate()->cascadeOnDelete();
            $table->foreignId('game_prize_id')->constrained()->cascadeOnDelete();
            $table->string('code', 30);
            $table->foreignId('coupon_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamp('given_at')->nullable();
            $table->timestamps();
            $table->unique(['tenant_id', 'code'], 'game_codes_code_unique');
            $table->index(['game_prize_id', 'given_at'], 'game_codes_left_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('game_codes');
    }
};
