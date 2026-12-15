<?php

namespace Tests\Feature;

use App\Models\Employee;
use App\Models\EmployeeDocument;
use App\Models\SignatureRequest;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Tenant\TenantManager;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\SettingSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class SignatureRequestTest extends TestCase
{
    use RefreshDatabase;

    private string $samplePngDataUrl;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(PermissionSeeder::class);
        $this->seed(SettingSeeder::class);

        // Minimal valid 1x1 transparent PNG
        $this->samplePngDataUrl = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYAAAAAYAAjCB0C8AAAAASUVORK5CYII=';
    }

    private function createTenantAdmin(): array
    {
        $tenant = Tenant::factory()->create();
        app(TenantManager::class)->set($tenant);

        $employee = Employee::factory()->create([
            'tenant_id' => $tenant->id,
            'status' => 'active',
        ]);

        $user = User::factory()->create([
            'tenant_id' => $tenant->id,
            'employee_id' => $employee->id,
            'password' => Hash::make('password'),
            'email_verified_at' => now(),
            'is_active' => true,
        ]);
        $user->assignRole('admin');

        return [$tenant, $employee, $user];
    }

    public function test_full_qr_mobile_signature_flow_for_employee_document(): void
    {
        Storage::fake('local');
        [$tenant, $employee, $user] = $this->createTenantAdmin();

        $document = EmployeeDocument::create([
            'tenant_id' => $tenant->id,
            'employee_id' => $employee->id,
            'uploader_id' => $user->id,
            'name' => 'Termo de Responsabilidade',
            'document_type' => 'contract',
            'file_path' => 'documents/termo.pdf',
            'original_name' => 'termo.pdf',
            'mime_type' => 'application/pdf',
            'file_size' => 1024,
        ]);

        $createRes = $this->actingAs($user, 'sanctum')
            ->withHeaders(['X-Tenant-ID' => (string) $tenant->id])
            ->postJson('/api/v1/signatures', [
                'signable_type' => 'employee_document',
                'signable_id' => $document->id,
                'signer_name' => 'Maria Diretora',
                'signer_role' => 'Diretora Geral',
            ]);

        $createRes->assertStatus(201)
            ->assertJsonPath('data.status', 'pending')
            ->assertJsonPath('data.signer_name', 'Maria Diretora');

        $token = $createRes->json('data.sign_token');
        $uuid = $createRes->json('data.uuid');
        $this->assertNotEmpty($token);

        // Mobile opens public link without auth
        $publicGet = $this->getJson("/api/v1/public/sign/{$token}");
        $publicGet->assertStatus(200)
            ->assertJsonPath('data.status', 'pending')
            ->assertJsonPath('data.document_title', 'Termo de Responsabilidade')
            ->assertJsonPath('data.signer_name', 'Maria Diretora');

        // Mobile submits signature
        $publicPost = $this->postJson("/api/v1/public/sign/{$token}", [
            'signature_data' => $this->samplePngDataUrl,
        ]);
        $publicPost->assertStatus(200)
            ->assertJsonPath('data.status', 'signed');

        // Replay is rejected
        $this->postJson("/api/v1/public/sign/{$token}", [
            'signature_data' => $this->samplePngDataUrl,
        ])->assertStatus(409);

        // PC polls status and receives signed PNG data URL
        $pollRes = $this->actingAs($user, 'sanctum')
            ->withHeaders(['X-Tenant-ID' => (string) $tenant->id])
            ->getJson("/api/v1/signatures/{$uuid}");

        $pollRes->assertStatus(200)
            ->assertJsonPath('data.status', 'signed');

        $this->assertStringStartsWith('data:image/png;base64,', (string) $pollRes->json('data.signature_data_url'));
        Storage::disk('local')->assertExists("signatures/{$tenant->id}/{$uuid}.png");
    }

    public function test_expired_signature_link_is_rejected(): void
    {
        [$tenant, $employee, $user] = $this->createTenantAdmin();

        $document = EmployeeDocument::create([
            'tenant_id' => $tenant->id,
            'employee_id' => $employee->id,
            'uploader_id' => $user->id,
            'name' => 'Declaração',
            'document_type' => 'other',
            'file_path' => 'documents/decl.pdf',
            'original_name' => 'decl.pdf',
            'mime_type' => 'application/pdf',
            'file_size' => 512,
        ]);

        $createRes = $this->actingAs($user, 'sanctum')
            ->withHeaders(['X-Tenant-ID' => (string) $tenant->id])
            ->postJson('/api/v1/signatures', [
                'signable_type' => 'employee_document',
                'signable_id' => $document->id,
                'signer_name' => 'Carlos Gestor',
            ]);

        $token = $createRes->json('data.sign_token');
        $uuid = $createRes->json('data.uuid');

        SignatureRequest::withoutGlobalScopes()
            ->where('uuid', $uuid)
            ->update(['expires_at' => now()->subMinute()]);

        $this->getJson("/api/v1/public/sign/{$token}")
            ->assertStatus(200)
            ->assertJsonPath('data.status', 'expired');

        $this->postJson("/api/v1/public/sign/{$token}", [
            'signature_data' => $this->samplePngDataUrl,
        ])->assertStatus(410);
    }

    public function test_cross_tenant_document_cannot_be_signed(): void
    {
        [$tenantA, $employeeA, $userA] = $this->createTenantAdmin();
        [$tenantB, $employeeB, $userB] = $this->createTenantAdmin();

        $docA = EmployeeDocument::create([
            'tenant_id' => $tenantA->id,
            'employee_id' => $employeeA->id,
            'uploader_id' => $userA->id,
            'name' => 'Confidencial A',
            'document_type' => 'other',
            'file_path' => 'documents/a.pdf',
            'original_name' => 'a.pdf',
            'mime_type' => 'application/pdf',
            'file_size' => 100,
        ]);

        app(TenantManager::class)->set($tenantB);

        $this->actingAs($userB, 'sanctum')
            ->withHeaders(['X-Tenant-ID' => (string) $tenantB->id])
            ->postJson('/api/v1/signatures', [
                'signable_type' => 'employee_document',
                'signable_id' => $docA->id,
                'signer_name' => 'Invasor',
            ])
            ->assertStatus(404);
    }
}
