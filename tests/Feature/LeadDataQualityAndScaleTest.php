<?php

namespace Tests\Feature;

use App\Models\Lead;
use App\Models\LeadQuery;
use App\Models\LoanProduct;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Lists that page on the server and don't grow in queries per lead; format checks (Aadhaar, PAN,
 * GST, IFSC), numeric amounts, one lead in progress per mobile number, encrypted portal passwords,
 * and delete-with-reason / restore.
 */
class LeadDataQualityAndScaleTest extends TestCase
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

    private function payload(array $extra = []): array
    {
        return array_merge(['name' => 'Ravi Patel', 'mobile_number' => '9876501234', 'loan_product_id' => $this->product->id, 'status' => 'new'], $extra);
    }

    private function makeLeads(int $n): void
    {
        for ($i = 1; $i <= $n; $i++) {
            Lead::create(['name' => "Lead {$i}", 'mobile_number' => '98000' . str_pad((string) $i, 5, '0', STR_PAD_LEFT), 'loan_product_id' => $this->product->id, 'status' => 'new']);
        }
    }

    private function queriesFor(string $url): int
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->actingAs($this->admin)->get($url)->assertOk();
        $count = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $count;
    }

    // ---- performance --------------------------------------------------------

    public function test_leads_list_pages_on_the_server_and_filters_by_id(): void
    {
        $this->makeLeads(30);

        $page1 = $this->actingAs($this->admin)->get(route('admin.leads.index'))->assertOk();
        $this->assertSame(25, $page1->viewData('leads')->count(), '25 per page by default');
        $this->assertSame(30, $page1->viewData('leads')->total());

        $this->actingAs($this->admin)->get(route('admin.leads.index', ['page' => 2]))->assertOk()
            ->assertViewHas('leads', fn ($p) => $p->count() === 5);

        $this->actingAs($this->admin)->get(route('admin.leads.index', ['search' => 'Lead 17']))->assertOk()
            ->assertSee('Lead 17')->assertDontSee('Lead 18');
        $this->actingAs($this->admin)->get(route('admin.leads.index', ['loan_product_id' => $this->product->id + 99]))->assertOk()
            ->assertViewHas('leads', fn ($p) => $p->total() === 0);
    }

    public function test_pendency_and_query_pages_do_not_query_once_per_lead(): void
    {
        $this->makeLeads(5);
        $few = $this->queriesFor(route('admin.pendency.index'));
        for ($i = 6; $i <= 25; $i++) {
            Lead::create(['name' => "Lead {$i}", 'mobile_number' => '98100' . str_pad((string) $i, 5, '0', STR_PAD_LEFT), 'loan_product_id' => $this->product->id, 'status' => 'new']);
        }
        $many = $this->queriesFor(route('admin.pendency.index'));

        $this->assertLessThanOrEqual($few + 2, $many, "Pendency: {$few} queries for 5 leads but {$many} for 25");

        $this->actingAs($this->admin)->get(route('admin.pendency.index', ['per_page' => 10]))->assertOk()
            ->assertViewHas('summaries', fn ($p) => $p->count() === 10 && $p->total() === 25)
            ->assertViewHas('totalPendingItems', fn ($n) => $n > 0);
    }

    // ---- formats & amounts --------------------------------------------------

    public function test_identity_and_bank_formats_are_checked(): void
    {
        $this->actingAs($this->admin)->post(route('admin.leads.store'), $this->payload([
            'aadhar_card' => '1234 5678', 'pan_card' => 'ABC123', 'gst_number' => '307',
            'bank_details' => [['ifsc_code' => 'SBIN1234']],
            'required_loan_amount' => '5 lakh',
        ]))->assertSessionHasErrors(['aadhar_card', 'pan_card', 'gst_number', 'bank_details.0.ifsc_code', 'required_loan_amount']);

        $this->actingAs($this->admin)->post(route('admin.leads.store'), $this->payload([
            'aadhar_card' => '1234 5678 9012', 'pan_card' => 'abcde1234f', 'gst_number' => '24abcde1234f1z5',
            'bank_details' => [['ifsc_code' => 'sbin0001234']],
            'required_loan_amount' => '₹ 1,00,000', 'cc_amount' => '5,00,000.50',
            'current_loans' => [['loan_amount' => '2,50,000', 'emi' => '5,000']],
        ]))->assertSessionHasNoErrors();

        $lead = Lead::firstOrFail();
        $this->assertSame('123456789012', $lead->aadhar_card);
        $this->assertSame('ABCDE1234F', $lead->pan_card);
        $this->assertSame('24ABCDE1234F1Z5', $lead->gst_number);
        $this->assertSame('SBIN0001234', $lead->bank_details[0]['ifsc_code']);
        $this->assertSame('100000', $lead->required_loan_amount);
        $this->assertSame('500000.50', $lead->cc_amount);
        $this->assertSame('250000', $lead->current_loans[0]['loan_amount']);
    }

    public function test_old_values_saved_before_the_rules_do_not_block_other_edits(): void
    {
        $lead = Lead::create($this->payload(['pan_card' => 'OLD-PAN', 'required_loan_amount' => '1 lakh']));

        // Re-submitting the same old values (e.g. another tab is saved) is fine…
        $this->actingAs($this->admin)->put(route('admin.leads.update', $lead), $this->payload([
            'name' => 'Ravi P', 'pan_card' => 'OLD-PAN', 'required_loan_amount' => '1 lakh',
        ]))->assertSessionHasNoErrors();
        $this->assertSame('Ravi P', $lead->fresh()->name);

        // …but changing them must use the right format.
        $this->actingAs($this->admin)->put(route('admin.leads.update', $lead), $this->payload(['pan_card' => 'NEW-PAN']))
            ->assertSessionHasErrors('pan_card');
    }

    // ---- duplicates ---------------------------------------------------------

    public function test_one_lead_in_progress_per_mobile_number(): void
    {
        $first = Lead::create($this->payload(['mobile_number' => '+919876501234']));

        $this->actingAs($this->admin)->post(route('admin.leads.store'), $this->payload(['name' => 'Copy', 'mobile_number' => '9876501234']))
            ->assertSessionHasErrors(['mobile_number' => 'A lead with this mobile number is already in progress: Ravi Patel (Lead #' . $first->id . '). Open that lead instead, or close it first.']);

        // Editing the lead itself is not a duplicate.
        $this->actingAs($this->admin)->put(route('admin.leads.update', $first), $this->payload(['mobile_number' => '+919876501234']))
            ->assertSessionHasNoErrors();

        // Once the first lead is closed, the customer can come back.
        $first->update(['status' => Lead::STATUS_REJECTED]);
        $this->actingAs($this->admin)->post(route('admin.leads.store'), $this->payload(['name' => 'Second Loan']))
            ->assertSessionHasNoErrors();
    }

    // ---- passwords ----------------------------------------------------------

    public function test_portal_passwords_are_encrypted_and_hidden(): void
    {
        $this->actingAs($this->admin)->post(route('admin.leads.store'), $this->payload([
            'itr_password' => 'Itr@Secret1', 'gst_password' => 'Gst@Secret2',
        ]))->assertSessionHasNoErrors();

        $lead = Lead::firstOrFail();
        $raw = DB::table('leads')->where('id', $lead->id)->first();
        $this->assertStringNotContainsString('Itr@Secret1', $raw->itr_password);
        $this->assertStringNotContainsString('Gst@Secret2', $raw->gst_password);
        $this->assertSame('Itr@Secret1', $lead->itr_password);

        $this->actingAs($this->admin)->get(route('admin.leads.edit', $lead))->assertOk()
            ->assertSee('type="password" name="itr_password"', false);

        // A value stored before encryption is still readable.
        DB::table('leads')->where('id', $lead->id)->update(['gst_password' => 'plain-old']);
        $this->assertSame('plain-old', $lead->fresh()->gst_password);
    }

    // ---- delete / restore ---------------------------------------------------

    public function test_delete_needs_a_reason_hides_queries_and_can_be_restored(): void
    {
        $lead = Lead::create($this->payload());
        LeadQuery::create(['lead_id' => $lead->id, 'module' => 'details_sheet', 'description' => 'Fix name', 'status' => LeadQuery::STATUS_OPEN, 'raised_by' => $this->admin->id]);

        $this->actingAs($this->admin)->delete(route('admin.leads.destroy', $lead), ['delete_reason' => 'x'])
            ->assertSessionHasErrors('delete_reason');

        $this->actingAs($this->admin)->delete(route('admin.leads.destroy', $lead), ['delete_reason' => 'Customer not interested'])
            ->assertRedirect(route('admin.leads.index'));

        $this->assertSame(0, app(\App\Services\LeadQueryService::class)->navInfo($this->admin)['count'], "a deleted lead's queries are not counted");
        $this->assertSame(1, LeadQuery::count(), 'but they are kept');

        $this->actingAs($this->admin)->get(route('admin.leads.deleted'))->assertOk()
            ->assertSee('Ravi Patel')->assertSee('Customer not interested');

        $this->actingAs($this->admin)->post(route('admin.leads.restore', $lead->id))->assertRedirect(route('admin.leads.show', $lead));
        $this->assertNotSoftDeleted('leads', ['id' => $lead->id]);
        $this->assertSame(1, app(\App\Services\LeadQueryService::class)->navInfo($this->admin)['count']);
    }
}
