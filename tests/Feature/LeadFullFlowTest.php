<?php

namespace Tests\Feature;

use App\Models\Lead;
use App\Models\LeadQuery;
use App\Models\LeadTransfer;
use App\Models\LoanProduct;
use App\Models\Role;
use App\Models\User;
use App\Services\LeadWorkflow;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * The whole lead flow with the agreed setup, through the real pages and buttons:
 *
 *   Step 1  Detail Entry       2 days   (Mitesh, Priya)
 *   Step 2  Bank Processing    1 day    (Harsh, Kiran)   may send back to Detail Entry for 1–12 hours
 *   Step 3  Report Generation  10 days  (Rahul, Neha)    reviews and raises queries
 */
class LeadFullFlowTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private User $mitesh;
    private User $priya;
    private User $harsh;
    private User $rahul;
    private Role $detailEntry;
    private Role $bankProcessing;
    private Role $reportGeneration;
    private LoanProduct $product;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([PermissionSeeder::class, RoleSeeder::class]);
        Carbon::setTestNow('2026-12-20 10:00:00');

        $this->admin = User::factory()->create(['status' => 'active']);
        $this->admin->assignRole('Admin');
        $this->product = LoanProduct::firstOrCreate(['code' => 'BL'], ['name' => 'Business Loan', 'status' => 'active']);

        $this->detailEntry = $this->createRole('Detail Entry', 1, 2, ['details_sheet', 'bank_loan', 'application_form', 'or', 'documents']);
        $this->bankProcessing = $this->createRole('Bank Processing', 2, 1, ['sbi_stock_statement', 'cma', 'dpr', 'bank_details', 'business_details', 'loan_details'], sendBack: true);
        $this->reportGeneration = $this->createRole('Report Generation', 3, 10, [
            'file_submit', 'bank_visit', 'visit_query', 'sanction', 'sanction_pdc', 'disbursement', 'post_inspection', 'subsidy_claim',
        ]);

        $this->mitesh = $this->staff('Mitesh Detail', $this->detailEntry);
        $this->priya = $this->staff('Priya Detail', $this->detailEntry);
        $this->harsh = $this->staff('Harsh Bank', $this->bankProcessing);
        $this->staff('Kiran Bank', $this->bankProcessing);
        $this->rahul = $this->staff('Rahul Report', $this->reportGeneration);
        $this->staff('Neha Patel', $this->reportGeneration);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function createRole(string $name, int $step, int $days, array $tabs, bool $sendBack = false): Role
    {
        $this->actingAs($this->admin)->post(route('admin.roles.store'), [
            'name' => $name, 'lead_step' => $step, 'sla_days' => $days, 'lead_tabs' => $tabs, 'allow_send_back' => $sendBack ? '1' : '0',
        ])->assertSessionHasNoErrors();

        return Role::findByName($name);
    }

    private function staff(string $name, Role $role): User
    {
        $user = User::factory()->create(['name' => $name, 'status' => 'active']);
        $user->assignRole($role);

        return $user;
    }

    private function fields(Lead $lead, array $extra = []): array
    {
        return array_merge(['name' => $lead->name, 'mobile_number' => $lead->mobile_number, 'loan_product_id' => $this->product->id, 'status' => $lead->status ?? 'new'], $extra);
    }

    private function createLead(): Lead
    {
        $this->actingAs($this->admin)->post(route('admin.leads.store'), [
            'name' => 'Shree Textiles', 'mobile_number' => '+919825000001', 'loan_product_id' => $this->product->id, 'status' => 'new',
            'role_assignments' => [
                $this->detailEntry->id => $this->mitesh->id,
                $this->bankProcessing->id => $this->harsh->id,
                $this->reportGeneration->id => $this->rahul->id,
            ],
        ])->assertSessionHasNoErrors();

        return Lead::firstOrFail();
    }

    /** "Save & Transfer" on the employee's last tab (the Edit page's step bar). */
    private function saveAndTransfer(User $as, Lead $lead, Role $role, string $remarks = '')
    {
        return $this->actingAs($as)->put(route('admin.leads.update', $lead), $this->fields($lead, [
            'workflow_action' => 'submit', 'submit_role_id' => $role->id, 'submit_remarks' => $remarks,
        ]));
    }

    public function test_the_whole_flow_with_deadlines_send_back_and_queries(): void
    {
        $workflow = app(LeadWorkflow::class);
        $this->partialMock(LeadWorkflow::class, fn ($mock) => $mock->shouldReceive('incompleteTabs')->andReturn([]));

        // 1. Created: with Detail Entry (Mitesh), 2 days.
        $lead = $this->createLead();
        $this->assertSame($this->detailEntry->id, $lead->current_role_id);
        $this->assertEquals(now()->addDays(2), $lead->deadline, 'Detail Entry: 2 days');
        $this->assertTrue($workflow->canAccessLead($this->mitesh, $lead));
        $this->assertFalse($workflow->canAccessLead($this->priya, $lead), 'the other Detail Entry employee does not get it');
        $this->assertFalse($workflow->canAccessLead($this->harsh, $lead), 'Bank Processing waits');

        // 2. A day later Mitesh saves & transfers from his last tab: Bank Processing (Harsh), 1 day.
        Carbon::setTestNow(now()->addDay());
        $this->saveAndTransfer($this->mitesh, $lead, $this->detailEntry, 'All details filled')->assertSessionHas('success');
        $lead->refresh();
        $this->assertSame($this->bankProcessing->id, $lead->current_role_id);
        $this->assertEquals(now()->addDay(), $lead->deadline, 'Bank Processing: 1 day from the transfer');
        $harshDeadline = $lead->deadline->copy();
        $this->assertFalse($workflow->canAccessLead($this->mitesh, $lead), 'Mitesh no longer has it');
        $this->actingAs($this->harsh)->get(route('admin.leads.edit', $lead))->assertOk()->assertSee('data-step-bar', false);

        // 3. Three hours in, Harsh sends it back to Detail Entry for 4 hours.
        Carbon::setTestNow(now()->addHours(3));
        $sentAt = now()->copy();
        $this->actingAs($this->harsh)->post(route('admin.leads.send-back', $lead), [
            'send_back_role_id' => $this->detailEntry->id, 'send_back_hours' => 4,
            'send_back_remarks' => 'Stock figures do not match the Details Sheet', 'submit_role_id' => $this->bankProcessing->id,
        ])->assertSessionHas('success');
        $lead->refresh();
        $this->assertSame($this->detailEntry->id, $lead->current_role_id);
        $this->assertEquals($sentAt->copy()->addHours(4), $lead->deadline, 'Detail Entry gets the 4 hours chosen');
        $this->assertEquals($harshDeadline, $lead->send_back_parent_deadline, "Harsh's deadline is paused");
        $this->actingAs($this->harsh)->get(route('admin.leads.show', $lead))->assertForbidden();
        $this->actingAs($this->mitesh)->get(route('admin.leads.show', $lead))
            ->assertOk()->assertSee('Temporarily sent back')->assertSee('Stock figures do not match the Details Sheet');
        $this->actingAs($this->mitesh)->get(route('admin.leads.edit', $lead))
            ->assertOk()->assertSee('Save &amp; Return to Bank Processing', false);

        // 4. Two hours later Mitesh fixes it and returns it: Harsh's deadline moves by those 2 hours.
        Carbon::setTestNow(now()->addHours(2));
        $this->saveAndTransfer($this->mitesh, $lead, $this->detailEntry, 'Corrected')->assertSessionHas('success');
        $lead->refresh();
        $this->assertSame($this->bankProcessing->id, $lead->current_role_id);
        $this->assertEquals($harshDeadline->copy()->addHours(2), $lead->deadline, 'Bank Processing deadline extended by the 2 hours away');
        $this->assertNull($lead->sent_back_at);
        $this->assertNull($lead->send_back_parent_deadline);

        // 5. Harsh saves & transfers: Report Generation (Rahul), 10 days.
        Carbon::setTestNow(now()->addHours(5));
        $this->saveAndTransfer($this->harsh, $lead, $this->bankProcessing)->assertSessionHas('success');
        $lead->refresh();
        $this->assertSame($this->reportGeneration->id, $lead->current_role_id);
        $this->assertEquals(now()->addDays(10), $lead->deadline, 'Report Generation: 10 days');
        $this->assertFalse($workflow->canAccessLead($this->harsh, $lead));

        // 6. Rahul reviews and raises two queries from Visit Query; each goes to its role's employee.
        $this->actingAs($this->rahul)->post(route('admin.queries.store', $lead), [
            'return_to' => 'lead',
            'queries' => [
                ['module' => 'documents', 'description' => 'PAN copy is blurred', 'status' => 'open'],
                ['module' => 'cma', 'description' => 'CMA year 2 totals do not match', 'status' => 'open'],
            ],
        ])->assertRedirect(route('admin.leads.edit', $lead) . '#visit-query-tab');
        $this->assertSame(['documents'], $workflow->queryTabs($this->mitesh, $lead));
        $this->assertSame(['cma'], $workflow->queryTabs($this->harsh, $lead));
        $this->assertSame([], $workflow->queryTabs($this->priya, $lead));
        $this->assertSame($this->reportGeneration->id, $lead->fresh()->current_role_id, 'queries do not move the lead');

        // Open queries hold Report Generation up (checked without the test's mock).
        $this->assertTrue(collect((new LeadWorkflow())->tabProgress($lead->fresh(), ['visit_query']))->first()['blocks']);

        // 7. Mitesh and Harsh resolve them; their access ends.
        foreach ([[$this->mitesh, 'documents'], [$this->harsh, 'cma']] as [$fixer, $module]) {
            $query = $lead->queries()->where('module', $module)->first();
            $this->actingAs($fixer)->patch(route('admin.queries.status', [$lead, $query]), ['status' => 'resolved', 'status_remarks' => 'Fixed'])
                ->assertSessionHasNoErrors();
        }
        $this->assertSame(0, $lead->queries()->unresolved()->count());
        $this->assertFalse($workflow->canAccessLead($this->mitesh, $lead));
        $this->assertFalse((new LeadWorkflow())->tabProgress($lead->fresh(), ['visit_query'])[0]['blocks']);

        // 8. Rahul completes the lead.
        $this->actingAs($this->rahul)->get(route('admin.leads.edit', $lead))->assertOk()->assertSee('Save &amp; Complete', false);
        $this->saveAndTransfer($this->rahul, $lead, $this->reportGeneration)->assertSessionHas('success');
        $lead->refresh();
        $this->assertNull($lead->current_role_id);
        $this->assertNotNull($lead->workflow_completed_at);
        $this->assertNull($lead->deadline);

        // History, in order.
        $this->assertSame(
            [LeadTransfer::ACTION_TRANSFERRED, LeadTransfer::ACTION_SENT_BACK, LeadTransfer::ACTION_RETURNED, LeadTransfer::ACTION_TRANSFERRED, LeadTransfer::ACTION_COMPLETED],
            $lead->transfers()->whereIn('action', [
                LeadTransfer::ACTION_TRANSFERRED, LeadTransfer::ACTION_SENT_BACK, LeadTransfer::ACTION_RETURNED, LeadTransfer::ACTION_COMPLETED,
            ])->orderBy('id')->pluck('action')->all()
        );
    }

    public function test_a_role_cannot_transfer_with_its_tabs_incomplete(): void
    {
        $lead = $this->createLead();

        // Nothing filled in yet: refused, with the tabs named, and the lead stays with Mitesh.
        $this->saveAndTransfer($this->mitesh, $lead, $this->detailEntry)->assertSessionHas('error');
        $this->assertSame($this->detailEntry->id, $lead->fresh()->current_role_id);
        $this->assertStringContainsString('Details Sheet', session('error'));
    }

    public function test_send_back_rules(): void
    {
        $this->partialMock(LeadWorkflow::class, fn ($mock) => $mock->shouldReceive('incompleteTabs')->andReturn([]));
        $lead = $this->createLead();
        $this->saveAndTransfer($this->mitesh, $lead, $this->detailEntry)->assertSessionHas('success');

        $sendBack = fn (User $as, int $hours, ?Role $to = null) => $this->actingAs($as)->post(route('admin.leads.send-back', $lead), [
            'send_back_role_id' => ($to ?? $this->detailEntry)->id, 'send_back_hours' => $hours,
            'send_back_remarks' => 'Please fix', 'submit_role_id' => $this->bankProcessing->id,
        ]);

        // 1–12 hours only.
        $sendBack($this->harsh, 0)->assertSessionHasErrors('send_back_hours');
        $sendBack($this->harsh, 13)->assertSessionHasErrors('send_back_hours');
        $this->assertSame($this->bankProcessing->id, $lead->fresh()->current_role_id);

        // Not someone else, and not to a later role.
        $sendBack($this->mitesh, 4)->assertForbidden();
        $sendBack($this->harsh, 4, $this->reportGeneration);
        $this->assertSame($this->bankProcessing->id, $lead->fresh()->current_role_id);

        // 12 hours is fine.
        $sendBack($this->harsh, 12)->assertSessionHas('success');
        $this->assertEquals(now()->addHours(12), $lead->fresh()->deadline);
    }

    public function test_admin_moves_the_lead_to_the_other_employee_of_the_same_role(): void
    {
        $workflow = app(LeadWorkflow::class);
        $lead = $this->createLead();
        $deadline = $lead->deadline->copy();

        Carbon::setTestNow(now()->addHours(6));
        $this->actingAs($this->admin)->post(route('admin.leads.roles.assign', [$lead, $this->detailEntry]), ['user_id' => $this->priya->id])
            ->assertSessionHas('success');

        $lead->refresh();
        $this->assertTrue($workflow->isCurrentHolder($this->priya, $lead));
        $this->assertFalse($workflow->canAccessLead($this->mitesh, $lead));
        $this->assertEquals($deadline, $lead->deadline, 'the role\'s deadline does not restart');
    }
}
