<?php

namespace App\Services;

use App\Models\Lead;
use App\Models\LeadQuery;
use App\Models\Role;
use App\Models\User;
use App\Notifications\LeadAlert;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;

/**
 * Who hears about what on a lead (in-app alerts, the topbar bell). Alerts are sent only once the
 * surrounding database transaction has committed, never to the person who did the action, and only
 * to active users.
 */
class LeadNotifier
{
    /** The lead reached $role and $user now works it (a transfer, an auto-assignment or Admin's change). */
    public function handedTo(Lead $lead, Role $role, ?User $user, ?User $actor, ?string $remarks = null): void
    {
        $due = $lead->deadline ? ' Deadline: ' . $lead->deadline->format('d M Y, h:i A') . '.' : '';
        $this->send($user, $actor, new LeadAlert(
            LeadAlert::KIND_ASSIGNED,
            "New lead for you: {$lead->name}",
            "{$role->name} — the lead is now with you." . $due . ($remarks ? " Note: {$remarks}" : ''),
            route('admin.leads.edit', $lead),
            $lead->id,
        ));
    }

    /** Admin gave $role's tabs on $lead to $user (not the current step necessarily). */
    public function reassignedTo(Lead $lead, Role $role, ?User $user, ?User $actor): void
    {
        $this->send($user, $actor, new LeadAlert(
            LeadAlert::KIND_REASSIGNED,
            "You were assigned: {$lead->name}",
            "You now work {$role->name} on this lead" . ($lead->current_role_id === $role->id ? ' — it is with you now.' : ' — it will come to you at that step.'),
            route('admin.leads.edit', $lead),
            $lead->id,
        ));
    }

    public function sentBack(Lead $lead, Role $toRole, ?User $user, Role $fromRole, int $hours, ?User $actor, string $remarks): void
    {
        $this->send($user, $actor, new LeadAlert(
            LeadAlert::KIND_SENT_BACK,
            "Lead sent back to you: {$lead->name}",
            "{$fromRole->name} sent it back for {$hours} " . ($hours === 1 ? 'hour' : 'hours') . " ({$toRole->name}): {$remarks}",
            route('admin.leads.edit', $lead),
            $lead->id,
        ));
    }

    public function returned(Lead $lead, Role $toRole, ?User $user, Role $fromRole, ?User $actor, bool $expired = false): void
    {
        $this->send($user, $actor, new LeadAlert(
            LeadAlert::KIND_RETURNED,
            "Lead returned to you: {$lead->name}",
            $expired
                ? "The {$fromRole->name} send-back time ran out, so the lead came back to {$toRole->name}."
                : "{$fromRole->name} finished the sent-back work — the lead is back with {$toRole->name}.",
            route('admin.leads.edit', $lead),
            $lead->id,
        ));
    }

    public function completed(Lead $lead, ?User $actor): void
    {
        $this->sendMany($this->admins(), $actor, new LeadAlert(
            LeadAlert::KIND_COMPLETED,
            "Workflow completed: {$lead->name}",
            'All roles have finished this lead.',
            route('admin.leads.show', $lead),
            $lead->id,
        ));
    }

    /** Queries raised on $lead: each owning role's employee hears about theirs. */
    public function queriesRaised(Lead $lead, Collection $queries, ?User $actor): void
    {
        $assignments = $lead->roleAssignments()->with('user')->get()->keyBy('role_id');

        $queries->groupBy('owner_role_id')->each(function (Collection $group, $roleId) use ($lead, $assignments, $actor) {
            $user = $assignments->get($roleId)?->user;
            $modules = $group->map(fn (LeadQuery $q) => $q->moduleLabel())->unique()->implode(', ');
            $this->send($user, $actor, new LeadAlert(
                LeadAlert::KIND_QUERY,
                ($group->count() === 1 ? 'New query' : $group->count() . ' new queries') . " on {$lead->name}",
                "To fix: {$modules}.",
                route('admin.queries.show', $lead),
                $lead->id,
            ));
        });
    }

    public function queryStatusChanged(LeadQuery $query, ?User $actor): void
    {
        $this->send($query->raiser, $actor, new LeadAlert(
            LeadAlert::KIND_QUERY_STATUS,
            "Query {$query->statusLabel()}: {$query->lead->name}",
            "{$query->moduleLabel()}" . ($query->status_remarks ? " — {$query->status_remarks}" : ''),
            route('admin.queries.show', $query->lead) . '#query-' . $query->id,
            $query->lead_id,
        ));
    }

    /** The current holder's deadline has passed. */
    public function overdue(Lead $lead, Role $role, ?User $holder): void
    {
        $this->send($holder, null, new LeadAlert(
            LeadAlert::KIND_OVERDUE,
            "Deadline passed: {$lead->name}",
            "{$role->name} was due " . $lead->deadline->format('d M Y, h:i A') . ' (' . $lead->deadline->diffForHumans() . '). Please finish and transfer it.',
            route('admin.leads.edit', $lead),
            $lead->id,
        ));
    }

    /** Escalation to every Admin: leads that just went past their deadline. */
    public function escalateOverdue(Collection $leads): void
    {
        if ($leads->isEmpty()) {
            return;
        }
        $names = $leads->take(5)->map(fn (Lead $l) => $l->name . ($l->currentRole ? " ({$l->currentRole->name})" : ''))->implode(', ');
        $this->sendMany($this->admins(), null, new LeadAlert(
            LeadAlert::KIND_ESCALATION,
            $leads->count() === 1 ? '1 lead is overdue' : "{$leads->count()} leads are overdue",
            $names . ($leads->count() > 5 ? ' and ' . ($leads->count() - 5) . ' more.' : '.'),
            route('admin.pendency.index'),
            $leads->count() === 1 ? $leads->first()->id : null,
        ));
    }

    /** Admins (Super Admin role holders) who are active. */
    public function admins(): Collection
    {
        return User::role('Admin')->where('status', 'active')->get();
    }

    private function send(?User $user, ?User $actor, LeadAlert $alert): void
    {
        $this->sendMany(collect($user ? [$user] : []), $actor, $alert);
    }

    private function sendMany(Collection $users, ?User $actor, LeadAlert $alert): void
    {
        $users = $users->filter(fn ($u) => $u instanceof User && $u->isActive() && ! $u->trashed() && $u->id !== $actor?->id)->unique('id');
        if ($users->isEmpty()) {
            return;
        }

        DB::afterCommit(fn () => Notification::send($users, $alert));
    }
}
