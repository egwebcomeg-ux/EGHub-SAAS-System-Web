<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * «العب واكسب» (App\Services\Marketing\Games): the prizes a restaurant puts on its game and every round a guest
 * played. A prize round ends in one prize row at most, handed out as a voucher (coupons.source = voucher).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('game_prizes', function (Blueprint $table) {
            $table->id();
            $table->string('tenant_id');
            $table->foreign('tenant_id')->references('id')->on('tenants')->cascadeOnUpdate()->cascadeOnDelete();
            $table->string('label', 80);
            $table->string('label_en', 80)->nullable();
            // percent | amount | item (one piece of a menu item for free) | none ("better luck next time")
            $table->string('kind', 10);
            $table->decimal('value', 10, 2)->default(0);
            $table->decimal('min_order', 10, 2)->default(0);
            $table->foreignId('menu_item_id')->nullable()->constrained()->nullOnDelete();
            // the chance against the other prizes, and from how many stars of the round it can come out
            $table->unsignedSmallInteger('weight')->default(10);
            $table->unsignedTinyInteger('min_stars')->default(0);
            // how many the restaurant gives away in all (null = no limit) and how many went out
            $table->unsignedInteger('stock')->nullable();
            $table->unsignedInteger('won')->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->index(['tenant_id', 'is_active']);
        });

        Schema::create('game_plays', function (Blueprint $table) {
            $table->id();
            $table->string('tenant_id');
            $table->foreign('tenant_id')->references('id')->on('tenants')->cascadeOnUpdate()->cascadeOnDelete();
            $table->string('token', 24)->unique();
            $table->foreignId('customer_id')->nullable()->constrained()->nullOnDelete();
            $table->string('name', 60);
            $table->string('phone', 20);
            $table->string('device', 36)->nullable();
            $table->string('ip', 45)->nullable();
            $table->string('game', 10);
            // prize (the round that ends in a prize) | score (played for the week's board only)
            $table->string('mode', 6);
            $table->unsignedInteger('score')->default(0);
            $table->unsignedTinyInteger('stars')->default(0);
            $table->foreignId('game_prize_id')->nullable()->constrained()->nullOnDelete();
            $table->string('prize_label', 80)->nullable();
            $table->foreignId('coupon_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();
            $table->index(['tenant_id', 'phone', 'mode', 'created_at']);
            $table->index(['tenant_id', 'device', 'mode', 'created_at']);
            $table->index(['tenant_id', 'finished_at', 'score']);
            $table->index(['tenant_id', 'ip', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('game_plays');
        Schema::dropIfExists('game_prizes');
    }
};
