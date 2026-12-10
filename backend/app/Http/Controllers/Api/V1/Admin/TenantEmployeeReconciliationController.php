<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Api\V1\BaseController;
use App\Models\Tenant;
use App\Services\Employee\EmployeeReconciliationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class TenantEmployeeReconciliationController extends BaseController
{
    public function __construct(
        protected EmployeeReconciliationService $reconciliationService
    ) {}

    /**
     * Analisa um ficheiro PDF ou Excel/CSV e devolve a pré-visualização de conciliação (antes vs depois).
     */
    public function preview(Request $request, Tenant $tenant): JsonResponse
    {
        $this->authorize('update', $tenant);
        if (! $request->user()->canAccessTenant($tenant->id)) {
            return $this->error('Sem permissão para aceder à empresa solicitada.', 403);
        }

        $request->validate([
            'file' => ['required_without:files', 'nullable', 'file', 'mimes:xlsx,xls,csv,pdf', 'max:51200'],
            'files' => ['required_without:file', 'nullable', 'array', 'min:1', 'max:20'],
            'files.*' => ['required', 'file', 'mimes:xlsx,xls,csv,pdf', 'max:51200'],
        ]);

        $uploadedFiles = $request->file('files');
        if (! is_array($uploadedFiles) || $uploadedFiles === []) {
            $single = $request->file('file');
            $uploadedFiles = $single ? [$single] : [];
        }

        try {
            $result = $this->reconciliationService->previewFiles($tenant, $uploadedFiles);

            return $this->success($result, 'Ficheiro(s) analisado(s) e comparado(s) com sucesso.');
        } catch (\Throwable $e) {
            return $this->error('Erro ao analisar o ficheiro: '.$e->getMessage(), 422);
        }
    }

    /**
     * Persiste as alterações de dados dos funcionários confirmadas/editadas pelo utilizador.
     */
    public function apply(Request $request, Tenant $tenant): JsonResponse
    {
        $this->authorize('update', $tenant);
        if (! $request->user()->canAccessTenant($tenant->id)) {
            return $this->error('Sem permissão para aceder à empresa solicitada.', 403);
        }

        $validated = $request->validate([
            'updates' => ['required', 'array', 'min:1'],
            'updates.*.employee_id' => ['required', 'integer', 'min:1'],
            'updates.*.fields' => ['required', 'array'],
        ]);

        try {
            $result = $this->reconciliationService->apply($tenant, $validated['updates']);

            return $this->success($result, 'Conciliação aplicada com sucesso.');
        } catch (\Throwable $e) {
            return $this->error('Erro ao persistir as alterações: '.$e->getMessage(), 422);
        }
    }

    /**
     * Analisa múltiplos ficheiros (PDF ou Excel/CSV) em lote e devolve a pré-visualização agrupada por empresa.
     */
    public function batchPreview(Request $request): JsonResponse
    {
        $this->authorize('viewAny', Tenant::class);
        if (! $request->user()->can('update_tenant')) {
            return $this->error('Sem permissão para conciliar dados de empresas.', 403);
        }

        $validated = $request->validate([
            'files' => ['required', 'array', 'min:1', 'max:50'],
            'files.*' => ['required', 'file', 'mimes:xlsx,xls,csv,pdf', 'max:51200'],
            'tenant_ids' => ['nullable', 'array'],
            'tenant_ids.*' => ['nullable', 'integer', 'min:1'],
        ]);

        $accessibleTenants = Tenant::query()
            ->orderBy('name')
            ->get()
            ->filter(fn (Tenant $t): bool => $request->user()->canAccessTenant($t->id))
            ->values();

        $files = $request->file('files', []);
        $explicitTenantIds = $validated['tenant_ids'] ?? [];
        $results = [];
        $groupedByTenant = [];

        foreach ($files as $idx => $file) {
            $filename = $file->getClientOriginalName();
            $explicitTenantId = isset($explicitTenantIds[$idx]) && $explicitTenantIds[$idx] !== null && $explicitTenantIds[$idx] !== ''
                ? (int) $explicitTenantIds[$idx]
                : null;

            try {
                $tenant = null;
                $autoDetected = false;

                if ($explicitTenantId !== null) {
                    $tenant = $accessibleTenants->firstWhere('id', $explicitTenantId)
                        ?? Tenant::query()->find($explicitTenantId);

                    if (! $tenant || ! $request->user()->canAccessTenant($tenant->id)) {
                        $results[] = [
                            'file_index' => $idx,
                            'filename' => $filename,
                            'status' => 'error',
                            'auto_detected' => false,
                            'error' => 'Empresa selecionada não encontrada ou sem permissão de acesso.',
                        ];
                        continue;
                    }
                    $this->authorize('update', $tenant);
                } else {
                    $tenant = $this->reconciliationService->detectTenantForFile($file, $accessibleTenants);
                    $autoDetected = $tenant !== null;
                }

                if (! $tenant) {
                    $results[] = [
                        'file_index' => $idx,
                        'filename' => $filename,
                        'status' => 'needs_tenant',
                        'auto_detected' => false,
                        'error' => 'Não foi possível identificar a empresa automaticamente. Selecione a empresa manualmente.',
                    ];
                    continue;
                }

                if (! isset($groupedByTenant[$tenant->id])) {
                    $groupedByTenant[$tenant->id] = [
                        'first_idx' => $idx,
                        'tenant' => $tenant,
                        'files' => [],
                        'filenames' => [],
                        'auto_detected' => $autoDetected,
                    ];
                }
                $groupedByTenant[$tenant->id]['files'][] = $file;
                $groupedByTenant[$tenant->id]['filenames'][] = $filename;
                if (! $autoDetected) {
                    $groupedByTenant[$tenant->id]['auto_detected'] = false;
                }
            } catch (\Throwable $e) {
                $results[] = [
                    'file_index' => $idx,
                    'filename' => $filename,
                    'status' => 'error',
                    'auto_detected' => false,
                    'error' => $e->getMessage(),
                ];
            }
        }

        foreach ($groupedByTenant as $group) {
            try {
                $preview = $this->reconciliationService->previewFiles($group['tenant'], $group['files']);
                $results[] = array_merge($preview, [
                    'file_index' => $group['first_idx'],
                    'filename' => implode(' + ', $group['filenames']),
                    'status' => 'ready',
                    'auto_detected' => $group['auto_detected'],
                ]);
            } catch (\Throwable $e) {
                $results[] = [
                    'file_index' => $group['first_idx'],
                    'filename' => implode(' + ', $group['filenames']),
                    'status' => 'error',
                    'auto_detected' => false,
                    'error' => $e->getMessage(),
                ];
            }
        }

        usort($results, static fn (array $a, array $b): int => ($a['file_index'] ?? 0) <=> ($b['file_index'] ?? 0));

        return $this->success([
            'results' => $results,
            'tenants' => $accessibleTenants->map(fn (Tenant $t): array => [
                'id' => $t->id,
                'name' => $t->name,
                'tax_id' => $t->tax_id,
                'inss_number' => $t->inss_number,
            ])->values()->all(),
        ], 'Ficheiros analisados em lote com sucesso.');
    }

    /**
     * Persiste as atualizações de conciliação em lote para várias empresas de uma só vez.
     */
    public function batchApply(Request $request): JsonResponse
    {
        $this->authorize('viewAny', Tenant::class);

        $validated = $request->validate([
            'companies' => ['required', 'array', 'min:1'],
            'companies.*.tenant_id' => ['required', 'integer', 'min:1'],
            'companies.*.updates' => ['required', 'array', 'min:1'],
            'companies.*.updates.*.employee_id' => ['required', 'integer', 'min:1'],
            'companies.*.updates.*.fields' => ['required', 'array'],
        ]);

        $companyResults = [];
        $totalUpdated = 0;
        $totalSkipped = 0;
        $totalErrors = 0;

        foreach ($validated['companies'] as $companyInput) {
            $tenantId = (int) $companyInput['tenant_id'];
            $tenant = Tenant::query()->find($tenantId);

            if (! $tenant || ! $request->user()->canAccessTenant($tenant->id)) {
                $totalErrors++;
                $companyResults[] = [
                    'tenant_id' => $tenantId,
                    'tenant_name' => $tenant?->name ?? "#{$tenantId}",
                    'updated_count' => 0,
                    'skipped_count' => 0,
                    'errors' => [['message' => 'Empresa não encontrada ou sem permissão de acesso.']],
                ];
                continue;
            }

            $this->authorize('update', $tenant);

            try {
                $res = $this->reconciliationService->apply($tenant, $companyInput['updates']);
                $totalUpdated += (int) ($res['updated_count'] ?? 0);
                $totalSkipped += (int) ($res['skipped_count'] ?? 0);
                $totalErrors += count($res['errors'] ?? []);
                $companyResults[] = array_merge($res, [
                    'tenant_id' => $tenant->id,
                    'tenant_name' => $tenant->name,
                ]);
            } catch (\Throwable $e) {
                $totalErrors++;
                $companyResults[] = [
                    'tenant_id' => $tenant->id,
                    'tenant_name' => $tenant->name,
                    'updated_count' => 0,
                    'skipped_count' => 0,
                    'errors' => [['message' => $e->getMessage()]],
                ];
            }
        }

        return $this->success([
            'total_companies' => count($companyResults),
            'total_updated_count' => $totalUpdated,
            'total_skipped_count' => $totalSkipped,
            'total_errors' => $totalErrors,
            'results' => $companyResults,
        ], 'Conciliação em lote aplicada com sucesso.');
    }
}
