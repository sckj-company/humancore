<?php

namespace App\Http\Controllers\Api\V1\Auth;

use App\Http\Controllers\Api\V1\BaseController;
use App\Http\Requests\V1\Auth\LoginRequest;
use App\Http\Resources\V1\AuthResource;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Audit\AuditService;
use App\Services\Tenant\TenantManager;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\PersonalAccessToken;

class AuthController extends BaseController
{
    public function login(LoginRequest $request): JsonResponse
    {
        $credentials = $request->only('email', 'password');

        if (! auth()->attempt($credentials)) {
            throw ValidationException::withMessages([
                'email' => ['As credenciais fornecidas estão incorretas.'],
            ]);
        }

        /** @var User $user */
        $user = auth()->user();

        if (! $user->is_active) {
            auth()->logout();

            throw ValidationException::withMessages([
                'email' => ['A sua conta foi desativada. Contacte o administrador.'],
            ]);
        }

        $user->forceFill([
            'last_login_at' => now(),
            'last_login_ip' => $request->ip(),
        ])->save();

        RateLimiter::clear('login:'.$request->ip());

        AuditService::record('login', $user, ['login_at' => now()->toDateTimeString()]);

        $token = $user->createToken('api-token', ['*'])->plainTextToken;

        return $this->success([
            'access_token' => $token,
            'token_type' => 'Bearer',
            'user' => new AuthResource($user->loadMissing('roles', 'employee')),
        ], 'Login realizado com sucesso.');
    }

    public function me(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        return $this->success(new AuthResource($user->loadMissing('roles', 'employee')));
    }

    public function logout(Request $request): JsonResponse
    {
        $user = $request->user();

        AuditService::record('logout', $user, ['logout_at' => now()->toDateTimeString()]);

        $accessToken = $user->currentAccessToken();
        if ($accessToken instanceof PersonalAccessToken) {
            $accessToken->delete();
        } elseif ($request->hasSession() && auth('web')->check()) {
            auth('web')->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();
        }

        return $this->success(null, 'Logout realizado com sucesso.');
    }

    public function updateProfile(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        $validated = $request->validate([
            'name' => ['sometimes', 'string', 'max:255'],
            'email' => ['sometimes', 'email', 'max:255', 'unique:users,email,'.$user->id],
            'phone' => ['nullable', 'string', 'max:50'],
            'locale' => ['sometimes', 'in:pt,en,fr,zh'],
            'timezone' => ['sometimes', 'string', 'max:100'],
        ]);

        $user->update($validated);

        if ($user->employee) {
            $employeeData = $request->validate([
                'address' => ['nullable', 'string', 'max:500'],
                'city' => ['nullable', 'string', 'max:150'],
                'state' => ['nullable', 'string', 'max:100'],
                'postal_code' => ['nullable', 'string', 'max:20'],
            ]);

            if (! empty($employeeData)) {
                $user->employee->update($employeeData);
            }
        }

        return $this->success(new AuthResource($user->fresh()->loadMissing('roles', 'employee')), 'Perfil atualizado.');
    }

    public function updatePassword(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        $validated = $request->validate([
            'current_password' => ['required', 'string'],
            'password' => ['required', 'string', 'min:8', 'confirmed'],
        ]);

        if (! \Hash::check($validated['current_password'], $user->password)) {
            throw ValidationException::withMessages([
                'current_password' => ['A palavra-passe atual está incorreta.'],
            ]);
        }

        $user->update(['password' => bcrypt($validated['password'])]);

        return $this->success(null, 'Palavra-passe atualizada com sucesso.');
    }

    public function uploadAvatar(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        $request->validate([
            'avatar' => ['required', 'image', 'mimes:jpg,jpeg,png', 'max:2048'],
        ]);

        if (! $user->employee) {
            return $this->error('Utilizador sem funcionário associado.', 422);
        }

        $cld = app(\App\Services\CloudinaryService::class)->upload(
            $request->file('avatar'),
            'humancore/employees/'.$user->employee->id.'/avatars',
            'image'
        );
        $path = $cld['url'];
        $user->employee->update(['photo_path' => $path]);

        return $this->success([
            'photo_path' => $path,
        ], 'Foto atualizada com sucesso.');
    }

    /**
     * Determina se o utilizador autenticado tem privilégios para consultar e alternar
     * entre utilizadores cadastrados (Super Admin ou Administrador da empresa).
     *
     * @return array{allowed: bool, is_full_super_admin: bool, is_limited_super_admin: bool, is_super_admin: bool, is_tenant_admin: bool, active_tenant_id: int|null}
     */
    private function resolveUserSwitchCapabilities(User $actor): array
    {
        $isFullSuperAdmin = $actor->hasRole('super-admin');
        $isLimitedSuperAdmin = $actor->hasRole('super-admin-limited');
        $isSuperAdmin = $isFullSuperAdmin || $isLimitedSuperAdmin;
        $activeTenantId = $actor->activeTenantId();
        $activeAccess = $actor->activeTenantAccess($activeTenantId);
        $isTenantAdmin = $actor->hasRole('admin') || ($activeAccess?->role_name === 'admin');

        return [
            'allowed' => $isSuperAdmin || $isTenantAdmin,
            'is_full_super_admin' => $isFullSuperAdmin,
            'is_limited_super_admin' => $isLimitedSuperAdmin,
            'is_super_admin' => $isSuperAdmin,
            'is_tenant_admin' => $isTenantAdmin,
            'active_tenant_id' => $activeTenantId,
        ];
    }

    private function resolveTargetTenantIdForSwitch(User $target, ?int $requestedTenantId = null): ?int
    {
        if ($requestedTenantId && $target->canAccessTenant($requestedTenantId)) {
            return $requestedTenantId;
        }

        if ($target->tenant_id) {
            return (int) $target->tenant_id;
        }

        $firstAccess = $target->tenantAccesses()
            ->where('is_active', true)
            ->orderBy('id')
            ->value('tenant_id');

        return $firstAccess ? (int) $firstAccess : null;
    }

    public function switchableUsers(Request $request): JsonResponse
    {
        /** @var User $actor */
        $actor = $request->user();
        $caps = $this->resolveUserSwitchCapabilities($actor);

        if (! $caps['allowed']) {
            return $this->error('Sem permissão para alternar entre utilizadores cadastrados.', 403);
        }

        $search = trim((string) $request->query('search', ''));
        $requestedTenantId = $request->query('tenant_id')
            ? (int) $request->query('tenant_id')
            : ($request->header('X-Tenant-ID') ? (int) $request->header('X-Tenant-ID') : null);
        $tenantOnly = $request->boolean('tenant_only', false);

        $query = User::query()
            ->where('is_active', true)
            ->with([
                'roles:id,name',
                'tenant:id,name',
                'employee:id,full_name,employee_code,department_id,position_id',
                'employee.department:id,name',
                'employee.position:id,title',
                'tenantAccesses' => fn ($q) => $q->where('is_active', true)->with('tenant:id,name'),
            ]);

        if (! $caps['is_full_super_admin']) {
            $query->whereDoesntHave('roles', fn (Builder $q) => $q->where('name', 'super-admin'));
        }

        if (! $caps['is_super_admin']) {
            $query->whereDoesntHave('roles', fn (Builder $q) => $q->whereIn('name', ['super-admin', 'super-admin-limited']));
            $allowedTenantIds = $actor->accessibleTenants()->pluck('id')->map(fn ($id) => (int) $id)->all();
            if ($allowedTenantIds === []) {
                return $this->success([]);
            }
            $query->where(function (Builder $sub) use ($allowedTenantIds): void {
                $sub->whereIn('tenant_id', $allowedTenantIds)
                    ->orWhereHas('tenantAccesses', fn (Builder $ta) => $ta->whereIn('tenant_id', $allowedTenantIds)->where('is_active', true));
            });
        } elseif ($tenantOnly && $requestedTenantId) {
            $query->where(function (Builder $sub) use ($requestedTenantId): void {
                $sub->where('tenant_id', $requestedTenantId)
                    ->orWhereHas('tenantAccesses', fn (Builder $ta) => $ta->where('tenant_id', $requestedTenantId)->where('is_active', true));
            });
        }

        if ($search !== '') {
            $query->where(function (Builder $sub) use ($search): void {
                $sub->where('name', 'like', "%{$search}%")
                    ->orWhere('email', 'like', "%{$search}%")
                    ->orWhereHas('employee', function (Builder $emp) use ($search): void {
                        $emp->where('full_name', 'like', "%{$search}%")
                            ->orWhere('employee_code', 'like', "%{$search}%");
                    });
            });
        }

        $users = $query->orderBy('name')->limit(60)->get();

        $items = $users->map(function (User $u) use ($requestedTenantId): array {
            $effectiveTenantId = $this->resolveTargetTenantIdForSwitch($u, $requestedTenantId);
            $access = $effectiveTenantId ? $u->activeTenantAccess($effectiveTenantId) : null;
            $baseRoles = $u->getRoleNames();
            if ($access?->role_name) {
                $platformRoles = $baseRoles->filter(
                    fn (string $r) => in_array($r, ['super-admin', 'super-admin-limited'], true)
                );
                $effectiveRoles = $platformRoles->push($access->role_name)->unique()->values();
            } else {
                $effectiveRoles = $baseRoles->values();
            }

            $tenantName = $u->tenant?->name;
            if (! $tenantName && $effectiveTenantId) {
                $tenantName = $u->tenantAccesses->firstWhere('tenant_id', $effectiveTenantId)?->tenant?->name;
            }

            return [
                'id' => $u->id,
                'name' => $u->name,
                'email' => $u->email,
                'tenant_id' => $effectiveTenantId,
                'tenant_name' => $tenantName,
                'roles' => $effectiveRoles,
                'permissions_count' => $u->effectivePermissions($effectiveTenantId)->count(),
                'has_explicit_permissions' => $u->hasExplicitTenantPermissions($effectiveTenantId),
                'employee_code' => $u->employee?->employee_code,
                'department' => $u->employee?->department?->name,
                'position' => $u->employee?->position?->title,
            ];
        })->values();

        return $this->success($items);
    }

    public function impersonate(Request $request, User $user): JsonResponse
    {
        /** @var User $actor */
        $actor = $request->user();
        $caps = $this->resolveUserSwitchCapabilities($actor);

        if (! $caps['allowed']) {
            return $this->error('Sem permissão para alternar para outro utilizador.', 403);
        }

        if (! $user->is_active) {
            return $this->error('O utilizador selecionado está desativado.', 422);
        }

        if (! $caps['is_full_super_admin'] && $user->hasRole('super-admin')) {
            return $this->error('Apenas o Super Admin principal pode aceder com perfil Super Admin.', 403);
        }

        $requestedTenantId = $request->input('tenant_id')
            ? (int) $request->input('tenant_id')
            : ($request->header('X-Tenant-ID') ? (int) $request->header('X-Tenant-ID') : null);

        $targetTenantId = $this->resolveTargetTenantIdForSwitch($user, $requestedTenantId);

        if (! $caps['is_super_admin']) {
            if ($user->hasAnyRole(['super-admin', 'super-admin-limited'])) {
                return $this->error('Sem permissão para alternar para um utilizador de plataforma.', 403);
            }
            $actorTenantIds = $actor->accessibleTenants()->pluck('id')->map(fn ($id) => (int) $id)->all();
            if (! $targetTenantId || ! in_array($targetTenantId, $actorTenantIds, true)) {
                return $this->error('Só pode visualizar utilizadores da sua empresa.', 403);
            }
        } elseif ($caps['is_limited_super_admin'] && $targetTenantId && ! $actor->canAccessTenant($targetTenantId)) {
            return $this->error('Sem permissão sobre a empresa deste utilizador.', 403);
        }

        $tenantManager = app(TenantManager::class);
        if ($targetTenantId) {
            $targetTenant = Tenant::query()->find($targetTenantId);
            if ($targetTenant) {
                $tenantManager->set($targetTenant);
            }
        } else {
            $tenantManager->clear();
        }

        AuditService::record('impersonate.start', $user, [
            'impersonated_by_id' => $actor->id,
            'impersonated_by_email' => $actor->email,
            'target_tenant_id' => $targetTenantId,
        ]);

        $token = $user->createToken('impersonate-by:'.$actor->id, ['*'])->plainTextToken;

        return $this->success([
            'access_token' => $token,
            'token_type' => 'Bearer',
            'user' => new AuthResource($user->loadMissing('roles', 'employee')),
        ], "A visualizar o sistema como {$user->name}.");
    }
}
