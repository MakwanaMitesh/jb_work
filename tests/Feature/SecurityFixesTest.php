<?php

namespace Tests\Feature;

use App\Models\AssessmentYear;
use App\Models\Bank;
use App\Models\DocumentType;
use App\Models\Lead;
use App\Models\LoanProduct;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\DocumentTypeSeeder;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * 1. Lead / employee files are not reachable without a login, and only by who may see them.
 * 2. Banks and Assessment Years need their own permissions (Admin only by default).
 * 3. The unused "view" pages of Banks / Assessment Years / Document Master are gone (no 500).
 */
class SecurityFixesTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private User $holder;
    private User $otherEntry;
    private User $bankUser;
    private Role $detailEntry;
    private Role $bankProcessing;
    private Lead $lead;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([PermissionSeeder::class, RoleSeeder::class, DocumentTypeSeeder::class]);
        Storage::fake('public');

        $this->admin = User::factory()->create(['status' => 'active']);
        $this->admin->assignRole('Admin');
        $product = LoanProduct::firstOrCreate(['code' => 'BL'], ['name' => 'Business Loan', 'status' => 'active']);

        $this->detailEntry = $this->createRole('Detail Entry', 1, ['details_sheet', 'documents']);
        $this->bankProcessing = $this->createRole('Bank Processing', 2, ['cma']);
        $this->holder = $this->staff('Holder', $this->detailEntry);
        $this->otherEntry = $this->staff('Other Entry', $this->detailEntry);
        $this->bankUser = $this->staff('Bank User', $this->bankProcessing);

        $this->actingAs($this->admin)->post(route('admin.leads.store'), [
            'name' => 'Secret Customer', 'mobile_number' => '+919825000021', 'loan_product_id' => $product->id, 'status' => 'new',
            'role_assignments' => [$this->detailEntry->id => $this->holder->id, $this->bankProcessing->id => $this->bankUser->id],
        ])->assertSessionHasNoErrors();
        $this->lead = Lead::firstOrFail();
    }

    private function createRole(string $name, int $step, array $tabs): Role
    {
        $this->actingAs($this->admin)->post(route('admin.roles.store'), [
            'name' => $name, 'lead_step' => $step, 'sla_days' => 2, 'lead_tabs' => $tabs,
        ])->assertSessionHasNoErrors();

        return Role::findByName($name);
    }

    private function staff(string $name, Role $role): User
    {
        $user = User::factory()->create(['name' => $name, 'status' => 'active']);
        $user->assignRole($role);

        return $user;
    }

    // ---- 1. files -----------------------------------------------------------

    public function test_storage_is_not_linked_into_public_and_urls_go_through_the_checked_route(): void
    {
        $this->assertSame([], config('filesystems.links'));
        $this->assertStringEndsWith('/admin/files', config('filesystems.disks.public.url'));
        $this->assertStringEndsWith('app/protected', config('filesystems.disks.public.root'));
        $this->assertStringNotContainsString('app/public', config('filesystems.disks.public.root'));
    }

    public function test_lead_files_need_a_login_and_access_to_the_lead(): void
    {
        $id = $this->lead->id;
        Storage::disk('public')->put("dpr/{$id}/DPR.docx", 'dpr');
        Storage::disk('public')->put("leads/{$id}/documents/pan.pdf", 'pan');

        $this->app['auth']->guard()->logout();
        $this->get("/admin/files/dpr/{$id}/DPR.docx")->assertRedirect(route('login'));

        $this->actingAs($this->admin)->get("/admin/files/dpr/{$id}/DPR.docx")->assertOk();
        $this->actingAs($this->holder)->get("/admin/files/leads/{$id}/documents/pan.pdf")->assertOk()
            ->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->actingAs($this->otherEntry)->get("/admin/files/leads/{$id}/documents/pan.pdf")->assertForbidden();
        $this->actingAs($this->bankUser)->get("/admin/files/dpr/{$id}/DPR.docx")->assertForbidden();
    }

    public function test_itr_files_follow_their_lead(): void
    {
        Storage::disk('public')->put('leads/itr/abc123.pdf', 'itr');
        $this->lead->update(['itr_details' => [['assessment_year' => '2025-26', 'itr_file' => 'leads/itr/abc123.pdf']]]);

        $this->actingAs($this->holder)->get('/admin/files/leads/itr/abc123.pdf')->assertOk();
        $this->actingAs($this->bankUser)->get('/admin/files/leads/itr/abc123.pdf')->assertForbidden();
    }

    public function test_employee_kyc_is_private_but_profile_photos_are_visible_to_staff(): void
    {
        Storage::disk('public')->put('employees/photo.jpg', 'p');
        Storage::disk('public')->put('employees/kyc/aadhaar.jpg', 'a');
        $this->holder->update(['aadhaar_photo_path' => 'employees/kyc/aadhaar.jpg']);

        $this->actingAs($this->bankUser)->get('/admin/files/employees/photo.jpg')->assertOk();
        $this->actingAs($this->bankUser)->get('/admin/files/employees/kyc/aadhaar.jpg')->assertForbidden();
        $this->actingAs($this->holder)->get('/admin/files/employees/kyc/aadhaar.jpg')->assertOk();
        $this->actingAs($this->admin)->get('/admin/files/employees/kyc/aadhaar.jpg')->assertOk();
    }

    public function test_unknown_folders_traversal_and_missing_files(): void
    {
        Storage::disk('public')->put('misc/file.txt', 'x');

        $this->actingAs($this->holder)->get('/admin/files/misc/file.txt')->assertForbidden();
        $this->actingAs($this->admin)->get('/admin/files/../../.env')->assertNotFound();
        $this->actingAs($this->admin)->get('/admin/files/dpr/999/DPR.docx')->assertNotFound();
    }

    // ---- 2. banks / assessment years ---------------------------------------

    public function test_employees_without_permission_cannot_manage_banks_or_assessment_years(): void
    {
        $bank = Bank::create(['name' => 'Keep Bank', 'status' => 'active']);
        $year = AssessmentYear::create(['name' => '2030-31', 'status' => 'active']);

        foreach ([$this->holder, $this->bankUser] as $employee) {
            $this->actingAs($employee)->get(route('admin.banks.index'))->assertForbidden();
            $this->actingAs($employee)->get(route('admin.banks.create'))->assertForbidden();
            $this->actingAs($employee)->post(route('admin.banks.store'), ['name' => 'Hacker Bank', 'status' => 'active'])->assertForbidden();
            $this->actingAs($employee)->get(route('admin.banks.edit', $bank))->assertForbidden();
            $this->actingAs($employee)->delete(route('admin.banks.destroy', $bank))->assertForbidden();
            $this->actingAs($employee)->patch(route('admin.banks.toggle-status', $bank))->assertForbidden();

            $this->actingAs($employee)->get(route('admin.assessment-years.index'))->assertForbidden();
            $this->actingAs($employee)->post(route('admin.assessment-years.store'), ['name' => '2099-00', 'status' => 'active'])->assertForbidden();
            $this->actingAs($employee)->delete(route('admin.assessment-years.destroy', $year))->assertForbidden();
        }

        $this->assertModelExists($bank);
        $this->assertModelExists($year);
        $this->assertDatabaseMissing('banks', ['name' => 'Hacker Bank']);

        $this->actingAs($this->holder)->get(route('admin.leads.index'))->assertOk()
            ->assertDontSee(route('admin.banks.index'))->assertDontSee(route('admin.assessment-years.index'));
    }

    public function test_admin_and_granted_roles_can_manage_them(): void
    {
        $this->actingAs($this->admin)->get(route('admin.banks.index'))->assertOk();
        $this->actingAs($this->admin)->get(route('admin.assessment-years.index'))->assertOk();
        $this->actingAs($this->admin)->get(route('dashboard'))->assertOk()->assertSee(route('admin.banks.index'));

        $this->bankProcessing->givePermissionTo('banks.view');
        app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();
        $this->actingAs($this->bankUser)->get(route('admin.banks.index'))->assertOk();
        $this->actingAs($this->bankUser)->get(route('admin.banks.create'))->assertForbidden();
    }

    // ---- 3. no broken "view" pages -------------------------------------------

    public function test_removed_view_pages_are_404_not_500(): void
    {
        $bank = Bank::create(['name' => 'Some Bank', 'status' => 'active']);
        $year = AssessmentYear::create(['name' => '2031-32', 'status' => 'active']);
        $type = DocumentType::firstOrFail();

        $this->actingAs($this->admin)->get("/admin/banks/{$bank->id}")->assertStatus(405);
        $this->actingAs($this->admin)->get("/admin/assessment-years/{$year->id}")->assertStatus(405);
        $this->actingAs($this->admin)->get("/admin/document-types/{$type->id}")->assertStatus(405);
    }
}
