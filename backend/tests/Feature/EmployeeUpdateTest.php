<?php

namespace Tests\Feature;

use App\Models\Employee;
use App\Models\EmployeeContract;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Tenant\TenantManager;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class EmployeeUpdateTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(PermissionSeeder::class);
    }

    public function test_admin_can_update_employee_details(): void
    {
        $tenant = Tenant::factory()->create();
        app(TenantManager::class)->set($tenant);
        $employee = Employee::factory()->create(['tenant_id' => $tenant->id]);
        $admin = User::factory()->create(['tenant_id' => $tenant->id]);
        $admin->assignRole('admin');
        $this->actingAs($admin, 'sanctum');

        $this->putJson("/api/v1/employees/{$employee->id}", [
            'first_name' => 'Ana',
            'last_name' => 'Mendes',
            'phone' => '+244 923 000 111',
            'status' => 'active',
            'overtime_hourly_rate' => 1250,
        ])->assertOk()
            ->assertJsonPath('data.first_name', 'Ana')
            ->assertJsonPath('data.last_name', 'Mendes')
            ->assertJsonPath('data.overtime_hourly_rate', 1250);

        $this->assertDatabaseHas('employees', [
            'id' => $employee->id,
            'first_name' => 'Ana',
            'last_name' => 'Mendes',
            'phone' => '+244 923 000 111',
            'overtime_hourly_rate' => 1250,
        ]);
    }

    public function test_employee_without_update_permission_cannot_change_employee_details(): void
    {
        $tenant = Tenant::factory()->create();
        app(TenantManager::class)->set($tenant);
        $employee = Employee::factory()->create(['tenant_id' => $tenant->id]);
        $user = User::factory()->create(['tenant_id' => $tenant->id, 'employee_id' => $employee->id]);
        $user->assignRole('employee');
        $this->actingAs($user, 'sanctum');

        $this->putJson("/api/v1/employees/{$employee->id}", ['first_name' => 'Alterado'])
            ->assertForbidden();

        $this->assertDatabaseHas('employees', [
            'id' => $employee->id,
            'first_name' => $employee->first_name,
        ]);
    }

    public function test_admin_can_reactivate_terminated_employee(): void
    {
        $tenant = Tenant::factory()->create();
        app(TenantManager::class)->set($tenant);
        $employee = Employee::factory()->create([
            'tenant_id' => $tenant->id,
            'status' => 'terminated',
            'termination_at' => '2026-01-15',
            'termination_reason' => 'Rescisão anterior',
        ]);
        $contract = EmployeeContract::query()->create([
            'employee_id' => $employee->id,
            'tenant_id' => $tenant->id,
            'contract_type' => 'permanent',
            'base_salary' => 150000,
            'salary_frequency' => 'monthly',
            'work_hours_per_week' => 40,
            'start_date' => '2025-01-01',
            'end_date' => null,
            'is_active' => true,
        ]);
        $admin = User::factory()->create(['tenant_id' => $tenant->id]);
        $admin->assignRole('admin');
        $this->actingAs($admin, 'sanctum');

        $this->patchJson("/api/v1/employees/{$employee->id}/reactivate")
            ->assertOk()
            ->assertJsonPath('data.status', 'active')
            ->assertJsonPath('data.termination_at', null)
            ->assertJsonPath('data.termination_reason', null)
            ->assertJsonPath('data.active_contract.is_active', true);

        $this->assertDatabaseHas('employees', [
            'id' => $employee->id,
            'status' => 'active',
            'termination_at' => null,
            'termination_reason' => null,
        ]);
        $this->assertDatabaseHas('employee_contracts', [
            'id' => $contract->id,
            'is_active' => true,
        ]);
    }

    public function test_updating_terminated_employee_status_to_active_clears_termination_fields(): void
    {
        $tenant = Tenant::factory()->create();
        app(TenantManager::class)->set($tenant);
        $employee = Employee::factory()->create([
            'tenant_id' => $tenant->id,
            'status' => 'terminated',
            'termination_at' => '2026-01-15',
            'termination_reason' => 'Saída anterior',
        ]);
        $admin = User::factory()->create(['tenant_id' => $tenant->id]);
        $admin->assignRole('admin');
        $this->actingAs($admin, 'sanctum');

        $this->putJson("/api/v1/employees/{$employee->id}", [
            'status' => 'active',
        ])->assertOk()
            ->assertJsonPath('data.status', 'active')
            ->assertJsonPath('data.termination_at', null)
            ->assertJsonPath('data.termination_reason', null);

        $this->assertDatabaseHas('employees', [
            'id' => $employee->id,
            'status' => 'active',
            'termination_at' => null,
            'termination_reason' => null,
        ]);
    }

    public function test_unauthorized_user_cannot_reactivate_employee(): void
    {
        $tenant = Tenant::factory()->create();
        app(TenantManager::class)->set($tenant);
        $employee = Employee::factory()->create([
            'tenant_id' => $tenant->id,
            'status' => 'terminated',
        ]);
        $user = User::factory()->create(['tenant_id' => $tenant->id, 'employee_id' => $employee->id]);
        $user->assignRole('employee');
        $this->actingAs($user, 'sanctum');

        $this->patchJson("/api/v1/employees/{$employee->id}/reactivate")
            ->assertForbidden();

        $this->assertDatabaseHas('employees', [
            'id' => $employee->id,
            'status' => 'terminated',
        ]);
    }

    public function test_employee_list_includes_homologation_contract_days_remaining_and_rent_toggle(): void
    {
        $tenant = Tenant::factory()->create();
        app(TenantManager::class)->set($tenant);
        $employee = Employee::factory()->create([
            'tenant_id' => $tenant->id,
            'status' => 'active',
            'is_in_rent' => false,
        ]);
        EmployeeContract::factory()->create([
            'tenant_id' => $tenant->id,
            'employee_id' => $employee->id,
            'contract_type' => 'fixed_term',
            'start_date' => today()->subMonths(5)->toDateString(),
            'end_date' => today()->addDays(28)->toDateString(),
            'is_active' => true,
            'is_homologated' => true,
        ]);

        $admin = User::factory()->create(['tenant_id' => $tenant->id]);
        $admin->assignRole('admin');
        $this->actingAs($admin, 'sanctum');

        $this->getJson('/api/v1/employees')
            ->assertOk()
            ->assertJsonPath('data.data.0.is_in_rent', false)
            ->assertJsonPath('data.data.0.active_contract.is_homologated', true)
            ->assertJsonPath('data.data.0.contract_days_remaining', 28);

        $this->patchJson("/api/v1/employees/{$employee->id}/rent", [
            'is_in_rent' => true,
        ])->assertOk()
            ->assertJsonPath('data.is_in_rent', true);

        $this->assertDatabaseHas('employees', [
            'id' => $employee->id,
            'is_in_rent' => true,
        ]);
    }
}
