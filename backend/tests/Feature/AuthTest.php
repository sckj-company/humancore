<?php

namespace Tests\Feature;

use App\Models\Tenant;
use App\Models\User;
use App\Services\Tenant\TenantManager;
use Database\Seeders\PermissionSeeder;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class AuthTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(PermissionSeeder::class);
    }

    protected function makeUser(array $overrides = []): User
    {
        $tenant = Tenant::factory()->create();

        return User::factory()->create(array_merge([
            'tenant_id' => $tenant->id,
            'password' => Hash::make('password'),
            'email_verified_at' => now(),
            'is_active' => true,
        ], $overrides));
    }

    public function test_login_returns_token_and_user(): void
    {
        $this->makeUser(['email' => 'login@test.com']);
        app(TenantManager::class)->clear();

        $response = $this->postJson('/api/v1/auth/login', [
            'email' => 'login@test.com',
            'password' => 'password',
        ]);

        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonStructure([
                'data' => ['access_token', 'token_type', 'user' => ['id', 'email', 'roles']],
            ]);
    }

    public function test_super_admin_without_tenant_can_login_and_create_platform_audit(): void
    {
        $user = User::factory()->create([
            'tenant_id' => null,
            'email' => 'superadmin@test.com',
            'password' => Hash::make('password'),
            'email_verified_at' => now(),
            'is_active' => true,
        ]);
        $user->assignRole('super-admin');

        app(TenantManager::class)->clear();

        $this->postJson('/api/v1/auth/login', [
            'email' => 'superadmin@test.com',
            'password' => 'password',
        ])->assertOk();

        $this->assertDatabaseHas('audits', [
            'user_id' => $user->id,
            'tenant_id' => null,
            'event' => 'login',
        ]);
    }

    public function test_login_with_wrong_credentials_fails(): void
    {
        $this->makeUser(['email' => 'wrong@test.com']);

        $response = $this->postJson('/api/v1/auth/login', [
            'email' => 'wrong@test.com',
            'password' => 'wrong-password',
        ]);

        $response->assertStatus(422)
            ->assertJsonPath('message', 'As credenciais fornecidas estão incorretas.');
    }

    public function test_me_returns_authenticated_user(): void
    {
        $user = $this->makeUser();
        $user->assignRole('employee');
        app(TenantManager::class)->set($user->tenant);

        $response = $this->actingAs($user)->getJson('/api/v1/auth/me');

        $response->assertOk()
            ->assertJsonPath('data.id', $user->id)
            ->assertJsonPath('data.roles.0', 'employee');
    }

    public function test_me_requires_authentication(): void
    {
        $response = $this->getJson('/api/v1/auth/me');

        $response->assertStatus(401);
    }

    public function test_logout_revokes_token(): void
    {
        $user = $this->makeUser();
        app(TenantManager::class)->set($user->tenant);

        $token = $user->createToken('test')->plainTextToken;

        $response = $this->withToken($token)->postJson('/api/v1/auth/logout');

        $response->assertOk();

        $this->assertDatabaseCount('personal_access_tokens', 0);
    }

    public function test_logout_handles_a_stateful_session_without_deleting_a_transient_token(): void
    {
        $user = $this->makeUser();
        app(TenantManager::class)->set($user->tenant);
        $user->withAccessToken(new \Laravel\Sanctum\TransientToken);

        $response = $this->actingAs($user)->postJson('/api/v1/auth/logout');

        $response->assertOk()
            ->assertJsonPath('success', true);
    }

    public function test_super_admin_can_list_switchable_users_and_impersonate_with_exact_permissions(): void
    {
        $superAdmin = User::factory()->create([
            'tenant_id' => null,
            'email' => 'sa@test.com',
            'password' => Hash::make('password'),
            'email_verified_at' => now(),
            'is_active' => true,
        ]);
        $superAdmin->assignRole('super-admin');

        $silva = $this->makeUser(['name' => 'Silva', 'email' => 'silva@test.com']);
        $silva->assignRole('employee');

        $saToken = $superAdmin->createToken('sa')->plainTextToken;

        $listResp = $this->withToken($saToken)->getJson('/api/v1/auth/switchable-users?search=Silva');
        $listResp->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonFragment(['name' => 'Silva', 'email' => 'silva@test.com']);

        $impResp = $this->withToken($saToken)->postJson("/api/v1/auth/impersonate/{$silva->id}");
        $impResp->assertOk()
            ->assertJsonPath('data.user.id', $silva->id)
            ->assertJsonPath('data.user.name', 'Silva')
            ->assertJsonPath('data.user.roles.0', 'employee');

        $silvaToken = $impResp->json('data.access_token');
        $this->assertNotEmpty($silvaToken);

        // Limpa cache do guard Sanctum em processo no PHPUnit antes de testar com outro Bearer token
        $this->app['auth']->forgetGuards();

        // O token devolvido aplica estritamente as permissões de Silva (bloqueado em switchable-users)
        $this->withToken($silvaToken)
            ->getJson('/api/v1/auth/switchable-users')
            ->assertStatus(403);

        // E /auth/me com o token de Silva devolve o próprio Silva
        $this->withToken($silvaToken)
            ->withHeader('X-Tenant-ID', (string) $silva->tenant_id)
            ->getJson('/api/v1/auth/me')
            ->assertOk()
            ->assertJsonPath('data.name', 'Silva');
    }

    public function test_tenant_admin_cannot_impersonate_super_admin_or_other_tenant_user(): void
    {
        $admin = $this->makeUser(['name' => 'Admin Empresa A']);
        $admin->assignRole('admin');
        $adminToken = $admin->createToken('adm')->plainTextToken;

        $superAdmin = User::factory()->create([
            'tenant_id' => null,
            'email' => 'root@test.com',
            'password' => Hash::make('password'),
            'email_verified_at' => now(),
            'is_active' => true,
        ]);
        $superAdmin->assignRole('super-admin');

        $otherUser = $this->makeUser(['name' => 'Outro Tenant']);
        $otherUser->assignRole('employee');

        $this->withToken($adminToken)
            ->postJson("/api/v1/auth/impersonate/{$superAdmin->id}")
            ->assertStatus(403);

        $this->withToken($adminToken)
            ->postJson("/api/v1/auth/impersonate/{$otherUser->id}")
            ->assertStatus(403);
    }
}
