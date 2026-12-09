<?php

namespace Tests\Feature;

use App\Models\Employee;
use App\Models\Setting;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Tenant\TenantManager;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\SettingSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class DashboardNationalityListingAndPayrollAttachmentTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(PermissionSeeder::class);
        $this->seed(SettingSeeder::class);
    }

    private function makeAdmin(Tenant $tenant): User
    {
        app(TenantManager::class)->set($tenant);
        $user = User::factory()->create([
            'tenant_id' => $tenant->id,
            'password' => Hash::make('password'),
            'is_active' => true,
        ]);
        $user->assignRole('admin');

        return $user;
    }

    public function test_employees_and_hr_dashboard_segment_nationals_and_foreigners(): void
    {
        $tenant = Tenant::factory()->create();
        $admin = $this->makeAdmin($tenant);

        Employee::create([
            'tenant_id' => $tenant->id,
            'employee_code' => 'EMP-N1',
            'first_name' => 'João',
            'last_name' => 'Angolano',
            'nationality' => 'Angolana',
            'status' => 'active',
        ]);

        Employee::create([
            'tenant_id' => $tenant->id,
            'employee_code' => 'EMP-F1',
            'first_name' => 'Li',
            'last_name' => 'Wei',
            'nationality' => 'Chinesa',
            'foreign_residency_type' => 'work_visa',
            'status' => 'active',
        ]);

        Employee::create([
            'tenant_id' => $tenant->id,
            'employee_code' => 'EMP-F2',
            'first_name' => 'Carlos',
            'last_name' => 'Silva',
            'nationality' => 'Portuguesa',
            'status' => 'inactive',
        ]);

        $dashboard = $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/dashboard/hr')
            ->assertOk()
            ->json('data');

        $this->assertSame(3, $dashboard['kpis']['total_employees']);
        $this->assertSame(1, $dashboard['kpis']['total_nationals']);
        $this->assertSame(2, $dashboard['kpis']['total_foreigners']);
        $this->assertSame(1, $dashboard['kpis']['active_nationals']);
        $this->assertSame(1, $dashboard['kpis']['active_foreigners']);

        $list = $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/employees')
            ->assertOk()
            ->json('data');

        $this->assertSame(1, $list['summary']['nationals']);
        $this->assertSame(2, $list['summary']['foreigners']);
        $this->assertSame(1, $list['summary']['without_contract_nationals']);
        $this->assertSame(2, $list['summary']['without_contract_foreigners']);

        $foreignOnly = $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/employees?nationality_scope=foreign')
            ->assertOk()
            ->json('data.data');

        $this->assertCount(2, $foreignOnly);
    }

    public function test_employee_can_be_hidden_from_and_restored_to_listing(): void
    {
        $tenant = Tenant::factory()->create();
        $admin = $this->makeAdmin($tenant);

        $emp1 = Employee::create([
            'tenant_id' => $tenant->id,
            'employee_code' => 'EMP-V1',
            'first_name' => 'Visível',
            'last_name' => 'Um',
            'status' => 'active',
        ]);

        $emp2 = Employee::create([
            'tenant_id' => $tenant->id,
            'employee_code' => 'EMP-H1',
            'first_name' => 'Oculto',
            'last_name' => 'Dois',
            'status' => 'active',
        ]);

        // Hide emp2
        $this->actingAs($admin, 'sanctum')
            ->patchJson("/api/v1/employees/{$emp2->id}/listing-visibility", [
                'hide_from_listing' => true,
            ])
            ->assertOk();

        $visibleList = $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/employees')
            ->assertOk()
            ->json('data');

        $this->assertCount(1, $visibleList['data']);
        $this->assertSame($emp1->id, $visibleList['data'][0]['id']);
        $this->assertSame(1, $visibleList['summary']['hidden']);

        // Hidden filter shows emp2
        $hiddenList = $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/employees?visibility=hidden')
            ->assertOk()
            ->json('data.data');

        $this->assertCount(1, $hiddenList);
        $this->assertSame($emp2->id, $hiddenList[0]['id']);

        // Restore emp2
        $this->actingAs($admin, 'sanctum')
            ->patchJson("/api/v1/employees/{$emp2->id}/listing-visibility", [
                'hide_from_listing' => false,
            ])
            ->assertOk();

        $restoredList = $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/employees')
            ->assertOk()
            ->json('data.data');

        $this->assertCount(2, $restoredList);
    }

    public function test_payroll_period_creation_requires_and_stores_attachment_when_configured(): void
    {
        $tenant = Tenant::factory()->create();
        $admin = $this->makeAdmin($tenant);

        Setting::query()->updateOrCreate(
            [
                'tenant_id' => $tenant->id,
                'group' => 'payroll',
                'key' => 'documents.require_attachments',
            ],
            [
                'value' => '1',
                'type' => 'boolean',
            ]
        );

        // Index should report require_payroll_documents = true
        $index = $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/payroll/periods')
            ->assertOk()
            ->json('data');

        $this->assertTrue((bool) ($index['require_payroll_documents'] ?? false));

        // Creating without attachment should fail with 422
        $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/payroll/periods', [
                'period_type' => 'monthly',
                'period_start' => '2026-12-01',
                'period_end' => '2026-12-31',
            ])
            ->assertStatus(422);

        // Creating with attachment should succeed and persist attachment
        $file = UploadedFile::fake()->create('folha_dezembro.pdf', 120, 'application/pdf');

        $created = $this->actingAs($admin, 'sanctum')
            ->post('/api/v1/payroll/periods', [
                'period_type' => 'monthly',
                'period_start' => '2026-12-01',
                'period_end' => '2026-12-31',
                'attachment' => $file,
            ], ['Accept' => 'application/json'])
            ->assertCreated()
            ->json('data');

        $this->assertTrue($created['has_attachment']);
        $this->assertSame('folha_dezembro.pdf', $created['attachment']['name']);
    }
}
