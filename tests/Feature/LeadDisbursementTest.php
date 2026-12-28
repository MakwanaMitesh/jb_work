<?php

namespace Tests\Feature;

use App\Models\CustomerConstitution;
use App\Models\Lead;
use App\Models\LeadDisbursement;
use App\Models\LoanProduct;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class LeadDisbursementTest extends TestCase
{
    use RefreshDatabase;

    protected User $admin;
    protected LoanProduct $product;
    protected CustomerConstitution $constitution;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
        Storage::fake('public');

        $this->admin = User::factory()->create(['status' => 'active']);
        $this->admin->assignRole('Admin');

        $this->product = LoanProduct::create(['name' => 'DS Loan', 'code' => 'DS-'.uniqid(), 'status' => 'active']);
        $this->constitution = CustomerConstitution::create(['name' => 'Proprietorship', 'code' => 'P-'.uniqid(), 'status' => 'active']);
        \DB::table('loan_product_constitutions')->insert([
            'loan_product_id' => $this->product->id, 'constitution_id' => $this->constitution->id,
            'status' => 'active', 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function payload(array $overrides = []): array
    {
        return array_merge([
            'name' => 'Disbursement Lead',
            'mobile_number' => '+919876543210',
            'loan_product_id' => $this->product->id,
            'constitution_id' => $this->constitution->id,
            'email' => 'ds@example.com',
            'status' => 'new',
        ], $overrides);
    }

    private function row(array $overrides = []): array
    {
        return array_merge([
            'utr_number' => 'sbin124350012345',
            'disbursed_at' => '2026-12-14T15:30',
            'amount' => '250000.50',
            'vendor_name' => 'Shree Machines',
            'vendor_gst_number' => '24abcde1234f1z5',
        ], $overrides);
    }

    public function test_tab_renders_with_fields(): void
    {
        $this->actingAs($this->admin)->get(route('admin.leads.create'))
            ->assertOk()
            ->assertSee('id="disbursement-panel"', false)
            ->assertSee('name="disbursements[0][utr_number]"', false)
            ->assertSee('name="disbursements[0][vendor_gst_number]"', false)
            ->assertSee('name="disbursements[0][quotation]"', false)
            ->assertDontSee('Disbursement fields coming soon');
    }

    public function test_disbursements_are_saved_with_quotation_and_blank_rows_ignored(): void
    {
        $this->actingAs($this->admin)->post(route('admin.leads.store'), $this->payload([
            'disbursements_present' => 1,
            'disbursements' => [
                0 => $this->row(['quotation' => UploadedFile::fake()->create('quote.pdf', 100, 'application/pdf')]),
                1 => $this->row(['utr_number' => 'UTR2', 'amount' => '1000', 'vendor_gst_number' => '']),
                2 => ['utr_number' => '', 'disbursed_at' => '', 'amount' => '', 'vendor_name' => '', 'vendor_gst_number' => ''],
            ],
        ]))->assertSessionHasNoErrors()->assertRedirect(route('admin.leads.index'));

        $lead = Lead::where('email', 'ds@example.com')->firstOrFail();
        $this->assertSame(2, $lead->disbursements()->count());

        $first = $lead->disbursements()->where('utr_number', 'SBIN124350012345')->firstOrFail();
        $this->assertSame('24ABCDE1234F1Z5', $first->vendor_gst_number);
        $this->assertSame('250000.50', $first->amount);
        $this->assertSame('2026-12-14 15:30', $first->disbursed_at->format('Y-m-d H:i'));
        $this->assertSame('quote.pdf', $first->quotation_original_name);
        Storage::disk('public')->assertExists($first->quotation_path);

        $this->actingAs($this->admin)->get(route('admin.leads.edit', $lead))
            ->assertOk()
            ->assertSee('SBIN124350012345')
            ->assertSee('₹ 251,000.50') // total of both payments
            ->assertSee(route('admin.leads.disbursements.quotation', [$lead, $first, 'inline' => 1]), false);
    }

    public function test_required_fields_and_gst_format_are_validated(): void
    {
        $this->actingAs($this->admin)->post(route('admin.leads.store'), $this->payload([
            'disbursements' => [
                0 => ['vendor_name' => 'Only vendor'],
                1 => $this->row(['vendor_gst_number' => 'NOTAGSTIN123456']),
                2 => $this->row(['quotation' => UploadedFile::fake()->create('quote.exe', 10, 'application/octet-stream')]),
            ],
        ]))->assertSessionHasErrors([
            'disbursements.0.utr_number', 'disbursements.0.disbursed_at', 'disbursements.0.amount',
            'disbursements.1.vendor_gst_number', 'disbursements.2.quotation',
        ]);

        $this->assertDatabaseCount('lead_disbursements', 0);
    }

    public function test_update_edits_replaces_quotation_and_deletes_removed_rows(): void
    {
        $lead = Lead::create($this->payload());
        Storage::disk('public')->put('leads/q/old.pdf', 'x');
        $keep = LeadDisbursement::create($this->row(['lead_id' => $lead->id, 'disbursed_at' => '2026-12-01 10:00',
            'quotation_path' => 'leads/q/old.pdf', 'quotation_original_name' => 'old.pdf', 'quotation_mime_type' => 'application/pdf']));
        $drop = LeadDisbursement::create($this->row(['lead_id' => $lead->id, 'utr_number' => 'DROPME', 'disbursed_at' => '2026-12-02 10:00']));

        $this->actingAs($this->admin)->put(route('admin.leads.update', $lead), $this->payload([
            'disbursements_present' => 1,
            'disbursements' => [
                0 => $this->row(['id' => $keep->id, 'amount' => '999', 'quotation' => UploadedFile::fake()->image('new.jpg')]),
            ],
        ]))->assertSessionHasNoErrors();

        $this->assertModelMissing($drop);
        $keep->refresh();
        $this->assertSame('999.00', $keep->amount);
        $this->assertSame('new.jpg', $keep->quotation_original_name);
        Storage::disk('public')->assertMissing('leads/q/old.pdf');
        Storage::disk('public')->assertExists($keep->quotation_path);
    }

    public function test_without_present_marker_nothing_is_deleted(): void
    {
        $lead = Lead::create($this->payload());
        $row = LeadDisbursement::create($this->row(['lead_id' => $lead->id]));

        $this->actingAs($this->admin)->put(route('admin.leads.update', $lead), $this->payload())->assertSessionHasNoErrors();

        $this->assertModelExists($row);
    }

    public function test_remove_quotation_flag_deletes_the_file(): void
    {
        $lead = Lead::create($this->payload());
        Storage::disk('public')->put('leads/q/a.pdf', 'x');
        $row = LeadDisbursement::create($this->row(['lead_id' => $lead->id, 'quotation_path' => 'leads/q/a.pdf', 'quotation_original_name' => 'a.pdf']));

        $this->actingAs($this->admin)->put(route('admin.leads.update', $lead), $this->payload([
            'disbursements_present' => 1,
            'disbursements' => [0 => $this->row(['id' => $row->id, 'remove_quotation' => '1'])],
        ]))->assertSessionHasNoErrors();

        $this->assertNull($row->fresh()->quotation_path);
        Storage::disk('public')->assertMissing('leads/q/a.pdf');
    }

    public function test_quotation_preview_download_and_access(): void
    {
        $lead = Lead::create($this->payload());
        Storage::disk('public')->put('leads/q/b.pdf', '%PDF');
        $row = LeadDisbursement::create($this->row(['lead_id' => $lead->id, 'quotation_path' => 'leads/q/b.pdf',
            'quotation_original_name' => 'b.pdf', 'quotation_mime_type' => 'application/pdf']));

        $inline = $this->actingAs($this->admin)->get(route('admin.leads.disbursements.quotation', [$lead, $row, 'inline' => 1]))->assertOk();
        $this->assertStringContainsString('inline', (string) $inline->headers->get('content-disposition'));
        $this->actingAs($this->admin)->get(route('admin.leads.disbursements.quotation', [$lead, $row]))->assertDownload('b.pdf');

        $stranger = User::factory()->create(['status' => 'active']);
        $this->actingAs($stranger)->get(route('admin.leads.disbursements.quotation', [$lead, $row]))->assertForbidden();

        $other = Lead::create($this->payload(['email' => 'other@example.com']));
        $this->actingAs($this->admin)->get(route('admin.leads.disbursements.quotation', [$other, $row]))->assertNotFound();
    }
}
