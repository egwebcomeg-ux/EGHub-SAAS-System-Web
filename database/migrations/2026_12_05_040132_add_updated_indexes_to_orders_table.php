<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The orders board asks every few seconds for the restaurant's (or the branch's) last change and for what closed in
     * the last hours: without these, each poll reads every order the restaurant ever took.
     */
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            if (! Schema::hasIndex('orders', ['tenant_id', 'updated_at'])) {
                $table->index(['tenant_id', 'updated_at'], 'orders_tenant_updated_idx');
            }
            if (! Schema::hasIndex('orders', ['tenant_id', 'branch_id', 'updated_at'])) {
                $table->index(['tenant_id', 'branch_id', 'updated_at'], 'orders_tenant_branch_updated_idx');
            }
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            foreach (['orders_tenant_updated_idx', 'orders_tenant_branch_updated_idx'] as $name) {
                if (Schema::hasIndex('orders', $name)) {
                    $table->dropIndex($name);
                }
            }
        });
    }
};
