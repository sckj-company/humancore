<?php

namespace Tests\Feature;

use App\Models\Employee;
use App\Models\PayrollPeriod;
use App\Models\PayrollRecord;
use App\Models\PayrollRecordItem;
use App\Models\Setting;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Tenant\TenantManager;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\SettingSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Tests\TestCase;

class PayrollEnhancementsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(PermissionSeeder::class);
        $this->seed(SettingSeeder::class);
    }

    public function test_can_attach_excel_and_pdf_before_approval_and_company_setting_enforces_mandatory_documents(): void
    {
        $tenant = Tenant::factory()->create();
        app(TenantManager::class)->set($tenant);

        $admin = User::factory()->create(['tenant_id' => $tenant->id, 'is_active' => true]);
        $admin->assignRole('admin');
        $this->actingAs($admin, 'sanctum');

        $emp = Employee::factory()->create(['tenant_id' => $tenant->id]);

        $period = PayrollPeriod::query()->create([
            'tenant_id' => $tenant->id,
            'name' => 'Dezembro/2026',
            'period_type' => 'monthly',
            'period_start' => '2026-12-01',
            'period_end' => '2026-12-31',
            'status' => 'completed',
        ]);

        PayrollRecord::query()->create([
            'tenant_id' => $tenant->id,
            'payroll_period_id' => $period->id,
            'employee_id' => $emp->id,
            'base_salary' => 100000,
            'gross_salary' => 100000,
            'total_earnings' => 100000,
            'total_deductions' => 3000,
            'total_taxes' => 0,
            'net_salary' => 97000,
            'employer_inss' => 8000,
            'employer_cost' => 108000,
            'status' => 'calculated',
        ]);

        // Ativar obrigatoriedade de documentos na folha para esta empresa
        Setting::updateOrCreate(
            ['tenant_id' => $tenant->id, 'group' => 'payroll', 'key' => 'documents.require_attachments'],
            ['value' => true, 'type' => 'boolean'],
        );

        // Sem documento anexo -> close deve falhar com 422
        $this->postJson("/api/v1/payroll/periods/{$period->id}/close")
            ->assertStatus(422);

        // Mesmo no estado 'completed', deve aceitar upload de ficheiro único Excel (.xlsx) e depois substituir por PDF
        $xlsxFile = UploadedFile::fake()->create(
            'folha-dezembro.xlsx',
            120,
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        );

        $this->post("/api/v1/payroll/periods/{$period->id}/attachment", [
            'file' => $xlsxFile,
        ])
            ->assertOk()
            ->assertJsonPath('data.has_attachment', true)
            ->assertJsonPath('data.attachment.name', 'folha-dezembro.xlsx');

        // Substituir por PDF (deve manter apenas um ficheiro por período)
        $pdfFile = UploadedFile::fake()->create('folha-dezembro-corrigida.pdf', 150, 'application/pdf');
        $this->post("/api/v1/payroll/periods/{$period->id}/attachment", [
            'file' => $pdfFile,
        ])
            ->assertOk()
            ->assertJsonPath('data.has_attachment', true)
            ->assertJsonPath('data.attachment.name', 'folha-dezembro-corrigida.pdf');

        // Descarregar o anexo único
        $this->get("/api/v1/payroll/periods/{$period->id}/attachment/download")
            ->assertOk();

        // Agora com documento anexo -> close e pay devem funcionar
        $this->postJson("/api/v1/payroll/periods/{$period->id}/close")
            ->assertOk();

        $this->postJson("/api/v1/payroll/periods/{$period->id}/pay")
            ->assertOk();

        // Remover o anexo limpa os campos
        $this->deleteJson("/api/v1/payroll/periods/{$period->id}/attachment")
            ->assertOk()
            ->assertJsonPath('data.has_attachment', false)
            ->assertJsonPath('data.attachment', null);
    }

    public function test_company_without_mandatory_documents_can_close_without_attachments(): void
    {
        $tenant = Tenant::factory()->create();
        app(TenantManager::class)->set($tenant);

        $admin = User::factory()->create(['tenant_id' => $tenant->id, 'is_active' => true]);
        $admin->assignRole('admin');
        $this->actingAs($admin, 'sanctum');

        $period = PayrollPeriod::query()->create([
            'tenant_id' => $tenant->id,
            'name' => 'Novembro/2026',
            'period_type' => 'monthly',
            'period_start' => '2026-11-01',
            'period_end' => '2026-11-30',
            'status' => 'completed',
        ]);

        Setting::updateOrCreate(
            ['tenant_id' => $tenant->id, 'group' => 'payroll', 'key' => 'documents.require_attachments'],
            ['value' => false, 'type' => 'boolean'],
        );

        $this->postJson("/api/v1/payroll/periods/{$period->id}/close")
            ->assertOk();
    }

    public function test_employee_payroll_history_returns_organized_per_period_earnings_and_deductions(): void
    {
        $tenant = Tenant::factory()->create(['currency' => 'AOA']);
        app(TenantManager::class)->set($tenant);

        $admin = User::factory()->create(['tenant_id' => $tenant->id, 'is_active' => true]);
        $admin->assignRole('admin');
        $this->actingAs($admin, 'sanctum');

        $emp = Employee::factory()->create(['tenant_id' => $tenant->id]);

        $oct = PayrollPeriod::query()->create([
            'tenant_id' => $tenant->id,
            'name' => 'Outubro/2026',
            'period_type' => 'monthly',
            'period_start' => '2026-10-01',
            'period_end' => '2026-10-31',
            'status' => 'paid',
        ]);

        $recOct = PayrollRecord::query()->create([
            'tenant_id' => $tenant->id,
            'payroll_period_id' => $oct->id,
            'employee_id' => $emp->id,
            'base_salary' => 100000,
            'gross_salary' => 120000,
            'total_earnings' => 120000,
            'total_deductions' => 8600,
            'total_taxes' => 2000,
            'net_salary' => 109400,
            'employer_inss' => 9600,
            'employer_cost' => 129600,
            'status' => 'paid',
        ]);

        PayrollRecordItem::query()->create([
            'tenant_id' => $tenant->id,
            'payroll_record_id' => $recOct->id,
            'type' => 'earning',
            'category' => 'earning',
            'code' => 'base_salary',
            'name' => 'Salário Base',
            'base_amount' => 100000,
            'amount' => 100000,
        ]);
        PayrollRecordItem::query()->create([
            'tenant_id' => $tenant->id,
            'payroll_record_id' => $recOct->id,
            'type' => 'earning',
            'category' => 'earning',
            'code' => 'meal_subsidy',
            'name' => 'Subsídio de Alimentação',
            'base_amount' => 20000,
            'amount' => 20000,
        ]);
        PayrollRecordItem::query()->create([
            'tenant_id' => $tenant->id,
            'payroll_record_id' => $recOct->id,
            'type' => 'deduction',
            'category' => 'deduction',
            'code' => 'inss',
            'name' => 'INSS (3%)',
            'base_amount' => 120000,
            'rate' => 3.0,
            'amount' => -3600,
        ]);
        PayrollRecordItem::query()->create([
            'tenant_id' => $tenant->id,
            'payroll_record_id' => $recOct->id,
            'type' => 'deduction',
            'category' => 'deduction',
            'code' => 'advance',
            'name' => 'Adiantamento Salarial',
            'base_amount' => 5000,
            'amount' => -5000,
        ]);
        PayrollRecordItem::query()->create([
            'tenant_id' => $tenant->id,
            'payroll_record_id' => $recOct->id,
            'type' => 'tax',
            'category' => 'tax',
            'code' => 'irt',
            'name' => 'IRT',
            'base_amount' => 116400,
            'amount' => -2000,
        ]);

        $res = $this->getJson("/api/v1/employees/{$emp->id}/payroll-history")
            ->assertOk();

        $res->assertJsonPath('data.currency', 'AOA');
        $res->assertJsonPath('data.summary.periods_count', 1);
        $this->assertSame(120000.0, (float) $res->json('data.summary.total_earnings'));
        $this->assertSame(10600.0, (float) $res->json('data.summary.total_deductions'));
        $this->assertSame(3600.0, (float) $res->json('data.summary.total_inss'));
        $this->assertSame(2000.0, (float) $res->json('data.summary.total_irt'));
        $this->assertSame(5000.0, (float) $res->json('data.summary.total_other_deductions'));
        $this->assertSame(109400.0, (float) $res->json('data.summary.total_net'));
        $this->assertCount(2, $res->json('data.records.0.earnings_items'));
        $this->assertCount(3, $res->json('data.records.0.deduction_items'));
    }

    public function test_additional_and_manual_earning_components_enter_gross_salary_and_additional_earnings(): void
    {
        $tenant = Tenant::factory()->create(['currency' => 'AOA']);
        app(TenantManager::class)->set($tenant);

        $admin = User::factory()->create(['tenant_id' => $tenant->id, 'is_active' => true]);
        $admin->assignRole('admin');
        $this->actingAs($admin, 'sanctum');

        $emp = Employee::factory()->create([
            'tenant_id' => $tenant->id,
            'status' => 'active',
            'hired_at' => '2025-01-01',
        ]);
        \App\Models\EmployeeContract::create([
            'tenant_id' => $tenant->id,
            'employee_id' => $emp->id,
            'contract_type' => 'indefinite',
            'start_date' => '2025-01-01',
            'base_salary' => 100000,
            'status' => 'active',
        ]);

        $period = PayrollPeriod::query()->create([
            'tenant_id' => $tenant->id,
            'name' => 'Dezembro/2026',
            'period_type' => 'monthly',
            'period_start' => '2026-12-01',
            'period_end' => '2026-12-31',
            'status' => 'open',
        ]);

        $this->postJson("/api/v1/payroll/periods/{$period->id}/process", [
            'employee_ids' => [$emp->id],
        ])->assertOk();

        $this->postJson("/api/v1/payroll/periods/{$period->id}/recalculate", [
            'records' => [[
                'employee_id' => $emp->id,
                'components' => [
                    'additional_allowance' => 15000,
                    'custom_housing_bonus' => 10000,
                ],
                'extra_items' => [[
                    'name' => 'Prémio Especial',
                    'type' => 'earning',
                    'amount' => 5000,
                ]],
            ]],
        ])
            ->assertOk()
            ->assertJsonPath('data.records.0.base_salary', 100000)
            ->assertJsonPath('data.records.0.additional_earnings', 30000)
            ->assertJsonPath('data.records.0.gross_salary', 130000)
            ->assertJsonPath('data.records.0.total_earnings', 130000);
    }
}
