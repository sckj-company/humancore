<?php

namespace Tests\Feature;

use App\Models\Employee;
use App\Models\EmployeeDocument;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Tenant\TenantManager;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\SettingSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class DocumentPreviewTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(PermissionSeeder::class);
        $this->seed(SettingSeeder::class);
    }

    public function test_inline_download_streams_remote_cloudinary_image_without_redirect(): void
    {
        $tenant = Tenant::factory()->create();
        app(TenantManager::class)->set($tenant);

        $user = User::factory()->create([
            'tenant_id' => $tenant->id,
            'email_verified_at' => now(),
            'is_active' => true,
        ]);
        $user->assignRole('hr-manager');

        $employee = Employee::factory()->create([
            'tenant_id' => $tenant->id,
        ]);

        $remoteUrl = 'https://res.cloudinary.com/demo/image/upload/v1/bi-frente.jpg';
        $doc = EmployeeDocument::query()->create([
            'tenant_id' => $tenant->id,
            'employee_id' => $employee->id,
            'uploader_id' => $user->id,
            'name' => 'BI Frente',
            'document_type' => 'id_card',
            'file_path' => $remoteUrl,
            'original_name' => 'bi-frente.jpg',
            'mime_type' => 'image/jpeg',
            'file_size' => 123,
        ]);

        Http::fake([
            $remoteUrl => Http::response('FAKE_JPEG_BYTES', 200, ['Content-Type' => 'image/jpeg']),
        ]);

        $res = $this->actingAs($user, 'sanctum')
            ->get("/api/v1/documents/{$doc->id}/download?inline=1");

        $res->assertOk();
        $this->assertSame('FAKE_JPEG_BYTES', $res->getContent());
        $this->assertStringContainsString('image/jpeg', (string) $res->headers->get('Content-Type'));
    }

    public function test_inline_download_supports_public_storage_disk_fallback(): void
    {
        Storage::fake('public');

        $tenant = Tenant::factory()->create();
        app(TenantManager::class)->set($tenant);

        $user = User::factory()->create([
            'tenant_id' => $tenant->id,
            'email_verified_at' => now(),
            'is_active' => true,
        ]);
        $user->assignRole('hr-manager');

        $employee = Employee::factory()->create([
            'tenant_id' => $tenant->id,
        ]);

        Storage::disk('public')->put('docs/bi-verso.png', 'FAKE_PNG_BYTES');

        $doc = EmployeeDocument::query()->create([
            'tenant_id' => $tenant->id,
            'employee_id' => $employee->id,
            'uploader_id' => $user->id,
            'name' => 'BI Verso',
            'document_type' => 'id_card',
            'file_path' => 'docs/bi-verso.png',
            'original_name' => 'bi-verso.png',
            'mime_type' => 'image/png',
            'file_size' => 14,
        ]);

        $res = $this->actingAs($user, 'sanctum')
            ->get("/api/v1/documents/{$doc->id}/download?inline=1");

        $res->assertOk();
        $this->assertSame('FAKE_PNG_BYTES', $res->getContent());
        $this->assertStringContainsString('image/png', (string) $res->headers->get('Content-Type'));
    }
}
