<?php

namespace Tests\Feature;

use App\Models\Lead;
use App\Models\LoanProduct;
use App\Models\Role;
use App\Models\User;
use App\Support\LeadTabs;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The Lead tab layout: new name-only tabs, DPR's sub-tabs (Bank / Business / Loan Details) and
 * Sanction's sub-tab (Sanction PDC), and their roles & permissions.
 */
class LeadTabGroupsTest extends TestCase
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

    public function test_tabs_follow_the_requested_order_and_grouping(): void
    {
        $this->assertSame([
            'details_sheet', 'bank_loan', 'application_form', 'or', 'sbi_stock_statement', 'documents', 'cma',
            'dpr', 'bank_details', 'business_details', 'loan_details',
            'file_submit', 'bank_visit', 'visit_query', 'sanction', 'sanction_pdc',
            'disbursement', 'post_inspection', 'subsidy_claim',
        ], LeadTabs::keys());

        $this->assertSame(['dpr', 'bank_details', 'business_details', 'loan_details'], LeadTabs::childrenOf('dpr'));
        $this->assertSame(['sanction', 'sanction_pdc'], LeadTabs::childrenOf('sanction'));

        $top = array_map(fn ($i) => $i['key'], LeadTabs::topLevel());
        $this->assertSame([
            'details_sheet', 'bank_loan', 'application_form', 'or', 'sbi_stock_statement', 'documents', 'cma',
            'dpr', 'file_submit', 'bank_visit', 'visit_query', 'sanction', 'disbursement', 'post_inspection', 'subsidy_claim',
        ], $top);
    }

    public function test_every_tab_has_view_and_update_permissions_and_admin_holds_them(): void
    {
        foreach (LeadTabs::PLACEHOLDERS as $key) {
            foreach (['view', 'update'] as $action) {
                $this->assertTrue($this->admin->can("{$key}.{$action}"), "Admin should have {$key}.{$action}");
            }
        }
    }

    public function test_admin_form_shows_groups_sub_tabs_and_placeholder_panels(): void
    {
        $page = $this->actingAs($this->admin)->get(route('admin.leads.create'))->assertOk();

        $page->assertSee('id="dpr-group-tab"', false)
            ->assertSee('id="sanction-group-tab"', false)
            ->assertSee('data-subtabs="dpr"', false)
            ->assertSee('data-subtabs="sanction"', false)
            ->assertSee('DPR Report')
            ->assertSee('Sanction PDC')
            // Bank / Business / Loan Details keep their ids (Pendency links #bank-tab etc.), now as sub-tabs.
            ->assertSee('id="bank-tab" data-group="dpr"', false)
            ->assertSee('id="sanction-pdc-tab" data-group="sanction"', false);

        foreach (['file-submit', 'bank-visit', 'visit-query', 'sanction', 'sanction-pdc', 'disbursement', 'post-inspection', 'subsidy-claim'] as $dom) {
            $page->assertSee('id="' . $dom . '-panel"', false);
        }
        foreach (['File Submit', 'Bank Visit', 'Visit Query', 'Disbursement', 'Post Inspection', 'Subsidy Claim'] as $label) {
            $page->assertSee($label);
        }
    }

    public function test_a_role_given_only_a_sub_tab_sees_just_that_sub_tab_under_its_group(): void
    {
        $this->actingAs($this->admin)->post(route('admin.roles.store'), ['name' => 'PDC Desk', 'lead_tabs' => ['sanction_pdc']])
            ->assertSessionHasNoErrors();
        $role = Role::findByName('PDC Desk');
        $role->givePermissionTo('leads.create');
        $user = User::factory()->create(['status' => 'active']);
        $user->assignRole($role);

        // Granting the tab gives the role what it needs to work it.
        $this->assertTrue($user->fresh()->can('sanction_pdc.view'));
        $this->assertTrue($user->fresh()->can('sanction_pdc.update'));
        $this->assertFalse($user->fresh()->can('sanction.view'));

        $page = $this->actingAs($user)->get(route('admin.leads.create'))->assertOk();
        $page->assertSee('id="sanction-group-tab"', false)
            ->assertSee('id="sanction-pdc-tab"', false)
            ->assertDontSee('id="sanction-tab"', false)
            ->assertDontSee('id="dpr-group-tab"', false)
            ->assertDontSee('id="kyc-tab"', false);
    }

    public function test_role_form_lists_tabs_grouped_with_new_badges(): void
    {
        $this->actingAs($this->admin)->get(route('admin.roles.create'))
            ->assertOk()
            ->assertSee('jb-tab-group-box', false)
            ->assertSee('value="sanction_pdc"', false)
            ->assertSee('value="subsidy_claim"', false)
            ->assertSee('DPR Report');
    }

    public function test_sub_tabs_can_belong_to_different_roles(): void
    {
        $this->actingAs($this->admin)->post(route('admin.roles.store'), ['name' => 'DPR Team', 'lead_tabs' => ['dpr']])
            ->assertSessionHasNoErrors();
        $this->actingAs($this->admin)->post(route('admin.roles.store'), ['name' => 'Bank Team', 'lead_tabs' => ['bank_details', 'loan_details']])
            ->assertSessionHasNoErrors();

        $this->assertSame(['dpr'], Role::findByName('DPR Team')->leadTabs());
        $this->assertSame(['bank_details', 'loan_details'], Role::findByName('Bank Team')->leadTabs());
    }
}
