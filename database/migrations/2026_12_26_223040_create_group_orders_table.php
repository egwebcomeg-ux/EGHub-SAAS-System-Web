<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A group order on the menu (Menu\GroupOrderController): one guest shares a link, each friend sends their own lines
 * to it, and the guest who started it takes them into their cart and sends one order.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('group_orders', function (Blueprint $table) {
            $table->id();
            $table->string('tenant_id');
            $table->foreign('tenant_id')->references('id')->on('tenants')->cascadeOnUpdate()->cascadeOnDelete();
            // the link friends open
            $table->string('token', 24)->unique();
            // kept by the phone that started it: reads everyone's lines and closes the group
            $table->string('host_key', 32);
            $table->string('host_name', 60);
            $table->timestamp('closed_at')->nullable();
            $table->timestamps();
        });
        Schema::create('group_order_members', function (Blueprint $table) {
            $table->id();
            $table->string('tenant_id');
            $table->foreign('tenant_id')->references('id')->on('tenants')->cascadeOnUpdate()->cascadeOnDelete();
            $table->foreignId('group_order_id')->constrained()->cascadeOnDelete();
            // made by the friend's phone: sending again from it replaces their lines
            $table->string('member_key', 32);
            $table->string('name', 60);
            $table->json('lines');
            // the host took these lines into their cart: they can no longer change
            $table->timestamp('taken_at')->nullable();
            $table->timestamps();
            $table->unique(['group_order_id', 'member_key']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('group_order_members');
        Schema::dropIfExists('group_orders');
    }
};
