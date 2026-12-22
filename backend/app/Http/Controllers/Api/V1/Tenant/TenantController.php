<?php

namespace App\Http\Controllers\Api\V1\Tenant;

use App\Http\Controllers\Api\V1\BaseController;
use App\Http\Resources\V1\TenantResource;
use App\Services\CloudinaryService;
use App\Services\Tenant\TenantManager;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class TenantController extends BaseController
{
    public function __construct(private readonly TenantManager $tenantManager) {}

    public function current(): JsonResponse
    {
        $tenant = $this->tenantManager->get();

        abort_if(! $tenant, 404, 'Empresa não encontrada.');

        return $this->success(new TenantResource($tenant));
    }

    public function updateCurrent(Request $request): JsonResponse
    {
        $tenant = $this->tenantManager->get();

        abort_if(! $tenant, 404, 'Empresa não encontrada.');

        $user = $request->user();
        $canManage = $user
            && (
                $user->hasAnyRole(['super-admin', 'admin', 'hr-manager'])
                || $user->can('update_tenant')
                || $user->can('manage_settings')
            );

        if (! $canManage) {
            return $this->error('Sem permissão para atualizar os dados da empresa.', 403);
        }

        $data = $request->validate([
            'name' => ['sometimes', 'string', 'max:255'],
            'logo_path' => ['nullable', 'url', 'max:2048'],
            'email' => ['nullable', 'email', 'max:255'],
            'billing_email' => ['nullable', 'email', 'max:255'],
            'phone' => ['nullable', 'string', 'max:50'],
            'website' => ['nullable', 'url', 'max:255'],
            'tax_id' => ['nullable', 'string', 'max:100'],
            'inss_number' => ['nullable', 'string', 'max:100'],
            'legal_entity_type' => ['nullable', 'string', 'max:50'],
            'economic_sector' => ['nullable', 'string', 'max:150'],
            'address' => ['nullable', 'string', 'max:500'],
            'city' => ['nullable', 'string', 'max:150'],
            'province' => ['nullable', 'string', 'max:150'],
            'country' => ['nullable', 'string', 'max:100'],
            'postal_code' => ['nullable', 'string', 'max:50'],
        ]);

        $tenant->update($data);

        return $this->success(new TenantResource($tenant->fresh()), 'Dados da empresa atualizados com sucesso.');
    }

    public function uploadCurrentLogo(Request $request, CloudinaryService $cloudinary): JsonResponse
    {
        $tenant = $this->tenantManager->get();

        abort_if(! $tenant, 404, 'Empresa não encontrada.');

        $user = $request->user();
        $canManage = $user
            && (
                $user->hasAnyRole(['super-admin', 'admin', 'hr-manager'])
                || $user->can('update_tenant')
                || $user->can('manage_settings')
            );

        if (! $canManage) {
            return $this->error('Sem permissão para atualizar os dados da empresa.', 403);
        }

        $request->validate([
            'logo' => ['required', 'file', 'mimes:jpg,jpeg,png,webp,gif', 'max:4096'],
        ]);

        try {
            $uploaded = $cloudinary->upload(
                $request->file('logo'),
                'humancore/tenants/'.$tenant->id.'/logos',
                'image',
            );
        } catch (\Throwable $e) {
            return $this->error($e->getMessage() ?: 'Não foi possível enviar o logo para o Cloudinary.', 500);
        }

        $previousLogo = $tenant->logo_path;
        $tenant->update(['logo_path' => $uploaded['url']]);

        if ($previousLogo && $previousLogo !== $uploaded['url'] && $cloudinary->isCloudinaryUrl($previousLogo)) {
            $cloudinary->delete($previousLogo, 'image');
        }

        return $this->success(new TenantResource($tenant->fresh()), 'Logo da empresa atualizado com sucesso.');
    }

    public function accessible(Request $request): JsonResponse
    {
        $search = trim((string) $request->query('search', ''));
        $status = (string) $request->query('status', 'active');

        $tenants = $request->user()
            ->accessibleTenants(
                $search !== '' ? $search : null,
                $status !== '' ? $status : 'active',
            )
            ->values();

        return $this->success($tenants);
    }
}
