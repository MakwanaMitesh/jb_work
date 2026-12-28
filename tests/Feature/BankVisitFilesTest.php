<?php

namespace Tests\Feature;

use App\Models\BankVisitFile;
use App\Models\CustomerConstitution;
use App\Models\Lead;
use App\Models\LoanProduct;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class BankVisitFilesTest extends TestCase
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

        $this->product = LoanProduct::create(['name' => 'BV Loan', 'code' => 'BV-'.uniqid(), 'status' => 'active']);
        $this->constitution = CustomerConstitution::create(['name' => 'Proprietorship', 'code' => 'P-'.uniqid(), 'status' => 'active']);
        \DB::table('loan_product_constitutions')->insert([
            'loan_product_id' => $this->product->id, 'constitution_id' => $this->constitution->id,
            'status' => 'active', 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function payload(array $overrides = []): array
    {
        return array_merge([
            'name' => 'Bank Visit Lead',
            'mobile_number' => '+919876543210',
            'loan_product_id' => $this->product->id,
            'constitution_id' => $this->constitution->id,
            'email' => 'bv@example.com',
            'status' => 'new',
        ], $overrides);
    }

    public function test_form_shows_bank_visit_tab_with_dropzones(): void
    {
        $this->actingAs($this->admin)->get(route('admin.leads.create'))
            ->assertOk()
            ->assertSee('id="bank-visit-panel"', false)
            ->assertSee('name="bank_visit[pre_sanction_pdf]"', false)
            ->assertSee('name="bank_visit[photos][]"', false)
            ->assertDontSee('Bank Visit fields coming soon');
    }

    public function test_pdf_and_multiple_photos_are_saved_with_the_lead(): void
    {
        $this->actingAs($this->admin)->post(route('admin.leads.store'), $this->payload([
            'bank_visit' => [
                'pre_sanction_pdf' => UploadedFile::fake()->create('pre-sanction.pdf', 300, 'application/pdf'),
                'photos' => [
                    UploadedFile::fake()->image('front.jpg'),
                    UploadedFile::fake()->image('inside.png'),
                ],
            ],
        ]))->assertRedirect(route('admin.leads.index'));

        $lead = Lead::where('email', 'bv@example.com')->firstOrFail();
        $this->assertSame(1, $lead->bankVisitFiles()->where('kind', BankVisitFile::KIND_PRE_SANCTION_PDF)->count());
        $this->assertSame(2, $lead->bankVisitFiles()->where('kind', BankVisitFile::KIND_PHOTO)->count());
        $lead->bankVisitFiles->each(fn ($f) => Storage::disk('public')->assertExists($f->file_path));

        // The edit page lists them with preview buttons.
        $photo = $lead->bankVisitFiles()->where('kind', 'photo')->first();
        $this->actingAs($this->admin)->get(route('admin.leads.edit', $lead))
            ->assertOk()
            ->assertSee('pre-sanction.pdf')
            ->assertSee(route('admin.leads.bank-visit-files.download', [$lead, $photo, 'inline' => 1]), false);
    }

    public function test_new_pdf_replaces_old_one_and_photos_accumulate(): void
    {
        $lead = Lead::create($this->payload());
        $old = BankVisitFile::create([
            'lead_id' => $lead->id, 'kind' => 'pre_sanction_pdf', 'file_path' => 'leads/x/old.pdf',
            'original_name' => 'old.pdf', 'mime_type' => 'application/pdf', 'file_size' => 10,
        ]);
        Storage::disk('public')->put('leads/x/old.pdf', 'x');

        $this->actingAs($this->admin)->put(route('admin.leads.update', $lead), $this->payload([
            'bank_visit' => [
                'pre_sanction_pdf' => UploadedFile::fake()->create('new.pdf', 100, 'application/pdf'),
                'photos' => [UploadedFile::fake()->image('a.jpg')],
            ],
        ]))->assertSessionHasNoErrors();

        $this->assertModelMissing($old);
        Storage::disk('public')->assertMissing('leads/x/old.pdf');
        $this->assertSame('new.pdf', $lead->bankVisitFiles()->where('kind', 'pre_sanction_pdf')->value('original_name'));
        $this->assertSame(1, $lead->bankVisitFiles()->where('kind', 'photo')->count());
    }

    public function test_wrong_file_types_are_rejected(): void
    {
        $this->actingAs($this->admin)->post(route('admin.leads.store'), $this->payload([
            'bank_visit' => [
                'pre_sanction_pdf' => UploadedFile::fake()->image('not-a-pdf.jpg'),
                'photos' => [UploadedFile::fake()->create('doc.pdf', 10, 'application/pdf')],
            ],
        ]))->assertSessionHasErrors(['bank_visit.pre_sanction_pdf', 'bank_visit.photos.0']);

        $this->assertDatabaseCount('lead_bank_visit_files', 0);
    }

    public function test_preview_download_and_delete(): void
    {
        $lead = Lead::create($this->payload());
        Storage::disk('public')->put('leads/1/bank-visit/p.jpg', 'img');
        $file = BankVisitFile::create([
            'lead_id' => $lead->id, 'kind' => 'photo', 'file_path' => 'leads/1/bank-visit/p.jpg',
            'original_name' => 'p.jpg', 'mime_type' => 'image/jpeg', 'file_size' => 3,
        ]);

        $inline = $this->actingAs($this->admin)->get(route('admin.leads.bank-visit-files.download', [$lead, $file, 'inline' => 1]))->assertOk();
        $this->assertStringContainsString('inline', (string) $inline->headers->get('content-disposition'));
        $this->actingAs($this->admin)->get(route('admin.leads.bank-visit-files.download', [$lead, $file]))->assertDownload('p.jpg');

        // Someone without access to the lead's Bank Visit tab can't see it.
        $stranger = User::factory()->create(['status' => 'active']);
        $this->actingAs($stranger)->get(route('admin.leads.bank-visit-files.download', [$lead, $file]))->assertForbidden();
        $this->actingAs($stranger)->delete(route('admin.leads.bank-visit-files.destroy', [$lead, $file]))->assertForbidden();

        $this->actingAs($this->admin)->delete(route('admin.leads.bank-visit-files.destroy', [$lead, $file]))->assertRedirect();
        $this->assertModelMissing($file);
        Storage::disk('public')->assertMissing('leads/1/bank-visit/p.jpg');
    }

    public function test_file_of_another_lead_is_not_served(): void
    {
        $lead = Lead::create($this->payload());
        $other = Lead::create($this->payload(['email' => 'o@example.com']));
        $file = BankVisitFile::create([
            'lead_id' => $other->id, 'kind' => 'photo', 'file_path' => 'x.jpg',
            'original_name' => 'x.jpg', 'mime_type' => 'image/jpeg', 'file_size' => 1,
        ]);

        $this->actingAs($this->admin)->get(route('admin.leads.bank-visit-files.download', [$lead, $file]))->assertNotFound();
    }
}
