<?php

namespace Tests\Feature;

use App\Models\Employee;
use App\Models\PayrollPeriod;
use App\Models\PayrollRecord;
use App\Models\Tenant;
use App\Services\Payroll\PayslipPdfService;
use App\Services\Tenant\TenantManager;
use App\Support\EmployeeNameSorter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PdfAlphabeticalSortingTest extends TestCase
{
    use RefreshDatabase;

    public function test_employee_name_sorter_normalizes_accents_and_case(): void
    {
        $rows = [
            ['employee_name' => 'Zélia Costa'],
            ['employee_name' => 'bruno Silva'],
            ['employee_name' => 'Álvaro Mendes'],
            ['employee_name' => 'Érica Nunes'],
            ['employee_name' => 'Ana Beatriz'],
        ];

        $sorted = EmployeeNameSorter::sortArrayByName($rows, ['employee_name']);

        $this->assertSame(
            ['Álvaro Mendes', 'Ana Beatriz', 'bruno Silva', 'Érica Nunes', 'Zélia Costa'],
            array_column($sorted, 'employee_name')
        );
    }

    public function test_payroll_period_and_bulk_payslip_pdfs_render_employees_in_alphabetical_order(): void
    {
        $tenant = Tenant::factory()->create(['name' => 'Empresa Teste']);
        app(TenantManager::class)->set($tenant);

        $empZelia = Employee::factory()->create([
            'tenant_id' => $tenant->id,
            'first_name' => 'Zélia',
            'last_name' => 'Tavares',
            'employee_code' => 'EMP-001',
        ]);
        $empBruno = Employee::factory()->create([
            'tenant_id' => $tenant->id,
            'first_name' => 'Bruno',
            'last_name' => 'Lopes',
            'employee_code' => 'EMP-002',
        ]);
        $empAlvaro = Employee::factory()->create([
            'tenant_id' => $tenant->id,
            'first_name' => 'Álvaro',
            'last_name' => 'Dias',
            'employee_code' => 'EMP-003',
        ]);

        $period = PayrollPeriod::query()->create([
            'tenant_id' => $tenant->id,
            'name' => 'Dezembro 2026',
            'period_type' => 'monthly',
            'period_start' => '2026-12-01',
            'period_end' => '2026-12-31',
            'status' => 'completed',
        ]);

        // sort_order propositadamente inverso à ordem alfabética
        PayrollRecord::query()->create([
            'tenant_id' => $tenant->id,
            'payroll_period_id' => $period->id,
            'employee_id' => $empZelia->id,
            'sort_order' => 1,
            'base_salary' => 100000,
            'gross_salary' => 100000,
            'total_earnings' => 100000,
            'total_deductions' => 3000,
            'total_taxes' => 0,
            'net_salary' => 97000,
            'status' => 'calculated',
        ]);
        PayrollRecord::query()->create([
            'tenant_id' => $tenant->id,
            'payroll_period_id' => $period->id,
            'employee_id' => $empBruno->id,
            'sort_order' => 2,
            'base_salary' => 110000,
            'gross_salary' => 110000,
            'total_earnings' => 110000,
            'total_deductions' => 3300,
            'total_taxes' => 0,
            'net_salary' => 106700,
            'status' => 'calculated',
        ]);
        PayrollRecord::query()->create([
            'tenant_id' => $tenant->id,
            'payroll_period_id' => $period->id,
            'employee_id' => $empAlvaro->id,
            'sort_order' => 3,
            'base_salary' => 120000,
            'gross_salary' => 120000,
            'total_earnings' => 120000,
            'total_deductions' => 3600,
            'total_taxes' => 0,
            'net_salary' => 116400,
            'status' => 'calculated',
        ]);

        $period->load(['tenant', 'records.employee', 'records.items', 'records.contract.position']);

        $periodHtml = view('pdf.payroll-period', [
            'period' => $period,
            'operatorName' => 'Operador',
            'lang' => 'pt',
        ])->render();

        $posAlvaro = mb_strpos($periodHtml, 'Álvaro Dias');
        $posBruno = mb_strpos($periodHtml, 'Bruno Lopes');
        $posZelia = mb_strpos($periodHtml, 'Zélia Tavares');
        $this->assertNotFalse($posAlvaro);
        $this->assertNotFalse($posBruno);
        $this->assertNotFalse($posZelia);
        $this->assertTrue($posAlvaro < $posBruno && $posBruno < $posZelia);

        $bulkHtml = view('pdf.payslips-bulk', [
            'records' => $period->records,
            'operatorName' => 'Operador',
            'lang' => 'pt',
        ])->render();

        $bulkAlvaro = mb_strpos($bulkHtml, 'Álvaro Dias');
        $bulkBruno = mb_strpos($bulkHtml, 'Bruno Lopes');
        $bulkZelia = mb_strpos($bulkHtml, 'Zélia Tavares');
        $this->assertTrue($bulkAlvaro < $bulkBruno && $bulkBruno < $bulkZelia);

        // Também confirma que PayslipPdfService::renderPeriod ordena a relação
        $service = app(PayslipPdfService::class);
        $service->renderPeriod($period, 'pt');
        $names = $period->records->map(fn (PayrollRecord $r) => $r->employee->full_name)->all();
        $this->assertSame(['Álvaro Dias', 'Bruno Lopes', 'Zélia Tavares'], $names);
    }

    public function test_inss_irt_comparison_and_attendance_pdf_views_sort_employees_alphabetically(): void
    {
        $tenant = Tenant::factory()->create(['name' => 'Empresa Teste']);
        $period = PayrollPeriod::query()->create([
            'tenant_id' => $tenant->id,
            'name' => 'Dezembro 2026',
            'period_type' => 'monthly',
            'period_start' => '2026-12-01',
            'period_end' => '2026-12-31',
            'status' => 'completed',
        ]);

        $financialRows = [
            [
                'employee_code' => 'E3',
                'full_name' => 'Zélia Costa',
                'social_security_id' => '111',
                'tax_id' => '222',
                'department' => 'RH',
                'inss_base' => 100000,
                'employee_rate' => 3,
                'employee_inss' => 3000,
                'employer_rate' => 8,
                'employer_inss' => 8000,
                'total_inss' => 11000,
                'gross_salary' => 100000,
                'irt_taxable_base' => 97000,
                'irt_amount' => 5000,
                'net_salary' => 92000,
            ],
            [
                'employee_code' => 'E1',
                'full_name' => 'Álvaro Mendes',
                'social_security_id' => '333',
                'tax_id' => '444',
                'department' => 'TI',
                'inss_base' => 100000,
                'employee_rate' => 3,
                'employee_inss' => 3000,
                'employer_rate' => 8,
                'employer_inss' => 8000,
                'total_inss' => 11000,
                'gross_salary' => 100000,
                'irt_taxable_base' => 97000,
                'irt_amount' => 5000,
                'net_salary' => 92000,
            ],
        ];

        $totals = [
            'total_inss_base' => 200000,
            'total_inss_employee' => 6000,
            'total_inss_employer' => 16000,
            'total_inss' => 22000,
            'total_gross' => 200000,
            'total_irt_base' => 194000,
            'total_irt' => 10000,
            'total_net' => 184000,
        ];

        $inssHtml = view('pdf.inss-map', [
            'tenant' => $tenant,
            'period' => $period,
            'rows' => $financialRows,
            'totals' => $totals,
            'inssPaid' => true,
            'inssProofSent' => true,
            'operatorName' => 'Operador',
            'lang' => 'pt',
        ])->render();
        $this->assertTrue(mb_strpos($inssHtml, 'Álvaro Mendes') < mb_strpos($inssHtml, 'Zélia Costa'));

        $irtHtml = view('pdf.irt-map', [
            'tenant' => $tenant,
            'period' => $period,
            'rows' => $financialRows,
            'totals' => $totals,
            'operatorName' => 'Operador',
            'lang' => 'pt',
        ])->render();
        $this->assertTrue(mb_strpos($irtHtml, 'Álvaro Mendes') < mb_strpos($irtHtml, 'Zélia Costa'));

        $comparisonHtml = view('pdf.inss-comparison', [
            'tenant' => $tenant,
            'comparison' => (object) ['month' => 12, 'year' => 2026, 'pdf_filename' => 'inss.pdf'],
            'operatorName' => 'Operador',
            'report' => [
                'period' => ['name' => 'Dezembro 2026'],
                'summary' => ['matched_aligned' => 2, 'matched_with_differences' => 0, 'only_in_pdf' => 0, 'only_in_system' => 0],
                'pdf_meta' => ['totals' => []],
                'system_totals' => [],
                'totals_differences' => [],
                'aligned' => true,
                'rows' => [
                    ['employee_name' => 'Zélia Costa', 'social_security_id' => '111', 'status' => 'aligned', 'system' => ['inss_base' => 1000, 'total_inss' => 110], 'pdf' => ['total' => 1000, 'employee_inss' => 30, 'employer_inss' => 80], 'differences' => []],
                    ['employee_name' => 'Álvaro Mendes', 'social_security_id' => '333', 'status' => 'aligned', 'system' => ['inss_base' => 1000, 'total_inss' => 110], 'pdf' => ['total' => 1000, 'employee_inss' => 30, 'employer_inss' => 80], 'differences' => []],
                ],
            ],
        ])->render();
        $this->assertTrue(mb_strpos($comparisonHtml, 'Álvaro Mendes') < mb_strpos($comparisonHtml, 'Zélia Costa'));

        $attendanceHtml = view('pdf.attendance-report', [
            'operatorName' => 'Operador',
            'isSingleEmployee' => false,
            'lang' => 'pt',
            'report' => [
                'tenant' => $tenant,
                'period' => ['type' => 'monthly', 'label' => 'Dezembro 2026', 'start_date' => '2026-12-01', 'end_date' => '2026-12-31', 'days_count' => 31],
                'filters' => [],
                'totals' => [
                    'employees_count' => 2,
                    'present_count' => 20,
                    'late_count' => 0,
                    'total_late_minutes' => 0,
                    'absent_count' => 0,
                    'on_leave_count' => 0,
                    'total_worked_minutes' => 9600,
                    'total_overtime_minutes' => 0,
                    'attendance_rate' => 100,
                ],
                'employees' => [
                    ['employee_code' => 'E3', 'full_name' => 'Zélia Costa', 'department' => 'RH', 'position' => 'Analista', 'present_days' => 10, 'late_days' => 0, 'absent_days' => 0, 'leave_days' => 0, 'worked_minutes' => 4800, 'late_minutes' => 0, 'overtime_minutes' => 0, 'attendance_rate' => 100],
                    ['employee_code' => 'E1', 'full_name' => 'Álvaro Mendes', 'department' => 'TI', 'position' => 'Dev', 'present_days' => 10, 'late_days' => 0, 'absent_days' => 0, 'leave_days' => 0, 'worked_minutes' => 4800, 'late_minutes' => 0, 'overtime_minutes' => 0, 'attendance_rate' => 100],
                ],
                'entries' => [],
            ],
        ])->render();
        $this->assertTrue(mb_strpos($attendanceHtml, 'Álvaro Mendes') < mb_strpos($attendanceHtml, 'Zélia Costa'));
    }
}
