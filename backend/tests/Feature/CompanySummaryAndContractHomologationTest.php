<?php

namespace Tests\Feature;

use App\Models\Employee;
use App\Models\EmployeeContract;
use App\Models\Tenant;
use App\Models\User;
use App\Services\CloudinaryService;
use App\Services\Tenant\TenantManager;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Mockery;
use Tests\TestCase;

class CompanySummaryAndContractHomologationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(PermissionSeeder::class);
    }

    public function test_super_admin_tenants_endpoint_returns_employee_and_homologation_counts_and_updates_service_and_closure_date(): void
    {
        $tenant = Tenant::factory()->create([
            'work_start_date' => '2025-01-10',
        ]);
        app(TenantManager::class)->set($tenant);

        $activeEmp = Employee::factory()->create(['tenant_id' => $tenant->id, 'status' => 'active']);
        $inactiveEmp = Employee::factory()->create(['tenant_id' => $tenant->id, 'status' => 'terminated']);
        Employee::factory()->create(['tenant_id' => $tenant->id, 'status' => 'active']);

        EmployeeContract::query()->create([
            'employee_id' => $activeEmp->id,
            'tenant_id' => $tenant->id,
            'contract_type' => 'permanent',
            'base_salary' => 200000,
            'salary_frequency' => 'monthly',
            'work_hours_per_week' => 40,
            'start_date' => '2025-01-10',
            'is_active' => true,
            'is_homologated' => true,
            'homologated_at' => '2025-01-20',
        ]);

        EmployeeContract::query()->create([
            'employee_id' => $inactiveEmp->id,
            'tenant_id' => $tenant->id,
            'contract_type' => 'fixed_term',
            'base_salary' => 150000,
            'salary_frequency' => 'monthly',
            'work_hours_per_week' => 40,
            'start_date' => '2025-01-10',
            'end_date' => '2025-12-31',
            'is_active' => true,
            'is_homologated' => false,
        ]);

        $superAdmin = User::factory()->create(['tenant_id' => null]);
        $superAdmin->assignRole('super-admin');
        $this->actingAs($superAdmin, 'sanctum');

        $this->putJson("/api/v1/superadmin/tenants/{$tenant->id}", [
            'closure_date' => '2026-12-31',
            'service_type' => 'inss_monthly',
        ])->assertOk()
            ->assertJsonPath('data.closure_date', '2026-12-31')
            ->assertJsonPath('data.service_type', 'inss_monthly');

        $this->getJson('/api/v1/superadmin/tenants')
            ->assertOk()
            ->assertJsonPath('data.data.0.closure_date', '2026-12-31')
            ->assertJsonPath('data.data.0.service_type', 'inss_monthly')
            ->assertJsonPath('data.data.0.stats.active_employees', 2)
            ->assertJsonPath('data.data.0.stats.inactive_employees', 1)
            ->assertJsonPath('data.data.0.stats.employees_with_contract', 2)
            ->assertJsonPath('data.data.0.stats.employees_without_contract', 1)
            ->assertJsonPath('data.data.0.stats.homologated_contracts', 1)
            ->assertJsonPath('data.data.0.stats.non_homologated_contracts', 1);
    }

    public function test_employees_index_returns_contract_and_termination_summary(): void
    {
        $tenant = Tenant::factory()->create();
        app(TenantManager::class)->set($tenant);

        $withHomologated = Employee::factory()->create(['tenant_id' => $tenant->id, 'status' => 'active']);
        EmployeeContract::query()->create([
            'employee_id' => $withHomologated->id,
            'tenant_id' => $tenant->id,
            'contract_type' => 'permanent',
            'base_salary' => 120000,
            'salary_frequency' => 'monthly',
            'work_hours_per_week' => 40,
            'start_date' => '2025-01-01',
            'is_active' => true,
            'is_homologated' => true,
        ]);

        Employee::factory()->create(['tenant_id' => $tenant->id, 'status' => 'active']);
        Employee::factory()->create(['tenant_id' => $tenant->id, 'status' => 'terminated']);

        $admin = User::factory()->create(['tenant_id' => $tenant->id]);
        $admin->assignRole('admin');
        $this->actingAs($admin, 'sanctum');

        $this->getJson('/api/v1/employees')
            ->assertOk()
            ->assertJsonPath('data.summary.total', 3)
            ->assertJsonPath('data.summary.with_contract', 1)
            ->assertJsonPath('data.summary.without_contract', 2)
            ->assertJsonPath('data.summary.terminated', 1)
            ->assertJsonPath('data.summary.homologated_contracts', 1)
            ->assertJsonPath('data.summary.non_homologated_contracts', 0);
    }

    public function test_foreign_employee_contract_type_and_homologation_validations(): void
    {
        $tenant = Tenant::factory()->create();
        app(TenantManager::class)->set($tenant);

        $admin = User::factory()->create(['tenant_id' => $tenant->id]);
        $admin->assignRole('admin');
        $this->actingAs($admin, 'sanctum');

        $foreignWorkVisa = Employee::factory()->create([
            'tenant_id' => $tenant->id,
            'nationality' => 'Portuguesa',
            'foreign_residency_type' => 'work_visa',
            'approval_status' => 'approved',
        ]);

        // Visto de trabalho não pode ter contrato indeterminado (permanent)
        $this->postJson("/api/v1/employees/{$foreignWorkVisa->id}/contracts", [
            'contract_type' => 'permanent',
            'base_salary' => 300000,
            'salary_frequency' => 'monthly',
            'start_date' => '2026-01-01',
        ])->assertStatus(422)
            ->assertJsonValidationErrors(['contract_type']);

        // Visto de trabalho com contrato determinado (fixed_term) é aceite
        $createRes = $this->postJson("/api/v1/employees/{$foreignWorkVisa->id}/contracts", [
            'contract_type' => 'fixed_term',
            'base_salary' => 300000,
            'salary_frequency' => 'monthly',
            'start_date' => '2026-01-01',
            'end_date' => '2026-12-31',
        ])->assertCreated();

        $contractId = $createRes->json('data.id');

        // Estrangeiro não pode homologar sem comprovativo
        $this->postJson("/api/v1/contracts/{$contractId}/homologate", [
            'is_homologated' => true,
            'homologated_at' => '2026-01-10',
        ])->assertStatus(422);

        // Mock CloudinaryService para upload do comprovativo
        $cloudinaryMock = Mockery::mock(CloudinaryService::class);
        $cloudinaryMock->shouldReceive('upload')
            ->once()
            ->andReturn([
                'url' => 'https://res.cloudinary.com/demo/image/upload/homologacao.pdf',
                'bytes' => 1024,
            ]);
        $this->app->instance(CloudinaryService::class, $cloudinaryMock);

        $this->post("/api/v1/contracts/{$contractId}/homologate", [
            'is_homologated' => '1',
            'homologated_at' => '2026-01-10',
            'homologation_document' => UploadedFile::fake()->create('homologacao.pdf', 100, 'application/pdf'),
        ])->assertOk()
            ->assertJsonPath('data.is_homologated', true)
            ->assertJsonPath('data.homologation_document_path', 'https://res.cloudinary.com/demo/image/upload/homologacao.pdf');

        // Estrangeiro com Cartão de Residente pode ter contrato indeterminado (permanent)
        $foreignResident = Employee::factory()->create([
            'tenant_id' => $tenant->id,
            'nationality' => 'Brasileira',
            'foreign_residency_type' => 'resident_card',
            'approval_status' => 'approved',
        ]);

        $this->postJson("/api/v1/employees/{$foreignResident->id}/contracts", [
            'contract_type' => 'permanent',
            'base_salary' => 350000,
            'salary_frequency' => 'monthly',
            'start_date' => '2026-01-01',
        ])->assertCreated()
            ->assertJsonPath('data.contract_type', 'permanent');
    }
}

