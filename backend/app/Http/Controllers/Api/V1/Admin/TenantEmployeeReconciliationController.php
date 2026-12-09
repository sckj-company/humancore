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
            'file' => ['required', 'file', 'mimes:xlsx,xls,csv,pdf', 'max:51200'],
        ]);

        try {
            $result = $this->reconciliationService->preview($tenant, $request->file('file'));

            return $this->success($result, 'Ficheiro analisado e comparado com sucesso.');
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
}
