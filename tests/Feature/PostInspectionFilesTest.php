<?php

namespace Tests\Feature;

use App\Models\CustomerConstitution;
use App\Models\Lead;
use App\Models\LeadTabFile;
use App\Models\LoanProduct;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class PostInspectionFilesTest extends TestCase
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

        $this->product = LoanProduct::create(['name' => 'PI Loan', 'code' => 'PI-'.uniqid(), 'status' => 'active']);
        $this->constitution = CustomerConstitution::create(['name' => 'Proprietorship', 'code' => 'P-'.uniqid(), 'status' => 'active']);
        \DB::table('loan_product_constitutions')->insert([
            'loan_product_id' => $this->product->id, 'constitution_id' => $this->constitution->id,
            'status' => 'active', 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function payload(array $overrides = []): array
    {
        return array_merge([
            'name' => 'Post Inspection Lead',
            'mobile_number' => '+919876543210',
            'loan_product_id' => $this->product->id,
            'constitution_id' => $this->constitution->id,
            'email' => 'pi@example.com',
            'status' => 'new',
        ], $overrides);
    }

    private function pdf(string $name): UploadedFile
    {
        return UploadedFile::fake()->create($name, 100, 'application/pdf');
    }

    public function test_tab_shows_the_four_upload_slots(): void
    {
        $page = $this->actingAs($this->admin)->get(route('admin.leads.create'))->assertOk();

        $page->assertSee('id="post-inspection-panel"', false)
            ->assertDontSee('Post Inspection fields coming soon');
        foreach (['invoice', 'post_inspection_report', 'completion_certificate', 'balance_sheet'] as $slot) {
            $page->assertSee('name="tab_files[post_inspection]['.$slot.'][]"', false);
        }
        $page->assertSee('Invoice')->assertSee('Post Inspection Report')->assertSee('Completion Certificate')->assertSee('Balance Sheet');
    }

    public function test_all_four_documents_are_saved(): void
    {
        $this->actingAs($this->admin)->post(route('admin.leads.store'), $this->payload([
            'tab_files' => ['post_inspection' => [
                'invoice' => [$this->pdf('inv-1.pdf'), UploadedFile::fake()->image('inv-2.jpg')],
                'post_inspection_report' => [$this->pdf('report.pdf')],
                'completion_certificate' => [$this->pdf('cc.pdf')],
                'balance_sheet' => [$this->pdf('bs-2025.pdf'), $this->pdf('bs-2026.pdf')],
            ]],
        ]))->assertSessionHasNoErrors()->assertRedirect(route('admin.leads.index'));

        $lead = Lead::where('email', 'pi@example.com')->firstOrFail();
        $counts = $lead->tabFiles()->where('tab', 'post_inspection')->get()->countBy('slot')->all();
        $this->assertSame(['invoice' => 2, 'post_inspection_report' => 1, 'completion_certificate' => 1, 'balance_sheet' => 2], $counts);
        $lead->tabFiles->each(fn ($f) => Storage::disk('public')->assertExists($f->file_path));

        $report = $lead->tabFiles()->where('slot', 'post_inspection_report')->first();
        $this->actingAs($this->admin)->get(route('admin.leads.edit', $lead))
            ->assertOk()
            ->assertSee('report.pdf')
            ->assertSee(route('admin.leads.tab-files.download', [$lead, $report, 'inline' => 1]), false);
    }

    public function test_single_slot_is_replaced_and_multiple_slot_accumulates(): void
    {
        $lead = Lead::create($this->payload());
        Storage::disk('public')->put('leads/x/old-cc.pdf', 'x');
        $oldCc = LeadTabFile::create(['lead_id' => $lead->id, 'tab' => 'post_inspection', 'slot' => 'completion_certificate',
            'file_path' => 'leads/x/old-cc.pdf', 'original_name' => 'old-cc.pdf', 'mime_type' => 'application/pdf']);
        $oldInv = LeadTabFile::create(['lead_id' => $lead->id, 'tab' => 'post_inspection', 'slot' => 'invoice',
            'file_path' => 'leads/x/inv.pdf', 'original_name' => 'inv.pdf', 'mime_type' => 'application/pdf']);

        $this->actingAs($this->admin)->put(route('admin.leads.update', $lead), $this->payload([
            'tab_files' => ['post_inspection' => [
                'completion_certificate' => [$this->pdf('new-cc.pdf')],
                'invoice' => [$this->pdf('inv-2.pdf')],
            ]],
        ]))->assertSessionHasNoErrors();

        $this->assertModelMissing($oldCc);
        Storage::disk('public')->assertMissing('leads/x/old-cc.pdf');
        $this->assertSame(['new-cc.pdf'], $lead->tabFiles()->where('slot', 'completion_certificate')->pluck('original_name')->all());
        $this->assertModelExists($oldInv);
        $this->assertSame(2, $lead->tabFiles()->where('slot', 'invoice')->count());
    }

    public function test_unknown_slots_and_bad_types_are_not_saved(): void
    {
        $this->actingAs($this->admin)->post(route('admin.leads.store'), $this->payload([
            'tab_files' => ['post_inspection' => ['invoice' => [UploadedFile::fake()->create('virus.exe', 5, 'application/octet-stream')]]],
        ]))->assertSessionHasErrors('tab_files.post_inspection.invoice.0');

        $this->actingAs($this->admin)->post(route('admin.leads.store'), $this->payload([
            'tab_files' => ['post_inspection' => ['made_up_slot' => [$this->pdf('x.pdf')]], 'not_a_tab' => ['x' => [$this->pdf('y.pdf')]]],
        ]))->assertSessionHasNoErrors();

        $this->assertDatabaseCount('lead_tab_files', 0);
    }

    public function test_preview_download_delete_and_access(): void
    {
        $lead = Lead::create($this->payload());
        Storage::disk('public')->put('leads/x/r.pdf', '%PDF');
        $file = LeadTabFile::create(['lead_id' => $lead->id, 'tab' => 'post_inspection', 'slot' => 'post_inspection_report',
            'file_path' => 'leads/x/r.pdf', 'original_name' => 'r.pdf', 'mime_type' => 'application/pdf']);

        $inline = $this->actingAs($this->admin)->get(route('admin.leads.tab-files.download', [$lead, $file, 'inline' => 1]))->assertOk();
        $this->assertStringContainsString('inline', (string) $inline->headers->get('content-disposition'));
        $this->actingAs($this->admin)->get(route('admin.leads.tab-files.download', [$lead, $file]))->assertDownload('r.pdf');

        $stranger = User::factory()->create(['status' => 'active']);
        $this->actingAs($stranger)->get(route('admin.leads.tab-files.download', [$lead, $file]))->assertForbidden();
        $this->actingAs($stranger)->delete(route('admin.leads.tab-files.destroy', [$lead, $file]))->assertForbidden();

        $other = Lead::create($this->payload(['email' => 'o@example.com']));
        $this->actingAs($this->admin)->get(route('admin.leads.tab-files.download', [$other, $file]))->assertNotFound();

        $this->actingAs($this->admin)->delete(route('admin.leads.tab-files.destroy', [$lead, $file]))->assertRedirect();
        $this->assertModelMissing($file);
        Storage::disk('public')->assertMissing('leads/x/r.pdf');
    }

    // ---- Subsidy Claim: one photo (same slot mechanism, images only) ----

    public function test_subsidy_claim_tab_shows_one_image_only_photo_slot(): void
    {
        $page = $this->actingAs($this->admin)->get(route('admin.leads.create'))->assertOk();

        $page->assertSee('id="subsidy-claim-panel"', false)
            ->assertDontSee('Subsidy Claim fields coming soon')
            ->assertSee('name="tab_files[subsidy_claim][photo][]"', false)
            ->assertSee('image/jpeg,image/png,image/webp,.jpg,.jpeg,.png,.webp', false);
    }

    public function test_subsidy_claim_photo_is_saved_and_replaced(): void
    {
        $lead = Lead::create($this->payload());

        $this->actingAs($this->admin)->put(route('admin.leads.update', $lead), $this->payload([
            'tab_files' => ['subsidy_claim' => ['photo' => [UploadedFile::fake()->image('first.jpg')]]],
        ]))->assertSessionHasNoErrors();
        $first = $lead->tabFiles()->where('tab', 'subsidy_claim')->sole();
        Storage::disk('public')->assertExists($first->file_path);

        $this->actingAs($this->admin)->put(route('admin.leads.update', $lead), $this->payload([
            'tab_files' => ['subsidy_claim' => ['photo' => [UploadedFile::fake()->image('second.png')]]],
        ]))->assertSessionHasNoErrors();

        $this->assertModelMissing($first);
        Storage::disk('public')->assertMissing($first->file_path);
        $this->assertSame(['second.png'], $lead->tabFiles()->where('tab', 'subsidy_claim')->pluck('original_name')->all());

        $this->actingAs($this->admin)->get(route('admin.leads.edit', $lead))->assertOk()->assertSee('second.png');
    }

    public function test_subsidy_claim_photo_rejects_pdf(): void
    {
        $lead = Lead::create($this->payload());

        $this->actingAs($this->admin)->put(route('admin.leads.update', $lead), $this->payload([
            'tab_files' => ['subsidy_claim' => ['photo' => [$this->pdf('not-a-photo.pdf')]]],
        ]))->assertSessionHasErrors(['tab_files.subsidy_claim.photo.0' => 'The Photo must be an image (JPG, PNG, WEBP).']);

        $this->assertDatabaseCount('lead_tab_files', 0);
    }
}
