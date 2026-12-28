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
    // The step bar under the form carries Submit for the current role's employee (step-actions).
    $hideSubmit = $hideSubmit ?? false;
    $allowChange = ! $inForm && $ap['canReassign'];
    $current = $ap['current'];
    $sentBack = $ap['sentBack'] ?? false;
    $isLast = $current && ! $ap['next'] && ! $sentBack;
    // Why the lead was sent back: the latest "sent back" entry in its history.
    $sendBackRecord = $sentBack
        ? $lead->transfers()->where('action', \App\Models\LeadTransfer::ACTION_SENT_BACK)->latest('transferred_at')->latest('id')->first()
        : null;
    // The table, Submit and "Change" are for an Admin (Super Admin or leads.assign) only. An
    // employee transfers with the step bar on the Edit page; they only get the sent-back notice
    // and, for a role that may, the "Send back temporarily" form.
    $viewer = auth()->user();
    $adminView = $ap['canReassign'] || ($viewer && app(\App\Services\LeadWorkflow::class)->isSuperAdmin($viewer));
    $employeeCard = ! $adminView && $current && ($sentBack || $ap['sendBackTargets']->isNotEmpty());
@endphp

@if ($ap['configured'] && ($adminView || $employeeCard))
<div class="jb-card mb-4" style="overflow:hidden" id="role-assignments">
    @if ($adminView)
    <div class="jb-card-header d-flex flex-wrap align-items-center justify-content-between gap-2">
        <h3 class="jb-section-title m-0">Role Assignments</h3>
        @if ($ap['completed'])
            <span class="jb-badge jb-badge-emerald">All roles done · {{ $lead->workflow_completed_at->format('d M Y, h:i A') }}</span>
        @elseif ($current)
            <span class="d-inline-flex flex-wrap align-items-center gap-2" style="font-size:var(--text-sm)">
                @if ($sentBack)
                    <span class="jb-badge jb-badge-amber">Sent back by {{ $ap['sendBackParent']->name }}</span>
                @endif
                Now with <strong>{{ $current->name }}</strong>
                @include('admin.leads.partials.deadline-countdown', ['deadline' => $lead->deadline])
            </span>
        @endif
    </div>
    @endif
    @if ($sentBack)
        <div class="jb-alert jb-alert-warning m-3 mb-0 d-flex flex-column gap-1">
            <div>
                <strong>Temporarily sent back</strong> by {{ $ap['sendBackParent']->name }}
                @if ($sendBackRecord?->fromUser) ({{ $sendBackRecord->fromUser->name }}) @endif
                on {{ $ap['sentBackAt']?->format('d M, h:i A') }} —
                {{ $current->name }} must finish and return it by <strong>{{ $lead->deadline?->format('d M, h:i A') }}</strong>.
            </div>
            @if ($sendBackRecord?->remarks)
                <div><span class="fw-semibold">What to do:</span> {{ $sendBackRecord->remarks }}</div>
            @endif
            <div class="jb-muted" style="font-size:var(--text-xs)">{{ $ap['sendBackParent']->name }}'s own deadline is paused and will be extended by the time the lead spends here.</div>
        </div>
    @endif

    @if ($adminView)
    <div class="table-responsive">
        <table class="jb-table">
            <thead>
                <tr>
                    <th style="width:3.5rem">Step</th>
                    <th>Role</th>
                    <th>Tabs &amp; Progress</th>
                    <th>Employee</th>
                    <th>Status</th>
                    @if ($allowChange)<th style="min-width:15rem">Change Employee</th>@endif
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
                                    @php $tabStyle = \App\Services\LeadWorkflow::tabStatusStyle($tab['status']); @endphp
                                    <span class="jb-badge jb-badge-sm {{ $tabStyle['badge'] }}">{{ $tab['label'] }} · {{ $tabStyle['label'] }}</span>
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
                            @elseif ($row['state'] === 'paused')
                                <div><span class="jb-badge jb-badge-sm jb-badge-amber">Paused</span></div>
                                <div class="jb-muted mt-1" style="font-size:var(--text-xs)">waiting for the lead to return</div>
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

    @endif

    @if ($adminView && $current && $ap['canSubmit'] && ! $hideSubmit)
        <div class="p-4 border-top">
            @unless ($inForm)
                <form method="POST" action="{{ route('admin.leads.submit-role', $lead) }}">
                    @csrf
            @endunless
                    <input type="hidden" name="submit_role_id" value="{{ $current->id }}">
                    <div class="row g-3 align-items-end">
                        <div class="col-12 col-md-5">
                            <span class="jb-detail-label">{{ $sentBack ? 'Returns to' : 'Next' }}</span>
                            <span class="jb-detail-value">
                                @if ($sentBack)
                                    {{ $ap['next']->name }} → {{ $ap['nextAssignee']?->name ?? 'not assigned' }}
                                    <span class="jb-muted fw-normal">(their deadline resumes, extended by the time away)</span>
                                @elseif ($ap['next'])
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
                                    : ($sentBack
                                        ? 'Done? Return this lead to ' . ($ap['nextAssignee']?->name ?? $ap['next']->name) . ' (' . $ap['next']->name . ')? You will no longer be able to edit it.'
                                        : 'Submit and transfer this lead to ' . ($ap['nextAssignee']?->name ?? $ap['next']->name) . ' (' . $ap['next']->name . ')? You will no longer be able to edit it.')))">
                                {{ $isLast ? 'Submit & Complete' : ($sentBack ? 'Complete & Return to ' . $ap['next']->name : 'Submit & Transfer to Next Role') }}
                            </button>
                        </div>
                    </div>
                    @unless ($ap['currentTabsComplete'])
                        <p class="jb-form-help m-0 mt-2">
                            All of {{ $current->name }}'s tabs must be <strong>Completed</strong> before submitting (Documents needs only the types marked Required; tabs with no fields yet don't hold it up).
                            @if ($inForm) Submitting saves your changes first, then checks. @endif
                        </p>
                    @endunless
            @unless ($inForm)
                </form>
            @endunless
        </div>
    @endif

    {{-- Temporary send-back to an earlier role (only for roles that allow it). --}}
    @if ($current && $ap['sendBackTargets']->isNotEmpty())
        <div class="p-4 border-top" style="background:color-mix(in oklab, var(--amber-50) 60%, transparent)">
            <div class="d-flex flex-wrap align-items-center justify-content-between gap-2">
                <div>
                    <div class="fw-semibold">Need something fixed by an earlier role?</div>
                    <div class="jb-muted" style="font-size:var(--text-sm)">
                        Send the lead back for {{ min($ap['sendBackHours']) }}–{{ max($ap['sendBackHours']) }} hours. Your deadline pauses and the lead comes back to you when they submit.
                    </div>
                </div>
                @if ($inForm)
                    <a href="{{ route('admin.leads.show', $lead) }}#role-assignments" class="btn btn-outline-warning btn-sm">Send back from lead details</a>
                @else
                    <button type="button" class="btn btn-outline-warning btn-sm" data-bs-toggle="collapse" data-bs-target="#send-back-form" aria-expanded="false">
                        Send Back Temporarily
                    </button>
                @endif
            </div>

            @unless ($inForm)
                <form method="POST" action="{{ route('admin.leads.send-back', $lead) }}" id="send-back-form" class="collapse mt-3 {{ $errors->hasAny(['send_back_role_id', 'send_back_hours', 'send_back_remarks']) ? 'show' : '' }}">
                    @csrf
                    <input type="hidden" name="submit_role_id" value="{{ $current->id }}">
                    <div class="row g-3 align-items-start">
                        <div class="col-12 col-md-4">
                            <x-input-label-bs for="send_back_role_id" value="Send back to" />
                            <select id="send_back_role_id" name="send_back_role_id" class="form-select" required>
                                @foreach ($ap['sendBackTargets'] as $target)
                                    <option value="{{ $target['role']->id }}" @selected((int) old('send_back_role_id', $ap['sendBackTargets']->last()['role']->id) === $target['role']->id)>
                                        {{ $target['role']->name }} — {{ $target['user']->name }}
                                    </option>
                                @endforeach
                            </select>
                            <x-input-error-bs :messages="$errors->get('send_back_role_id')" />
                        </div>
                        <div class="col-12 col-md-2">
                            <x-input-label-bs for="send_back_hours" value="Time to fix" />
                            <select id="send_back_hours" name="send_back_hours" class="form-select" required>
                                @foreach ($ap['sendBackHours'] as $h)
                                    <option value="{{ $h }}" @selected((int) old('send_back_hours', 2) === $h)>{{ $h }} {{ $h === 1 ? 'hour' : 'hours' }}</option>
                                @endforeach
                            </select>
                            <x-input-error-bs :messages="$errors->get('send_back_hours')" />
                        </div>
                        <div class="col-12 col-md-4">
                            <x-input-label-bs for="send_back_remarks" value="What needs to be done" />
                            <textarea id="send_back_remarks" name="send_back_remarks" rows="2" maxlength="1000" class="form-control" required placeholder="e.g. Stock figures don't match the Details Sheet — please correct">{{ old('send_back_remarks') }}</textarea>
                            <x-input-error-bs :messages="$errors->get('send_back_remarks')" />
                        </div>
                        <div class="col-12 col-md-2 d-grid">
                            <span class="form-label d-none d-md-block">&nbsp;</span>
                            <button type="submit" class="btn btn-warning" onclick="return confirm('Send this lead back temporarily? You will not be able to edit it until it returns.')">Send Back</button>
                        </div>
                    </div>
                </form>
            @endunless
        </div>
    @endif
</div>
@endif
