<?php

namespace App\Http\Controllers\Api\V1\Organization;

use App\Http\Controllers\Api\V1\BaseController;
use App\Models\Tenant;
use App\Services\DocumentStorageService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

class CompanyInternalRegulationController extends BaseController
{
    private const ALLOWED_MIMES = 'pdf,jpg,jpeg,png,webp,gif,doc,docx';

    private const MAX_KB = 20480;

    public function show(Request $request): JsonResponse
    {
        $tenant = $this->resolveTenant($request);
        if (! $tenant) {
            return $this->error('Empresa não selecionada.', 404);
        }

        return $this->success($this->formatRegulation($tenant));
    }

    public function store(Request $request, DocumentStorageService $storage): JsonResponse
    {
        $this->authorizeManage($request);

        $tenant = $this->resolveTenant($request);
        if (! $tenant) {
            return $this->error('Empresa não selecionada.', 404);
        }

        $request->validate([
            'file' => ['required', 'file', 'mimes:'.self::ALLOWED_MIMES, 'max:'.self::MAX_KB],
        ], [
            'file.required' => 'Selecione um ficheiro de regulamento interno.',
            'file.mimes' => 'Formato inválido. Aceita PDF, imagem (JPG, PNG, WEBP, GIF) ou Word (DOC, DOCX).',
            'file.max' => 'O ficheiro não pode ultrapassar 20 MB.',
        ]);

        $previousPath = $tenant->internal_regulation_path;

        $stored = $storage->storeFromRequest(
            request: $request,
            fileField: 'file',
            localDir: 'company-regulations/tenant-'.$tenant->id,
            cloudinaryFolder: 'humancore/tenants/'.$tenant->id.'/regulations',
            prefix: 'regulamento_',
            mimes: self::ALLOWED_MIMES,
            maxKb: self::MAX_KB,
        );

        if (! $stored) {
            return $this->error('Não foi possível guardar o ficheiro enviado.', 422);
        }

        $tenant->update([
            'internal_regulation_path' => $stored['path'],
            'internal_regulation_name' => $stored['name'],
            'internal_regulation_mime' => $stored['mime'],
            'internal_regulation_size' => $stored['size'] ?? null,
            'internal_regulation_uploaded_at' => now(),
            'internal_regulation_uploaded_by' => $request->user()?->id,
        ]);

        if ($previousPath && $previousPath !== $stored['path']) {
            $storage->delete($previousPath);
        }

        return $this->success(
            $this->formatRegulation($tenant->fresh('internalRegulationUploadedBy')),
            'Regulamento interno guardado com sucesso.'
        );
    }

    public function download(Request $request, DocumentStorageService $storage): Response|StreamedResponse|JsonResponse
    {
        $tenant = $this->resolveTenant($request);
        if (! $tenant || ! $tenant->internal_regulation_path) {
            return $this->error('Regulamento interno não encontrado.', 404);
        }

        $inline = $request->boolean('inline', true);
        $fallback = $tenant->internal_regulation_name ?: 'regulamento-interno.pdf';

        return $storage->download($tenant->internal_regulation_path, $fallback, $inline);
    }

    public function destroy(Request $request, DocumentStorageService $storage): JsonResponse
    {
        $this->authorizeManage($request);

        $tenant = $this->resolveTenant($request);
        if (! $tenant) {
            return $this->error('Empresa não selecionada.', 404);
        }

        if ($tenant->internal_regulation_path) {
            $storage->delete($tenant->internal_regulation_path);
        }

        $tenant->update([
            'internal_regulation_path' => null,
            'internal_regulation_name' => null,
            'internal_regulation_mime' => null,
            'internal_regulation_size' => null,
            'internal_regulation_uploaded_at' => null,
            'internal_regulation_uploaded_by' => null,
        ]);

        return $this->success($this->formatRegulation($tenant->fresh()), 'Regulamento interno removido.');
    }

    private function resolveTenant(Request $request): ?Tenant
    {
        $tenantId = tenant_id() ?: $request->user()?->tenant_id;
        if (! $tenantId) {
            return null;
        }

        return Tenant::query()
            ->with('internalRegulationUploadedBy:id,name')
            ->find($tenantId);
    }

    private function formatRegulation(Tenant $tenant): array
    {
        $exists = ! empty($tenant->internal_regulation_path);
        $isExternalUrl = $exists && (
            str_starts_with($tenant->internal_regulation_path, 'http://')
            || str_starts_with($tenant->internal_regulation_path, 'https://')
        );

        return [
            'exists' => $exists,
            'name' => $tenant->internal_regulation_name,
            'mime' => $tenant->internal_regulation_mime,
            'size' => $tenant->internal_regulation_size,
            'uploaded_at' => $tenant->internal_regulation_uploaded_at?->toIso8601String(),
            'uploaded_by' => $tenant->internalRegulationUploadedBy ? [
                'id' => $tenant->internalRegulationUploadedBy->id,
                'name' => $tenant->internalRegulationUploadedBy->name,
            ] : null,
            'url' => $isExternalUrl ? $tenant->internal_regulation_path : null,
            'download_path' => $exists ? 'company/internal-regulation/download' : null,
        ];
    }

    private function authorizeManage(Request $request): void
    {
        $user = $request->user();
        if (! $user) {
            abort(401);
        }

        if ($user->hasAnyRole(['super-admin', 'admin', 'hr-manager', 'manager'])) {
            return;
        }

        if ($user->can('update_setting') || $user->can('configure_setting') || $user->can('update_employee')) {
            return;
        }

        abort(403, 'Sem permissão para gerir o regulamento interno da empresa.');
    }
}
