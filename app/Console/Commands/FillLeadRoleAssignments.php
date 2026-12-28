<?php

namespace App\Console\Commands;

use App\Models\Lead;
use App\Services\LeadWorkflow;
use Illuminate\Console\Command;

/**
 * Open leads whose roles have no (active) employee get stuck at the next transfer. This gives
 * every such role its least-busy active employee, the same way LeadWorkflow::submit() now does.
 */
class FillLeadRoleAssignments extends Command
{
    protected $signature = 'leads:fill-role-assignments {--dry-run : Only list what would be assigned}';

    protected $description = 'Assign an employee to every role an open lead is missing one for';

    public function handle(LeadWorkflow $workflow): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $roles = $workflow->tabRoles();
        $rows = [];
        $noEmployee = [];

        Lead::query()->whereNull('workflow_completed_at')->with('roleAssignments')->orderBy('id')
            ->each(function (Lead $lead) use ($workflow, $roles, $dryRun, &$rows, &$noEmployee) {
                foreach ($roles as $role) {
                    $eligible = $workflow->eligibleUsers($role);
                    $current = $lead->roleAssignments->firstWhere('role_id', $role->id);
                    if ($current && $eligible->contains('id', $current->user_id)) {
                        continue;
                    }
                    if ($eligible->isEmpty()) {
                        $noEmployee[$role->name] = true;
                        continue;
                    }

                    $user = $dryRun ? null : $workflow->ensureAssignee($lead, $role, null);
                    $rows[] = [$lead->id, $lead->name, $role->name, $current ? 'inactive user replaced' : 'missing', $user?->name ?? '(dry run)'];
                }
            });

        if ($rows) {
            $this->table(['Lead', 'Name', 'Role', 'Problem', 'Assigned to'], $rows);
        }
        foreach (array_keys($noEmployee) as $roleName) {
            $this->warn("{$roleName} has no active employee: add one to the role, then run this again.");
        }

        $this->info(($dryRun ? 'Would fill ' : 'Filled ') . count($rows) . ' missing role assignment(s).');

        return self::SUCCESS;
    }
}
