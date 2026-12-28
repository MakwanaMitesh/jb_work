<?php

namespace Tests\Feature;

use App\Models\Lead;
use App\Models\LoanProduct;
use App\Models\Role;
use App\Models\User;
use App\Services\LeadWorkflow;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The lead form's bottom buttons for the employee working the current role: "Save & Next" on each
 * of their tabs but the last, "Save & Transfer to Next Role" on the last one — and the Role
 * Assignments section showing an employee only their own role.
 */
class LeadStepActionsTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private User $mitesh;
    private User $harsh;
    private Role $detailEntry;
    private Role $bankProcessing;
    private LoanProduct $product;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([PermissionSeeder::class, RoleSeeder::class]);

        $this->admin = User::factory()->create(['status' => 'active']);
        $this->admin->assignRole('Admin');
        $this->product = LoanProduct::firstOrCreate(['code' => 'BL'], ['name' => 'Business Loan', 'status' => 'active']);

        $this->detailEntry = $this->createRole('Detail Entry', 1, 2, ['details_sheet', 'bank_loan', 'application_form', 'documents', 'or']);
        $this->bankProcessing = $this->createRole('Bank Processing', 2, 1, ['sbi_stock_statement', 'cma', 'dpr', 'bank_details', 'business_details', 'loan_details']);

        $this->mitesh = User::factory()->create(['name' => 'Mitesh Detail', 'status' => 'active']);
        $this->mitesh->assignRole($this->detailEntry);
        $this->harsh = User::factory()->create(['name' => 'Harsh Bank', 'status' => 'active']);
        $this->harsh->assignRole($this->bankProcessing);

        $this->partialMock(LeadWorkflow::class, fn ($mock) => $mock->shouldReceive('incompleteTabs')->andReturn([]));
    }

    private function createRole(string $name, int $step, int $days, array $tabs): Role
    {
        $this->actingAs($this->admin)->post(route('admin.roles.store'), [
            'name' => $name, 'lead_step' => $step, 'sla_days' => $days, 'lead_tabs' => $tabs,
        ])->assertSessionHasNoErrors();

        return Role::findByName($name);
    }

    private function leadFields(array $extra = []): array
    {
        return array_merge([
            'name' => 'Shree Textiles', 'mobile_number' => '+919825000001', 'loan_product_id' => $this->product->id, 'status' => 'new',
            'role_assignments' => [$this->detailEntry->id => $this->mitesh->id, $this->bankProcessing->id => $this->harsh->id],
        ], $extra);
    }

    private function leadWithRole1(): Lead
    {
        $this->actingAs($this->admin)->post(route('admin.leads.store'), $this->leadFields())->assertSessionHasNoErrors();

        return Lead::firstOrFail();
    }

    public function test_role_1_steps_through_its_own_tabs_in_order(): void
    {
        $lead = $this->leadWithRole1();

        $steps = app(LeadWorkflow::class)->stepTabs($this->mitesh, $lead);
        $this->assertSame($this->detailEntry->id, $steps['role']->id);
        $this->assertSame(
            ['Details Sheet', 'Pre Sanction', 'Application Form', 'Opinion Report', 'Documents'],
            array_column($steps['tabs'], 'label'),
            'same order as the tab bar; Documents is the last one, where Transfer appears'
        );

        $this->actingAs($this->mitesh)->get(route('admin.leads.edit', $lead))
            ->assertOk()
            ->assertSee('data-step-bar', false)
            ->assertSee('Save &amp; Next', false)
            ->assertSee('Save & Transfer to Next Role')
            ->assertDontSee('Save changes');

        // Not the holder: no step bar.
        $this->assertNull(app(LeadWorkflow::class)->stepTabs($this->harsh, $lead));

        // A Super Admin: Save & Next through every tab, keeping Save changes and the section's Submit.
        $adminSteps = app(LeadWorkflow::class)->stepTabs($this->admin, $lead);
        $this->assertTrue($adminSteps['admin']);
        $this->assertSame(count(\App\Support\LeadTabs::keys()), count($adminSteps['tabs']));
        $this->assertSame('Subsidy Claim', end($adminSteps['tabs'])['label']);
        $this->actingAs($this->admin)->get(route('admin.leads.edit', $lead))
            ->assertOk()
            ->assertSee('data-step-bar', false)
            ->assertSee('Save changes')
            ->assertSee('Submit &amp; Transfer to Next Role', false)
            ->assertDontSee('Save &amp; Transfer to Next Role', false);
    }

    public function test_save_and_next_saves_and_reopens_the_next_tab(): void
    {
        $lead = $this->leadWithRole1();

        $this->actingAs($this->mitesh)->put(route('admin.leads.update', $lead), $this->leadFields([
            'name' => 'Shree Textiles Pvt Ltd', 'workflow_action' => 'draft', 'next_tab' => 'bank-loan-tab',
        ]))->assertRedirect(route('admin.leads.edit', $lead) . '#bank-loan-tab');

        $this->assertSame('Shree Textiles Pvt Ltd', $lead->fresh()->name);
        $this->assertSame($this->detailEntry->id, $lead->fresh()->current_role_id, 'Save & Next does not transfer');

        // Anything that isn't a tab id is ignored.
        $this->actingAs($this->mitesh)->put(route('admin.leads.update', $lead), $this->leadFields([
            'workflow_action' => 'draft', 'next_tab' => '"><script>',
        ]))->assertRedirect(route('admin.leads.edit', $lead));
    }

    public function test_save_and_transfer_on_the_last_tab_moves_the_lead_to_role_2(): void
    {
        $lead = $this->leadWithRole1();

        $this->actingAs($this->mitesh)->put(route('admin.leads.update', $lead), $this->leadFields([
            'workflow_action' => 'submit', 'submit_role_id' => $this->detailEntry->id, 'submit_remarks' => 'All documents uploaded',
        ]))->assertSessionHasNoErrors();

        $this->assertSame($this->bankProcessing->id, $lead->fresh()->current_role_id);
    }

    public function test_role_1_can_create_and_transfer_in_one_go(): void
    {
        $this->detailEntry->givePermissionTo('leads.create');
        app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();
        $this->actingAs($this->mitesh)->get(route('admin.leads.create'))
            ->assertOk()
            ->assertSee('data-step-bar', false)
            ->assertSee('Create & Transfer to Next Role');

        $this->actingAs($this->mitesh)->post(route('admin.leads.store'), $this->leadFields([
            'workflow_action' => 'submit', 'submit_role_id' => $this->detailEntry->id,
        ]))->assertSessionHasNoErrors();

        $this->assertSame($this->bankProcessing->id, Lead::firstOrFail()->current_role_id);
    }

    public function test_role_1_save_and_next_on_create_opens_the_new_lead_on_the_next_tab(): void
    {
        $this->detailEntry->givePermissionTo('leads.create');
        app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();
        $response = $this->actingAs($this->mitesh)->post(route('admin.leads.store'), $this->leadFields([
            'workflow_action' => 'draft', 'next_tab' => 'bank-loan-tab',
        ]));

        $lead = Lead::firstOrFail();
        $response->assertRedirect(route('admin.leads.edit', $lead) . '#bank-loan-tab');
        $this->assertSame($this->detailEntry->id, $lead->current_role_id);
    }

    public function test_only_admin_sees_role_assignments_and_can_move_the_lead_to_another_employee_of_the_same_role(): void
    {
        $lead = $this->leadWithRole1();
        $other = User::factory()->create(['name' => 'Asha Detail', 'status' => 'active']);
        $other->assignRole($this->detailEntry);

        // The employee: no Role Assignments section, no Submit on the lead page.
        $this->actingAs($this->mitesh)->get(route('admin.leads.show', $lead))
            ->assertOk()
            ->assertDontSee('Role Assignments')
            ->assertDontSee('Submit &amp; Transfer to Next Role', false);
        $this->actingAs($this->mitesh)->get(route('admin.leads.edit', $lead))
            ->assertOk()
            ->assertDontSee('Role Assignments');

        // The admin: every role, Submit, and "Change Employee".
        $this->actingAs($this->admin)->get(route('admin.leads.show', $lead))
            ->assertOk()
            ->assertSee('Role Assignments')
            ->assertSee('Details Sheet ·', false)
            ->assertSee('Stock Statement ·', false)
            ->assertSee('Change Employee')
            ->assertSee('Submit &amp; Transfer to Next Role', false);

        // Role 1: Mitesh → Asha, while the lead is with Role 1.
        $this->actingAs($this->admin)->post(route('admin.leads.roles.assign', [$lead, $this->detailEntry]), ['user_id' => $other->id])
            ->assertSessionHas('success');

        $workflow = app(LeadWorkflow::class);
        $lead->refresh();
        $this->assertSame($this->detailEntry->id, $lead->current_role_id, 'still with Role 1');
        $this->assertTrue($workflow->isCurrentHolder($other, $lead));
        $this->assertFalse($workflow->canAccessLead($this->mitesh, $lead), 'Mitesh no longer has it');
        $this->actingAs($other)->get(route('admin.leads.edit', $lead))->assertOk()->assertSee('data-step-bar', false);

        // Employees can't reassign.
        $this->actingAs($other)->post(route('admin.leads.roles.assign', [$lead, $this->detailEntry]), ['user_id' => $this->mitesh->id])
            ->assertForbidden();
    }

    public function test_role_2_steps_through_its_tabs_and_submits_from_loan_details(): void
    {
        $lead = $this->leadWithRole1();
        $this->actingAs($this->mitesh)->post(route('admin.leads.submit-role', $lead), ['submit_role_id' => $this->detailEntry->id])->assertSessionHasNoErrors();

        $steps = app(LeadWorkflow::class)->stepTabs($this->harsh, $lead->fresh());
        $this->assertSame(
            ['Stock Statement', 'CMA', 'DPR', 'Bank Details', 'Business Details', 'Loan Details'],
            array_column($steps['tabs'], 'label')
        );
        $this->actingAs($this->harsh)->get(route('admin.leads.edit', $lead))
            ->assertOk()
            ->assertSee('data-step-bar', false)
            ->assertSee('Save &amp; Complete', false); // the last role in this test's setup
    }

    public function test_admin_creates_queries_from_the_visit_query_tab_without_saving_the_lead(): void
    {
        $lead = $this->leadWithRole1();

        $this->actingAs($this->admin)->get(route('admin.leads.edit', $lead))
            ->assertOk()
            ->assertSee('Create Query')
            ->assertDontSee('Save queries');

        $this->actingAs($this->admin)->post(route('admin.queries.store', $lead), [
            'return_to' => 'lead',
            'name' => 'Changed name is ignored',
            'queries' => [['module' => 'documents', 'description' => 'PAN copy blurred', 'status' => 'open']],
        ])->assertRedirect(route('admin.leads.edit', $lead) . '#visit-query-tab');

        $this->assertSame(1, $lead->queries()->count());
        $this->assertSame('Shree Textiles', $lead->fresh()->name, 'Create Query does not save the lead');
    }
}
