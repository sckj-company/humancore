<?php

namespace Tests\Feature;

use App\Models\AttendanceRecord;
use App\Models\Employee;
use App\Models\EmployeeContract;
use App\Models\PayrollInssRule;
use App\Models\PayrollIrtTable;
use App\Models\PayrollPeriod;
use App\Models\Setting;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Payroll\PayrollEngineService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class EmployeeSalaryConfigurationTest extends TestCase
{
    use RefreshDatabase;

    private function setupAdminAndEmployee(): array
    {
        $tenant = Tenant::factory()->create(['currency' => 'AOA']);
        $user = User::factory()->create(['tenant_id' => $tenant->id]);
        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        $user->assignRole('admin');

        $employee = Employee::factory()->create([
            'tenant_id' => $tenant->id,
            'status' => 'active',
        ]);

        EmployeeContract::factory()->create([
            'tenant_id' => $tenant->id,
            'employee_id' => $employee->id,
            'base_salary' => 150000,
            'start_date' => '2026-01-01',
            'end_date' => null,
            'is_active' => true,
        ]);

        PayrollInssRule::query()->create([
            'tenant_id' => $tenant->id,
            'country_code' => 'AO',
            'regime_code' => 'standard',
            'code' => 'INSS-AO',
            'name' => 'INSS Angola',
            'employee_rate' => 3.0,
            'employer_rate' => 8.0,
            'effective_from' => '2026-01-01',
            'status' => 'active',
            'validated_by' => $user->id,
            'validated_at' => now(),
        ]);

        PayrollIrtTable::query()->create([
            'tenant_id' => $tenant->id,
            'country_code' => 'AO',
            'regime_code' => 'standard',
            'code' => 'IRT-AO',
            'name' => 'IRT Angola',
            'effective_from' => '2026-01-01',
            'status' => 'active',
            'validated_by' => $user->id,
            'validated_at' => now(),
            'brackets' => [
                ['min' => 0, 'max' => 100000, 'rate' => 0, 'fixed' => 0],
                ['min' => 100000, 'max' => null, 'rate' => 10, 'fixed' => 0],
            ],
        ]);

        $period = PayrollPeriod::create([
            'tenant_id' => $tenant->id,
            'name' => 'Novembro 2026',
            'period_type' => 'monthly',
            'period_start' => '2026-11-01',
            'period_end' => '2026-11-30',
            'payment_date' => '2026-12-05',
            'status' => 'draft',
            'created_by' => $user->id,
        ]);

        return [$tenant, $user, $employee, $period];
    }

    public function test_creates_multiple_salary_configurations_and_always_uses_latest_for_payroll(): void
    {
        [$tenant, $user, $employee, $period] = $this->setupAdminAndEmployee();

        // Global setting that should be ignored once salary configuration exists
        Setting::query()->create([
            'tenant_id' => $tenant->id,
            'group' => 'payroll',
            'key' => 'remuneration.meal.amount',
            'value' => 99999,
            'type' => 'number',
        ]);

        $this->actingAs($user);

        // Create first salary configuration
        $firstRes = $this->postJson("/api/v1/employees/{$employee->id}/salary-configurations", [
            'title' => 'Configuração Inicial',
            'base_salary' => 250000,
            'overtime_hourly_rate' => 2000,
            'meal_allowance' => 1500,
            'meal_allowance_period' => 'fixed',
            'transport_allowance' => 10000,
            'transport_allowance_period' => 'fixed',
            'housing_allowance' => 50000,
        ]);
        $firstRes->assertCreated();
        $firstId = $firstRes->json('data.id');

        // Create second (newer) salary configuration
        $secondRes = $this->postJson("/api/v1/employees/{$employee->id}/salary-configurations", [
            'title' => 'Promoção Dezembro',
            'base_salary' => 350000,
            'overtime_hourly_rate' => 3500,
            'meal_allowance' => 25000,
            'meal_allowance_period' => 'fixed',
            'transport_allowance' => 15000,
            'transport_allowance_period' => 'fixed',
            'function_allowance' => 40000,
            'other_allowances' => [
                ['name' => 'Subsídio de Risco', 'amount' => 12000, 'inss_applicable' => true, 'irt_applicable' => true],
            ],
            'notes' => 'Ajuste salarial aprovado',
        ]);
        $secondRes->assertCreated();
        $secondId = $secondRes->json('data.id');

        // Listing returns newest first with is_active = true only on latest
        $listRes = $this->getJson("/api/v1/employees/{$employee->id}/salary-configurations");
        $listRes->assertOk();
        $configs = $listRes->json('data.configurations');
        $this->assertCount(2, $configs);
        $this->assertSame($secondId, $configs[0]['id']);
        $this->assertTrue($configs[0]['is_active']);
        $this->assertSame($firstId, $configs[1]['id']);
        $this->assertFalse($configs[1]['is_active']);

        // Add 2 hours of unpriced overtime
        AttendanceRecord::query()->create([
            'tenant_id' => $tenant->id,
            'employee_id' => $employee->id,
            'date' => '2026-11-10',
            'status' => 'present',
            'overtime_minutes' => 120,
            'overtime_amount' => null,
        ]);

        // Process payroll -> must use second (latest) configuration!
        $record = app(PayrollEngineService::class)->calculateForEmployee($period, $employee);

        $this->assertEquals(350000.00, (float) $record->base_salary);
        // 2 hours * 3500 = 7000
        $this->assertEquals(7000.00, (float) $record->overtime_amount);
        // Gross = 350000 (base) + 7000 (overtime) + 25000 (meal) + 15000 (transport) + 40000 (function) + 12000 (risk) = 449000
        $this->assertEquals(449000.00, (float) $record->gross_salary);
    }
}
