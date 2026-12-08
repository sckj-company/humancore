<?php

namespace Tests\Feature;

use App\Models\Employee;
use App\Models\EmployeeContract;
use App\Models\PayrollInssRule;
use App\Models\PayrollIrtTable;
use App\Models\PayrollPeriod;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Tenant\TenantManager;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\SettingSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class EmployeeDuplicateBlockingTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(PermissionSeeder::class);
        $this->seed(SettingSeeder::class);
    }

    protected function createTenantAdmin(): array
    {
        $tenant = Tenant::factory()->create();
        app(TenantManager::class)->set($tenant);

        $admin = User::factory()->create([
            'tenant_id' => $tenant->id,
            'is_active' => true,
            'email_verified_at' => now(),
        ]);
        $admin->assignRole('admin');
        $this->actingAs($admin, 'sanctum');

        return [$tenant, $admin];
    }

    public function test_blocks_creating_employee_with_duplicate_full_name_document_or_nif(): void
    {
        [$tenant] = $this->createTenantAdmin();

        Employee::factory()->create([
            'tenant_id' => $tenant->id,
            'first_name' => 'João',
            'last_name' => 'Mendes',
            'id_document_number' => '001234567LA041',
            'tax_id' => '5417009911',
            'social_security_id' => 'INSS-9988',
            'email' => 'joao.mendes@empresa.ao',
        ]);

        // 1. Mesmo nome completo com variação de acento, caixa e espaços
        $this->postJson('/api/v1/employees', [
            'first_name' => 'joao',
            'last_name' => 'MENDES',
            'phone' => '+244923000001',
            'status' => 'active',
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['first_name']);

        // 2. Mesmo número de documento com traços/espaços
        $this->postJson('/api/v1/employees', [
            'first_name' => 'Maria',
            'last_name' => 'Lopes',
            'phone' => '+244923000002',
            'id_document_number' => '001234567-LA-041',
            'status' => 'active',
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['id_document_number']);

        // 3. Mesmo NIF
        $this->postJson('/api/v1/employees', [
            'first_name' => 'Carlos',
            'last_name' => 'Silva',
            'phone' => '+244923000003',
            'tax_id' => '541.700.9911',
            'status' => 'active',
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['tax_id']);

        // 4. Novo funcionário totalmente distinto é aceite
        $this->postJson('/api/v1/employees', [
            'first_name' => 'Ana',
            'last_name' => 'Ferreira',
            'phone' => '+244923000004',
            'id_document_number' => '009988776LA042',
            'tax_id' => '5417009922',
            'status' => 'active',
        ])->assertCreated();
    }

    public function test_blocks_updating_employee_into_duplicate_but_allows_saving_own_data(): void
    {
        [$tenant] = $this->createTenantAdmin();

        $emp1 = Employee::factory()->create([
            'tenant_id' => $tenant->id,
            'first_name' => 'Pedro',
            'last_name' => 'Gomes',
            'id_document_number' => 'DOC-111',
            'tax_id' => 'NIF-111',
        ]);

        $emp2 = Employee::factory()->create([
            'tenant_id' => $tenant->id,
            'first_name' => 'Sofia',
            'last_name' => 'Alves',
            'id_document_number' => 'DOC-222',
            'tax_id' => 'NIF-222',
        ]);

        // Atualizar emp2 com o NIF do emp1 deve falhar
        $this->putJson("/api/v1/employees/{$emp2->id}", [
            'tax_id' => 'NIF-111',
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['tax_id']);

        // Atualizar emp2 mantendo seus próprios dados deve funcionar
        $this->putJson("/api/v1/employees/{$emp2->id}", [
            'phone' => '+244923111222',
        ])->assertOk();
    }

    public function test_allows_same_employee_data_in_different_tenants(): void
    {
        [$tenantA] = $this->createTenantAdmin();

        Employee::factory()->create([
            'tenant_id' => $tenantA->id,
            'first_name' => 'Helena',
            'last_name' => 'Costa',
            'id_document_number' => '00555444LA01',
            'tax_id' => '5000111222',
        ]);

        [$tenantB] = $this->createTenantAdmin();

        $this->withHeaders(['X-Tenant-ID' => (string) $tenantB->id])
            ->postJson('/api/v1/employees', [
                'first_name' => 'Helena',
                'last_name' => 'Costa',
                'phone' => '+244923555666',
                'id_document_number' => '00555444LA01',
                'tax_id' => '5000111222',
                'status' => 'active',
            ])->assertCreated();
    }

    public function test_payroll_processable_employees_flags_duplicates_and_process_blocks_when_duplicates_exist(): void
    {
        [$tenant] = $this->createTenantAdmin();

        $emp1 = Employee::factory()->create([
            'tenant_id' => $tenant->id,
            'first_name' => 'Mateus',
            'last_name' => 'Rocha',
            'id_document_number' => 'BI-7777',
            'tax_id' => 'NIF-7777',
            'status' => 'active',
            'approval_status' => 'approved',
        ]);

        $emp2 = Employee::factory()->create([
            'tenant_id' => $tenant->id,
            'first_name' => 'Mateus',
            'last_name' => 'Rocha',
            'id_document_number' => 'BI-7777',
            'tax_id' => 'NIF-7777',
            'status' => 'active',
            'approval_status' => 'approved',
        ]);

        foreach ([$emp1, $emp2] as $emp) {
            EmployeeContract::query()->create([
                'tenant_id' => $tenant->id,
                'employee_id' => $emp->id,
                'contract_type' => 'permanent',
                'base_salary' => 150000,
                'salary_frequency' => 'monthly',
                'work_hours_per_week' => 40,
                'start_date' => '2026-01-01',
                'is_active' => true,
            ]);
        }

        PayrollInssRule::query()->create([
            'tenant_id' => $tenant->id,
            'name' => 'INSS 2026',
            'country_code' => 'AO',
            'regime' => 'standard',
            'employee_rate' => 3,
            'employer_rate' => 8,
            'effective_from' => '2026-01-01',
            'is_active' => true,
        ]);

        PayrollIrtTable::query()->create([
            'tenant_id' => $tenant->id,
            'name' => 'IRT 2026',
            'country_code' => 'AO',
            'regime' => 'standard',
            'effective_from' => '2026-01-01',
            'is_active' => true,
            'brackets' => [
                ['min' => 0, 'max' => 100000, 'rate' => 0, 'fixed' => 0],
                ['min' => 100000.01, 'max' => null, 'rate' => 10, 'fixed' => 0],
            ],
        ]);

        $period = PayrollPeriod::query()->create([
            'tenant_id' => $tenant->id,
            'name' => 'Dezembro 2026',
            'period_type' => 'monthly',
            'period_start' => '2026-12-01',
            'period_end' => '2026-12-31',
            'status' => 'open',
        ]);

        // Endpoint processable-employees sinaliza os duplicados
        $listResp = $this->getJson("/api/v1/payroll/periods/{$period->id}/processable-employees")
            ->assertOk();

        $items = collect($listResp->json('data'));
        $this->assertTrue((bool) $items->firstWhere('id', $emp1->id)['is_duplicate']);
        $this->assertTrue((bool) $items->firstWhere('id', $emp2->id)['is_duplicate']);

        // Tentar processar com os dois duplicados deve ser bloqueado (422)
        $processResp = $this->postJson("/api/v1/payroll/periods/{$period->id}/process", [
            'employee_ids' => [$emp1->id, $emp2->id],
        ])->assertUnprocessable();

        $this->assertStringContainsString('duplicados', mb_strtolower((string) $processResp->json('message')));
        $this->assertNotEmpty($processResp->json('errors.duplicates'));
        $this->assertSame(0, $period->records()->count());

        // Se selecionar apenas um (resolvendo/excluindo o duplicado), permite processar
        $this->postJson("/api/v1/payroll/periods/{$period->id}/process", [
            'employee_ids' => [$emp1->id],
        ])->assertOk();

        $this->assertSame(1, $period->records()->count());
    }
}
