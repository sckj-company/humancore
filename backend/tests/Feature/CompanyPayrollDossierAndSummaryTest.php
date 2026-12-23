<?php

namespace Tests\Feature;

use App\Models\AttendanceRecord;
use App\Models\Employee;
use App\Models\EmployeeContract;
use App\Models\PayrollPeriod;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Payroll\PayrollPeriodReportService;
use App\Services\Tenant\TenantManager;
use App\Support\PdfDocument;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\SettingSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Role;
use Tests\TestCase;
use ZipArchive;

class CompanyPayrollDossierAndSummaryTest extends TestCase
{
    use RefreshDatabase;

    private User $superAdmin;

    private Tenant $tenantA;

    private Tenant $tenantB;

    private PayrollPeriod $periodAJune;

    private PayrollPeriod $periodAJuly;

    private PayrollPeriod $periodBJune;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        $this->seed(PermissionSeeder::class);
        $this->seed(SettingSeeder::class);

        $this->superAdmin = User::factory()->create([
            'name' => 'Super Gestor',
            'is_active' => true,
        ]);
        $this->superAdmin->assignRole('super-admin');

        $this->tenantA = Tenant::factory()->create([
            'name' => 'Alfa Comércio Lda',
            'slug' => 'alfa-comercio',
            'tax_id' => '5000100100',
            'inss_number' => 'INSS-1001',
        ]);
        $this->tenantB = Tenant::factory()->create([
            'name' => 'Beta Engenharia SA',
            'slug' => 'beta-engenharia',
            'tax_id' => '5000200200',
            'inss_number' => 'INSS-2002',
        ]);

        // Process & approve Tenant A periods (June + July 2026) and attendance
        $this->periodAJune = $this->createApprovedPeriodForTenant($this->tenantA, 'Junho/2026', '2026-06-01', '2026-06-30', 300000);
        $this->periodAJuly = $this->createApprovedPeriodForTenant($this->tenantA, 'Julho/2026', '2026-07-01', '2026-07-31', 300000);
        $this->periodBJune = $this->createApprovedPeriodForTenant($this->tenantB, 'Junho/2026', '2026-06-01', '2026-06-30', 180000);

        app(TenantManager::class)->clear();
    }

    public function test_company_dossier_blocks_without_inss_proof_and_merges_complete_pdf_with_real_pdf_or_image_proof(): void
    {
        $this->actingAs($this->superAdmin, 'sanctum');

        // Without INSS payment proof -> inspection & dossier PDF must block cleanly (422)
        $this->getJson("/api/v1/superadmin/payroll-reports/tenants/{$this->tenantA->id}/inspect?year=2026&month=6")
            ->assertOk()
            ->assertJsonPath('data.has_inss_payment_proof', false)
            ->assertJsonPath('data.can_print', false);

        $this->postJson("/api/v1/superadmin/payroll-reports/tenants/{$this->tenantA->id}/dossier.pdf", [
            'year' => 2026,
            'month' => 6,
            'sections' => ['payroll_sheet', 'payslips', 'inss_map', 'irt_map', 'inss_payment_proof', 'attendance'],
        ])->assertStatus(422);

        // Attach a REAL DomPDF-generated PDF as INSS payment proof on periodAJune
        $realProofBinary = PdfDocument::make('pdf.inss-map', [
            'tenant' => $this->tenantA,
            'period' => $this->periodAJune,
            'rows' => [],
            'totals' => [
                'total_inss_base' => 0,
                'total_inss_employee' => 0,
                'total_inss_employer' => 0,
                'total_inss' => 0,
            ],
            'inssPaid' => true,
            'inssProofSent' => true,
            'operatorName' => 'Operador',
        ], 'a4', 'portrait', 'pt')->output();

        $tmpProof = tempnam(sys_get_temp_dir(), 'inss_real_proof_').'.pdf';
        file_put_contents($tmpProof, $realProofBinary);
        $uploadedPdf = new UploadedFile($tmpProof, 'comprovativo-real-inss.pdf', 'application/pdf', null, true);

        $req = Request::create('/', 'POST', [], [], ['file' => $uploadedPdf]);
        app(PayrollPeriodReportService::class)->addDocument(
            period: $this->periodAJune,
            validated: [
                'document_type' => 'inss_payment_proof',
                'title' => 'Comprovativo Oficial Banco INSS',
                'is_paid' => true,
                'is_sent' => true,
                'notes' => 'Liquidado via Banco BAI',
            ],
            request: $req,
            actor: $this->superAdmin,
        );
        @unlink($tmpProof);

        // Now inspection passes with INSS PAGO
        $this->getJson("/api/v1/superadmin/payroll-reports/tenants/{$this->tenantA->id}/inspect?year=2026&month=6")
            ->assertOk()
            ->assertJsonPath('data.can_print', true)
            ->assertJsonPath('data.inss_paid', true);

        // Generate full 6-section merged dossier PDF
        $dossierRes = $this->postJson("/api/v1/superadmin/payroll-reports/tenants/{$this->tenantA->id}/dossier.pdf", [
            'year' => 2026,
            'month' => 6,
            'sections' => ['payroll_sheet', 'payslips', 'inss_map', 'irt_map', 'inss_payment_proof', 'attendance'],
            'lang' => 'bilingual',
            'disposition' => 'attachment',
        ]);

        $dossierRes->assertOk()
            ->assertHeader('Content-Type', 'application/pdf')
            ->assertHeader('X-INSS-Paid', '1');
        $this->assertStringStartsWith('%PDF-', $dossierRes->getContent());
        $this->assertGreaterThan(5000, strlen($dossierRes->getContent()));

        // Also test PNG image proof on July period
        $pngProof = UploadedFile::fake()->image('talao-julho.png', 400, 250);
        $reqImg = Request::create('/', 'POST', [], [], ['file' => $pngProof]);
        app(PayrollPeriodReportService::class)->addDocument(
            period: $this->periodAJuly,
            validated: [
                'document_type' => 'inss_payment_proof',
                'title' => 'Comprovativo Imagem Julho',
                'is_paid' => false,
                'is_sent' => true,
            ],
            request: $reqImg,
            actor: $this->superAdmin,
        );

        $julyPdf = $this->postJson("/api/v1/superadmin/payroll-reports/tenants/{$this->tenantA->id}/dossier.pdf", [
            'year' => 2026,
            'month' => 7,
            'sections' => ['inss_map', 'inss_payment_proof'],
            'lang' => 'pt',
        ]);
        $julyPdf->assertOk()->assertHeader('X-INSS-Paid', '0');
        $this->assertStringStartsWith('%PDF-', $julyPdf->getContent());
    }

    public function test_inspect_and_download_dossier_detects_inss_proof_when_different_x_tenant_id_is_active(): void
    {
        $proofImg = UploadedFile::fake()->image('proof-beta.png', 300, 200);
        $req = Request::create('/', 'POST', [], [], ['file' => $proofImg]);
        app(PayrollPeriodReportService::class)->addDocument(
            period: $this->periodBJune,
            validated: [
                'document_type' => 'inss_payment_proof',
                'title' => 'Comprovativo INSS Beta',
                'is_paid' => true,
                'is_sent' => true,
            ],
            request: $req,
            actor: $this->superAdmin,
        );

        $this->actingAs($this->superAdmin, 'sanctum');

        // Simulate user having Tenant A selected via X-Tenant-Id while inspecting Tenant B dossier
        $this->withHeaders(['X-Tenant-Id' => (string) $this->tenantA->id])
            ->getJson("/api/v1/superadmin/payroll-reports/tenants/{$this->tenantB->id}/inspect?year=2026&month=6")
            ->assertOk()
            ->assertJsonPath('data.has_inss_payment_proof', true)
            ->assertJsonPath('data.can_print', true)
            ->assertJsonPath('data.inss_paid', true)
            ->assertJsonPath('data.blocking_reason', null)
            ->assertJsonPath('data.available_periods.0.has_inss_payment_proof', true);

        $dossierRes = $this->withHeaders(['X-Tenant-Id' => (string) $this->tenantA->id])
            ->postJson("/api/v1/superadmin/payroll-reports/tenants/{$this->tenantB->id}/dossier.pdf", [
                'year' => 2026,
                'month' => 6,
                'sections' => ['payroll_sheet', 'inss_map', 'inss_payment_proof'],
                'lang' => 'pt',
            ]);

        $dossierRes->assertOk()
            ->assertHeader('Content-Type', 'application/pdf')
            ->assertHeader('X-INSS-Paid', '1');
        $this->assertStringStartsWith('%PDF-', $dossierRes->getContent());
    }

    public function test_bulk_singular_zip_exports_eligible_companies_and_general_summary_supports_all_periodicities(): void
    {
        $this->actingAs($this->superAdmin, 'sanctum');

        // Give Tenant A complete report + proof in June 2026; leave Tenant B without INSS proof
        $proofImg = UploadedFile::fake()->image('proof-alfa.png', 300, 200);
        $req = Request::create('/', 'POST', [], [], ['file' => $proofImg]);
        $reportService = app(PayrollPeriodReportService::class);
        $reportService->addDocument(
            period: $this->periodAJune,
            validated: [
                'document_type' => 'inss_payment_proof',
                'title' => 'Comprovativo INSS Alfa',
                'is_paid' => true,
                'is_sent' => true,
            ],
            request: $req,
            actor: $this->superAdmin,
        );
        $reportService->upsertReport($this->periodAJune, [
            'inss_guide_sent' => true,
            'inss_payment_proof_sent' => true,
            'inss_paid' => true,
            'payslips_summary_sent' => true,
            'payroll_sheet_sent' => true,
            'is_summary_complete' => true,
        ], $this->superAdmin);

        // Bulk singular ZIP for June 2026 -> includes Alfa PDF + 00-indice-resumo-geral PDF, skips Beta (no proof)
        $zipRes = $this->postJson('/api/v1/superadmin/payroll-reports/bulk-singular.zip', [
            'year' => 2026,
            'month' => 6,
            'sections' => ['payroll_sheet', 'inss_map', 'irt_map', 'inss_payment_proof'],
            'lang' => 'bilingual',
        ]);

        $zipRes->assertOk()
            ->assertHeader('X-Included-Count', '1')
            ->assertHeader('X-Skipped-Count', '1');

        $zipFile = $zipRes->baseResponse->getFile()->getPathname();
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($zipFile) === true);
        $names = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $names[] = $zip->getNameIndex($i);
        }
        $zip->close();

        $this->assertContains('resumo-completo-alfa-comercio-2026-06.pdf', $names);
        $this->assertContains('00-indice-resumo-geral-2026-06.pdf', $names);

        // Overview + General Summary PDF across Monthly, Quarterly, Semiannual, Annual + Scope filtering
        foreach ([
            ['periodicity' => 'monthly', 'year' => 2026, 'month' => 6],
            ['periodicity' => 'quarterly', 'year' => 2026, 'quarter' => 3],
            ['periodicity' => 'semiannual', 'year' => 2026, 'semester' => 2],
            ['periodicity' => 'annual', 'year' => 2026],
        ] as $query) {
            $overview = $this->getJson('/api/v1/superadmin/payroll-reports/overview?'.http_build_query($query));
            $overview->assertOk()->assertJsonPath('data.range.periodicity', $query['periodicity']);

            $pdf = $this->postJson('/api/v1/superadmin/payroll-reports/general-summary.pdf', array_merge($query, [
                'tenant_ids' => [$this->tenantA->id],
                'lang' => 'bilingual',
            ]));
            $pdf->assertOk()->assertHeader('Content-Type', 'application/pdf');
            $this->assertStringStartsWith('%PDF-', $pdf->getContent());
        }

        // Single-tenant periodicity summary endpoints (Item 5 on /reports page)
        app(TenantManager::class)->set($this->tenantA);
        $tenantAdmin = User::factory()->create(['tenant_id' => $this->tenantA->id, 'is_active' => true]);
        $tenantAdmin->assignRole('admin');
        $this->actingAs($tenantAdmin, 'sanctum');

        $this->getJson('/api/v1/reports/payroll-period-summary?periodicity=annual&year=2026')
            ->assertOk()
            ->assertJsonPath('data.companies.0.periods_count', 2)
            ->assertJsonPath('data.companies.0.compliance.inss_paid', false);

        $tenantPdf = $this->postJson('/api/v1/reports/payroll-period-summary.pdf', [
            'periodicity' => 'annual',
            'year' => 2026,
            'lang' => 'pt',
        ]);
        $tenantPdf->assertOk()->assertHeader('Content-Type', 'application/pdf');
    }

    public function test_limited_super_admin_only_sees_assigned_companies_in_reports(): void
    {
        $limitedRole = Role::firstOrCreate(['name' => 'super-admin-limited', 'guard_name' => 'web']);
        $limitedUser = User::factory()->create(['is_active' => true]);
        $limitedUser->assignRole($limitedRole);
        $limitedUser->givePermissionTo('view_any_tenant');
        $limitedUser->tenantAccesses()->create([
            'tenant_id' => $this->tenantA->id,
            'role_name' => 'admin',
            'permissions' => ['view_any_payroll'],
            'department_ids' => [],
            'is_active' => true,
        ]);

        $this->actingAs($limitedUser, 'sanctum');

        $this->getJson('/api/v1/superadmin/payroll-reports/overview?periodicity=monthly&year=2026&month=6')
            ->assertOk()
            ->assertJsonCount(1, 'data.companies')
            ->assertJsonPath('data.companies.0.tenant_id', $this->tenantA->id)
            ->assertJsonPath('data.companies.0.status', $this->tenantA->status);

        $this->getJson("/api/v1/superadmin/payroll-reports/tenants/{$this->tenantB->id}/inspect?year=2026&month=6")
            ->assertForbidden();
    }

    public function test_superadmin_can_download_company_inss_and_irt_maps_separately_without_inss_proof(): void
    {
        $this->actingAs($this->superAdmin, 'sanctum');

        // Confirm complete dossier still blocks when Tenant A has no INSS proof
        $this->postJson("/api/v1/superadmin/payroll-reports/tenants/{$this->tenantA->id}/dossier.pdf", [
            'year' => 2026,
            'month' => 6,
            'sections' => ['inss_map', 'irt_map'],
        ])->assertStatus(422);

        // Standalone INSS and IRT maps succeed even without INSS proof
        $inssRes = $this->get("/api/v1/superadmin/payroll-reports/tenants/{$this->tenantA->id}/inss-map.pdf?year=2026&month=6&lang=bilingual");
        $inssRes->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringStartsWith('%PDF-', $inssRes->getContent());

        $irtRes = $this->get("/api/v1/superadmin/payroll-reports/tenants/{$this->tenantA->id}/irt-map.pdf?year=2026&month=6&lang=pt");
        $irtRes->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringStartsWith('%PDF-', $irtRes->getContent());

        // Limited super-admin restricted to Tenant A cannot access Tenant B's maps
        $limitedRole = Role::firstOrCreate(['name' => 'super-admin-limited', 'guard_name' => 'web']);
        $limitedUser = User::factory()->create(['is_active' => true]);
        $limitedUser->assignRole($limitedRole);
        $limitedUser->givePermissionTo('view_any_tenant');
        $limitedUser->tenantAccesses()->create([
            'tenant_id' => $this->tenantA->id,
            'role_name' => 'admin',
            'permissions' => ['view_any_payroll'],
            'department_ids' => [],
            'is_active' => true,
        ]);

        $this->actingAs($limitedUser, 'sanctum');

        $this->get("/api/v1/superadmin/payroll-reports/tenants/{$this->tenantA->id}/inss-map.pdf?year=2026&month=6")
            ->assertOk();
        $this->getJson("/api/v1/superadmin/payroll-reports/tenants/{$this->tenantB->id}/inss-map.pdf?year=2026&month=6")
            ->assertForbidden();
        $this->getJson("/api/v1/superadmin/payroll-reports/tenants/{$this->tenantB->id}/irt-map.pdf?year=2026&month=6")
            ->assertForbidden();
    }

    public function test_tenant_deactivation_and_reactivation_persists_and_reflects_in_reports_overview_and_accessible_companies(): void
    {
        $this->actingAs($this->superAdmin, 'sanctum');

        // Deactivate Tenant B via superadmin endpoint
        $this->putJson("/api/v1/superadmin/tenants/{$this->tenantB->id}", [
            'status' => 'inactive',
        ])
            ->assertOk()
            ->assertJsonPath('data.status', 'inactive');

        $this->assertDatabaseHas('tenants', [
            'id' => $this->tenantB->id,
            'status' => 'inactive',
        ]);

        // Reports overview reflects updated statuses
        $overviewRes = $this->getJson('/api/v1/superadmin/payroll-reports/overview?periodicity=monthly&year=2026&month=6')
            ->assertOk();
        $companies = collect($overviewRes->json('data.companies'))->keyBy('tenant_id');
        $this->assertSame('active', $companies[$this->tenantA->id]['status']);
        $this->assertSame('inactive', $companies[$this->tenantB->id]['status']);

        // Accessible active companies excludes Tenant B
        $accessibleActive = $this->getJson('/api/v1/companies/accessible?status=active')
            ->assertOk()
            ->json('data');
        $activeIds = collect($accessibleActive)->pluck('id')->all();
        $this->assertContains($this->tenantA->id, $activeIds);
        $this->assertNotContains($this->tenantB->id, $activeIds);

        // Reactivate Tenant B
        $this->putJson("/api/v1/superadmin/tenants/{$this->tenantB->id}", [
            'status' => 'active',
        ])
            ->assertOk()
            ->assertJsonPath('data.status', 'active');

        $this->assertDatabaseHas('tenants', [
            'id' => $this->tenantB->id,
            'status' => 'active',
        ]);

        $overviewReactivated = $this->getJson('/api/v1/superadmin/payroll-reports/overview?periodicity=monthly&year=2026&month=6')
            ->assertOk();
        $companiesReactivated = collect($overviewReactivated->json('data.companies'))->keyBy('tenant_id');
        $this->assertSame('active', $companiesReactivated[$this->tenantB->id]['status']);

        $accessibleAfter = $this->getJson('/api/v1/companies/accessible?status=active')
            ->assertOk()
            ->json('data');
        $this->assertContains($this->tenantB->id, collect($accessibleAfter)->pluck('id')->all());
    }

    public function test_superadmin_can_save_and_download_monthly_companies_status_report(): void
    {
        $this->actingAs($this->superAdmin, 'sanctum');

        $this->putJson('/api/v1/superadmin/payroll-reports/monthly-companies', [
            'year' => 2026,
            'month' => 6,
            'entries' => [
                [
                    'tenant_id' => $this->tenantA->id,
                    'status' => 'ok',
                    'observation' => 'Folha conferida e enviada',
                    'situation' => 'Regularizada no INSS',
                ],
                [
                    'tenant_id' => $this->tenantB->id,
                    'status' => 'andamento',
                    'observation' => 'A aguardar comprovativo bancário',
                    'situation' => 'Em validação',
                ],
            ],
        ])
            ->assertOk()
            ->assertJsonCount(2, 'data');

        $this->assertDatabaseHas('company_monthly_reports', [
            'tenant_id' => $this->tenantA->id,
            'year' => 2026,
            'month' => 6,
            'status' => 'ok',
            'observation' => 'Folha conferida e enviada',
            'situation' => 'Regularizada no INSS',
        ]);

        $overview = $this->getJson('/api/v1/superadmin/payroll-reports/overview?periodicity=monthly&year=2026&month=6')
            ->assertOk();
        $companies = collect($overview->json('data.companies'))->keyBy('tenant_id');
        $this->assertSame('ok', $companies[$this->tenantA->id]['monthly_report']['status']);
        $this->assertSame('Folha conferida e enviada', $companies[$this->tenantA->id]['monthly_report']['observation']);
        $this->assertSame('Regularizada no INSS', $companies[$this->tenantA->id]['monthly_report']['situation']);
        $this->assertSame('andamento', $companies[$this->tenantB->id]['monthly_report']['status']);

        // Download endpoint accepts inline updated entries, persists them, and renders valid PDF
        $pdfRes = $this->postJson('/api/v1/superadmin/payroll-reports/monthly-companies.pdf', [
            'year' => 2026,
            'month' => 6,
            'tenant_ids' => [$this->tenantA->id, $this->tenantB->id],
            'lang' => 'pt',
            'disposition' => 'attachment',
            'entries' => [
                [
                    'tenant_id' => $this->tenantA->id,
                    'status' => 'ok',
                    'observation' => 'Folha conferida e enviada',
                    'situation' => 'Regularizada no INSS',
                ],
                [
                    'tenant_id' => $this->tenantB->id,
                    'status' => 'cancelado',
                    'observation' => 'Empresa sem movimento no mês',
                    'situation' => 'Cancelada no período',
                ],
            ],
        ]);

        $pdfRes->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringStartsWith('%PDF-', $pdfRes->getContent());

        $this->assertDatabaseHas('company_monthly_reports', [
            'tenant_id' => $this->tenantB->id,
            'year' => 2026,
            'month' => 6,
            'status' => 'cancelado',
            'observation' => 'Empresa sem movimento no mês',
            'situation' => 'Cancelada no período',
        ]);

        // Rendered blade view contains the inserted values, current date, and bilingual tracking title
        $todayFormatted = now()->format('d/m/Y');
        $renderedHtml = view('pdf.companies-monthly-status', [
            'range' => app(\App\Services\Payroll\CompanyPayrollDossierService::class)->resolvePeriodRange('monthly', 2026, 6),
            'rows' => [
                [
                    'tenant_id' => $this->tenantA->id,
                    'name' => $this->tenantA->name,
                    'tax_id' => $this->tenantA->tax_id,
                    'company_status' => 'active',
                    'service_provided' => 'Serviço de Recursos Humanos - Mensal',
                    'status' => 'ok',
                    'observation' => 'Folha conferida e enviada',
                    'situation' => 'Regularizada no INSS',
                    'report_date' => $todayFormatted,
                ],
                [
                    'tenant_id' => $this->tenantB->id,
                    'name' => $this->tenantB->name,
                    'tax_id' => $this->tenantB->tax_id,
                    'company_status' => 'active',
                    'service_provided' => 'Serviço de Recursos Humanos - Mensal',
                    'status' => 'cancelado',
                    'observation' => 'Empresa sem movimento no mês',
                    'situation' => 'Cancelada no período',
                    'report_date' => $todayFormatted,
                ],
            ],
            'counts' => ['total' => 2, 'ok' => 1, 'andamento' => 0, 'cancelado' => 1],
            'reportDate' => $todayFormatted,
            'scopeLabel' => '2 empresa(s) selecionada(s)',
            'operatorName' => 'Super Admin',
            'lang' => 'bilingual',
            'isBilingual' => true,
        ])->render();

        $this->assertStringContainsString('Formulário de Acompanhamento das Empresas', $renderedHtml);
        $this->assertStringContainsString('企业跟踪表', $renderedHtml);
        $this->assertStringContainsString('Serviço Prestado', $renderedHtml);
        $this->assertStringContainsString('Serviço de Recursos Humanos - Mensal', $renderedHtml);
        $this->assertStringContainsString('人力资源服务 - 月度', $renderedHtml);
        $this->assertStringContainsString('Data', $renderedHtml);
        $this->assertStringContainsString($todayFormatted, $renderedHtml);
        $this->assertTrue(
            strpos($renderedHtml, 'Nº') < strpos($renderedHtml, 'Data')
            && strpos($renderedHtml, 'Data') < strpos($renderedHtml, 'Empresa / NIF')
        );
        $this->assertStringContainsString('Folha conferida e enviada', $renderedHtml);
        $this->assertStringContainsString('Regularizada no INSS', $renderedHtml);
        $this->assertStringContainsString('Cancelado', $renderedHtml);
        $this->assertStringContainsString('Empresa sem movimento no mês', $renderedHtml);

        // Limited super-admin cannot update or export inaccessible tenant
        $limitedRole = Role::firstOrCreate(['name' => 'super-admin-limited', 'guard_name' => 'web']);
        $limitedUser = User::factory()->create(['is_active' => true]);
        $limitedUser->assignRole($limitedRole);
        $limitedUser->givePermissionTo('view_any_tenant');
        $limitedUser->tenantAccesses()->create([
            'tenant_id' => $this->tenantA->id,
            'role_name' => 'admin',
            'permissions' => ['view_any_payroll'],
            'department_ids' => [],
            'is_active' => true,
        ]);

        $this->actingAs($limitedUser, 'sanctum')
            ->putJson('/api/v1/superadmin/payroll-reports/monthly-companies', [
                'year' => 2026,
                'month' => 6,
                'entries' => [
                    [
                        'tenant_id' => $this->tenantB->id,
                        'status' => 'ok',
                        'observation' => 'Tentativa indevida',
                        'situation' => 'N/A',
                    ],
                ],
            ])
            ->assertForbidden();
    }

    public function test_report_documents_marked_not_needed_persist_and_render_zero_in_pdfs(): void
    {
        $this->actingAs($this->superAdmin, 'sanctum');
        $headers = ['X-Tenant-ID' => (string) $this->tenantA->id];

        $this->putJson("/api/v1/payroll/periods/{$this->periodAJune->id}/report", [
            'inss_guide_sent' => false,
            'inss_payment_proof_sent' => false,
            'inss_paid' => false,
            'payslips_summary_sent' => false,
            'payroll_sheet_sent' => true,
            'is_summary_complete' => true,
            'not_needed_flags' => [
                'inss_guide' => ['sent' => true, 'paid' => false],
                'inss_payment_proof' => ['sent' => true, 'paid' => true],
                'payslips_summary_pdf' => ['sent' => true, 'paid' => false],
            ],
        ], $headers)
            ->assertOk()
            ->assertJsonPath('data.not_needed_flags.inss_guide.sent', true)
            ->assertJsonPath('data.not_needed_flags.inss_payment_proof.sent', true)
            ->assertJsonPath('data.not_needed_flags.inss_payment_proof.paid', true)
            ->assertJsonPath('data.mandatory_status.inss_guide.sent_not_needed', true)
            ->assertJsonPath('data.mandatory_status.inss_paid_not_needed', true)
            ->assertJsonPath('data.mandatory_status.inss_payment_proof_not_needed', true);

        // Overview reflects not_needed flags
        $overviewRes = $this->getJson('/api/v1/superadmin/payroll-reports/overview?periodicity=monthly&year=2026&month=6')
            ->assertOk();
        $companies = collect($overviewRes->json('data.companies'))->keyBy('tenant_id');
        $compA = $companies[$this->tenantA->id]['compliance'];
        $this->assertTrue($compA['inss_guide_not_needed']);
        $this->assertTrue($compA['inss_payment_proof_sent_not_needed']);
        $this->assertTrue($compA['inss_paid_not_needed']);
        $this->assertTrue($compA['payslips_summary_not_needed']);
        $this->assertFalse($compA['payroll_sheet_not_needed']);

        // General summary PDF blade renders 0 for not-needed items
        $summaryHtml = view('pdf.companies-general-summary', [
            'overview' => $overviewRes->json('data'),
            'scopeLabel' => $this->tenantA->name,
            'skippedCompanies' => [],
            'operatorName' => 'Super Admin',
            'lang' => 'pt',
            'isBilingual' => false,
        ])->render();
        $this->assertStringContainsString('<span class="badge b-na">0</span>', $summaryHtml);

        // Dossier PDF succeeds even without uploaded INSS proof when marked not_needed, and cover renders 0
        $dossierRes = $this->postJson("/api/v1/superadmin/payroll-reports/tenants/{$this->tenantA->id}/dossier.pdf", [
            'year' => 2026,
            'month' => 6,
            'sections' => ['payroll_sheet'],
            'lang' => 'pt',
        ]);
        $dossierRes->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringStartsWith('%PDF-', $dossierRes->getContent());

        $period = $this->periodAJune->fresh(['tenant', 'report.documents', 'records.employee.department', 'records.contract.position', 'records.items.deduction']);
        $report = $period->report;
        $report->setRelation('period', $period);
        $coverHtml = view('pdf.company-dossier-cover', [
            'tenant' => $this->tenantA,
            'period' => $period,
            'report' => $report,
            'mandatoryStatus' => $report->mandatoryStatus(),
            'financials' => app(\App\Services\Payroll\CompanyPayrollDossierService::class)->extractPeriodFinancials($period),
            'sections' => ['payroll_sheet'],
            'inssPaid' => false,
            'inssPaidNotNeeded' => true,
            'inssProofSent' => false,
            'inssProofSentNotNeeded' => true,
            'inssProofDoc' => null,
            'operatorName' => 'Super Admin',
            'lang' => 'pt',
            'isBilingual' => false,
        ])->render();
        $this->assertStringContainsString('<span class="badge badge-na">0</span>', $coverHtml);
    }

    public function test_general_summary_pdf_removes_folhas_adds_numbering_separates_sections_and_does_not_repeat_headers(): void
    {
        $this->actingAs($this->superAdmin, 'sanctum');

        $overview = $this->getJson('/api/v1/superadmin/payroll-reports/overview?periodicity=annual&year=2026')
            ->assertOk()
            ->json('data');

        $html = view('pdf.companies-general-summary', [
            'overview' => $overview,
            'scopeLabel' => 'Todas as empresas',
            'skippedCompanies' => [
                ['tenant_id' => 999, 'tenant_name' => 'Empresa Sem Comprovativo', 'reason' => 'Sem comprovativo INSS'],
            ],
            'operatorName' => 'Super Admin',
            'lang' => 'bilingual',
            'isBilingual' => true,
        ])->render();

        $this->assertStringNotContainsString('<thead>', $html);
        $this->assertStringNotContainsString('table-header-group', $html);
        $this->assertStringNotContainsString('>Folhas', $html);
        $this->assertStringNotContainsString('期数', $html);
        $this->assertStringNotContainsString('>Docs', $html);
        $this->assertStringNotContainsString('文件', $html);
        $this->assertStringContainsString('<span class="badge b-ok">NÃO PRECISA</span>', $html);

        // Nº appears as the first column before Empresa / NIF and rows are numbered 1, 2
        $posSection1 = strpos($html, '1. ESTADOS DE ENVIO E CONFORMIDADE POR EMPRESA');
        $posNumHeader = strpos($html, 'Nº', $posSection1);
        $posEmpresaHeader = strpos($html, 'Empresa / NIF', $posSection1);
        $this->assertNotFalse($posSection1);
        $this->assertNotFalse($posNumHeader);
        $this->assertNotFalse($posEmpresaHeader);
        $this->assertLessThan($posEmpresaHeader, $posNumHeader);
        $this->assertStringContainsString('<td class="center">1</td>', $html);
        $this->assertStringContainsString('<td class="center">2</td>', $html);

        // Section 2, Section 3 and Skipped Companies always start on a new page
        $this->assertStringContainsString('<div class="section-title page-break">2. RESUMO FINANCEIRO POR EMPRESA', $html);
        $this->assertStringContainsString('<div class="section-title page-break">3. EVOLUÇÃO MENSAL E DETALHE DE PERÍODOS', $html);
        $this->assertStringContainsString('<div class="section-title page-break">EMPRESAS EXCLUÍDAS DO LOTE DE DOSSIÊS', $html);

        // Generated monthly PDF (2 companies, Section 1 + Section 2) produces >= 2 pages
        $pdfRes = $this->postJson('/api/v1/superadmin/payroll-reports/general-summary.pdf', [
            'periodicity' => 'monthly',
            'year' => 2026,
            'month' => 6,
            'lang' => 'pt',
        ]);
        $pdfRes->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $pdfContent = $pdfRes->getContent();
        $this->assertStringStartsWith('%PDF-', $pdfContent);

        preg_match_all('/\/Type\s*\/Page\b(?!s)/', $pdfContent, $pageMatches);
        $this->assertGreaterThanOrEqual(2, count($pageMatches[0]));
    }

    public function test_company_dossier_includes_inss_guide_and_all_employee_payslips_across_chunks_and_soft_deleted_employees(): void
    {
        $this->actingAs($this->superAdmin, 'sanctum');

        $tenant = Tenant::factory()->create([
            'name' => 'Gama Serviços Lda',
            'slug' => 'gama-servicos',
            'tax_id' => '5000300300',
            'inss_number' => 'INSS-3003',
        ]);
        app(TenantManager::class)->set($tenant);

        // Create 12 employees (crosses the 10-employee payslip chunk boundary)
        $employees = [];
        for ($i = 1; $i <= 12; $i++) {
            $emp = Employee::factory()->create([
                'tenant_id' => $tenant->id,
                'first_name' => sprintf('Worker%02d', $i),
                'last_name' => 'DossierTest',
                'status' => 'active',
            ]);
            EmployeeContract::factory()->create([
                'tenant_id' => $tenant->id,
                'employee_id' => $emp->id,
                'base_salary' => 200000 + ($i * 1000),
                'is_active' => true,
                'start_date' => '2026-01-01',
            ]);
            $employees[] = $emp;
        }

        $period = PayrollPeriod::create([
            'tenant_id' => $tenant->id,
            'name' => 'Agosto/2026',
            'period_type' => 'monthly',
            'period_start' => '2026-08-01',
            'period_end' => '2026-08-31',
            'status' => 'open',
        ]);

        $headers = ['X-Tenant-ID' => (string) $tenant->id];
        $this->postJson("/api/v1/payroll/periods/{$period->id}/process", [], $headers)->assertOk();
        $this->postJson("/api/v1/payroll/periods/{$period->id}/approve", [], $headers)->assertOk();
        $period = $period->fresh();

        // Soft-delete one employee after payroll approval — their payslip must still render with their name!
        $employees[11]->delete();

        $samplePdf = PdfDocument::make('pdf.inss-map', [
            'tenant' => $tenant,
            'period' => $period,
            'rows' => [],
            'totals' => [
                'total_inss_base' => 0,
                'total_inss_employee' => 0,
                'total_inss_employer' => 0,
                'total_inss' => 0,
            ],
            'inssPaid' => true,
            'inssProofSent' => true,
            'operatorName' => 'Operador',
        ], 'a4', 'portrait', 'pt')->output();

        // Upload BOTH inss_guide (marked sent & paid) and inss_payment_proof
        $tmpGuide = tempnam(sys_get_temp_dir(), 'inss_guide_').'.pdf';
        file_put_contents($tmpGuide, $samplePdf);
        $guideReq = Request::create('/', 'POST', [], [], [
            'file' => new UploadedFile($tmpGuide, 'guia-pagamento-inss.pdf', 'application/pdf', null, true),
        ]);
        app(PayrollPeriodReportService::class)->addDocument(
            period: $period,
            validated: [
                'document_type' => 'inss_guide',
                'title' => 'Guia de Pagamento INSS Agosto',
                'is_paid' => true,
                'is_sent' => true,
            ],
            request: $guideReq,
            actor: $this->superAdmin,
        );

        $tmpProof = tempnam(sys_get_temp_dir(), 'inss_proof_').'.pdf';
        file_put_contents($tmpProof, $samplePdf);
        $proofReq = Request::create('/', 'POST', [], [], [
            'file' => new UploadedFile($tmpProof, 'comprovativo-inss.pdf', 'application/pdf', null, true),
        ]);
        app(PayrollPeriodReportService::class)->addDocument(
            period: $period,
            validated: [
                'document_type' => 'inss_payment_proof',
                'title' => 'Comprovativo INSS Agosto',
                'is_paid' => true,
                'is_sent' => true,
            ],
            request: $proofReq,
            actor: $this->superAdmin,
        );

        // Generate dossier PDF with payslips + inss_guide + inss_payment_proof
        $response = $this->post("/api/v1/superadmin/payroll-reports/tenants/{$tenant->id}/dossier.pdf", [
            'year' => 2026,
            'month' => 8,
            'lang' => 'pt',
            'sections' => ['payslips', 'inss_guide', 'inss_payment_proof'],
        ]);
        $response->assertOk();
        $binary = $response->getContent();
        $this->assertStringStartsWith('%PDF-', $binary);

        // Inspect generated PDF pages and text using pdftotext if available
        $outPath = tempnam(sys_get_temp_dir(), 'dossier_verify_').'.pdf';
        file_put_contents($outPath, $binary);
        try {
            $txtOut = shell_exec('pdftotext '.escapeshellarg($outPath).' - 2>/dev/null');
            if (is_string($txtOut) && trim($txtOut) !== '') {
                $this->assertStringContainsString('GUIA DE PAGAMENTO INSS', $txtOut);
                $this->assertStringContainsString('Guia de Pagamento INSS Agosto', $txtOut);
                $this->assertStringContainsString('COMPROVATIVO DE PAGAMENTO INSS', $txtOut);
                // Every single one of the 12 employees (including the soft-deleted #12) must appear!
                for ($i = 1; $i <= 12; $i++) {
                    $this->assertStringContainsString(sprintf('Worker%02d DossierTest', $i), $txtOut);
                }
            }
        } finally {
            @unlink($outPath);
            @unlink($tmpGuide);
            @unlink($tmpProof);
        }
    }

    private function createApprovedPeriodForTenant(
        Tenant $tenant,
        string $name,
        string $start,
        string $end,
        float $salary,
    ): PayrollPeriod {
        app(TenantManager::class)->set($tenant);

        $employee = Employee::query()->where('tenant_id', $tenant->id)->first();
        if (! $employee) {
            $employee = Employee::factory()->create([
                'tenant_id' => $tenant->id,
                'status' => 'active',
            ]);
            EmployeeContract::factory()->create([
                'tenant_id' => $tenant->id,
                'employee_id' => $employee->id,
                'base_salary' => $salary,
                'is_active' => true,
                'start_date' => '2026-01-01',
            ]);
            AttendanceRecord::create([
                'tenant_id' => $tenant->id,
                'employee_id' => $employee->id,
                'date' => $start,
                'status' => 'present',
                'total_worked' => 480,
                'late_minutes' => 0,
                'overtime_minutes' => 0,
            ]);
        }

        $period = PayrollPeriod::create([
            'tenant_id' => $tenant->id,
            'name' => $name,
            'period_type' => 'monthly',
            'period_start' => $start,
            'period_end' => $end,
            'status' => 'open',
        ]);

        $this->actingAs($this->superAdmin, 'sanctum');
        $headers = ['X-Tenant-ID' => (string) $tenant->id];
        $this->postJson("/api/v1/payroll/periods/{$period->id}/process", [], $headers)->assertOk();
        $this->postJson("/api/v1/payroll/periods/{$period->id}/approve", [], $headers)->assertOk();

        return $period->fresh();
    }
}
