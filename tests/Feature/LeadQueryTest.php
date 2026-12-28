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
 * Query module, with the agreed three roles: Role 3 (Report Generation) checks the lead and raises
 * queries (module, description, status — several at once); the role owning that module (Role 1 /
 * Role 2) fixes it and changes the status. The Query page lists only leads that have queries.
 */
class LeadQueryTest extends TestCase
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

    public function test_role_3_raises_several_queries_each_routed_to_the_owning_role(): void
    {
        $lead = $this->leadWithRole3();
        $this->twoQueries($lead);

        $queries = $lead->queries()->get();
        $this->assertCount(2, $queries);
        $this->assertSame($this->detailEntry->id, $queries[0]->owner_role_id);
        $this->assertSame($this->bankProcessing->id, $queries[1]->owner_role_id);
        $this->assertSame($this->reportGeneration->id, $queries[0]->raised_role_id);
        $this->assertSame($this->riya->id, $queries[0]->raised_by);
        $this->assertSame(LeadQuery::STATUS_OPEN, $queries[0]->status);

        $this->actingAs($this->riya)->get(route('admin.queries.show', $lead))
            ->assertOk()
            ->assertSee('PAN card copy is blurred')
            ->assertSee('Add Queries');
    }

    public function test_query_fields_are_validated(): void
    {
        $lead = $this->leadWithRole3();

        $this->raise($lead, $this->riya, [['module' => 'not_a_tab', 'description' => '', 'status' => 'weird']])
            ->assertSessionHasErrors(['queries.0.module', 'queries.0.description', 'queries.0.status']);
        $this->assertSame(0, LeadQuery::count());
    }

    public function test_only_the_checking_role_can_raise_queries(): void
    {
        $lead = $this->leadWithRole3();

        $this->raise($lead, $this->mitesh, [['module' => 'documents', 'description' => 'x', 'status' => 'open']])->assertForbidden();
        $this->raise($lead, $this->outsider, [['module' => 'documents', 'description' => 'x', 'status' => 'open']])->assertForbidden();
        $this->assertSame(0, LeadQuery::count());

        // A Super Admin may.
        $this->raise($lead, $this->admin, [['module' => 'documents', 'description' => 'x', 'status' => 'open']])->assertSessionHasNoErrors();
        $this->assertSame(1, LeadQuery::count());
    }

    public function test_query_list_shows_only_leads_with_queries(): void
    {
        $withQueries = $this->leadWithRole3('Shree Textiles', '+919825000001');
        $this->leadWithRole3('Om Traders', '+919825000002');
        $this->twoQueries($withQueries);

        $this->actingAs($this->mitesh)->get(route('admin.queries.index'))
            ->assertOk()
            ->assertSee('Shree Textiles')
            ->assertDontSee('Om Traders');

        $this->actingAs($this->admin)->get(route('admin.queries.index'))
            ->assertOk()
            ->assertSee('Shree Textiles')
            ->assertDontSee('Om Traders');

        // Not involved in the lead: nothing listed, and the lead's queries are off limits.
        $this->actingAs($this->outsider)->get(route('admin.queries.index'))->assertOk()->assertDontSee('Shree Textiles');
        $this->actingAs($this->outsider)->get(route('admin.queries.show', $withQueries))->assertForbidden();
    }

    public function test_sidebar_shows_query_link_with_the_count_to_fix(): void
    {
        $lead = $this->leadWithRole3();
        $this->twoQueries($lead);

        $service = app(LeadQueryService::class);
        $this->assertSame(['show' => true, 'count' => 1], $service->navInfo($this->mitesh));
        $this->assertSame(['show' => true, 'count' => 1], $service->navInfo($this->harsh));
        $this->assertSame(2, $service->navInfo($this->admin)['count']);

        $this->actingAs($this->mitesh)->get(route('admin.queries.index'))
            ->assertOk()
            ->assertSee('<span>Query</span>', false)
            ->assertSee('title="Unresolved queries">1</span>', false);
    }

    public function test_role_1_gets_only_the_queried_tab_until_the_query_is_resolved(): void
    {
        $lead = $this->leadWithRole3();
        $this->twoQueries($lead);
        $workflow = app(LeadWorkflow::class);

        $this->assertSame(['documents'], $workflow->queryTabs($this->mitesh, $lead));
        $access = array_filter($workflow->tabAccess($this->mitesh, $lead));
        $this->assertSame(['documents'], array_keys($access));
        $this->assertTrue($workflow->canAccessLead($this->mitesh, $lead));
        $this->assertFalse($workflow->isCurrentHolder($this->mitesh, $lead), 'the lead stays with Role 3');

        $this->actingAs($this->mitesh)->get(route('admin.leads.edit', $lead))
            ->assertOk()
            ->assertSee('This lead has open queries for you');

        // The other employee of Role 1, not on this lead, gets nothing.
        $this->assertSame([], $workflow->queryTabs($this->outsider, $lead));
        $this->assertFalse($workflow->canAccessLead($this->outsider, $lead));

        // Role 1 fixes it and resolves the query: access ends.
        $documents = $lead->queries()->where('module', 'documents')->first();
        $this->actingAs($this->mitesh)->patch(route('admin.queries.status', [$lead, $documents]), [
            'status' => 'resolved', 'status_remarks' => 'Uploaded a clear PAN copy',
        ])->assertSessionHasNoErrors();

        $documents->refresh();
        $this->assertSame(LeadQuery::STATUS_RESOLVED, $documents->status);
        $this->assertSame('Uploaded a clear PAN copy', $documents->status_remarks);
        $this->assertSame($this->mitesh->id, $documents->status_changed_by);
        $this->assertNotNull($documents->resolved_at);

        $this->assertSame([], $workflow->queryTabs($this->mitesh, $lead));
        $this->assertFalse($workflow->canAccessLead($this->mitesh, $lead));
        $this->assertSame(0, app(LeadQueryService::class)->navInfo($this->mitesh)['count']);
    }

    public function test_fixer_can_move_status_to_in_progress_but_others_cannot_change_it(): void
    {
        $lead = $this->leadWithRole3();
        $this->twoQueries($lead);
        $cma = $lead->queries()->where('module', 'cma')->first();

        $this->actingAs($this->harsh)->patch(route('admin.queries.status', [$lead, $cma]), ['status' => 'in_progress'])
            ->assertSessionHasNoErrors();
        $this->assertSame(LeadQuery::STATUS_IN_PROGRESS, $cma->fresh()->status);

        $this->actingAs($this->outsider)->patch(route('admin.queries.status', [$lead, $cma]), ['status' => 'resolved'])->assertForbidden();
        $this->assertSame(LeadQuery::STATUS_IN_PROGRESS, $cma->fresh()->status);

        // The raiser can reopen it.
        $this->actingAs($this->riya)->patch(route('admin.queries.status', [$lead, $cma]), ['status' => 'open'])->assertSessionHasNoErrors();
        $this->assertSame(LeadQuery::STATUS_OPEN, $cma->fresh()->status);
    }

    public function test_status_route_rejects_a_query_from_another_lead(): void
    {
        $lead = $this->leadWithRole3('Shree Textiles', '+919825000001');
        $other = $this->leadWithRole3('Om Traders', '+919825000002');
        $this->twoQueries($lead);
        $query = $lead->queries()->first();

        $this->actingAs($this->admin)->patch(route('admin.queries.status', [$other, $query]), ['status' => 'resolved'])->assertNotFound();
        $this->assertSame(LeadQuery::STATUS_OPEN, $query->fresh()->status);
    }

    public function test_admin_adds_queries_on_create_and_they_are_created_with_the_lead(): void
    {
        $this->actingAs($this->admin)->get(route('admin.leads.create'))
            ->assertOk()
            ->assertSee('id="visit-query-panel"', false)
            ->assertSee('name="lq[0][module]"', false)
            ->assertDontSee('created together with the lead when you click')
            ->assertDontSee('Create Query')
            ->assertDontSee('Save queries');

        $this->actingAs($this->admin)->post(route('admin.leads.store'), [
            'name' => 'Shree Textiles', 'mobile_number' => '+919825000001', 'loan_product_id' => $this->product->id, 'status' => 'new',
            'role_assignments' => [
                $this->detailEntry->id => $this->mitesh->id,
                $this->bankProcessing->id => $this->harsh->id,
                $this->reportGeneration->id => $this->riya->id,
            ],
            'lq' => [
                ['module' => 'documents', 'description' => 'GST certificate missing', 'status' => 'open'],
                ['module' => 'cma', 'description' => 'CMA not prepared', 'status' => 'open'],
                ['module' => '', 'description' => '', 'status' => 'open'], // empty card: ignored
            ],
        ])->assertSessionHasNoErrors();

        $lead = Lead::firstOrFail();
        $this->assertSame(['documents', 'cma'], $lead->queries()->pluck('module')->all());
        $this->assertSame($this->detailEntry->id, $lead->queries()->first()->owner_role_id);
    }

    public function test_a_non_admin_creating_a_lead_gets_no_query_cards(): void
    {
        $this->detailEntry->givePermissionTo('leads.create');
        app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();

        $this->actingAs($this->mitesh)->get(route('admin.leads.create'))
            ->assertOk()
            ->assertDontSee('name="lq[0][module]"', false);
    }

    public function test_queries_are_only_about_the_earlier_roles_tabs(): void
    {
        $options = LeadQueryService::moduleOptions();
        $this->assertSame(['Fixed by Detail Entry', 'Fixed by Bank Processing'], array_keys($options));
        $this->assertArrayHasKey('documents', $options['Fixed by Detail Entry']);
        $this->assertSame('DPR › Bank Details', $options['Fixed by Bank Processing']['bank_details']);
        $this->assertNotContains('file_submit', LeadQueryService::queryableModules(), 'Role 3 does not raise queries on its own tabs');

        $lead = $this->leadWithRole3();
        $this->raise($lead, $this->riya, [['module' => 'file_submit', 'description' => 'x', 'status' => 'open']])
            ->assertSessionHasErrors('queries.0.module');
        $this->assertSame(0, LeadQuery::count());
    }

    public function test_visit_query_tab_has_only_create_query_and_creates_several_at_once(): void
    {
        $lead = $this->leadWithRole3();

        // The tab's fields belong to their own form: "Create Query" — no lead save, no "Save queries".
        $this->actingAs($this->riya)->get(route('admin.leads.edit', $lead))
            ->assertOk()
            ->assertSee('id="visit-query-form"', false)
            ->assertSee('name="queries[0][module]" form=visit-query-form', false)
            ->assertSee('form="visit-query-form"', false)
            ->assertSee('Create Query')
            ->assertDontSee('Save queries')
            ->assertDontSee('name="lq[0][module]"', false);

        $before = $lead->fresh()->updated_at;
        $this->actingAs($this->riya)->post(route('admin.queries.store', $lead), [
            'return_to' => 'lead',
            'queries' => [
                ['module' => 'documents', 'description' => 'PAN copy is blurred', 'status' => 'open'],
                ['module' => 'cma', 'description' => 'CMA year 2 totals do not match', 'status' => 'open'],
                ['module' => 'loan_details', 'description' => 'Term loan amount missing', 'status' => 'open'],
            ],
        ])->assertRedirect(route('admin.leads.edit', $lead) . '#visit-query-tab')
            ->assertSessionHas('success', '3 queries created.');

        $this->assertSame(3, $lead->queries()->count());
        $this->assertSame($this->detailEntry->id, $lead->queries()->where('module', 'documents')->value('owner_role_id'));
        $this->assertSame($this->bankProcessing->id, $lead->queries()->where('module', 'loan_details')->value('owner_role_id'));
    }

    public function test_a_half_filled_query_card_is_an_error(): void
    {
        $lead = $this->leadWithRole3();

        $this->actingAs($this->riya)->from(route('admin.leads.edit', $lead))->post(route('admin.queries.store', $lead), [
            'return_to' => 'lead',
            'queries' => [['module' => 'documents', 'description' => '', 'status' => 'open']],
        ])->assertRedirect(route('admin.leads.edit', $lead))
            ->assertSessionHasErrors('queries.0.description');

        $this->assertSame(0, LeadQuery::count());
    }

    public function test_only_the_reviewing_role_gets_the_create_query_form(): void
    {
        $lead = $this->leadWithRole3();
        $this->twoQueries($lead);

        // Role 1, fixing its Documents query, can open the lead but not raise queries.
        $this->actingAs($this->mitesh)->get(route('admin.leads.edit', $lead))
            ->assertOk()
            ->assertDontSee('id="visit-query-form"', false)
            ->assertDontSee('Create Query');
    }

    public function test_tabs_with_nothing_to_check_are_not_shown_as_completed(): void
    {
        $this->actingAs($this->admin)->post(route('admin.leads.store'), [
            'name' => 'Fresh Lead', 'mobile_number' => '+919825000009', 'loan_product_id' => $this->product->id, 'status' => 'new',
            'role_assignments' => [
                $this->detailEntry->id => $this->mitesh->id,
                $this->bankProcessing->id => $this->harsh->id,
                $this->reportGeneration->id => $this->riya->id,
            ],
        ])->assertSessionHasNoErrors();
        $lead = Lead::firstOrFail();

        // The real workflow, not the mocked incompleteTabs() of setUp().
        $workflow = new LeadWorkflow();
        $progress = collect($workflow->tabProgress($lead, $this->reportGeneration->leadTabs()))->pluck('status', 'key');

        $blocks = collect($workflow->tabProgress($lead, $this->reportGeneration->leadTabs()))->pluck('blocks', 'key');
        $this->assertSame('pending', $progress['file_submit'], 'a tab with no fields yet is red');
        $this->assertFalse($blocks['file_submit'], '…but does not stop Role 3 from submitting');
        $this->assertSame('pending', $progress['visit_query']);
        $this->assertFalse($blocks['visit_query']);
        $this->assertNotContains('completed', $progress->all(), 'nothing on a new lead is Completed');

        // CMA / DPR / Opinion Report pre-fill names from the lead; unsaved, they're still red.
        // (Fake disk: other tests leave generated CMA / DPR files behind for low lead ids.)
        \Illuminate\Support\Facades\Storage::fake('public');
        $prefilled = collect($workflow->tabProgress($lead, ['or', 'cma', 'dpr']))->pluck('status', 'key');
        $this->assertSame(['or' => 'pending', 'cma' => 'pending', 'dpr' => 'pending'], $prefilled->all());

        // An open query holds Role 3 up; once resolved the tab is Completed.
        $this->openQueryOn($lead);
        $open = collect($workflow->tabProgress($lead, ['visit_query']))->first();
        $this->assertSame('in_progress', $open['status']);
        $this->assertTrue($open['blocks'], 'an open query stops Role 3 from submitting');
        $lead->queries()->update(['status' => LeadQuery::STATUS_RESOLVED]);
        $this->assertSame('completed', collect($workflow->tabProgress($lead, ['visit_query']))->first()['status']);

        $visitQuery = collect($workflow->tabProgress($lead, ['visit_query']))->first();
        $this->assertFalse($visitQuery['blocks']);
    }

    public function test_documents_tab_is_red_then_yellow_then_green_by_uploads(): void
    {
        $this->actingAs($this->admin)->post(route('admin.leads.store'), [
            'name' => 'Doc Lead', 'mobile_number' => '+919825000010', 'loan_product_id' => $this->product->id, 'status' => 'new',
            'role_assignments' => [
                $this->detailEntry->id => $this->mitesh->id,
                $this->bankProcessing->id => $this->harsh->id,
                $this->reportGeneration->id => $this->riya->id,
            ],
        ])->assertSessionHasNoErrors();
        $lead = Lead::firstOrFail();
        $workflow = new LeadWorkflow();
        $documents = fn () => collect($workflow->tabProgress($lead->fresh(), ['documents']))->first();

        \App\Models\DocumentType::query()->update(['status' => 'inactive']);
        $this->assertSame(LeadWorkflow::TAB_NOT_APPLICABLE, $documents()['status'], 'no document types at all');

        $aadhaar = \App\Models\DocumentType::create(['name' => 'Aadhaar Card', 'code' => 'T_AADHAAR', 'status' => 'active', 'is_required' => true, 'sort_order' => 1]);
        $pan = \App\Models\DocumentType::create(['name' => 'PAN Card', 'code' => 'T_PAN', 'status' => 'active', 'is_required' => false, 'sort_order' => 2]);
        $upload = fn ($type) => \App\Models\LeadDocument::create([
            'lead_id' => $lead->id, 'document_type_id' => $type->id, 'file_path' => 'x/' . $type->code . '.pdf',
            'original_name' => $type->code . '.pdf', 'mime_type' => 'application/pdf', 'file_size' => 10, 'uploaded_by' => $this->admin->id,
        ]);

        $this->assertSame('pending', $documents()['status'], 'none uploaded: red');
        $this->assertTrue($documents()['blocks']);

        $upload($pan);
        $this->assertSame('in_progress', $documents()['status'], 'some uploaded: yellow');
        $this->assertTrue($documents()['blocks'], 'the required Aadhaar is still missing');

        $upload($aadhaar);
        $this->assertSame('completed', $documents()['status'], 'all uploaded: green');
        $this->assertFalse($documents()['blocks']);
    }

    public function test_only_required_documents_hold_up_the_submit(): void
    {
        $this->actingAs($this->admin)->post(route('admin.leads.store'), [
            'name' => 'Doc Lead', 'mobile_number' => '+919825000010', 'loan_product_id' => $this->product->id, 'status' => 'new',
            'role_assignments' => [
                $this->detailEntry->id => $this->mitesh->id,
                $this->bankProcessing->id => $this->harsh->id,
                $this->reportGeneration->id => $this->riya->id,
            ],
        ])->assertSessionHasNoErrors();
        $lead = Lead::firstOrFail();
        \App\Models\DocumentType::query()->update(['status' => 'inactive']);
        $pan = \App\Models\DocumentType::create(['name' => 'PAN Card', 'code' => 'T_PAN', 'status' => 'active', 'is_required' => false, 'sort_order' => 1]);
        \App\Models\DocumentType::create(['name' => 'GST', 'code' => 'T_GST', 'status' => 'active', 'is_required' => false, 'sort_order' => 2]);
        \App\Models\LeadDocument::create([
            'lead_id' => $lead->id, 'document_type_id' => $pan->id, 'file_path' => 'x/pan.pdf',
            'original_name' => 'pan.pdf', 'mime_type' => 'application/pdf', 'file_size' => 10, 'uploaded_by' => $this->admin->id,
        ]);

        $documents = collect((new LeadWorkflow())->tabProgress($lead->fresh(), ['documents']))->first();
        $this->assertSame('in_progress', $documents['status']);
        $this->assertFalse($documents['blocks'], 'nothing required is missing');
    }

    private function openQueryOn(Lead $lead): void
    {
        $lead->queries()->createMany([
            ['module' => 'documents', 'description' => 'x', 'status' => LeadQuery::STATUS_OPEN, 'raised_by' => $this->admin->id],
        ]);
    }

    public function test_lead_form_shows_the_visit_query_tab_with_the_queries(): void
    {
        $lead = $this->leadWithRole3();
        $this->twoQueries($lead);

        $this->actingAs($this->riya)->get(route('admin.leads.edit', $lead))
            ->assertOk()
            ->assertSee('id="visit-query-panel"', false)
            ->assertSee('CMA year 2 totals do not match')
            ->assertSee('Manage queries');
    }
}
