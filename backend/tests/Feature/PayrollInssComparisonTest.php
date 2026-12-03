<?php

namespace Tests\Feature;

use App\Models\Employee;
use App\Models\PayrollPeriod;
use App\Models\PayrollRecord;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Payroll\PayrollInssComparisonService;
use App\Services\Tenant\TenantManager;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\SettingSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PayrollInssComparisonTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(PermissionSeeder::class);
        $this->seed(SettingSeeder::class);
    }

    public function test_inss_overview_picks_latest_calculated_or_later_period_and_ignores_open(): void
    {
        $tenant = Tenant::factory()->create();
        app(TenantManager::class)->set($tenant);

        $admin = User::factory()->create(['tenant_id' => $tenant->id, 'is_active' => true]);
        $admin->assignRole('admin');
        $this->actingAs($admin, 'sanctum');

        $emp = Employee::factory()->create([
            'tenant_id' => $tenant->id,
            'first_name' => 'Armando',
            'last_name' => 'Jonas',
            'social_security_id' => '006576455',
        ]);

        $completedPeriod = PayrollPeriod::query()->create([
            'tenant_id' => $tenant->id,
            'name' => 'Outubro/2026',
            'period_type' => 'monthly',
            'period_start' => '2026-10-01',
            'period_end' => '2026-10-31',
            'status' => 'completed',
        ]);

        PayrollRecord::query()->create([
            'tenant_id' => $tenant->id,
            'payroll_period_id' => $completedPeriod->id,
            'employee_id' => $emp->id,
            'base_salary' => 100000,
            'gross_salary' => 135000,
            'inss_base' => 135000,
            'employer_inss_base' => 135000,
            'total_earnings' => 135000,
            'total_deductions' => 4050,
            'employer_inss' => 10800,
            'total_taxes' => 0,
            'net_salary' => 130950,
            'status' => 'calculated',
        ]);

        // Período mais recente em aberto não deve ser selecionado
        PayrollPeriod::query()->create([
            'tenant_id' => $tenant->id,
            'name' => 'Novembro/2026',
            'period_type' => 'monthly',
            'period_start' => '2026-11-01',
            'period_end' => '2026-11-30',
            'status' => 'open',
        ]);

        $res = $this->getJson('/api/v1/payroll/inss-overview')->assertOk();

        $res->assertJsonPath('data.period.id', $completedPeriod->id);
        $res->assertJsonCount(1, 'data.rows');
        $res->assertJsonPath('data.rows.0.social_security_id', '006576455');
        $this->assertSame(100000.0, (float) $res->json('data.rows.0.base_salary'));
        $this->assertSame(35000.0, (float) $res->json('data.rows.0.additional_remunerations'));
        $this->assertSame(135000.0, (float) $res->json('data.rows.0.inss_base'));

        // Filtro explícito por mês e ano sem folha devolve period=null
        $this->getJson('/api/v1/payroll/inss-overview?month=9&year=2026')
            ->assertOk()
            ->assertJsonPath('data.period', null);

        // Filtro explícito por mês e ano com folha devolve o período correspondente
        $this->getJson('/api/v1/payroll/inss-overview?month=10&year=2026')
            ->assertOk()
            ->assertJsonPath('data.period.id', $completedPeriod->id);
    }

    public function test_inss_virtual_pdf_parser_and_comparison_detects_aligned_and_mismatched_rows(): void
    {
        $tenant = Tenant::factory()->create();
        app(TenantManager::class)->set($tenant);

        $emp1 = Employee::factory()->create([
            'tenant_id' => $tenant->id,
            'first_name' => 'Armando Tchivinda',
            'last_name' => 'Jonas',
            'social_security_id' => '006576455',
        ]);
        $emp2 = Employee::factory()->create([
            'tenant_id' => $tenant->id,
            'first_name' => 'Modesto Muatxinguenji',
            'last_name' => 'Xamulengo',
            'social_security_id' => '007402875',
        ]);

        $period = PayrollPeriod::query()->create([
            'tenant_id' => $tenant->id,
            'name' => 'Outubro/2026',
            'period_type' => 'monthly',
            'period_start' => '2026-10-01',
            'period_end' => '2026-10-31',
            'status' => 'paid',
        ]);

        PayrollRecord::query()->create([
            'tenant_id' => $tenant->id,
            'payroll_period_id' => $period->id,
            'employee_id' => $emp1->id,
            'base_salary' => 100000,
            'gross_salary' => 135000,
            'inss_base' => 135000,
            'employer_inss_base' => 135000,
            'total_earnings' => 135000,
            'total_deductions' => 4050,
            'employer_inss' => 10800,
            'total_taxes' => 0,
            'net_salary' => 130950,
            'status' => 'paid',
        ]);

        PayrollRecord::query()->create([
            'tenant_id' => $tenant->id,
            'payroll_period_id' => $period->id,
            'employee_id' => $emp2->id,
            'base_salary' => 50000,
            'gross_salary' => 50000,
            'inss_base' => 50000,
            'employer_inss_base' => 50000,
            'total_earnings' => 50000,
            'total_deductions' => 1500,
            'employer_inss' => 4000,
            'total_taxes' => 0,
            'net_salary' => 48500,
            'status' => 'paid',
        ]);

        $pdfText = <<<'TXT'
E FOLHA DE REMUNERAÇÕES DO MÊS DE OUTUBRO DE 2026
Nome                       Inscrição no INSS   Taxa Segurado   Taxa Contribuinte   Salário Base   Remunerações Adicionais   Total
ARMANDO TCHIVINDA JONAS    006576455           3%              8%                  100.000,00     35.000,00                 135.000,00
MODESTO MUATXINGUENJI      007402875           3%              8%                  0,00           0,00                      0,00
XAMULENGO
XADRAC JOÃO ATILASWANE     006804910           3%              8%                  100.000,00     0,00                      100.000,00
Total Remunerações                                                                 200.000,00     35.000,00                 235.000,00
Total Parcela Segurado 3%                                                          6.000,00       1.050,00                  7.050,00
Total Parcela Contribuinte 8%                                                      16.000,00      2.800,00                  18.800,00
Total Contribuições                                                                                                         25.850,00
TXT;

        $service = app(PayrollInssComparisonService::class);
        $parsed = $service->parseInssVirtualPdf($pdfText);

        $this->assertSame('OUTUBRO DE 2026', $parsed['month_label']);
        $this->assertCount(3, $parsed['rows']);
        $this->assertSame('MODESTO MUATXINGUENJI XAMULENGO', $parsed['rows'][1]['name']);

        $report = $service->compareParsedPdfWithSystem($parsed, $period->id);

        $this->assertFalse($report['aligned']);
        $this->assertSame(1, $report['summary']['matched_aligned']);
        $this->assertSame(1, $report['summary']['matched_with_differences']);
        $this->assertSame(1, $report['summary']['only_in_pdf']);
        $this->assertSame(0, $report['summary']['only_in_system']);

        $modestoRow = collect($report['rows'])->firstWhere('social_security_id', '007402875');
        $this->assertSame('mismatch', $modestoRow['status']);
        $this->assertNotEmpty($modestoRow['differences']);
    }
}
