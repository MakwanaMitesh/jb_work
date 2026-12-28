<?php

namespace App\Services;

use App\Models\Lead;
use App\Models\LeadQuery;
use App\Models\Role;
use App\Models\User;
use App\Support\LeadTabs;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Queries on a lead.
 *
 * Raising: from the Visit Query or the File Submit tab (LeadQuery::SOURCES), by whoever has that tab
 * to work on the lead (the role that checks it — Role 3 in the agreed setup), or a Super Admin. Each query names a Lead tab (module), a description and a
 * status; several can be raised at once.
 *
 * Fixing: the query belongs to the role that owns that tab (owner_role_id). That role's employee on
 * the lead sees it in the Query module, can open the lead to edit that tab while it's unresolved
 * (LeadWorkflow::queryTabs()), and changes its status. The raiser can change the status too (e.g.
 * reopen it); a Super Admin can do everything.
 */
class LeadQueryService
{
    /** Input name of the query rows carried by the lead form (Visit Query tab). */
    public const LEAD_FORM_FIELD = 'lq';

    /**
     * Lead-form input name per source tab (Create page, where cards ride along with the lead).
     *
     * @var array<string, string>
     */
    public const LEAD_FORM_FIELDS = [
        LeadQuery::SOURCE_VISIT_QUERY => self::LEAD_FORM_FIELD,
        LeadQuery::SOURCE_FILE_SUBMIT => 'lq_file_submit',
    ];

    public static function leadFormField(string $source): string
    {
        return self::LEAD_FORM_FIELDS[$source] ?? self::LEAD_FORM_FIELD;
    }

    /**
     * Takes the query rows of every source out of the validated lead-form data.
     *
     * @param array<string, mixed> $validated
     * @return array<string, array|null> source => rows
     */
    public static function pullLeadFormRows(array &$validated): array
    {
        $rows = [];
        foreach (self::LEAD_FORM_FIELDS as $source => $field) {
            $rows[$source] = $validated[$field] ?? null;
            unset($validated[$field]);
        }

        return $rows;
    }

    public function __construct(private LeadWorkflow $workflow) {}

    /**
     * Validation for the query rows in the lead form. They're optional there: a row left fully
     * blank is ignored, but a row with a module needs a description and vice versa.
     */
    public static function leadFormRules(): array
    {
        $rules = [];
        foreach (self::LEAD_FORM_FIELDS as $source => $f) {
            $rules += [
                $f => ['nullable', 'array', 'max:20'],
                "{$f}.*.module" => ['nullable', "required_with:{$f}.*.description", 'string', \Illuminate\Validation\Rule::in(self::queryableModules($source))],
                "{$f}.*.description" => ['nullable', "required_with:{$f}.*.module", 'string', 'max:2000'],
                "{$f}.*.status" => ['nullable', 'string', \Illuminate\Validation\Rule::in(array_keys(LeadQuery::STATUSES))],
            ];
        }

        return $rules;
    }

    public static function leadFormMessages(): array
    {
        $messages = [];
        foreach (self::LEAD_FORM_FIELDS as $f) {
            $messages += [
                "{$f}.*.module.required_with" => 'Select the module for this query.',
                "{$f}.*.description.required_with" => 'Write a description for this query.',
            ];
        }

        return $messages;
    }

    /**
     * The tabs a query can be about: those of the roles before the reviewing role (the one that
     * owns the source tab, Visit Query or File Submit — Role 3 reviews Role 1's and Role 2's work).
     * With no reviewing role set up, every tab.
     *
     * @return array<int, string> tab keys
     */
    public static function queryableModules(string $source = LeadQuery::SOURCE_VISIT_QUERY): array
    {
        $workflow = app(LeadWorkflow::class);
        $roles = $workflow->tabRoles()->values();
        $reviewIndex = $roles->search(fn (Role $role) => in_array($source, $role->leadTabs(), true));

        if ($reviewIndex === false || $reviewIndex === 0) {
            return LeadTabs::keys();
        }

        return LeadTabs::sorted($roles->take($reviewIndex)->flatMap(fn (Role $role) => $role->leadTabs())->unique()->values()->all());
    }

    /**
     * Module choices for a query, grouped by the role that will fix it (so the picker says who gets
     * it): "Detail Entry" => [details_sheet => Details Sheet, ...].
     *
     * @return array<string, array<string, string>> group label => [tab key => label]
     */
    public static function moduleOptions(string $source = LeadQuery::SOURCE_VISIT_QUERY): array
    {
        $workflow = app(LeadWorkflow::class);
        $allowed = self::queryableModules($source);
        $options = [];

        foreach ($workflow->tabRoles()->values() as $role) {
            foreach (LeadTabs::sorted($role->leadTabs()) as $key) {
                if (! in_array($key, $allowed, true)) {
                    continue;
                }
                $group = LeadTabs::groupOf($key);
                $options['Fixed by ' . $role->name][$key] = $group ? LeadTabs::groupLabel($group) . ' › ' . LeadTabs::subLabel($key) : LeadTabs::label($key);
            }
        }

        // Tabs no role owns (only possible with no reviewing role set up).
        $owned = collect($options)->flatMap(fn ($o) => array_keys($o))->all();
        foreach ($allowed as $key) {
            if (! in_array($key, $owned, true)) {
                $options['Other'][$key] = LeadTabs::label($key);
            }
        }

        return $options;
    }

    /**
     * Raises the query rows submitted with the lead form, if $user may raise queries on $lead.
     * $rowsBySource is pullLeadFormRows()'s result (source => rows); a plain list of rows is taken
     * as Visit Query's. Fully blank rows are dropped; returns how many were raised.
     */
    public function raiseFromLeadForm(Lead $lead, User $user, ?array $rowsBySource): int
    {
        $bySource = $rowsBySource && array_intersect_key($rowsBySource, LeadQuery::SOURCES) !== []
            ? $rowsBySource
            : [LeadQuery::SOURCE_VISIT_QUERY => $rowsBySource];

        $count = 0;
        foreach ($bySource as $source => $rows) {
            if (isset(LeadQuery::SOURCES[$source])) {
                $count += $this->raiseRows($lead, $user, $rows, $source);
            }
        }

        return $count;
    }

    private function raiseRows(Lead $lead, User $user, ?array $rows, string $source): int
    {
        $rows = collect($rows ?? [])
            ->filter(fn ($r) => is_array($r) && filled($r['module'] ?? null) && filled($r['description'] ?? null))
            ->map(fn ($r) => [
                'module' => $r['module'],
                'description' => $r['description'],
                'status' => $r['status'] ?? LeadQuery::STATUS_OPEN,
            ])
            ->values()
            ->all();

        if (! $rows || ! $this->canRaise($user, $lead, $source)) {
            return 0;
        }

        return $this->raise($lead, $user, $rows, $source);
    }

    /** The role whose tabs include $module (null when no role has it). */
    public function ownerRoleFor(string $module): ?Role
    {
        return $this->workflow->tabRoles()->first(fn (Role $role) => in_array($module, $role->leadTabs(), true));
    }

    /**
     * Whether $user may raise queries on $lead from $source (a LeadQuery::SOURCES tab), or — with
     * $source null — from any of them.
     */
    public function canRaise(?User $user, Lead $lead, ?string $source = LeadQuery::SOURCE_VISIT_QUERY): bool
    {
        if (! $user) {
            return false;
        }
        if ($source === null) {
            return $this->raisableSources($user, $lead) !== [];
        }
        if (! isset(LeadQuery::SOURCES[$source])) {
            return false;
        }
        if ($this->workflow->isSuperAdmin($user)) {
            return true;
        }

        return ($this->workflow->tabAccess($user, $lead)[$source] ?? null) === 'edit'
            && $user->can("{$source}.update");
    }

    /** @return array<string, string> the sources $user may raise from on $lead => label */
    public function raisableSources(?User $user, Lead $lead): array
    {
        return array_filter(LeadQuery::SOURCES, fn ($label, $source) => $this->canRaise($user, $lead, $source), ARRAY_FILTER_USE_BOTH);
    }

    /**
     * Queries $user may see: all for a Super Admin; otherwise those they raised, and those on leads
     * where they are the chosen employee of the owning or the raising role.
     */
    public function visibleQueries(User $user): Builder
    {
        $query = LeadQuery::query()->whereHas('lead'); // not the queries of deleted leads
        if ($this->workflow->isSuperAdmin($user)) {
            return $query;
        }

        return $query->where(function (Builder $q) use ($user) {
            $q->where('lead_queries.raised_by', $user->id)
                ->orWhereExists(fn ($e) => $e->from('lead_role_assignments')
                    ->whereColumn('lead_role_assignments.lead_id', 'lead_queries.lead_id')
                    ->where('lead_role_assignments.user_id', $user->id)
                    ->where(fn ($r) => $r
                        ->whereColumn('lead_role_assignments.role_id', 'lead_queries.owner_role_id')
                        ->orWhereColumn('lead_role_assignments.role_id', 'lead_queries.raised_role_id')));
        });
    }

    public function canView(?User $user, Lead $lead): bool
    {
        if (! $user) {
            return false;
        }

        return $this->canRaise($user, $lead, null)
            || $this->visibleQueries($user)->where('lead_queries.lead_id', $lead->id)->exists();
    }

    public function canChangeStatus(?User $user, LeadQuery $query): bool
    {
        if (! $user) {
            return false;
        }
        if ($this->workflow->isSuperAdmin($user) || $query->raised_by === $user->id) {
            return true;
        }

        return $query->lead->roleAssignments()
            ->where('user_id', $user->id)
            ->whereIn('role_id', array_filter([$query->owner_role_id, $query->raised_role_id]))
            ->exists();
    }

    /** Whether $user is the one to fix $query (the owning role's employee on the lead). */
    public function isFixer(?User $user, LeadQuery $query): bool
    {
        return $user && $query->owner_role_id && $query->lead->roleAssignments()
            ->where('user_id', $user->id)->where('role_id', $query->owner_role_id)->exists();
    }

    /**
     * Raises several queries at once.
     *
     * @param array<int, array{module: string, description: string, status: string}> $rows
     * @return int how many were created
     */
    public function raise(Lead $lead, User $user, array $rows, string $source = LeadQuery::SOURCE_VISIT_QUERY): int
    {
        $current = $this->workflow->currentRole($lead);
        $raisedRoleId = $current && $this->workflow->isCurrentHolder($user, $lead) ? $current->id : null;

        return DB::transaction(function () use ($lead, $user, $rows, $raisedRoleId, $source) {
            $created = collect();
            foreach ($rows as $row) {
                $status = $row['status'];
                $created[] = $lead->queries()->create([
                    'source' => $source,
                    'module' => $row['module'],
                    'description' => trim($row['description']),
                    'status' => $status,
                    'owner_role_id' => $this->ownerRoleFor($row['module'])?->id,
                    'raised_by' => $user->id,
                    'raised_role_id' => $raisedRoleId,
                    'resolved_at' => $status === LeadQuery::STATUS_RESOLVED ? now() : null,
                ]);
            }

            $labels = collect($rows)->map(fn ($r) => LeadTabs::label($r['module']))->unique()->implode(', ');
            $lead->logActivity($user->id, 'query_raised', count($rows) . ' ' . (count($rows) === 1 ? 'query' : 'queries') . ' raised from ' . LeadQuery::SOURCES[$source] . " on: {$labels}");
            app(LeadNotifier::class)->queriesRaised($lead, $created->reject(fn (LeadQuery $q) => $q->isResolved()), $user);

            return count($rows);
        });
    }

    public function changeStatus(LeadQuery $query, User $user, string $status, ?string $remarks): void
    {
        $remarks = $remarks !== null && trim($remarks) !== '' ? trim($remarks) : null;

        $query->update([
            'status' => $status,
            'status_remarks' => $remarks ?? $query->status_remarks,
            'status_changed_by' => $user->id,
            'status_changed_at' => now(),
            'resolved_at' => $status === LeadQuery::STATUS_RESOLVED ? ($query->resolved_at ?? now()) : null,
        ]);

        $query->lead->logActivity($user->id, 'query_status', "Query on {$query->moduleLabel()} marked {$query->statusLabel()}" . ($remarks ? " — {$remarks}" : ''));
        app(LeadNotifier::class)->queryStatusChanged($query, $user);
    }

    /**
     * Sidebar entry: whether to show "Query", and how many unresolved queries wait on $user
     * (to fix, or — for a Super Admin — in total).
     *
     * @return array{show: bool, count: int}
     */
    public function navInfo(?User $user): array
    {
        if (! $user) {
            return ['show' => false, 'count' => 0];
        }

        if ($this->workflow->isSuperAdmin($user)) {
            return ['show' => true, 'count' => LeadQuery::unresolved()->whereHas('lead')->count()];
        }

        $toFix = LeadQuery::query()
            ->unresolved()
            ->whereHas('lead')
            ->whereExists(fn ($e) => $e->from('lead_role_assignments')
                ->whereColumn('lead_role_assignments.lead_id', 'lead_queries.lead_id')
                ->whereColumn('lead_role_assignments.role_id', 'lead_queries.owner_role_id')
                ->where('lead_role_assignments.user_id', $user->id))
            ->count();

        $show = $toFix > 0
            || $user->can('visit_query.view')
            || $user->can('file_submit.view')
            || $this->workflow->isWorkflowUser($user)
            || $this->visibleQueries($user)->exists();

        return ['show' => $show, 'count' => $toFix];
    }
}
