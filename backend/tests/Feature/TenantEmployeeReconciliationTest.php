<?php

namespace Tests\Feature;

use App\Models\Employee;
use App\Models\EmployeeContract;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Employee\EmployeeReconciliationService;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\SettingSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\TestCase;

class TenantEmployeeReconciliationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(PermissionSeeder::class);
        $this->seed(SettingSeeder::class);
    }

    private function makeSuperAdmin(Tenant $tenant): User
    {
        $user = User::factory()->create([
            'tenant_id' => $tenant->id,
            'password' => Hash::make('password'),
            'is_active' => true,
        ]);
        $user->assignRole('super-admin');

        return $user;
    }

    private function makeExcelFile(array $rows): UploadedFile
    {
        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();

        foreach ($rows as $rIdx => $row) {
            foreach ($row as $cIdx => $val) {
                $colLetter = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($cIdx + 1);
                $sheet->setCellValue($colLetter.($rIdx + 1), $val);
            }
        }

        $tmpPath = tempnam(sys_get_temp_dir(), 'recon_').'.xlsx';
        (new Xlsx($spreadsheet))->save($tmpPath);

        return new UploadedFile(
            $tmpPath,
            'funcionarios_corretos.xlsx',
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            null,
            true
        );
    }

    public function test_non_super_admin_cannot_reconcile_tenant_employees(): void
    {
        $tenant = Tenant::factory()->create();
        $user = User::factory()->create([
            'tenant_id' => $tenant->id,
            'password' => Hash::make('password'),
            'is_active' => true,
        ]);
        $user->assignRole('employee');

        $file = $this->makeExcelFile([
            ['Nome Completo', 'BI'],
            ['João Manuel', '001234567LA045'],
        ]);

        $this->actingAs($user, 'sanctum')
            ->postJson("/api/v1/superadmin/tenants/{$tenant->id}/employees/reconciliation/preview", [
                'file' => $file,
            ])
            ->assertForbidden();
    }

    public function test_preview_matches_partial_single_name_and_document_and_returns_before_after_diff(): void
    {
        $tenant = Tenant::factory()->create();
        $admin = $this->makeSuperAdmin($tenant);

        // Employee 1: only has first name "João" in system, missing BI & NIF
        $emp1 = Employee::withoutGlobalScopes()->create([
            'tenant_id' => $tenant->id,
            'employee_code' => 'EMP-001',
            'first_name' => 'João',
            'last_name' => '',
            'status' => 'active',
        ]);

        // Employee 2: matched by BI, has typo in name and missing INSS
        $emp2 = Employee::withoutGlobalScopes()->create([
            'tenant_id' => $tenant->id,
            'employee_code' => 'EMP-002',
            'first_name' => 'Maria',
            'last_name' => 'Fernandes',
            'id_document_type' => 'BI',
            'id_document_number' => '009876543LA021',
            'status' => 'active',
        ]);

        $file = $this->makeExcelFile([
            ['Nome Completo', 'BI', 'NIF', 'INSS', 'Telefone'],
            ['João Manuel da Silva', '001234567LA045', '5412345678', '123456789', '923000111'],
            ['Maria Fernanda Mendes', '009876543LA021', '5498765432', '987654321', '923000222'],
            ['Carlos Inexistente', '005555555LA011', '5400000001', '111222333', '923000333'],
        ]);

        $response = $this->actingAs($admin, 'sanctum')
            ->postJson("/api/v1/superadmin/tenants/{$tenant->id}/employees/reconciliation/preview", [
                'file' => $file,
            ]);

        $response->assertOk();
        $data = $response->json('data');

        $this->assertSame(3, $data['summary']['total_document_rows']);
        $this->assertSame(2, $data['summary']['matched_total']);
        $this->assertSame(2, $data['summary']['matched_with_changes']);
        $this->assertSame(1, $data['summary']['unmatched_document_rows']);

        $itemsById = collect($data['items'])->keyBy('employee_id');

        $item1 = $itemsById->get($emp1->id);
        $this->assertNotNull($item1);
        $this->assertSame('partial', $item1['match_confidence']);
        $this->assertSame('João', $item1['before']['first_name']);
        $this->assertSame('', $item1['before']['last_name']);
        $this->assertSame('João', $item1['after']['first_name']);
        $this->assertSame('Manuel da Silva', $item1['after']['last_name']);
        $this->assertSame('001234567LA045', $item1['after']['id_document_number']);
        $this->assertSame('BI', $item1['after']['id_document_type']);

        $item2 = $itemsById->get($emp2->id);
        $this->assertNotNull($item2);
        $this->assertSame('exact', $item2['match_confidence']);
        $this->assertSame('Fernanda Mendes', $item2['after']['last_name']);
        $this->assertSame('987654321', $item2['after']['social_security_id']);
    }

    public function test_apply_persists_confirmed_and_edited_changes_and_blocks_duplicates(): void
    {
        $tenant = Tenant::factory()->create();
        $admin = $this->makeSuperAdmin($tenant);

        $emp1 = Employee::withoutGlobalScopes()->create([
            'tenant_id' => $tenant->id,
            'employee_code' => 'EMP-010',
            'first_name' => 'João',
            'last_name' => '',
            'status' => 'active',
        ]);

        $emp2 = Employee::withoutGlobalScopes()->create([
            'tenant_id' => $tenant->id,
            'employee_code' => 'EMP-011',
            'first_name' => 'Ana',
            'last_name' => 'Paula',
            'id_document_number' => '001112223LA001',
            'status' => 'active',
        ]);

        $response = $this->actingAs($admin, 'sanctum')
            ->postJson("/api/v1/superadmin/tenants/{$tenant->id}/employees/reconciliation/apply", [
                'updates' => [
                    [
                        'employee_id' => $emp1->id,
                        'fields' => [
                            'first_name' => 'João',
                            'last_name' => 'Manuel Editado',
                            'id_document_type' => 'BI',
                            'id_document_number' => '009998887LA045',
                            'tax_id' => '5400112233',
                            'phone' => '923444555',
                        ],
                    ],
                    [
                        // Duplicate BI with emp1? No, emp2 tries to take emp1's newly saved BI or another existing BI
                        'employee_id' => $emp2->id,
                        'fields' => [
                            'id_document_number' => '009998887LA045',
                        ],
                    ],
                ],
            ]);

        $response->assertOk();
        $data = $response->json('data');

        $this->assertSame(1, $data['updated_count']);
        $this->assertCount(1, $data['errors']);

        $emp1->refresh();
        $this->assertSame('Manuel Editado', $emp1->last_name);
        $this->assertSame('009998887LA045', $emp1->id_document_number);
        $this->assertSame('5400112233', $emp1->tax_id);
        $this->assertSame('923444555', $emp1->phone);
    }

    public function test_pdf_text_parser_extracts_tabular_employee_rows(): void
    {
        $service = app(EmployeeReconciliationService::class);

        $samplePdfText = <<<'TEXT'
LISTAGEM DE FUNCIONÁRIOS
Nome Completo               BI                  NIF             INSS          Telefone
João Manuel da Silva        001234567LA045      5412345678      123456789     923000111
Maria Fernanda Mendes       009876543LA021      5498765432      987654321     923000222
TEXT;

        $parsed = $service->parsePdfText($samplePdfText);

        $this->assertCount(2, $parsed);
        $this->assertSame('João', $parsed[0]['first_name']);
        $this->assertSame('Manuel da Silva', $parsed[0]['last_name']);
        $this->assertSame('001234567LA045', $parsed[0]['id_document_number']);
        $this->assertSame('5412345678', $parsed[0]['tax_id']);
        $this->assertSame('123456789', $parsed[0]['social_security_id']);
    }

    public function test_preview_matches_swapped_or_reordered_names(): void
    {
        $tenant = Tenant::factory()->create();
        $admin = $this->makeSuperAdmin($tenant);

        $emp1 = Employee::withoutGlobalScopes()->create([
            'tenant_id' => $tenant->id,
            'employee_code' => 'EMP-101',
            'first_name' => 'João',
            'last_name' => 'Miguel',
            'status' => 'active',
        ]);

        $emp2 = Employee::withoutGlobalScopes()->create([
            'tenant_id' => $tenant->id,
            'employee_code' => 'EMP-102',
            'first_name' => 'Ana',
            'last_name' => 'da Silva',
            'status' => 'active',
        ]);

        $file = $this->makeExcelFile([
            ['Nome Completo', 'BI', 'NIF'],
            ['Miguel João', '001122334LA010', '5411223344'],
            ['Silva Ana Maria', '005566778LA020', '5455667788'],
        ]);

        $response = $this->actingAs($admin, 'sanctum')
            ->postJson("/api/v1/superadmin/tenants/{$tenant->id}/employees/reconciliation/preview", [
                'file' => $file,
            ]);

        $response->assertOk();
        $data = $response->json('data');

        $this->assertSame(2, $data['summary']['matched_total']);
        $itemsById = collect($data['items'])->keyBy('employee_id');

        $item1 = $itemsById->get($emp1->id);
        $this->assertNotNull($item1);
        $this->assertContains('Nome (ordem trocada)', $item1['match_reasons']);
        $this->assertSame('Miguel', $item1['after']['first_name']);
        $this->assertSame('João', $item1['after']['last_name']);
        $this->assertSame('001122334LA010', $item1['after']['id_document_number']);

        $item2 = $itemsById->get($emp2->id);
        $this->assertNotNull($item2);
        $this->assertSame('Silva', $item2['after']['first_name']);
        $this->assertSame('Ana Maria', $item2['after']['last_name']);
    }

    public function test_salary_zero_deactivates_employee_and_contract_while_positive_salary_updates_or_reactivates(): void
    {
        $tenant = Tenant::factory()->create();
        $admin = $this->makeSuperAdmin($tenant);

        // 1. Active employee with active contract -> document has salary 0 => deactivate employee & contract
        $empZero = Employee::withoutGlobalScopes()->create([
            'tenant_id' => $tenant->id,
            'employee_code' => 'EMP-201',
            'first_name' => 'Carlos',
            'last_name' => 'Zero',
            'status' => 'active',
        ]);
        $contractZero = EmployeeContract::withoutGlobalScopes()->create([
            'tenant_id' => $tenant->id,
            'employee_id' => $empZero->id,
            'contract_type' => 'permanent',
            'base_salary' => 100000,
            'salary_frequency' => 'monthly',
            'start_date' => '2025-01-01',
            'is_active' => true,
        ]);

        // 2. Active employee with active contract (100k) -> document has 150k => update contract salary
        $empUpdate = Employee::withoutGlobalScopes()->create([
            'tenant_id' => $tenant->id,
            'employee_code' => 'EMP-202',
            'first_name' => 'Beatriz',
            'last_name' => 'Atualiza',
            'status' => 'active',
        ]);
        $contractUpdate = EmployeeContract::withoutGlobalScopes()->create([
            'tenant_id' => $tenant->id,
            'employee_id' => $empUpdate->id,
            'contract_type' => 'permanent',
            'base_salary' => 100000,
            'salary_frequency' => 'monthly',
            'start_date' => '2025-01-01',
            'is_active' => true,
        ]);

        // 3. Inactive employee with expired contract -> document has 200k => reactivate & create new contract
        $empReactivate = Employee::withoutGlobalScopes()->create([
            'tenant_id' => $tenant->id,
            'employee_code' => 'EMP-203',
            'first_name' => 'Pedro',
            'last_name' => 'Reativa',
            'status' => 'inactive',
        ]);
        $expiredContract = EmployeeContract::withoutGlobalScopes()->create([
            'tenant_id' => $tenant->id,
            'employee_id' => $empReactivate->id,
            'contract_type' => 'fixed_term',
            'base_salary' => 80000,
            'salary_frequency' => 'monthly',
            'start_date' => '2024-01-01',
            'end_date' => '2024-12-31',
            'is_active' => true,
        ]);

        // Preview from Excel with Portuguese formatted salaries
        $file = $this->makeExcelFile([
            ['Código', 'Nome Completo', 'Salário Base'],
            ['EMP-201', 'Carlos Zero', '0,00'],
            ['EMP-202', 'Beatriz Atualiza', '150.000,00'],
            ['EMP-203', 'Pedro Reativa', '200.000,00'],
        ]);

        $preview = $this->actingAs($admin, 'sanctum')
            ->postJson("/api/v1/superadmin/tenants/{$tenant->id}/employees/reconciliation/preview", [
                'file' => $file,
            ])
            ->assertOk()
            ->json('data');

        $itemsById = collect($preview['items'])->keyBy('employee_id');
        $this->assertContains('Desativar funcionário (salário 0)', $itemsById->get($empZero->id)['planned_actions']);
        $this->assertContains('Desativar contrato ativo', $itemsById->get($empZero->id)['planned_actions']);
        $this->assertContains('Reativar funcionário', $itemsById->get($empReactivate->id)['planned_actions']);

        // Apply all 3
        $updates = collect($preview['items'])->map(fn (array $item): array => [
            'employee_id' => $item['employee_id'],
            'fields' => $item['after'],
        ])->values()->all();

        $apply = $this->actingAs($admin, 'sanctum')
            ->postJson("/api/v1/superadmin/tenants/{$tenant->id}/employees/reconciliation/apply", [
                'updates' => $updates,
            ])
            ->assertOk()
            ->json('data');

        $this->assertSame(3, $apply['updated_count']);
        $this->assertSame(1, $apply['deactivated_count']);
        $this->assertSame(1, $apply['reactivated_count']);
        $this->assertSame(1, $apply['contracts_created_count']);
        $this->assertSame(1, $apply['contracts_updated_count']);
        $this->assertSame(1, $apply['contracts_deactivated_count']);
        $this->assertCount(3, $apply['change_logs']);

        $empZero->refresh();
        $contractZero->refresh();
        $this->assertSame('inactive', $empZero->status);
        $this->assertFalse($contractZero->is_active);

        $contractUpdate->refresh();
        $this->assertSame('150000.00', $contractUpdate->base_salary);

        $empReactivate->refresh();
        $expiredContract->refresh();
        $this->assertSame('active', $empReactivate->status);
        $this->assertFalse($expiredContract->is_active);
        $newContract = $empReactivate->activeContract()->first();
        $this->assertNotNull($newContract);
        $this->assertSame('200000.00', $newContract->base_salary);
        $this->assertTrue($newContract->is_active);
    }

    public function test_inss_virtual_pdf_does_not_leak_percentage_rates_into_nif_or_inss(): void
    {
        $service = app(EmployeeReconciliationService::class);

        $inssPdfText = <<<'TEXT'
FOLHA DE REMUNERAÇÕES DO MÊS DE NOVEMBRO DE 2026
Nome Completo                 Nº INSS       Contribuinte  Segurado    Salário Base    Remun. Adic.    Total Base
FRANCISCO SIMAO MALAQUIAS     006744703     8%            3%          150.000,00      0,00            150.000,00
MIGUEL PANZO CARLOS           006576455     8%            3%          0,00            0,00            0,00
Total Remunerações                                                    150.000,00      0,00            150.000,00
TEXT;

        $parsed = $service->parsePdfText($inssPdfText);

        $this->assertCount(2, $parsed);
        $this->assertSame('006744703', $parsed[0]['social_security_id']);
        $this->assertSame('150000.00', $parsed[0]['base_salary']);
        $this->assertArrayNotHasKey('tax_id', $parsed[0]);
        $this->assertSame('006576455', $parsed[1]['social_security_id']);
        $this->assertSame('0.00', $parsed[1]['base_salary']);
    }

    public function test_excel_with_company_metadata_header_and_accented_names_matches_correctly(): void
    {
        $tenant = Tenant::factory()->create();
        $admin = $this->makeSuperAdmin($tenant);

        // System has unaccented or accented names without INSS yet
        $emp1 = Employee::withoutGlobalScopes()->create([
            'tenant_id' => $tenant->id,
            'employee_code' => 'EMP-301',
            'first_name' => 'Angelo',
            'last_name' => 'Chinguli Chilombo Camunha',
            'status' => 'active',
        ]);
        $emp2 = Employee::withoutGlobalScopes()->create([
            'tenant_id' => $tenant->id,
            'employee_code' => 'EMP-302',
            'first_name' => 'Eduardo',
            'last_name' => 'Domingos',
            'status' => 'active',
        ]);

        $file = $this->makeExcelFile([
            ['Folha de Remuneração Normal'],
            ['Mês de referência: novembro/2026'],
            [],
            ['Informações do Contribuinte'],
            ['Nome:', 'BINGNI-COMERCIO E SERVIÇOS, (SU), LDA'],
            ['NIS:', '6377227'],
            ['NIF:', '5000800970'],
            [],
            ['Informações dos Trabalhadores'],
            ['Inscrição Inss', 'Nome', 'Categoria Profissional', 'Salário Base', 'Remunerações Adicionais', 'Total'],
            ['6307497', 'ÂNGELO CHINGULI CHILOMBO CAMUNHA', 'OPERÁRIO NÃO QUALIFICADO', '100.000,00', '0,00', '100.000,00'],
            ['7607764', 'EDUARDO DOMINGOS', 'OPERÁRIO NÃO QUALIFICADO', '0,00', '0,00', '0,00'],
            [],
            ['Total de Remunerações', '', '', '100.000,00', '0,00', '100.000,00'],
            ['Total Parcela Segurado 3%', '', '', '3.000,00', '0,00', '3.000,00'],
        ]);

        $preview = $this->actingAs($admin, 'sanctum')
            ->postJson("/api/v1/superadmin/tenants/{$tenant->id}/employees/reconciliation/preview", [
                'file' => $file,
            ])
            ->assertOk()
            ->json('data');

        $this->assertSame(2, $preview['summary']['total_document_rows']);
        $this->assertSame(2, $preview['summary']['matched_total']);
        $this->assertSame(0, $preview['summary']['unmatched_document_rows']);

        $itemsById = collect($preview['items'])->keyBy('employee_id');
        $this->assertSame('6307497', $itemsById->get($emp1->id)['after']['social_security_id']);
        $this->assertSame('100000.00', $itemsById->get($emp1->id)['after']['base_salary']);
        $this->assertSame('7607764', $itemsById->get($emp2->id)['after']['social_security_id']);
        $this->assertSame('0.00', $itemsById->get($emp2->id)['after']['base_salary']);
        $this->assertSame('inactive', $itemsById->get($emp2->id)['after']['status']);
    }

    public function test_superadmin_can_batch_preview_and_apply_reconciliation_for_multiple_companies(): void
    {
        $tenantA = Tenant::factory()->create(['name' => 'Empresa Alfa Lda', 'inss_number' => '6377227']);
        $tenantB = Tenant::factory()->create(['name' => 'Empresa Beta Lda', 'inss_number' => '9988776']);

        $admin = $this->makeSuperAdmin($tenantA);

        $empA = Employee::factory()->create([
            'tenant_id' => $tenantA->id,
            'first_name' => 'João',
            'last_name' => 'Manuel',
            'social_security_id' => null,
        ]);
        $empB = Employee::factory()->create([
            'tenant_id' => $tenantB->id,
            'first_name' => 'Maria',
            'last_name' => 'António',
            'social_security_id' => null,
        ]);

        $fileA = $this->makeExcelFile([
            ['NISS: 6377227'],
            ['Nome', 'INSS', 'Salário Base'],
            ['João Manuel', '001122334', '120000'],
        ], 'empresa_alfa.xlsx');

        $fileB = $this->makeExcelFile([
            ['Empresa Beta Lda'],
            ['Nome', 'INSS', 'Salário Base'],
            ['Maria António', '005566778', '150000'],
        ], 'empresa_beta.xlsx');

        $batchPreview = $this->actingAs($admin, 'sanctum')
            ->post('/api/v1/superadmin/employees/reconciliation/batch-preview', [
                'files' => [$fileA, $fileB],
                'tenant_ids' => ['', ''],
            ])
            ->assertOk()
            ->json('data');

        $this->assertCount(2, $batchPreview['results']);
        $this->assertSame('ready', $batchPreview['results'][0]['status']);
        $this->assertSame($tenantA->id, $batchPreview['results'][0]['tenant']['id']);
        $this->assertTrue($batchPreview['results'][0]['auto_detected']);

        $this->assertSame('ready', $batchPreview['results'][1]['status']);
        $this->assertSame($tenantB->id, $batchPreview['results'][1]['tenant']['id']);
        $this->assertTrue($batchPreview['results'][1]['auto_detected']);

        $batchApply = $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/superadmin/employees/reconciliation/batch-apply', [
                'companies' => [
                    [
                        'tenant_id' => $tenantA->id,
                        'updates' => [[
                            'employee_id' => $empA->id,
                            'fields' => $batchPreview['results'][0]['items'][0]['after'],
                        ]],
                    ],
                    [
                        'tenant_id' => $tenantB->id,
                        'updates' => [[
                            'employee_id' => $empB->id,
                            'fields' => $batchPreview['results'][1]['items'][0]['after'],
                        ]],
                    ],
                ],
            ])
            ->assertOk()
            ->json('data');

        $this->assertSame(2, $batchApply['total_companies']);
        $this->assertSame(2, $batchApply['total_updated_count']);
        $this->assertSame(0, $batchApply['total_errors']);

        $this->assertSame('001122334', $empA->fresh()->social_security_id);
        $this->assertSame('005566778', $empB->fresh()->social_security_id);
    }

    public function test_superadmin_can_preview_reconciliation_with_multiple_files_for_same_tenant(): void
    {
        $tenant = Tenant::factory()->create();
        $admin = $this->makeSuperAdmin($tenant);

        $emp1 = Employee::factory()->create([
            'tenant_id' => $tenant->id,
            'first_name' => 'Adao',
            'last_name' => 'Gunza',
            'social_security_id' => null,
        ]);
        $emp2 = Employee::factory()->create([
            'tenant_id' => $tenant->id,
            'first_name' => 'Dionísio',
            'last_name' => 'Ndungula',
            'social_security_id' => null,
        ]);

        $file1 = $this->makeExcelFile([
            ['Nome', 'INSS', 'Salário Base'],
            ['Adao Gunza', '000794497', '100000'],
        ], 'parte1.xlsx');

        $file2 = $this->makeExcelFile([
            ['Nome', 'INSS', 'Salário Base'],
            ['Dionísio Ndungula', '007586009', '120000'],
        ], 'parte2.xlsx');

        $preview = $this->actingAs($admin, 'sanctum')
            ->post("/api/v1/superadmin/tenants/{$tenant->id}/employees/reconciliation/preview", [
                'files' => [$file1, $file2],
            ])
            ->assertOk()
            ->json('data');

        $this->assertSame(2, $preview['summary']['total_document_rows']);
        $this->assertSame(2, $preview['summary']['matched_total']);
        $itemsById = collect($preview['items'])->keyBy('employee_id');
        $this->assertSame('000794497', $itemsById->get($emp1->id)['after']['social_security_id']);
        $this->assertSame('007586009', $itemsById->get($emp2->id)['after']['social_security_id']);
    }
}
