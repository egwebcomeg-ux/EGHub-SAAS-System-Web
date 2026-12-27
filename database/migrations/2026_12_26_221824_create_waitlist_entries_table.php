<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The waiting list at the door (App\Services\Reservations\Waitlist): a party that puts its name down when the place
 * is full, called when its table is ready. The token is the guest's page; nothing else of the guest is kept.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('waitlist_entries', function (Blueprint $table) {
            $table->id();
            $table->string('tenant_id');
            $table->foreign('tenant_id')->references('id')->on('tenants')->cascadeOnUpdate()->cascadeOnDelete();
            $table->foreignId('branch_id')->constrained()->cascadeOnDelete();
            $table->string('token', 24)->unique();
            $table->string('name', 100);
            $table->string('phone', 20);
            $table->unsignedSmallInteger('party_size')->default(2);
            // waiting → called → seated | left
            $table->string('status', 12)->default('waiting');
            $table->timestamp('called_at')->nullable();
            $table->timestamp('closed_at')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['tenant_id', 'branch_id', 'status', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('waitlist_entries');
    }
};
