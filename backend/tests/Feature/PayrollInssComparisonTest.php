<?php

namespace Tests\Feature;

use App\Models\Employee;
use App\Models\PayrollInssComparison;
use App\Models\PayrollPeriod;
use App\Models\PayrollRecord;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Payroll\CompanyPayrollDossierService;
use App\Services\Payroll\PayrollInssComparisonService;
use App\Services\Tenant\TenantManager;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\SettingSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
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

    public function test_inss_comparison_handles_zero_base_salary_alerts_and_omits_both_zero(): void
    {
        $tenant = Tenant::factory()->create();
        app(TenantManager::class)->set($tenant);

        // 1. Sistema = 0, PDF > 0 -> deve alertar
        $empSysZero = Employee::factory()->create([
            'tenant_id' => $tenant->id,
            'first_name' => 'Carlos',
            'last_name' => 'ZeroSistema',
            'social_security_id' => '111111111',
        ]);

        // 2. Sistema > 0, PDF = 0 -> deve alertar
        $empPdfZero = Employee::factory()->create([
            'tenant_id' => $tenant->id,
            'first_name' => 'Maria',
            'last_name' => 'ZeroPdf',
            'social_security_id' => '222222222',
        ]);

        // 3. Ambos = 0 -> não deve aparecer na comparação
        $empBothZero = Employee::factory()->create([
            'tenant_id' => $tenant->id,
            'first_name' => 'Pedro',
            'last_name' => 'AmbosZero',
            'social_security_id' => '333333333',
        ]);

        // 4. Só no sistema com salário base = 0 e inss_base = 0 -> não deve aparecer
        $empOnlySysZero = Employee::factory()->create([
            'tenant_id' => $tenant->id,
            'first_name' => 'Joana',
            'last_name' => 'SoSistemaZero',
            'social_security_id' => '444444444',
        ]);

        $period = PayrollPeriod::query()->create([
            'tenant_id' => $tenant->id,
            'name' => 'Novembro/2026',
            'period_type' => 'monthly',
            'period_start' => '2026-11-01',
            'period_end' => '2026-11-30',
            'status' => 'completed',
        ]);

        foreach ([
            [$empSysZero, 0, 0],
            [$empPdfZero, 80000, 80000],
            [$empBothZero, 0, 0],
            [$empOnlySysZero, 0, 0],
        ] as [$emp, $base, $inssBase]) {
            PayrollRecord::query()->create([
                'tenant_id' => $tenant->id,
                'payroll_period_id' => $period->id,
                'employee_id' => $emp->id,
                'base_salary' => $base,
                'gross_salary' => $inssBase,
                'inss_base' => $inssBase,
                'employer_inss_base' => $inssBase,
                'total_earnings' => $inssBase,
                'total_deductions' => round($inssBase * 0.03, 2),
                'employer_inss' => round($inssBase * 0.08, 2),
                'total_taxes' => 0,
                'net_salary' => round($inssBase * 0.97, 2),
                'status' => 'calculated',
            ]);
        }

        // 5. Só no PDF com salário base = 0 e total = 0 (555555555) -> não deve aparecer
        $pdfText = <<<'TXT'
E FOLHA DE REMUNERAÇÕES DO MÊS DE NOVEMBRO DE 2026
Nome                       Inscrição no INSS   Taxa Segurado   Taxa Contribuinte   Salário Base   Remunerações Adicionais   Total
CARLOS ZEROSISTEMA         111111111           3%              8%                  75.000,00      0,00                      75.000,00
MARIA ZEROPDF              222222222           3%              8%                  0,00           0,00                      0,00
PEDRO AMBOSZERO            333333333           3%              8%                  0,00           0,00                      0,00
LUIS SOPDFZERO             555555555           3%              8%                  0,00           0,00                      0,00
Total Remunerações                                                                 75.000,00      0,00                      75.000,00
Total Parcela Segurado 3%                                                          2.250,00       0,00                      2.250,00
Total Parcela Contribuinte 8%                                                      6.000,00       0,00                      6.000,00
Total Contribuições                                                                                                         8.250,00
TXT;

        $service = app(PayrollInssComparisonService::class);
        $parsed = $service->parseInssVirtualPdf($pdfText);
        $report = $service->compareParsedPdfWithSystem($parsed, $period->id);

        $rows = collect($report['rows']);

        // Apenas Carlos (sys=0, pdf>0) e Maria (sys>0, pdf=0) devem constar
        $this->assertCount(2, $rows);
        $this->assertSame(0, $report['summary']['matched_aligned']);
        $this->assertSame(2, $report['summary']['matched_with_differences']);
        $this->assertSame(0, $report['summary']['only_in_pdf']);
        $this->assertSame(0, $report['summary']['only_in_system']);

        // Ambos = 0, só no sistema = 0, só no PDF = 0 devem ser omitidos
        $this->assertNull($rows->firstWhere('social_security_id', '333333333'));
        $this->assertNull($rows->firstWhere('social_security_id', '444444444'));
        $this->assertNull($rows->firstWhere('social_security_id', '555555555'));

        // Alerta quando sistema = 0 e PDF > 0
        $carlosRow = $rows->firstWhere('social_security_id', '111111111');
        $this->assertNotNull($carlosRow);
        $this->assertSame('mismatch', $carlosRow['status']);
        $carlosBaseDiff = collect($carlosRow['differences'])->firstWhere('field', 'base_salary');
        $this->assertNotNull($carlosBaseDiff);
        $this->assertSame('Salário Base (Zero no Sistema)', $carlosBaseDiff['label']);
        $this->assertStringContainsString('0,00 no sistema', $carlosBaseDiff['message']);

        // Alerta quando sistema > 0 e PDF = 0
        $mariaRow = $rows->firstWhere('social_security_id', '222222222');
        $this->assertNotNull($mariaRow);
        $this->assertSame('mismatch', $mariaRow['status']);
        $mariaBaseDiff = collect($mariaRow['differences'])->firstWhere('field', 'base_salary');
        $this->assertNotNull($mariaBaseDiff);
        $this->assertSame('Salário Base (Zero no PDF INSS)', $mariaBaseDiff['label']);
        $this->assertStringContainsString('0,00 no PDF do INSS', $mariaBaseDiff['message']);
    }

    public function test_inss_pdf_comparison_uses_groq_ai_extraction_and_merges_multipage_results(): void
    {
        config([
            'services.groq.key' => 'test-groq-key',
            'services.groq.base_url' => 'https://api.groq.com/openai/v1',
            'services.groq.model' => 'qwen/qwen3.8-27b',
        ]);

        $tenant = Tenant::factory()->create();
        app(TenantManager::class)->set($tenant);

        $emp1 = Employee::factory()->create([
            'tenant_id' => $tenant->id,
            'first_name' => 'Modesto Muatxinguenji',
            'last_name' => 'Xamulengo dos Santos',
            'social_security_id' => '007402875',
        ]);
        $emp2 = Employee::factory()->create([
            'tenant_id' => $tenant->id,
            'first_name' => 'Helena Domingos',
            'last_name' => 'Baptista Ferreira',
            'social_security_id' => '008812345',
        ]);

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
            'employee_id' => $emp1->id,
            'base_salary' => 100000,
            'gross_salary' => 120000,
            'inss_base' => 120000,
            'employer_inss_base' => 120000,
            'total_earnings' => 120000,
            'total_deductions' => 3600,
            'employer_inss' => 9600,
            'total_taxes' => 0,
            'net_salary' => 116400,
            'details' => ['breakdown' => [['code' => 'inss', 'amount' => -3600]]],
            'status' => 'calculated',
        ]);

        PayrollRecord::query()->create([
            'tenant_id' => $tenant->id,
            'payroll_period_id' => $period->id,
            'employee_id' => $emp2->id,
            'base_salary' => 80000,
            'gross_salary' => 80000,
            'inss_base' => 80000,
            'employer_inss_base' => 80000,
            'total_earnings' => 80000,
            'total_deductions' => 2400,
            'employer_inss' => 6400,
            'total_taxes' => 0,
            'net_salary' => 77600,
            'details' => ['breakdown' => [['code' => 'inss', 'amount' => -2400]]],
            'status' => 'calculated',
        ]);

        Http::fake([
            'https://api.groq.com/openai/v1/chat/completions' => Http::sequence()
                ->push([
                    'choices' => [[
                        'message' => [
                            'content' => json_encode([
                                'month_label' => 'DEZEMBRO DE 2026',
                                'rows' => [[
                                    'name' => 'MODESTO MUATXINGUENJI XAMULENGO DOS SANTOS',
                                    'social_security_id' => '007402875',
                                    'employee_rate' => 3,
                                    'employer_rate' => 8,
                                    'base_salary' => 100000,
                                    'additional_remunerations' => 20000,
                                    'total' => 120000,
                                ]],
                                'footer_totals' => null,
                            ]),
                        ],
                    ]],
                ], 200)
                ->push([
                    'choices' => [[
                        'message' => [
                            'content' => json_encode([
                                'month_label' => 'DEZEMBRO DE 2026',
                                'rows' => [[
                                    'name' => 'HELENA DOMINGOS BAPTISTA FERREIRA',
                                    'social_security_id' => '008812345',
                                    'employee_rate' => 3,
                                    'employer_rate' => 8,
                                    'base_salary' => 80000,
                                    'additional_remunerations' => 0,
                                    'total' => 80000,
                                ]],
                                'footer_totals' => [
                                    'total_base_salary' => 180000,
                                    'total_additional_remunerations' => 20000,
                                    'total_inss_base' => 200000,
                                    'total_employee_inss' => 6000,
                                    'total_employer_inss' => 16000,
                                    'total_inss' => 22000,
                                ],
                            ]),
                        ],
                    ]],
                ], 200),
        ]);

        $multiPageText = "PÁGINA 1\nMODESTO MUATXINGUENJI\nXAMULENGO DOS SANTOS 007402875\f"
            ."PÁGINA 2\nHELENA DOMINGOS\nBAPTISTA FERREIRA 008812345\f"
            ."PÁGINA 3\nTotal Remunerações 180.000,00 20.000,00 200.000,00";

        $fakePdf = UploadedFile::fake()->create('inss-multipage.pdf', 100, 'application/pdf');
        $service = app(PayrollInssComparisonService::class);
        $parsed = $service->parseInssPdfWithAi($fakePdf, $multiPageText);

        Http::assertSentCount(2);
        $this->assertSame('DEZEMBRO DE 2026', $parsed['month_label']);
        $this->assertCount(2, $parsed['rows']);
        $this->assertSame('MODESTO MUATXINGUENJI XAMULENGO DOS SANTOS', $parsed['rows'][0]['name']);
        $this->assertSame('HELENA DOMINGOS BAPTISTA FERREIRA', $parsed['rows'][1]['name']);

        $report = $service->compareParsedPdfWithSystem($parsed, $period->id);
        $this->assertTrue($report['aligned']);
        $this->assertSame(2, $report['summary']['matched_aligned']);
        $this->assertSame(0, $report['summary']['total_issues']);
    }

    public function test_inss_comparison_ignores_missing_or_mismatched_niss_warnings(): void
    {
        $tenant = Tenant::factory()->create();
        app(TenantManager::class)->set($tenant);

        $empMissingNiss = Employee::factory()->create([
            'tenant_id' => $tenant->id,
            'first_name' => 'António',
            'last_name' => 'SemNiss',
            'social_security_id' => null,
        ]);
        $empDifferentNiss = Employee::factory()->create([
            'tenant_id' => $tenant->id,
            'first_name' => 'Beatriz',
            'last_name' => 'NissDiferente',
            'social_security_id' => '999999999',
        ]);

        $period = PayrollPeriod::query()->create([
            'tenant_id' => $tenant->id,
            'name' => 'Dezembro/2026',
            'period_type' => 'monthly',
            'period_start' => '2026-12-01',
            'period_end' => '2026-12-31',
            'status' => 'completed',
        ]);

        foreach ([
            [$empMissingNiss, 100000],
            [$empDifferentNiss, 100000],
        ] as [$emp, $salary]) {
            PayrollRecord::query()->create([
                'tenant_id' => $tenant->id,
                'payroll_period_id' => $period->id,
                'employee_id' => $emp->id,
                'base_salary' => $salary,
                'gross_salary' => $salary,
                'inss_base' => $salary,
                'employer_inss_base' => $salary,
                'total_earnings' => $salary,
                'total_deductions' => 3000,
                'employer_inss' => 8000,
                'total_taxes' => 0,
                'net_salary' => 97000,
                'details' => ['breakdown' => [['code' => 'inss', 'amount' => -3000]]],
                'status' => 'calculated',
            ]);
        }

        $pdfText = <<<'TXT'
E FOLHA DE REMUNERAÇÕES DO MÊS DE DEZEMBRO DE 2026
Nome                       Inscrição no INSS   Taxa Segurado   Taxa Contribuinte   Salário Base   Remunerações Adicionais   Total
ANTÓNIO SEMNISS            001234567           3%              8%                  100.000,00     0,00                      100.000,00
BEATRIZ NISSDIFERENTE      007654321           3%              8%                  100.000,00     0,00                      100.000,00
Total Remunerações                                                                 200.000,00     0,00                      200.000,00
Total Parcela Segurado 3%                                                          6.000,00       0,00                      6.000,00
Total Parcela Contribuinte 8%                                                      16.000,00      0,00                      16.000,00
Total Contribuições                                                                                                         22.000,00
TXT;

        $service = app(PayrollInssComparisonService::class);
        $parsed = $service->parseInssVirtualPdf($pdfText);
        $report = $service->compareParsedPdfWithSystem($parsed, $period->id);

        $this->assertTrue($report['aligned']);
        $this->assertSame(2, $report['summary']['matched_aligned']);
        $this->assertSame(0, $report['summary']['matched_with_differences']);
        $this->assertSame(0, $report['summary']['total_issues']);
    }

    public function test_inss_multipage_pdf_parses_vertically_centered_multiline_names_across_all_pages(): void
    {
        $tenant = Tenant::factory()->create();
        app(TenantManager::class)->set($tenant);

        $employees = [
            ['first_name' => 'Adao Feleciano', 'last_name' => 'Gunza', 'niss' => '000794497'],
            ['first_name' => 'Agostinho Sachingongo', 'last_name' => 'Cutala Ndjilendjile', 'niss' => '007607801'],
            ['first_name' => 'Dionísio Bunguso Mundadi', 'last_name' => 'Ndungula', 'niss' => '007586009'],
            ['first_name' => 'Edson Patrício Ferreira', 'last_name' => 'Moreira', 'niss' => '004243842'],
            ['first_name' => 'Vitorino Sambumbua Catima', 'last_name' => 'Camongo', 'niss' => '007607774'],
        ];

        $period = PayrollPeriod::query()->create([
            'tenant_id' => $tenant->id,
            'name' => 'Novembro/2026',
            'period_type' => 'monthly',
            'period_start' => '2026-11-01',
            'period_end' => '2026-11-30',
            'status' => 'completed',
        ]);

        foreach ($employees as $data) {
            $emp = Employee::factory()->create([
                'tenant_id' => $tenant->id,
                'first_name' => $data['first_name'],
                'last_name' => $data['last_name'],
                'social_security_id' => $data['niss'],
            ]);

            PayrollRecord::query()->create([
                'tenant_id' => $tenant->id,
                'payroll_period_id' => $period->id,
                'employee_id' => $emp->id,
                'base_salary' => 100000,
                'gross_salary' => 100000,
                'inss_base' => 100000,
                'employer_inss_base' => 100000,
                'total_earnings' => 100000,
                'total_deductions' => 3000,
                'employer_inss' => 8000,
                'total_taxes' => 0,
                'net_salary' => 97000,
                'details' => ['breakdown' => [['code' => 'inss', 'amount' => -3000]]],
                'status' => 'calculated',
            ]);
        }

        $pdfText = <<<'TXT'
09/12/26, 09:20                     Gerir folhas de remunerações - INSS Virtual
E FOLHA DE REMUNERAÇÕES DO MÊS DE NOVEMBRO DE 2026
                           Inscrição no   Taxa       Taxa                           Remunerações
Nome                       INSS           Segurado   Contribuinte   Salário Base    Adicionais    Total
ADAO FELECIANO GUNZA       000794497      3%         8%             100.000,00      0,00          100.000,00
AGOSTINHO SACHINGONGO
CUTALA                     007607801      3%         8%             100.000,00      0,00          100.000,00
NDJILENDJILE
Total Remunerações                                                  500.000,00      0,00          500.000,00
Total Parcela Segurado 3%                                           15.000,00       0,00          15.000,00
Total Parcela Contribuinte 8%                                       40.000,00       0,00          40.000,00
Total Contribuições                                                                               55.000,00
https://virtual.inss.gov.ao/FolhaDeRemuneracao                                                    1/3
09/12/26, 09:20                     Gerir folhas de remunerações - INSS Virtual
                           Inscrição no   Taxa       Taxa                           Remunerações
Nome                       INSS           Segurado   Contribuinte   Salário Base    Adicionais    Total
DIONÍSIO BUNGUSO MUNDADI
                           007586009      3%         8%             100.000,00      0,00          100.000,00
NDUNGULA
EDSON PATRÍCIO FERREIRA
MOREIRA                    004243842      3%         8%             100.000,00      0,00          100.000,00
Total Remunerações                                                  500.000,00      0,00          500.000,00
Total Parcela Segurado 3%                                           15.000,00       0,00          15.000,00
Total Parcela Contribuinte 8%                                       40.000,00       0,00          40.000,00
Total Contribuições                                                                               55.000,00
https://virtual.inss.gov.ao/FolhaDeRemuneracao                                                    2/3
09/12/26, 09:20                     Gerir folhas de remunerações - INSS Virtual
                           Inscrição no   Taxa       Taxa                           Remunerações
Nome                       INSS           Segurado   Contribuinte   Salário Base    Adicionais    Total
VITORINO SAMBUMBUA CATIMA
                           007607774      3%         8%             100.000,00      0,00          100.000,00
CAMONGO
Total Remunerações                                                  500.000,00      0,00          500.000,00
Total Parcela Segurado 3%                                           15.000,00       0,00          15.000,00
Total Parcela Contribuinte 8%                                       40.000,00       0,00          40.000,00
Total Contribuições                                                                               55.000,00
Mostrando de 1 até 5 de 5 registos
https://virtual.inss.gov.ao/FolhaDeRemuneracao                                                    3/3
TXT;

        $service = app(PayrollInssComparisonService::class);
        $parsed = $service->parseInssVirtualPdf($pdfText);

        $this->assertSame('NOVEMBRO DE 2026', $parsed['month_label']);
        $this->assertCount(5, $parsed['rows']);
        $this->assertSame('ADAO FELECIANO GUNZA', $parsed['rows'][0]['name']);
        $this->assertSame('AGOSTINHO SACHINGONGO CUTALA NDJILENDJILE', $parsed['rows'][1]['name']);
        $this->assertSame('DIONÍSIO BUNGUSO MUNDADI NDUNGULA', $parsed['rows'][2]['name']);
        $this->assertSame('EDSON PATRÍCIO FERREIRA MOREIRA', $parsed['rows'][3]['name']);
        $this->assertSame('VITORINO SAMBUMBUA CATIMA CAMONGO', $parsed['rows'][4]['name']);

        $report = $service->compareParsedPdfWithSystem($parsed, $period->id);

        $this->assertTrue($report['aligned']);
        $this->assertSame(5, $report['summary']['matched_aligned']);
        $this->assertSame(0, $report['summary']['only_in_system']);
        $this->assertSame(0, $report['summary']['only_in_pdf']);
        $this->assertSame(0, $report['summary']['total_issues']);
    }

    public function test_inss_comparison_supports_excel_spreadsheet_upload(): void
    {
        $tenant = Tenant::factory()->create();
        app(TenantManager::class)->set($tenant);

        $emp1 = Employee::factory()->create([
            'tenant_id' => $tenant->id,
            'first_name' => 'Dionísio Bunguso Mundadi',
            'last_name' => 'Ndungula',
            'social_security_id' => '007586009',
        ]);
        $emp2 = Employee::factory()->create([
            'tenant_id' => $tenant->id,
            'first_name' => 'Adao Feleciano',
            'last_name' => 'Gunza',
            'social_security_id' => '000794497',
        ]);

        $period = PayrollPeriod::query()->create([
            'tenant_id' => $tenant->id,
            'name' => 'Novembro/2026',
            'period_type' => 'monthly',
            'period_start' => '2026-11-01',
            'period_end' => '2026-11-30',
            'status' => 'completed',
        ]);

        foreach ([$emp1, $emp2] as $emp) {
            PayrollRecord::query()->create([
                'tenant_id' => $tenant->id,
                'payroll_period_id' => $period->id,
                'employee_id' => $emp->id,
                'base_salary' => 100000,
                'gross_salary' => 100000,
                'inss_base' => 100000,
                'employer_inss_base' => 100000,
                'total_earnings' => 100000,
                'total_deductions' => 3000,
                'employer_inss' => 8000,
                'total_taxes' => 0,
                'net_salary' => 97000,
                'details' => ['breakdown' => [['code' => 'inss', 'amount' => -3000]]],
                'status' => 'calculated',
            ]);
        }

        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->fromArray([
            ['FOLHA DE REMUNERAÇÕES DO MÊS DE NOVEMBRO DE 2026'],
            ['Nome', 'Inscrição no INSS', 'Taxa Segurado', 'Taxa Contribuinte', 'Salário Base', 'Remunerações Adicionais', 'Total'],
            ['DIONÍSIO BUNGUSO MUNDADI NDUNGULA', '007586009', 0.03, 0.08, 100000, 0, 100000],
            ['ADAO FELECIANO GUNZA', '000794497', '3%', '8%', '100.000,00', '0,00', '100.000,00'],
            ['Total Remunerações', '', '', '', 200000, 0, 200000],
            ['Total Parcela Segurado 3%', '', '', '', 6000, 0, 6000],
            ['Total Parcela Contribuinte 8%', '', '', '', 16000, 0, 16000],
            ['Total Contribuições', '', '', '', '', '', 22000],
        ]);

        $tmpPath = tempnam(sys_get_temp_dir(), 'inss_').'.xlsx';
        (new Xlsx($spreadsheet))->save($tmpPath);

        try {
            $uploaded = new UploadedFile(
                $tmpPath,
                'folha-inss.xlsx',
                'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                null,
                true,
            );

            $service = app(PayrollInssComparisonService::class);
            $report = $service->compareWithFile($uploaded, $period->id);

            $this->assertTrue($report['aligned']);
            $this->assertSame('NOVEMBRO DE 2026', $report['pdf_meta']['month_label']);
            $this->assertSame(2, $report['summary']['matched_aligned']);
            $this->assertSame(0, $report['summary']['total_issues']);
            $this->assertSame(22000.0, $report['pdf_meta']['totals']['total_inss']);
        } finally {
            @unlink($tmpPath);
        }
    }

    public function test_inss_approval_report_excludes_non_inss_companies_and_includes_comparison_and_totals(): void
    {
        $tenantA = Tenant::factory()->create(['name' => 'Empresa Com Comparacao']);
        $tenantB = Tenant::factory()->create(['name' => 'Empresa Sem Comparacao']);
        $tenantC = Tenant::factory()->create(['name' => 'Empresa Sem Contribuintes']);

        $admin = User::factory()->create(['tenant_id' => $tenantA->id]);
        $admin->assignRole('super-admin');

        $periodA = PayrollPeriod::query()->create([
            'tenant_id' => $tenantA->id,
            'name' => 'Novembro/2026',
            'period_type' => 'monthly',
            'period_start' => '2026-11-01',
            'period_end' => '2026-11-30',
            'status' => 'approved',
        ]);
        $empA1 = Employee::factory()->create(['tenant_id' => $tenantA->id]);
        $empA2 = Employee::factory()->create(['tenant_id' => $tenantA->id]);
        $empA3 = Employee::factory()->create(['tenant_id' => $tenantA->id]);

        foreach ([$empA1, $empA2] as $emp) {
            PayrollRecord::query()->create([
                'tenant_id' => $tenantA->id,
                'payroll_period_id' => $periodA->id,
                'employee_id' => $emp->id,
                'apply_inss' => true,
                'base_salary' => 100000,
                'gross_salary' => 100000,
                'inss_base' => 100000,
                'employer_inss_base' => 100000,
                'total_earnings' => 100000,
                'total_deductions' => 3000,
                'employer_inss' => 8000,
                'total_taxes' => 0,
                'net_salary' => 97000,
                'details' => ['breakdown' => [['code' => 'inss', 'amount' => -3000]]],
                'status' => 'approved',
            ]);
        }
        PayrollRecord::query()->create([
            'tenant_id' => $tenantA->id,
            'payroll_period_id' => $periodA->id,
            'employee_id' => $empA3->id,
            'apply_inss' => false,
            'base_salary' => 50000,
            'gross_salary' => 50000,
            'inss_base' => 0,
            'employer_inss_base' => 0,
            'total_earnings' => 50000,
            'total_deductions' => 0,
            'employer_inss' => 0,
            'total_taxes' => 0,
            'net_salary' => 50000,
            'status' => 'approved',
        ]);

        PayrollInssComparison::query()->create([
            'tenant_id' => $tenantA->id,
            'payroll_period_id' => $periodA->id,
            'year' => 2026,
            'month' => 11,
            'pdf_url' => 'https://example.com/inss.pdf',
            'pdf_filename' => 'inss-nov.pdf',
            'pdf_total_inss' => 22000.00,
            'system_total_inss' => 22000.00,
            'aligned' => true,
            'total_issues' => 0,
            'compared_at' => now(),
        ]);

        $periodB = PayrollPeriod::query()->create([
            'tenant_id' => $tenantB->id,
            'name' => 'Novembro/2026',
            'period_type' => 'monthly',
            'period_start' => '2026-11-01',
            'period_end' => '2026-11-30',
            'status' => 'completed',
        ]);
        $empB1 = Employee::factory()->create(['tenant_id' => $tenantB->id]);
        PayrollRecord::query()->create([
            'tenant_id' => $tenantB->id,
            'payroll_period_id' => $periodB->id,
            'employee_id' => $empB1->id,
            'apply_inss' => true,
            'base_salary' => 100000,
            'gross_salary' => 100000,
            'inss_base' => 100000,
            'employer_inss_base' => 100000,
            'total_earnings' => 100000,
            'total_deductions' => 3000,
            'employer_inss' => 8000,
            'total_taxes' => 0,
            'net_salary' => 97000,
            'details' => ['breakdown' => [['code' => 'inss', 'amount' => -3000]]],
            'status' => 'calculated',
        ]);

        $periodC = PayrollPeriod::query()->create([
            'tenant_id' => $tenantC->id,
            'name' => 'Novembro/2026',
            'period_type' => 'monthly',
            'period_start' => '2026-11-01',
            'period_end' => '2026-11-30',
            'status' => 'approved',
        ]);
        $empC1 = Employee::factory()->create(['tenant_id' => $tenantC->id]);
        PayrollRecord::query()->create([
            'tenant_id' => $tenantC->id,
            'payroll_period_id' => $periodC->id,
            'employee_id' => $empC1->id,
            'apply_inss' => false,
            'base_salary' => 80000,
            'gross_salary' => 80000,
            'inss_base' => 0,
            'employer_inss_base' => 0,
            'total_earnings' => 80000,
            'total_deductions' => 0,
            'employer_inss' => 0,
            'total_taxes' => 0,
            'net_salary' => 80000,
            'status' => 'approved',
        ]);

        $dossierService = app(CompanyPayrollDossierService::class);
        $report = $dossierService->buildInssApprovalReport(collect([$tenantA, $tenantB, $tenantC]), 2026, 11);

        $this->assertCount(3, $report['rows']);
        $rowsByTenant = collect($report['rows'])->keyBy('tenant_id');

        $rowA = $rowsByTenant->get($tenantA->id);
        $this->assertTrue($rowA['needs_inss']);
        $this->assertSame('aligned', $rowA['comparison_state']);
        $this->assertSame(2, $rowA['paying_employees']);
        $this->assertSame(1, $rowA['non_paying_employees']);
        $this->assertSame(6000.0, $rowA['system_inss_3']);
        $this->assertSame(16000.0, $rowA['system_inss_8']);
        $this->assertSame(22000.0, $rowA['system_inss_11']);
        $this->assertSame(22000.0, $rowA['file_inss_11']);

        $rowB = $rowsByTenant->get($tenantB->id);
        $this->assertTrue($rowB['needs_inss']);
        $this->assertSame('not_compared', $rowB['comparison_state']);
        $this->assertSame(1, $rowB['paying_employees']);
        $this->assertSame(0, $rowB['non_paying_employees']);
        $this->assertNull($rowB['file_inss_11']);

        $rowC = $rowsByTenant->get($tenantC->id);
        $this->assertFalse($rowC['needs_inss']);
        $this->assertSame('not_needed', $rowC['comparison_state']);
        $this->assertSame(0, $rowC['paying_employees']);
        $this->assertSame(1, $rowC['non_paying_employees']);

        $jsonResponse = $this->actingAs($admin, 'sanctum')
            ->getJson("/api/v1/superadmin/payroll-reports/inss-approval?year=2026&month=11&tenant_ids[]={$tenantA->id}&tenant_ids[]={$tenantC->id}")
            ->assertOk();
        $this->assertCount(2, $jsonResponse->json('data.rows'));

        $pdfResponse = $this->actingAs($admin, 'sanctum')
            ->post('/api/v1/superadmin/payroll-reports/inss-approval.pdf', [
                'year' => 2026,
                'month' => 11,
                'tenant_ids' => [$tenantA->id, $tenantC->id],
            ]);

        $pdfResponse->assertOk();
        $this->assertStringContainsString('application/pdf', (string) $pdfResponse->headers->get('content-type'));
    }

    public function test_inss_comparison_combines_multiple_uploaded_files(): void
    {
        $tenant = Tenant::factory()->create();
        app(TenantManager::class)->set($tenant);

        $emp1 = Employee::factory()->create([
            'tenant_id' => $tenant->id,
            'first_name' => 'Adao Feleciano',
            'last_name' => 'Gunza',
            'social_security_id' => '000794497',
        ]);
        $emp2 = Employee::factory()->create([
            'tenant_id' => $tenant->id,
            'first_name' => 'Dionísio Bunguso Mundadi',
            'last_name' => 'Ndungula',
            'social_security_id' => '007586009',
        ]);

        $period = PayrollPeriod::query()->create([
            'tenant_id' => $tenant->id,
            'name' => 'Novembro/2026',
            'period_type' => 'monthly',
            'period_start' => '2026-11-01',
            'period_end' => '2026-11-30',
            'status' => 'completed',
        ]);

        foreach ([$emp1, $emp2] as $emp) {
            PayrollRecord::query()->create([
                'tenant_id' => $tenant->id,
                'payroll_period_id' => $period->id,
                'employee_id' => $emp->id,
                'base_salary' => 100000,
                'gross_salary' => 100000,
                'inss_base' => 100000,
                'employer_inss_base' => 100000,
                'total_earnings' => 100000,
                'total_deductions' => 3000,
                'employer_inss' => 8000,
                'total_taxes' => 0,
                'net_salary' => 97000,
                'details' => ['breakdown' => [['code' => 'inss', 'amount' => -3000]]],
                'status' => 'calculated',
            ]);
        }

        $makeXlsx = function (array $rows, string $prefix): array {
            $spreadsheet = new Spreadsheet();
            $spreadsheet->getActiveSheet()->fromArray($rows);
            $path = tempnam(sys_get_temp_dir(), $prefix).'.xlsx';
            (new Xlsx($spreadsheet))->save($path);

            return [
                $path,
                new UploadedFile(
                    $path,
                    "{$prefix}.xlsx",
                    'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                    null,
                    true,
                ),
            ];
        };

        [$path1, $file1] = $makeXlsx([
            ['FOLHA DE REMUNERAÇÕES DO MÊS DE NOVEMBRO DE 2026'],
            ['Nome', 'Inscrição no INSS', 'Taxa Segurado', 'Taxa Contribuinte', 'Salário Base', 'Remunerações Adicionais', 'Total'],
            ['ADAO FELECIANO GUNZA', '000794497', 0.03, 0.08, 100000, 0, 100000],
        ], 'inss_part1');

        [$path2, $file2] = $makeXlsx([
            ['FOLHA DE REMUNERAÇÕES DO MÊS DE NOVEMBRO DE 2026'],
            ['Nome', 'Inscrição no INSS', 'Taxa Segurado', 'Taxa Contribuinte', 'Salário Base', 'Remunerações Adicionais', 'Total'],
            ['DIONÍSIO BUNGUSO MUNDADI NDUNGULA', '007586009', 0.03, 0.08, 100000, 0, 100000],
        ], 'inss_part2');

        try {
            $service = app(PayrollInssComparisonService::class);
            $report = $service->compareWithFiles([$file1, $file2], $period->id);

            $this->assertTrue($report['aligned']);
            $this->assertSame(2, $report['pdf_meta']['total_rows']);
            $this->assertSame(2, $report['summary']['matched_aligned']);
            $this->assertSame(0, $report['summary']['total_issues']);
        } finally {
            @unlink($path1);
            @unlink($path2);
        }
    }

    public function test_inss_comparison_falls_back_to_gross_salary_when_inss_base_has_no_additionals(): void
    {
        $tenant = Tenant::factory()->create();
        app(TenantManager::class)->set($tenant);

        $emp = Employee::factory()->create([
            'tenant_id' => $tenant->id,
            'first_name' => 'Carlos',
            'last_name' => 'Adicional',
            'social_security_id' => '001122334',
        ]);

        $period = PayrollPeriod::query()->create([
            'tenant_id' => $tenant->id,
            'name' => 'Dezembro/2026',
            'period_type' => 'monthly',
            'period_start' => '2026-12-01',
            'period_end' => '2026-12-31',
            'status' => 'completed',
        ]);

        // Base 100.000, Bruto 200.000 (adicional de 100.000), mas inss_base ficou igual ao base (100.000)
        PayrollRecord::query()->create([
            'tenant_id' => $tenant->id,
            'payroll_period_id' => $period->id,
            'employee_id' => $emp->id,
            'base_salary' => 100000,
            'gross_salary' => 200000,
            'inss_base' => 100000,
            'employer_inss_base' => 100000,
            'total_earnings' => 200000,
            'total_deductions' => 3000,
            'employer_inss' => 8000,
            'total_taxes' => 0,
            'net_salary' => 197000,
            'details' => ['breakdown' => [['code' => 'inss', 'amount' => -3000]]],
            'status' => 'calculated',
        ]);

        $pdfText = <<<'TXT'
E FOLHA DE REMUNERAÇÕES DO MÊS DE DEZEMBRO DE 2026
Nome                       Inscrição no INSS   Taxa Segurado   Taxa Contribuinte   Salário Base   Remunerações Adicionais   Total
CARLOS ADICIONAL           001122334           3%              8%                  100.000,00     100.000,00                200.000,00
Total Remunerações                                                                 100.000,00     100.000,00                200.000,00
Total Parcela Segurado 3%                                                          3.000,00       3.000,00                  6.000,00
Total Parcela Contribuinte 8%                                                      8.000,00       8.000,00                  16.000,00
Total Contribuições                                                                                                         22.000,00
TXT;

        $service = app(PayrollInssComparisonService::class);
        $parsed = $service->parseInssVirtualPdf($pdfText);
        $report = $service->compareParsedPdfWithSystem($parsed, $period->id);

        $this->assertTrue($report['aligned']);
        $this->assertSame(1, $report['summary']['matched_aligned']);
        $this->assertSame(0, $report['summary']['matched_with_differences']);
        $this->assertSame(0, $report['summary']['total_issues']);
        $this->assertSame(100000.0, $report['rows'][0]['system']['base_salary']);
        $this->assertSame(100000.0, $report['rows'][0]['system']['additional_remunerations']);
        $this->assertSame(200000.0, $report['rows'][0]['system']['inss_base']);
        $this->assertSame(6000.0, $report['system_totals']['total_employee_inss']);
        $this->assertSame(16000.0, $report['system_totals']['total_employer_inss']);
        $this->assertSame(22000.0, $report['system_totals']['total_inss']);

        $approvalReport = app(CompanyPayrollDossierService::class)->buildInssApprovalReport(collect([$tenant]), 2026, 12);
        $this->assertSame(6000.0, $approvalReport['rows'][0]['system_inss_3']);
        $this->assertSame(16000.0, $approvalReport['rows'][0]['system_inss_8']);
        $this->assertSame(22000.0, $approvalReport['rows'][0]['system_inss_11']);
    }

    public function test_multi_file_inss_comparison_uses_single_document_footer_total_instead_of_summing(): void
    {
        $tenant = Tenant::factory()->create();
        app(TenantManager::class)->set($tenant);

        $emp1 = Employee::factory()->create([
            'tenant_id' => $tenant->id,
            'first_name' => 'Adao',
            'last_name' => 'Gunza',
            'social_security_id' => '000794497',
        ]);
        $emp2 = Employee::factory()->create([
            'tenant_id' => $tenant->id,
            'first_name' => 'Dionisio',
            'last_name' => 'Ndungula',
            'social_security_id' => '007586009',
        ]);

        $period = PayrollPeriod::query()->create([
            'tenant_id' => $tenant->id,
            'name' => 'Novembro/2026',
            'period_type' => 'monthly',
            'period_start' => '2026-11-01',
            'period_end' => '2026-11-30',
            'status' => 'completed',
        ]);

        foreach ([$emp1, $emp2] as $emp) {
            PayrollRecord::query()->create([
                'tenant_id' => $tenant->id,
                'payroll_period_id' => $period->id,
                'employee_id' => $emp->id,
                'base_salary' => 100000,
                'inss_base' => 100000,
                'employer_inss_base' => 100000,
                'total_earnings' => 100000,
                'total_deductions' => 3000,
                'employer_inss' => 8000,
                'total_taxes' => 0,
                'net_salary' => 97000,
                'details' => ['breakdown' => [['code' => 'inss', 'amount' => -3000]]],
                'status' => 'calculated',
            ]);
        }

        $makeXlsx = function (array $rows, string $prefix): array {
            $spreadsheet = new Spreadsheet();
            $spreadsheet->getActiveSheet()->fromArray($rows);
            $path = tempnam(sys_get_temp_dir(), $prefix).'.xlsx';
            (new Xlsx($spreadsheet))->save($path);

            return [
                $path,
                new UploadedFile(
                    $path,
                    "{$prefix}.xlsx",
                    'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                    null,
                    true,
                ),
            ];
        };

        $footerRows = [
            ['Total Remunerações', '', '', '', 200000, 0, 200000],
            ['Total Parcela Segurado 3%', '', '', '', 6000, 0, 6000],
            ['Total Parcela Contribuinte 8%', '', '', '', 16000, 0, 16000],
            ['Total Contribuições', '', '', '', '', '', 22000],
        ];

        [$path1, $file1] = $makeXlsx(array_merge([
            ['FOLHA DE REMUNERAÇÕES DO MÊS DE NOVEMBRO DE 2026'],
            ['Nome', 'Inscrição no INSS', 'Taxa Segurado', 'Taxa Contribuinte', 'Salário Base', 'Remunerações Adicionais', 'Total'],
            ['ADAO GUNZA', '000794497', 0.03, 0.08, 100000, 0, 100000],
        ], $footerRows), 'inss_fixed_total_1');

        [$path2, $file2] = $makeXlsx(array_merge([
            ['FOLHA DE REMUNERAÇÕES DO MÊS DE NOVEMBRO DE 2026'],
            ['Nome', 'Inscrição no INSS', 'Taxa Segurado', 'Taxa Contribuinte', 'Salário Base', 'Remunerações Adicionais', 'Total'],
            ['DIONISIO NDUNGULA', '007586009', 0.03, 0.08, 100000, 0, 100000],
        ], $footerRows), 'inss_fixed_total_2');

        try {
            $service = app(PayrollInssComparisonService::class);
            $report = $service->compareWithFiles([$file1, $file2], $period->id);

            $this->assertTrue($report['aligned']);
            $this->assertSame(0, $report['summary']['total_issues']);
            $this->assertSame(22000.0, (float) $report['pdf_meta']['totals']['total_inss']);
        } finally {
            @unlink($path1);
            @unlink($path2);
        }
    }
}
