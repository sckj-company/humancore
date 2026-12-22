<?php

namespace Tests\Feature;

use App\Models\PayrollPeriod;
use App\Models\PayrollPeriodReport;
use App\Models\PayrollPeriodReportDocument;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Tenant\TenantManager;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\SettingSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * A contabilidade (token superadmin) lista e descarrega os documentos que o RH
 * carregou no relatório de período, por NIF e mês.
 */
class SuperadminPeriodDocumentsTest extends TestCase
{
    use RefreshDatabase;

    private User $superAdmin;

    private Tenant $tenant;

    private Tenant $outro;

    /** @var array<string, PayrollPeriodReportDocument> */
    private array $docs = [];

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        $this->seed(PermissionSeeder::class);
        $this->seed(SettingSeeder::class);

        $this->superAdmin = User::factory()->create(['name' => 'Contabilidade', 'is_active' => true]);
        $this->superAdmin->assignRole('super-admin');

        $this->tenant = Tenant::factory()->create(['name' => 'Bingni Lda', 'tax_id' => '5400001111']);
        $this->outro = Tenant::factory()->create(['name' => 'Outra Lda', 'tax_id' => '5400002222']);

        $period = PayrollPeriod::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Outubro/2026',
            'period_type' => 'monthly',
            'period_start' => '2026-10-01',
            'period_end' => '2026-10-31',
            'status' => 'approved',
        ]);
        $report = PayrollPeriodReport::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenant->id,
            'payroll_period_id' => $period->id,
            'is_summary_complete' => true,
            'submitted_at' => now(),
        ]);
        foreach (['payroll_sheet', 'payslips_summary_pdf', 'inss_guide', 'inss_payment_proof'] as $tipo) {
            $path = "payroll-reports/{$this->tenant->id}/{$tipo}.pdf";
            Storage::disk('local')->put($path, "%PDF-1.4 {$tipo}");
            $this->docs[$tipo] = PayrollPeriodReportDocument::withoutGlobalScopes()->create([
                'tenant_id' => $this->tenant->id,
                'payroll_period_report_id' => $report->id,
                'document_type' => $tipo,
                'title' => "Título {$tipo}",
                'file_path' => $path,
                'file_name' => "{$tipo}.pdf",
                'mime_type' => 'application/pdf',
                'file_size' => 20,
            ]);
        }

        app(TenantManager::class)->clear();
    }

    public function test_lista_documentos_do_periodo_por_nif_e_mes(): void
    {
        $this->actingAs($this->superAdmin, 'sanctum');

        $res = $this->getJson('/api/v1/superadmin/payroll-reports/period-documents-by-nif?nif=5400001111&year=2026&month=10')
            ->assertOk()
            ->assertJsonPath('data.tenant.id', $this->tenant->id)
            ->assertJsonCount(1, 'data.periods')
            ->assertJsonPath('data.periods.0.period_start', '2026-10-01')
            ->assertJsonPath('data.periods.0.report.is_summary_complete', true)
            ->assertJsonCount(4, 'data.periods.0.documents');

        $tipos = collect($res->json('data.periods.0.documents'))->pluck('document_type')->sort()->values()->all();
        $this->assertSame(['inss_guide', 'inss_payment_proof', 'payroll_sheet', 'payslips_summary_pdf'], $tipos);
        $this->assertSame('inss_guide.pdf', collect($res->json('data.periods.0.documents'))
            ->firstWhere('document_type', 'inss_guide')['file_name']);
    }

    public function test_mes_sem_periodo_devolve_lista_vazia(): void
    {
        $this->actingAs($this->superAdmin, 'sanctum');

        $this->getJson('/api/v1/superadmin/payroll-reports/period-documents-by-nif?nif=5400001111&year=2026&month=11')
            ->assertOk()
            ->assertJsonPath('data.periods', []);
    }

    public function test_nif_desconhecido_devolve_404(): void
    {
        $this->actingAs($this->superAdmin, 'sanctum');

        $this->getJson('/api/v1/superadmin/payroll-reports/period-documents-by-nif?nif=9999999999&year=2026&month=10')
            ->assertNotFound();
    }

    public function test_utilizador_de_empresa_nao_acede(): void
    {
        $rh = User::factory()->create(['tenant_id' => $this->tenant->id, 'is_active' => true]);
        $rh->assignRole('hr-manager');
        app(TenantManager::class)->set($this->tenant);
        $this->actingAs($rh, 'sanctum');

        $this->getJson('/api/v1/superadmin/payroll-reports/period-documents-by-nif?nif=5400001111&year=2026&month=10')
            ->assertForbidden();
        $this->get("/api/v1/superadmin/payroll-reports/period-documents/{$this->docs['inss_guide']->id}/download")
            ->assertForbidden();
    }

    public function test_download_devolve_o_ficheiro(): void
    {
        $this->actingAs($this->superAdmin, 'sanctum');

        $res = $this->get("/api/v1/superadmin/payroll-reports/period-documents/{$this->docs['inss_guide']->id}/download");
        $res->assertOk();
        $this->assertSame('%PDF-1.4 inss_guide', $res->streamedContent() ?: $res->getContent());
    }

    public function test_download_sem_acesso_ao_tenant_devolve_403(): void
    {
        $limitedRole = Role::firstOrCreate(['name' => 'super-admin-limited', 'guard_name' => 'web']);
        $limitado = User::factory()->create(['is_active' => true]);
        $limitado->assignRole($limitedRole);
        $limitado->givePermissionTo('view_any_tenant');
        $limitado->tenantAccesses()->create([
            'tenant_id' => $this->outro->id,
            'role_name' => 'admin',
            'permissions' => ['view_any_payroll'],
            'department_ids' => [],
            'is_active' => true,
        ]);
        $this->actingAs($limitado, 'sanctum');

        $this->get("/api/v1/superadmin/payroll-reports/period-documents/{$this->docs['inss_guide']->id}/download")
            ->assertForbidden();
    }

    public function test_download_de_documento_inexistente_devolve_404(): void
    {
        $this->actingAs($this->superAdmin, 'sanctum');

        $this->get('/api/v1/superadmin/payroll-reports/period-documents/999999/download')
            ->assertNotFound();
    }
}
