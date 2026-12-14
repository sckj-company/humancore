<?php

namespace Tests\Feature;

use App\Models\Deduction;
use App\Models\Employee;
use App\Models\EmployeeAsset;
use App\Models\EmployeeBonus;
use App\Models\EmployeeContract;
use App\Models\LeaveRequest;
use App\Models\LeaveType;
use App\Models\PayrollPeriod;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Payroll\PayrollEngineService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class HourlyDayOffAndModuleReportsTest extends TestCase
{
    use RefreshDatabase;

    private function setupTenantAdmin(): array
    {
        $tenant = Tenant::factory()->create();
        $user = User::factory()->create(['tenant_id' => $tenant->id]);
        $user->assignRole('admin');
        Sanctum::actingAs($user);

        return [$tenant, $user];
    }

    public function test_hourly_day_off_creates_half_day_and_calculates_proportional_payroll(): void
    {
        [$tenant] = $this->setupTenantAdmin();
        $employee = Employee::factory()->create([
            'tenant_id' => $tenant->id,
            'approval_status' => 'approved',
        ]);

        EmployeeContract::factory()->create([
            'tenant_id' => $tenant->id,
            'employee_id' => $employee->id,
            'base_salary' => 220000,
            'is_active' => true,
            'start_date' => now()->startOfMonth()->subMonth()->toDateString(),
        ]);

        $leaveType = LeaveType::factory()->create([
            'tenant_id' => $tenant->id,
            'code' => 'day_off',
            'name' => 'Folga',
            'is_paid' => true,
        ]);

        $date = now()->startOfMonth()->addDays(2)->toDateString();

        $res = $this->postJson('/api/v1/leave', [
            'employee_id' => $employee->id,
            'leave_type_id' => $leaveType->id,
            'occurrence_type' => 'day_off',
            'start_date' => $date,
            'end_date' => $date,
            'is_hourly' => true,
            'start_time' => '08:00',
            'end_time' => '12:00',
            'total_hours' => 4,
            'status' => 'approved',
        ]);

        $res->assertCreated()
            ->assertJsonPath('data.is_hourly', true)
            ->assertJsonPath('data.total_hours', 4)
            ->assertJsonPath('data.total_days', 0.5);

        $leave = LeaveRequest::query()->latest('id')->firstOrFail();
        $this->assertEquals(0.5, (float) $leave->total_days);

        $period = PayrollPeriod::factory()->create([
            'tenant_id' => $tenant->id,
            'period_start' => now()->startOfMonth()->toDateString(),
            'period_end' => now()->endOfMonth()->toDateString(),
        ]);

        $record = app(PayrollEngineService::class)->calculate($employee, $period);
        $this->assertNotNull($record);

        $pdfRes = $this->post('/api/v1/leave/report.pdf', [
            'ids' => [$leave->id],
            'occurrence_type' => 'day_off',
        ]);
        $pdfRes->assertOk();
    }

    public function test_bonuses_crud_payroll_inclusion_and_reports(): void
    {
        [$tenant] = $this->setupTenantAdmin();
        $employee = Employee::factory()->create([
            'tenant_id' => $tenant->id,
            'approval_status' => 'approved',
        ]);

        EmployeeContract::factory()->create([
            'tenant_id' => $tenant->id,
            'employee_id' => $employee->id,
            'base_salary' => 200000,
            'is_active' => true,
            'start_date' => now()->startOfMonth()->subMonth()->toDateString(),
        ]);

        $month = now()->format('Y-m');

        $createRes = $this->postJson('/api/v1/bonuses', [
            'employee_id' => $employee->id,
            'bonus_type' => 'caminha_juntos',
            'name' => 'Prémio Caminha Juntos',
            'amount' => 35000,
            'reference_month' => $month,
            'is_taxable' => true,
        ]);

        $createRes->assertCreated()
            ->assertJsonPath('data.bonus_type', 'caminha_juntos');

        $bonusId = $createRes->json('data.id');
        $this->assertDatabaseHas('employee_bonuses', ['id' => $bonusId, 'bonus_type' => 'caminha_juntos']);

        $period = PayrollPeriod::factory()->create([
            'tenant_id' => $tenant->id,
            'period_start' => now()->startOfMonth()->toDateString(),
            'period_end' => now()->endOfMonth()->toDateString(),
        ]);

        $record = app(PayrollEngineService::class)->calculate($employee, $period);
        $this->assertGreaterThanOrEqual(235000, (float) $record->gross_salary);

        $this->post('/api/v1/bonuses/report.pdf', ['ids' => [$bonusId]])->assertOk();
        $this->post('/api/v1/bonuses/report.pdf', ['bonus_type' => 'caminha_juntos'])->assertOk();
    }

    public function test_debit_deduction_and_global_assets_and_reports(): void
    {
        [$tenant] = $this->setupTenantAdmin();
        $employee = Employee::factory()->create([
            'tenant_id' => $tenant->id,
            'approval_status' => 'approved',
        ]);

        $deduction = Deduction::query()->create([
            'tenant_id' => $tenant->id,
            'employee_id' => $employee->id,
            'name' => 'Débito Equipamento',
            'deduction_type' => 'debit',
            'amount_type' => 'fixed',
            'amount' => 15000,
            'status' => 'active',
        ]);

        $this->post('/api/v1/deductions/report.pdf', [
            'ids' => [$deduction->id],
            'deduction_type' => 'debit',
        ])->assertOk();

        $assetRes = $this->postJson('/api/v1/assets', [
            'employee_id' => $employee->id,
            'name' => 'Portátil Dell',
            'category' => 'laptop',
            'condition' => 'good',
            'status' => 'assigned',
            'estimated_value' => 450000,
        ]);
        $assetRes->assertCreated();

        $assetId = $assetRes->json('data.id');
        $this->getJson('/api/v1/assets')->assertOk();
        $this->post('/api/v1/assets/report.pdf', ['ids' => [$assetId]])->assertOk();
        $this->post('/api/v1/contracts/report.pdf', [])->assertOk();
        $this->post('/api/v1/attendance/list-report.pdf', ['status' => 'late'])->assertOk();
    }
}
