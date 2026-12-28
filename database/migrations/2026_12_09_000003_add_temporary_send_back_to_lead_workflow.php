<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Temporary send-back: a role that allows it (roles.allow_send_back) can hand the lead back to an
 * earlier role for 1–12 hours. While it is away:
 *  - leads.send_back_role_id: the role that sent it, and gets it back when the earlier role is done.
 *  - leads.sent_back_at: when it was sent back.
 *  - leads.send_back_parent_deadline: the sender's own deadline at that moment; on return it is
 *    pushed out by the time the lead spent away, so the sender's clock is paused meanwhile.
 *  - leads.deadline holds the temporary (hours) deadline of the earlier role.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('roles', function (Blueprint $table) {
            $table->boolean('allow_send_back')->default(false)->after('lead_step');
        });

        Schema::table('leads', function (Blueprint $table) {
            $table->foreignId('send_back_role_id')->nullable()->after('workflow_completed_at')->constrained('roles')->nullOnDelete();
            $table->timestamp('sent_back_at')->nullable()->after('send_back_role_id');
            $table->timestamp('send_back_parent_deadline')->nullable()->after('sent_back_at');
        });
    }

    public function down(): void
    {
        Schema::table('leads', function (Blueprint $table) {
            $table->dropConstrainedForeignId('send_back_role_id');
        });
        Schema::table('leads', function (Blueprint $table) {
            $table->dropColumn(['sent_back_at', 'send_back_parent_deadline']);
        });
        Schema::table('roles', function (Blueprint $table) {
            $table->dropColumn('allow_send_back');
        });
    }
};
