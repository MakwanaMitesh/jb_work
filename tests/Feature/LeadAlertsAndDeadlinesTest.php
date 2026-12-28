<?php

namespace Tests\Feature;

use App\Models\Lead;
use App\Models\LeadRoleAssignment;
use App\Models\LoanProduct;
use App\Models\Role;
use App\Models\User;
use App\Notifications\LeadAlert;
use App\Services\LeadWorkflow;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * Alerts (topbar bell), the deadline checker (expired send-backs return, overdue alerts), status
 * following the workflow, and leads handed off when an employee is deactivated or deleted.
 *
 *   Step 1  Detail Entry     (Mitesh, Priya)  2 days
 *   Step 2  Bank Processing  (Harsh)          1 day, may send back to Detail Entry
 */
class LeadAlertsAndDeadlinesTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private User $mitesh;
    private User $priya;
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

        $this->detailEntry = $this->createRole('Detail Entry', 1, 2, ['details_sheet', 'bank_loan']);
        $this->bankProcessing = $this->createRole('Bank Processing', 2, 1, ['bank_details', 'loan_details'], sendBack: true);

        $this->mitesh = $this->staff('Mitesh Detail', $this->detailEntry);
        $this->priya = $this->staff('Priya Detail', $this->detailEntry);
        $this->harsh = $this->staff('Harsh Bank', $this->bankProcessing);

        // Tab completeness has its own tests: here every tab counts as complete.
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

    private function newLead(string $status = 'new'): Lead
    {
        $this->actingAs($this->admin)->post(route('admin.leads.store'), [
            'name' => 'Shree Textiles', 'mobile_number' => '+919825000001', 'loan_product_id' => $this->product->id, 'status' => $status,
            'role_assignments' => [$this->detailEntry->id => $this->mitesh->id, $this->bankProcessing->id => $this->harsh->id],
        ])->assertSessionHasNoErrors();

        return Lead::latest('id')->firstOrFail();
    }

    private function submitAs(User $user, Lead $lead, Role $role)
    {
        return $this->actingAs($user)->post(route('admin.leads.submit-role', $lead), ['submit_role_id' => $role->id]);
    }

    private function kinds(User $user): array
    {
        return $user->fresh()->notifications->map(fn ($n) => $n->data['kind'])->values()->all();
    }

    public function test_new_lead_and_transfer_alert_the_next_employee_and_status_follows(): void
    {
        $lead = $this->newLead();
        $this->assertSame([LeadAlert::KIND_ASSIGNED], $this->kinds($this->mitesh), 'Detail Entry hears about the new lead');
        $this->assertSame([], $this->kinds($this->harsh), 'Bank Processing hears nothing until it reaches them');

        $this->submitAs($this->mitesh, $lead, $this->detailEntry)->assertSessionHasNoErrors();
        $lead->refresh();

        $this->assertSame([LeadAlert::KIND_ASSIGNED], $this->kinds($this->harsh));
        $this->assertStringContainsString('Shree Textiles', $this->harsh->fresh()->notifications->first()->data['title']);
        $this->assertSame([LeadAlert::KIND_ASSIGNED], $this->kinds($this->mitesh), 'nobody is told about their own action');
        $this->assertSame(Lead::STATUS_IN_PROGRESS, $lead->status, 'New becomes In Progress once the lead moves on');

        $this->submitAs($this->harsh, $lead, $this->bankProcessing)->assertSessionHasNoErrors();
        $lead->refresh();
        $this->assertNotNull($lead->workflow_completed_at);
        $this->assertSame(Lead::STATUS_COMPLETED, $lead->status);
        $this->assertContains(LeadAlert::KIND_COMPLETED, $this->kinds($this->admin));
    }

    public function test_a_closed_status_is_kept_when_the_workflow_completes(): void
    {
        $lead = $this->newLead();
        $this->submitAs($this->mitesh, $lead, $this->detailEntry);
        $lead->update(['status' => Lead::STATUS_REJECTED]);
        $this->submitAs($this->harsh, $lead, $this->bankProcessing);

        $this->assertSame(Lead::STATUS_REJECTED, $lead->fresh()->status);
    }

    public function test_completed_cannot_be_chosen_by_hand_while_the_workflow_runs(): void
    {
        $this->actingAs($this->admin)->post(route('admin.leads.store'), [
            'name' => 'Too Early', 'mobile_number' => '+919825000009', 'loan_product_id' => $this->product->id, 'status' => 'completed',
            'role_assignments' => [$this->detailEntry->id => $this->mitesh->id, $this->bankProcessing->id => $this->harsh->id],
        ])->assertSessionHasErrors('status');

        $this->assertSame(0, Lead::count());
    }

    public function test_send_back_and_return_alert_both_sides(): void
    {
        $lead = $this->newLead();
        $this->submitAs($this->mitesh, $lead, $this->detailEntry);

        $this->actingAs($this->harsh)->post(route('admin.leads.send-back', $lead), [
            'send_back_role_id' => $this->detailEntry->id, 'send_back_hours' => 2,
            'send_back_remarks' => 'Fix the turnover', 'submit_role_id' => $this->bankProcessing->id,
        ])->assertSessionHasNoErrors();

        $this->assertContains(LeadAlert::KIND_SENT_BACK, $this->kinds($this->mitesh));

        $this->submitAs($this->mitesh, $lead, $this->detailEntry)->assertSessionHasNoErrors();
        $this->assertContains(LeadAlert::KIND_RETURNED, $this->kinds($this->harsh));
    }

    public function test_expired_send_back_returns_by_itself(): void
    {
        $lead = $this->newLead();
        $this->submitAs($this->mitesh, $lead, $this->detailEntry);
        $this->actingAs($this->harsh)->post(route('admin.leads.send-back', $lead), [
            'send_back_role_id' => $this->detailEntry->id, 'send_back_hours' => 2,
            'send_back_remarks' => 'Fix the turnover', 'submit_role_id' => $this->bankProcessing->id,
        ])->assertSessionHasNoErrors();

        // Not yet: still within the 2 hours.
        Carbon::setTestNow(now()->addHour());
        $this->artisan('leads:check-deadlines')->assertSuccessful();
        $this->assertSame($this->detailEntry->id, $lead->fresh()->current_role_id);

        Carbon::setTestNow(now()->addHours(2));
        $this->artisan('leads:check-deadlines')->assertSuccessful();

        $lead->refresh();
        $this->assertSame($this->bankProcessing->id, $lead->current_role_id, 'back with Bank Processing');
        $this->assertNull($lead->sent_back_at);
        $this->assertTrue($lead->deadline->isFuture(), 'Bank Processing has its remaining time again');
        $this->assertContains(LeadAlert::KIND_RETURNED, $this->kinds($this->harsh));
        $this->assertSame(0, $this->harsh->fresh()->notifications->where('data.kind', LeadAlert::KIND_OVERDUE)->count(), 'a returned lead is not overdue');
    }

    public function test_overdue_lead_alerts_holder_and_admins_once_per_deadline(): void
    {
        $lead = $this->newLead();
        Carbon::setTestNow(now()->addDays(3)); // Detail Entry had 2 days

        $this->artisan('leads:check-deadlines')->assertSuccessful();
        $this->artisan('leads:check-deadlines')->assertSuccessful();

        $this->assertSame(1, $this->mitesh->fresh()->notifications->where('data.kind', LeadAlert::KIND_OVERDUE)->count());
        $this->assertSame(1, $this->admin->fresh()->notifications->where('data.kind', LeadAlert::KIND_ESCALATION)->count());
        $this->assertEquals($lead->fresh()->deadline, $lead->fresh()->overdue_notified_for);

        // Moved on, and late again with Bank Processing: a new deadline, so a new alert.
        $this->submitAs($this->mitesh, $lead, $this->detailEntry);
        Carbon::setTestNow(now()->addDays(2));
        $this->artisan('leads:check-deadlines')->assertSuccessful();
        $this->assertSame(1, $this->harsh->fresh()->notifications->where('data.kind', LeadAlert::KIND_OVERDUE)->count());
        $this->assertSame(2, $this->admin->fresh()->notifications->where('data.kind', LeadAlert::KIND_ESCALATION)->count());
    }

    public function test_deactivating_an_employee_hands_their_leads_to_a_colleague(): void
    {
        $lead = $this->newLead();

        $this->actingAs($this->admin)->patch(route('admin.employees.toggle-status', $this->mitesh))
            ->assertSessionHas('success', fn ($msg) => str_contains($msg, '1 open lead(s) were reassigned'));

        $this->assertSame($this->priya->id, LeadRoleAssignment::where('lead_id', $lead->id)->where('role_id', $this->detailEntry->id)->value('user_id'));
        $this->assertContains(LeadAlert::KIND_REASSIGNED, $this->kinds($this->priya));
    }

    public function test_deleting_the_only_employee_of_a_role_warns_the_admin(): void
    {
        $lead = $this->newLead();

        $this->actingAs($this->admin)->delete(route('admin.employees.destroy', $this->harsh))
            ->assertSessionHas('success', fn ($msg) => str_contains($msg, 'No other active employee for: Shree Textiles (Bank Processing)'));

        $this->assertSame($this->harsh->id, LeadRoleAssignment::where('lead_id', $lead->id)->where('role_id', $this->bankProcessing->id)->value('user_id'));
    }

    public function test_the_bell_lists_marks_and_opens_alerts(): void
    {
        $lead = $this->newLead();

        $this->actingAs($this->mitesh)->get(route('admin.leads.index'))->assertOk()->assertSee('data-alert-badge', false);

        $feed = $this->actingAs($this->mitesh)->getJson(route('admin.notifications.feed'))->assertOk()->json();
        $this->assertSame(1, $feed['count']);
        $this->assertSame(LeadAlert::KIND_ASSIGNED, $feed['items'][0]['kind']);

        $this->actingAs($this->mitesh)->get($feed['items'][0]['open'])->assertRedirect(route('admin.leads.edit', $lead));
        $this->assertSame(0, $this->mitesh->fresh()->unreadNotifications()->count());

        // Someone else's alert can't be opened.
        $this->actingAs($this->harsh)->get($feed['items'][0]['open'])->assertNotFound();

        $this->submitAs($this->mitesh, $lead, $this->detailEntry);
        $this->actingAs($this->harsh)->postJson(route('admin.notifications.read-all'))->assertOk();
        $this->assertSame(0, $this->harsh->fresh()->unreadNotifications()->count());
    }
}
