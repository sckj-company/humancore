<?php

namespace Tests\Feature;

use App\Models\Department;
use App\Models\Employee;
use App\Models\EmployeeBonus;
use App\Models\EmployeeContract;
use App\Models\PayrollPeriod;
use App\Models\PayrollRecord;
use App\Models\Position;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Tenant\TenantManager;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\SettingSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class DepartmentEnhancementsAndFiltersTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(PermissionSeeder::class);
        $this->seed(SettingSeeder::class);
    }

    private function setupTenantContext(): array
    {
        $tenant = Tenant::factory()->create();
        app(TenantManager::class)->set($tenant);

        $user = User::factory()->create([
            'tenant_id' => $tenant->id,
            'password' => Hash::make('password'),
            'is_active' => true,
        ]);
        $user->assignRole('admin');

        $deptA = Department::factory()->create(['tenant_id' => $tenant->id, 'name' => 'Engenharia']);
        $deptB = Department::factory()->create(['tenant_id' => $tenant->id, 'name' => 'Comercial']);
        $posA = Position::factory()->create(['tenant_id' => $tenant->id, 'department_id' => $deptA->id, 'title' => 'Engenheiro']);

        $emp1 = Employee::factory()->create([
            'tenant_id' => $tenant->id,
            'department_id' => $deptA->id,
            'position_id' => $posA->id,
            'status' => 'active',
            'approval_status' => 'approved',
            'nationality' => 'Angolana',
        ]);
        $emp2 = Employee::factory()->create([
            'tenant_id' => $tenant->id,
            'department_id' => $deptA->id,
            'position_id' => $posA->id,
            'status' => 'active',
            'approval_status' => 'approved',
            'nationality' => 'Portuguesa',
        ]);
        $empOtherDept = Employee::factory()->create([
            'tenant_id' => $tenant->id,
            'department_id' => $deptB->id,
            'status' => 'active',
            'approval_status' => 'approved',
        ]);

        EmployeeContract::factory()->create([
            'tenant_id' => $tenant->id,
            'employee_id' => $emp1->id,
            'department_id' => $deptA->id,
            'position_id' => $posA->id,
            'base_salary' => 200000,
            'is_active' => true,
            'is_homologated' => true,
            'start_date' => now()->subYear()->toDateString(),
            'end_date' => null,
        ]);
        EmployeeContract::factory()->create([
            'tenant_id' => $tenant->id,
            'employee_id' => $emp2->id,
            'department_id' => $deptA->id,
            'position_id' => $posA->id,
            'base_salary' => 100000,
            'is_active' => true,
            'is_homologated' => false,
            'start_date' => now()->subYear()->toDateString(),
            'end_date' => now()->addDays(20)->toDateString(),
        ]);

        return [$tenant, $user, $deptA, $deptB, $posA, $emp1, $emp2, $empOtherDept];
    }

    public function test_department_monthly_bonus_fixed_and_percentage_and_payroll_processing(): void
    {
        [$tenant, $user, $deptA, , , $emp1, $emp2, $empOtherDept] = $this->setupTenantContext();
        $month = now()->format('Y-m');

        // 1. Fixed bonus for department
        $this->actingAs($user, 'sanctum')
            ->postJson('/api/v1/bonuses/department', [
                'department_id' => $deptA->id,
                'bonus_type' => 'other',
                'name' => 'Prémio Departamento Fixo',
                'amount_type' => 'fixed',
                'amount' => 15000,
                'reference_month' => $month,
                'is_recurring' => false,
            ])
            ->assertCreated()
            ->assertJsonPath('data.created_count', 2);

        // 2. Percentage bonus for department (10% of base salary)
        $this->actingAs($user, 'sanctum')
            ->postJson('/api/v1/bonuses/department', [
                'department_id' => $deptA->id,
                'bonus_type' => 'performance',
                'name' => 'Prémio Departamento 10%',
                'amount_type' => 'percentage',
                'percentage' => 10,
                'reference_month' => $month,
                'is_recurring' => false,
            ])
            ->assertCreated()
            ->assertJsonPath('data.created_count', 2);

        $this->assertDatabaseMissing('employee_bonuses', [
            'employee_id' => $empOtherDept->id,
            'name' => 'Prémio Departamento 10%',
        ]);

        // Process payroll for current month and verify percentage bonus amount for emp1 (200,000 * 10% = 20,000)
        $period = PayrollPeriod::create([
            'tenant_id' => $tenant->id,
            'name' => 'Período Teste',
            'period_type' => 'monthly',
            'period_start' => now()->startOfMonth()->toDateString(),
            'period_end' => now()->endOfMonth()->toDateString(),
            'payment_date' => now()->endOfMonth()->toDateString(),
            'status' => 'open',
        ]);

        $this->actingAs($user, 'sanctum')
            ->postJson("/api/v1/payroll/periods/{$period->id}/process")
            ->assertOk();

        $record1 = PayrollRecord::where('payroll_period_id', $period->id)->where('employee_id', $emp1->id)->firstOrFail();
        $pctItem1 = $record1->items()->where('name', 'Prémio Departamento 10%')->first();
        $fixedItem1 = $record1->items()->where('name', 'Prémio Departamento Fixo')->first();

        $this->assertNotNull($pctItem1);
        $this->assertEquals(20000.0, (float) $pctItem1->amount);
        $this->assertNotNull($fixedItem1);
        $this->assertEquals(15000.0, (float) $fixedItem1->amount);

        $record2 = PayrollRecord::where('payroll_period_id', $period->id)->where('employee_id', $emp2->id)->firstOrFail();
        $pctItem2 = $record2->items()->where('name', 'Prémio Departamento 10%')->first();
        $this->assertNotNull($pctItem2);
        $this->assertEquals(10000.0, (float) $pctItem2->amount);
    }

    public function test_department_monthly_deduction_fixed_and_percentage_respects_reference_month(): void
    {
        [$tenant, $user, $deptA, , , $emp1, , $empOtherDept] = $this->setupTenantContext();
        $month = now()->format('Y-m');
        $otherMonth = now()->addMonth()->format('Y-m');

        // Percentage deduction for current month (5%)
        $this->actingAs($user, 'sanctum')
            ->postJson('/api/v1/deductions/department', [
                'department_id' => $deptA->id,
                'name' => 'Fundo Departamento 5%',
                'deduction_type' => 'other',
                'amount_type' => 'percentage',
                'percentage' => 5,
                'reference_month' => $month,
                'is_recurring' => false,
            ])
            ->assertCreated()
            ->assertJsonPath('data.created_count', 2);

        // Fixed deduction for NEXT month (should NOT apply in current month payroll)
        $this->actingAs($user, 'sanctum')
            ->postJson('/api/v1/deductions/department', [
                'department_id' => $deptA->id,
                'name' => 'Desconto Próximo Mês',
                'deduction_type' => 'debit',
                'amount_type' => 'fixed',
                'amount' => 8000,
                'reference_month' => $otherMonth,
                'is_recurring' => false,
            ])
            ->assertCreated()
            ->assertJsonPath('data.created_count', 2);

        $this->assertDatabaseMissing('deductions', [
            'employee_id' => $empOtherDept->id,
            'name' => 'Fundo Departamento 5%',
        ]);

        $period = PayrollPeriod::create([
            'tenant_id' => $tenant->id,
            'name' => 'Período Teste',
            'period_type' => 'monthly',
            'period_start' => now()->startOfMonth()->toDateString(),
            'period_end' => now()->endOfMonth()->toDateString(),
            'payment_date' => now()->endOfMonth()->toDateString(),
            'status' => 'open',
        ]);

        $this->actingAs($user, 'sanctum')
            ->postJson("/api/v1/payroll/periods/{$period->id}/process")
            ->assertOk();

        $record1 = PayrollRecord::where('payroll_period_id', $period->id)->where('employee_id', $emp1->id)->firstOrFail();

        $this->assertNotNull($record1->items()->where('name', 'Fundo Departamento 5%')->first());
        $this->assertNull($record1->items()->where('name', 'Desconto Próximo Mês')->first());
    }

    public function test_monthly_evaluation_for_department_and_position(): void
    {
        [, $user, $deptA, $deptB, $posA] = $this->setupTenantContext();
        $month = now()->format('Y-m');

        // Create monthly evaluation for department
        $resDept = $this->actingAs($user, 'sanctum')
            ->postJson('/api/v1/performance', [
                'target_type' => 'department',
                'department_id' => $deptA->id,
                'period' => $month,
                'reference_month' => $month,
                'cycle' => 'monthly',
                'score' => 88.5,
                'status' => 'submitted',
            ])
            ->assertCreated()
            ->assertJsonPath('data.target_type', 'department')
            ->assertJsonPath('data.department.id', $deptA->id)
            ->assertJsonPath('data.percentage', 88.5);

        $deptEvalId = $resDept->json('data.id');

        // Duplicate guard for department
        $this->actingAs($user, 'sanctum')
            ->postJson('/api/v1/performance', [
                'target_type' => 'department',
                'department_id' => $deptA->id,
                'period' => $month,
                'reference_month' => $month,
                'cycle' => 'monthly',
                'score' => 90,
            ])
            ->assertUnprocessable();

        // Approve department evaluation
        $this->actingAs($user, 'sanctum')
            ->postJson("/api/v1/performance/{$deptEvalId}/approve")
            ->assertOk()
            ->assertJsonPath('data.status', 'approved');

        // Create monthly evaluation for position
        $this->actingAs($user, 'sanctum')
            ->postJson('/api/v1/performance', [
                'target_type' => 'position',
                'position_id' => $posA->id,
                'period' => $month,
                'reference_month' => $month,
                'cycle' => 'monthly',
                'score' => 92,
                'status' => 'submitted',
            ])
            ->assertCreated()
            ->assertJsonPath('data.target_type', 'position')
            ->assertJsonPath('data.position.id', $posA->id);

        // Bulk monthly for departments
        $this->actingAs($user, 'sanctum')
            ->postJson('/api/v1/performance/monthly-bulk', [
                'target_type' => 'department',
                'reference_month' => $month,
                'status' => 'approved',
                'items' => [
                    ['department_id' => $deptB->id, 'score' => 81],
                ],
            ])
            ->assertOk()
            ->assertJsonCount(1, 'data');

        // Filter by target_type
        $this->actingAs($user, 'sanctum')
            ->getJson('/api/v1/performance?cycle=monthly&target_type=department')
            ->assertOk()
            ->assertJsonCount(2, 'data.data');
    }

    public function test_employees_and_contracts_filters_dashboard_and_alerts_summary(): void
    {
        [$tenant, $user, $deptA, , , $emp1] = $this->setupTenantContext();

        // Create an expired-contract active employee, a terminated employee, and an inactive employee
        $empExpired = Employee::factory()->create([
            'tenant_id' => $tenant->id,
            'department_id' => $deptA->id,
            'status' => 'active',
            'approval_status' => 'approved',
        ]);
        EmployeeContract::factory()->create([
            'tenant_id' => $tenant->id,
            'employee_id' => $empExpired->id,
            'department_id' => $deptA->id,
            'is_active' => true,
            'is_homologated' => false,
            'start_date' => now()->subYear()->toDateString(),
            'end_date' => now()->subDays(10)->toDateString(),
        ]);

        $empTerminated = Employee::factory()->create([
            'tenant_id' => $tenant->id,
            'department_id' => $deptA->id,
            'status' => 'terminated',
            'approval_status' => 'approved',
        ]);
        EmployeeContract::factory()->create([
            'tenant_id' => $tenant->id,
            'employee_id' => $empTerminated->id,
            'department_id' => $deptA->id,
            'is_active' => false,
            'terminated_at' => now()->subDays(2),
            'start_date' => now()->subYear()->toDateString(),
            'end_date' => now()->addMonth()->toDateString(),
        ]);

        Employee::factory()->create([
            'tenant_id' => $tenant->id,
            'department_id' => $deptA->id,
            'status' => 'inactive',
            'approval_status' => 'approved',
        ]);

        // Employees summary & expired_contract filter
        $this->actingAs($user, 'sanctum')
            ->getJson('/api/v1/employees?status=expired_contract')
            ->assertOk()
            ->assertJsonPath('data.summary.expired_contracts', 1)
            ->assertJsonPath('data.summary.terminated', 1)
            ->assertJsonPath('data.summary.inactive', 1)
            ->assertJsonCount(1, 'data.data')
            ->assertJsonPath('data.data.0.id', $empExpired->id);

        // Employees homologation filter
        $this->actingAs($user, 'sanctum')
            ->getJson('/api/v1/employees?homologation=homologated')
            ->assertOk()
            ->assertJsonCount(1, 'data.data')
            ->assertJsonPath('data.data.0.id', $emp1->id);

        // Contracts dashboard summary & filters
        $this->actingAs($user, 'sanctum')
            ->getJson('/api/v1/contracts?status=expired')
            ->assertOk()
            ->assertJsonPath('data.summary.total', 4)
            ->assertJsonPath('data.summary.expired', 1)
            ->assertJsonPath('data.summary.expiring_soon', 1)
            ->assertJsonPath('data.summary.terminated', 1)
            ->assertJsonPath('data.summary.homologated', 1)
            ->assertJsonCount(1, 'data.data');

        $this->actingAs($user, 'sanctum')
            ->getJson('/api/v1/contracts?nationality_scope=foreign')
            ->assertOk()
            ->assertJsonCount(1, 'data.data');
    }
}
