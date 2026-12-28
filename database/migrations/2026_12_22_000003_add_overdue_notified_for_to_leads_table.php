<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The deadline an "overdue" alert was last sent for (leads:check-deadlines). A lead is alerted once
 * per deadline: a new role, a send-back or a return gives it a new deadline and so a new alert.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('leads', function (Blueprint $table) {
            $table->timestamp('overdue_notified_for')->nullable()->after('deadline');
        });
    }

    public function down(): void
    {
        Schema::table('leads', function (Blueprint $table) {
            $table->dropColumn('overdue_notified_for');
        });
    }
};
