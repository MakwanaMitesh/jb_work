<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Concerns\HasPaginationPerPage;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\StoreRoleRequest;
use App\Http\Requests\Admin\UpdateRoleRequest;
use App\Models\Permission;
use App\Models\Role;
use Illuminate\Http\RedirectResponse;
use Illuminate\View\View;

class RoleController extends Controller
{
    use HasPaginationPerPage;

    /**
     * List roles with permission/user counts — search by name, filter by status.
     */
    public function index(): View
    {
        $this->authorize('viewAny', Role::class);

        $roles = Role::withCount(['permissions', 'users'])
            ->orderBy('created_at', 'desc')
            ->orderBy('id', 'desc')
            ->get();

        return view('admin.roles.index', compact('roles'));
    }

    /**
     * Show the role creation form.
     */
    public function create(): View
    {
        $this->authorize('create', Role::class);

        $permissionsByModule = Permission::orderBy('module')->orderBy('name')->get()->groupBy('module');

        $takenTabs = $this->takenTabs(null);

        return view('admin.roles.create', compact('permissionsByModule', 'takenTabs'));
    }

    public function store(StoreRoleRequest $request): RedirectResponse
    {
        $role = Role::create([
            'name' => $request->validated('name'),
            'guard_name' => 'web',
            'description' => $request->validated('description'),
            'is_active' => true,
            'sla_days' => $request->validated('sla_days'),
            'lead_tabs' => $this->leadTabs($request),
            'lead_step' => $this->leadStep($request, null),
            'allow_send_back' => $request->boolean('allow_send_back') && $this->leadTabs($request) !== null,
        ]);

        $role->syncPermissions($this->permissionIds($request));
        $this->grantLeadTabPermissions($role);

        return redirect()->route('admin.roles.index')->with('success', "Role \"{$role->name}\" created successfully.");
    }

    /**
     * Show the role edit form (details + permission assignment together).
     */
    public function edit(Role $role): View
    {
        $this->authorize('update', $role);

        $permissionsByModule = Permission::orderBy('module')->orderBy('name')->get()->groupBy('module');
        $rolePermissionIds = $role->permissions->pluck('id')->all();

        $takenTabs = $this->takenTabs($role);

        return view('admin.roles.edit', compact('role', 'permissionsByModule', 'rolePermissionIds', 'takenTabs'));
    }

    public function update(UpdateRoleRequest $request, Role $role): RedirectResponse
    {
        // Protected roles (Admin) keep their name regardless of payload —
        // renaming it could break role-based checks elsewhere in the system.
        $role->update([
            'name' => $role->isProtected() ? $role->name : $request->validated('name'),
            'description' => $request->validated('description'),
            'sla_days' => $request->validated('sla_days'),
            'lead_tabs' => $role->isProtected() ? null : $this->leadTabs($request),
            'lead_step' => $role->isProtected() ? null : $this->leadStep($request, $role),
            'allow_send_back' => ! $role->isProtected() && $request->boolean('allow_send_back') && $this->leadTabs($request) !== null,
        ]);

        $role->syncPermissions($this->permissionIds($request));
        $this->grantLeadTabPermissions($role);

        return redirect()->route('admin.roles.index')->with('success', "Role \"{$role->name}\" updated successfully.");
    }

    /**
     * Toggle a role's active status. Protected roles (Admin) cannot be deactivated.
     */
    public function toggleStatus(Role $role): RedirectResponse
    {
        $this->authorize('toggleStatus', $role);

        $role->update(['is_active' => ! $role->is_active]);

        $status = $role->is_active ? 'activated' : 'deactivated';

        return redirect()->route('admin.roles.index')->with('success', "Role \"{$role->name}\" {$status}.");
    }

    /**
     * Permission IDs submitted from the form arrive as strings; Spatie's
     * syncPermissions() only resolves plain integers by ID (numeric strings
     * are treated as permission names), so cast them explicitly.
     *
     * @return array<int, int>
     */
    private function permissionIds(StoreRoleRequest|UpdateRoleRequest $request): array
    {
        return array_map('intval', $request->validated('permissions', []));
    }

    /**
     * @return array<int, string>|null
     */
    private function leadTabs(StoreRoleRequest|UpdateRoleRequest $request): ?array
    {
        $tabs = \App\Support\LeadTabs::sorted($request->validated('lead_tabs') ?? []);

        return $tabs ?: null;
    }

    /**
     * The role's place in the lead workflow: as entered, or — for a role with tabs but no number —
     * after every other role. Roles without tabs take no part in the workflow, so get none.
     */
    private function leadStep(StoreRoleRequest|UpdateRoleRequest $request, ?Role $role): ?int
    {
        if (! $this->leadTabs($request)) {
            return null;
        }
        if ($step = $request->validated('lead_step')) {
            return (int) $step;
        }
        if ($role?->lead_step) {
            return $role->lead_step;
        }

        return (int) Role::whereNotNull('lead_tabs')->when($role, fn ($q) => $q->whereKeyNot($role->id))->max('lead_step') + 1;
    }

    /**
     * A role with lead tabs gets what its users need to work them — opening and saving leads, and
     * every action of its tabs — on top of the permissions ticked on the form. Applied after
     * syncPermissions(), so unticking a permission can't leave the role unable to fill its own tabs.
     */
    private function grantLeadTabPermissions(Role $role): void
    {
        $tabs = $role->leadTabs();
        if ($tabs === []) {
            return;
        }

        $names = ['leads.view', 'leads.edit'];
        foreach ($tabs as $tab) {
            $names = array_merge($names, \App\Support\LeadTabs::permissionsFor($tab, true));
        }

        $role->givePermissionTo(Permission::whereIn('name', array_unique($names))->where('guard_name', 'web')->get());
    }

    /**
     * Lead tabs other roles already have, keyed to that role's name (they can't be ticked again).
     *
     * @return array<string, string>
     */
    private function takenTabs(?Role $except): array
    {
        $taken = [];
        $others = Role::whereNotNull('lead_tabs')->when($except, fn ($q) => $q->whereKeyNot($except->id))->get(['id', 'name', 'lead_tabs']);
        foreach ($others as $other) {
            foreach ($other->leadTabs() as $tab) {
                $taken[$tab] = $other->name;
            }
        }

        return $taken;
    }
}
