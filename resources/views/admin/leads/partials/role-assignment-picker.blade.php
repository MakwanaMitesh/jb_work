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
            Choose who works each section. They all start on the lead at once, and each one sees only their own role's tabs.
        </p>
    </div>
    <div class="table-responsive">
        <table class="jb-table">
            <thead>
                <tr>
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
                    <tr>
                        <td class="jb-cell-strong">{{ $row['role']->name }}</td>
                        <td style="white-space:normal">
                            <div class="d-flex flex-wrap gap-1">
                                @foreach ($row['tabs'] as $tabLabel)
                                    <span class="jb-badge jb-badge-sm jb-badge-indigo">{{ $tabLabel }}</span>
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
