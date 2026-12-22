<?php

namespace Tests\Feature;

use App\Models\AssetCatalogItem;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Tenant\TenantManager;
use App\Services\VehicleTitleOcrService;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class InternalRegulationAndVehicleTitleTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PermissionSeeder::class);
    }

    public function test_company_can_upload_download_and_delete_internal_regulation(): void
    {
        Storage::fake('local');

        $tenant = Tenant::factory()->create();
        app(TenantManager::class)->set($tenant);

        $admin = User::factory()->create([
            'tenant_id' => $tenant->id,
            'email_verified_at' => now(),
            'is_active' => true,
        ]);
        $admin->assignRole('admin');
        $this->actingAs($admin, 'sanctum');

        $this->getJson('/api/v1/company/internal-regulation')
            ->assertOk()
            ->assertJsonPath('data.exists', false);

        $upload = $this->post('/api/v1/company/internal-regulation', [
            'file' => UploadedFile::fake()->create('regulamento-2026.pdf', 120, 'application/pdf'),
        ], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJsonPath('data.exists', true)
            ->assertJsonPath('data.name', 'regulamento-2026.pdf');

        $this->assertNotNull($tenant->fresh()->internal_regulation_path);

        $this->get('/api/v1/company/internal-regulation/download?inline=0')
            ->assertOk();

        $this->deleteJson('/api/v1/company/internal-regulation')
            ->assertOk()
            ->assertJsonPath('data.exists', false);

        $this->assertNull($tenant->fresh()->internal_regulation_path);
    }

    public function test_vehicle_catalog_item_stores_title_document_details_and_supports_ocr(): void
    {
        Storage::fake('local');

        $tenant = Tenant::factory()->create();
        app(TenantManager::class)->set($tenant);

        $admin = User::factory()->create([
            'tenant_id' => $tenant->id,
            'email_verified_at' => now(),
            'is_active' => true,
        ]);
        $admin->assignRole('admin');
        $this->actingAs($admin, 'sanctum');

        config()->set('services.groq.key', 'test-groq-key');
        $this->mock(VehicleTitleOcrService::class)
            ->shouldReceive('extract')
            ->once()
            ->andReturn([
                'vehicle_details' => [
                    'license_plate' => 'LD-99-88-AA',
                    'brand' => 'Toyota',
                    'model' => 'Hilux 2.4',
                    'year' => '2024',
                    'color' => 'Branco',
                    'chassis_number' => 'JTMHU09J123456789',
                    'fuel_type' => 'Gasóleo',
                ],
                'name' => 'Toyota Hilux 2.4 (LD-99-88-AA)',
                'brand_model' => 'Toyota Hilux 2.4',
                'asset_code' => 'LD-99-88-AA',
                'serial_number' => 'JTMHU09J123456789',
            ]);

        $this->post('/api/v1/asset-catalog/ocr-vehicle-title', [
            'file' => UploadedFile::fake()->create('titulo.pdf', 80, 'application/pdf'),
        ], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJsonPath('data.asset_code', 'LD-99-88-AA')
            ->assertJsonPath('data.vehicle_details.brand', 'Toyota');

        $createRes = $this->post('/api/v1/asset-catalog', [
            'name' => 'Toyota Hilux 2.4 (LD-99-88-AA)',
            'category' => 'vehicle',
            'asset_code' => 'LD-99-88-AA',
            'serial_number' => 'JTMHU09J123456789',
            'brand_model' => 'Toyota Hilux 2.4',
            'default_condition' => 'new',
            'estimated_value' => 25000000,
            'vehicle_details' => json_encode([
                'license_plate' => 'LD-99-88-AA',
                'brand' => 'Toyota',
                'model' => 'Hilux 2.4',
                'year' => '2024',
                'color' => 'Branco',
                'chassis_number' => 'JTMHU09J123456789',
                'fuel_type' => 'Gasóleo',
                'insurance_company' => 'ENSA',
            ]),
            'title_document' => UploadedFile::fake()->create('titulo-hilux.pdf', 100, 'application/pdf'),
        ], ['Accept' => 'application/json'])
            ->assertCreated()
            ->assertJsonPath('data.has_title_document', true)
            ->assertJsonPath('data.title_document_name', 'titulo-hilux.pdf')
            ->assertJsonPath('data.vehicle_details.license_plate', 'LD-99-88-AA')
            ->assertJsonPath('data.vehicle_details.insurance_company', 'ENSA');

        $itemId = $createRes->json('data.id');
        $this->assertNotNull(AssetCatalogItem::query()->findOrFail($itemId)->title_document_path);

        $this->get("/api/v1/asset-catalog/{$itemId}/title-document?inline=0")
            ->assertOk();
    }

    public function test_vehicle_regulation_pdf_renders_complete_bilingual_content_with_company_and_vehicle_data(): void
    {
        $tenant = Tenant::factory()->create([
            'name' => 'Kwanza Motors Angola, Lda.',
        ]);
        app(TenantManager::class)->set($tenant);

        $admin = User::factory()->create([
            'tenant_id' => $tenant->id,
            'email_verified_at' => now(),
            'is_active' => true,
        ]);
        $admin->assignRole('admin');
        $this->actingAs($admin, 'sanctum');

        $vehicle = AssetCatalogItem::query()->create([
            'tenant_id' => $tenant->id,
            'name' => 'Toyota Corolla',
            'category' => 'vehicle',
            'asset_code' => 'LD-45-67-BC',
            'brand_model' => 'Toyota Corolla',
            'default_condition' => 'good',
            'estimated_value' => 15000000,
            'vehicle_details' => [
                'license_plate' => 'LD-45-67-BC',
                'brand' => 'Toyota',
                'model' => 'Corolla',
                'insurance_expiry' => '2027-06-30',
            ],
            'is_active' => true,
        ]);

        // Verify Blade HTML includes intact chapters, articles, company name, and vehicle data
        $html = view('pdf.vehicle-regulation', [
            'tenant' => $tenant,
            'companyName' => $tenant->name,
            'licensePlate' => 'LD-45-67-BC',
            'vehicleModel' => 'Toyota Corolla',
            'departmentName' => 'Operações',
            'driverName' => 'João Silva',
            'driverLicense' => 'ANG-123456',
            'insuranceExpiry' => '30/06/2027',
            'publicationDate' => '2026-12-19',
            'fuelStandard' => '8',
            'compensationRate' => '30%',
        ])->render();

        $this->assertStringContainsString('外勤公务专用小轿车管理规章制度', $html);
        $this->assertStringContainsString('Regulamento de Gestão do Veículo Ligeiro ao Serviço Externo', $html);
        $this->assertStringContainsString('Kwanza Motors Angola, Lda.', $html);
        $this->assertStringContainsString('Capítulo I — Disposições Gerais', $html);
        $this->assertStringContainsString('Capítulo X — Disposições Finais', $html);
        $this->assertStringContainsString('Artigo 1.º', $html);
        $this->assertStringContainsString('Artigo 25.º', $html);
        $this->assertStringContainsString('LD-45-67-BC', $html);
        $this->assertStringContainsString('Toyota Corolla', $html);
        $this->assertStringContainsString('30/06/2027', $html);
        $this->assertStringNotContainsString('<thead', strtolower($html));

        // Verify PDF endpoints return application/pdf
        $resTemplate = $this->get('/api/v1/asset-catalog/vehicle-regulation-template.pdf');
        $resTemplate->assertOk();
        $this->assertStringContainsString('application/pdf', (string) $resTemplate->headers->get('content-type'));

        $resVehicle = $this->get("/api/v1/asset-catalog/{$vehicle->id}/vehicle-regulation.pdf");
        $resVehicle->assertOk();
        $this->assertStringContainsString('application/pdf', (string) $resVehicle->headers->get('content-type'));
    }
}
