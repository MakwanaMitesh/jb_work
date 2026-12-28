<?php

namespace Tests\Feature;

use App\Models\Lead;
use App\Models\LeadTransfer;
use App\Models\LoanProduct;
use App\Models\Role;
use App\Models\User;
use App\Services\LeadWorkflow;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Role form "Lead Tabs", the per-role employee picker, and the edge cases around them. The main
 * day-to-day flows are in EndToEndWorkflowScenariosTest.
 */
class LeadRoleTabAssignmentTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private LoanProduct $product;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed([PermissionSeeder::class, RoleSeeder::class]);

        $this->admin = User::factory()->create(['status' => 'active']);
        $this->admin->assignRole('Admin');

        $this->product = LoanProduct::firstOrCreate(['code' => 'BL'], ['name' => 'Business Loan', 'status' => 'active']);
    }

    private function role(string $name, array $tabs): Role
    {
        $this->actingAs($this->admin)->post(route('admin.roles.store'), ['name' => $name, 'lead_tabs' => $tabs])
            ->assertSessionHasNoErrors();

        return Role::findByName($name);
    }

    private function staff(Role $role, string $name = null): User
    {
        $user = User::factory()->create(['status' => 'active', 'name' => $name ?? fake()->name()]);
        $user->assignRole($role);

        return $user;
    }

    private function leadPayload(array $extra = []): array
    {
        return array_merge([
            // A different number per lead: one lead in progress per mobile number.
            'name' => 'Tab Lead', 'mobile_number' => '98' . str_pad((string) random_int(0, 99999999), 8, '0', STR_PAD_LEFT), 'loan_product_id' => $this->product->id, 'status' => 'new',
        ], $extra);
    }

    // ---------------------------------------------------------- role form

    public function test_role_form_saves_lead_tabs_and_grants_what_the_role_needs(): void
    {
        $this->actingAs($this->admin)->get(route('admin.roles.create'))->assertOk()
            ->assertSee('Lead Tabs')->assertSee('Details Sheet')->assertSee('Pre Sanction')->assertSee('Loan Details');

        $role = $this->role('Detail Entry', ['bank_loan', 'details_sheet']);

        $this->assertSame(['details_sheet', 'bank_loan'], $role->leadTabs());
        $this->assertTrue($role->hasPermissionTo('details_sheet.update'));
        $this->assertTrue($role->hasPermissionTo('bank_loan.view'));
        $this->assertTrue($role->hasPermissionTo('leads.edit'));
        $this->assertFalse($role->hasPermissionTo('cma.view'));

        // Editing changes the tabs.
        $this->actingAs($this->admin)->put(route('admin.roles.update', $role), [
            'name' => 'Detail Entry', 'lead_tabs' => ['details_sheet'],
        ])->assertSessionHasNoErrors();
        $this->assertSame(['details_sheet'], $role->fresh()->leadTabs());
    }

    public function test_role_form_saves_step_order_and_deadline_and_rejects_duplicate_steps(): void
    {
        $this->actingAs($this->admin)->get(route('admin.roles.create'))->assertSee('Step Order')->assertSee('Deadline (days)');

        $this->actingAs($this->admin)->post(route('admin.roles.store'), [
            'name' => 'Detail Entry', 'lead_tabs' => ['details_sheet'], 'lead_step' => 1, 'sla_days' => 2,
        ])->assertSessionHasNoErrors();
        $this->assertSame(1, Role::findByName('Detail Entry')->lead_step);
        $this->assertSame(2, Role::findByName('Detail Entry')->sla_days);

        $this->actingAs($this->admin)->post(route('admin.roles.store'), [
            'name' => 'Bank Processing', 'lead_tabs' => ['business_details'], 'lead_step' => 1,
        ])->assertSessionHasErrors('lead_step');

        // No step given: goes after the others.
        $this->actingAs($this->admin)->post(route('admin.roles.store'), [
            'name' => 'Bank Processing', 'lead_tabs' => ['business_details'],
        ])->assertSessionHasNoErrors();
        $this->assertSame(2, Role::findByName('Bank Processing')->lead_step);

        $this->assertSame(['Detail Entry', 'Bank Processing'], app(LeadWorkflow::class)->tabRoles()->pluck('name')->all());
    }

    public function test_a_tab_can_belong_to_only_one_role(): void
    {
        $this->role('Detail Entry', ['details_sheet', 'bank_loan']);

        $this->actingAs($this->admin)->post(route('admin.roles.store'), ['name' => 'Other', 'lead_tabs' => ['bank_loan', 'cma']])
            ->assertSessionHasErrors('lead_tabs');

        // And the form shows it as taken.
        $this->actingAs($this->admin)->get(route('admin.roles.create'))->assertSee('(Detail Entry)');
    }

    // --------------------------------------------------- create / picker

    public function test_create_page_shows_only_own_tabs_and_preselects_the_creator(): void
    {
        $detail = $this->role('Detail Entry', ['details_sheet', 'bank_loan']);
        $bank = $this->role('Bank Processing', ['business_details']);
        $detail->givePermissionTo('leads.create');
        $creator = $this->staff($detail, 'Mitesh Detail');
        $this->staff($bank, 'Harsh Bank');

        $page = $this->actingAs($creator)->get(route('admin.leads.create'))->assertOk()
            ->assertSee('id="kyc-tab"', false)
            ->assertDontSee('id="business-tab"', false)
            ->assertSee('Assign Employees')
            ->assertSee('Harsh Bank');

        $this->assertMatchesRegularExpression(
            '/<option value="' . $creator->id . '"\s+selected/',
            $page->getContent(),
            'The creator should be preselected for their own role'
        );
    }

    public function test_a_role_with_no_active_employee_is_left_for_the_admin_to_fill_later(): void
    {
        $detail = $this->role('Detail Entry', ['details_sheet']);
        $reports = $this->role('Report Generation', ['cma']);
        $creator = $this->staff($detail);

        $this->actingAs($this->admin)->post(route('admin.leads.store'), $this->leadPayload([
            'role_assignments' => [$detail->id => $creator->id],
        ]))->assertSessionHasNoErrors();

        $lead = Lead::firstOrFail();
        $this->assertSame(1, $lead->roleAssignments()->count());

        $this->actingAs($this->admin)->get(route('admin.leads.show', $lead))->assertSee('Not assigned');

        // Later, someone joins the role and the Admin assigns them.
        $newcomer = $this->staff($reports);
        $this->actingAs($this->admin)->post(route('admin.leads.roles.assign', [$lead, $reports]), ['user_id' => $newcomer->id])
            ->assertSessionHas('success');
        $this->assertDatabaseHas('lead_transfers', ['lead_id' => $lead->id, 'action' => 'assigned', 'to_user_id' => $newcomer->id]);
        // Report Generation comes after Detail Entry, so the newcomer waits until the lead reaches them.
        $this->actingAs($newcomer)->get(route('admin.leads.edit', $lead))->assertForbidden();
        $this->actingAs($creator)->get(route('admin.leads.edit', $lead))->assertOk();
    }

    // ------------------------------------------------------------ access

    public function test_super_admin_sees_every_tab_and_tab_users_only_their_own(): void
    {
        $detail = $this->role('Detail Entry', ['details_sheet', 'bank_loan']);
        $user = $this->staff($detail);
        $this->actingAs($this->admin)->post(route('admin.leads.store'), $this->leadPayload([
            'role_assignments' => [$detail->id => $user->id],
        ]));
        $lead = Lead::firstOrFail();

        $workflow = app(LeadWorkflow::class);
        $this->assertSame(count(\App\Support\LeadTabs::keys()), count(array_filter($workflow->tabAccess($this->admin, $lead))));
        $this->assertSame(['details_sheet', 'bank_loan'], array_keys(array_filter($workflow->tabAccess($user, $lead))));
    }

    public function test_a_deactivated_role_loses_access_to_its_leads(): void
    {
        $detail = $this->role('Detail Entry', ['details_sheet']);
        $user = $this->staff($detail);
        $this->actingAs($this->admin)->post(route('admin.leads.store'), $this->leadPayload([
            'role_assignments' => [$detail->id => $user->id],
        ]));
        $lead = Lead::firstOrFail();

        $this->actingAs($user)->get(route('admin.leads.edit', $lead))->assertOk();
        $detail->update(['is_active' => false]);
        $this->actingAs($user->fresh())->get(route('admin.leads.edit', $lead))->assertForbidden();
    }

    public function test_dashboard_lists_leads_the_user_is_assigned_on_for_a_role(): void
    {
        $detail = $this->role('Detail Entry', ['details_sheet']);
        $detail->givePermissionTo('dashboard.view');
        $user = $this->staff($detail);
        $this->actingAs($this->admin)->post(route('admin.leads.store'), $this->leadPayload([
            'name' => 'Dashboard Team Lead', 'role_assignments' => [$detail->id => $user->id],
        ]));

        $this->actingAs($user)->get(route('dashboard'))->assertOk()->assertSee('Dashboard Team Lead');
    }

    public function test_listing_shows_the_team_and_filters_by_role_and_employee(): void
    {
        $detail = $this->role('Detail Entry', ['details_sheet']);
        $mitesh = $this->staff($detail, 'Mitesh Detail');
        $priya = $this->staff($detail, 'Priya Detail');

        foreach (['Lead M' => $mitesh, 'Lead P' => $priya] as $name => $who) {
            $this->actingAs($this->admin)->post(route('admin.leads.store'), $this->leadPayload([
                'name' => $name, 'role_assignments' => [$detail->id => $who->id],
            ]));
        }

        $this->actingAs($this->admin)->get(route('admin.leads.index', ['team_user_id' => $priya->id]))
            ->assertOk()->assertSee('Lead P')->assertDontSee('Lead M')->assertSee('Assigned Team')->assertSee('Priya Detail');
        $this->actingAs($this->admin)->get(route('admin.leads.index', ['role_id' => $detail->id]))
            ->assertSee('Lead P')->assertSee('Lead M');
    }

    public function test_assignment_history_cannot_be_changed_or_deleted(): void
    {
        $detail = $this->role('Detail Entry', ['details_sheet']);
        $user = $this->staff($detail);
        $this->actingAs($this->admin)->post(route('admin.leads.store'), $this->leadPayload([
            'role_assignments' => [$detail->id => $user->id],
        ]));
        $record = LeadTransfer::firstOrFail();

        $this->expectException(\LogicException::class);
        $record->update(['remarks' => 'tampered']);
    }

    public function test_without_any_role_tabs_existing_behaviour_is_unchanged(): void
    {
        $employee = User::factory()->create(['status' => 'active']);
        $employee->assignRole('Employee');
        $employee->givePermissionTo(['leads.view', 'leads.edit', 'details_sheet.view', 'details_sheet.update', 'cma.view']);

        $lead = Lead::create(['name' => 'Legacy', 'mobile_number' => '9800000000', 'loan_product_id' => $this->product->id, 'status' => 'new']);

        $access = app(LeadWorkflow::class)->tabAccess($employee, $lead);
        $this->assertSame('edit', $access['details_sheet']);
        $this->assertSame('edit', $access['cma']);
        $this->assertNull($access['dpr']);
        $this->actingAs($employee)->get(route('admin.leads.edit', $lead))->assertOk()->assertDontSee('Role Assignments');

        // And a lead can be created with no picker at all.
        $this->actingAs($this->admin)->post(route('admin.leads.store'), $this->leadPayload(['name' => 'No Team']))
            ->assertSessionHasNoErrors();
        $this->assertDatabaseHas('leads', ['name' => 'No Team']);
    }
}
