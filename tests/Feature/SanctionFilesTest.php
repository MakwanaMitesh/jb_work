<?php

namespace Tests\Feature;

use App\Models\CustomerConstitution;
use App\Models\Lead;
use App\Models\LoanProduct;
use App\Models\User;
use App\Services\LeadWorkflow;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * The Sanction tab holds three PDFs: Sanction Letter, Agreement and Stamp Duty.
 */
class SanctionFilesTest extends TestCase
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

        $this->product = LoanProduct::create(['name' => 'Sanction Loan', 'code' => 'SL-'.uniqid(), 'status' => 'active']);
        $this->constitution = CustomerConstitution::create(['name' => 'Proprietorship', 'code' => 'P-'.uniqid(), 'status' => 'active']);
        \DB::table('loan_product_constitutions')->insert([
            'loan_product_id' => $this->product->id, 'constitution_id' => $this->constitution->id,
            'status' => 'active', 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function payload(array $overrides = []): array
    {
        return array_merge([
            'name' => 'Sanction Lead',
            'mobile_number' => '+919876543211',
            'loan_product_id' => $this->product->id,
            'constitution_id' => $this->constitution->id,
            'email' => 'sanction@example.com',
            'status' => 'new',
        ], $overrides);
    }

    private function pdf(string $name): UploadedFile
    {
        return UploadedFile::fake()->create($name, 100, 'application/pdf');
    }

    private function sanctionStatus(Lead $lead): array
    {
        return collect(app(LeadWorkflow::class)->tabProgress($lead->fresh(), ['sanction']))->firstWhere('key', 'sanction');
    }

    public function test_tab_shows_three_pdf_only_slots(): void
    {
        $page = $this->actingAs($this->admin)->get(route('admin.leads.create'))->assertOk();

        $page->assertSee('id="sanction-panel"', false)->assertDontSee('Sanction fields coming soon');
        foreach (['sanction_letter', 'agreement', 'stamp_duty'] as $slot) {
            $page->assertSee('name="tab_files[sanction]['.$slot.'][]" accept=".pdf"', false);
        }
        $page->assertSee('Sanction Letter')->assertSee('Agreement')->assertSee('Stamp Duty')->assertSee('PDF only');
    }

    public function test_three_pdfs_are_saved_and_a_new_upload_replaces_the_old_one(): void
    {
        $lead = Lead::create($this->payload());

        $this->actingAs($this->admin)->put(route('admin.leads.update', $lead), $this->payload([
            'tab_files' => ['sanction' => [
                'sanction_letter' => [$this->pdf('letter.pdf')],
                'agreement' => [$this->pdf('agreement.pdf')],
                'stamp_duty' => [$this->pdf('stamp.pdf')],
            ]],
        ]))->assertSessionHasNoErrors();

        $this->assertSame(
            ['agreement' => 'agreement.pdf', 'sanction_letter' => 'letter.pdf', 'stamp_duty' => 'stamp.pdf'],
            $lead->tabFiles()->where('tab', 'sanction')->pluck('original_name', 'slot')->sortKeys()->all()
        );

        $old = $lead->tabFiles()->where('slot', 'sanction_letter')->sole();
        $this->actingAs($this->admin)->put(route('admin.leads.update', $lead), $this->payload([
            'tab_files' => ['sanction' => ['sanction_letter' => [$this->pdf('letter-v2.pdf')]]],
        ]))->assertSessionHasNoErrors();

        $this->assertModelMissing($old);
        Storage::disk('public')->assertMissing($old->file_path);
        $this->assertSame(['letter-v2.pdf'], $lead->tabFiles()->where('slot', 'sanction_letter')->pluck('original_name')->all());
        $this->actingAs($this->admin)->get(route('admin.leads.edit', $lead))->assertOk()->assertSee('letter-v2.pdf');
    }

    public function test_images_and_other_files_are_rejected(): void
    {
        $lead = Lead::create($this->payload());

        $this->actingAs($this->admin)->put(route('admin.leads.update', $lead), $this->payload([
            'tab_files' => ['sanction' => [
                'sanction_letter' => [UploadedFile::fake()->image('letter.jpg')],
                'stamp_duty' => [UploadedFile::fake()->create('stamp.docx', 50)],
            ]],
        ]))->assertSessionHasErrors([
            'tab_files.sanction.sanction_letter.0' => 'The Sanction Letter must be a PDF file.',
            'tab_files.sanction.stamp_duty.0' => 'The Stamp Duty must be a PDF file.',
        ]);

        $this->assertDatabaseCount('lead_tab_files', 0);
    }

    public function test_tab_colour_follows_uploads_and_missing_pdfs_block(): void
    {
        $lead = Lead::create($this->payload());

        $status = $this->sanctionStatus($lead);
        $this->assertSame(['pending', 3, true], [$status['status'], $status['pending'], $status['blocks']]);

        $this->actingAs($this->admin)->put(route('admin.leads.update', $lead), $this->payload([
            'tab_files' => ['sanction' => ['sanction_letter' => [$this->pdf('letter.pdf')]]],
        ]))->assertSessionHasNoErrors();
        $status = $this->sanctionStatus($lead);
        $this->assertSame(['in_progress', 2, true], [$status['status'], $status['pending'], $status['blocks']]);

        $this->actingAs($this->admin)->put(route('admin.leads.update', $lead), $this->payload([
            'tab_files' => ['sanction' => ['agreement' => [$this->pdf('a.pdf')], 'stamp_duty' => [$this->pdf('s.pdf')]]],
        ]))->assertSessionHasNoErrors();
        $status = $this->sanctionStatus($lead);
        $this->assertSame(['completed', 0, false], [$status['status'], $status['pending'], $status['blocks']]);
    }
}
