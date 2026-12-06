{{--
    "Role Assignments" on an existing lead: the roles in workflow order, who works each one, which
    role holds the lead now (with its live deadline countdown) and how far each role's tabs are —
    plus "Submit & Transfer to Next Role" for the current role's employee.

    Expects $lead and $assignmentPanel (LeadWorkflow::assignmentPanel()). $inForm = true when this
    sits inside the Edit page's main form: the Submit button then submits that form (so unsaved
    changes are saved first), and the per-role "Change" forms are left out, since forms can't nest.
--}}
@php
    $ap = $assignmentPanel;
    $inForm = $inForm ?? false;
    $allowChange = ! $inForm && $ap['canReassign'];
    $statusBadge = ['completed' => ['jb-badge-emerald', 'Completed'], 'in_progress' => ['jb-badge-amber', 'In Progress'], 'pending' => ['jb-badge-rose', 'Pending']];
    $current = $ap['current'];
    $isLast = $current && ! $ap['next'];
@endphp

@if ($ap['configured'])
<div class="jb-card mb-4" style="overflow:hidden" id="role-assignments">
    <div class="jb-card-header d-flex flex-wrap align-items-center justify-content-between gap-2">
        <h3 class="jb-section-title m-0">Role Assignments</h3>
        @if ($ap['completed'])
            <span class="jb-badge jb-badge-emerald">All roles done · {{ $lead->workflow_completed_at->format('d M Y, h:i A') }}</span>
        @elseif ($current)
            <span class="d-inline-flex align-items-center gap-2" style="font-size:var(--text-sm)">
                Now with <strong>{{ $current->name }}</strong>
                @include('admin.leads.partials.deadline-countdown', ['deadline' => $lead->deadline])
            </span>
        @endif
    </div>
    <div class="table-responsive">
        <table class="jb-table">
            <thead>
                <tr>
                    <th style="width:3.5rem">Step</th>
                    <th>Role</th>
                    <th>Tabs &amp; Progress</th>
                    <th>Employee</th>
                    <th>Status</th>
                    @if ($allowChange)<th style="min-width:15rem">Change</th>@endif
                </tr>
            </thead>
            <tbody>
                @foreach ($ap['rows'] as $row)
                    <tr @if ($row['state'] === 'current') style="background:color-mix(in oklab, var(--primary-50) 70%, transparent)" @endif>
                        <td><span class="jb-badge jb-badge-slate">{{ $row['step'] }}</span></td>
                        <td>
                            <div class="jb-cell-strong">{{ $row['role']->name }}</div>
                            <div class="jb-muted" style="font-size:var(--text-xs)">{{ $row['role']->sla_days ? $row['role']->sla_days . ' day deadline' : 'No deadline' }}</div>
                        </td>
                        <td style="white-space:normal">
                            <div class="d-flex flex-wrap gap-1">
                                @foreach ($row['progress'] as $tab)
                                    <span class="jb-badge jb-badge-sm {{ $statusBadge[$tab['status']][0] }}">{{ $tab['label'] }} · {{ $statusBadge[$tab['status']][1] }}</span>
                                @endforeach
                            </div>
                        </td>
                        <td>
                            @if ($row['assignment'])
                                <div class="fw-semibold">{{ $row['assignment']->user?->name }}</div>
                            @else
                                <span class="jb-badge jb-badge-sm jb-badge-rose">Not assigned</span>
                            @endif
                        </td>
                        <td class="text-nowrap">
                            @if ($row['state'] === 'current')
                                <div><span class="jb-badge jb-badge-sm jb-badge-indigo">Current</span></div>
                                <div class="mt-1">@include('admin.leads.partials.deadline-countdown', ['deadline' => $lead->deadline])</div>
                                <div class="jb-muted mt-1" style="font-size:var(--text-xs)">since {{ $lead->role_started_at?->format('d M, h:i A') }}</div>
                            @elseif ($row['state'] === 'done')
                                <span class="jb-badge jb-badge-sm jb-badge-emerald">Done</span>
                            @else
                                <span class="jb-badge jb-badge-sm jb-badge-slate">Waiting</span>
                            @endif
                        </td>
                        @if ($allowChange)
                            <td>
                                @if ($row['users']->isEmpty())
                                    <span class="jb-muted" style="font-size:var(--text-xs)">No active employee in this role</span>
                                @elseif ($row['state'] !== 'done')
                                    <form method="POST" action="{{ route('admin.leads.roles.assign', [$lead, $row['role']]) }}" class="d-flex gap-2"
                                        onsubmit="return confirm('Give the {{ e($row['role']->name) }} tabs of this lead to the selected employee?')">
                                        @csrf
                                        <select name="user_id" class="form-select form-select-sm" required>
                                            <option value="">Select…</option>
                                            @foreach ($row['users'] as $employee)
                                                <option value="{{ $employee->id }}" @disabled($row['assignment']?->user_id === $employee->id)>{{ $employee->name }}</option>
                                            @endforeach
                                        </select>
                                        <button type="submit" class="btn btn-outline-primary btn-sm flex-shrink-0">{{ $row['assignment'] ? 'Change' : 'Assign' }}</button>
                                    </form>
                                @endif
                            </td>
                        @endif
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>

    @if ($current && $ap['canSubmit'])
        <div class="p-4 border-top">
            @unless ($inForm)
                <form method="POST" action="{{ route('admin.leads.submit-role', $lead) }}">
                    @csrf
            @endunless
                    <input type="hidden" name="submit_role_id" value="{{ $current->id }}">
                    <div class="row g-3 align-items-end">
                        <div class="col-12 col-md-5">
                            <span class="jb-detail-label">Next</span>
                            <span class="jb-detail-value">
                                @if ($ap['next'])
                                    {{ $ap['next']->name }} → {{ $ap['nextAssignee']?->name ?? 'not assigned yet' }}
                                    <span class="jb-muted fw-normal">({{ $ap['next']->sla_days ? $ap['next']->sla_days . ' day deadline starts on transfer' : 'no deadline' }})</span>
                                @else
                                    Last role — submitting completes the lead's workflow
                                @endif
                            </span>
                        </div>
                        <div class="col-12 col-md-4">
                            <x-input-label-bs for="submit_remarks" value="Remarks (optional)" />
                            <x-text-input-bs id="submit_remarks" type="text" name="submit_remarks" maxlength="1000" placeholder="Anything the next person should know" />
                        </div>
                        <div class="col-12 col-md-3 d-grid">
                            <button type="submit" class="btn btn-success jb-btn-tall"
                                @if ($inForm) name="workflow_action" value="submit" @endif
                                onclick="return confirm(@js($isLast
                                    ? 'Submit ' . $current->name . ' and complete this lead\'s workflow?'
                                    : 'Submit and transfer this lead to ' . ($ap['nextAssignee']?->name ?? $ap['next']->name) . ' (' . $ap['next']->name . ')? You will no longer be able to edit it.'))">
                                {{ $isLast ? 'Submit & Complete' : 'Submit & Transfer to Next Role' }}
                            </button>
                        </div>
                    </div>
                    @unless ($ap['currentTabsComplete'])
                        <p class="jb-form-help m-0 mt-2">
                            All of {{ $current->name }}'s tabs must be <strong>Completed</strong> before submitting.
                            @if ($inForm) Submitting saves your changes first, then checks. @endif
                        </p>
                    @endunless
            @unless ($inForm)
                </form>
            @endunless
        </div>
    @endif
</div>
@endif
