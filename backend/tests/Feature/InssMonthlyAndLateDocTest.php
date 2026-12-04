<?php

namespace Tests\Feature;

use App\Models\AttendanceRecord;
use App\Models\CompanyMonthlyReport;
use App\Models\Employee;
use App\Models\PayrollInssComparison;
use App\Models\PayrollPeriod;
use App\Models\PayrollPeriodReport;
use App\Models\PayrollPeriodReportDocument;
use App\Models\PayrollRecord;
use App\Models\Tenant;
use App\Models\User;
use App\Services\CloudinaryService;
use App\Services\Payroll\PayrollInssComparisonService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class InssMonthlyAndLateDocTest extends TestCase
{
    use RefreshDatabase;

    private function createSuperAdminWithTenant(): array
    {
        $tenant = Tenant::create([
            'name' => 'Empresa Teste',
            'slug' => 'empresa-teste',
            'status' => 'active',
        ]);

        $role = Role::firstOrCreate(['name' => 'super-admin', 'guard_name' => 'web']);
        foreach ([
            'view_any_payroll',
            'view_payroll',
            'view_any_attendance',
            'view_attendance',
            'update_attendance',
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

    public function test_inss_comparison_persists_with_cloudinary_and_loads_on_overview_and_pdf(): void
    {
        [$tenant, $user] = $this->createSuperAdminWithTenant();

        $employee = Employee::create([
            'tenant_id' => $tenant->id,
            'employee_code' => 'EMP-001',
            'first_name' => 'Ana',
            'last_name' => 'Silva',
            'social_security_id' => '123456789',
            'status' => 'active',
        ]);

        $period = PayrollPeriod::create([
            'tenant_id' => $tenant->id,
            'name' => 'Folha Dezembro 2026',
            'period_type' => 'monthly',
            'period_start' => '2026-12-01',
            'period_end' => '2026-12-31',
            'status' => 'approved',
        ]);

        $record = PayrollRecord::create([
            'tenant_id' => $tenant->id,
            'payroll_period_id' => $period->id,
            'employee_id' => $employee->id,
            'base_salary' => 100000,
            'gross_salary' => 100000,
            'inss_base' => 100000,
            'employer_inss_base' => 100000,
            'inss_employee' => 3000,
            'employer_inss' => 8000,
            'irt' => 0,
            'total_deductions' => 3000,
            'net_salary' => 97000,
            'total_employer_cost' => 108000,
        ]);

        \App\Models\PayrollRecordItem::create([
            'tenant_id' => $tenant->id,
            'payroll_record_id' => $record->id,
            'type' => 'deduction',
            'category' => 'tax',
            'code' => 'inss',
            'name' => 'INSS (3%)',
            'base_amount' => 100000,
            'rate' => 3.0,
            'amount' => -3000,
        ]);

        $mockCloudinary = $this->createMock(CloudinaryService::class);
        $mockCloudinary->expects($this->once())
            ->method('upload')
            ->willReturn([
                'url' => 'https://res.cloudinary.com/demo/raw/upload/v1/inss-dez.pdf',
                'public_id' => 'humancore/inss-comparisons/inss-dez',
                'resource_type' => 'raw',
                'bytes' => 1234,
                'format' => 'pdf',
            ]);
        $this->app->instance(CloudinaryService::class, $mockCloudinary);

        $mockService = $this->getMockBuilder(PayrollInssComparisonService::class)
            ->onlyMethods(['compareWithPdf'])
            ->getMock();
        $mockService->expects($this->once())
            ->method('compareWithPdf')
            ->willReturn([
                'aligned' => false,
                'period' => [
                    'id' => $period->id,
                    'name' => $period->name,
                    'period_type' => 'monthly',
                    'period_start' => '2026-12-01',
                    'period_end' => '2026-12-31',
                    'status' => 'approved',
                ],
                'summary' => [
                    'matched_aligned' => 0,
                    'matched_with_differences' => 1,
                    'only_in_pdf' => 0,
                    'only_in_system' => 0,
                    'total_issues' => 1,
                ],
                'pdf_meta' => [
                    'month_label' => '12/2026',
                    'total_rows' => 1,
                    'totals' => [
                        'total_base_salary' => 100000,
                        'total_additional_remunerations' => 0,
                        'total_inss_base' => 100000,
                        'total_employee_inss' => 3000,
                        'total_employer_inss' => 7500,
                        'total_inss' => 10500,
                    ],
                ],
                'system_totals' => [
                    'total_base_salary' => 100000,
                    'total_additional_remunerations' => 0,
                    'total_inss_base' => 100000,
                    'total_employee_inss' => 3000,
                    'total_employer_inss' => 8000,
                    'total_inss' => 11000,
                ],
                'totals_differences' => [[
                    'field' => 'total_inss',
                    'label' => 'Total INSS',
                    'system_value' => 11000,
                    'pdf_value' => 10500,
                    'difference' => 500,
                ]],
                'rows' => [],
            ]);
        $this->app->instance(PayrollInssComparisonService::class, $mockService);

        $pdfFile = UploadedFile::fake()->create('inss-dezembro.pdf', 100, 'application/pdf');

        $compareRes = $this->actingAs($user)
            ->post('/api/v1/payroll/inss-compare', [
                'file' => $pdfFile,
                'period_id' => $period->id,
            ]);

        $compareRes->assertStatus(200)
            ->assertJsonPath('data.pdf_url', 'https://res.cloudinary.com/demo/raw/upload/v1/inss-dez.pdf')
            ->assertJsonPath('data.pdf_total_inss', 10500);

        $this->assertDatabaseHas('payroll_inss_comparisons', [
            'tenant_id' => $tenant->id,
            'payroll_period_id' => $period->id,
            'year' => 2026,
            'month' => 12,
            'pdf_total_inss' => 10500,
            'system_total_inss' => 11000,
        ]);

        // Returning to month loads saved comparison automatically
        $overviewRes = $this->actingAs($user)
            ->getJson('/api/v1/payroll/inss-overview?month=12&year=2026');

        $overviewRes->assertStatus(200)
            ->assertJsonPath('data.saved_comparison.pdf_url', 'https://res.cloudinary.com/demo/raw/upload/v1/inss-dez.pdf')
            ->assertJsonPath('data.saved_comparison.pdf_total_inss', 10500);

        // Printable comparison PDF endpoint works
        $pdfRes = $this->actingAs($user)
            ->get('/api/v1/payroll/inss-compare.pdf?period_id='.$period->id);
        $pdfRes->assertStatus(200);
        $this->assertStringContainsString('application/pdf', (string) $pdfRes->headers->get('Content-Type'));
    }

    public function test_monthly_report_auto_approval_status_and_inss_comparison_totals(): void
    {
        [$tenant, $user] = $this->createSuperAdminWithTenant();

        $employee = Employee::create([
            'tenant_id' => $tenant->id,
            'employee_code' => 'EMP-002',
            'first_name' => 'Carlos',
            'last_name' => 'Mendes',
            'status' => 'active',
        ]);

        $period = PayrollPeriod::create([
            'tenant_id' => $tenant->id,
            'name' => 'Folha Dezembro 2026',
            'period_type' => 'monthly',
            'period_start' => '2026-12-01',
            'period_end' => '2026-12-31',
            'status' => 'approved',
        ]);

        $record = PayrollRecord::create([
            'tenant_id' => $tenant->id,
            'payroll_period_id' => $period->id,
            'employee_id' => $employee->id,
            'base_salary' => 100000,
            'gross_salary' => 100000,
            'inss_base' => 100000,
            'employer_inss_base' => 100000,
            'inss_employee' => 3000,
            'employer_inss' => 8000,
            'irt' => 0,
            'total_deductions' => 3000,
            'net_salary' => 97000,
            'total_employer_cost' => 108000,
        ]);

        \App\Models\PayrollRecordItem::create([
            'tenant_id' => $tenant->id,
            'payroll_record_id' => $record->id,
            'type' => 'deduction',
            'category' => 'tax',
            'code' => 'inss',
            'name' => 'INSS (3%)',
            'base_amount' => 100000,
            'rate' => 3.0,
            'amount' => -3000,
        ]);

        PayrollInssComparison::create([
            'tenant_id' => $tenant->id,
            'payroll_period_id' => $period->id,
            'year' => 2026,
            'month' => 12,
            'pdf_total_inss' => 11000,
            'system_total_inss' => 11000,
            'aligned' => true,
            'total_issues' => 0,
        ]);

        // 1. No documents sent -> 'nao'
        $res1 = $this->actingAs($user)
            ->getJson('/api/v1/superadmin/payroll-reports/overview?periodicity=monthly&year=2026&month=12');
        $res1->assertStatus(200)
            ->assertJsonPath('data.companies.0.monthly_report.approval_status', 'nao')
            ->assertJsonPath('data.companies.0.inss_comparison.is_equal', true)
            ->assertJsonPath('data.companies.0.inss_comparison.pdf_total_inss', 11000);

        // 2. Partial documents sent -> 'pendente'
        $report = PayrollPeriodReport::create([
            'tenant_id' => $tenant->id,
            'payroll_period_id' => $period->id,
            'inss_guide_sent' => true,
            'inss_payment_proof_sent' => false,
            'payslips_summary_sent' => false,
            'payroll_sheet_sent' => false,
        ]);

        $res2 = $this->actingAs($user)
            ->getJson('/api/v1/superadmin/payroll-reports/overview?periodicity=monthly&year=2026&month=12');
        $res2->assertStatus(200)
            ->assertJsonPath('data.companies.0.monthly_report.approval_status', 'pendente');

        // 3. All documents sent -> 'autorizado'
        $report->update([
            'inss_payment_proof_sent' => true,
            'payslips_summary_sent' => true,
            'payroll_sheet_sent' => true,
        ]);

        $res3 = $this->actingAs($user)
            ->getJson('/api/v1/superadmin/payroll-reports/overview?periodicity=monthly&year=2026&month=12');
        $res3->assertStatus(200)
            ->assertJsonPath('data.companies.0.monthly_report.approval_status', 'autorizado');

        // 4. Monthly report PDF renders cleanly with INSS totals & approval status
        $pdfRes = $this->actingAs($user)
            ->post('/api/v1/superadmin/payroll-reports/monthly-companies.pdf', [
                'year' => 2026,
                'month' => 12,
                'tenant_ids' => [$tenant->id],
                'lang' => 'pt',
            ]);
        $pdfRes->assertStatus(200);
        $this->assertStringContainsString('application/pdf', (string) $pdfRes->headers->get('Content-Type'));
    }

    public function test_attendance_late_declaration_pdf_and_signed_upload(): void
    {
        [$tenant, $user] = $this->createSuperAdminWithTenant();

        $employee = Employee::create([
            'tenant_id' => $tenant->id,
            'employee_code' => 'EMP-003',
            'first_name' => 'João',
            'last_name' => 'Costa',
            'status' => 'active',
        ]);

        $record = AttendanceRecord::create([
            'tenant_id' => $tenant->id,
            'employee_id' => $employee->id,
            'date' => '2026-12-03',
            'clock_in' => '2026-12-03 08:35:00',
            'status' => 'late',
            'late_minutes' => 35,
        ]);

        $pdfRes = $this->actingAs($user)
            ->get("/api/v1/attendance/{$record->id}/late-declaration.pdf");
        $pdfRes->assertStatus(200);
        $this->assertStringContainsString('application/pdf', (string) $pdfRes->headers->get('Content-Type'));

        $mockCloudinary = $this->createMock(CloudinaryService::class);
        $mockCloudinary->expects($this->once())
            ->method('upload')
            ->willReturn([
                'url' => 'https://res.cloudinary.com/demo/raw/upload/v1/late-signed.pdf',
                'public_id' => 'humancore/attendance-late-docs/late-signed',
                'resource_type' => 'raw',
                'bytes' => 500,
                'format' => 'pdf',
            ]);
        $this->app->instance(CloudinaryService::class, $mockCloudinary);

        $signedFile = UploadedFile::fake()->create('atraso-assinado.pdf', 50, 'application/pdf');
        $uploadRes = $this->actingAs($user)
            ->post("/api/v1/attendance/{$record->id}/late-declaration", [
                'file' => $signedFile,
            ]);

        $uploadRes->assertStatus(200)
            ->assertJsonPath('data.late_document_path', 'https://res.cloudinary.com/demo/raw/upload/v1/late-signed.pdf')
            ->assertJsonPath('data.late_document_name', 'atraso-assinado.pdf');

        $this->assertDatabaseHas('attendance_records', [
            'id' => $record->id,
            'late_document_path' => 'https://res.cloudinary.com/demo/raw/upload/v1/late-signed.pdf',
        ]);

        // Also verify absence PDF generation works
        $absence = AttendanceRecord::create([
            'tenant_id' => $tenant->id,
            'employee_id' => $employee->id,
            'date' => '2026-12-04',
            'status' => 'absent',
            'late_minutes' => 0,
        ]);

        $absencePdfRes = $this->actingAs($user)
            ->get("/api/v1/attendance/{$absence->id}/late-declaration.pdf");
        $absencePdfRes->assertStatus(200);
        $this->assertStringContainsString('application/pdf', (string) $absencePdfRes->headers->get('Content-Type'));
    }

    public function test_cumulative_15_minute_lateness_tolerance_discounts_on_exceed_and_resets(): void
    {
        [$tenant, $user] = $this->createSuperAdminWithTenant();

        $employee = Employee::create([
            'tenant_id' => $tenant->id,
            'employee_code' => 'EMP-004',
            'first_name' => 'Maria',
            'last_name' => 'Lopes',
            'status' => 'active',
        ]);

        \App\Models\EmployeeContract::create([
            'tenant_id' => $tenant->id,
            'employee_id' => $employee->id,
            'contract_type' => 'indeterminado',
            'start_date' => '2026-01-01',
            'base_salary' => 100000,
            'status' => 'active',
        ]);

        \App\Models\Setting::updateOrCreate(
            ['tenant_id' => $tenant->id, 'group' => 'payroll', 'key' => 'discounts.lateness_accumulation_amount'],
            ['value' => 1500],
        );
        \App\Models\Setting::updateOrCreate(
            ['tenant_id' => $tenant->id, 'group' => 'payroll', 'key' => 'discounts.lateness_tolerance_minutes'],
            ['value' => 15],
        );
        \App\Models\Setting::updateOrCreate(
            ['tenant_id' => $tenant->id, 'group' => 'payroll', 'key' => 'discounts.lateness_weekly_accumulation_minutes'],
            ['value' => 0],
        );

        $period = PayrollPeriod::create([
            'tenant_id' => $tenant->id,
            'name' => 'Dezembro/2026',
            'period_type' => 'monthly',
            'period_start' => '2026-12-01',
            'period_end' => '2026-12-31',
            'status' => 'open',
        ]);

        // 5 + 5 + 5 = 15 (within tolerance -> 0 discount)
        // + 3 = 18 (> 15 -> 1 discount of 1500, resets tolerance to 15)
        // + 5 = 5 (within reset tolerance -> 0 discount)
        foreach ([
            ['date' => '2026-12-01', 'late_minutes' => 5],
            ['date' => '2026-12-02', 'late_minutes' => 5],
            ['date' => '2026-12-03', 'late_minutes' => 5],
            ['date' => '2026-12-04', 'late_minutes' => 3],
            ['date' => '2026-12-05', 'late_minutes' => 5],
        ] as $att) {
            AttendanceRecord::create([
                'tenant_id' => $tenant->id,
                'employee_id' => $employee->id,
                'date' => $att['date'],
                'status' => 'late',
                'late_minutes' => $att['late_minutes'],
                'deduct_from_salary' => true,
            ]);
        }

        $record = app(\App\Services\Payroll\PayrollEngineService::class)->calculateForEmployee($period, $employee);
        $this->assertSame(-1500.0, (float) $record->items()->where('code', 'lateness')->value('amount'));
    }

    public function test_inss_comparison_does_not_persist_or_upload_when_month_differs(): void
    {
        [$tenant, $user] = $this->createSuperAdminWithTenant();

        $employee = Employee::create([
            'tenant_id' => $tenant->id,
            'employee_code' => 'EMP-005',
            'first_name' => 'Pedro',
            'last_name' => 'Alves',
            'social_security_id' => '987654321',
            'status' => 'active',
        ]);

        $period = PayrollPeriod::create([
            'tenant_id' => $tenant->id,
            'name' => 'Folha Dezembro 2026',
            'period_type' => 'monthly',
            'period_start' => '2026-12-01',
            'period_end' => '2026-12-31',
            'status' => 'approved',
        ]);

        $mockCloudinary = $this->createMock(CloudinaryService::class);
        $mockCloudinary->expects($this->never())->method('upload');
        $this->app->instance(CloudinaryService::class, $mockCloudinary);

        $mockService = $this->getMockBuilder(PayrollInssComparisonService::class)
            ->onlyMethods(['compareWithPdf'])
            ->getMock();
        $mockService->expects($this->once())
            ->method('compareWithPdf')
            ->willReturn([
                'aligned' => false,
                'period' => [
                    'id' => $period->id,
                    'name' => $period->name,
                    'period_type' => 'monthly',
                    'period_start' => '2026-12-01',
                    'period_end' => '2026-12-31',
                    'status' => 'approved',
                ],
                'summary' => [
                    'matched_aligned' => 0,
                    'matched_with_differences' => 0,
                    'only_in_pdf' => 1,
                    'only_in_system' => 0,
                    'total_issues' => 1,
                ],
                'pdf_meta' => [
                    'month_label' => 'NOVEMBRO DE 2026',
                    'total_rows' => 1,
                    'totals' => [
                        'total_base_salary' => 100000,
                        'total_additional_remunerations' => 0,
                        'total_inss_base' => 100000,
                        'total_employee_inss' => 3000,
                        'total_employer_inss' => 8000,
                        'total_inss' => 11000,
                    ],
                ],
                'system_totals' => [
                    'total_base_salary' => 0,
                    'total_additional_remunerations' => 0,
                    'total_inss_base' => 0,
                    'total_employee_inss' => 0,
                    'total_employer_inss' => 0,
                    'total_inss' => 0,
                ],
                'totals_differences' => [],
                'rows' => [],
            ]);
        $this->app->instance(PayrollInssComparisonService::class, $mockService);

        $pdfFile = UploadedFile::fake()->create('inss-novembro.pdf', 100, 'application/pdf');

        $res = $this->actingAs($user)
            ->post('/api/v1/payroll/inss-compare', [
                'file' => $pdfFile,
                'period_id' => $period->id,
                'month' => 12,
                'year' => 2026,
            ]);

        $res->assertStatus(200)
            ->assertJsonPath('data.month_mismatch', true)
            ->assertJsonPath('data.persisted', false);

        $this->assertDatabaseCount('payroll_inss_comparisons', 0);
    }

    public function test_company_overview_returns_real_data_for_all_companies_regardless_of_active_tenant(): void
    {
        [$tenantA, $user] = $this->createSuperAdminWithTenant();

        $tenantB = Tenant::create([
            'name' => 'Empresa B',
            'slug' => 'empresa-b',
            'status' => 'active',
        ]);

        $employeeA = Employee::create([
            'tenant_id' => $tenantA->id,
            'employee_code' => 'EMP-A1',
            'first_name' => 'João',
            'last_name' => 'A',
            'status' => 'active',
        ]);

        $periodA = PayrollPeriod::create([
            'tenant_id' => $tenantA->id,
            'name' => 'Folha Dezembro 2026 A',
            'period_type' => 'monthly',
            'period_start' => '2026-12-01',
            'period_end' => '2026-12-31',
            'status' => 'approved',
        ]);

        $recA = PayrollRecord::create([
            'tenant_id' => $tenantA->id,
            'payroll_period_id' => $periodA->id,
            'employee_id' => $employeeA->id,
            'base_salary' => 100000,
            'gross_salary' => 100000,
            'inss_base' => 100000,
            'employer_inss_base' => 100000,
            'inss_employee' => 3000,
            'employer_inss' => 8000,
            'irt' => 0,
            'total_deductions' => 3000,
            'net_salary' => 97000,
            'total_employer_cost' => 108000,
        ]);

        \App\Models\PayrollRecordItem::create([
            'tenant_id' => $tenantA->id,
            'payroll_record_id' => $recA->id,
            'type' => 'deduction',
            'category' => 'tax',
            'code' => 'inss',
            'name' => 'INSS (3%)',
            'base_amount' => 100000,
            'rate' => 3.0,
            'amount' => -3000,
        ]);

        PayrollPeriodReport::create([
            'tenant_id' => $tenantA->id,
            'payroll_period_id' => $periodA->id,
            'inss_guide_sent' => true,
            'inss_payment_proof_sent' => true,
            'payslips_summary_sent' => true,
            'payroll_sheet_sent' => true,
        ]);

        PayrollInssComparison::create([
            'tenant_id' => $tenantA->id,
            'payroll_period_id' => $periodA->id,
            'year' => 2026,
            'month' => 12,
            'pdf_total_inss' => 11000,
            'system_total_inss' => 11000,
            'aligned' => true,
            'total_issues' => 0,
        ]);

        // Switch active tenant context to Tenant B
        $user->update(['tenant_id' => $tenantB->id]);

        $res = $this->actingAs($user)
            ->withHeader('X-Tenant-Id', (string) $tenantB->id)
            ->getJson('/api/v1/superadmin/payroll-reports/overview?periodicity=monthly&year=2026&month=12');

        $res->assertStatus(200);
        $companies = collect($res->json('data.companies'));
        $rowA = $companies->firstWhere('tenant_id', $tenantA->id);

        $this->assertNotNull($rowA);
        $this->assertTrue($rowA['compliance']['inss_guide_sent']);
        $this->assertSame('autorizado', $rowA['monthly_report']['approval_status']);
        $this->assertEquals(11000.0, $rowA['total_inss']);
        $this->assertEquals(11000.0, $rowA['inss_comparison']['pdf_total_inss']);
        $this->assertTrue($rowA['inss_comparison']['is_equal']);
    }
}
