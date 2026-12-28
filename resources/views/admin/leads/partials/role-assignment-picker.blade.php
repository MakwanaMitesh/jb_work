{{--
    "Assign Employees" — one employee per role that has lead tabs, chosen when a lead is created or a
    Rough Lead is converted. Expects $assignmentPanel (LeadWorkflow::assignmentPanel()). Submits
    role_assignments[role_id] = user_id; LeadWorkflow::validateSelection() re-checks it all.
--}}
@if ($assignmentPanel['configured'])
<div class="jb-card mb-4" style="overflow:hidden" id="role-assignment-picker">
    <div class="jb-card-header">
        <h3 class="jb-section-title m-0">Assign Employees</h3>
        <p class="jb-muted m-0 mt-1" style="font-size:var(--text-xs)">
            Choose who works each role. The lead goes to the roles one after another in step order — each role's deadline starts when the lead reaches it, and each employee sees only their own role's tabs.
        </p>
    </div>
    <div class="table-responsive">
        <table class="jb-table">
            <thead>
                <tr>
                    <th style="width:4.5rem">Step</th>
                    <th>Role</th>
                    <th>Tabs</th>
                    <th style="min-width:15rem">Employee</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($assignmentPanel['rows'] as $row)
                    @php
                        $roleId = $row['role']->id;
                        $chosen = (int) old("role_assignments.{$roleId}", $assignmentPanel['defaults'][$roleId] ?? 0);
                    @endphp
                    @php
                        // Tabs in form order; a group's sub-tabs (DPR → Bank / Business / Loan Details) shown together.
                        $LT = \App\Support\LeadTabs::class;
                        $roleTabs = $row['role']->leadTabs();
                        $tabItems = [];
                        foreach ($LT::topLevel() as $item) {
                            if ($item['type'] === 'tab') {
                                if (in_array($item['key'], $roleTabs, true)) $tabItems[] = ['label' => $LT::label($item['key'])];
                            } else {
                                $subs = array_values(array_intersect($LT::childrenOf($item['key']), $roleTabs));
                                if ($subs) $tabItems[] = ['label' => $LT::groupLabel($item['key']), 'subs' => array_map(fn ($k) => $LT::subLabel($k), $subs)];
                            }
                        }
                    @endphp
                    <tr>
                        <td><span class="jb-badge jb-badge-slate">{{ $row['step'] }}</span></td>
                        <td>
                            <div class="jb-cell-strong">{{ $row['role']->name }}</div>
                            <div class="jb-muted" style="font-size:var(--text-xs)">
                                {{ $row['role']->sla_days ? $row['role']->sla_days . ' ' . Str::plural('day', $row['role']->sla_days) . ' deadline' : 'No deadline' }}
                                @if ($row['role']->allow_send_back) · can send back @endif
                            </div>
                        </td>
                        <td style="white-space:normal">
                            <div class="d-flex flex-wrap align-items-center gap-1">
                                @foreach ($tabItems as $tabItem)
                                    @if (isset($tabItem['subs']))
                                        <span class="jb-tab-chip-group">
                                            <span class="jb-tab-chip-group-name">{{ $tabItem['label'] }}</span>
                                            @foreach ($tabItem['subs'] as $subLabel)
                                                <span class="jb-badge jb-badge-sm jb-badge-indigo">{{ $subLabel }}</span>
                                            @endforeach
                                        </span>
                                    @else
                                        <span class="jb-badge jb-badge-sm jb-badge-indigo">{{ $tabItem['label'] }}</span>
                                    @endif
                                @endforeach
                            </div>
                        </td>
                        <td>
                            @if ($row['users']->isEmpty())
                                <span style="font-size:var(--text-xs);color:var(--rose-600)">No active employee in this role — an Admin can assign one later.</span>
                            @else
                                <select name="role_assignments[{{ $roleId }}]" id="role_assignment_{{ $roleId }}" class="form-select form-select-sm jb-input" required>
                                    <option value="">Select Employee</option>
                                    @foreach ($row['users'] as $employee)
                                        <option value="{{ $employee->id }}" @selected($chosen === $employee->id)>{{ $employee->name }}</option>
                                    @endforeach
                                </select>
                                <x-input-error-bs :messages="$errors->get('role_assignments.' . $roleId)" />
                            @endif
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>
</div>
@endif
