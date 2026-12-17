<?php

namespace App\Services\Performance;

use App\Models\AnnualPerformanceBonus;
use App\Models\Employee;
use App\Models\EmployeeBonus;
use App\Models\EmployeeContract;
use App\Models\LoyaltyBonusRegulation;
use App\Models\PerformanceEvaluation;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class PerformanceBonusService
{
    /**
     * Compute monthly Caminhamos Juntos scores (supervisor, manager, combined, and grade A/B/C).
     *
     * @param  array{results?: numeric, quality?: numeric, attitude?: numeric}|null  $supervisorScores
     * @param  array{results?: numeric, quality?: numeric, attitude?: numeric}|null  $managerScores
     * @return array{
     *   attendance_score: float,
     *   supervisor_monthly_score: ?float,
     *   manager_monthly_score: ?float,
     *   score: float,
     *   max_score: float,
     *   percentage: float,
     *   grade: string
     * }
     */
    public function calculateMonthlyCaminhamosJuntosScores(
        float $attendanceScore,
        ?array $supervisorScores,
        ?array $managerScores,
        bool $hasVeto = false,
        ?LoyaltyBonusRegulation $regulation = null
    ): array {
        $weights = $regulation?->monthly_weights ?? LoyaltyBonusRegulation::DEFAULT_MONTHLY_WEIGHTS;
        $evalWeights = $regulation?->evaluator_weights ?? LoyaltyBonusRegulation::DEFAULT_EVALUATOR_WEIGHTS;
        $thresholds = $regulation?->grade_thresholds ?? LoyaltyBonusRegulation::DEFAULT_GRADE_THRESHOLDS;

        $wAtt = ((float) ($weights['attendance'] ?? 70)) / 100;
        $wRes = ((float) ($weights['results'] ?? 10)) / 100;
        $wQua = ((float) ($weights['quality'] ?? 10)) / 100;
        $wAtd = ((float) ($weights['attitude'] ?? 10)) / 100;

        $wSup = ((float) ($evalWeights['supervisor'] ?? 60)) / 100;
        $wMgr = ((float) ($evalWeights['manager'] ?? 40)) / 100;

        $att = max(0.0, min(100.0, $attendanceScore));

        $supMonthly = null;
        if (is_array($supervisorScores) && count($supervisorScores) > 0) {
            $sRes = max(0.0, min(100.0, (float) ($supervisorScores['results'] ?? 0)));
            $sQua = max(0.0, min(100.0, (float) ($supervisorScores['quality'] ?? 0)));
            $sAtd = max(0.0, min(100.0, (float) ($supervisorScores['attitude'] ?? 0)));
            $supMonthly = $hasVeto ? 0.0 : round(($att * $wAtt) + ($sRes * $wRes) + ($sQua * $wQua) + ($sAtd * $wAtd), 2);
        }

        $mgrMonthly = null;
        if (is_array($managerScores) && count($managerScores) > 0) {
            $mRes = max(0.0, min(100.0, (float) ($managerScores['results'] ?? 0)));
            $mQua = max(0.0, min(100.0, (float) ($managerScores['quality'] ?? 0)));
            $mAtd = max(0.0, min(100.0, (float) ($managerScores['attitude'] ?? 0)));
            $mgrMonthly = $hasVeto ? 0.0 : round(($att * $wAtt) + ($mRes * $wRes) + ($mQua * $wQua) + ($mAtd * $wAtd), 2);
        }

        if ($hasVeto) {
            $combined = 0.0;
        } elseif ($supMonthly !== null && $mgrMonthly !== null) {
            $res = ((float) ($supervisorScores['results'] ?? 0) * $wSup) + ((float) ($managerScores['results'] ?? 0) * $wMgr);
            $qua = ((float) ($supervisorScores['quality'] ?? 0) * $wSup) + ((float) ($managerScores['quality'] ?? 0) * $wMgr);
            $atd = ((float) ($supervisorScores['attitude'] ?? 0) * $wSup) + ((float) ($managerScores['attitude'] ?? 0) * $wMgr);
            $combined = round(($att * $wAtt) + ($res * $wRes) + ($qua * $wQua) + ($atd * $wAtd), 2);
        } elseif ($supMonthly !== null) {
            $combined = $supMonthly;
        } elseif ($mgrMonthly !== null) {
            $combined = $mgrMonthly;
        } else {
            $combined = round($att * $wAtt, 2);
        }

        $combined = max(0.0, min(100.0, $combined));
        $grade = $combined >= (float) ($thresholds['A'] ?? 85)
            ? 'A'
            : ($combined >= (float) ($thresholds['B'] ?? 70) ? 'B' : 'C');

        return [
            'attendance_score' => round($att, 2),
            'supervisor_monthly_score' => $supMonthly,
            'manager_monthly_score' => $mgrMonthly,
            'score' => $combined,
            'max_score' => 100.0,
            'percentage' => $combined,
            'grade' => $grade,
        ];
    }
    /**
     * Compute normalized score and percentage (0-100%, capped at 100%).
     *
     * @param  array<string, numeric>|null  $criteria
     * @return array{score: float, max_score: float, percentage: float}
     */
    public function calculateScoreAndPercentage(?float $score, float $maxScore = 100.0, ?array $criteria = null): array
    {
        $effectiveMax = $maxScore > 0 ? $maxScore : 100.0;

        if ($score === null && is_array($criteria) && count($criteria) > 0) {
            $values = array_map('floatval', array_values($criteria));
            $score = array_sum($values) / count($values);
        }

        $score = max(0.0, min($effectiveMax, (float) ($score ?? 0.0)));
        $percentage = min(100.0, round(($score / $effectiveMax) * 100, 2));

        return [
            'score' => round($score, 2),
            'max_score' => round($effectiveMax, 2),
            'percentage' => $percentage,
        ];
    }

    /**
     * Build annual performance summary per employee for a given year.
     *
     * @param  array<int>|null  $allowedDepartmentIds
     */
    public function getAnnualSummary(
        int $tenantId,
        int $year,
        ?int $departmentId = null,
        ?string $search = null,
        ?array $allowedDepartmentIds = null
    ): Collection {
        $employees = Employee::query()
            ->where('tenant_id', $tenantId)
            ->where('status', 'active')
            ->with([
                'department:id,name',
                'position:id,title',
                'activeContract',
            ])
            ->when($allowedDepartmentIds !== null, fn ($q) => $q->whereIn('department_id', $allowedDepartmentIds))
            ->when($departmentId !== null, fn ($q) => $q->where('department_id', $departmentId))
            ->when($search !== null && $search !== '', function ($q) use ($search): void {
                $q->where(function ($qq) use ($search): void {
                    $qq->where('first_name', 'like', "%{$search}%")
                        ->orWhere('last_name', 'like', "%{$search}%")
                        ->orWhere('employee_code', 'like', "%{$search}%");
                });
            })
            ->orderBy('first_name')
            ->orderBy('last_name')
            ->get();

        if ($employees->isEmpty()) {
            return collect();
        }

        $employeeIds = $employees->pluck('id')->all();

        $monthlyEvaluations = PerformanceEvaluation::query()
            ->where('tenant_id', $tenantId)
            ->whereNotNull('employee_id')
            ->whereIn('employee_id', $employeeIds)
            ->where('cycle', 'monthly')
            ->where('reference_year', $year)
            ->get()
            ->groupBy('employee_id');

        $annualBonuses = AnnualPerformanceBonus::query()
            ->where('tenant_id', $tenantId)
            ->whereIn('employee_id', $employeeIds)
            ->where('reference_year', $year)
            ->get()
            ->keyBy('employee_id');

        return $employees->map(function (Employee $employee) use ($monthlyEvaluations, $annualBonuses, $year) {
            $evals = $monthlyEvaluations->get($employee->id, collect());
            $months = [];
            $approvedPercentages = [];
            $pendingCount = 0;

            foreach ($evals as $eval) {
                $monthKey = $eval->reference_month
                    ? substr($eval->reference_month, 5, 2)
                    : null;

                if ($monthKey === null || $monthKey === '') {
                    continue;
                }

                $pct = $eval->percentage !== null
                    ? (float) $eval->percentage
                    : $this->calculateScoreAndPercentage((float) $eval->score, (float) ($eval->max_score ?: 100))['percentage'];

                $months[$monthKey] = [
                    'id' => $eval->id,
                    'score' => (float) $eval->score,
                    'percentage' => $pct,
                    'status' => $eval->status,
                ];

                if ($eval->status === 'approved') {
                    $approvedPercentages[] = $pct;
                } elseif (in_array($eval->status, ['draft', 'submitted'], true)) {
                    $pendingCount++;
                }
            }

            $monthsEvaluated = count($approvedPercentages);
            $averagePercentage = $monthsEvaluated > 0
                ? min(100.0, round(array_sum($approvedPercentages) / $monthsEvaluated, 2))
                : 0.0;

            $contract = $employee->activeContract;
            $annualBonusTarget = $contract && $contract->annual_bonus_target !== null
                ? (float) $contract->annual_bonus_target
                : 0.0;

            $projectedAmount = round($annualBonusTarget * ($averagePercentage / 100), 2);
            $savedBonus = $annualBonuses->get($employee->id);

            return [
                'employee_id' => $employee->id,
                'employee_code' => $employee->employee_code,
                'full_name' => $employee->full_name,
                'department' => $employee->department?->name,
                'position' => $employee->position?->title,
                'reference_year' => $year,
                'months' => $months,
                'months_evaluated' => $monthsEvaluated,
                'pending_months' => $pendingCount,
                'average_percentage' => $averagePercentage,
                'annual_bonus_target' => $annualBonusTarget,
                'projected_amount' => $projectedAmount,
                'annual_bonus' => $savedBonus ? [
                    'id' => $savedBonus->id,
                    'status' => $savedBonus->status,
                    'status_label' => $savedBonus->status_label,
                    'average_percentage' => (float) $savedBonus->average_percentage,
                    'annual_bonus_target' => (float) $savedBonus->annual_bonus_target,
                    'calculated_amount' => (float) $savedBonus->calculated_amount,
                    'payment_reference_month' => $savedBonus->payment_reference_month,
                    'employee_bonus_id' => $savedBonus->employee_bonus_id,
                    'approved_at' => $savedBonus->approved_at?->toIso8601String(),
                ] : null,
            ];
        })->values();
    }

    /**
     * Calculate and persist (draft) the annual performance bonus for an employee.
     */
    public function calculateAndSaveAnnualBonus(
        int $tenantId,
        int $employeeId,
        int $year,
        ?float $overrideTarget = null,
        ?string $paymentMonth = null,
        ?string $notes = null
    ): AnnualPerformanceBonus {
        $employee = Employee::query()
            ->where('tenant_id', $tenantId)
            ->with('activeContract')
            ->findOrFail($employeeId);

        $contract = $employee->activeContract
            ?? EmployeeContract::query()
                ->where('employee_id', $employee->id)
                ->orderByDesc('start_date')
                ->first();

        $approvedEvals = PerformanceEvaluation::query()
            ->where('tenant_id', $tenantId)
            ->where('employee_id', $employee->id)
            ->where('cycle', 'monthly')
            ->where('reference_year', $year)
            ->where('status', 'approved')
            ->get();

        $monthsEvaluated = $approvedEvals->count();
        if ($monthsEvaluated === 0) {
            throw new InvalidArgumentException('O colaborador não possui avaliações mensais aprovadas neste ano.');
        }

        $percentages = $approvedEvals->map(function (PerformanceEvaluation $eval): float {
            if ($eval->percentage !== null) {
                return min(100.0, max(0.0, (float) $eval->percentage));
            }

            return $this->calculateScoreAndPercentage(
                (float) $eval->score,
                (float) ($eval->max_score ?: 100)
            )['percentage'];
        });

        $averagePercentage = min(100.0, round($percentages->avg(), 2));
        $target = $overrideTarget !== null
            ? max(0.0, $overrideTarget)
            : (float) ($contract?->annual_bonus_target ?? 0.0);

        if ($target <= 0) {
            throw new InvalidArgumentException('O valor base de bónus anual não está definido no contrato do colaborador.');
        }

        $calculatedAmount = round($target * ($averagePercentage / 100), 2);
        $effectivePaymentMonth = $paymentMonth ?: sprintf('%04d-12', $year);

        $existing = AnnualPerformanceBonus::query()
            ->where('tenant_id', $tenantId)
            ->where('employee_id', $employee->id)
            ->where('reference_year', $year)
            ->first();

        if ($existing && in_array($existing->status, ['approved', 'paid'], true)) {
            throw new InvalidArgumentException('O bónus anual deste colaborador para este ano já foi aprovado.');
        }

        $payload = [
            'tenant_id' => $tenantId,
            'employee_id' => $employee->id,
            'employee_contract_id' => $contract?->id,
            'reference_year' => $year,
            'months_evaluated' => $monthsEvaluated,
            'average_percentage' => $averagePercentage,
            'annual_bonus_target' => round($target, 2),
            'calculated_amount' => $calculatedAmount,
            'payment_reference_month' => $effectivePaymentMonth,
            'status' => 'draft',
            'notes' => $notes,
        ];

        if ($existing) {
            $existing->update($payload);

            return $existing->fresh();
        }

        return AnnualPerformanceBonus::query()->create($payload);
    }

    /**
     * Approve annual performance bonus and create the corresponding EmployeeBonus for payroll.
     */
    public function approveAndGenerateEmployeeBonus(
        AnnualPerformanceBonus $annualBonus,
        ?string $paymentMonth,
        User $approver
    ): AnnualPerformanceBonus {
        if ($annualBonus->status === 'approved' || $annualBonus->status === 'paid') {
            throw new InvalidArgumentException('Este bónus anual já foi aprovado.');
        }

        $effectiveMonth = $paymentMonth ?: ($annualBonus->payment_reference_month ?: sprintf('%04d-12', $annualBonus->reference_year));

        return DB::transaction(function () use ($annualBonus, $effectiveMonth, $approver): AnnualPerformanceBonus {
            $employeeBonus = EmployeeBonus::query()->create([
                'tenant_id' => $annualBonus->tenant_id,
                'employee_id' => $annualBonus->employee_id,
                'bonus_type' => 'performance',
                'name' => sprintf('Bónus de Desempenho Anual %d (%.2f%%)', $annualBonus->reference_year, (float) $annualBonus->average_percentage),
                'amount' => round((float) $annualBonus->calculated_amount, 2),
                'reference_month' => $effectiveMonth,
                'effective_date' => now()->toDateString(),
                'is_recurring' => false,
                'is_taxable' => true,
                'status' => 'active',
                'notes' => sprintf(
                    'Gerado automaticamente da avaliação anual %d: %d meses avaliados, média %.2f%% sobre base de %.2f.',
                    $annualBonus->reference_year,
                    $annualBonus->months_evaluated,
                    (float) $annualBonus->average_percentage,
                    (float) $annualBonus->annual_bonus_target
                ),
                'approved_by' => $approver->id,
                'approved_at' => now(),
            ]);

            $annualBonus->update([
                'employee_bonus_id' => $employeeBonus->id,
                'payment_reference_month' => $effectiveMonth,
                'status' => 'approved',
                'approved_by' => $approver->id,
                'approved_at' => now(),
            ]);

            return $annualBonus->fresh(['employee', 'employeeBonus', 'approver']);
        });
    }
}
