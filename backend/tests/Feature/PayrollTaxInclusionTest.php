<?php

namespace Tests\Feature;

use App\Models\Employee;
use App\Models\EmployeeContract;
use App\Models\PayrollPeriod;
use App\Models\PayrollRecord;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class PayrollTaxInclusionTest extends TestCase
{
    use RefreshDatabase;

    private function setupTenantAdmin(): array
    {
        $tenant = Tenant::create([
            'name' => 'Empresa Impostos',
            'slug' => 'empresa-impostos',
            'status' => 'active',
        ]);

        $role = Role::firstOrCreate(['name' => 'super-admin', 'guard_name' => 'web']);
        foreach ([
            'view_any_payroll',
            'view_payroll',
            'process_payroll',
        ] as $perm) {
            Permission::firstOrCreate(['name' => $perm, 'guard_name' => 'web']);
        }
        $role->syncPermissions(Permission::all());

        $user = User::factory()->create([
            'tenant_id' => $tenant->id,
            'is_active' => true,
        ]);
        $user->assignRole($role);

        return [$tenant, $user];
    }

    private function createEmployeeWithSalary(Tenant $tenant, string $code, string $firstName, float $salary): Employee
    {
        $emp = Employee::create([
            'tenant_id' => $tenant->id,
            'employee_code' => $code,
            'first_name' => $firstName,
            'last_name' => 'Teste',
            'status' => 'active',
            'approval_status' => 'approved',
        ]);

        EmployeeContract::create([
            'tenant_id' => $tenant->id,
            'employee_id' => $emp->id,
            'contract_type' => 'indeterminado',
            'start_date' => '2026-01-01',
            'base_salary' => $salary,
            'status' => 'active',
        ]);

        return $emp;
    }

    public function test_process_period_respects_per_employee_inss_and_irt_flags(): void
    {
        [$tenant, $user] = $this->setupTenantAdmin();

        $empNoInss = $this->createEmployeeWithSalary($tenant, 'EMP-1', 'SemInss', 200000);
        $empNoIrt = $this->createEmployeeWithSalary($tenant, 'EMP-2', 'SemIrt', 200000);
        $empNoBoth = $this->createEmployeeWithSalary($tenant, 'EMP-3', 'SemAmbos', 200000);

        $period = PayrollPeriod::create([
            'tenant_id' => $tenant->id,
            'name' => 'Dezembro 2026',
            'period_type' => 'monthly',
            'period_start' => '2026-12-01',
            'period_end' => '2026-12-31',
            'status' => 'open',
        ]);

        $res = $this->actingAs($user)
            ->postJson("/api/v1/payroll/periods/{$period->id}/process", [
                'employee_ids' => [$empNoInss->id, $empNoIrt->id, $empNoBoth->id],
                'tax_overrides' => [
                    ['employee_id' => $empNoInss->id, 'apply_inss' => false, 'apply_irt' => true],
                    ['employee_id' => $empNoIrt->id, 'apply_inss' => true, 'apply_irt' => false],
                    ['employee_id' => $empNoBoth->id, 'apply_inss' => false, 'apply_irt' => false],
                ],
            ]);

        $res->assertStatus(200);

        // 1. Sem INSS, com IRT: INSS=0, employer_inss=0, inss_base=0; IRT sobre 200.000 = (200.000 - 100.000) * 7% = 7.000
        $recA = PayrollRecord::where('payroll_period_id', $period->id)->where('employee_id', $empNoInss->id)->firstOrFail();
        $this->assertFalse($recA->apply_inss);
        $this->assertTrue($recA->apply_irt);
        $this->assertEquals(0.0, (float) $recA->inss_base);
        $this->assertEquals(0.0, (float) $recA->employer_inss);
        $this->assertEquals(0.0, (float) $recA->total_deductions);
        $this->assertEquals(7000.0, (float) $recA->total_taxes);
        $this->assertEquals(193000.0, (float) $recA->net_salary);
        $this->assertNull($recA->items()->where('code', 'inss')->first());
        $this->assertNull($recA->items()->where('code', 'employer_inss')->first());

        // 2. Com INSS, sem IRT: INSS 3% = 6.000, employer 8% = 16.000; IRT = 0, irt_taxable_base = 0
        $recB = PayrollRecord::where('payroll_period_id', $period->id)->where('employee_id', $empNoIrt->id)->firstOrFail();
        $this->assertTrue($recB->apply_inss);
        $this->assertFalse($recB->apply_irt);
        $this->assertEquals(200000.0, (float) $recB->inss_base);
        $this->assertEquals(16000.0, (float) $recB->employer_inss);
        $this->assertEquals(6000.0, (float) $recB->total_deductions);
        $this->assertEquals(0.0, (float) $recB->irt_taxable_base);
        $this->assertEquals(0.0, (float) $recB->total_taxes);
        $this->assertEquals(194000.0, (float) $recB->net_salary);
        $this->assertNull($recB->items()->where('code', 'irt')->first());

        // 3. Sem INSS nem IRT: ambos 0, líquido = 200.000
        $recC = PayrollRecord::where('payroll_period_id', $period->id)->where('employee_id', $empNoBoth->id)->firstOrFail();
        $this->assertFalse($recC->apply_inss);
        $this->assertFalse($recC->apply_irt);
        $this->assertEquals(0.0, (float) $recC->total_deductions);
        $this->assertEquals(0.0, (float) $recC->total_taxes);
        $this->assertEquals(200000.0, (float) $recC->net_salary);

        // 4. INSS overview excludes employees with apply_inss = false (only empNoIrt appears)
        $overviewRes = $this->actingAs($user)
            ->getJson('/api/v1/payroll/inss-overview?month=12&year=2026');
        $overviewRes->assertStatus(200);
        $overviewRows = collect($overviewRes->json('data.rows'));
        $this->assertCount(1, $overviewRows);
        $this->assertSame($empNoIrt->id, $overviewRows->first()['employee_id']);
    }

    public function test_recalculate_toggles_and_preserves_tax_flags(): void
    {
        [$tenant, $user] = $this->setupTenantAdmin();
        $emp = $this->createEmployeeWithSalary($tenant, 'EMP-4', 'Toggle', 200000);

        $period = PayrollPeriod::create([
            'tenant_id' => $tenant->id,
            'name' => 'Dezembro 2026',
            'period_type' => 'monthly',
            'period_start' => '2026-12-01',
            'period_end' => '2026-12-31',
            'status' => 'open',
        ]);

        // Initial process with defaults (both true)
        $this->actingAs($user)
            ->postJson("/api/v1/payroll/periods/{$period->id}/process", [
                'employee_ids' => [$emp->id],
            ])
            ->assertStatus(200);

        // Recalculate disabling INSS only
        $this->actingAs($user)
            ->postJson("/api/v1/payroll/periods/{$period->id}/recalculate", [
                'records' => [[
                    'employee_id' => $emp->id,
                    'apply_inss' => false,
                    'apply_irt' => true,
                ]],
            ])
            ->assertStatus(200);

        $rec = PayrollRecord::where('payroll_period_id', $period->id)->where('employee_id', $emp->id)->firstOrFail();
        $this->assertFalse($rec->apply_inss);
        $this->assertTrue($rec->apply_irt);
        $this->assertEquals(0.0, (float) $rec->total_deductions);
        $this->assertEquals(7000.0, (float) $rec->total_taxes);

        // Subsequent partial recalculate (without tax flags) preserves apply_inss = false
        $this->actingAs($user)
            ->postJson("/api/v1/payroll/periods/{$period->id}/recalculate", [
                'records' => [[
                    'employee_id' => $emp->id,
                    'work_days' => 22,
                ]],
            ])
            ->assertStatus(200);

        $rec->refresh();
        $this->assertFalse($rec->apply_inss);
        $this->assertTrue($rec->apply_irt);
        $this->assertEquals(0.0, (float) $rec->total_deductions);
    }

    public function test_processable_employees_flags_expired_documents_and_returns_existing_tax_flags(): void
    {
        [$tenant, $user] = $this->setupTenantAdmin();

        $empExpired = $this->createEmployeeWithSalary($tenant, 'EMP-5', 'Expirado', 150000);
        $empExpired->update(['id_document_expiry' => now()->subDays(10)->toDateString()]);
        \App\Models\EmployeeDocument::create([
            'tenant_id' => $tenant->id,
            'employee_id' => $empExpired->id,
            'name' => 'Passaporte',
            'document_type' => 'passport',
            'file_path' => 'docs/passaporte.pdf',
            'original_name' => 'passaporte.pdf',
            'expiry_date' => now()->subDays(5)->toDateString(),
        ]);

        $empValid = $this->createEmployeeWithSalary($tenant, 'EMP-6', 'Valido', 150000);

        $period = PayrollPeriod::create([
            'tenant_id' => $tenant->id,
            'name' => 'Dezembro 2026',
            'period_type' => 'monthly',
            'period_start' => '2026-12-01',
            'period_end' => '2026-12-31',
            'status' => 'open',
        ]);

        $this->actingAs($user)
            ->postJson("/api/v1/payroll/periods/{$period->id}/process", [
                'employee_ids' => [$empExpired->id, $empValid->id],
                'tax_overrides' => [
                    ['employee_id' => $empExpired->id, 'apply_inss' => false, 'apply_irt' => true],
                ],
            ])
            ->assertStatus(200);

        $res = $this->actingAs($user)
            ->getJson("/api/v1/payroll/periods/{$period->id}/processable-employees");
        $res->assertStatus(200);

        $rows = collect($res->json('data'));
        $rowExpired = $rows->firstWhere('id', $empExpired->id);
        $rowValid = $rows->firstWhere('id', $empValid->id);

        $this->assertTrue($rowExpired['has_expired_documents']);
        $this->assertCount(2, $rowExpired['expired_documents']);
        $this->assertFalse($rowExpired['apply_inss']);
        $this->assertTrue($rowExpired['apply_irt']);

        $this->assertFalse($rowValid['has_expired_documents']);
        $this->assertCount(0, $rowValid['expired_documents']);
        $this->assertTrue($rowValid['apply_inss']);
        $this->assertTrue($rowValid['apply_irt']);
    }

    public function test_inss_uses_gross_contributory_remuneration_and_excludes_family_allowance_by_default(): void
    {
        [$tenant, $user] = $this->setupTenantAdmin();
        $emp = $this->createEmployeeWithSalary($tenant, 'EMP-7', 'Bruto', 100000);

        $period = PayrollPeriod::create([
            'tenant_id' => $tenant->id,
            'name' => 'Dezembro 2026',
            'period_type' => 'monthly',
            'period_start' => '2026-12-01',
            'period_end' => '2026-12-31',
            'status' => 'open',
        ]);

        // Processar primeiro para criar o registo e depois recalcular com subsídios, abono de família, horas extras e rendimento manual
        $this->actingAs($user)
            ->postJson("/api/v1/payroll/periods/{$period->id}/process", [
                'employee_ids' => [$emp->id],
            ])
            ->assertStatus(200);

        $this->actingAs($user)
            ->postJson("/api/v1/payroll/periods/{$period->id}/recalculate", [
                'records' => [[
                    'employee_id' => $emp->id,
                    'overtime_hours' => 10, // (100000 / 220) * 1.5 * 10 = 6818.18
                    'components' => [
                        'meal_allowance' => 20000,
                        'family_allowance' => 5000, // isento de INSS por defeito
                    ],
                    'extra_items' => [
                        ['name' => 'Prémio Mensal', 'type' => 'earning', 'amount' => 10000],
                    ],
                ]],
            ])
            ->assertStatus(200);

        $rec = PayrollRecord::where('payroll_period_id', $period->id)->where('employee_id', $emp->id)->firstOrFail();

        $expectedInssBase = round(100000 + 20000 + 10000 + (float) $rec->overtime_amount, 2);
        $this->assertEquals($expectedInssBase, (float) $rec->inss_base);
        $this->assertEquals($expectedInssBase, (float) $rec->employer_inss_base);
        $this->assertEquals(round($expectedInssBase * 0.03, 2), (float) $rec->total_deductions);
        $this->assertEquals(round($expectedInssBase * 0.08, 2), (float) $rec->employer_inss);
    }
}
