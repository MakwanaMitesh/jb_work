<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Replaces the sequential, stage-based lead workflow with role-based tabs worked in parallel:
 *
 *  - Lead tabs are now ticked on the Role itself (roles.lead_tabs) instead of on a workflow stage.
 *  - Each lead names one employee per role (lead_role_assignments). All of them work on the lead at
 *    the same time, each on their own role's tabs — there is no "current stage" and no transfer.
 *
 * Existing data carries over: each stage's tabs move onto its role, and whoever held a lead in its
 * current stage becomes that lead's employee for the stage's role.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('roles', function (Blueprint $table) {
            $table->json('lead_tabs')->nullable()->after('sla_days');
        });

        Schema::create('lead_role_assignments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('lead_id')->constrained('leads')->cascadeOnDelete();
            $table->foreignId('role_id')->constrained('roles')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('assigned_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('assigned_at')->nullable();
            $table->timestamps();

            $table->unique(['lead_id', 'role_id']);
            $table->index('user_id');
        });

        $this->carryOverStageData();

        Schema::table('lead_transfers', function (Blueprint $table) {
            $table->foreignId('role_id')->nullable()->after('action')->constrained('roles')->nullOnDelete();
        });
        Schema::table('lead_transfers', function (Blueprint $table) {
            $table->dropConstrainedForeignId('from_stage_id');
        });
        Schema::table('lead_transfers', function (Blueprint $table) {
            $table->dropConstrainedForeignId('to_stage_id');
        });

        Schema::table('leads', function (Blueprint $table) {
            $table->dropConstrainedForeignId('workflow_stage_id');
        });
        Schema::table('leads', function (Blueprint $table) {
            $table->dropIndex(['workflow_status']);
        });
        Schema::table('leads', function (Blueprint $table) {
            $table->dropColumn(['workflow_status', 'last_transferred_at']);
        });

        Schema::dropIfExists('workflow_change_logs');
        Schema::dropIfExists('lead_workflow_stages');
    }

    private function carryOverStageData(): void
    {
        $stages = DB::table('lead_workflow_stages')->orderBy('sequence')->orderBy('id')->get();

        $tabsByRole = [];
        foreach ($stages as $stage) {
            $tabsByRole[$stage->role_id] = array_values(array_unique(array_merge(
                $tabsByRole[$stage->role_id] ?? [],
                json_decode($stage->modules ?? '[]', true) ?: []
            )));
        }
        foreach ($tabsByRole as $roleId => $tabs) {
            DB::table('roles')->where('id', $roleId)->update(['lead_tabs' => json_encode($tabs)]);
        }

        $roleByStage = $stages->pluck('role_id', 'id');
        DB::table('leads')
            ->whereNotNull('workflow_stage_id')
            ->whereNotNull('assigned_employee_id')
            ->orderBy('id')
            ->select(['id', 'workflow_stage_id', 'assigned_employee_id', 'assigned_by', 'assigned_at'])
            ->chunkById(200, function ($leads) use ($roleByStage) {
                foreach ($leads as $lead) {
                    if (! $roleId = $roleByStage[$lead->workflow_stage_id] ?? null) {
                        continue;
                    }
                    // Only carry over someone who actually holds the stage's role — never put an
                    // employee on a role they don't have.
                    $holdsRole = DB::table('model_has_roles')
                        ->where('role_id', $roleId)
                        ->where('model_id', $lead->assigned_employee_id)
                        ->where('model_type', \App\Models\User::class)
                        ->exists();
                    if (! $holdsRole) {
                        continue;
                    }
                    DB::table('lead_role_assignments')->insertOrIgnore([
                        'lead_id' => $lead->id,
                        'role_id' => $roleId,
                        'user_id' => $lead->assigned_employee_id,
                        'assigned_by' => $lead->assigned_by,
                        'assigned_at' => $lead->assigned_at ?? now(),
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);
                }
            });
    }

    public function down(): void
    {
        Schema::create('lead_workflow_stages', function (Blueprint $table) {
            $table->id();
            $table->string('name', 100);
            $table->unsignedInteger('sequence')->index();
            $table->foreignId('role_id')->constrained('roles')->restrictOnDelete();
            $table->json('modules');
            $table->json('view_modules')->nullable();
            $table->boolean('is_active')->default(true)->index();
            $table->timestamps();
        });

        Schema::create('workflow_change_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('action', 30);
            $table->text('description');
            $table->timestamps();
        });

        // One stage per role that had tabs, in role order.
        $sequence = 1;
        $firstStageId = null;
        foreach (DB::table('roles')->whereNotNull('lead_tabs')->orderBy('id')->get() as $role) {
            $tabs = json_decode($role->lead_tabs, true) ?: [];
            if (! $tabs) {
                continue;
            }
            $id = DB::table('lead_workflow_stages')->insertGetId([
                'name' => $role->name, 'sequence' => $sequence++, 'role_id' => $role->id,
                'modules' => json_encode($tabs), 'view_modules' => json_encode([]), 'is_active' => true,
                'created_at' => now(), 'updated_at' => now(),
            ]);
            $firstStageId ??= $id;
        }

        Schema::table('leads', function (Blueprint $table) {
            $table->foreignId('workflow_stage_id')->nullable()->after('assigned_at')->constrained('lead_workflow_stages')->nullOnDelete();
            $table->string('workflow_status', 20)->default('in_progress')->after('workflow_stage_id')->index();
            $table->timestamp('last_transferred_at')->nullable()->after('workflow_status');
        });
        DB::table('leads')->update(['workflow_stage_id' => $firstStageId]);

        Schema::table('lead_transfers', function (Blueprint $table) {
            $table->dropConstrainedForeignId('role_id');
        });
        Schema::table('lead_transfers', function (Blueprint $table) {
            $table->foreignId('from_stage_id')->nullable()->after('action')->constrained('lead_workflow_stages')->nullOnDelete();
            $table->foreignId('to_stage_id')->nullable()->after('from_user_id')->constrained('lead_workflow_stages')->nullOnDelete();
        });

        Schema::dropIfExists('lead_role_assignments');

        Schema::table('roles', function (Blueprint $table) {
            $table->dropColumn('lead_tabs');
        });
    }
};
