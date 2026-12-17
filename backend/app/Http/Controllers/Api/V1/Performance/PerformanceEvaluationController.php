<?php

namespace App\Http\Controllers\Api\V1\Performance;

use App\Http\Controllers\Api\V1\BaseController;
use App\Http\Requests\V1\Performance\StorePerformanceEvaluationRequest;
use App\Http\Requests\V1\Performance\UpdatePerformanceEvaluationRequest;
use App\Http\Resources\V1\PerformanceEvaluationResource;
use App\Models\AnnualPerformanceBonus;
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

        $evaluations = PerformanceEvaluation::query()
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
            $cj = $service->calculateMonthlyCaminhamosJuntosScores(
                (float) ($data['attendance_score'] ?? 100),
                $data['supervisor_scores'] ?? null,
                $data['manager_scores'] ?? null,
                (bool) ($data['has_disciplinary_veto'] ?? false)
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

        $data = $request->validated();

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

            $cj = $service->calculateMonthlyCaminhamosJuntosScores($attScore, $supScores, $mgrScores, $hasVeto);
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
        $this->authorize('update', $evaluation);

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
        $this->authorize('update', $evaluation);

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
