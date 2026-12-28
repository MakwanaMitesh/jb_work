<?php

namespace Tests\Feature;

use App\Models\City;
use App\Models\Lead;
use App\Models\LoanProduct;
use App\Models\Role;
use App\Models\RoughLead;
use App\Models\User;
use App\Services\PendencyService;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * End-to-end scenarios for role-based lead tabs worked one role at a time, each with its own deadline:
 *
 *   Step 1  Detail Entry       (Mitesh, Priya)  2 days  Details Sheet, Pre Sanction
 *   Step 2  Bank Processing    (Harsh, Kiran)   3 days  Bank / Business / Loan Details, Application Form, Documents
 *   Step 3  Report Generation  (Rahul, Neha)    5 days  Stock Statement, Opinion Report, CMA, DPR
 *
 * One employee per role is picked when the lead is created (or a Rough Lead converted). The lead then
 * sits with step 1 only; its employee submits it when their tabs are complete, and it passes to the
 * employee already chosen for step 2 — whose countdown starts at that moment — and so on.
 */
class EndToEndWorkflowScenariosTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private User $mitesh; // Detail Entry
    private User $priya;  // Detail Entry
    private User $harsh;  // Bank Processing
    private User $kiran;  // Bank Processing
    private User $rahul;  // Report Generation
    private User $neha;   // Report Generation

    private Role $detailEntry;
    private Role $bankProcessing;
    private Role $reportGeneration;

    private LoanProduct $product;
    private City $city;

    protected function setUp(): void
    {
        parent::setUp();

        \Illuminate\Support\Facades\Storage::fake('public');
        $this->seed([PermissionSeeder::class, RoleSeeder::class]);

        $this->admin = User::factory()->create(['status' => 'active', 'name' => 'Admin User']);
        $this->admin->assignRole('Admin');

        $this->product = LoanProduct::firstOrCreate(['code' => 'BL'], ['name' => 'Business Loan', 'status' => 'active']);
        $this->city = City::firstOrCreate(['name' => 'Surat'], ['status' => 'active']);

        // Roles, their tabs, order and deadlines — set up through the Role screen like an Admin would.
        $this->detailEntry = $this->createRole('Detail Entry', 1, 2, ['details_sheet', 'bank_loan']);
        $this->bankProcessing = $this->createRole('Bank Processing', 2, 3, ['bank_details', 'business_details', 'loan_details', 'application_form', 'documents']);
        $this->reportGeneration = $this->createRole('Report Generation', 3, 5, ['sbi_stock_statement', 'or', 'cma', 'dpr']);

        $this->detailEntry->givePermissionTo(['leads.create', 'dashboard.view']);
        $this->bankProcessing->givePermissionTo('dashboard.view');

        $this->mitesh = $this->staff('Mitesh Detail', $this->detailEntry);
        $this->priya = $this->staff('Priya Detail', $this->detailEntry);
        $this->harsh = $this->staff('Harsh Bank', $this->bankProcessing);
        $this->kiran = $this->staff('Kiran Bank', $this->bankProcessing);
        $this->rahul = $this->staff('Rahul Report', $this->reportGeneration);
        $this->neha = $this->staff('Neha Patel', $this->reportGeneration);
    }

    private function createRole(string $name, int $step, int $days, array $tabs): Role
    {
        $this->actingAs($this->admin)->post(route('admin.roles.store'), [
            'name' => $name, 'lead_step' => $step, 'sla_days' => $days, 'lead_tabs' => $tabs,
        ])->assertRedirect(route('admin.roles.index'))->assertSessionHasNoErrors();

        return Role::findByName($name);
    }

    private function staff(string $name, Role $role): User
    {
        $user = User::factory()->create(['name' => $name, 'status' => 'active']);
        $user->assignRole($role);

        return $user;
    }

    /**
     * @return array<int, int> role_id => user_id
     */
    private function team(User $detail, User $bank, User $report): array
    {
        return [
            $this->detailEntry->id => $detail->id,
            $this->bankProcessing->id => $bank->id,
            $this->reportGeneration->id => $report->id,
        ];
    }

    /**
     * Everything Detail Entry must fill for its tabs to count as complete (Pre Sanction doesn't apply
     * to a non-SBI lead, so it counts as complete by itself).
     */
    private function detailPayload(string $name = 'John Doe', string $mobile = '+919825000001', ?array $team = null): array
    {
        return [
            'name' => $name,
            'mobile_number' => $mobile,
            'loan_product_id' => $this->product->id,
            'city_id' => $this->city->id,
            'status' => 'new',
            'date_of_birth' => '1990-01-01',
            'gender' => 'Male',
            'address' => 'Ring Road, Surat',
            'aadhar_card' => '123456789012',
            'pan_card' => 'ABCDE1234F',
            'education' => 'Graduate',
            'mother_name' => 'Kavitaben',
            'father_full_name' => 'Sureshbhai',
            'relationship' => 'Son',
            'itr_details' => [
                ['assessment_year' => '2024-25', 'itr_audited' => 'Yes'],
            ],
            'bank_loan_details' => [
                'applicant_coapplicant_guarantor_name' => $name,
                'office_organization_address' => 'Ring Road, Surat',
                'years_in_business' => '5 Years',
                'branch_name' => 'Main Branch',
                'file_no' => 'FILE-001',
            ],
            'role_assignments' => $team ?? $this->team($this->mitesh, $this->harsh, $this->rahul),
        ];
    }

    private function bankPayload(): array
    {
        return [
            'business_name' => 'Surat Enterprises',
            'firm_name' => 'Surat Enterprises',
            'business_address' => 'Plot 42, Sachin GIDC',
            'business_activity' => 'Manufacturing',
            'business_experience' => '8 Years',
            'required_loan_amount' => '5000000',
            'cc_amount' => '3000000',
            'term_loan_amount' => '2000000',
            'bank_details' => [
                ['bank_name' => 'HDFC Bank', 'account_number' => '123456789', 'account_type' => 'Current', 'ifsc_code' => 'HDFC0000001'],
            ],
        ];
    }

    private function createLead(User $by, array $payload): Lead
    {
        $this->actingAs($by)->post(route('admin.leads.store'), $payload)->assertSessionHasNoErrors();

        $lead = Lead::where('name', $payload['name'])->firstOrFail();

        if (isset($payload['bank_loan_details'])) {
            \Illuminate\Support\Facades\Storage::disk('public')->put(
                'inspection_sheets/' . $lead->id . '/inspection_sheet_lead_' . $lead->id . '.pdf',
                '%PDF-1.4 dummy'
            );
        }

        return $lead;
    }

    private function submit(User $by, Lead $lead, array $extra = [])
    {
        return $this->actingAs($by)->post(route('admin.leads.submit-role', $lead), array_merge([
            'submit_role_id' => $lead->fresh()->current_role_id,
        ], $extra));
    }

    /** Later roles' tabs (Application Form, CMA, ...) need lots of real data; treat them as filled in. */
    private function everyTabComplete(): void
    {
        $this->mock(PendencyService::class, function ($mock) {
            $mock->shouldReceive('forLead')->andReturn(['modules' => [], 'pending' => 0, 'completed' => 0]);
        });
    }

    private function assertDeadlineNear(?Carbon $deadline, Carbon $expected): void
    {
        $this->assertNotNull($deadline, 'Expected a deadline');
        $this->assertTrue($deadline->between($expected->copy()->subMinute(), $expected->copy()->addMinute()), "Deadline {$deadline} is not near {$expected}");
    }

    // -------------------------------------------------------------------------
    // SCENARIO 1: New lead goes to Detail Entry first, with a 2-day countdown
    // -------------------------------------------------------------------------
    public function test_scenario_1_new_lead_starts_with_detail_entry_and_its_2_day_countdown(): void
    {
        $response = $this->actingAs($this->mitesh)->post(route('admin.leads.store'), $this->detailPayload('S1 Vikram Patel', '+919825111111'));
        $response->assertRedirect(route('admin.leads.index'))->assertSessionHas('success');

        $lead = Lead::where('name', 'S1 Vikram Patel')->firstOrFail();
        $this->assertSame($this->detailEntry->id, $lead->current_role_id);
        $this->assertSame(3, $lead->roleAssignments()->count());
        $this->assertDeadlineNear($lead->deadline, now()->addDays(2));

        // Only Mitesh (Detail Entry) can open it now, and only his tabs.
        $this->actingAs($this->mitesh)->get(route('admin.leads.edit', $lead))->assertOk()
            ->assertSee('id="kyc-tab"', false)->assertSee('id="bank-loan-tab"', false)
            ->assertDontSee('id="business-tab"', false)->assertDontSee('id="cma-tab"', false)
            ->assertSee('Save &amp; Transfer to Next Role', false);

        // Bank Processing and Report Generation wait until the lead reaches them.
        $this->actingAs($this->harsh)->get(route('admin.leads.edit', $lead))->assertForbidden();
        $this->actingAs($this->rahul)->get(route('admin.leads.show', $lead))->assertForbidden();
        $this->actingAs($this->priya)->get(route('admin.leads.show', $lead))->assertForbidden();
    }

    // -------------------------------------------------------------------------
    // SCENARIO 2: Save as Draft at creation keeps the lead with Detail Entry
    // -------------------------------------------------------------------------
    public function test_scenario_2_save_as_draft_at_creation_keeps_the_lead_with_detail_entry(): void
    {
        $payload = array_merge($this->detailPayload('S2 Anjali Shah', '+919825222222', $this->team($this->mitesh, $this->kiran, $this->neha)), [
            'workflow_action' => 'draft',
        ]);

        $response = $this->actingAs($this->mitesh)->post(route('admin.leads.store'), $payload);
        $lead = Lead::where('name', 'S2 Anjali Shah')->firstOrFail();
        $response->assertRedirect(route('admin.leads.edit', $lead));

        $this->assertSame($this->detailEntry->id, $lead->current_role_id);
        $this->actingAs($this->kiran)->get(route('admin.leads.edit', $lead))->assertForbidden();
    }

    // -------------------------------------------------------------------------
    // SCENARIO 3: Every role must get an employee
    // -------------------------------------------------------------------------
    public function test_scenario_3_lead_is_not_created_until_every_role_has_an_employee(): void
    {
        $payload = $this->detailPayload('S3 Missing Team', '+919825333333');
        unset($payload['role_assignments'][$this->bankProcessing->id]);

        $this->actingAs($this->mitesh)->post(route('admin.leads.store'), $payload)
            ->assertRedirect(route('admin.leads.create'))
            ->assertSessionHasErrors("role_assignments.{$this->bankProcessing->id}");

        // An employee from the wrong role is refused the same way.
        $payload['role_assignments'][$this->bankProcessing->id] = $this->rahul->id;
        $this->actingAs($this->mitesh)->post(route('admin.leads.store'), $payload)
            ->assertSessionHasErrors("role_assignments.{$this->bankProcessing->id}");

        $this->assertDatabaseMissing('leads', ['name' => 'S3 Missing Team']);
    }

    // -------------------------------------------------------------------------
    // SCENARIO 4: Phone Number Format Validation Pitfalls
    // -------------------------------------------------------------------------
    public function test_scenario_4_phone_number_formatting_validation_matrix(): void
    {
        // 1. Bracketed & spaces: +91 (196) 905-5129 -> must fail validation
        $res1 = $this->actingAs($this->mitesh)->post(route('admin.leads.store'), array_merge($this->detailPayload('Phone Fail 1'), [
            'mobile_number' => '+91 (196) 905-5129',
        ]));
        $res1->assertSessionHasErrors('mobile_number');
        $this->assertDatabaseMissing('leads', ['name' => 'Phone Fail 1']);

        // 2. Dashes: 98250-12345 -> must fail validation
        $res2 = $this->actingAs($this->mitesh)->post(route('admin.leads.store'), array_merge($this->detailPayload('Phone Fail 2'), [
            'mobile_number' => '98250-12345',
        ]));
        $res2->assertSessionHasErrors('mobile_number');

        // 3. Clean international format: +919825012345 -> must succeed
        $res3 = $this->actingAs($this->mitesh)->post(route('admin.leads.store'), array_merge($this->detailPayload('Phone Pass 1'), [
            'mobile_number' => '+919825012345',
        ]));
        $res3->assertSessionHasNoErrors();
        $this->assertDatabaseHas('leads', ['name' => 'Phone Pass 1']);

        // 4. Clean 10 digits -> must succeed (a different number: +919825012345 is now taken by Pass 1)
        $res4 = $this->actingAs($this->mitesh)->post(route('admin.leads.store'), array_merge($this->detailPayload('Phone Pass 2'), [
            'mobile_number' => '9825012346',
        ]));
        $res4->assertSessionHasNoErrors();
        $this->assertDatabaseHas('leads', ['name' => 'Phone Pass 2']);
    }

    // -------------------------------------------------------------------------
    // SCENARIO 5: Mitesh submits → lead moves to Harsh with a fresh 3-day countdown
    // -------------------------------------------------------------------------
    public function test_scenario_5_submit_hands_the_lead_to_the_next_role_and_restarts_the_countdown(): void
    {
        $lead = $this->createLead($this->mitesh, $this->detailPayload('S5 Handover Lead', '+919825555001'));

        // Mitesh takes a day before submitting; Harsh's 3 days start from the moment it reaches him.
        Carbon::setTestNow(now()->addDay());
        $this->submit($this->mitesh, $lead, ['submit_remarks' => 'KYC verified'])
            ->assertRedirect(route('admin.leads.index'))
            ->assertSessionHas('success', 'Lead "S5 Handover Lead" submitted and transferred to Harsh Bank (Bank Processing).');

        $fresh = $lead->fresh();
        $this->assertSame($this->bankProcessing->id, $fresh->current_role_id);
        $this->assertDeadlineNear($fresh->deadline, now()->addDays(3));
        $this->assertDeadlineNear($fresh->role_started_at, now());

        // Mitesh is done with it; Harsh now has it — only his tabs.
        $this->actingAs($this->mitesh)->get(route('admin.leads.edit', $fresh))->assertForbidden();
        $this->actingAs($this->harsh)->get(route('admin.leads.edit', $fresh))->assertOk()
            ->assertSee('id="business-tab"', false)->assertDontSee('id="kyc-tab"', false);
        $this->actingAs($this->kiran)->get(route('admin.leads.edit', $fresh))->assertForbidden();

        // History records the hand-over, made within Detail Entry's 2 days.
        $this->assertDatabaseHas('lead_transfers', [
            'lead_id' => $lead->id, 'action' => 'transferred', 'from_role_name' => 'Detail Entry', 'to_role_name' => 'Bank Processing',
            'from_user_id' => $this->mitesh->id, 'to_user_id' => $this->harsh->id, 'remarks' => 'KYC verified',
        ]);
        $this->actingAs($this->admin)->get(route('admin.leads.show', $lead))->assertSee('On time');

        Carbon::setTestNow();
    }

    // -------------------------------------------------------------------------
    // SCENARIO 6: Submit is refused while tabs are incomplete, or by the wrong person
    // -------------------------------------------------------------------------
    public function test_scenario_6_submit_is_refused_when_incomplete_or_by_someone_else(): void
    {
        $lead = $this->createLead($this->mitesh, [
            'name' => 'S6 Incomplete', 'mobile_number' => '+919825666001', 'loan_product_id' => $this->product->id, 'status' => 'new',
            'role_assignments' => $this->team($this->mitesh, $this->harsh, $this->rahul),
        ]);

        $this->submit($this->mitesh, $lead)->assertSessionHas('error');
        $this->assertStringContainsString('Complete these tabs before submitting: Details Sheet', session('error'));
        $this->assertSame($this->detailEntry->id, $lead->fresh()->current_role_id);

        // Priya holds the same role but isn't this lead's Detail Entry employee.
        $this->submit($this->priya, $lead)->assertForbidden();
        $this->submit($this->harsh, $lead)->assertForbidden();
    }

    // -------------------------------------------------------------------------
    // SCENARIO 7: Isolation — each lead only with the employees chosen for it
    // -------------------------------------------------------------------------
    public function test_scenario_7_leads_are_isolated_between_users_of_the_same_role(): void
    {
        $alpha = $this->createLead($this->mitesh, $this->detailPayload('Alpha Lead', '+919825777001', $this->team($this->mitesh, $this->harsh, $this->rahul)));
        $beta = $this->createLead($this->priya, $this->detailPayload('Beta Lead', '+919825777002', $this->team($this->priya, $this->kiran, $this->neha)));
        $this->submit($this->mitesh, $alpha);
        $this->submit($this->priya, $beta);
        $this->flushSession();

        $harshIndex = $this->actingAs($this->harsh)->get(route('admin.leads.index'));
        $this->assertTrue($harshIndex->viewData('leads')->contains('id', $alpha->id));
        $this->assertFalse($harshIndex->viewData('leads')->contains('id', $beta->id));

        $this->flushSession();
        $kiranIndex = $this->actingAs($this->kiran)->get(route('admin.leads.index'));
        $this->assertTrue($kiranIndex->viewData('leads')->contains('id', $beta->id));
        $this->assertFalse($kiranIndex->viewData('leads')->contains('id', $alpha->id));

        $this->actingAs($this->harsh)->get(route('admin.leads.edit', $beta))->assertForbidden();
        $this->actingAs($this->kiran)->get(route('admin.leads.edit', $alpha))->assertForbidden();

        $adminList = $this->actingAs($this->admin)->get(route('admin.leads.index'))->getContent();
        $this->assertStringContainsString('Alpha Lead', $adminList);
        $this->assertStringContainsString('Beta Lead', $adminList);
    }

    // -------------------------------------------------------------------------
    // SCENARIO 8: Super Admin swaps the current role's employee; countdown keeps running
    // -------------------------------------------------------------------------
    public function test_scenario_8_super_admin_reassigns_the_current_role_without_resetting_its_deadline(): void
    {
        $lead = $this->createLead($this->mitesh, $this->detailPayload('Reassign Lead', '+919825888001'));
        $this->submit($this->mitesh, $lead);
        $deadline = $lead->fresh()->deadline;

        $this->actingAs($this->admin)->post(route('admin.leads.roles.assign', [$lead, $this->bankProcessing]), [
            'user_id' => $this->kiran->id, 'remarks' => 'Harsh on medical leave',
        ])->assertRedirect(route('admin.leads.show', $lead))->assertSessionHas('success');

        $this->actingAs($this->harsh)->get(route('admin.leads.edit', $lead))->assertForbidden();
        $this->actingAs($this->kiran)->get(route('admin.leads.edit', $lead))->assertOk();
        $this->assertEquals($deadline, $lead->fresh()->deadline);

        $this->assertDatabaseHas('lead_transfers', [
            'lead_id' => $lead->id, 'action' => 'reassigned', 'role_id' => $this->bankProcessing->id,
            'from_user_id' => $this->harsh->id, 'to_user_id' => $this->kiran->id, 'transferred_by' => $this->admin->id,
        ]);

        // Someone from another role can't be put on Bank Processing; ordinary staff can't reassign.
        $this->actingAs($this->admin)->post(route('admin.leads.roles.assign', [$lead, $this->bankProcessing]), ['user_id' => $this->rahul->id])
            ->assertSessionHas('error');
        $this->actingAs($this->kiran)->post(route('admin.leads.roles.assign', [$lead, $this->bankProcessing]), ['user_id' => $this->harsh->id])
            ->assertForbidden();
    }

    // -------------------------------------------------------------------------
    // SCENARIO 9: Backend tampering & direct URLs
    // -------------------------------------------------------------------------
    public function test_scenario_9_backend_tampering_and_direct_url_route_guarding(): void
    {
        $lead = $this->createLead($this->mitesh, $this->detailPayload('Tamper Lead', '+919825999001'));
        $this->submit($this->mitesh, $lead);

        // Harsh (Bank Processing) tries to overwrite Detail Entry fields while saving his own.
        $this->actingAs($this->harsh)->put(route('admin.leads.update', $lead), array_merge($this->bankPayload(), [
            'name' => 'Hacked Name',
            'date_of_birth' => '1950-01-01',
        ]))->assertRedirect();

        $fresh = $lead->fresh();
        $this->assertSame('Tamper Lead', $fresh->name);
        $this->assertSame('1990-01-01', $fresh->date_of_birth?->format('Y-m-d'));
        $this->assertSame('Surat Enterprises', $fresh->business_name);

        // Direct URLs for another role's tabs are refused.
        $this->actingAs($this->harsh)->post(route('admin.leads.cma.generate', $lead))->assertForbidden();
        $this->actingAs($this->harsh)->get(route('admin.leads.cma.download', $lead))->assertForbidden();
        $this->actingAs($this->harsh)->get(route('admin.leads.inspection-sheet.pdf', $lead))->assertForbidden();
        // And Mitesh can no longer write anything once it has left Detail Entry.
        $this->actingAs($this->mitesh)->put(route('admin.leads.update', $lead), $this->detailPayload('Tamper Lead'))->assertForbidden();
    }

    // -------------------------------------------------------------------------
    // SCENARIO 10: Full chain Detail Entry → Bank Processing → Report Generation → done
    // -------------------------------------------------------------------------
    public function test_scenario_10_full_chain_with_a_countdown_per_role_until_complete(): void
    {
        $lead = $this->createLead($this->mitesh, $this->detailPayload('E2E Complete Lead', '+919825100001'));
        $this->everyTabComplete();

        // Detail Entry takes 3 days — one day late on its 2-day deadline.
        Carbon::setTestNow(now()->addDays(3));
        $this->submit($this->mitesh, $lead)->assertSessionHas('success');
        $this->assertDeadlineNear($lead->fresh()->deadline, now()->addDays(3));

        // Bank Processing submits from its Edit page (saves the form first).
        Carbon::setTestNow(now()->addDay());
        $this->actingAs($this->harsh)->put(route('admin.leads.update', $lead), array_merge($this->bankPayload(), [
            'workflow_action' => 'submit', 'submit_role_id' => $this->bankProcessing->id,
        ]))->assertSessionHas('success');
        $atReports = $lead->fresh();
        $this->assertSame('Surat Enterprises', $atReports->business_name);
        $this->assertSame($this->reportGeneration->id, $atReports->current_role_id);
        $this->assertDeadlineNear($atReports->deadline, now()->addDays(5));

        // Last role: submitting completes the workflow.
        $this->actingAs($this->rahul)->get(route('admin.leads.edit', $lead))->assertSee('Save &amp; Complete', false);
        $this->submit($this->rahul, $lead)->assertSessionHas('success');
        $done = $lead->fresh();
        $this->assertNotNull($done->workflow_completed_at);
        $this->assertNull($done->current_role_id);
        $this->assertNull($done->deadline);

        $this->assertSame(
            ['assigned', 'assigned', 'assigned', 'transferred', 'transferred', 'completed'],
            $done->transfers()->orderBy('id')->pluck('action')->all()
        );
        $this->actingAs($this->admin)->get(route('admin.leads.show', $done))
            ->assertSee('All roles done')->assertSee('Late by')->assertSee('On time');

        Carbon::setTestNow();
    }

    // -------------------------------------------------------------------------
    // SCENARIO 11: Rough Lead conversion — team picked, lead starts with Detail Entry
    // -------------------------------------------------------------------------
    public function test_scenario_11_rough_lead_conversion_picks_the_team_and_starts_detail_entry(): void
    {
        $this->admin->givePermissionTo('rough_leads.convert');
        $rough = RoughLead::factory()->create(['full_name' => 'Rough Customer', 'mobile_number' => '9825099990']);

        $this->actingAs($this->admin)->get(route('admin.rough-leads.convert.form', $rough))->assertOk()
            ->assertSee('Assign Employees')->assertSee('Detail Entry')->assertSee('Priya Detail')->assertSee('Kiran Bank');

        $this->actingAs($this->admin)->post(route('admin.rough-leads.convert', $rough), [
            'role_assignments' => $this->team($this->priya, $this->kiran, $this->neha),
        ])->assertRedirect(route('admin.rough-leads.show', $rough))->assertSessionHas('success');

        $lead = Lead::findOrFail($rough->fresh()->converted_lead_id);
        $this->assertSame($this->detailEntry->id, $lead->current_role_id);
        $this->assertDeadlineNear($lead->deadline, now()->addDays(2));
        $this->actingAs($this->priya)->get(route('admin.leads.edit', $lead))->assertOk()->assertSee('id="kyc-tab"', false);
        $this->actingAs($this->kiran)->get(route('admin.leads.edit', $lead))->assertForbidden();
    }

    // -------------------------------------------------------------------------
    // SCENARIO 12: Next role has nobody assigned → the least-busy employee of that role gets it
    // -------------------------------------------------------------------------
    public function test_scenario_12_submit_auto_assigns_the_least_busy_employee_when_the_next_role_has_none(): void
    {
        // Harsh already holds an open lead in Bank Processing; Kiran holds none.
        $this->createLead($this->mitesh, $this->detailPayload('S12 Busy', '+919825120002', $this->team($this->mitesh, $this->harsh, $this->rahul)));
        $lead = $this->createLead($this->mitesh, $this->detailPayload('S12 No Bank', '+919825120001'));
        $lead->roleAssignments()->where('role_id', $this->bankProcessing->id)->delete();

        $this->submit($this->mitesh, $lead)->assertSessionHas('success');

        $fresh = $lead->fresh();
        $this->assertSame($this->bankProcessing->id, $fresh->current_role_id);
        $this->assertSame($this->kiran->id, $fresh->roleAssignments()->where('role_id', $this->bankProcessing->id)->value('user_id'));
        $this->assertDatabaseHas('lead_transfers', [
            'lead_id' => $lead->id, 'action' => 'assigned', 'to_user_id' => $this->kiran->id,
        ]);
        $this->assertDatabaseHas('lead_transfers', [
            'lead_id' => $lead->id, 'action' => 'transferred', 'to_user_id' => $this->kiran->id,
        ]);
    }

    public function test_scenario_12b_inactive_assignee_is_replaced_and_empty_role_still_blocks(): void
    {
        $lead = $this->createLead($this->mitesh, $this->detailPayload('S12b Lead', '+919825120003'));

        // Harsh (assigned) leaves and Kiran is the only Bank Processing user left → Kiran takes it.
        $this->harsh->update(['status' => 'inactive']);
        $this->submit($this->mitesh, $lead)->assertSessionHas('success');
        $this->assertSame($this->kiran->id, $lead->fresh()->roleAssignments()->where('role_id', $this->bankProcessing->id)->value('user_id'));

        // Nobody active in Bank Processing at all → the submit waits, the lead stays where it is.
        $other = $this->createLead($this->mitesh, $this->detailPayload('S12b Empty', '+919825120004', $this->team($this->mitesh, $this->kiran, $this->rahul)));
        $this->kiran->update(['status' => 'inactive']);
        $this->submit($this->mitesh, $other)->assertSessionHas('error');
        $this->assertStringContainsString('Bank Processing has no active employee', session('error'));
        $this->assertSame($this->detailEntry->id, $other->fresh()->current_role_id);
    }

    // -------------------------------------------------------------------------
    // SCENARIO 13: Dashboards track each role's countdown
    // -------------------------------------------------------------------------
    public function test_scenario_13_user_and_admin_dashboards_track_the_role_deadlines(): void
    {
        $lead = $this->createLead($this->mitesh, $this->detailPayload('Dash Lead', '+919825130001'));

        // Mitesh's dashboard lists it, with his deadline in the upcoming-deadlines widget; Harsh's doesn't yet.
        $mitesh = $this->actingAs($this->mitesh)->get(route('dashboard'))->assertOk()->assertSee('Dash Lead');
        $this->assertTrue($mitesh->viewData('tableLeads')->contains('id', $lead->id));
        $this->assertTrue($mitesh->viewData('upcoming7DaysLeads')->contains('id', $lead->id));
        $this->actingAs($this->harsh)->get(route('dashboard'))->assertOk()->assertDontSee('Dash Lead');

        // Admin sees it under Role Deadlines with Detail Entry and Mitesh.
        $this->actingAs($this->admin)->get(route('dashboard'))->assertOk()
            ->assertSee('Role Deadlines')->assertSee('Dash Lead')->assertSee('Mitesh Detail')->assertSee('data-deadline=', false);

        $this->submit($this->mitesh, $lead);
        $this->flushSession();
        $harsh = $this->actingAs($this->harsh)->get(route('dashboard'))->assertOk()->assertSee('Dash Lead');
        $this->assertTrue($harsh->viewData('tableLeads')->contains('id', $lead->id));
        // Off Mitesh's lead list (his own "submitted" entry may still show under Recent Activity).
        $this->assertFalse($this->actingAs($this->mitesh)->get(route('dashboard'))->viewData('tableLeads')->contains('id', $lead->id));
    }

    // -------------------------------------------------------------------------
    // SCENARIO 14: What happens after a 2-day due date passes
    // -------------------------------------------------------------------------
    public function test_scenario_14_what_happens_after_2_day_due_date_passes(): void
    {
        $lead = $this->createLead($this->mitesh, $this->detailPayload('Overdue 2D Lead', '+919825140001'));
        $originalDeadline = $lead->deadline->copy();
        $this->assertDeadlineNear($originalDeadline, now()->addDays(2));

        // 2 days and 3 hours pass without submitting.
        Carbon::setTestNow(now()->addDays(2)->addHours(3));

        // 1. Lead is NOT locked or auto-reassigned: Mitesh still owns it and can edit.
        $this->assertSame($this->detailEntry->id, $lead->fresh()->current_role_id);
        $this->actingAs($this->mitesh)->get(route('admin.leads.edit', $lead))->assertOk();

        // 2. Leads list & Pendency list show "Overdue by 3h 0m" in red badge, and filtering Pendency
        //    by the currently assigned employee (Mitesh) finds the lead (while Harsh does not yet).
        $this->actingAs($this->admin)->get(route('admin.leads.index'))->assertOk()
            ->assertSee('Overdue by 3h 0m');
        $this->actingAs($this->admin)->get(route('admin.pendency.index', ['assigned_employee_id' => $this->mitesh->id]))->assertOk()
            ->assertSee('Overdue 2D Lead')
            ->assertSee('Overdue by 3h 0m');
        $this->actingAs($this->admin)->get(route('admin.pendency.index', ['assigned_employee_id' => $this->harsh->id]))->assertOk()
            ->assertDontSee('Overdue 2D Lead');

        // 3. Employee dashboard & Admin dashboard both flag it as Overdue.
        $miteshDash = $this->actingAs($this->mitesh)->get(route('dashboard'))->assertOk();
        $this->assertSame(1, $miteshDash->viewData('leadStats')['overdue_leads']);
        $this->assertTrue($miteshDash->viewData('overdueLeads')->contains('id', $lead->id));

        $adminDash = $this->actingAs($this->admin)->get(route('dashboard'))->assertOk();
        $detailSummary = $adminDash->viewData('roleDeadlineSummary')->firstWhere('role.id', $this->detailEntry->id);
        $this->assertSame(1, $detailSummary->overdue);

        // 4. Mitesh can still submit late: it hands over to Harsh (Bank Processing) with a fresh 3-day SLA,
        //    and the audit history permanently records "Late by 3 hours".
        $this->submit($this->mitesh, $lead)->assertSessionHas('success');
        $fresh = $lead->fresh();
        $this->assertSame($this->bankProcessing->id, $fresh->current_role_id);
        $this->assertDeadlineNear($fresh->deadline, now()->addDays(3));

        $this->actingAs($this->admin)->get(route('admin.leads.show', $fresh))->assertOk()
            ->assertSee('Late by 3 hours');

        Carbon::setTestNow();
    }
}
