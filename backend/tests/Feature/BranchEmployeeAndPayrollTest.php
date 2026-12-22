<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Employee;
use App\Models\EmployeeContract;
use App\Models\PayrollPeriod;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Tenant\TenantManager;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class BranchEmployeeAndPayrollTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PermissionSeeder::class);
    }

    public function test_employee_can_be_registered_with_branch_and_payroll_processes_selected_branch(): void
    {
        $tenant = Tenant::factory()->create();
        app(TenantManager::class)->set($tenant);

        $branchLuanda = Branch::create([
            'tenant_id' => $tenant->id,
            'name' => 'Filial Luanda',
            'code' => 'LDA',
            'is_headquarter' => true,
            'status' => 'active',
        ]);
        $branchBenguela = Branch::create([
            'tenant_id' => $tenant->id,
            'name' => 'Filial Benguela',
            'code' => 'BGL',
            'is_headquarter' => false,
            'status' => 'active',
        ]);

        $admin = User::factory()->create([
            'tenant_id' => $tenant->id,
            'email_verified_at' => now(),
            'is_active' => true,
        ]);
        $admin->assignRole('admin');
        $this->actingAs($admin, 'sanctum');

        $empRes = $this->postJson('/api/v1/employees', [
            'first_name' => 'Carlos',
            'last_name' => 'Mendes',
            'email' => 'carlos.mendes@example.com',
            'phone' => '+244923000111',
            'branch_id' => $branchLuanda->id,
            'status' => 'active',
        ])
            ->assertCreated()
            ->assertJsonPath('data.branch_id', $branchLuanda->id)
            ->assertJsonPath('data.branch.name', 'Filial Luanda');

        $empLuandaId = $empRes->json('data.id');
        Employee::query()->whereKey($empLuandaId)->update(['approval_status' => 'approved']);
        EmployeeContract::factory()->create([
            'tenant_id' => $tenant->id,
            'employee_id' => $empLuandaId,
            'base_salary' => 300000,
            'is_active' => true,
            'start_date' => '2026-01-01',
            'end_date' => null,
        ]);

        $empBenguela = Employee::factory()->create([
            'tenant_id' => $tenant->id,
            'branch_id' => $branchBenguela->id,
            'status' => 'active',
            'approval_status' => 'approved',
        ]);
        EmployeeContract::factory()->create([
            'tenant_id' => $tenant->id,
            'employee_id' => $empBenguela->id,
            'base_salary' => 250000,
            'is_active' => true,
            'start_date' => '2026-01-01',
            'end_date' => null,
        ]);

        $periodRes = $this->postJson('/api/v1/payroll/periods', [
            'period_type' => 'monthly',
            'period_start' => '2026-12-01',
            'period_end' => '2026-12-31',
            'branch_id' => $branchLuanda->id,
        ])
            ->assertCreated()
            ->assertJsonPath('data.branch_id', $branchLuanda->id);

        $periodId = $periodRes->json('data.id');

        $processable = $this->getJson("/api/v1/payroll/periods/{$periodId}/processable-employees")
            ->assertOk()
            ->json('data');

        $this->assertCount(1, $processable);
        $this->assertSame($empLuandaId, $processable[0]['id']);

        $this->postJson("/api/v1/payroll/periods/{$periodId}/process", [
            'branch_id' => $branchLuanda->id,
        ])->assertOk();

        $this->assertDatabaseHas('payroll_periods', [
            'id' => $periodId,
            'branch_id' => $branchLuanda->id,
        ]);
        $this->assertDatabaseHas('payroll_records', [
            'payroll_period_id' => $periodId,
            'employee_id' => $empLuandaId,
            'branch_id' => $branchLuanda->id,
        ]);
        $this->assertDatabaseMissing('payroll_records', [
            'payroll_period_id' => $periodId,
            'employee_id' => $empBenguela->id,
        ]);
    }
}
