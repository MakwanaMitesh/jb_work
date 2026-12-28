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
 * Temporary send-back: a role with roles.allow_send_back may hand the lead back to an earlier role
 * for 1–12 hours (sendBack()). The earlier role's employee gets it with that short deadline; their
 * submit then returns it to the role that sent it (not to the next role), and that role's own
 * deadline is pushed out by the time the lead was away — its clock is paused meanwhile.
 *
 * Queries (App\Models\LeadQuery): while a query on one of a role's tabs is unresolved, that role's
 * employee on the lead may open it and edit just the queried tab(s) to fix it — without holding the
 * lead (they can't submit or send it on). See queryTabs().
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
    /** Allowed length of a temporary send-back, in hours. */
    public const SEND_BACK_MIN_HOURS = 1;
    public const SEND_BACK_MAX_HOURS = 12;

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
        // Shared by every LeadWorkflow made during this request (a list page makes one per lead);
        // Role saves clear it (Role::booted).
        $attributes = request()->attributes;
        if (! $this->tabRoles && $attributes->has(self::TAB_ROLES_CACHE)) {
            $this->tabRoles = $attributes->get(self::TAB_ROLES_CACHE);
        }
        if ($this->tabRoles) {
            return $this->tabRoles;
        }

        $this->tabRoles = Role::query()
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
        $attributes->set(self::TAB_ROLES_CACHE, $this->tabRoles);

        return $this->tabRoles;
    }

    public const TAB_ROLES_CACHE = 'jb.lead_workflow.tab_roles';
    private const QUERY_MODULES_CACHE = 'jb.lead_workflow.query_modules';

    /** Forget the request's cached workflow roles (a role was saved or deleted). */
    public static function forgetRoleCache(): void
    {
        request()->attributes->remove(self::TAB_ROLES_CACHE);
    }

    /**
     * For a list page: read the unresolved queries of all $leadIds at once, so queryTabs() needs no
     * query per lead. Kept for this request only.
     */
    public function primeQueryTabs(iterable $leadIds): void
    {
        $ids = collect($leadIds)->unique()->values();
        if ($ids->isEmpty()) {
            return;
        }
        $map = request()->attributes->get(self::QUERY_MODULES_CACHE, []);
        foreach ($ids as $id) {
            $map[$id] = [];
        }
        \App\Models\LeadQuery::query()->whereIn('lead_id', $ids)->unresolved()
            ->get(['lead_id', 'owner_role_id', 'module'])
            ->each(function ($q) use (&$map) {
                $map[$q->lead_id][] = [(int) $q->owner_role_id, $q->module];
            });
        request()->attributes->set(self::QUERY_MODULES_CACHE, $map);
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
     * Whether $lead is temporarily with an earlier role, waiting to go back to the role that sent it.
     */
    public function isSentBack(Lead $lead): bool
    {
        return $lead->send_back_role_id !== null && ! $lead->workflow_completed_at;
    }

    /**
     * The role $lead returns to when its temporary send-back is done (null when it isn't sent back).
     */
    public function sendBackParent(Lead $lead): ?Role
    {
        if (! $this->isSentBack($lead)) {
            return null;
        }

        return $this->tabRoles()->firstWhere('id', $lead->send_back_role_id) ?? Role::find($lead->send_back_role_id);
    }

    /**
     * Earlier roles the current role may send $lead back to: only when the current role allows it,
     * the lead isn't already sent back, $user may submit it, and the earlier role has an employee.
     *
     * @return Collection<int, array{role: Role, user: User}>
     */
    public function sendBackTargets(Lead $lead, ?User $user): Collection
    {
        $current = $this->currentRole($lead);
        if (! $current || ! $current->allow_send_back || $this->isSentBack($lead) || ! $this->canSubmit($user, $lead)) {
            return collect();
        }

        $roles = $this->tabRoles();
        $index = $roles->search(fn (Role $r) => $r->id === $current->id);
        if ($index === false) {
            return collect();
        }

        return $roles->take($index)
            ->map(fn (Role $role) => ['role' => $role, 'user' => $this->assigneeFor($lead, $role)?->user])
            ->filter(fn ($t) => $t['user'] !== null && $t['user']->isActive())
            ->values();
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

    /**
     * Tabs $user may edit on $lead to fix unresolved queries: the queried tabs of roles $user is the
     * chosen employee for on this lead.
     *
     * @return array<int, string>
     */
    public function queryTabs(?User $user, Lead $lead): array
    {
        if (! $user || ! $lead->exists) {
            return [];
        }

        $myRoleIds = $lead->roleAssignments
            ->where('user_id', $user->id)
            ->whereIn('role_id', $this->activeRoleIds($user)->all())
            ->pluck('role_id')
            ->all();
        if ($myRoleIds === []) {
            return [];
        }

        $primed = request()->attributes->get(self::QUERY_MODULES_CACHE, []);
        if (array_key_exists($lead->id, $primed)) {
            return collect($primed[$lead->id])
                ->filter(fn ($row) => in_array($row[0], $myRoleIds, true))
                ->pluck(1)->unique()->values()->all();
        }

        return \App\Models\LeadQuery::query()
            ->where('lead_id', $lead->id)
            ->unresolved()
            ->whereIn('owner_role_id', $myRoleIds)
            ->pluck('module')
            ->unique()
            ->values()
            ->all();
    }

    public function canAccessLead(?User $user, Lead $lead): bool
    {
        if (! $user) {
            return false;
        }
        if ($this->isSuperAdmin($user)) {
            return true;
        }
        if ($this->isWorkflowUser($user)) {
            return $this->isCurrentHolder($user, $lead) || $this->queryTabs($user, $lead) !== [];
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
    /**
     * @param array<string, bool>|null $canView "{tab}.view" permission per tab, already worked out
     *        (a list page passes it so the permission check isn't repeated for every lead)
     */
    public function tabAccess(?User $user, ?Lead $lead = null, ?array $canView = null): array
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
            if ($lead) {
                // Tabs with an unresolved query this user must fix.
                $myTabs = array_values(array_unique(array_merge($myTabs, $this->queryTabs($user, $lead))));
            }
        }

        foreach (LeadTabs::keys() as $key) {
            if (! ($canView[$key] ?? $user->can("{$key}.view"))) {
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

        // Leads they hold, plus leads with an unresolved query they must fix.
        return $query->where(function (Builder $q) use ($user) {
            $this->scopeHeldBy($q, $user);
            $q->orWhereHas('queries', fn (Builder $lq) => $lq
                ->where('lead_queries.status', '!=', \App\Models\LeadQuery::STATUS_RESOLVED)
                ->whereExists(fn ($e) => $e->from('lead_role_assignments')
                    ->whereColumn('lead_role_assignments.lead_id', 'lead_queries.lead_id')
                    ->whereColumn('lead_role_assignments.role_id', 'lead_queries.owner_role_id')
                    ->where('lead_role_assignments.user_id', $user->id)));
        });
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
     * @return array<int, array{key: string, label: string, status: 'pending'|'in_progress'|'completed'|'not_applicable', pending: int, blocks: bool}>
     */
    public function tabProgress(Lead $lead, array $tabs): array
    {
        $modules = collect(app(PendencyService::class)->forLead($lead)['modules'])->keyBy('key');

        // Colour: red = nothing done yet, yellow = partly done, green = all done.
        // `blocks`: whether the tab still holds its role from submitting — a tab with no fields yet
        // (Role 3's new tabs) can't be filled in, so it shows red but doesn't block.
        $row = fn (string $key, string $status, int $pending, bool $blocks, ?string $note = null) => [
            'key' => $key, 'label' => LeadTabs::label($key), 'status' => $status, 'pending' => $pending, 'blocks' => $blocks, 'note' => $note,
        ];

        return array_map(function (string $key) use ($modules, $lead, $row) {
            // Visit Query / File Submit, each by the queries raised from it: red with none, yellow
            // while any is open (blocks), green once all resolved.
            if (isset(\App\Models\LeadQuery::SOURCES[$key])) {
                $total = $lead->queries()->fromSource($key)->count();
                $open = $lead->queries()->fromSource($key)->unresolved()->count();
                $status = match (true) {
                    $open > 0 => 'in_progress',
                    $total > 0 => 'completed',
                    default => 'pending',
                };

                return $row($key, $status, $open, $open > 0);
            }

            // Documents: coloured by every active Document Master type (red none / yellow some /
            // green all uploaded); only the types marked Required hold the role up.
            if ($key === 'documents') {
                $types = \App\Models\DocumentType::where('status', 'active')->get(['id', 'name', 'code', 'is_required', 'has_front_back']);
                if ($types->isEmpty()) {
                    return $row($key, self::TAB_NOT_APPLICABLE, 0, false);
                }
                // A Front/Back type (e.g. Aadhaar) counts as uploaded only with both sides.
                $docs = $lead->leadDocuments()->get(['document_type_id', 'side']);
                $uploaded = $types->filter(fn ($t) => $t->has_front_back
                    ? $docs->where('document_type_id', $t->id)->where('side', 'front')->isNotEmpty()
                        && $docs->where('document_type_id', $t->id)->where('side', 'back')->isNotEmpty()
                    : $docs->where('document_type_id', $t->id)->isNotEmpty()
                )->pluck('id');
                $done = $uploaded->count();
                // A GST number on the Details Sheet makes the GST Certificate required too.
                $gstRequired = $lead->requiresGstCertificate();
                $missing = $types->filter(fn ($t) => ($t->is_required || ($gstRequired && $t->code === Lead::GST_CERTIFICATE_CODE))
                    && ! $uploaded->contains($t->id));
                $status = match (true) {
                    $done === $types->count() => 'completed',
                    $done > 0 => 'in_progress',
                    default => 'pending',
                };

                return $row($key, $status, $types->count() - $done, $missing->isNotEmpty(),
                    $missing->isNotEmpty() ? 'upload ' . $missing->pluck('name')->implode(', ') : null);
            }

            // Upload tabs (LeadTabFileSlots, e.g. Sanction): red none / yellow some / green every slot
            // filled; only slots marked `required` hold the role up.
            if ($slots = \App\Support\LeadTabFileSlots::slotsFor($key)) {
                $filled = $lead->tabFiles()->where('tab', $key)->pluck('slot')->unique();
                $done = collect(array_keys($slots))->filter(fn ($slot) => $filled->contains($slot));
                $requiredMissing = collect(array_keys($slots))
                    ->filter(fn ($slot) => \App\Support\LeadTabFileSlots::isRequired($key, $slot) && ! $filled->contains($slot))
                    ->count();
                $status = match (true) {
                    $done->count() === count($slots) => 'completed',
                    $done->isNotEmpty() => 'in_progress',
                    default => 'pending',
                };

                return $row($key, $status, count($slots) - $done->count(), $requiredMissing > 0);
            }

            $module = $modules->get(LeadTabs::pendencyKey($key));
            if (! $module) {
                return $row($key, 'pending', 0, false); // no fields yet
            }
            if (! ($module['applicable'] ?? true)) {
                return $row($key, self::TAB_NOT_APPLICABLE, 0, false);
            }

            $subs = collect($module['subsections'] ?? [])
                ->filter(fn ($sub) => in_array(LeadTabs::keyForAnchor($sub['anchor'] ?? null), [null, $key], true));
            if ($subs->isEmpty()) {
                return $row($key, 'pending', 0, false);
            }
            $pending = $subs->where('status', 'pending')->count();
            $completed = $subs->where('status', 'complete')->count();
            $status = match (true) {
                $pending === 0 => 'completed',
                $completed > 0 => 'in_progress',
                default => 'pending',
            };

            return $row($key, $status, $pending, $pending > 0);
        }, LeadTabs::sorted($tabs));
    }

    /** A tab with nothing that applies to this lead (e.g. no Document Master types at all). */
    public const TAB_NOT_APPLICABLE = 'not_applicable';

    /**
     * How a tabProgress() status is shown: badge class, dot class and label.
     *
     * @return array{badge: string, dot: string, label: string}
     */
    public static function tabStatusStyle(string $status): array
    {
        return match ($status) {
            'completed' => ['badge' => 'jb-badge-emerald', 'dot' => 'jb-dot-emerald', 'label' => 'Completed'],
            'in_progress' => ['badge' => 'jb-badge-amber', 'dot' => 'jb-dot-amber', 'label' => 'In Progress'],
            self::TAB_NOT_APPLICABLE => ['badge' => 'jb-badge-slate', 'dot' => 'jb-dot-slate', 'label' => 'Not applicable'],
            default => ['badge' => 'jb-badge-rose', 'dot' => 'jb-dot-rose', 'label' => 'Pending'],
        };
    }

    /**
     * The tabs $user steps through on the lead form, in order, with "Save & Next" on each and
     * "Save & Transfer" on the last — only for the employee working the lead's current role (or,
     * creating a lead, the first role). Super Admins and query fixers get the plain buttons.
     *
     * @return array{role: ?Role, tabs: array<int, array{key: string, dom: string, label: string}>, admin: bool}|null
     */
    public function stepTabs(?User $user, ?Lead $lead): ?array
    {
        if (! $user) {
            return null;
        }

        // A Super Admin steps through every tab with "Save & Next"; their Submit / Create stays
        // with the Role Assignments section and the page's own buttons.
        if ($this->isSuperAdmin($user)) {
            $access = $this->tabAccess($user, $lead);
            $tabs = collect(LeadTabs::sorted(LeadTabs::keys()))
                ->filter(fn (string $key) => ! empty($access[$key]))
                ->map(fn (string $key) => ['key' => $key, 'dom' => LeadTabs::dom($key), 'label' => LeadTabs::label($key)])
                ->values()
                ->all();

            return $tabs ? ['role' => null, 'tabs' => $tabs, 'admin' => true] : null;
        }

        if ($lead) {
            $role = $this->isCurrentHolder($user, $lead) ? $this->currentRole($lead) : null;
        } else {
            $first = $this->firstRole();
            $role = $first && $this->activeRoleIds($user)->contains($first->id) ? $first : null;
        }
        if (! $role) {
            return null;
        }

        $access = $this->tabAccess($user, $lead);
        $tabs = collect(LeadTabs::sorted($role->leadTabs()))
            ->filter(fn (string $key) => ! empty($access[$key]))
            ->map(fn (string $key) => ['key' => $key, 'dom' => LeadTabs::dom($key), 'label' => LeadTabs::label($key)])
            ->values()
            ->all();

        return $tabs ? ['role' => $role, 'tabs' => $tabs, 'admin' => false] : null;
    }

    /**
     * @return array<int, string> labels of $role's tabs still incomplete on $lead
     */
    public function incompleteTabs(Lead $lead, Role $role): array
    {
        return array_values(array_map(
            fn ($t) => $t['label'] . (! empty($t['note']) ? " ({$t['note']})" : ''),
            array_filter($this->tabProgress($lead, $role->leadTabs()), fn ($t) => $t['blocks'])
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
        $parent = $lead ? $this->sendBackParent($lead) : null;
        // While sent back, every role before the one that sent it has already done its part.
        $reachedIndex = $parent ? $this->tabRoles()->search(fn (Role $r) => $r->id === $parent->id) : $currentIndex;

        $rows = [];
        $defaults = [];
        foreach ($this->tabRoles() as $index => $role) {
            $state = match (true) {
                ! $lead => 'waiting',
                $completed => 'done',
                $current?->id === $role->id => 'current',
                $parent?->id === $role->id => 'paused',
                $reachedIndex !== false && $index < $reachedIndex => 'done',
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
        // A sent-back lead goes back to the role that sent it, not on to the next role.
        $next = $parent ?? ($current ? $this->nextRole($current) : null);

        return [
            'configured' => $rows !== [],
            'rows' => $rows,
            'defaults' => $defaults,
            'canReassign' => (bool) ($user && ($this->isSuperAdmin($user) || $user->can('leads.assign'))),
            'current' => $current,
            'next' => $next,
            'nextAssignee' => $next ? $assignments->get($next->id)?->user : null,
            'completed' => $completed,
            'currentTabsComplete' => $currentRow ? collect($currentRow['progress'])->every(fn ($t) => ! $t['blocks']) : false,
            'canSubmit' => $lead && $user ? $this->canSubmit($user, $lead) : false,
            'sentBack' => $parent !== null,
            'sendBackParent' => $parent,
            'sentBackAt' => $parent ? $lead->sent_back_at : null,
            'sendBackTargets' => $lead && $user ? $this->sendBackTargets($lead, $user) : collect(),
            'sendBackHours' => range(self::SEND_BACK_MIN_HOURS, self::SEND_BACK_MAX_HOURS),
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

            $firstUser = $lead->roleAssignments()->where('role_id', $first->id)->first()?->user;
            $this->notifier()->handedTo($lead, $first, $firstUser, $actor, $remarks);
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
            $now = now();

            if ($parent = $this->sendBackParent($locked)) {
                return $this->returnFromSendBack($lead, $locked, $current, $parent, $fromUserId, $dueAt, $actor, $remarks, $now);
            }

            $next = $this->nextRole($current);

            if (! $next) {
                $locked->forceFill(['current_role_id' => null, 'workflow_completed_at' => $now, 'deadline' => null] + $this->statusOnComplete($locked))->save();
                $record = $this->log($locked, LeadTransfer::ACTION_COMPLETED, $current, $fromUserId, $dueAt, null, null, $actor, $remarks);
                $locked->logActivity($actor->id, 'workflow_completed', "{$current->name} submitted — all roles done");
                $lead->setRawAttributes($locked->getAttributes(), true);
                $this->notifier()->completed($locked, $actor);

                return $record;
            }

            $toUser = $this->ensureAssignee($locked, $next, $actor, notify: false);
            if (! $toUser) {
                throw new WorkflowException("{$next->name} has no active employee to take this lead. Ask an Admin to add one to the role, then submit again.");
            }

            $locked->forceFill([
                'current_role_id' => $next->id,
                'role_started_at' => $now,
                'deadline' => $this->deadlineFrom($next, $now),
            ] + $this->statusOnTransfer($locked))->save();

            $record = $this->log($locked, LeadTransfer::ACTION_TRANSFERRED, $current, $fromUserId, $dueAt, $next, $toUser->id, $actor, $remarks);
            $locked->logActivity($actor->id, 'stage_forwarded', "{$current->name} submitted — lead transferred to {$toUser->name} ({$next->name})");
            $lead->setRawAttributes($locked->getAttributes(), true);
            $this->notifier()->handedTo($locked, $next, $toUser, $actor, $remarks);
            $lead->unsetRelation('roleAssignments');

            return $record;
        });
    }

    /**
     * The current role's employee (or a Super Admin) temporarily hands $lead back to an earlier role
     * for $hours (1–12) — to fix or add something in that role's tabs. The earlier role's employee
     * gets it with that deadline; the sending role's own deadline is paused until it comes back.
     *
     * @throws WorkflowException
     */
    public function sendBack(Lead $lead, User $actor, int $toRoleId, int $hours, string $remarks, ?int $expectedRoleId = null): LeadTransfer
    {
        if ($hours < self::SEND_BACK_MIN_HOURS || $hours > self::SEND_BACK_MAX_HOURS) {
            throw new WorkflowException('Choose a time between ' . self::SEND_BACK_MIN_HOURS . ' and ' . self::SEND_BACK_MAX_HOURS . ' hours.');
        }
        if (trim($remarks) === '') {
            throw new WorkflowException('Write what needs to be done, so the earlier role knows why the lead came back.');
        }

        return DB::transaction(function () use ($lead, $actor, $toRoleId, $hours, $remarks, $expectedRoleId) {
            $locked = Lead::whereKey($lead->id)->lockForUpdate()->firstOrFail();
            $current = $this->currentRole($locked);

            if (! $current) {
                throw new WorkflowException('This lead has no role to send back from — its workflow is complete or not started.');
            }
            if ($expectedRoleId !== null && $current->id !== $expectedRoleId) {
                throw new WorkflowException('This lead has already moved to another role. Please reload the page.');
            }
            if (! $this->canSubmit($actor, $locked)) {
                throw new WorkflowException('Only the employee assigned for ' . $current->name . ' can send this lead back.', 403);
            }
            if ($this->isSentBack($locked)) {
                throw new WorkflowException('This lead is already sent back temporarily. It must return before it can be sent back again.');
            }
            if (! $current->allow_send_back) {
                throw new WorkflowException("{$current->name} is not allowed to send leads back.");
            }

            $target = $this->sendBackTargets($locked, $actor)->first(fn ($t) => $t['role']->id === $toRoleId);
            if (! $target) {
                throw new WorkflowException('Choose an earlier role that has an employee assigned on this lead.');
            }

            $now = now();
            $fromUserId = $this->assigneeFor($locked, $current)?->user_id;

            $locked->forceFill([
                'send_back_role_id' => $current->id,
                'sent_back_at' => $now,
                'send_back_parent_deadline' => $locked->deadline,
                'current_role_id' => $target['role']->id,
                'role_started_at' => $now,
                'deadline' => $now->copy()->addHours($hours),
            ])->save();

            $record = $this->log($locked, LeadTransfer::ACTION_SENT_BACK, $current, $fromUserId, null, $target['role'], $target['user']->id, $actor,
                "[{$hours} " . ($hours === 1 ? 'hour' : 'hours') . '] ' . trim($remarks));
            $locked->logActivity($actor->id, 'sent_back', "{$current->name} sent the lead back to {$target['user']->name} ({$target['role']->name}) for {$hours}h");
            $lead->setRawAttributes($locked->getAttributes(), true);
            $this->notifier()->sentBack($locked, $target['role'], $target['user'], $current, $hours, $actor, trim($remarks));
            $lead->unsetRelation('roleAssignments');

            return $record;
        });
    }

    /**
     * The earlier role is done: the lead goes back to the role that sent it, whose deadline is pushed
     * out by the time the lead was away.
     */
    private function returnFromSendBack(Lead $lead, Lead $locked, Role $current, Role $parent, ?int $fromUserId, ?Carbon $dueAt, ?User $actor, ?string $remarks, Carbon $now, bool $expired = false): LeadTransfer
    {
        $toUser = $this->ensureAssignee($locked, $parent, $actor, notify: false);
        if (! $toUser) {
            throw new WorkflowException("{$parent->name} has no active employee to take this lead back. Ask an Admin to add one to the role, then submit again.");
        }

        $away = $locked->sent_back_at ? (int) $locked->sent_back_at->diffInSeconds($now, true) : 0;
        $parentDeadline = $locked->send_back_parent_deadline?->copy()->addSeconds($away);

        $locked->forceFill([
            'current_role_id' => $parent->id,
            'role_started_at' => $now,
            'deadline' => $parentDeadline,
            'send_back_role_id' => null,
            'sent_back_at' => null,
            'send_back_parent_deadline' => null,
        ])->save();

        $record = $this->log($locked, LeadTransfer::ACTION_RETURNED, $current, $fromUserId, $dueAt, $parent, $toUser->id, $actor, $remarks);
        $locked->logActivity($actor?->id ?? $fromUserId ?? $toUser->id, 'returned', $expired
            ? "{$current->name}'s send-back time ran out — lead returned automatically to {$toUser->name} ({$parent->name})"
            : "{$current->name} finished the sent-back work — lead returned to {$toUser->name} ({$parent->name})");
        $lead->setRawAttributes($locked->getAttributes(), true);
        $lead->unsetRelation('roleAssignments');
        $this->notifier()->returned($locked, $parent, $toUser, $current, $actor, $expired);

        return $record;
    }

    /**
     * A temporary send-back whose time has run out goes back to the role that sent it, by itself
     * (run by leads:check-deadlines). The earlier role's unfinished tabs don't stop it. Returns the
     * history record, or null when the lead isn't (or is no longer) an expired send-back.
     */
    public function expireSendBack(Lead $lead): ?LeadTransfer
    {
        return DB::transaction(function () use ($lead) {
            $locked = Lead::whereKey($lead->id)->lockForUpdate()->first();
            if (! $locked || ! $this->isSentBack($locked) || ! $locked->deadline || $locked->deadline->isFuture()) {
                return null;
            }
            $current = $this->currentRole($locked);
            $parent = $this->sendBackParent($locked);
            if (! $current || ! $parent) {
                return null;
            }

            try {
                return $this->returnFromSendBack($lead, $locked, $current, $parent, $this->assigneeFor($locked, $current)?->user_id,
                    $locked->deadline, null, 'Send-back time ran out — returned automatically.', now(), expired: true);
            } catch (WorkflowException) {
                return null; // the parent role has no active employee: leave it for an Admin
            }
        });
    }

    /**
     * Lead status follows the workflow: a lead still "New" / "Contacted" is "In Progress" once it
     * leaves the first role. Anything else chosen by hand is kept.
     *
     * @return array<string, string>
     */
    private function statusOnTransfer(Lead $lead): array
    {
        return in_array($lead->status, [Lead::STATUS_NEW, Lead::STATUS_CONTACTED], true)
            ? ['status' => Lead::STATUS_IN_PROGRESS]
            : [];
    }

    /** When every role is done the lead is "Completed" — unless it was closed (rejected / cancelled / lost). */
    private function statusOnComplete(Lead $lead): array
    {
        return in_array($lead->status, self::CLOSED_STATUSES, true) ? [] : ['status' => Lead::STATUS_COMPLETED];
    }

    /** Statuses that end a lead by hand; the workflow never overwrites them. */
    public const CLOSED_STATUSES = [Lead::STATUS_REJECTED, Lead::STATUS_CANCELLED, Lead::STATUS_LOST];

    /**
     * "Completed" means every role has finished: it can't be chosen by hand while the workflow is
     * still running (that is how a lead ended up "Approved / Completed" in the middle of Role 2).
     * Returns an error message, or null when $status is fine for $lead.
     */
    public function statusError(?Lead $lead, ?string $status): ?string
    {
        if ($status !== Lead::STATUS_COMPLETED || ! $this->isConfigured()) {
            return null;
        }
        if ($lead && ($lead->workflow_completed_at || $lead->status === Lead::STATUS_COMPLETED)) {
            return null;
        }

        return 'A lead becomes "Completed" by itself when the last role finishes it — it can\'t be set by hand while the workflow is still running.';
    }

    private function notifier(): LeadNotifier
    {
        return app(LeadNotifier::class);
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
            $this->notifier()->reassignedTo($lead, $role, $toUser, $actor);

            return $record;
        });
    }

    /**
     * The employee who works $role on $lead, filling the gap when there is none: if nobody is
     * assigned, or the assigned user is no longer an active user of the role, the role's active
     * employee with the fewest open leads in that role is assigned (and it is logged). Returns null
     * only when the role has no active employee at all.
     */
    public function ensureAssignee(Lead $lead, Role $role, ?User $actor, bool $notify = true): ?User
    {
        $eligible = $this->eligibleUsers($role);
        $assignment = $lead->roleAssignments()->where('role_id', $role->id)->first();

        if ($assignment && $eligible->contains('id', $assignment->user_id)) {
            return $eligible->firstWhere('id', $assignment->user_id);
        }
        if ($eligible->isEmpty()) {
            return null;
        }

        $load = LeadRoleAssignment::query()
            ->where('role_id', $role->id)
            ->whereIn('user_id', $eligible->pluck('id'))
            ->whereHas('lead', fn (Builder $q) => $q->whereNull('workflow_completed_at'))
            ->selectRaw('user_id, COUNT(*) as open_leads')
            ->groupBy('user_id')
            ->pluck('open_leads', 'user_id');

        $user = $eligible->sortBy(fn (User $u) => [(int) ($load[$u->id] ?? 0), $u->id])->first();
        $fromUserId = $assignment?->user_id;

        $lead->roleAssignments()->updateOrCreate(
            ['role_id' => $role->id],
            ['user_id' => $user->id, 'assigned_by' => $actor?->id, 'assigned_at' => now()]
        );

        $why = $fromUserId ? 'the assigned employee is no longer active in this role' : 'no employee was assigned';
        $action = $fromUserId ? LeadTransfer::ACTION_REASSIGNED : LeadTransfer::ACTION_ASSIGNED;
        $this->log($lead, $action, $fromUserId ? $role : null, $fromUserId, null, $role, $user->id, $actor, "Auto-assigned ({$why}).");
        $lead->logActivity($actor?->id ?? $user->id, $fromUserId ? 'reassigned' : 'assigned', "{$role->name} tabs auto-assigned to {$user->name} ({$why})");
        $lead->unsetRelation('roleAssignments');
        if ($notify) {
            $this->notifier()->reassignedTo($lead, $role, $user, $actor);
        }

        return $user;
    }

    /**
     * $user can no longer work some roles (deactivated, deleted or moved to another role): every open
     * lead they were assigned for such a role goes to another active employee of it (ensureAssignee,
     * which alerts them). Returns how many moved and the leads left with nobody (no other employee).
     *
     * @return array{moved: int, stuck: array<int, string>}
     */
    public function handOffLeadsOf(User $user, ?User $actor): array
    {
        $moved = 0;
        $stuck = [];

        LeadRoleAssignment::query()
            ->where('user_id', $user->id)
            ->whereHas('lead', fn (Builder $q) => $q->whereNull('workflow_completed_at'))
            ->with(['lead', 'role'])
            ->get()
            ->each(function (LeadRoleAssignment $assignment) use ($actor, &$moved, &$stuck) {
                if (! $assignment->lead || ! $assignment->role) {
                    return;
                }
                $newUser = DB::transaction(fn () => $this->ensureAssignee($assignment->lead, $assignment->role, $actor));
                if (! $newUser) {
                    $stuck[] = "{$assignment->lead->name} ({$assignment->role->name})";
                } elseif ($newUser->id !== $assignment->user_id) {
                    $moved++;
                }
            });

        return ['moved' => $moved, 'stuck' => $stuck];
    }

    /** One line for a flash message about handOffLeadsOf()'s result ('' when nothing happened). */
    public static function handOffSummary(array $result): string
    {
        $text = $result['moved'] ? " {$result['moved']} open lead(s) were reassigned to other employees." : '';
        if ($result['stuck']) {
            $text .= ' No other active employee for: ' . implode(', ', array_slice($result['stuck'], 0, 5))
                . (count($result['stuck']) > 5 ? ' and ' . (count($result['stuck']) - 5) . ' more' : '')
                . ' — use "Change Employee" on these leads.';
        }

        return $text;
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
