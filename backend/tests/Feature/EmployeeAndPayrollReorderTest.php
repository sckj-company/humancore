<?php

namespace Tests\Feature;

use App\Models\Employee;
use App\Models\PayrollPeriod;
use App\Models\PayrollRecord;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Tenant\TenantManager;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\SettingSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class EmployeeAndPayrollReorderTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(PermissionSeeder::class);
        $this->seed(SettingSeeder::class);
    }

    public function test_employees_can_be_reordered_and_order_persists_across_pagination(): void
    {
        $tenant = Tenant::factory()->create();
        app(TenantManager::class)->set($tenant);

        $admin = User::factory()->create(['tenant_id' => $tenant->id, 'is_active' => true]);
        $admin->assignRole('admin');
        $this->actingAs($admin, 'sanctum');

        $empA = Employee::factory()->create(['tenant_id' => $tenant->id, 'first_name' => 'Ana']);
        $empB = Employee::factory()->create(['tenant_id' => $tenant->id, 'first_name' => 'Bruno']);
        $empC = Employee::factory()->create(['tenant_id' => $tenant->id, 'first_name' => 'Carlos']);
        $empD = Employee::factory()->create(['tenant_id' => $tenant->id, 'first_name' => 'Daniela']);

        // Reordenar apenas os 3 primeiros (como numa página) e confirmar que o 4º mantém o lugar 4
        $this->postJson('/api/v1/employees/reorder', [
            'employee_ids' => [$empC->id, $empA->id, $empB->id],
        ])->assertOk();

        $list = $this->getJson('/api/v1/employees?per_page=10')->assertOk();
        $ids = array_column($list->json('data.data'), 'id');

        $this->assertSame([$empC->id, $empA->id, $empB->id, $empD->id], $ids);
    }

    public function test_payroll_records_can_be_reordered_and_persist_in_show_and_records(): void
    {
        $tenant = Tenant::factory()->create();
        app(TenantManager::class)->set($tenant);

        $admin = User::factory()->create(['tenant_id' => $tenant->id, 'is_active' => true]);
        $admin->assignRole('admin');
        $this->actingAs($admin, 'sanctum');

        $empA = Employee::factory()->create(['tenant_id' => $tenant->id, 'first_name' => 'Ana']);
        $empB = Employee::factory()->create(['tenant_id' => $tenant->id, 'first_name' => 'Bruno']);
        $empC = Employee::factory()->create(['tenant_id' => $tenant->id, 'first_name' => 'Carlos']);

        $period = PayrollPeriod::query()->create([
            'tenant_id' => $tenant->id,
            'name' => 'Dezembro/2026',
            'period_type' => 'monthly',
            'period_start' => '2026-12-01',
            'period_end' => '2026-12-31',
            'status' => 'completed',
        ]);

        $recA = PayrollRecord::query()->create([
            'tenant_id' => $tenant->id,
            'payroll_period_id' => $period->id,
            'employee_id' => $empA->id,
            'base_salary' => 100000,
            'gross_salary' => 100000,
            'total_earnings' => 100000,
            'total_deductions' => 3000,
            'total_taxes' => 0,
            'net_salary' => 97000,
            'status' => 'calculated',
        ]);

        $recB = PayrollRecord::query()->create([
            'tenant_id' => $tenant->id,
            'payroll_period_id' => $period->id,
            'employee_id' => $empB->id,
            'base_salary' => 120000,
            'gross_salary' => 120000,
            'total_earnings' => 120000,
            'total_deductions' => 3600,
            'total_taxes' => 0,
            'net_salary' => 116400,
            'status' => 'calculated',
        ]);

        $recC = PayrollRecord::query()->create([
            'tenant_id' => $tenant->id,
            'payroll_period_id' => $period->id,
            'employee_id' => $empC->id,
            'base_salary' => 150000,
            'gross_salary' => 150000,
            'total_earnings' => 150000,
            'total_deductions' => 4500,
            'total_taxes' => 0,
            'net_salary' => 145500,
            'status' => 'calculated',
        ]);

        $reorderResponse = $this->postJson("/api/v1/payroll/periods/{$period->id}/records/reorder", [
            'record_ids' => [$recC->id, $recA->id, $recB->id],
        ])->assertOk();

        $showIds = array_column($reorderResponse->json('data.records'), 'id');
        $this->assertSame([$recC->id, $recA->id, $recB->id], $showIds);

        $showRes = $this->getJson("/api/v1/payroll/periods/{$period->id}")->assertOk();
        $this->assertSame([$recC->id, $recA->id, $recB->id], array_column($showRes->json('data.records'), 'id'));

        $recordsRes = $this->getJson("/api/v1/payroll/periods/{$period->id}/records")->assertOk();
        $this->assertSame([$recC->id, $recA->id, $recB->id], array_column($recordsRes->json('data'), 'id'));
    }

    public function test_unauthorized_user_cannot_reorder_employees_or_payroll_records(): void
    {
        $tenant = Tenant::factory()->create();
        app(TenantManager::class)->set($tenant);

        $basicUser = User::factory()->create(['tenant_id' => $tenant->id, 'is_active' => true]);
        $basicUser->assignRole('employee');
        $this->actingAs($basicUser, 'sanctum');

        $emp = Employee::factory()->create(['tenant_id' => $tenant->id]);
        $period = PayrollPeriod::query()->create([
            'tenant_id' => $tenant->id,
            'name' => 'Dezembro/2026',
            'period_type' => 'monthly',
            'period_start' => '2026-12-01',
            'period_end' => '2026-12-31',
            'status' => 'completed',
        ]);
        $rec = PayrollRecord::query()->create([
            'tenant_id' => $tenant->id,
            'payroll_period_id' => $period->id,
            'employee_id' => $emp->id,
            'base_salary' => 100000,
            'gross_salary' => 100000,
            'total_earnings' => 100000,
            'total_deductions' => 3000,
            'total_taxes' => 0,
            'net_salary' => 97000,
            'status' => 'calculated',
        ]);

        $this->postJson('/api/v1/employees/reorder', [
            'employee_ids' => [$emp->id],
        ])->assertForbidden();

        $this->postJson("/api/v1/payroll/periods/{$period->id}/records/reorder", [
            'record_ids' => [$rec->id],
        ])->assertForbidden();
    }

    public function test_creating_employee_without_code_skips_trashed_and_non_standard_codes(): void
    {
        $tenant = Tenant::factory()->create();
        app(TenantManager::class)->set($tenant);

        $admin = User::factory()->create(['tenant_id' => $tenant->id, 'is_active' => true]);
        $admin->assignRole('admin');
        $this->actingAs($admin, 'sanctum');

        $trashed = Employee::factory()->create([
            'tenant_id' => $tenant->id,
            'employee_code' => 'EMP-0001',
        ]);
        $trashed->delete();

        Employee::factory()->create([
            'tenant_id' => $tenant->id,
            'employee_code' => 'FUNC-99',
        ]);

        $response = $this->postJson('/api/v1/employees', [
            'first_name' => 'Novo',
            'last_name' => 'Funcionário',
            'phone' => '+244923000123',
            'status' => 'active',
        ])->assertCreated();

        $this->assertSame('EMP-0002', $response->json('data.employee_code'));
    }

    public function test_payroll_period_can_be_duplicated_with_records_and_items_to_another_month(): void
    {
        $tenant = Tenant::factory()->create();
        app(TenantManager::class)->set($tenant);

        $admin = User::factory()->create(['tenant_id' => $tenant->id, 'is_active' => true]);
        $admin->assignRole('admin');
        $this->actingAs($admin, 'sanctum');

        $empA = Employee::factory()->create(['tenant_id' => $tenant->id, 'first_name' => 'Ana']);
        $empB = Employee::factory()->create(['tenant_id' => $tenant->id, 'first_name' => 'Bruno']);

        $sourcePeriod = PayrollPeriod::query()->create([
            'tenant_id' => $tenant->id,
            'name' => 'agosto/2026',
            'period_type' => 'monthly',
            'period_start' => '2026-08-01',
            'period_end' => '2026-08-31',
            'status' => 'paid',
            'approved_by' => $admin->id,
            'approved_at' => now(),
            'closed_at' => now(),
        ]);

        $recA = PayrollRecord::query()->create([
            'tenant_id' => $tenant->id,
            'payroll_period_id' => $sourcePeriod->id,
            'employee_id' => $empA->id,
            'sort_order' => 2,
            'base_salary' => 200000,
            'gross_salary' => 220000,
            'total_earnings' => 220000,
            'total_deductions' => 6600,
            'total_taxes' => 15000,
            'net_salary' => 198400,
            'employer_cost' => 237600,
            'status' => 'paid',
        ]);

        $recA->items()->create([
            'tenant_id' => $tenant->id,
            'category' => 'earning',
            'code' => 'base_salary',
            'name' => 'Salário Base',
            'base_amount' => 200000,
            'quantity' => 1,
            'rate' => 1,
            'amount' => 200000,
        ]);

        $recB = PayrollRecord::query()->create([
            'tenant_id' => $tenant->id,
            'payroll_period_id' => $sourcePeriod->id,
            'employee_id' => $empB->id,
            'sort_order' => 1,
            'base_salary' => 150000,
            'gross_salary' => 150000,
            'total_earnings' => 150000,
            'total_deductions' => 4500,
            'total_taxes' => 8000,
            'net_salary' => 137500,
            'employer_cost' => 162000,
            'status' => 'paid',
        ]);

        $res = $this->postJson("/api/v1/payroll/periods/{$sourcePeriod->id}/duplicate", [
            'period_type' => 'monthly',
            'period_start' => '2026-09-01',
            'period_end' => '2026-09-30',
            'year' => 2026,
        ])->assertCreated();

        $res->assertJsonPath('data.status', 'completed');
        $res->assertJsonPath('data.period_start', '2026-09-01');
        $res->assertJsonPath('data.period_end', '2026-09-30');
        $res->assertJsonCount(2, 'data.records');
        // Ordem preservada (empB sort_order 1 antes de empA sort_order 2)
        $this->assertSame([$empB->id, $empA->id], array_column($res->json('data.records'), 'employee_id'));

        $clonedRecA = collect($res->json('data.records'))->firstWhere('employee_id', $empA->id);
        $this->assertSame(198400.0, (float) $clonedRecA['net_salary']);
        $this->assertSame('calculated', $clonedRecA['status']);
        $this->assertCount(1, $clonedRecA['items']);
        $this->assertSame('base_salary', $clonedRecA['items'][0]['code']);
    }
}
