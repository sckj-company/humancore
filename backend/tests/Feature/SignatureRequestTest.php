<?php

namespace Tests\Feature;

use App\Models\Employee;
use App\Models\EmployeeDocument;
use App\Models\PayrollPeriod;
use App\Models\SignatureRequest;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Payroll\PayslipPdfService;
use App\Services\Signature\PdfSignatureResolver;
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

    public function test_payroll_period_pdf_embeds_signed_mobile_signature(): void
    {
        Storage::fake('local');
        [$tenant, $employee, $user] = $this->createTenantAdmin();

        $period = PayrollPeriod::create([
            'tenant_id' => $tenant->id,
            'name' => 'Folha Dezembro 2026',
            'period_type' => 'monthly',
            'period_start' => '2026-12-01',
            'period_end' => '2026-12-31',
            'payment_date' => '2026-12-31',
            'status' => 'approved',
            'processed_by' => $user->id,
        ]);

        $createRes = $this->actingAs($user, 'sanctum')
            ->withHeaders(['X-Tenant-ID' => (string) $tenant->id])
            ->postJson('/api/v1/signatures', [
                'signable_type' => 'payroll_period',
                'signable_id' => $period->id,
                'signer_name' => 'Ana Diretora',
                'signer_role' => 'Diretora Geral',
            ]);

        $createRes->assertStatus(201);
        $token = $createRes->json('data.sign_token');

        $this->postJson("/api/v1/public/sign/{$token}", [
            'signature_data' => $this->samplePngDataUrl,
        ])->assertStatus(200);

        $resolved = PdfSignatureResolver::forModel($period);
        $this->assertCount(1, $resolved);
        $this->assertSame('Ana Diretora', $resolved[0]['signer_name']);
        $this->assertStringStartsWith('data:image/png;base64,', $resolved[0]['signature_data_url']);

        $slots = PdfSignatureResolver::splitTwoSlots($resolved);
        $html = view('pdf.payroll-period', [
            'period' => $period->load('tenant', 'processedBy', 'approvedBy'),
            'operatorName' => $user->name,
            'lang' => 'pt',
            'isBilingual' => false,
            'digitalSignatures' => $resolved,
            'signatureSlots' => $slots,
        ])->render();

        $this->assertStringContainsString('data:image/png;base64,', $html);
        $this->assertStringContainsString('Ana Diretora', $html);

        $pdfBinary = app(PayslipPdfService::class)->renderPeriod($period, 'pt')->output();
        $this->assertStringStartsWith('%PDF-', $pdfBinary);
    }

    public function test_signed_signature_can_be_reused_and_deleted(): void
    {
        Storage::fake('local');
        [$tenant, $employee, $user] = $this->createTenantAdmin();

        $doc1 = EmployeeDocument::create([
            'tenant_id' => $tenant->id,
            'employee_id' => $employee->id,
            'uploader_id' => $user->id,
            'name' => 'Documento 1',
            'document_type' => 'other',
            'file_path' => 'documents/d1.pdf',
            'original_name' => 'd1.pdf',
            'mime_type' => 'application/pdf',
            'file_size' => 100,
        ]);

        $doc2 = EmployeeDocument::create([
            'tenant_id' => $tenant->id,
            'employee_id' => $employee->id,
            'uploader_id' => $user->id,
            'name' => 'Documento 2',
            'document_type' => 'other',
            'file_path' => 'documents/d2.pdf',
            'original_name' => 'd2.pdf',
            'mime_type' => 'application/pdf',
            'file_size' => 100,
        ]);

        $createRes = $this->actingAs($user, 'sanctum')
            ->withHeaders(['X-Tenant-ID' => (string) $tenant->id])
            ->postJson('/api/v1/signatures', [
                'signable_type' => 'employee_document',
                'signable_id' => $doc1->id,
                'signer_name' => 'Paulo Diretor',
                'signer_role' => 'Diretor',
            ]);

        $createRes->assertStatus(201);
        $sourceUuid = $createRes->json('data.uuid');
        $token = $createRes->json('data.sign_token');

        $this->postJson("/api/v1/public/sign/{$token}", [
            'signature_data' => $this->samplePngDataUrl,
        ])->assertStatus(200);

        $savedRes = $this->actingAs($user, 'sanctum')
            ->withHeaders(['X-Tenant-ID' => (string) $tenant->id])
            ->getJson('/api/v1/signatures/saved');

        $savedRes->assertStatus(200)
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.uuid', $sourceUuid);

        $reuseRes = $this->actingAs($user, 'sanctum')
            ->withHeaders(['X-Tenant-ID' => (string) $tenant->id])
            ->postJson('/api/v1/signatures/reuse', [
                'source_uuid' => $sourceUuid,
                'signable_type' => 'employee_document',
                'signable_id' => $doc2->id,
            ]);

        $reuseRes->assertStatus(201)
            ->assertJsonPath('data.status', 'signed')
            ->assertJsonPath('data.signer_name', 'Paulo Diretor');

        $reusedUuid = $reuseRes->json('data.uuid');
        $this->assertNotSame($sourceUuid, $reusedUuid);
        Storage::disk('local')->assertExists("signatures/{$tenant->id}/{$reusedUuid}.png");

        // Delete original signed signature; reused copy must remain intact
        $this->actingAs($user, 'sanctum')
            ->withHeaders(['X-Tenant-ID' => (string) $tenant->id])
            ->deleteJson("/api/v1/signatures/{$sourceUuid}")
            ->assertStatus(200);

        Storage::disk('local')->assertMissing("signatures/{$tenant->id}/{$sourceUuid}.png");
        Storage::disk('local')->assertExists("signatures/{$tenant->id}/{$reusedUuid}.png");
        $this->assertDatabaseMissing('signature_requests', ['uuid' => $sourceUuid]);
        $this->assertDatabaseHas('signature_requests', ['uuid' => $reusedUuid, 'status' => 'signed']);
    }

    public function test_explicit_signature_slots_place_signatures_in_chosen_pdf_positions(): void
    {
        Storage::fake('local');
        [$tenant, $employee, $user] = $this->createTenantAdmin();

        $period = PayrollPeriod::create([
            'tenant_id' => $tenant->id,
            'name' => 'Folha Slots Explicitos',
            'period_type' => 'monthly',
            'period_start' => '2026-12-01',
            'period_end' => '2026-12-31',
            'payment_date' => '2026-12-31',
            'status' => 'approved',
            'processed_by' => $user->id,
        ]);

        // Create HR signature without signer_role, relying on explicit signature_slot = 'hr'
        $hrRes = $this->actingAs($user, 'sanctum')
            ->withHeaders(['X-Tenant-ID' => (string) $tenant->id])
            ->postJson('/api/v1/signatures', [
                'signable_type' => 'payroll_period',
                'signable_id' => $period->id,
                'signer_name' => 'Joana Ferreira',
                'signature_slot' => 'hr',
            ]);
        $hrRes->assertStatus(201);
        $this->getJson('/api/v1/public/sign/'.$hrRes->json('data.sign_token'))
            ->assertStatus(200)
            ->assertJsonPath('data.document_summary.0.value', '01/12/2026 – 31/12/2026')
            ->assertJsonPath('data.document_summary.1.value', 'Aprovado / 已批准')
            ->assertJsonPath('data.signature_slot_label', 'RH / 人力资源部');

        $this->postJson('/api/v1/public/sign/'.$hrRes->json('data.sign_token'), [
            'signature_data' => $this->samplePngDataUrl,
        ])->assertStatus(200);

        // Reuse into 'employer' slot on the same period
        $empRes = $this->actingAs($user, 'sanctum')
            ->withHeaders(['X-Tenant-ID' => (string) $tenant->id])
            ->postJson('/api/v1/signatures/reuse', [
                'source_uuid' => $hrRes->json('data.uuid'),
                'signable_type' => 'payroll_period',
                'signable_id' => $period->id,
                'signer_name' => 'Rui Diretor',
                'signature_slot' => 'employer',
            ]);
        $empRes->assertStatus(201)->assertJsonPath('data.signature_slot', 'employer');

        $resolved = PdfSignatureResolver::forModel($period);
        $slots = PdfSignatureResolver::splitTwoSlots($resolved);

        $this->assertSame('Joana Ferreira', $slots['hr']['signer_name'] ?? null);
        $this->assertSame('Rui Diretor', $slots['employer']['signer_name'] ?? null);
    }
}
