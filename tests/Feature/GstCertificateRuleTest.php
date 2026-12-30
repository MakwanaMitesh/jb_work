<?php

namespace Tests\Feature;

use App\Models\DocumentType;
use App\Models\Lead;
use App\Models\LeadDocument;
use App\Models\LoanProduct;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\DocumentTypeSeeder;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * GST Number sits on the Details Sheet. Once it is filled, the GST Certificate is a required
 * document: the Details Sheet role cannot transfer the lead until it is uploaded.
 */
class GstCertificateRuleTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private User $entry;
    private User $bank;
    private Role $detailEntry;
    private Role $bankProcessing;
    private LoanProduct $product;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([PermissionSeeder::class, RoleSeeder::class, DocumentTypeSeeder::class]);

        $this->admin = User::factory()->create(['status' => 'active']);
        $this->admin->assignRole('Admin');
        $this->product = LoanProduct::firstOrCreate(['code' => 'BL'], ['name' => 'Business Loan', 'status' => 'active']);

        // Only the Documents tab on step 1, so the GST rule alone decides whether it can transfer.
        $this->detailEntry = $this->createRole('Detail Entry', 1, ['details_sheet', 'documents']);
        $this->bankProcessing = $this->createRole('Bank Processing', 2, ['business_details']);
        $this->entry = $this->staff('Entry User', $this->detailEntry);
        $this->bank = $this->staff('Bank User', $this->bankProcessing);

        // The Details Sheet's own fields aren't what this test is about.
        $this->partialMock(\App\Services\PendencyService::class, function ($mock) {
            $mock->shouldReceive('forLead')->andReturn(['modules' => []]);
        });
    }

    private function createRole(string $name, int $step, array $tabs): Role
    {
        $this->actingAs($this->admin)->post(route('admin.roles.store'), [
            'name' => $name, 'lead_step' => $step, 'sla_days' => 2, 'lead_tabs' => $tabs, 'allow_send_back' => '0',
        ])->assertSessionHasNoErrors();

        return Role::findByName($name);
    }

    private function staff(string $name, Role $role): User
    {
        $user = User::factory()->create(['name' => $name, 'status' => 'active']);
        $user->assignRole($role);

        return $user;
    }

    private function createLead(array $extra = []): Lead
    {
        $this->actingAs($this->admin)->post(route('admin.leads.store'), array_merge([
            'name' => 'GST Lead', 'mobile_number' => '+919825000011', 'loan_product_id' => $this->product->id, 'status' => 'new',
            'role_assignments' => [$this->detailEntry->id => $this->entry->id, $this->bankProcessing->id => $this->bank->id],
        ], $extra))->assertSessionHasNoErrors();

        return Lead::firstOrFail();
    }

    private function transfer(Lead $lead, array $extra = [])
    {
        return $this->actingAs($this->entry)->put(route('admin.leads.update', $lead), array_merge([
            'name' => $lead->name, 'mobile_number' => $lead->mobile_number, 'loan_product_id' => $this->product->id, 'status' => 'new',
            'workflow_action' => 'submit', 'submit_role_id' => $this->detailEntry->id,
        ], $extra));
    }

    private function upload(Lead $lead, DocumentType $type, ?string $side = null): void
    {
        LeadDocument::create([
            'lead_id' => $lead->id, 'document_type_id' => $type->id, 'side' => $side,
            'file_path' => "lead-documents/{$type->code}.pdf", 'original_name' => "{$type->code}.pdf", 'mime_type' => 'application/pdf', 'file_size' => 10,
        ]);
    }

    /** Every document the Document Master marks Required (both sides where it has two). */
    private function uploadRequiredDocuments(Lead $lead): void
    {
        foreach (DocumentType::where('is_required', true)->get() as $type) {
            $type->has_front_back ? [$this->upload($lead, $type, 'front'), $this->upload($lead, $type, 'back')] : $this->upload($lead, $type);
        }
    }

    private function uploadGstCertificate(Lead $lead): void
    {
        $this->upload($lead, DocumentType::where('code', 'gst_certificate')->firstOrFail());
    }

    public function test_gst_number_is_on_the_details_sheet_and_read_only_in_business_details(): void
    {
        $page = $this->actingAs($this->admin)->get(route('admin.leads.create'))->assertOk();

        $page->assertSee('name="gst_number"', false)->assertSee('data-gst-number', false)
            ->assertSee('id="gst_number_display"', false)
            ->assertSee('If filled, the GST Certificate must be uploaded in Documents before transfer.');
        $this->assertSame(1, substr_count($page->getContent(), 'name="gst_number"'), 'only one input submits gst_number');
    }

    public function test_without_a_gst_number_the_lead_transfers_without_the_certificate(): void
    {
        $lead = $this->createLead();
        $this->uploadRequiredDocuments($lead);

        $this->transfer($lead)->assertSessionHas('success');
        $this->assertSame($this->bankProcessing->id, $lead->fresh()->current_role_id);
    }

    public function test_a_gst_number_blocks_the_transfer_until_the_certificate_is_uploaded(): void
    {
        $lead = $this->createLead(['gst_number' => '24ABCDE1234F1Z5']);
        $this->uploadRequiredDocuments($lead);
        $this->assertSame('24ABCDE1234F1Z5', $lead->gst_number);

        $this->actingAs($this->entry)->get(route('admin.leads.edit', $lead))->assertOk()
            ->assertSee('data-gst-required-badge', false);

        $this->transfer($lead, ['gst_number' => '24ABCDE1234F1Z5'])->assertSessionHas('error');
        $this->assertStringContainsString('Documents (upload GST Certificate)', session('error'));
        $this->assertSame($this->detailEntry->id, $lead->fresh()->current_role_id);

        $this->uploadGstCertificate($lead);
        $this->transfer($lead, ['gst_number' => '24ABCDE1234F1Z5'])->assertSessionHas('success');
        $this->assertSame($this->bankProcessing->id, $lead->fresh()->current_role_id);
    }

    public function test_gst_number_typed_on_the_transfer_save_counts_too(): void
    {
        $lead = $this->createLead();

        // Entered and transferred in one click: the save happens first, so the rule applies.
        $this->transfer($lead, ['gst_number' => '24ABCDE1234F1Z5'])->assertSessionHas('error');
        $this->assertSame('24ABCDE1234F1Z5', $lead->fresh()->gst_number);
        $this->assertSame($this->detailEntry->id, $lead->fresh()->current_role_id);
    }

    public function test_only_the_details_sheet_role_can_change_the_gst_number(): void
    {
        $lead = $this->createLead(['gst_number' => '24ABCDE1234F1Z5']);
        $this->uploadRequiredDocuments($lead);
        $this->uploadGstCertificate($lead);
        $this->transfer($lead, ['gst_number' => '24ABCDE1234F1Z5'])->assertSessionHas('success');

        // Bank Processing (Business Details) can't overwrite it.
        $this->actingAs($this->bank)->put(route('admin.leads.update', $lead), [
            'name' => $lead->name, 'mobile_number' => $lead->mobile_number, 'loan_product_id' => $this->product->id, 'status' => 'new',
            'gst_number' => '99ZZZZZ9999Z9Z9',
        ]);
        $this->assertSame('24ABCDE1234F1Z5', $lead->fresh()->gst_number);
    }

    public function test_only_six_documents_are_optional(): void
    {
        $this->assertEqualsCanonicalizing(
            ['caste_certificate', 'cma_report', 'gst_certificate', 'machinery_photos', 'project_report', 'ration_card'],
            DocumentType::where('is_required', false)->pluck('code')->all()
        );
        $this->assertSame(12, DocumentType::where('is_required', true)->count());
    }

    public function test_missing_required_documents_block_the_transfer_and_are_named(): void
    {
        $lead = $this->createLead();   // saving without documents is fine

        $this->transfer($lead)->assertSessionHas('error');
        $this->assertStringContainsString('Documents (upload Aadhaar Card, PAN Card', session('error'));
        $this->assertStringNotContainsString('Caste Certificate', session('error'));
        $this->assertSame($this->detailEntry->id, $lead->fresh()->current_role_id);

        $this->actingAs($this->entry)->get(route('admin.leads.edit', $lead))->assertOk()
            ->assertSee('Must be uploaded before the lead is transferred to the next role');
    }

    public function test_front_back_document_needs_both_sides(): void
    {
        $lead = $this->createLead();
        foreach (DocumentType::where('is_required', true)->where('code', '!=', 'aadhar_card')->get() as $type) {
            $this->upload($lead, $type);
        }
        $aadhaar = DocumentType::where('code', 'aadhar_card')->firstOrFail();
        $this->upload($lead, $aadhaar, 'front');

        $this->transfer($lead)->assertSessionHas('error');
        $this->assertStringContainsString('Documents (upload Aadhaar Card)', session('error'));

        $this->upload($lead, $aadhaar, 'back');
        $this->transfer($lead)->assertSessionHas('success');
        $this->assertSame($this->bankProcessing->id, $lead->fresh()->current_role_id);
    }
}
