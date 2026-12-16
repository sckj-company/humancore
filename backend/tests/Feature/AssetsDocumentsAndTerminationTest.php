<?php

namespace Tests\Feature;

use App\Models\Deduction;
use App\Models\Employee;
use App\Models\EmployeeAsset;
use App\Models\EmployeeContract;
use App\Models\Tenant;
use App\Models\User;
use App\Services\CloudinaryService;
use App\Services\Tenant\TenantManager;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\SettingSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Mockery;
use Tests\TestCase;

class AssetsDocumentsAndTerminationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(PermissionSeeder::class);
        $this->seed(SettingSeeder::class);
    }

    private function mockCloudinary(): void
    {
        $mock = Mockery::mock(CloudinaryService::class);
        $mock->shouldReceive('upload')
            ->andReturnUsing(function ($file, string $folder, string $resourceType = 'auto') {
                $name = $file instanceof UploadedFile ? $file->getClientOriginalName() : basename((string) $file);

                return [
                    'url' => "https://res.cloudinary.com/demo/{$resourceType}/upload/v123/{$folder}/{$name}",
                    'public_id' => "{$folder}/{$name}",
                    'resource_type' => $resourceType,
                    'bytes' => 1024,
                    'format' => pathinfo($name, PATHINFO_EXTENSION) ?: 'png',
                ];
            });
        $mock->shouldReceive('delete')->andReturn(true);
        $this->app->instance(CloudinaryService::class, $mock);
    }

    private function setupTenantContext(): array
    {
        $tenant = Tenant::factory()->create();
        app(TenantManager::class)->set($tenant);

        $user = User::factory()->create([
            'tenant_id' => $tenant->id,
            'password' => Hash::make('password'),
            'is_active' => true,
        ]);
        $user->assignRole('admin');

        $employee = Employee::factory()->create([
            'tenant_id' => $tenant->id,
            'status' => 'active',
            'approval_status' => 'approved',
        ]);

        $contract = EmployeeContract::factory()->create([
            'tenant_id' => $tenant->id,
            'employee_id' => $employee->id,
            'base_salary' => 250000,
            'is_active' => true,
            'start_date' => now()->subYear()->toDateString(),
            'end_date' => null,
        ]);

        return [$tenant, $user, $employee, $contract];
    }

    public function test_asset_catalog_image_upload_and_assignment_from_catalog(): void
    {
        $this->mockCloudinary();
        [, $user, $employee] = $this->setupTenantContext();

        $img1 = UploadedFile::fake()->image('laptop-front.png');
        $img2 = UploadedFile::fake()->image('laptop-side.jpg');

        $res = $this->actingAs($user, 'sanctum')
            ->post('/api/v1/asset-catalog', [
                'name' => 'MacBook Pro 14',
                'category' => 'computer',
                'asset_code' => 'IT-001',
                'brand_model' => 'Apple M3',
                'default_condition' => 'new',
                'estimated_value' => 850000,
                'images' => [$img1, $img2],
            ], ['Accept' => 'application/json'])
            ->assertCreated()
            ->assertJsonPath('data.name', 'MacBook Pro 14')
            ->assertJsonCount(2, 'data.images');

        $catalogId = $res->json('data.id');
        $imageUrl = $res->json('data.image_url');
        $this->assertStringStartsWith('https://res.cloudinary.com/', $imageUrl);

        // Assign to employee using only asset_catalog_item_id
        $this->actingAs($user, 'sanctum')
            ->postJson("/api/v1/employees/{$employee->id}/assets", [
                'items' => [
                    ['asset_catalog_item_id' => $catalogId],
                ],
            ])
            ->assertCreated()
            ->assertJsonPath('data.items.0.name', 'MacBook Pro 14')
            ->assertJsonPath('data.items.0.asset_catalog_item_id', $catalogId)
            ->assertJsonPath('data.items.0.image_url', $imageUrl);
    }

    public function test_documents_store_only_cloudinary_url_and_employees_listing_exposes_main_documents(): void
    {
        $this->mockCloudinary();
        [, $user, $employee] = $this->setupTenantContext();

        $docs = [
            ['document_type' => 'id_card', 'name' => 'Bilhete de Identidade', 'file' => UploadedFile::fake()->create('bi.pdf', 100, 'application/pdf')],
            ['document_type' => 'criminal_record', 'name' => 'Registo Criminal', 'file' => UploadedFile::fake()->create('criminal.pdf', 100, 'application/pdf')],
            ['document_type' => 'residence_proof', 'name' => 'Atestado de Residência', 'file' => UploadedFile::fake()->create('residencia.pdf', 100, 'application/pdf')],
        ];

        foreach ($docs as $doc) {
            $resp = $this->actingAs($user, 'sanctum')
                ->post('/api/v1/documents', [
                    'employee_id' => $employee->id,
                    'document_type' => $doc['document_type'],
                    'name' => $doc['name'],
                    'file' => $doc['file'],
                ], ['Accept' => 'application/json'])
                ->assertCreated();

            $this->assertStringStartsWith('https://res.cloudinary.com/', $resp->json('data.file_path'));
        }

        $this->actingAs($user, 'sanctum')
            ->getJson('/api/v1/employees')
            ->assertOk()
            ->assertJsonPath('data.data.0.main_documents.id_card.document_type', 'id_card')
            ->assertJsonPath('data.data.0.main_documents.criminal_record.document_type', 'criminal_record')
            ->assertJsonPath('data.data.0.main_documents.residence_proof.document_type', 'residence_proof');
    }

    public function test_contract_termination_updates_assets_runs_automations_and_uploads_signed_closure_doc(): void
    {
        $this->mockCloudinary();
        [$tenant, $user, $employee, $contract] = $this->setupTenantContext();

        $returnedAsset = EmployeeAsset::create([
            'tenant_id' => $tenant->id,
            'employee_id' => $employee->id,
            'name' => 'Portátil Dell',
            'category' => 'computer',
            'asset_code' => 'PC-10',
            'condition' => 'good',
            'status' => 'assigned',
            'estimated_value' => 300000,
            'deduct_on_termination' => true,
        ]);

        $damagedAsset = EmployeeAsset::create([
            'tenant_id' => $tenant->id,
            'employee_id' => $employee->id,
            'name' => 'Telemóvel Corporativo',
            'category' => 'phone',
            'asset_code' => 'TEL-22',
            'condition' => 'good',
            'status' => 'assigned',
            'estimated_value' => 80000,
            'chargeable_amount' => 50000,
            'deduct_on_termination' => true,
        ]);

        $deduction = Deduction::create([
            'tenant_id' => $tenant->id,
            'employee_id' => $employee->id,
            'name' => 'Adiantamento Teste',
            'deduction_type' => 'advance',
            'amount_type' => 'fixed',
            'amount' => 25000,
            'total_amount' => 25000,
            'paid_amount' => 0,
            'status' => 'active',
        ]);

        // Preview with asset_updates
        $this->actingAs($user, 'sanctum')
            ->postJson("/api/v1/contracts/{$contract->id}/termination-preview", [
                'termination_type' => 'mutual_agreement',
                'termination_date' => now()->toDateString(),
                'asset_updates' => [
                    ['id' => $returnedAsset->id, 'status' => 'returned', 'condition' => 'good', 'return_notes' => 'Entregue ao TI'],
                    ['id' => $damagedAsset->id, 'status' => 'damaged_pending', 'condition' => 'damaged', 'return_notes' => 'Ecrã partido'],
                ],
            ])
            ->assertOk()
            ->assertJsonCount(2, 'data.assigned_assets')
            ->assertJsonPath('data.assigned_assets.0.status', 'returned')
            ->assertJsonPath('data.assigned_assets.1.status', 'damaged_pending');

        // Execute termination
        $this->actingAs($user, 'sanctum')
            ->postJson("/api/v1/contracts/{$contract->id}/terminate", [
                'termination_type' => 'mutual_agreement',
                'termination_date' => now()->toDateString(),
                'termination_reason' => 'Acordo mútuo de saída',
                'asset_updates' => [
                    ['id' => $returnedAsset->id, 'status' => 'returned', 'condition' => 'good', 'return_notes' => 'Entregue ao TI'],
                    ['id' => $damagedAsset->id, 'status' => 'damaged_pending', 'condition' => 'damaged', 'return_notes' => 'Ecrã partido'],
                ],
            ])
            ->assertOk()
            ->assertJsonPath('data.contract.is_active', false)
            ->assertJsonCount(2, 'data.settlement.assigned_assets');

        // Verify automations ran: employee terminated, deduction completed, returnedAsset returned, damagedAsset settled
        $this->assertEquals('terminated', $employee->fresh()->status);
        $this->assertEquals('completed', $deduction->fresh()->status);
        $this->assertEquals('returned', $returnedAsset->fresh()->status);
        $this->assertEquals('damaged_pending', $damagedAsset->fresh()->status);
        $this->assertTrue((bool) $damagedAsset->fresh()->is_settled);

        // Download termination PDF (includes assigned assets section)
        $this->actingAs($user, 'sanctum')
            ->get("/api/v1/contracts/{$contract->id}/termination.pdf")
            ->assertOk();

        // Upload signed closure document to Cloudinary
        $signedPdf = UploadedFile::fake()->create('fecho-assinado.pdf', 120, 'application/pdf');
        $uploadRes = $this->actingAs($user, 'sanctum')
            ->post("/api/v1/contracts/{$contract->id}/termination-document", [
                'file' => $signedPdf,
            ], ['Accept' => 'application/json'])
            ->assertOk();

        $this->assertStringStartsWith('https://res.cloudinary.com/', $uploadRes->json('data.termination_document_url'));
    }
}
