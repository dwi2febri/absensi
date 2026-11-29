<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Office;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class OfficeLocationPageTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_admin_can_open_location_settings_directly_and_return_to_directory(): void
    {
        $office = Office::factory()->create();
        $admin = User::factory()->create(['role' => 'super_admin']);

        $this->actingAs($admin)->get(route('offices.locations', $office))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('Admin')
                ->where('page', 'offices')->where('editingOfficeId', $office->id)
                ->has('data.locations')->has('data.mapConfig'));
        $this->get('/admin/offices')->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('Admin')->missing('editingOfficeId'));
    }

    public function test_scoped_admin_cannot_open_an_office_outside_their_access(): void
    {
        $office = Office::factory()->create();
        $admin = User::factory()->create(['role' => 'admin_sdm', 'all_offices' => false]);

        $this->actingAs($admin)->get(route('offices.locations', $office))->assertForbidden();
    }

    public function test_branch_and_cash_offices_can_be_saved_without_a_parent_branch(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'super_admin']));

        foreach (['KC', 'KK'] as $type) {
            $office = Office::factory()->make(['type' => $type]);
            $this->post('/admin/offices', $office->only(['code', 'name', 'type', 'active']))
                ->assertSessionHasNoErrors();
            $this->assertDatabaseHas('offices', ['code' => $office->code, 'type' => $type, 'branch_id' => null]);
        }
    }

    public function test_saving_a_head_office_clears_its_previous_branch(): void
    {
        $branch = Branch::create(['code' => '001', 'name' => 'Cabang Utama']);
        $office = Office::factory()->create(['branch_id' => $branch->id]);

        $this->actingAs(User::factory()->create(['role' => 'super_admin']))
            ->put('/admin/offices/'.$office->id, [...$office->only(['code', 'name', 'active', 'branch_id']), 'type' => 'KP'])
            ->assertSessionHasNoErrors();

        $this->assertDatabaseHas('offices', ['id' => $office->id, 'type' => 'KP', 'branch_id' => null]);
    }

    public function test_parent_choice_is_only_used_for_cash_offices(): void
    {
        $ownBranch = Branch::create(['code' => '001', 'name' => 'Cabang Utama']);
        $selectedBranch = Branch::create(['code' => '002', 'name' => 'Cabang Rembang']);
        $this->actingAs(User::factory()->create(['role' => 'super_admin']));

        foreach ([['000001', 'KW', null], ['001000', 'KC', $ownBranch->id], ['001001', 'KK', $selectedBranch->id]] as [$code, $type, $branchId]) {
            $office = Office::factory()->make(['code' => $code, 'type' => $type, 'branch_id' => $selectedBranch->id]);

            $this->post('/admin/offices', $office->only(['code', 'name', 'type', 'active', 'branch_id']))
                ->assertSessionHasNoErrors();
            $this->assertDatabaseHas('offices', ['code' => $code, 'type' => $type, 'branch_id' => $branchId]);
        }
    }

    public function test_employee_cannot_open_admin_location_settings(): void
    {
        $office = Office::factory()->create();
        $employee = User::factory()->create(['role' => 'pegawai']);

        $this->actingAs($employee)->get(route('offices.locations', $office))->assertForbidden();
    }

    public function test_unknown_office_returns_not_found(): void
    {
        $admin = User::factory()->create(['role' => 'super_admin']);

        $this->actingAs($admin)->get('/admin/offices/999999/locations')->assertNotFound();
    }
}
