<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The cart a remembered guest left on the menu without ordering (App\Services\Marketing\SavedCarts): its lines, when
 * the "you left your order" message went out, and the order that followed it. One open row per guest (order_id null).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('saved_carts', function (Blueprint $table) {
            $table->id();
            $table->string('tenant_id');
            $table->foreign('tenant_id')->references('id')->on('tenants')->cascadeOnUpdate()->cascadeOnDelete();
            $table->foreignId('customer_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained()->nullOnDelete();
            // the secret of the message's link: opens the menu with these lines back in the cart
            $table->string('token', 24)->unique();
            $table->json('lines');
            $table->timestamp('reminded_at')->nullable();
            // the order placed within SavedCarts::RECOVERY_HOURS of the reminder
            $table->foreignId('order_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamps();
            $table->index(['tenant_id', 'customer_id', 'order_id']);
            $table->index(['tenant_id', 'updated_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('saved_carts');
    }
};
