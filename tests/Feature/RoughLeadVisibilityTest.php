<?php

namespace Tests\Feature;

use App\Models\RoughLead;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Employees add rough leads but see only their own; converting to a Main Lead
 * is for Admin or anyone given rough_leads.convert.
 */
class RoughLeadVisibilityTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private User $emp1;
    private User $emp2;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();

        $this->admin = User::factory()->create(['status' => 'active']);
        $this->admin->assignRole('Admin');

        foreach (['emp1', 'emp2'] as $key) {
            $user = User::factory()->create(['status' => 'active']);
            $user->assignRole('Employee');
            $user->givePermissionTo(['rough_leads.view', 'rough_leads.create', 'rough_leads.edit', 'rough_leads.delete', 'rough_leads.change_status']);
            $this->{$key} = $user;
        }
    }

    private function addAs(User $user, string $name): RoughLead
    {
        $this->actingAs($user)->post(route('admin.rough-leads.store'), [
            'full_name' => $name,
            'mobile_number' => '+919876543210',
            'status' => 'new',
        ])->assertRedirect(route('admin.rough-leads.index'));

        // Drop the "created successfully" flash so it can't leak the name into the next page.
        $this->flushSession();

        return RoughLead::where('full_name', $name)->firstOrFail();
    }

    public function test_creator_is_recorded(): void
    {
        $lead = $this->addAs($this->emp1, 'Ramesh Own');

        $this->assertSame($this->emp1->id, $lead->created_by);
    }

    public function test_employee_sees_only_rough_leads_they_added(): void
    {
        $this->addAs($this->emp1, 'Ramesh Own');
        $this->addAs($this->emp2, 'Suresh Other');

        $this->actingAs($this->emp1)->get(route('admin.rough-leads.index'))
            ->assertOk()
            ->assertSee('Ramesh Own')
            ->assertDontSee('Suresh Other')
            ->assertDontSee('Added By');

        $this->actingAs($this->emp1)->get(route('dashboard'))
            ->assertDontSee('Suresh Other');
    }

    public function test_employee_cannot_open_or_change_someone_elses_rough_lead(): void
    {
        $other = $this->addAs($this->emp2, 'Suresh Other');

        $this->actingAs($this->emp1)->get(route('admin.rough-leads.show', $other))->assertNotFound();
        $this->actingAs($this->emp1)->get(route('admin.rough-leads.edit', $other))->assertNotFound();
        $this->actingAs($this->emp1)->put(route('admin.rough-leads.update', $other), [
            'full_name' => 'Hacked', 'mobile_number' => '+919876543210', 'status' => 'new',
        ])->assertNotFound();
        $this->actingAs($this->emp1)->post(route('admin.rough-leads.status', $other), ['status' => 'contacted'])->assertNotFound();
        $this->actingAs($this->emp1)->delete(route('admin.rough-leads.destroy', $other))->assertNotFound();

        $this->assertSame('Suresh Other', $other->fresh()->full_name);
        $this->assertSame('new', $other->fresh()->status);
    }

    public function test_employee_can_manage_own_rough_lead_but_not_convert_it(): void
    {
        $own = $this->addAs($this->emp1, 'Ramesh Own');

        $this->actingAs($this->emp1)->get(route('admin.rough-leads.show', $own))
            ->assertOk()
            ->assertDontSee('Convert to Main Lead');
        $this->actingAs($this->emp1)->get(route('admin.rough-leads.convert.form', $own))->assertForbidden();
        $this->actingAs($this->emp1)->post(route('admin.rough-leads.convert', $own))->assertForbidden();

        $this->assertNull($own->fresh()->converted_lead_id);
    }

    public function test_admin_sees_all_with_added_by_and_can_convert(): void
    {
        $lead = $this->addAs($this->emp1, 'Ramesh Own');
        $this->addAs($this->emp2, 'Suresh Other');

        $this->actingAs($this->admin)->get(route('admin.rough-leads.index'))
            ->assertOk()
            ->assertSee('Ramesh Own')
            ->assertSee('Suresh Other')
            ->assertSee('Added By')
            ->assertSee($this->emp1->name);

        $this->actingAs($this->admin)->post(route('admin.rough-leads.convert', $lead))
            ->assertRedirect(route('admin.rough-leads.show', $lead));
        $this->assertNotNull($lead->fresh()->converted_lead_id);
    }

    public function test_view_all_permission_shows_every_rough_lead(): void
    {
        $this->addAs($this->emp2, 'Suresh Other');
        $this->emp1->givePermissionTo('rough_leads.view_all');

        $this->actingAs($this->emp1)->get(route('admin.rough-leads.index'))->assertSee('Suresh Other');
    }

    public function test_employee_given_convert_permission_can_convert_any_rough_lead(): void
    {
        $other = $this->addAs($this->emp2, 'Suresh Other');
        $this->emp1->givePermissionTo('rough_leads.convert');

        $this->actingAs($this->emp1)->post(route('admin.rough-leads.convert', $other))
            ->assertRedirect(route('admin.rough-leads.show', $other));
        $this->assertNotNull($other->fresh()->converted_lead_id);
    }
}
