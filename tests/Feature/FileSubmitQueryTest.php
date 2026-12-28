<?php

namespace Tests\Feature;

use App\Models\Lead;
use App\Models\LeadQuery;
use App\Models\LoanProduct;
use App\Models\Role;
use App\Models\User;
use App\Services\LeadQueryService;
use App\Services\LeadWorkflow;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * File Submit raises queries exactly like Visit Query: Role 3 adds them (several at once), the role
 * owning the module fixes them, and all of them show in the sidebar's Query module. Each tab lists,
 * and is coloured by, only the queries raised from it.
 */
class FileSubmitQueryTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private User $mitesh;
    private User $harsh;
    private User $riya;
    private User $outsider;
    private Role $detailEntry;
    private Role $bankProcessing;
    private Role $reportGeneration;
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
        $this->reportGeneration = $this->createRole('Report Generation', 3, 10, [
            'file_submit', 'bank_visit', 'visit_query', 'sanction', 'sanction_pdc', 'disbursement', 'post_inspection', 'subsidy_claim',
        ]);

        $this->mitesh = $this->staff('Mitesh Detail', $this->detailEntry);
        $this->harsh = $this->staff('Harsh Bank', $this->bankProcessing);
        $this->riya = $this->staff('Riya Report', $this->reportGeneration);
        $this->outsider = $this->staff('Other Detail', $this->detailEntry);

        $this->partialMock(LeadWorkflow::class, fn ($mock) => $mock->shouldReceive('incompleteTabs')->andReturn([]));
    }

    private function createRole(string $name, int $step, int $days, array $tabs): Role
    {
        $this->actingAs($this->admin)->post(route('admin.roles.store'), [
            'name' => $name, 'lead_step' => $step, 'sla_days' => $days, 'lead_tabs' => $tabs,
        ])->assertSessionHasNoErrors();

        return Role::findByName($name);
    }

    private function staff(string $name, Role $role): User
    {
        $user = User::factory()->create(['name' => $name, 'status' => 'active']);
        $user->assignRole($role);

        return $user;
    }

    /** A lead that has passed Role 1 and Role 2 and is now with Role 3. */
    private function leadWithRole3(string $name = 'Shree Textiles', string $mobile = '+919825000001'): Lead
    {
        $this->actingAs($this->admin)->post(route('admin.leads.store'), [
            'name' => $name, 'mobile_number' => $mobile, 'loan_product_id' => $this->product->id, 'status' => 'new',
            'role_assignments' => [
                $this->detailEntry->id => $this->mitesh->id,
                $this->bankProcessing->id => $this->harsh->id,
                $this->reportGeneration->id => $this->riya->id,
            ],
        ])->assertSessionHasNoErrors();
        $lead = Lead::where('name', $name)->firstOrFail();

        $this->actingAs($this->mitesh)->post(route('admin.leads.submit-role', $lead), ['submit_role_id' => $this->detailEntry->id])->assertSessionHasNoErrors();
        $this->actingAs($this->harsh)->post(route('admin.leads.submit-role', $lead), ['submit_role_id' => $this->bankProcessing->id])->assertSessionHasNoErrors();

        $lead->refresh();
        $this->assertSame($this->reportGeneration->id, $lead->current_role_id);

        return $lead;
    }

    private function raise(Lead $lead, User $as, array $rows)
    {
        return $this->actingAs($as)->post(route('admin.queries.store', $lead), ['queries' => $rows]);
    }

    private function twoQueries(Lead $lead): void
    {
        $this->raise($lead, $this->riya, [
            ['module' => 'documents', 'description' => 'PAN card copy is blurred', 'status' => 'open'],
            ['module' => 'cma', 'description' => 'CMA year 2 totals do not match', 'status' => 'open'],
        ])->assertSessionHasNoErrors()->assertRedirect();
    }

    private function raiseFromFileSubmit(Lead $lead, User $as, array $rows, array $extra = [])
    {
        return $this->actingAs($as)->post(route('admin.queries.store', $lead), array_merge(['source' => 'file_submit', 'queries' => $rows], $extra));
    }

    public function test_file_submit_tab_has_its_own_create_query_form(): void
    {
        $lead = $this->leadWithRole3();

        $this->actingAs($this->riya)->get(route('admin.leads.edit', $lead))
            ->assertOk()
            ->assertSee('id="file-submit-panel"', false)
            ->assertSee('id="file-submit-form"', false)
            ->assertSee('<input type="hidden" name="source" value="file_submit">', false)
            ->assertSee('name="queries[0][module]" form=file-submit-form', false)
            ->assertSee('form="file-submit-form"', false)
            ->assertSee('id="visit-query-form"', false)
            ->assertDontSee('File Submit fields coming soon');
    }

    public function test_role_3_raises_queries_from_file_submit_routed_to_the_owning_roles(): void
    {
        $lead = $this->leadWithRole3();

        $this->raiseFromFileSubmit($lead, $this->riya, [
            ['module' => 'documents', 'description' => 'Signed file copy missing', 'status' => 'open'],
            ['module' => 'cma', 'description' => 'CMA page 3 not attached', 'status' => 'open'],
        ], ['return_to' => 'lead'])
            ->assertRedirect(route('admin.leads.edit', $lead) . '#file-submit-tab')
            ->assertSessionHas('success', '2 queries created.');

        $queries = $lead->queries()->get();
        $this->assertSame(['file_submit', 'file_submit'], $queries->pluck('source')->all());
        $this->assertSame($this->detailEntry->id, $queries[0]->owner_role_id);
        $this->assertSame($this->bankProcessing->id, $queries[1]->owner_role_id);
    }

    public function test_file_submit_queries_reach_the_fixers_and_the_query_module(): void
    {
        $lead = $this->leadWithRole3();
        $this->raiseFromFileSubmit($lead, $this->riya, [['module' => 'documents', 'description' => 'Signed file copy missing', 'status' => 'open']])
            ->assertSessionHasNoErrors();

        // Sidebar count + Query page for Role 1's employee, with the "From" badge.
        $this->assertSame(1, app(LeadQueryService::class)->navInfo($this->mitesh)['count']);
        $this->actingAs($this->mitesh)->get(route('admin.queries.index'))->assertOk()->assertSee($lead->name);
        $this->actingAs($this->mitesh)->get(route('admin.queries.show', $lead))->assertOk()
            ->assertSee('Signed file copy missing')->assertSee('From: File Submit');

        // The fixer can open the queried tab and resolve it, like a Visit Query query.
        $this->assertContains('documents', app(LeadWorkflow::class)->queryTabs($this->mitesh, $lead->fresh()));
        $query = $lead->queries()->sole();
        $this->actingAs($this->mitesh)->patch(route('admin.queries.status', [$lead, $query]), ['status' => 'resolved', 'status_remarks' => 'Uploaded'])
            ->assertSessionHasNoErrors();
        $this->assertSame('resolved', $query->fresh()->status);
    }

    public function test_each_tab_lists_and_is_coloured_by_its_own_queries(): void
    {
        $lead = $this->leadWithRole3();
        $this->raiseFromFileSubmit($lead, $this->riya, [['module' => 'documents', 'description' => 'FS only issue', 'status' => 'open']]);
        $this->actingAs($this->riya)->post(route('admin.queries.store', $lead), ['queries' => [['module' => 'cma', 'description' => 'VQ only issue', 'status' => 'resolved']]]);

        $progress = collect(app(LeadWorkflow::class)->tabProgress($lead->fresh(), ['visit_query', 'file_submit']))->keyBy('key');
        $this->assertSame(['in_progress', true], [$progress['file_submit']['status'], $progress['file_submit']['blocks']]);
        $this->assertSame(['completed', false], [$progress['visit_query']['status'], $progress['visit_query']['blocks']]);

        $html = $this->actingAs($this->riya)->get(route('admin.leads.edit', $lead))->assertOk()->getContent();
        $fs = substr($html, strpos($html, 'id="file-submit-panel"'), 6000);
        $this->assertStringContainsString('FS only issue', $fs);
        $this->assertStringNotContainsString('VQ only issue', $fs);
    }

    public function test_only_the_role_with_file_submit_can_raise_from_it(): void
    {
        $lead = $this->leadWithRole3();

        $this->raiseFromFileSubmit($lead, $this->mitesh, [['module' => 'documents', 'description' => 'x', 'status' => 'open']])->assertForbidden();
        $this->raiseFromFileSubmit($lead, $this->riya, [['module' => 'file_submit', 'description' => 'own tab', 'status' => 'open']])
            ->assertSessionHasErrors('queries.0.module');
        $this->actingAs($this->riya)->post(route('admin.queries.store', $lead), ['source' => 'nope', 'queries' => [['module' => 'documents', 'description' => 'x', 'status' => 'open']]])
            ->assertStatus(422);
        $this->assertSame(0, LeadQuery::count());
    }

    public function test_admin_adds_file_submit_queries_on_create(): void
    {
        $this->actingAs($this->admin)->get(route('admin.leads.create'))->assertOk()
            ->assertSee('id="file-submit-panel"', false)
            ->assertSee('name="lq_file_submit[0][module]"', false)
            ->assertSee('name="lq[0][module]"', false);

        $this->actingAs($this->admin)->post(route('admin.leads.store'), [
            'name' => 'Shree Textiles', 'mobile_number' => '+919825000001', 'loan_product_id' => $this->product->id, 'status' => 'new',
            'role_assignments' => [
                $this->detailEntry->id => $this->mitesh->id,
                $this->bankProcessing->id => $this->harsh->id,
                $this->reportGeneration->id => $this->riya->id,
            ],
            'lq' => [['module' => 'cma', 'description' => 'From visit query', 'status' => 'open']],
            'lq_file_submit' => [['module' => 'documents', 'description' => 'From file submit', 'status' => 'open']],
        ])->assertSessionHasNoErrors();

        $this->assertSame(
            ['cma' => 'visit_query', 'documents' => 'file_submit'],
            Lead::firstOrFail()->queries()->pluck('source', 'module')->sortKeys()->all()
        );
    }

    public function test_query_page_lets_role_3_pick_the_tab_a_query_comes_from(): void
    {
        $lead = $this->leadWithRole3();
        $this->raiseFromFileSubmit($lead, $this->riya, [['module' => 'documents', 'description' => 'x', 'status' => 'open']]);

        $this->actingAs($this->riya)->get(route('admin.queries.show', $lead))->assertOk()
            ->assertSee('Raised from')
            ->assertSee('<option value="file_submit"', false);
    }
}
