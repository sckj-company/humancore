<?php

namespace Tests\Feature;

use App\Models\Department;
use App\Models\Employee;
use App\Models\EmployeeContract;
use App\Models\PermissionGroup;
use App\Models\Position;
use App\Models\Tenant;
use App\Models\User;
use App\Models\UserTenantAccess;
use App\Services\CloudinaryService;
use App\Services\Tenant\TenantManager;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Tests\TestCase;

class ContractTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PermissionSeeder::class);
    }

    public function test_admin_can_renew_and_edit_contract_without_losing_history(): void
    {
        $tenant = Tenant::factory()->create();
        app(TenantManager::class)->set($tenant);

        $employee = Employee::factory()->create([
            'tenant_id' => $tenant->id,
            'status' => 'inactive',
            'termination_at' => now()->toDateString(),
        ]);
        $oldContract = EmployeeContract::factory()->create([
            'tenant_id' => $tenant->id,
            'employee_id' => $employee->id,
            'is_active' => false,
            'end_date' => now()->subDay()->toDateString(),
        ]);
        $admin = User::factory()->create([
            'tenant_id' => $tenant->id,
            'email_verified_at' => now(),
            'is_active' => true,
        ]);
        $admin->assignRole('admin');

        $this->mock(CloudinaryService::class)
            ->shouldReceive('upload')
            ->once()
            ->andReturn([
                'url' => 'https://res.cloudinary.com/test/raw/upload/contract.pdf',
                'bytes' => 1200,
            ]);
        $this->actingAs($admin, 'sanctum');
        $created = $this->post("/api/v1/employees/{$employee->id}/contracts", [
            'contract_type' => 'fixed_term',
            'base_salary' => 250000,
            'salary_frequency' => 'monthly',
            'work_hours_per_week' => 40,
            'start_date' => now()->toDateString(),
            'end_date' => now()->addYear()->toDateString(),
            'signed_at' => now()->toDateString(),
            'notes' => 'Contrato renovado',
            'document' => UploadedFile::fake()->create('contract.pdf', 2, 'application/pdf'),
        ], ['Accept' => 'application/json'])
            ->assertCreated()
            ->assertJsonPath('data.is_active', true)
            ->assertJsonPath('data.contract_type', 'fixed_term');

        $this->assertDatabaseHas('employee_documents', [
            'employee_id' => $employee->id,
            'document_type' => 'contract',
            'file_path' => 'https://res.cloudinary.com/test/raw/upload/contract.pdf',
        ]);

        $newContractId = $created->json('data.id');
        $this->assertDatabaseHas('employee_contracts', [
            'id' => $oldContract->id,
            'is_active' => false,
        ]);
        $this->assertDatabaseHas('employees', [
            'id' => $employee->id,
            'status' => 'active',
            'termination_at' => null,
        ]);

        $this->putJson("/api/v1/contracts/{$newContractId}", [
            'contract_type' => 'fixed_term',
            'base_salary' => 275000,
            'salary_frequency' => 'monthly',
            'work_hours_per_week' => 36,
            'start_date' => now()->toDateString(),
            'end_date' => now()->addYear()->toDateString(),
            'signed_at' => now()->toDateString(),
            'notes' => 'Dados atualizados',
            'update_reason' => 'Revisão salarial e carga horária',
        ])
            ->assertOk()
            ->assertJsonPath('data.base_salary', 275000)
            ->assertJsonPath('data.notes', 'Dados atualizados');

        $this->assertSame(2, EmployeeContract::where('employee_id', $employee->id)->count());
    }

    public function test_editing_expired_inactive_contract_with_valid_end_date_reactivates_and_syncs_employee(): void
    {
        $tenant = Tenant::factory()->create();
        app(TenantManager::class)->set($tenant);

        $oldDept = Department::create([
            'tenant_id' => $tenant->id,
            'name' => 'Operações',
            'code' => 'OPS',
            'status' => 'active',
        ]);
        $newDept = Department::create([
            'tenant_id' => $tenant->id,
            'name' => 'Tecnologia',
            'code' => 'TEC',
            'status' => 'active',
        ]);
        $oldPos = Position::create([
            'tenant_id' => $tenant->id,
            'department_id' => $oldDept->id,
            'title' => 'Assistente',
            'is_management' => false,
        ]);
        $newPos = Position::create([
            'tenant_id' => $tenant->id,
            'department_id' => $newDept->id,
            'title' => 'Engenheiro',
            'is_management' => false,
        ]);

        $employee = Employee::factory()->create([
            'tenant_id' => $tenant->id,
            'department_id' => $oldDept->id,
            'position_id' => $oldPos->id,
            'status' => 'active',
        ]);

        $contract = EmployeeContract::factory()->create([
            'tenant_id' => $tenant->id,
            'employee_id' => $employee->id,
            'department_id' => $oldDept->id,
            'position_id' => $oldPos->id,
            'base_salary' => 180000,
            'is_active' => false,
            'start_date' => now()->subMonths(6)->toDateString(),
            'end_date' => now()->subDay()->toDateString(),
        ]);

        $admin = User::factory()->create([
            'tenant_id' => $tenant->id,
            'email_verified_at' => now(),
            'is_active' => true,
        ]);
        $admin->assignRole('admin');

        $this->actingAs($admin, 'sanctum');

        $this->putJson("/api/v1/contracts/{$contract->id}", [
            'contract_type' => 'permanent',
            'position_id' => $newPos->id,
            'department_id' => $newDept->id,
            'base_salary' => 240000,
            'salary_frequency' => 'monthly',
            'start_date' => now()->subMonths(6)->toDateString(),
            'end_date' => null,
            'notes' => 'Renovado por edição',
            'update_reason' => 'Promoção e passagem para efetivo',
        ])
            ->assertOk()
            ->assertJsonPath('data.is_active', true)
            ->assertJsonPath('data.base_salary', 240000)
            ->assertJsonPath('data.position_id', $newPos->id)
            ->assertJsonPath('data.department_id', $newDept->id);

        $this->assertDatabaseHas('employee_contracts', [
            'id' => $contract->id,
            'is_active' => true,
            'position_id' => $newPos->id,
            'department_id' => $newDept->id,
        ]);

        $this->assertDatabaseHas('employees', [
            'id' => $employee->id,
            'position_id' => $newPos->id,
            'department_id' => $newDept->id,
        ]);
    }

    public function test_editing_contract_without_salary_field_permission_succeeds_when_salary_omitted_and_blocks_salary_change(): void
    {
        $tenant = Tenant::factory()->create();
        app(TenantManager::class)->set($tenant);

        $employee = Employee::factory()->create([
            'tenant_id' => $tenant->id,
            'status' => 'active',
        ]);
        $contract = EmployeeContract::factory()->create([
            'tenant_id' => $tenant->id,
            'employee_id' => $employee->id,
            'base_salary' => 300000,
            'is_active' => true,
            'start_date' => now()->subMonths(2)->toDateString(),
        ]);

        $group = PermissionGroup::create([
            'name' => 'Edição Contrato Sem Salário',
            'permissions' => [
                'view_any_employee',
                'view_employee',
                'view_any_contract',
                'view_contract',
                'update_contract',
                'field.contract.dates_notes.view',
                'field.contract.dates_notes.edit',
            ],
            'is_active' => true,
        ]);

        $user = User::factory()->create([
            'tenant_id' => $tenant->id,
            'email_verified_at' => now(),
            'is_active' => true,
        ]);
        $user->assignRole('hr-manager');

        UserTenantAccess::create([
            'user_id' => $user->id,
            'tenant_id' => $tenant->id,
            'permission_group_id' => $group->id,
            'role_name' => 'hr-manager',
            'permissions' => [],
            'is_active' => true,
        ]);

        $this->actingAs($user, 'sanctum');

        $newEndDate = now()->addMonths(6)->toDateString();
        $this->putJson("/api/v1/contracts/{$contract->id}", [
            'contract_type' => $contract->contract_type,
            'end_date' => $newEndDate,
            'notes' => 'Observação atualizada',
            'update_reason' => 'Prorrogação do prazo contratual',
        ])
            ->assertOk()
            ->assertJsonPath('data.notes', 'Observação atualizada');

        $this->assertEquals(300000, (float) $contract->fresh()->base_salary);
        $this->assertSame($newEndDate, $contract->fresh()->end_date?->toDateString());

        $this->putJson("/api/v1/contracts/{$contract->id}", [
            'base_salary' => 999999,
            'update_reason' => 'Tentativa sem permissão',
        ])->assertForbidden();
    }

    public function test_contract_template_and_contract_pdf_generation(): void
    {
        $tenant = Tenant::factory()->create([
            'name' => 'Empresa Modelo Angola Lda',
            'tax_id' => '5000123456',
            'inss_number' => 'INSS-998877',
            'address' => 'Rua da Missão, 100',
            'city' => 'Luanda',
            'province' => 'Luanda',
        ]);
        app(TenantManager::class)->set($tenant);

        $user = User::factory()->create([
            'tenant_id' => $tenant->id,
            'email_verified_at' => now(),
            'is_active' => true,
        ]);
        $user->assignRole('hr-manager');

        $employee = Employee::factory()->create([
            'tenant_id' => $tenant->id,
            'status' => 'active',
        ]);

        $contract = EmployeeContract::create([
            'tenant_id' => $tenant->id,
            'employee_id' => $employee->id,
            'contract_type' => 'fixed_term',
            'base_salary' => 450000,
            'work_hours_per_week' => 40,
            'is_active' => true,
            'start_date' => '2026-01-01',
            'end_date' => '2026-12-31',
        ]);

        $this->actingAs($user, 'sanctum');

        $resFixed = $this->get('/api/v1/contracts/template.pdf?type=fixed_term');
        $resFixed->assertOk();
        $this->assertStringContainsString('application/pdf', (string) $resFixed->headers->get('content-type'));

        $resPerm = $this->get('/api/v1/contracts/template.pdf?type=permanent');
        $resPerm->assertOk();
        $this->assertStringContainsString('application/pdf', (string) $resPerm->headers->get('content-type'));

        $resContract = $this->get("/api/v1/contracts/{$contract->id}/contract.pdf");
        $resContract->assertOk();
        $this->assertStringContainsString('application/pdf', (string) $resContract->headers->get('content-type'));
    }

    public function test_contract_update_requires_reason_tracks_history_restores_version_and_updates_pdf(): void
    {
        $tenant = Tenant::factory()->create(['name' => 'Empresa Versões Lda']);
        app(TenantManager::class)->set($tenant);

        $deptA = Department::create([
            'tenant_id' => $tenant->id,
            'name' => 'Financeiro',
            'code' => 'FIN',
            'status' => 'active',
        ]);
        $deptB = Department::create([
            'tenant_id' => $tenant->id,
            'name' => 'Operações',
            'code' => 'OPS',
            'status' => 'active',
        ]);
        $posA = Position::create([
            'tenant_id' => $tenant->id,
            'department_id' => $deptA->id,
            'title' => 'Analista Júnior',
            'is_management' => false,
        ]);
        $posB = Position::create([
            'tenant_id' => $tenant->id,
            'department_id' => $deptB->id,
            'title' => 'Analista Sénior',
            'is_management' => false,
        ]);

        $employee = Employee::factory()->create([
            'tenant_id' => $tenant->id,
            'department_id' => $deptA->id,
            'position_id' => $posA->id,
            'status' => 'active',
        ]);

        $contract = EmployeeContract::create([
            'tenant_id' => $tenant->id,
            'employee_id' => $employee->id,
            'department_id' => $deptA->id,
            'position_id' => $posA->id,
            'contract_type' => 'fixed_term',
            'base_salary' => 200000,
            'salary_frequency' => 'monthly',
            'work_hours_per_week' => 40,
            'start_date' => '2026-01-01',
            'end_date' => '2026-12-31',
            'notes' => 'Condições iniciais',
            'is_active' => true,
        ]);

        $admin = User::factory()->create([
            'tenant_id' => $tenant->id,
            'email_verified_at' => now(),
            'is_active' => true,
        ]);
        $admin->assignRole('admin');
        $this->actingAs($admin, 'sanctum');

        // 1. Atualização sem motivo deve falhar com 422
        $this->putJson("/api/v1/contracts/{$contract->id}", [
            'contract_type' => 'permanent',
            'base_salary' => 350000,
            'salary_frequency' => 'monthly',
            'start_date' => '2026-01-01',
        ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['update_reason']);

        // 2. Atualização com motivo deve guardar v2 e refletir no contrato, funcionário e PDF
        $this->putJson("/api/v1/contracts/{$contract->id}", [
            'contract_type' => 'permanent',
            'position_id' => $posB->id,
            'department_id' => $deptB->id,
            'base_salary' => 350000,
            'annual_bonus_target' => 120000,
            'salary_frequency' => 'monthly',
            'work_hours_per_week' => 38,
            'start_date' => '2026-01-01',
            'end_date' => null,
            'notes' => 'Promoção para sénior com bónus anual',
            'update_reason' => 'Promoção anual e passagem a efetivo',
        ])
            ->assertOk()
            ->assertJsonPath('data.current_version', 2)
            ->assertJsonPath('data.base_salary', 350000)
            ->assertJsonPath('data.latest_update_reason', 'Promoção anual e passagem a efetivo');

        $this->assertDatabaseHas('employees', [
            'id' => $employee->id,
            'position_id' => $posB->id,
            'department_id' => $deptB->id,
        ]);

        // Verificar que o template do PDF usa a última versão (v2) e os novos dados
        $freshContract = $contract->fresh(['employee.department', 'employee.position', 'position', 'department', 'tenant', 'latestVersion.changedBy']);
        $htmlV2 = view('pdf.contract-template', [
            'tenant' => $freshContract->tenant,
            'contractType' => 'permanent',
            'contract' => $freshContract,
            'employee' => $freshContract->employee,
            'latestVersion' => $freshContract->latestVersion,
        ])->render();
        $this->assertStringContainsString('v2', $htmlV2);
        $this->assertStringContainsString('350.000,00', $htmlV2);
        $this->assertStringContainsString('Analista Sénior', $htmlV2);
        $this->assertStringContainsString('Promoção anual e passagem a efetivo', $htmlV2);
        $this->assertStringContainsString('Promoção para sénior com bónus anual', $htmlV2);

        $this->get("/api/v1/contracts/{$contract->id}/contract.pdf")->assertOk();

        // 3. Consultar histórico de versões (v2 e v1)
        $versionsRes = $this->getJson("/api/v1/contracts/{$contract->id}/versions")
            ->assertOk()
            ->assertJsonPath('data.current_version', 2);

        $versions = $versionsRes->json('data.versions');
        $this->assertCount(2, $versions);
        $this->assertSame(2, $versions[0]['version_number']);
        $this->assertSame('updated', $versions[0]['action']);
        $this->assertSame('Promoção anual e passagem a efetivo', $versions[0]['reason']);
        $this->assertSame(1, $versions[1]['version_number']);
        $this->assertSame('created', $versions[1]['action']);

        $v1Id = $versions[1]['id'];

        // 4. Restaurar v1 -> cria v3 ('restored'), reverte dados do contrato e do funcionário e reflete no PDF
        $this->postJson("/api/v1/contracts/{$contract->id}/versions/{$v1Id}/restore", [
            'reason' => 'Correção administrativa da promoção',
        ])
            ->assertOk()
            ->assertJsonPath('data.current_version', 3)
            ->assertJsonPath('data.contract_type', 'fixed_term')
            ->assertJsonPath('data.base_salary', 200000)
            ->assertJsonPath('data.position_id', $posA->id)
            ->assertJsonPath('data.department_id', $deptA->id);

        $this->assertDatabaseHas('employees', [
            'id' => $employee->id,
            'position_id' => $posA->id,
            'department_id' => $deptA->id,
        ]);

        $restoredContract = $contract->fresh(['employee.department', 'employee.position', 'position', 'department', 'tenant', 'latestVersion.changedBy']);
        $htmlV3 = view('pdf.contract-template', [
            'tenant' => $restoredContract->tenant,
            'contractType' => 'fixed_term',
            'contract' => $restoredContract,
            'employee' => $restoredContract->employee,
            'latestVersion' => $restoredContract->latestVersion,
        ])->render();
        $this->assertStringContainsString('v3', $htmlV3);
        $this->assertStringContainsString('200.000,00', $htmlV3);
        $this->assertStringContainsString('Analista Júnior', $htmlV3);
        $this->assertStringContainsString('Correção administrativa da promoção', $htmlV3);
    }
}
