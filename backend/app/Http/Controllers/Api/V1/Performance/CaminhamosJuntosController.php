<?php

namespace App\Http\Controllers\Api\V1\Performance;

use App\Http\Controllers\Api\V1\BaseController;
use App\Models\AnnualPerformanceBonus;
use App\Models\LoyaltyBonusRegulation;
use App\Models\PerformanceEvaluation;
use App\Services\Performance\CaminhamosJuntosBonusService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;

class CaminhamosJuntosController extends BaseController
{
    public function overview(Request $request, CaminhamosJuntosBonusService $service): JsonResponse
    {
        $this->authorize('viewAny', PerformanceEvaluation::class);

        $year = $request->integer('year', (int) now()->format('Y'));
        $departmentId = $request->filled('department_id') ? $request->integer('department_id') : null;
        $search = $request->filled('search') ? (string) $request->string('search') : null;
        $allowedDepartmentIds = $request->user()?->allowedDepartmentIds();

        $result = $service->getAnnualOverview(
            tenant_id(),
            $year,
            $departmentId,
            $search,
            $allowedDepartmentIds
        );

        return $this->success([
            'regulation' => $result['regulation'],
            'employees' => $result['employees'],
        ]);
    }

    public function enroll(Request $request): JsonResponse
    {
        $this->authorize('create', PerformanceEvaluation::class);

        $validated = $request->validate([
            'employee_ids' => ['required', 'array', 'min:1'],
            'employee_ids.*' => ['integer', \Illuminate\Validation\Rule::exists('employees', 'id')->where('tenant_id', tenant_id())],
        ]);

        $count = \App\Models\Employee::query()
            ->where('tenant_id', tenant_id())
            ->whereIn('id', $validated['employee_ids'])
            ->update([
                'caminhamos_juntos_enrolled' => true,
                'caminhamos_juntos_enrolled_at' => now(),
            ]);

        return $this->success(
            ['enrolled_count' => $count],
            "{$count} funcionário(s) adicionado(s) ao Bónus Caminhamos Juntos."
        );
    }

    public function unenroll(Request $request, \App\Models\Employee $employee): JsonResponse
    {
        $this->authorize('create', PerformanceEvaluation::class);

        if ((int) $employee->tenant_id !== (int) tenant_id()) {
            abort(404);
        }

        $employee->update([
            'caminhamos_juntos_enrolled' => false,
            'caminhamos_juntos_enrolled_at' => null,
        ]);

        return $this->success(null, 'Funcionário removido do Bónus Caminhamos Juntos.');
    }

    public function regulationsIndex(Request $request): JsonResponse
    {
        $this->authorize('viewAny', PerformanceEvaluation::class);

        $year = $request->integer('year', (int) now()->format('Y'));
        LoyaltyBonusRegulation::defaultForTenant(tenant_id(), $year);

        $regulations = LoyaltyBonusRegulation::query()
            ->where('tenant_id', tenant_id())
            ->orderByDesc('reference_year')
            ->orderByDesc('id')
            ->get();

        return $this->success($regulations);
    }

    public function regulationsStore(Request $request): JsonResponse
    {
        $this->authorize('create', PerformanceEvaluation::class);

        $data = $this->validateRegulation($request);
        $data['tenant_id'] = tenant_id();
        $data['created_by'] = $request->user()->id;

        if (! empty($data['is_active'])) {
            LoyaltyBonusRegulation::query()
                ->where('tenant_id', tenant_id())
                ->where('reference_year', $data['reference_year'])
                ->update(['is_active' => false]);
        }

        $regulation = LoyaltyBonusRegulation::query()->create($data);

        return $this->success($regulation, 'Regulamento criado com sucesso.', 201);
    }

    public function regulationsUpdate(Request $request, LoyaltyBonusRegulation $regulation): JsonResponse
    {
        $this->authorize('update', PerformanceEvaluation::class);

        $data = $this->validateRegulation($request, true);
        if (! empty($data['is_active'])) {
            LoyaltyBonusRegulation::query()
                ->where('tenant_id', tenant_id())
                ->where('reference_year', $data['reference_year'] ?? $regulation->reference_year)
                ->where('id', '!=', $regulation->id)
                ->update(['is_active' => false]);
        }

        $regulation->update($data);

        return $this->success($regulation->fresh(), 'Regulamento atualizado com sucesso.');
    }

    public function regulationsPublish(Request $request, LoyaltyBonusRegulation $regulation): JsonResponse
    {
        $this->authorize('update', PerformanceEvaluation::class);

        LoyaltyBonusRegulation::query()
            ->where('tenant_id', tenant_id())
            ->where('reference_year', $regulation->reference_year)
            ->where('id', '!=', $regulation->id)
            ->update(['is_active' => false]);

        $regulation->update([
            'is_active' => true,
            'published_at' => now(),
        ]);

        return $this->success($regulation->fresh(), 'Regulamento publicado com sucesso.');
    }

    public function preEvaluate(Request $request, CaminhamosJuntosBonusService $service): JsonResponse
    {
        $this->authorize('create', PerformanceEvaluation::class);

        $validated = $request->validate([
            'reference_year' => ['required', 'integer', 'min:2023', 'max:2100'],
            'employee_ids' => ['nullable', 'array'],
            'employee_ids.*' => ['integer'],
            'overrides' => ['nullable', 'array'],
        ]);

        try {
            $results = $service->preEvaluate(
                tenant_id(),
                (int) $validated['reference_year'],
                $request->user(),
                $validated['employee_ids'] ?? null,
                $validated['overrides'] ?? null
            );
        } catch (InvalidArgumentException $e) {
            return $this->error($e->getMessage(), 422);
        }

        return $this->success([
            'count' => $results->count(),
            'items' => $results->map(fn (AnnualPerformanceBonus $b) => $service->serializeBonus($b))->values(),
        ], 'Pré-avaliação concluída com sucesso.');
    }

    public function directorReview(
        Request $request,
        AnnualPerformanceBonus $annualBonus,
        CaminhamosJuntosBonusService $service
    ): JsonResponse {
        $this->authorize('create', PerformanceEvaluation::class);

        $validated = $request->validate([
            'company_efficiency_factor' => ['required', 'numeric', 'min:0', 'max:1'],
            'employee_annual_factor' => ['required', 'numeric', 'min:0', 'max:1'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);

        try {
            $updated = $service->directorReview(
                $annualBonus,
                (float) $validated['company_efficiency_factor'],
                (float) $validated['employee_annual_factor'],
                $request->user(),
                $validated['notes'] ?? null
            );
        } catch (InvalidArgumentException $e) {
            return $this->error($e->getMessage(), 422);
        }

        return $this->success($service->serializeBonus($updated), 'Reavaliação do Diretor-Geral registada.');
    }

    public function publish(
        Request $request,
        AnnualPerformanceBonus $annualBonus,
        CaminhamosJuntosBonusService $service
    ): JsonResponse {
        $this->authorize('create', PerformanceEvaluation::class);

        try {
            $updated = $service->publish($annualBonus, $request->user());
        } catch (InvalidArgumentException $e) {
            return $this->error($e->getMessage(), 422);
        }

        return $this->success($service->serializeBonus($updated), 'Prémio aprovado e colocado em período de observação.');
    }

    public function revoke(
        Request $request,
        AnnualPerformanceBonus $annualBonus,
        CaminhamosJuntosBonusService $service
    ): JsonResponse {
        $this->authorize('create', PerformanceEvaluation::class);

        $validated = $request->validate([
            'reason' => ['required', 'string', 'min:3', 'max:2000'],
        ]);

        try {
            $updated = $service->revoke($annualBonus, (string) $validated['reason'], $request->user());
        } catch (InvalidArgumentException $e) {
            return $this->error($e->getMessage(), 422);
        }

        return $this->success($service->serializeBonus($updated), 'Prémio revogado durante o período de observação.');
    }

    public function requestSignature(
        Request $request,
        AnnualPerformanceBonus $annualBonus,
        CaminhamosJuntosBonusService $service
    ): JsonResponse {
        $this->authorize('create', PerformanceEvaluation::class);

        try {
            $sigRequest = $service->requestConfirmationSignature($annualBonus, $request->user());
        } catch (InvalidArgumentException $e) {
            return $this->error($e->getMessage(), 422);
        }

        return $this->success([
            'signature_request_id' => $sigRequest->id,
            'uuid' => $sigRequest->uuid,
            'status' => $sigRequest->status,
        ], 'Pedido de assinatura de confirmação criado.', 201);
    }

    public function pay(
        Request $request,
        AnnualPerformanceBonus $annualBonus,
        CaminhamosJuntosBonusService $service
    ): JsonResponse {
        $this->authorize('create', PerformanceEvaluation::class);

        $validated = $request->validate([
            'payment_method' => ['required', 'in:bank_transfer,cash'],
            'paying_tenant_id' => ['nullable', 'integer', 'exists:tenants,id'],
            'payment_reference_month' => ['nullable', 'date_format:Y-m'],
            'skip_signature_check' => ['nullable', 'boolean'],
        ]);

        try {
            $updated = $service->pay(
                $annualBonus,
                (string) $validated['payment_method'],
                isset($validated['paying_tenant_id']) ? (int) $validated['paying_tenant_id'] : null,
                $validated['payment_reference_month'] ?? null,
                $request->user(),
                (bool) ($validated['skip_signature_check'] ?? false)
            );
        } catch (InvalidArgumentException $e) {
            return $this->error($e->getMessage(), 422);
        }

        return $this->success($service->serializeBonus($updated), 'Prémio pago e lançado em folha para retenção de IRT.');
    }

    /**
     * @return array<string, mixed>
     */
    private function validateRegulation(Request $request, bool $partial = false): array
    {
        $req = $partial ? 'sometimes' : 'required';

        return $request->validate([
            'reference_year' => [$req, 'integer', 'min:2023', 'max:2100'],
            'name' => [$req, 'string', 'max:150'],
            'seniority_start_date' => ['nullable', 'date'],
            'seniority_tiers' => [$req, 'array'],
            'position_factors' => [$req, 'array'],
            'monthly_weights' => [$req, 'array'],
            'evaluator_weights' => [$req, 'array'],
            'attendance_rules' => [$req, 'array'],
            'grade_thresholds' => [$req, 'array'],
            'mutual_agreement_cutoff_mmdd' => ['nullable', 'string', 'size:5'],
            'mutual_agreement_payout_rate' => ['nullable', 'numeric', 'min:0', 'max:1'],
            'payment_mmdd' => ['nullable', 'string', 'size:5'],
            'is_active' => ['nullable', 'boolean'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);
    }
}
