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
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * Temporary send-back, with the agreed role setup:
 *
 *   Step 1  Detail Entry     (Mitesh)  2 days  Details Sheet, Pre Sanction, Application Form, Documents, Opinion Report
 *   Step 2  Bank Processing  (Harsh)   1 day   Stock Statement, CMA, DPR (Bank / Business / Loan Details)
 *                                              — may send the lead back to Detail Entry for 1–12 hours.
 *
 * Tab completeness has its own tests; here every tab counts as complete so the flow is what's tested.
 */
class LeadSendBackTest extends TestCase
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
        Carbon::setTestNow('2026-12-09 10:00:00');

        $this->admin = User::factory()->create(['status' => 'active', 'name' => 'Admin User']);
        $this->admin->assignRole('Admin');
        $this->product = LoanProduct::firstOrCreate(['code' => 'BL'], ['name' => 'Business Loan', 'status' => 'active']);

        $this->detailEntry = $this->createRole('Detail Entry', 1, 2, ['details_sheet', 'bank_loan', 'application_form', 'documents', 'or']);
        $this->bankProcessing = $this->createRole('Bank Processing', 2, 1, [
            'sbi_stock_statement', 'cma', 'dpr', 'bank_details', 'business_details', 'loan_details',
        ], sendBack: true);

        $this->mitesh = $this->staff('Mitesh Detail', $this->detailEntry);
        $this->harsh = $this->staff('Harsh Bank', $this->bankProcessing);

        $this->partialMock(LeadWorkflow::class, fn ($mock) => $mock->shouldReceive('incompleteTabs')->andReturn([]));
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

    /** A lead created by the Admin, already submitted by Detail Entry — now with Bank Processing. */
    private function leadWithBankProcessing(): Lead
    {
        $this->actingAs($this->admin)->post(route('admin.leads.store'), [
            'name' => 'Shree Textiles', 'mobile_number' => '+919825000001', 'loan_product_id' => $this->product->id, 'status' => 'new',
            'role_assignments' => [$this->detailEntry->id => $this->mitesh->id, $this->bankProcessing->id => $this->harsh->id],
        ])->assertSessionHasNoErrors();
        $lead = Lead::firstOrFail();

        $this->actingAs($this->mitesh)->post(route('admin.leads.submit-role', $lead), ['submit_role_id' => $this->detailEntry->id])
            ->assertSessionHasNoErrors();

        $lead->refresh();
        $this->assertSame($this->bankProcessing->id, $lead->current_role_id);
        $this->assertEquals(now()->addDay(), $lead->deadline, 'Bank Processing gets 1 day');

        return $lead;
    }

    private function sendBack(Lead $lead, User $as, array $overrides = [])
    {
        return $this->actingAs($as)->post(route('admin.leads.send-back', $lead), array_merge([
            'send_back_role_id' => $this->detailEntry->id,
            'send_back_hours' => 4,
            'send_back_remarks' => 'Stock figures do not match the Details Sheet',
            'submit_role_id' => $this->bankProcessing->id,
        ], $overrides));
    }

    public function test_role_form_saves_the_send_back_option(): void
    {
        $this->assertTrue($this->bankProcessing->allow_send_back);
        $this->assertFalse($this->detailEntry->allow_send_back);

        $this->actingAs($this->admin)->get(route('admin.roles.edit', $this->bankProcessing))
            ->assertOk()
            ->assertSee('Can send a lead back to earlier roles');
    }

    public function test_full_send_back_and_return_flow(): void
    {
        $lead = $this->leadWithBankProcessing();
        $bankDeadline = $lead->deadline->copy(); // 11 Dec... (+1 day)

        // Harsh sees the option on the lead.
        $this->actingAs($this->harsh)->get(route('admin.leads.show', $lead))
            ->assertOk()
            ->assertSee('Send Back Temporarily')
            ->assertSee('Detail Entry — Mitesh Detail');

        // 3 hours into Bank Processing's day, Harsh sends it back for 4 hours.
        Carbon::setTestNow(now()->addHours(3));
        $this->sendBack($lead, $this->harsh)->assertRedirect(route('admin.leads.index'));

        $lead->refresh();
        $this->assertSame($this->detailEntry->id, $lead->current_role_id);
        $this->assertSame($this->bankProcessing->id, $lead->send_back_role_id);
        $this->assertEquals(now()->addHours(4), $lead->deadline, 'Detail Entry gets the 4 hours chosen');

        // Harsh can't open it while it is away; Mitesh can, with the reason and the Return button.
        $this->actingAs($this->harsh)->get(route('admin.leads.show', $lead))->assertForbidden();
        $this->actingAs($this->mitesh)->get(route('admin.leads.show', $lead))
            ->assertOk()
            ->assertSee('Temporarily sent back')
            ->assertSee('Stock figures do not match the Details Sheet')
            ->assertDontSee('Send Back Temporarily');
        // The Return button is on the Edit page's step bar (last tab).
        $this->actingAs($this->mitesh)->get(route('admin.leads.edit', $lead))
            ->assertOk()
            ->assertSee('Save &amp; Return to Bank Processing', false);

        // Mitesh fixes it in 2 hours and returns it.
        Carbon::setTestNow(now()->addHours(2));
        $this->actingAs($this->mitesh)->post(route('admin.leads.submit-role', $lead), ['submit_role_id' => $this->detailEntry->id])
            ->assertSessionHas('success', fn ($m) => str_contains($m, 'returned to Harsh Bank'));

        $lead->refresh();
        $this->assertSame($this->bankProcessing->id, $lead->current_role_id);
        $this->assertNull($lead->send_back_role_id);
        $this->assertEquals($bankDeadline->copy()->addHours(2), $lead->deadline, "Bank Processing's deadline is pushed out by the 2 hours away");

        $this->actingAs($this->harsh)->get(route('admin.leads.show', $lead))->assertOk();

        // History: sent back + returned on time.
        $actions = $lead->transfers()->orderBy('id')->pluck('action')->all();
        $this->assertContains(LeadTransfer::ACTION_SENT_BACK, $actions);
        $returned = $lead->transfers()->where('action', LeadTransfer::ACTION_RETURNED)->firstOrFail();
        $this->assertTrue($returned->transferred_at->lte($returned->due_at), 'Returned within the 4 hours');
        $this->assertSame('Detail Entry', $returned->from_role_name);
        $this->assertSame('Bank Processing', $returned->to_role_name);

        // Back with Bank Processing, the normal submit goes on (here: last role → complete).
        $this->actingAs($this->harsh)->post(route('admin.leads.submit-role', $lead), ['submit_role_id' => $this->bankProcessing->id]);
        $this->assertNotNull($lead->fresh()->workflow_completed_at);
    }

    public function test_returning_after_the_hours_is_recorded_as_late(): void
    {
        $lead = $this->leadWithBankProcessing();
        $this->sendBack($lead, $this->harsh, ['send_back_hours' => 1]);

        Carbon::setTestNow(now()->addHours(3));
        $this->actingAs($this->mitesh)->post(route('admin.leads.submit-role', $lead), ['submit_role_id' => $this->detailEntry->id]);

        $returned = $lead->transfers()->where('action', LeadTransfer::ACTION_RETURNED)->firstOrFail();
        $this->assertTrue($returned->transferred_at->gt($returned->due_at));
    }

    public function test_hours_must_be_between_1_and_12_and_a_reason_is_required(): void
    {
        $lead = $this->leadWithBankProcessing();

        $this->sendBack($lead, $this->harsh, ['send_back_hours' => 13])->assertSessionHasErrors('send_back_hours');
        $this->sendBack($lead, $this->harsh, ['send_back_hours' => 0])->assertSessionHasErrors('send_back_hours');
        $this->sendBack($lead, $this->harsh, ['send_back_remarks' => ''])->assertSessionHasErrors('send_back_remarks');

        $this->assertSame($this->bankProcessing->id, $lead->fresh()->current_role_id);
    }

    public function test_only_roles_allowed_to_and_only_to_earlier_roles(): void
    {
        $lead = $this->leadWithBankProcessing();
        $this->bankProcessing->update(['allow_send_back' => false]);
        app()->forgetInstance(LeadWorkflow::class);
        $this->partialMock(LeadWorkflow::class, fn ($mock) => $mock->shouldReceive('incompleteTabs')->andReturn([]));

        $this->actingAs($this->harsh)->get(route('admin.leads.show', $lead))->assertDontSee('Send Back Temporarily');
        $this->sendBack($lead, $this->harsh)->assertSessionHas('error');
        $this->assertSame($this->bankProcessing->id, $lead->fresh()->current_role_id);
    }

    public function test_a_sent_back_lead_cannot_be_sent_back_again_and_the_first_role_has_no_option(): void
    {
        $lead = $this->leadWithBankProcessing();
        $this->sendBack($lead, $this->harsh);

        // Detail Entry is step 1 — nowhere earlier to send it.
        $this->actingAs($this->mitesh)->get(route('admin.leads.show', $lead))->assertDontSee('Send Back Temporarily');
        $this->actingAs($this->mitesh)->post(route('admin.leads.send-back', $lead), [
            'send_back_role_id' => $this->detailEntry->id, 'send_back_hours' => 2, 'send_back_remarks' => 'x',
        ])->assertSessionHas('error');

        $this->assertSame(1, $lead->transfers()->where('action', LeadTransfer::ACTION_SENT_BACK)->count());
    }

    public function test_someone_else_cannot_send_it_back(): void
    {
        $lead = $this->leadWithBankProcessing();
        $other = $this->staff('Kiran Bank', $this->bankProcessing);

        $this->sendBack($lead, $other)->assertForbidden();
        $this->assertSame($this->bankProcessing->id, $lead->fresh()->current_role_id);
    }
}
