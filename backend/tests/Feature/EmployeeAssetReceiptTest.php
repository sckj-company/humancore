<?php

namespace Tests\Feature;

use App\Models\Department;
use App\Models\Employee;
use App\Models\EmployeeAsset;
use App\Models\Position;
use App\Models\SignatureRequest;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Signature\PdfSignatureResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class EmployeeAssetReceiptTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    private User $admin;

    private Employee $employee;

    protected function setUp(): void
    {
        parent::setUp();

        foreach ([
            'view_any_employee',
            'view_employee',
            'create_employee',
            'update_employee',
            'delete_employee',
        ] as $perm) {
            Permission::findOrCreate($perm, 'web');
        }

        $role = Role::findOrCreate('admin', 'web');
        $role->syncPermissions(Permission::all());

        $this->tenant = Tenant::factory()->create([
            'status' => 'active',
            'currency' => 'AOA',
        ]);
        app()->instance('currentTenant', $this->tenant);

        $this->admin = User::factory()->create([
            'tenant_id' => $this->tenant->id,
            'is_active' => true,
        ]);
        $this->admin->assignRole('admin');

        $department = Department::query()->create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Tecnologia',
            'code' => 'TI',
            'is_active' => true,
        ]);

        $position = Position::query()->create([
            'tenant_id' => $this->tenant->id,
            'department_id' => $department->id,
            'title' => 'Técnico de Sistemas',
            'code' => 'TS-01',
            'is_active' => true,
        ]);

        $this->employee = Employee::factory()->create([
            'tenant_id' => $this->tenant->id,
            'department_id' => $department->id,
            'position_id' => $position->id,
            'first_name' => 'João',
            'last_name' => 'Manuel',
            'employee_code' => 'EMP-001',
            'status' => 'active',
        ]);

        Sanctum::actingAs($this->admin);
    }

    public function test_single_item_assignment_with_valid_category_succeeds(): void
    {
        $response = $this->postJson('/api/v1/assets', [
            'employee_id' => $this->employee->id,
            'name' => 'Portátil Dell Latitude 5540',
            'category' => 'computer',
            'asset_code' => 'PAT-001',
            'serial_number' => 'SN-12345',
            'condition' => 'new',
            'status' => 'assigned',
            'estimated_value' => 850000,
            'assigned_at' => '2026-12-15',
        ]);

        $response->assertCreated()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.name', 'Portátil Dell Latitude 5540')
            ->assertJsonPath('data.category', 'computer');

        $this->assertDatabaseHas('employee_assets', [
            'employee_id' => $this->employee->id,
            'name' => 'Portátil Dell Latitude 5540',
            'category' => 'computer',
        ]);
    }

    public function test_multi_item_batch_assignment_creates_all_items_with_shared_batch_code(): void
    {
        $response = $this->postJson('/api/v1/assets', [
            'employee_id' => $this->employee->id,
            'assigned_at' => '2026-12-15',
            'notes' => 'Kit de admissão',
            'items' => [
                [
                    'name' => 'MacBook Pro 14',
                    'category' => 'computer',
                    'brand_model' => 'Apple M3',
                    'asset_code' => 'PAT-101',
                    'serial_number' => 'SN-MBP-01',
                    'condition' => 'new',
                    'estimated_value' => 1500000,
                ],
                [
                    'name' => 'Cartão de Acesso',
                    'category' => 'access_card',
                    'asset_code' => 'CARD-101',
                    'condition' => 'new',
                    'estimated_value' => 5000,
                ],
            ],
        ]);

        $response->assertCreated()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.employee_id', $this->employee->id)
            ->assertJsonCount(2, 'data.items')
            ->assertJsonCount(2, 'data.ids');

        $batchCode = $response->json('data.receipt_batch_code');
        $this->assertNotEmpty($batchCode);

        $assets = EmployeeAsset::query()
            ->where('employee_id', $this->employee->id)
            ->where('receipt_batch_code', $batchCode)
            ->get();

        $this->assertCount(2, $assets);
    }

    public function test_single_asset_receipt_pdf_returns_pdf(): void
    {
        $asset = EmployeeAsset::query()->create([
            'tenant_id' => $this->tenant->id,
            'employee_id' => $this->employee->id,
            'receipt_batch_code' => 'TRM-20261215-TEST1',
            'name' => 'Telemóvel Corporativo',
            'category' => 'phone',
            'condition' => 'good',
            'status' => 'assigned',
            'estimated_value' => 250000,
            'assigned_at' => '2026-12-15',
            'assigned_by' => $this->admin->id,
        ]);

        $response = $this->get("/api/v1/assets/{$asset->id}/receipt.pdf");

        $response->assertOk();
        $this->assertStringContainsString('application/pdf', (string) $response->headers->get('content-type'));
    }

    public function test_batch_receipt_pdf_returns_pdf_for_same_employee_assets(): void
    {
        $assetA = EmployeeAsset::query()->create([
            'tenant_id' => $this->tenant->id,
            'employee_id' => $this->employee->id,
            'name' => 'Computador',
            'category' => 'computer',
            'condition' => 'new',
            'status' => 'assigned',
            'estimated_value' => 700000,
            'assigned_at' => '2026-12-15',
        ]);

        $assetB = EmployeeAsset::query()->create([
            'tenant_id' => $this->tenant->id,
            'employee_id' => $this->employee->id,
            'name' => 'Farda Completa',
            'category' => 'uniform',
            'condition' => 'new',
            'status' => 'assigned',
            'estimated_value' => 35000,
            'assigned_at' => '2026-12-15',
        ]);

        $response = $this->postJson('/api/v1/assets/receipt.pdf', [
            'ids' => [$assetA->id, $assetB->id],
        ]);

        $response->assertOk();
        $this->assertStringContainsString('application/pdf', (string) $response->headers->get('content-type'));
    }

    public function test_batch_receipt_pdf_rejects_assets_from_different_employees(): void
    {
        $otherEmployee = Employee::factory()->create([
            'tenant_id' => $this->tenant->id,
            'first_name' => 'Maria',
            'last_name' => 'Silva',
            'employee_code' => 'EMP-002',
            'status' => 'active',
        ]);

        $assetA = EmployeeAsset::query()->create([
            'tenant_id' => $this->tenant->id,
            'employee_id' => $this->employee->id,
            'name' => 'Computador',
            'category' => 'computer',
            'condition' => 'good',
            'status' => 'assigned',
        ]);

        $assetB = EmployeeAsset::query()->create([
            'tenant_id' => $this->tenant->id,
            'employee_id' => $otherEmployee->id,
            'name' => 'Telemóvel',
            'category' => 'phone',
            'condition' => 'good',
            'status' => 'assigned',
        ]);

        $response = $this->postJson('/api/v1/assets/receipt.pdf', [
            'ids' => [$assetA->id, $assetB->id],
        ]);

        $response->assertStatus(422)
            ->assertJsonPath('success', false);
    }

    public function test_upload_and_download_signed_document_updates_entire_batch(): void
    {
        Storage::fake('local');

        $assetA = EmployeeAsset::query()->create([
            'tenant_id' => $this->tenant->id,
            'employee_id' => $this->employee->id,
            'receipt_batch_code' => 'TRM-20261215-BATCH1',
            'name' => 'Portátil',
            'category' => 'computer',
            'condition' => 'new',
            'status' => 'assigned',
        ]);

        $assetB = EmployeeAsset::query()->create([
            'tenant_id' => $this->tenant->id,
            'employee_id' => $this->employee->id,
            'receipt_batch_code' => 'TRM-20261215-BATCH1',
            'name' => 'Monitor',
            'category' => 'computer',
            'condition' => 'new',
            'status' => 'assigned',
        ]);

        $file = UploadedFile::fake()->create('termo-assinado.pdf', 120, 'application/pdf');

        $upload = $this->postJson("/api/v1/assets/{$assetA->id}/signed-document", [
            'document' => $file,
        ]);

        $upload->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.has_signed_document', true);

        $assetA->refresh();
        $assetB->refresh();

        $this->assertNotEmpty($assetA->signed_document_path);
        $this->assertSame($assetA->signed_document_path, $assetB->signed_document_path);

        $download = $this->get("/api/v1/assets/{$assetB->id}/signed-document");
        $download->assertOk();
    }

    public function test_mobile_digital_signature_on_asset_is_resolved_and_rendered_in_pdf(): void
    {
        Storage::fake('local');

        $asset = EmployeeAsset::query()->create([
            'tenant_id' => $this->tenant->id,
            'employee_id' => $this->employee->id,
            'receipt_batch_code' => 'TRM-20261215-SIG1',
            'name' => 'Viatura de Serviço',
            'category' => 'vehicle',
            'condition' => 'good',
            'status' => 'assigned',
            'estimated_value' => 12000000,
            'assigned_at' => '2026-12-15',
        ]);

        // 1x1 transparent PNG
        $pngBytes = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYAAAAAYAAjCB0C8AAAAASUVORK5CYII=');
        $sigPath = 'tenants/'.$this->tenant->id.'/signatures/sig-asset-test.png';
        Storage::disk('local')->put($sigPath, $pngBytes);

        SignatureRequest::query()->create([
            'uuid' => (string) Str::uuid(),
            'tenant_id' => $this->tenant->id,
            'signable_type' => EmployeeAsset::class,
            'signable_id' => $asset->id,
            'document_title' => 'Termo de Recebimento',
            'document_hash' => hash('sha256', 'asset-'.$asset->id),
            'signer_name' => 'João Manuel',
            'signer_role' => 'O Trabalhador',
            'signature_slot' => SignatureRequest::SLOT_EMPLOYEE,
            'token_hash' => hash('sha256', Str::random(40)),
            'status' => SignatureRequest::STATUS_SIGNED,
            'signature_image_path' => $sigPath,
            'signed_at' => now(),
            'expires_at' => now()->addDay(),
        ]);

        $resolved = PdfSignatureResolver::resolveFromViewData([
            'asset' => $asset,
            'assets' => collect([$asset]),
        ]);

        $this->assertCount(1, $resolved);
        $this->assertSame('João Manuel', $resolved[0]['signer_name']);

        $pdfResponse = $this->get("/api/v1/assets/{$asset->id}/receipt.pdf");
        $pdfResponse->assertOk();
        $this->assertStringContainsString('application/pdf', (string) $pdfResponse->headers->get('content-type'));
    }
}
