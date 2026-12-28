<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Queries raised on a lead (by the role that checks it — the role holding the Visit Query tab):
 * one row per issue, naming the Lead tab (module) it is about. owner_role_id is the role that owns
 * that tab — its employee on the lead fixes the issue and changes the status.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('lead_queries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('lead_id')->constrained()->cascadeOnDelete();
            $table->string('module', 50);
            $table->text('description');
            $table->string('status', 20)->default('open');
            $table->foreignId('owner_role_id')->nullable()->constrained('roles')->nullOnDelete();
            $table->foreignId('raised_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('raised_role_id')->nullable()->constrained('roles')->nullOnDelete();
            $table->text('status_remarks')->nullable();
            $table->foreignId('status_changed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('status_changed_at')->nullable();
            $table->timestamp('resolved_at')->nullable();
            $table->timestamps();

            $table->index(['lead_id', 'status']);
            $table->index(['owner_role_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('lead_queries');
    }
};
