<?php

namespace App\Services;

use App\Exceptions\WorkflowException;
use App\Models\Lead;
use App\Models\LeadRoleAssignment;
use App\Models\LeadTransfer;
use App\Models\Role;
use App\Models\User;
use App\Support\LeadTabs;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Role-based lead tabs, worked one role at a time, each against its own deadline.
 *
 * On each Role an Admin ticks the Lead tabs that role fills in (roles.lead_tabs — a tab belongs to
 * one role only), its place in the order (roles.lead_step) and its deadline in days (roles.sla_days).
 * When a lead is created (or a Rough Lead converted) one employee is chosen for every such role
 * (lead_role_assignments). The lead then goes to the first role: only that role's employee can open
 * it, and their countdown starts. When they've completed their tabs they submit it, and it passes to
 * the employee already chosen for the next role, whose own countdown starts at that moment. After the
 * last role submits, the workflow is complete.
 *
 * Three kinds of user, decided per request:
 *  - Super Admin: the Admin role or `leads.view_all`. Sees and edits everything; can change who is
 *    assigned to each role, and can submit on the current role's behalf.
 *  - Tab user: holds an active role that has lead tabs. Sees only the leads currently with a role
 *    they were chosen for, and on those only that role's tabs.
 *  - Anyone else: the pre-existing behaviour, unchanged (permission checks plus leads.view_own).
 */
class LeadWorkflow
{
    /** @var Collection<int, Role>|null */
    private ?Collection $tabRoles = null;

    /** @var array<int, Collection<int, int>> */
    private array $roleIdsByUser = [];

    // ----------------------------------------------------------------- roles

    /**
     * Active roles that have at least one lead tab, in workflow order: by step number, then (for any
     * role without one) by where its first tab sits on the form.
     *
     * @return Collection<int, Role>
     */
    public function tabRoles(): Collection
    {
        return $this->tabRoles ??= Role::query()
            ->where('is_active', true)
            ->whereNotIn('name', ['Admin', 'Agent'])
            ->whereNotNull('lead_tabs')
            ->get()
            ->filter(fn (Role $role) => $role->leadTabs() !== [])
            ->sortBy(fn (Role $role) => [
                $role->lead_step ?? PHP_INT_MAX,
                array_search($role->leadTabs()[0], LeadTabs::keys(), true),
            ])
            ->values();
    }

    public function isConfigured(): bool
    {
        return $this->tabRoles()->isNotEmpty();
    }

    public function firstRole(): ?Role
    {
        return $this->tabRoles()->first();
    }

    /**
     * The role after $role in the order, or null when $role is the last one.
     */
    public function nextRole(Role $role): ?Role
    {
        $roles = $this->tabRoles();
        $index = $roles->search(fn (Role $r) => $r->id === $role->id);

        return $index === false ? null : $roles->get($index + 1);
    }

    /**
     * The role holding $lead right now, or null when the lead has no workflow (or it's complete).
     */
    public function currentRole(Lead $lead): ?Role
    {
        if ($lead->workflow_completed_at || ! $lead->current_role_id) {
            return null;
        }

        return $this->tabRoles()->firstWhere('id', $lead->current_role_id)
            ?? Role::find($lead->current_role_id);
    }

    public function isCompleted(Lead $lead): bool
    {
        return $lead->workflow_completed_at !== null;
    }

    /**
     * Active users holding $role — the only people who can be chosen for it on a lead.
     *
     * @return Collection<int, User>
     */
    public function eligibleUsers(Role $role): Collection
    {
        if (! $role->is_active) {
            return collect();
        }

        return User::query()
            ->where('status', 'active')
            ->whereHas('roles', fn ($q) => $q->whereKey($role->id))
            ->orderBy('name')
            ->get();
    }

    public function deadlineFrom(Role $role, Carbon $start): ?Carbon
    {
        return $role->sla_days ? $start->copy()->addDays($role->sla_days) : null;
    }

    // ----------------------------------------------------------------- users

    public function isSuperAdmin(?User $user): bool
    {
        return $user !== null && ($user->hasRole('Admin') || $user->can('leads.view_all'));
    }

    /**
     * @return Collection<int, int>
     */
    public function activeRoleIds(User $user): Collection
    {
        return $this->roleIdsByUser[$user->id] ??= $user->roles->where('is_active', true)->pluck('id')->values();
    }

    /**
     * The user's own roles that have lead tabs.
     *
     * @return Collection<int, Role>
     */
    public function tabRolesOf(User $user): Collection
    {
        $mine = $this->activeRoleIds($user);

        return $this->tabRoles()->filter(fn (Role $role) => $mine->contains($role->id))->values();
    }

    public function isWorkflowUser(?User $user): bool
    {
        return $user !== null && ! $this->isSuperAdmin($user) && $this->tabRolesOf($user)->isNotEmpty();
    }

    /**
     * The employee chosen for $role on $lead, if any.
     */
    public function assigneeFor(Lead $lead, Role $role): ?LeadRoleAssignment
    {
        return $lead->roleAssignments->firstWhere('role_id', $role->id);
    }

    /**
     * Whether $user is the employee chosen for the role that holds $lead right now.
     */
    public function isCurrentHolder(?User $user, Lead $lead): bool
    {
        $role = $user ? $this->currentRole($lead) : null;
        if (! $role || ! $this->activeRoleIds($user)->contains($role->id)) {
            return false;
        }

        return $this->assigneeFor($lead, $role)?->user_id === $user->id;
    }

    // ---------------------------------------------------------------- access

    public function canAccessLead(?User $user, Lead $lead): bool
    {
        if (! $user) {
            return false;
        }
        if ($this->isSuperAdmin($user)) {
            return true;
        }
        if ($this->isWorkflowUser($user)) {
            return $this->isCurrentHolder($user, $lead);
        }

        // Pre-existing behaviour: leads.view_own narrows to own leads; otherwise unrestricted.
        return ! $user->can('leads.view_own') || $lead->assigned_employee_id === $user->id;
    }

    public function canWorkOnLead(?User $user, Lead $lead): bool
    {
        return $this->canAccessLead($user, $lead);
    }

    /**
     * Whether $user may submit $lead from its current role to the next one.
     */
    public function canSubmit(?User $user, Lead $lead): bool
    {
        return $this->currentRole($lead) !== null && ($this->isSuperAdmin($user) || $this->isCurrentHolder($user, $lead));
    }

    /**
     * Each Lead tab's access for $user: 'edit' or null (hidden — not even rendered). On an existing
     * lead a tab user gets the current role's tabs, if that role's employee is them. On the Create
     * page ($lead null) a new lead starts with the first role, so its user gets that role's tabs.
     *
     * @return array<string, 'edit'|'view'|null>
     */
    public function tabAccess(?User $user, ?Lead $lead = null): array
    {
        $access = array_fill_keys(LeadTabs::keys(), null);
        if (! $user) {
            return $access;
        }

        $workflowUser = $this->isWorkflowUser($user);
        $myTabs = [];
        if ($workflowUser) {
            $role = $lead ? $this->currentRole($lead) : $this->firstRole();
            $mine = $lead ? $this->isCurrentHolder($user, $lead) : ($role && $this->activeRoleIds($user)->contains($role->id));
            if ($role && $mine) {
                $myTabs = $role->leadTabs();
            }
        }

        foreach (LeadTabs::keys() as $key) {
            if (! $user->can("{$key}.view")) {
                continue;
            }
            if (! $workflowUser || in_array($key, $myTabs, true)) {
                $access[$key] = 'edit';
            }
        }

        return $access;
    }

    /**
     * Whether $user may use $module on $lead outside the form itself — its section on the detail
     * page and its report downloads ($edit false), or generating / saving / deleting ($edit true).
     * Only tab users are limited by tab here; everyone else keeps the existing per-action permission
     * checks unchanged (callers still check those).
     */
    public function tabAllows(?User $user, ?Lead $lead, string $module, bool $edit = false): bool
    {
        if (! $user || ($lead && ! $this->canAccessLead($user, $lead))) {
            return false;
        }
        if (! $this->isWorkflowUser($user)) {
            return true;
        }

        $access = $this->tabAccess($user, $lead)[$module] ?? null;

        return $edit ? $access === 'edit' : $access !== null;
    }

    /**
     * Narrows a Lead query to what $user may see — the same rule as canAccessLead().
     */
    public function scopeVisibleTo(Builder $query, ?User $user): Builder
    {
        if (! $user || $this->isSuperAdmin($user)) {
            return $query;
        }

        if (! $this->isWorkflowUser($user)) {
            return $user->can('leads.view_own') ? $query->where('assigned_employee_id', $user->id) : $query;
        }

        return $this->scopeHeldBy($query, $user);
    }

    /**
     * Leads currently with a role whose chosen employee is $user — "my leads" for a tab user.
     */
    public function scopeHeldBy(Builder $query, User $user): Builder
    {
        $roleIds = $this->tabRolesOf($user)->pluck('id')->all();

        return $query->whereNull('workflow_completed_at')
            ->whereIn('current_role_id', $roleIds ?: [0])
            ->whereHas('roleAssignments', fn (Builder $q) => $q
                ->where('user_id', $user->id)
                ->whereColumn('lead_role_assignments.role_id', 'leads.current_role_id'));
    }

    // ------------------------------------------------------------- progress

    /**
     * Completion of each of $tabs on $lead, from PendencyService (the same presence-based rules the
     * Pendency dashboard uses). A tab that doesn't apply to this lead counts as complete.
     *
     * PendencyService groups a few subsections under a module although their data is entered on
     * another tab (Details Sheet's "Bank Details" row lives on the Bank Details tab — its anchor says
     * so); those count toward the tab they're entered on, never against a role that can't edit them.
     *
     * @param array<int, string> $tabs
     * @return array<int, array{key: string, label: string, status: 'pending'|'in_progress'|'completed', pending: int}>
     */
    public function tabProgress(Lead $lead, array $tabs): array
    {
        $modules = collect(app(PendencyService::class)->forLead($lead)['modules'])->keyBy('key');

        return array_map(function (string $key) use ($modules) {
            $module = $modules->get(LeadTabs::pendencyKey($key));
            $subs = collect($module['subsections'] ?? [])
                ->filter(fn ($sub) => in_array(LeadTabs::keyForAnchor($sub['anchor'] ?? null), [null, $key], true));
            $pending = $subs->where('status', 'pending')->count();
            $completed = $subs->where('status', 'complete')->count();

            $status = match (true) {
                ! $module || ! ($module['applicable'] ?? true) || $pending === 0 => 'completed',
                $completed > 0 => 'in_progress',
                default => 'pending',
            };

            return ['key' => $key, 'label' => LeadTabs::label($key), 'status' => $status, 'pending' => $pending];
        }, LeadTabs::sorted($tabs));
    }

    /**
     * @return array<int, string> labels of $role's tabs still incomplete on $lead
     */
    public function incompleteTabs(Lead $lead, Role $role): array
    {
        return array_values(array_map(
            fn ($t) => $t['label'],
            array_filter($this->tabProgress($lead, $role->leadTabs()), fn ($t) => $t['status'] !== 'completed')
        ));
    }

    // ---------------------------------------------------------------- panels

    /**
     * Everything the "Role Assignments" section needs, one row per role in workflow order: its tabs,
     * deadline days, eligible employees, who is assigned on $lead (null while creating), its state
     * (done / current / waiting) and, for an existing lead, how far its tabs are. `defaults`
     * preselects the creator for their own role(s).
     *
     * @return array<string, mixed>
     */
    public function assignmentPanel(?Lead $lead, ?User $user): array
    {
        $assignments = $lead ? $lead->roleAssignments()->with('user')->get()->keyBy('role_id') : collect();
        $myRoleIds = $user ? $this->activeRoleIds($user) : collect();
        $current = $lead ? $this->currentRole($lead) : null;
        $completed = $lead && $this->isCompleted($lead);
        $currentIndex = $current ? $this->tabRoles()->search(fn (Role $r) => $r->id === $current->id) : false;

        $rows = [];
        $defaults = [];
        foreach ($this->tabRoles() as $index => $role) {
            $state = match (true) {
                ! $lead => 'waiting',
                $completed => 'done',
                $current?->id === $role->id => 'current',
                $currentIndex !== false && $index < $currentIndex => 'done',
                default => 'waiting',
            };
            $rows[] = [
                'step' => $index + 1,
                'role' => $role,
                'tabs' => LeadTabs::labels($role->leadTabs()),
                'users' => $this->eligibleUsers($role),
                'assignment' => $assignments->get($role->id),
                'state' => $state,
                'progress' => $lead ? $this->tabProgress($lead, $role->leadTabs()) : [],
            ];
            if (! $lead && $user && $myRoleIds->contains($role->id) && $user->isActive()) {
                $defaults[$role->id] = $user->id;
            }
        }

        $currentRow = collect($rows)->firstWhere('state', 'current');
        $next = $current ? $this->nextRole($current) : null;

        return [
            'configured' => $rows !== [],
            'rows' => $rows,
            'defaults' => $defaults,
            'canReassign' => (bool) ($user && ($this->isSuperAdmin($user) || $user->can('leads.assign'))),
            'current' => $current,
            'next' => $next,
            'nextAssignee' => $next ? $assignments->get($next->id)?->user : null,
            'completed' => $completed,
            'currentTabsComplete' => $currentRow ? collect($currentRow['progress'])->every(fn ($t) => $t['status'] === 'completed') : false,
            'canSubmit' => $lead && $user ? $this->canSubmit($user, $lead) : false,
        ];
    }

    // ------------------------------------------------------------ assigning

    /**
     * Checks an "employee per role" selection ([role_id => user_id]) before anything is saved.
     * Every role with tabs must get one of its own active users — unless the role has nobody active
     * at all, in which case it is left for an Admin to fill in later.
     *
     * @param array<int|string, mixed> $selection
     * @return array<string, string> errors keyed "role_assignments.{role_id}"
     */
    public function validateSelection(array $selection): array
    {
        $errors = [];
        foreach ($this->tabRoles() as $role) {
            $eligible = $this->eligibleUsers($role);
            $chosen = (int) ($selection[$role->id] ?? 0);

            if ($chosen === 0) {
                if ($eligible->isNotEmpty()) {
                    $errors["role_assignments.{$role->id}"] = "Select an employee for {$role->name}.";
                }
            } elseif (! $eligible->contains('id', $chosen)) {
                $errors["role_assignments.{$role->id}"] = "The employee chosen for {$role->name} is not an active user of that role.";
            }
        }

        return $errors;
    }

    /**
     * Saves who works each role's tabs on a newly created lead, records it in the lead's history,
     * and hands the lead to the first role — whose countdown starts now. Call validateSelection()
     * first; anything invalid here is skipped.
     *
     * @param array<int|string, mixed> $selection [role_id => user_id]
     */
    public function assignNewLead(Lead $lead, array $selection, ?User $actor, ?string $remarks = null): void
    {
        $now = now();

        foreach ($this->tabRoles() as $role) {
            $user = $this->eligibleUsers($role)->firstWhere('id', (int) ($selection[$role->id] ?? 0));
            if (! $user) {
                continue;
            }

            $lead->roleAssignments()->create([
                'role_id' => $role->id, 'user_id' => $user->id, 'assigned_by' => $actor?->id, 'assigned_at' => $now,
            ]);
            $this->log($lead, LeadTransfer::ACTION_ASSIGNED, $role, null, null, $role, $user->id, $actor, $remarks);
            $lead->logActivity($actor?->id ?? $user->id, 'assigned', "{$user->name} assigned for {$role->name} (" . implode(', ', LeadTabs::labels($role->leadTabs())) . ')');
        }

        if ($first = $this->firstRole()) {
            $lead->forceFill([
                'current_role_id' => $first->id,
                'role_started_at' => $now,
                'deadline' => $this->deadlineFrom($first, $now),
            ])->save();
        }

        $lead->unsetRelation('roleAssignments');
    }

    /**
     * The current role's employee (or a Super Admin) hands $lead to the next role: its tabs must be
     * complete, and the next role must already have an employee chosen. The next role's countdown
     * starts now. At the last role, the workflow is completed instead. Runs under a row lock and
     * re-checks everything, so a double-click or a stale page can't move a lead twice.
     *
     * @param int|null $expectedRoleId the role the submitting page showed; a mismatch means the lead
     *        already moved on since the page was loaded, and nothing happens.
     * @throws WorkflowException
     */
    public function submit(Lead $lead, User $actor, ?string $remarks = null, ?int $expectedRoleId = null): LeadTransfer
    {
        return DB::transaction(function () use ($lead, $actor, $remarks, $expectedRoleId) {
            $locked = Lead::whereKey($lead->id)->lockForUpdate()->firstOrFail();
            $current = $this->currentRole($locked);

            if (! $current) {
                throw new WorkflowException('This lead has no role to submit from — its workflow is complete or not started.');
            }
            if ($expectedRoleId !== null && $current->id !== $expectedRoleId) {
                throw new WorkflowException('This lead has already moved to another role. Please reload the page.');
            }
            if (! $this->canSubmit($actor, $locked)) {
                throw new WorkflowException('Only the employee assigned for ' . $current->name . ' can submit this lead.', 403);
            }

            $incomplete = $this->incompleteTabs($locked, $current);
            if ($incomplete) {
                throw new WorkflowException('Complete these tabs before submitting: ' . implode(', ', $incomplete) . '.');
            }

            $fromUserId = $this->assigneeFor($locked, $current)?->user_id;
            $dueAt = $locked->deadline;
            $next = $this->nextRole($current);
            $now = now();

            if (! $next) {
                $locked->forceFill(['current_role_id' => null, 'workflow_completed_at' => $now, 'deadline' => null])->save();
                $record = $this->log($locked, LeadTransfer::ACTION_COMPLETED, $current, $fromUserId, $dueAt, null, null, $actor, $remarks);
                $locked->logActivity($actor->id, 'workflow_completed', "{$current->name} submitted — all roles done");
                $lead->setRawAttributes($locked->getAttributes(), true);

                return $record;
            }

            $toUser = $this->assigneeFor($locked, $next)?->user;
            if (! $toUser) {
                throw new WorkflowException("No employee is assigned for {$next->name} on this lead yet. Ask an Admin to assign one, then submit again.");
            }

            $locked->forceFill([
                'current_role_id' => $next->id,
                'role_started_at' => $now,
                'deadline' => $this->deadlineFrom($next, $now),
            ])->save();

            $record = $this->log($locked, LeadTransfer::ACTION_TRANSFERRED, $current, $fromUserId, $dueAt, $next, $toUser->id, $actor, $remarks);
            $locked->logActivity($actor->id, 'stage_forwarded', "{$current->name} submitted — lead transferred to {$toUser->name} ({$next->name})");
            $lead->setRawAttributes($locked->getAttributes(), true);
            $lead->unsetRelation('roleAssignments');

            return $record;
        });
    }

    /**
     * Gives $role's tabs on $lead to another of the role's active users (Super Admin / leads.assign).
     * The lead's data and its current role's countdown are untouched — only who works those tabs changes.
     *
     * @throws WorkflowException
     */
    public function reassign(Lead $lead, Role $role, User $actor, int $toUserId, ?string $remarks = null): LeadTransfer
    {
        if (! $this->tabRoles()->contains('id', $role->id)) {
            throw new WorkflowException("{$role->name} has no lead tabs to assign.");
        }

        $toUser = $this->eligibleUsers($role)->firstWhere('id', $toUserId);
        if (! $toUser) {
            throw new WorkflowException("Choose an active user of the {$role->name} role.");
        }

        return DB::transaction(function () use ($lead, $role, $actor, $toUser, $remarks) {
            $current = $lead->roleAssignments()->where('role_id', $role->id)->lockForUpdate()->first();
            $fromUserId = $current?->user_id;

            if ($fromUserId === $toUser->id) {
                throw new WorkflowException("{$toUser->name} is already assigned for {$role->name}.");
            }

            $lead->roleAssignments()->updateOrCreate(
                ['role_id' => $role->id],
                ['user_id' => $toUser->id, 'assigned_by' => $actor->id, 'assigned_at' => now()]
            );

            $action = $fromUserId ? LeadTransfer::ACTION_REASSIGNED : LeadTransfer::ACTION_ASSIGNED;
            $record = $this->log($lead, $action, $fromUserId ? $role : null, $fromUserId, null, $role, $toUser->id, $actor, $remarks);
            $lead->logActivity($actor->id, $fromUserId ? 'reassigned' : 'assigned', "{$role->name} tabs " . ($fromUserId ? 'reassigned' : 'assigned') . " to {$toUser->name}");
            $lead->unsetRelation('roleAssignments');

            return $record;
        });
    }

    private function log(Lead $lead, string $action, ?Role $from, ?int $fromUserId, ?Carbon $dueAt, ?Role $to, ?int $toUserId, ?User $actor, ?string $remarks): LeadTransfer
    {
        return LeadTransfer::create([
            'lead_id' => $lead->id,
            'action' => $action,
            'role_id' => ($to ?? $from)?->id,
            'from_role_name' => $from?->name,
            'from_user_id' => $fromUserId,
            'to_role_name' => $to?->name,
            'to_user_id' => $toUserId,
            'transferred_by' => $actor?->id,
            'remarks' => $remarks !== null && trim($remarks) !== '' ? trim($remarks) : null,
            'transferred_at' => now(),
            'due_at' => $dueAt,
        ]);
    }
}
