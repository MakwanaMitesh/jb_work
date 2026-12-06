<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Lead roles now work one after another, each against its own deadline:
 *
 *  - roles.lead_step: the role's place in the order (1 = first). roles.sla_days is its deadline.
 *  - leads.current_role_id: the role holding the lead right now; role_started_at is when it got it
 *    (its countdown start) and leads.deadline = role_started_at + that role's sla_days.
 *  - leads.workflow_completed_at: set when the last role submits.
 *  - lead_transfers.due_at: the deadline the handing-over role had, so history shows on time / late.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('roles', function (Blueprint $table) {
            $table->unsignedInteger('lead_step')->nullable()->after('lead_tabs');
        });

        Schema::table('leads', function (Blueprint $table) {
            $table->foreignId('current_role_id')->nullable()->after('assigned_at')->constrained('roles')->nullOnDelete();
            $table->timestamp('role_started_at')->nullable()->after('current_role_id');
            $table->timestamp('workflow_completed_at')->nullable()->after('role_started_at');
        });

        Schema::table('lead_transfers', function (Blueprint $table) {
            $table->timestamp('due_at')->nullable()->after('transferred_at');
        });

        $this->carryOver();
    }

    /**
     * Existing roles with tabs are numbered by where their first tab sits on the lead form
     * (Details Sheet's role = 1). Each existing lead is placed with the furthest-along role it has
     * an employee for (or the first role), and that role's countdown starts now.
     */
    private function carryOver(): void
    {
        $tabOrder = ['details_sheet', 'bank_loan', 'application_form', 'documents', 'sbi_stock_statement', 'or', 'cma', 'dpr', 'bank_details', 'business_details', 'loan_details'];

        $roles = DB::table('roles')->whereNotNull('lead_tabs')->get()
            ->map(function ($role) use ($tabOrder) {
                $tabs = array_values(array_intersect($tabOrder, json_decode($role->lead_tabs, true) ?: []));
                $role->first_tab_position = $tabs ? array_search($tabs[0], $tabOrder, true) : PHP_INT_MAX;

                return $role;
            })
            ->filter(fn ($role) => $role->first_tab_position !== PHP_INT_MAX)
            ->sortBy('first_tab_position')
            ->values();

        $step = 1;
        foreach ($roles as $role) {
            DB::table('roles')->where('id', $role->id)->update(['lead_step' => $step]);
            $role->lead_step = $step++;
        }

        if ($roles->isEmpty()) {
            return;
        }

        $stepByRole = $roles->pluck('lead_step', 'id');
        $slaByRole = $roles->pluck('sla_days', 'id');
        $firstRoleId = $roles->first()->id;
        $now = now();

        DB::table('leads')->whereNull('deleted_at')->orderBy('id')->select('id')->chunkById(200, function ($leads) use ($stepByRole, $slaByRole, $firstRoleId, $now) {
            foreach ($leads as $lead) {
                $assignedRoleIds = DB::table('lead_role_assignments')->where('lead_id', $lead->id)->pluck('role_id');
                $currentRoleId = $assignedRoleIds
                    ->filter(fn ($id) => isset($stepByRole[$id]))
                    ->sortByDesc(fn ($id) => $stepByRole[$id])
                    ->first() ?? $firstRoleId;

                $sla = $slaByRole[$currentRoleId] ?? null;
                DB::table('leads')->where('id', $lead->id)->update([
                    'current_role_id' => $currentRoleId,
                    'role_started_at' => $now,
                    'deadline' => $sla ? $now->copy()->addDays($sla) : null,
                ]);
            }
        });
    }

    public function down(): void
    {
        Schema::table('lead_transfers', function (Blueprint $table) {
            $table->dropColumn('due_at');
        });

        Schema::table('leads', function (Blueprint $table) {
            $table->dropConstrainedForeignId('current_role_id');
        });
        Schema::table('leads', function (Blueprint $table) {
            $table->dropColumn(['role_started_at', 'workflow_completed_at']);
        });

        Schema::table('roles', function (Blueprint $table) {
            $table->dropColumn('lead_step');
        });
    }
};
