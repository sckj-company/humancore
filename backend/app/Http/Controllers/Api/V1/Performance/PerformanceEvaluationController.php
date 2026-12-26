<?php

namespace App\Http\Controllers\Api\V1\Performance;

use App\Http\Controllers\Api\V1\BaseController;
use App\Http\Requests\V1\Performance\StorePerformanceEvaluationRequest;
use App\Http\Requests\V1\Performance\UpdatePerformanceEvaluationRequest;
use App\Http\Resources\V1\PerformanceEvaluationResource;
use App\Models\AnnualPerformanceBonus;
use App\Models\LoyaltyBonusRegulation;
use App\Models\PerformanceEvaluation;
use App\Services\Performance\MonthlyAttendanceScoringService;
use App\Services\Performance\PerformanceBonusService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use InvalidArgumentException;

class PerformanceEvaluationController extends BaseController
{
    public function index(Request $request): JsonResponse
    {
        $this->authorize('viewAny', PerformanceEvaluation::class);
        $allowedDepartmentIds = $request->user()?->allowedDepartmentIds();

        $evaluations = PerformanceEvaluation::query()
            ->when($allowedDepartmentIds !== null, function ($q) use ($allowedDepartmentIds): void {
                $q->where(function ($sub) use ($allowedDepartmentIds): void {
                    $sub->whereIn('department_id', $allowedDepartmentIds)
                        ->orWhereHas('employee', fn ($e) => $e->whereIn('department_id', $allowedDepartmentIds));
                });
            })
            ->with([
                'employee:id,first_name,last_name,employee_code',
                'department:id,name',
                'position:id,title',
                'evaluator:id,name',
                'approver:id,name',
            ])
            ->when($request->filled('search'), function ($q) use ($request) {
                $term = $request->string('search');
                $q->where(function ($qq) use ($term) {
                    $qq->where('period', 'like', "%{$term}%")
                        ->orWhere('comments', 'like', "%{$term}%")
                        ->orWhereHas('employee', function ($eq) use ($term) {
                            $eq->where('first_name', 'like', "%{$term}%")
                                ->orWhere('last_name', 'like', "%{$term}%")
                                ->orWhere('employee_code', 'like', "%{$term}%");
                        })
                        ->orWhereHas('department', fn ($dq) => $dq->where('name', 'like', "%{$term}%"))
                        ->orWhereHas('position', fn ($pq) => $pq->where('title', 'like', "%{$term}%"));
                });
            })
            ->when($request->filled('target_type'), fn ($q) => $q->where('target_type', $request->string('target_type')))
            ->when($request->filled('department_id'), fn ($q) => $q->where('department_id', $request->integer('department_id')))
            ->when($request->filled('position_id'), fn ($q) => $q->where('position_id', $request->integer('position_id')))
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->string('status')))
            ->when($request->filled('cycle'), fn ($q) => $q->where('cycle', $request->string('cycle')))
            ->when($request->filled('reference_year'), fn ($q) => $q->where('reference_year', $request->integer('reference_year')))
            ->when($request->filled('reference_month'), fn ($q) => $q->where('reference_month', $request->string('reference_month')))
            ->when($request->filled('employee_id'), fn ($q) => $q->where('employee_id', $request->integer('employee_id')))
            ->orderBy($request->string('sort_by', 'period_end'), $request->string('sort_dir', 'desc'))
            ->paginate($request->integer('per_page', 15));

        return $this->paginated(PerformanceEvaluationResource::collection($evaluations));
    }

    public function store(StorePerformanceEvaluationRequest $request, PerformanceBonusService $service): JsonResponse
    {
        $this->authorize('create', PerformanceEvaluation::class);

        $data = $request->validated();
        $targetType = $data['target_type'] ?? 'employee';
        $data['tenant_id'] = tenant_id();
        $data['target_type'] = $targetType;
        $data['employee_id'] = $targetType === 'employee' ? ($data['employee_id'] ?? null) : null;
        $data['department_id'] = $targetType === 'department' ? ($data['department_id'] ?? null) : null;
        $data['position_id'] = $targetType === 'position' ? ($data['position_id'] ?? null) : null;
        $data['evaluator_id'] = $data['evaluator_id'] ?? $request->user()->id;
        $data['status'] = $data['status'] ?? 'draft';
        $data['cycle'] = $data['cycle'] ?? 'annual';

        if ($data['cycle'] === 'monthly') {
            $refMonth = $data['reference_month'] ?? (preg_match('/^\d{4}-\d{2}$/', $data['period']) ? $data['period'] : null);
            if ($refMonth !== null) {
                $data['reference_month'] = $refMonth;
                $data['reference_year'] = $data['reference_year'] ?? (int) substr($refMonth, 0, 4);

                $targetCol = match ($targetType) {
                    'department' => 'department_id',
                    'position' => 'position_id',
                    default => 'employee_id',
                };
                $targetId = $data[$targetCol];

                $exists = PerformanceEvaluation::query()
                    ->where('tenant_id', tenant_id())
                    ->where('target_type', $targetType)
                    ->where($targetCol, $targetId)
                    ->where('cycle', 'monthly')
                    ->where('reference_month', $refMonth)
                    ->where('status', '!=', 'rejected')
                    ->exists();

                if ($exists) {
                    $label = match ($targetType) {
                        'department' => 'este departamento',
                        'position' => 'este cargo',
                        default => 'este colaborador',
                    };

                    return $this->error("Já existe uma avaliação mensal para {$label} no mês {$refMonth}.", 422);
                }
            }
        } elseif (empty($data['reference_year']) && preg_match('/^(\d{4})/', $data['period'], $m)) {
            $data['reference_year'] = (int) $m[1];
        }

        if (isset($data['attendance_score']) || isset($data['supervisor_scores']) || isset($data['manager_scores'])) {
            $regYear = (int) ($data['reference_year'] ?? now()->year);
            $regulation = LoyaltyBonusRegulation::defaultForTenant((int) tenant_id(), $regYear);
            $cj = $service->calculateMonthlyCaminhamosJuntosScores(
                (float) ($data['attendance_score'] ?? 100),
                $data['supervisor_scores'] ?? null,
                $data['manager_scores'] ?? null,
                (bool) ($data['has_disciplinary_veto'] ?? false),
                $regulation
            );
            $data['attendance_score'] = $cj['attendance_score'];
            $data['supervisor_monthly_score'] = $cj['supervisor_monthly_score'];
            $data['manager_monthly_score'] = $cj['manager_monthly_score'];
            $data['score'] = $cj['score'];
            $data['max_score'] = $cj['max_score'];
            $data['percentage'] = $cj['percentage'];
            $data['grade'] = $cj['grade'];
            if (! empty($data['supervisor_scores'])) {
                $data['supervisor_id'] = $request->user()->id;
                $data['supervisor_submitted_at'] = now();
            }
            if (! empty($data['manager_scores'])) {
                $data['manager_id'] = $request->user()->id;
                $data['manager_submitted_at'] = now();
            }
        } else {
            $calc = $service->calculateScoreAndPercentage(
                isset($data['score']) ? (float) $data['score'] : null,
                (float) ($data['max_score'] ?? 100),
                $data['criteria'] ?? null,
            );
            $data['score'] = $calc['score'];
            $data['max_score'] = $calc['max_score'];
            $data['percentage'] = $calc['percentage'];
        }

        if ($data['status'] === 'submitted' && empty($data['submitted_at'])) {
            $data['submitted_at'] = now();
        }

        $evaluation = PerformanceEvaluation::query()->create($data);

        return $this->success(
            new PerformanceEvaluationResource($evaluation->load('employee', 'department', 'position', 'evaluator')),
            'Avaliação criada com sucesso.',
            201,
        );
    }

    public function show(PerformanceEvaluation $evaluation): JsonResponse
    {
        $this->authorize('view', $evaluation);

        return $this->success(new PerformanceEvaluationResource(
            $evaluation->load('employee', 'department', 'position', 'evaluator', 'approver')
        ));
    }

    public function update(UpdatePerformanceEvaluationRequest $request, PerformanceEvaluation $evaluation, PerformanceBonusService $service): JsonResponse
    {
        $this->authorize('update', $evaluation);

        $user = $request->user();
        $isFullAdmin = $user->hasAnyRole(['super-admin', 'admin']);
        $data = $request->validated();

        if (! $isFullAdmin) {
            // Bloquear autoavaliação
            $isScoringPayload = array_key_exists('supervisor_scores', $data)
                || array_key_exists('manager_scores', $data)
                || array_key_exists('attendance_score', $data)
                || array_key_exists('has_disciplinary_veto', $data);

            if ($isScoringPayload && $evaluation->employee_id && $user->employee_id && (int) $evaluation->employee_id === (int) $user->employee_id) {
                return $this->error('Não é permitido pontuar a sua própria avaliação mensal.', 403);
            }

            // Validar escopo de departamento
            $allowedDepartmentIds = $user->allowedDepartmentIds();
            if ($allowedDepartmentIds !== null && $evaluation->employee_id) {
                $empDeptId = $evaluation->employee?->department_id;
                if ($empDeptId !== null && ! in_array((int) $empDeptId, $allowedDepartmentIds, true)) {
                    return $this->error('Sem permissão para avaliar colaboradores fora dos seus departamentos permitidos.', 403);
                }
            }

            // Validar permissões granulares por bloco (Chefe, Gerente, RH)
            if (array_key_exists('supervisor_scores', $data) && ! $user->can('evaluate_performance_supervisor')) {
                return $this->error('Sem permissão para atribuir a pontuação de Chefe / Supervisor.', 403);
            }
            if (array_key_exists('manager_scores', $data) && ! $user->can('evaluate_performance_manager')) {
                return $this->error('Sem permissão para atribuir a pontuação de Gerente.', 403);
            }
            if (
                (array_key_exists('attendance_score', $data)
                    || array_key_exists('has_disciplinary_veto', $data)
                    || array_key_exists('veto_reason', $data))
                && ! $user->can('evaluate_performance_hr')
            ) {
                return $this->error('Sem permissão para editar Assiduidade / Veto Disciplinar (RH).', 403);
            }
        }

        if (
            array_key_exists('attendance_score', $data)
            || array_key_exists('supervisor_scores', $data)
            || array_key_exists('manager_scores', $data)
            || array_key_exists('has_disciplinary_veto', $data)
        ) {
            $attScore = array_key_exists('attendance_score', $data)
                ? (float) ($data['attendance_score'] ?? 100)
                : (float) ($evaluation->attendance_score ?? 100);
            $supScores = $data['supervisor_scores'] ?? $evaluation->supervisor_scores;
            $mgrScores = $data['manager_scores'] ?? $evaluation->manager_scores;
            $hasVeto = array_key_exists('has_disciplinary_veto', $data)
                ? (bool) $data['has_disciplinary_veto']
                : (bool) $evaluation->has_disciplinary_veto;

            $regYear = (int) ($data['reference_year'] ?? $evaluation->reference_year ?? now()->year);
            $regulation = LoyaltyBonusRegulation::defaultForTenant((int) ($evaluation->tenant_id ?: tenant_id()), $regYear);
            $cj = $service->calculateMonthlyCaminhamosJuntosScores($attScore, $supScores, $mgrScores, $hasVeto, $regulation);
            $data['attendance_score'] = $cj['attendance_score'];
            $data['supervisor_monthly_score'] = $cj['supervisor_monthly_score'];
            $data['manager_monthly_score'] = $cj['manager_monthly_score'];
            $data['score'] = $cj['score'];
            $data['max_score'] = $cj['max_score'];
            $data['percentage'] = $cj['percentage'];
            $data['grade'] = $cj['grade'];
            if (! empty($data['supervisor_scores'])) {
                $data['supervisor_id'] = $request->user()->id;
                $data['supervisor_submitted_at'] = now();
            }
            if (! empty($data['manager_scores'])) {
                $data['manager_id'] = $request->user()->id;
                $data['manager_submitted_at'] = now();
            }
        } elseif (array_key_exists('score', $data) || array_key_exists('max_score', $data) || array_key_exists('criteria', $data)) {
            $calc = $service->calculateScoreAndPercentage(
                array_key_exists('score', $data) ? ($data['score'] !== null ? (float) $data['score'] : null) : (float) $evaluation->score,
                (float) ($data['max_score'] ?? $evaluation->max_score ?? 100),
                $data['criteria'] ?? $evaluation->criteria,
            );
            $data['score'] = $calc['score'];
            $data['max_score'] = $calc['max_score'];
            $data['percentage'] = $calc['percentage'];
        }

        if (isset($data['status']) && $data['status'] === 'submitted' && ! $evaluation->submitted_at) {
            $data['submitted_at'] = now();
        }

        $evaluation->update($data);

        return $this->success(
            new PerformanceEvaluationResource($evaluation->fresh()->load('employee', 'department', 'position', 'evaluator', 'approver')),
            'Avaliação atualizada com sucesso.'
        );
    }

    public function monthlyAttendanceScore(Request $request, MonthlyAttendanceScoringService $service): JsonResponse
    {
        $this->authorize('viewAny', PerformanceEvaluation::class);

        $validated = $request->validate([
            'employee_id' => ['required', 'integer', Rule::exists('employees', 'id')->where('tenant_id', tenant_id())],
            'reference_month' => ['required', 'date_format:Y-m'],
        ]);

        return $this->success($service->calculateForEmployeeMonth(
            tenant_id(),
            (int) $validated['employee_id'],
            (string) $validated['reference_month']
        ));
    }

    public function destroy(PerformanceEvaluation $evaluation): JsonResponse
    {
        $this->authorize('delete', $evaluation);

        $evaluation->delete();

        return $this->success(null, 'Avaliação removida com sucesso.');
    }

    public function approve(Request $request, PerformanceEvaluation $evaluation): JsonResponse
    {
        $this->authorize('approve', $evaluation);

        if ($evaluation->status !== 'submitted') {
            return $this->error('Só avaliações submetidas podem ser aprovadas.', 422);
        }

        $evaluation->update([
            'status' => 'approved',
            'approved_at' => now(),
            'approved_by' => $request->user()->id,
        ]);

        return $this->success(
            new PerformanceEvaluationResource($evaluation->fresh()->load('employee', 'department', 'position', 'evaluator', 'approver')),
            'Avaliação aprovada com sucesso.'
        );
    }

    public function reject(Request $request, PerformanceEvaluation $evaluation): JsonResponse
    {
        $this->authorize('approve', $evaluation);

        $evaluation->update([
            'status' => 'rejected',
            'approved_by' => $request->user()->id,
            'approved_at' => now(),
        ]);

        return $this->success(
            new PerformanceEvaluationResource($evaluation->fresh()->load('employee', 'department', 'position', 'evaluator', 'approver')),
            'Avaliação rejeitada.'
        );
    }

    public function autoGenerateMonthly(
        Request $request,
        MonthlyAttendanceScoringService $attendanceService,
        PerformanceBonusService $bonusService
    ): JsonResponse {
        $this->authorize('create', PerformanceEvaluation::class);

        $data = $request->validate([
            'reference_month' => ['nullable', 'date_format:Y-m'],
        ]);

        $refMonth = $data['reference_month'] ?? now()->format('Y-m');
        $refYear = (int) substr($refMonth, 0, 4);
        $tenantId = (int) tenant_id();
        $evaluatorId = $request->user()->id;

        $employees = \App\Models\Employee::query()
            ->where('tenant_id', $tenantId)
            ->where('status', 'active')
            ->get(['id', 'first_name', 'last_name']);

        $createdCount = 0;
        $skippedCount = 0;

        $regulation = LoyaltyBonusRegulation::defaultForTenant($tenantId, $refYear);

        foreach ($employees as $employee) {
            $exists = PerformanceEvaluation::query()
                ->where('tenant_id', $tenantId)
                ->where('target_type', 'employee')
                ->where('employee_id', $employee->id)
                ->where('cycle', 'monthly')
                ->where('reference_month', $refMonth)
                ->where('status', '!=', 'rejected')
                ->exists();

            if ($exists) {
                $skippedCount++;

                continue;
            }

            $att = $attendanceService->calculateForEmployeeMonth($tenantId, (int) $employee->id, $refMonth, $regulation);
            $suggested = $att['suggested_scores'] ?? [];
            $defaultQual = [
                'results' => (float) ($suggested['results'] ?? 100),
                'quality' => (float) ($suggested['quality'] ?? 100),
                'attitude' => (float) ($suggested['attitude'] ?? 100),
            ];

            $cj = $bonusService->calculateMonthlyCaminhamosJuntosScores(
                (float) ($att['attendance_score'] ?? 100),
                $defaultQual,
                $defaultQual,
                (bool) ($att['has_disciplinary_veto'] ?? false),
                $regulation
            );

            PerformanceEvaluation::query()->create([
                'tenant_id' => $tenantId,
                'target_type' => 'employee',
                'employee_id' => $employee->id,
                'evaluator_id' => $evaluatorId,
                'period' => $refMonth,
                'reference_month' => $refMonth,
                'reference_year' => $refYear,
                'cycle' => 'monthly',
                'attendance_score' => $cj['attendance_score'],
                'attendance_breakdown' => $att['breakdown'] ?? [],
                'has_disciplinary_veto' => (bool) ($att['has_disciplinary_veto'] ?? false),
                'veto_reason' => $att['veto_reason'] ?? null,
                'supervisor_scores' => $defaultQual,
                'manager_scores' => $defaultQual,
                'supervisor_monthly_score' => $cj['supervisor_monthly_score'],
                'manager_monthly_score' => $cj['manager_monthly_score'],
                'score' => $cj['score'],
                'max_score' => $cj['max_score'],
                'percentage' => $cj['percentage'],
                'grade' => $cj['grade'],
                'status' => 'draft',
            ]);

            $createdCount++;
        }

        return $this->success(
            [
                'reference_month' => $refMonth,
                'created_count' => $createdCount,
                'skipped_count' => $skippedCount,
            ],
            "{$createdCount} avaliação(ões) mensal(is) lançada(s) automaticamente ({$skippedCount} já existente(s))."
        );
    }

    public function bulkUpdate(Request $request, PerformanceBonusService $service): JsonResponse
    {
        $user = $request->user();
        $isFullAdmin = $user->hasAnyRole(['super-admin', 'admin']);

        $canAny = $isFullAdmin
            || $user->can('update_performance')
            || $user->can('evaluate_performance_supervisor')
            || $user->can('evaluate_performance_manager')
            || $user->can('evaluate_performance_hr');

        if (! $canAny) {
            abort(403);
        }

        $data = $request->validate([
            'ids' => ['required', 'array', 'min:1'],
            'ids.*' => ['integer', Rule::exists('performance_evaluations', 'id')->where('tenant_id', tenant_id())],
            'attendance_score' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'has_disciplinary_veto' => ['nullable', 'boolean'],
            'veto_reason' => ['nullable', 'string', 'max:1000'],
            'supervisor_scores' => ['nullable', 'array'],
            'supervisor_scores.results' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'supervisor_scores.quality' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'supervisor_scores.attitude' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'manager_scores' => ['nullable', 'array'],
            'manager_scores.results' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'manager_scores.quality' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'manager_scores.attitude' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'status' => ['nullable', 'in:draft,submitted'],
        ]);

        if (! $isFullAdmin) {
            if (array_key_exists('supervisor_scores', $data) && $data['supervisor_scores'] !== null && ! $user->can('evaluate_performance_supervisor')) {
                return $this->error('Sem permissão para atribuir a pontuação de Chefe / Supervisor.', 403);
            }
            if (array_key_exists('manager_scores', $data) && $data['manager_scores'] !== null && ! $user->can('evaluate_performance_manager')) {
                return $this->error('Sem permissão para atribuir a pontuação de Gerente.', 403);
            }
            if (
                (array_key_exists('attendance_score', $data) && $data['attendance_score'] !== null
                    || array_key_exists('has_disciplinary_veto', $data) && $data['has_disciplinary_veto'] !== null
                    || array_key_exists('veto_reason', $data) && $data['veto_reason'] !== null)
                && ! $user->can('evaluate_performance_hr')
            ) {
                return $this->error('Sem permissão para editar Assiduidade / Veto Disciplinar (RH).', 403);
            }
        }

        $allowedDepartmentIds = $isFullAdmin ? null : $user->allowedDepartmentIds();

        $evaluations = PerformanceEvaluation::query()
            ->with('employee:id,department_id')
            ->where('tenant_id', tenant_id())
            ->whereIn('id', $data['ids'])
            ->get();

        $updatedCount = 0;
        $skippedCount = 0;
        $regulationsByYear = [];

        foreach ($evaluations as $evaluation) {
            if ($evaluation->status === 'approved' && ! $isFullAdmin && ! $user->can('approve_performance')) {
                $skippedCount++;

                continue;
            }

            if (! $isFullAdmin && $evaluation->employee_id && $user->employee_id && (int) $evaluation->employee_id === (int) $user->employee_id) {
                $skippedCount++;

                continue;
            }

            if ($allowedDepartmentIds !== null && $evaluation->employee_id) {
                $empDeptId = $evaluation->employee?->department_id;
                if ($empDeptId !== null && ! in_array((int) $empDeptId, $allowedDepartmentIds, true)) {
                    $skippedCount++;

                    continue;
                }
            }

            $attScore = array_key_exists('attendance_score', $data) && $data['attendance_score'] !== null
                ? (float) $data['attendance_score']
                : (float) ($evaluation->attendance_score ?? 100);
            $supScores = (! empty($data['supervisor_scores'])) ? $data['supervisor_scores'] : $evaluation->supervisor_scores;
            $mgrScores = (! empty($data['manager_scores'])) ? $data['manager_scores'] : $evaluation->manager_scores;
            $hasVeto = array_key_exists('has_disciplinary_veto', $data) && $data['has_disciplinary_veto'] !== null
                ? (bool) $data['has_disciplinary_veto']
                : (bool) $evaluation->has_disciplinary_veto;

            $regYear = (int) ($evaluation->reference_year ?? now()->year);
            $regulationsByYear[$regYear] ??= LoyaltyBonusRegulation::defaultForTenant((int) tenant_id(), $regYear);

            $cj = $service->calculateMonthlyCaminhamosJuntosScores(
                $attScore,
                $supScores,
                $mgrScores,
                $hasVeto,
                $regulationsByYear[$regYear]
            );

            $updatePayload = [
                'attendance_score' => $cj['attendance_score'],
                'has_disciplinary_veto' => $hasVeto,
                'supervisor_monthly_score' => $cj['supervisor_monthly_score'],
                'manager_monthly_score' => $cj['manager_monthly_score'],
                'score' => $cj['score'],
                'max_score' => $cj['max_score'],
                'percentage' => $cj['percentage'],
                'grade' => $cj['grade'],
            ];

            if (array_key_exists('veto_reason', $data)) {
                $updatePayload['veto_reason'] = $hasVeto ? ($data['veto_reason'] ?: $evaluation->veto_reason) : null;
            }
            if (! empty($data['supervisor_scores'])) {
                $updatePayload['supervisor_scores'] = $data['supervisor_scores'];
                $updatePayload['supervisor_id'] = $user->id;
                $updatePayload['supervisor_submitted_at'] = now();
            }
            if (! empty($data['manager_scores'])) {
                $updatePayload['manager_scores'] = $data['manager_scores'];
                $updatePayload['manager_id'] = $user->id;
                $updatePayload['manager_submitted_at'] = now();
            }
            if (! empty($data['status']) && $evaluation->status !== 'approved') {
                $updatePayload['status'] = $data['status'];
                if ($data['status'] === 'submitted' && ! $evaluation->submitted_at) {
                    $updatePayload['submitted_at'] = now();
                }
            }

            $evaluation->update($updatePayload);
            $updatedCount++;
        }

        return $this->success(
            [
                'updated_count' => $updatedCount,
                'skipped_count' => $skippedCount,
            ],
            "{$updatedCount} avaliação(ões) atualizada(s) em lote."
        );
    }

    public function bulkSubmit(Request $request): JsonResponse
    {
        $user = $request->user();
        $isFullAdmin = $user->hasAnyRole(['super-admin', 'admin']);
        $canSubmit = $isFullAdmin
            || $user->can('update_performance')
            || $user->can('evaluate_performance_supervisor')
            || $user->can('evaluate_performance_manager')
            || $user->can('evaluate_performance_hr')
            || $user->can('approve_performance');

        if (! $canSubmit) {
            abort(403);
        }

        $data = $request->validate([
            'ids' => ['required', 'array', 'min:1'],
            'ids.*' => ['integer', Rule::exists('performance_evaluations', 'id')->where('tenant_id', tenant_id())],
        ]);

        $allowedDepartmentIds = $isFullAdmin ? null : $user->allowedDepartmentIds();

        $query = PerformanceEvaluation::query()
            ->where('tenant_id', tenant_id())
            ->whereIn('id', $data['ids'])
            ->where('status', 'draft')
            ->when($allowedDepartmentIds !== null, function ($q) use ($allowedDepartmentIds): void {
                $q->where(function ($sub) use ($allowedDepartmentIds): void {
                    $sub->whereIn('department_id', $allowedDepartmentIds)
                        ->orWhereHas('employee', fn ($e) => $e->whereIn('department_id', $allowedDepartmentIds));
                });
            });

        $updated = $query->update([
            'status' => 'submitted',
            'submitted_at' => now(),
        ]);

        return $this->success(
            ['updated_count' => $updated],
            "{$updated} avaliação(ões) submetida(s) em lote."
        );
    }

    public function bulkApprove(Request $request): JsonResponse
    {
        $this->authorize('approve', PerformanceEvaluation::class);

        $data = $request->validate([
            'ids' => ['required', 'array', 'min:1'],
            'ids.*' => ['integer', Rule::exists('performance_evaluations', 'id')->where('tenant_id', tenant_id())],
        ]);

        $userId = $request->user()->id;
        $updated = PerformanceEvaluation::query()
            ->where('tenant_id', tenant_id())
            ->whereIn('id', $data['ids'])
            ->whereIn('status', ['draft', 'submitted'])
            ->update([
                'status' => 'approved',
                'submitted_at' => now(),
                'approved_at' => now(),
                'approved_by' => $userId,
            ]);

        return $this->success(
            ['updated_count' => $updated],
            "{$updated} avaliação(ões) aprovada(s) com sucesso."
        );
    }

    public function bulkReject(Request $request): JsonResponse
    {
        $this->authorize('approve', PerformanceEvaluation::class);

        $data = $request->validate([
            'ids' => ['required', 'array', 'min:1'],
            'ids.*' => ['integer', Rule::exists('performance_evaluations', 'id')->where('tenant_id', tenant_id())],
            'reason' => ['nullable', 'string', 'max:1000'],
        ]);

        $userId = $request->user()->id;
        $query = PerformanceEvaluation::query()
            ->where('tenant_id', tenant_id())
            ->whereIn('id', $data['ids'])
            ->whereIn('status', ['draft', 'submitted']);

        $records = $query->get();
        $updated = 0;
        foreach ($records as $record) {
            $payload = [
                'status' => 'rejected',
                'approved_at' => now(),
                'approved_by' => $userId,
            ];
            if (! empty($data['reason'])) {
                $existing = trim((string) ($record->comments ?? ''));
                $payload['comments'] = $existing !== ''
                    ? $existing."\n[Motivo da rejeição]: ".$data['reason']
                    : '[Motivo da rejeição]: '.$data['reason'];
            }
            $record->update($payload);
            $updated++;
        }

        return $this->success(
            ['updated_count' => $updated],
            "{$updated} avaliação(ões) rejeitada(s)."
        );
    }

    public function bulkDelete(Request $request): JsonResponse
    {
        $data = $request->validate([
            'ids' => ['required', 'array', 'min:1'],
            'ids.*' => ['integer', Rule::exists('performance_evaluations', 'id')->where('tenant_id', tenant_id())],
        ]);

        $records = PerformanceEvaluation::query()
            ->where('tenant_id', tenant_id())
            ->whereIn('id', $data['ids'])
            ->get();

        $deleted = 0;
        foreach ($records as $record) {
            $this->authorize('delete', $record);
            $record->delete();
            $deleted++;
        }

        return $this->success(
            ['deleted_count' => $deleted],
            "{$deleted} avaliação(ões) eliminada(s) com sucesso."
        );
    }

    public function pdf(Request $request, PerformanceEvaluation $evaluation): \Symfony\Component\HttpFoundation\Response
    {
        $this->authorize('view', $evaluation);

        $evaluation->load(['employee:id,first_name,last_name,employee_code', 'department:id,name', 'position:id,title', 'evaluator:id,name', 'approver:id,name']);

        $pdf = \App\Support\PdfDocument::make(
            view: 'pdf.performance-evaluation',
            data: [
                'evaluation' => $evaluation,
                'tenant' => tenant(),
                'operatorName' => $request->user()?->name ?: 'Sistema',
            ],
            paper: 'a4',
            orientation: 'portrait',
            lang: $request->input('lang'),
        );

        $period = $evaluation->reference_month ?? $evaluation->period ?? 'periodo';
        $filename = "avaliacao-{$evaluation->id}-{$period}.pdf";

        if ($request->input('disposition') === 'inline') {
            return $pdf->stream($filename);
        }

        return $pdf->download($filename);
    }

    public function listPdf(Request $request): \Symfony\Component\HttpFoundation\Response
    {
        $this->authorize('viewAny', PerformanceEvaluation::class);

        $query = PerformanceEvaluation::query()
            ->with([
                'employee:id,first_name,last_name,employee_code',
                'department:id,name',
                'position:id,title',
                'evaluator:id,name',
                'approver:id,name',
            ])
            ->when($request->filled('ids'), function ($q) use ($request) {
                $ids = is_array($request->input('ids'))
                    ? $request->input('ids')
                    : array_filter(explode(',', (string) $request->input('ids')));
                if (! empty($ids)) {
                    $q->whereIn('id', array_map('intval', $ids));
                }
            })
            ->when($request->filled('search'), function ($q) use ($request) {
                $term = $request->string('search');
                $q->where(function ($qq) use ($term) {
                    $qq->where('period', 'like', "%{$term}%")
                        ->orWhere('comments', 'like', "%{$term}%")
                        ->orWhereHas('employee', function ($eq) use ($term) {
                            $eq->where('first_name', 'like', "%{$term}%")
                                ->orWhere('last_name', 'like', "%{$term}%")
                                ->orWhere('employee_code', 'like', "%{$term}%");
                        })
                        ->orWhereHas('department', fn ($dq) => $dq->where('name', 'like', "%{$term}%"))
                        ->orWhereHas('position', fn ($pq) => $pq->where('title', 'like', "%{$term}%"));
                });
            })
            ->when($request->filled('target_type'), fn ($q) => $q->where('target_type', $request->string('target_type')))
            ->when($request->filled('department_id'), fn ($q) => $q->where('department_id', $request->integer('department_id')))
            ->when($request->filled('position_id'), fn ($q) => $q->where('position_id', $request->integer('position_id')))
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->string('status')))
            ->when($request->filled('cycle'), fn ($q) => $q->where('cycle', $request->string('cycle')))
            ->when($request->filled('reference_year'), fn ($q) => $q->where('reference_year', $request->integer('reference_year')))
            ->when($request->filled('reference_month'), fn ($q) => $q->where('reference_month', $request->string('reference_month')))
            ->when($request->filled('employee_id'), fn ($q) => $q->where('employee_id', $request->integer('employee_id')))
            ->orderByDesc('period_end');

        $evaluations = $query->get();

        $parts = [];
        if ($request->filled('reference_month')) {
            $parts[] = 'Mês: '.$request->string('reference_month');
        }
        if ($request->filled('status')) {
            $parts[] = 'Estado: '.$request->string('status');
        }
        if ($request->filled('target_type')) {
            $parts[] = 'Tipo: '.$request->string('target_type');
        }
        if ($request->filled('ids')) {
            $parts[] = 'Seleção manual ('.$evaluations->count().')';
        }

        $pdf = \App\Support\PdfDocument::make(
            view: 'pdf.performance-evaluations-list',
            data: [
                'evaluations' => $evaluations,
                'tenant' => tenant(),
                'operatorName' => $request->user()?->name ?: 'Sistema',
                'filterSummary' => implode(' · ', $parts),
            ],
            paper: 'a4',
            orientation: 'landscape',
            lang: $request->input('lang'),
        );

        $filename = 'avaliacoes-'.($request->filled('reference_month') ? $request->string('reference_month') : now()->format('Y-m-d')).'.pdf';

        if ($request->input('disposition') === 'inline') {
            return $pdf->stream($filename);
        }

        return $pdf->download($filename);
    }

    public function monthlyBulk(Request $request, PerformanceBonusService $service): JsonResponse
    {
        $this->authorize('create', PerformanceEvaluation::class);

        $targetType = $request->input('target_type', 'employee');

        $itemRule = match ($targetType) {
            'department' => ['items.*.department_id' => ['required', 'integer', Rule::exists('departments', 'id')->where('tenant_id', tenant_id())]],
            'position' => ['items.*.position_id' => ['required', 'integer', Rule::exists('positions', 'id')->where('tenant_id', tenant_id())]],
            default => ['items.*.employee_id' => ['required', 'integer', Rule::exists('employees', 'id')->where('tenant_id', tenant_id())]],
        };

        $data = $request->validate(array_merge([
            'target_type' => ['nullable', 'in:employee,department,position'],
            'reference_month' => ['required', 'date_format:Y-m'],
            'status' => ['nullable', 'in:draft,submitted,approved'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.score' => ['required', 'numeric', 'min:0', 'max:100'],
            'items.*.comments' => ['nullable', 'string', 'max:2000'],
        ], $itemRule));

        $targetType = $data['target_type'] ?? 'employee';
        $targetCol = match ($targetType) {
            'department' => 'department_id',
            'position' => 'position_id',
            default => 'employee_id',
        };

        $refMonth = $data['reference_month'];
        $refYear = (int) substr($refMonth, 0, 4);
        $targetStatus = $data['status'] ?? 'submitted';
        $userId = $request->user()->id;

        $saved = [];
        foreach ($data['items'] as $item) {
            $calc = $service->calculateScoreAndPercentage((float) $item['score'], 100.0);
            $targetId = (int) $item[$targetCol];

            $existing = PerformanceEvaluation::query()
                ->where('tenant_id', tenant_id())
                ->where('target_type', $targetType)
                ->where($targetCol, $targetId)
                ->where('cycle', 'monthly')
                ->where('reference_month', $refMonth)
                ->where('status', '!=', 'rejected')
                ->first();

            $payload = [
                'tenant_id' => tenant_id(),
                'target_type' => $targetType,
                'employee_id' => $targetType === 'employee' ? $targetId : null,
                'department_id' => $targetType === 'department' ? $targetId : null,
                'position_id' => $targetType === 'position' ? $targetId : null,
                'evaluator_id' => $userId,
                'period' => $refMonth,
                'reference_year' => $refYear,
                'reference_month' => $refMonth,
                'cycle' => 'monthly',
                'score' => $calc['score'],
                'max_score' => 100.00,
                'percentage' => $calc['percentage'],
                'comments' => $item['comments'] ?? null,
                'status' => $targetStatus,
                'submitted_at' => in_array($targetStatus, ['submitted', 'approved'], true) ? now() : null,
                'approved_at' => $targetStatus === 'approved' ? now() : null,
                'approved_by' => $targetStatus === 'approved' ? $userId : null,
            ];

            if ($existing) {
                $existing->update($payload);
                $saved[] = $existing->fresh();
            } else {
                $saved[] = PerformanceEvaluation::query()->create($payload);
            }
        }

        return $this->success(
            PerformanceEvaluationResource::collection(
                \Illuminate\Database\Eloquent\Collection::make($saved)->load('employee', 'department', 'position', 'evaluator')
            ),
            'Avaliações mensais registadas com sucesso.'
        );
    }

    public function annualSummary(Request $request, PerformanceBonusService $service): JsonResponse
    {
        $this->authorize('viewAny', PerformanceEvaluation::class);

        $year = $request->integer('year', (int) now()->format('Y'));
        $departmentId = $request->filled('department_id') ? $request->integer('department_id') : null;
        $search = $request->filled('search') ? $request->string('search')->toString() : null;
        $allowedDeptIds = $request->user()?->allowedDepartmentIds();

        $rows = $service->getAnnualSummary(
            (int) tenant_id(),
            $year,
            $departmentId,
            $search,
            $allowedDeptIds
        );

        return $this->success($rows);
    }

    public function calculateAnnualBonus(Request $request, PerformanceBonusService $service): JsonResponse
    {
        $this->authorize('create', PerformanceEvaluation::class);

        $data = $request->validate([
            'employee_id' => ['required', 'integer', Rule::exists('employees', 'id')->where('tenant_id', tenant_id())],
            'reference_year' => ['required', 'integer', 'min:2000', 'max:2100'],
            'annual_bonus_target' => ['nullable', 'numeric', 'min:0'],
            'payment_reference_month' => ['nullable', 'date_format:Y-m'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);

        try {
            $annualBonus = $service->calculateAndSaveAnnualBonus(
                (int) tenant_id(),
                (int) $data['employee_id'],
                (int) $data['reference_year'],
                isset($data['annual_bonus_target']) ? (float) $data['annual_bonus_target'] : null,
                $data['payment_reference_month'] ?? null,
                $data['notes'] ?? null,
            );
        } catch (InvalidArgumentException $e) {
            return $this->error($e->getMessage(), 422);
        }

        return $this->success($annualBonus->load('employee:id,first_name,last_name,employee_code'), 'Bónus anual calculado com sucesso.');
    }

    public function approveAnnualBonus(Request $request, AnnualPerformanceBonus $annualBonus, PerformanceBonusService $service): JsonResponse
    {
        $this->authorize('create', PerformanceEvaluation::class);

        $data = $request->validate([
            'payment_reference_month' => ['nullable', 'date_format:Y-m'],
        ]);

        try {
            $approved = $service->approveAndGenerateEmployeeBonus(
                $annualBonus,
                $data['payment_reference_month'] ?? null,
                $request->user()
            );
        } catch (InvalidArgumentException $e) {
            return $this->error($e->getMessage(), 422);
        }

        return $this->success($approved, 'Bónus anual aprovado e enviado para Bónus de Desempenho.');
    }
}
