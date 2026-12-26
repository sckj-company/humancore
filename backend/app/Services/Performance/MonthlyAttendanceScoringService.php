<?php

namespace App\Services\Performance;

use App\Models\AttendanceRecord;
use App\Models\Deduction;
use App\Models\EmployeeBonus;
use App\Models\EmployeeEducation;
use App\Models\LeaveRequest;
use App\Models\LoyaltyBonusRegulation;
use App\Models\WorkdaySwapRequest;
use Carbon\Carbon;

class MonthlyAttendanceScoringService
{
    /**
     * Calculate the monthly attendance score (0-100) and full journey summary for an employee.
     *
     * @return array{
     *   attendance_score: float,
     *   has_disciplinary_veto: bool,
     *   veto_reason: ?string,
     *   grace_used: bool,
     *   breakdown: array<int, array<string, mixed>>,
     *   journey_summary: array<string, mixed>,
     *   occurrences: array<int, array<string, mixed>>,
     *   suggested_scores: array<string, mixed>
     * }
     */
    public function calculateForEmployeeMonth(
        int $tenantId,
        int $employeeId,
        string $referenceMonth,
        ?LoyaltyBonusRegulation $regulation = null
    ): array {
        $year = (int) substr($referenceMonth, 0, 4);
        $regulation ??= LoyaltyBonusRegulation::defaultForTenant($tenantId, $year);
        $rules = array_merge(
            LoyaltyBonusRegulation::DEFAULT_ATTENDANCE_RULES,
            $regulation->attendance_rules ?? []
        );

        $graceLimit = (int) ($rules['grace_count'] ?? 1);
        $graceMaxMinutes = (int) ($rules['grace_max_minutes'] ?? 30);
        $latePenalty = (float) ($rules['late_penalty'] ?? 20);
        $earlyLeavePenalty = (float) ($rules['early_leave_penalty'] ?? 20);
        $anticipatedPenalty = (float) ($rules['anticipated_leave_penalty'] ?? 20);
        $retroactivePenalty = (float) ($rules['retroactive_leave_penalty'] ?? 25);
        $vetoPenalty = (float) ($rules['unexcused_veto_penalty'] ?? 100);

        $monthStart = Carbon::createFromFormat('Y-m', $referenceMonth)->startOfMonth();
        $monthEnd = $monthStart->copy()->endOfMonth();

        $approvedLeaves = LeaveRequest::query()
            ->where('tenant_id', $tenantId)
            ->where('employee_id', $employeeId)
            ->where('status', 'approved')
            ->whereDate('start_date', '<=', $monthEnd->toDateString())
            ->whereDate('end_date', '>=', $monthStart->toDateString())
            ->with('leaveType:id,name')
            ->orderBy('start_date')
            ->get();

        $protectedDates = [];
        $coveredAbsenceDates = [];
        $approvedSwaps = WorkdaySwapRequest::query()
            ->where('tenant_id', $tenantId)
            ->where('employee_id', $employeeId)
            ->where('status', 'approved')
            ->whereDate('original_work_date', '>=', $monthStart->toDateString())
            ->whereDate('original_work_date', '<=', $monthEnd->toDateString())
            ->get(['original_work_date', 'compensation_date']);

        foreach ($approvedSwaps as $swap) {
            if ($swap->original_work_date) {
                $coveredAbsenceDates[$swap->original_work_date->toDateString()] = true;
            }
        }
        $breakdown = [];
        $occurrences = [];
        $score = 100.0;
        $hasVeto = false;
        $vetoReason = null;

        $anticipatedLeaves = 0;
        $unanticipatedLeaves = 0;
        $protectedLegalLeaves = 0;
        $vacationDayOffLeaves = 0;
        $totalLeaveDays = 0.0;

        foreach ($approvedLeaves as $leave) {
            $isProtected = $this->isProtectedLegalLeave($leave);
            $cursor = $leave->start_date->copy()->max($monthStart);
            $limit = $leave->end_date->copy()->min($monthEnd);

            while ($cursor->lte($limit)) {
                $dateKey = $cursor->toDateString();
                $coveredAbsenceDates[$dateKey] = true;
                if ($isProtected) {
                    $protectedDates[$dateKey] = true;
                }
                $cursor->addDay();
            }

            $totalLeaveDays += (float) ($leave->total_days ?? 0);

            if ($isProtected) {
                $protectedLegalLeaves++;
                $breakdown[] = [
                    'date' => $leave->start_date->toDateString(),
                    'type' => 'protected_leave',
                    'label' => 'Licença legal protegida (maternidade / acidente de trabalho)',
                    'penalty' => 0,
                    'grace_applied' => false,
                ];
                $occurrences[] = [
                    'date' => $leave->start_date->toDateString(),
                    'category' => 'leave',
                    'severity' => 'neutral',
                    'label' => 'Licença legal protegida',
                    'details' => $leave->leaveType?->name ?? 'Maternidade / Acidente de trabalho',
                    'impact_percentage' => 0,
                ];

                continue;
            }

            // Vacation / day off do not penalize attendance
            if (in_array($leave->occurrence_type, ['vacation', 'day_off'], true)) {
                $vacationDayOffLeaves++;
                $occurrences[] = [
                    'date' => $leave->start_date->toDateString(),
                    'category' => 'leave',
                    'severity' => 'neutral',
                    'label' => $leave->occurrence_type === 'vacation' ? 'Férias' : 'Folga',
                    'details' => $leave->leaveType?->name ?? $leave->occurrence_type,
                    'impact_percentage' => 0,
                ];

                continue;
            }

            if ($leave->notice_type === 'unanticipated') {
                $unanticipatedLeaves++;
                $score -= $retroactivePenalty;
                $breakdown[] = [
                    'date' => $leave->start_date->toDateString(),
                    'type' => 'retroactive_leave',
                    'label' => 'Justificação tardia / licença posterior',
                    'penalty' => -$retroactivePenalty,
                    'grace_applied' => false,
                ];
                $occurrences[] = [
                    'date' => $leave->start_date->toDateString(),
                    'category' => 'leave',
                    'severity' => 'warning',
                    'label' => 'Justificação tardia / licença posterior',
                    'details' => $leave->reason ?: ($leave->leaveType?->name ?? 'Ausência não antecipada'),
                    'impact_percentage' => -$retroactivePenalty,
                ];
            } else {
                $anticipatedLeaves++;
                $score -= $anticipatedPenalty;
                $breakdown[] = [
                    'date' => $leave->start_date->toDateString(),
                    'type' => 'anticipated_leave',
                    'label' => 'Licença prévia / ausência comunicada',
                    'penalty' => -$anticipatedPenalty,
                    'grace_applied' => false,
                ];
                $occurrences[] = [
                    'date' => $leave->start_date->toDateString(),
                    'category' => 'leave',
                    'severity' => 'warning',
                    'label' => 'Licença prévia / ausência comunicada',
                    'details' => $leave->reason ?: ($leave->leaveType?->name ?? 'Ausência comunicada'),
                    'impact_percentage' => -$anticipatedPenalty,
                ];
            }
        }

        $records = AttendanceRecord::query()
            ->where('tenant_id', $tenantId)
            ->where('employee_id', $employeeId)
            ->whereBetween('date', [$monthStart->toDateString(), $monthEnd->toDateString()])
            ->orderBy('date')
            ->get();

        $graceCountUsed = 0;
        $presentDays = 0;
        $lateCount = 0;
        $lateMinutesTotal = 0;
        $earlyLeaveCount = 0;
        $unexcusedAbsencesCount = 0;
        $overtimeMinutesTotal = 0;
        $totalWorkedMinutes = 0;

        foreach ($records as $record) {
            $dateStr = $record->date?->toDateString() ?? '';
            $overtimeMinutesTotal += (int) ($record->overtime_minutes ?? 0);
            $totalWorkedMinutes += $this->parseWorkedMinutes($record->total_worked);

            if (in_array($record->status, ['present', 'late', 'early_leave', 'left_early', 'half_day'], true)) {
                $presentDays++;
            }

            if ($dateStr !== '' && isset($protectedDates[$dateStr])) {
                continue;
            }

            $lateMinutes = (int) ($record->late_minutes ?? 0);
            if ($lateMinutes > 0) {
                $lateCount++;
                $lateMinutesTotal += $lateMinutes;
                if ($graceCountUsed < $graceLimit && $lateMinutes <= $graceMaxMinutes) {
                    $graceCountUsed++;
                    $breakdown[] = [
                        'date' => $dateStr,
                        'type' => 'late_grace',
                        'label' => sprintf('Atraso de %d min (tolerância mensal aplicada)', $lateMinutes),
                        'penalty' => 0,
                        'grace_applied' => true,
                    ];
                    $occurrences[] = [
                        'date' => $dateStr,
                        'category' => 'attendance',
                        'severity' => 'neutral',
                        'label' => sprintf('Atraso de %d min (tolerância aplicada)', $lateMinutes),
                        'details' => '1ª tolerância mensal ≤ 30 min',
                        'impact_percentage' => 0,
                    ];
                } else {
                    $score -= $latePenalty;
                    $breakdown[] = [
                        'date' => $dateStr,
                        'type' => 'late',
                        'label' => sprintf('Atraso de %d min', $lateMinutes),
                        'penalty' => -$latePenalty,
                        'grace_applied' => false,
                    ];
                    $occurrences[] = [
                        'date' => $dateStr,
                        'category' => 'attendance',
                        'severity' => 'warning',
                        'label' => sprintf('Atraso de %d min', $lateMinutes),
                        'details' => 'Sem tolerância disponível ou > 30 min',
                        'impact_percentage' => -$latePenalty,
                    ];
                }
            }

            if (in_array($record->status, ['early_leave', 'left_early'], true)) {
                $earlyLeaveCount++;
                $score -= $earlyLeavePenalty;
                $breakdown[] = [
                    'date' => $dateStr,
                    'type' => 'early_leave',
                    'label' => 'Saída antecipada / ausência do posto sem aprovação',
                    'penalty' => -$earlyLeavePenalty,
                    'grace_applied' => false,
                ];
                $occurrences[] = [
                    'date' => $dateStr,
                    'category' => 'attendance',
                    'severity' => 'warning',
                    'label' => 'Saída antecipada / ausência sem aprovação',
                    'details' => $record->notes ?: 'Registo de saída antecipada',
                    'impact_percentage' => -$earlyLeavePenalty,
                ];
            }

            if ($record->status === 'absent' && ! isset($coveredAbsenceDates[$dateStr])) {
                $unexcusedAbsencesCount++;
                $score -= $vetoPenalty;
                $hasVeto = true;
                $vetoReason ??= sprintf('Falta injustificada em %s (veto disciplinar)', $dateStr);
                $breakdown[] = [
                    'date' => $dateStr,
                    'type' => 'unexcused_absence_veto',
                    'label' => 'Falta injustificada / absenteísmo (veto)',
                    'penalty' => -$vetoPenalty,
                    'grace_applied' => false,
                ];
                $occurrences[] = [
                    'date' => $dateStr,
                    'category' => 'attendance',
                    'severity' => 'critical',
                    'label' => 'Falta injustificada (Veto)',
                    'details' => $record->notes ?: 'Ausência sem licença aprovada',
                    'impact_percentage' => -$vetoPenalty,
                ];
            }
        }

        // Educations / disciplinary warnings in the month
        $educations = EmployeeEducation::query()
            ->where('tenant_id', $tenantId)
            ->where('employee_id', $employeeId)
            ->whereBetween('occurred_on', [$monthStart->toDateString(), $monthEnd->toDateString()])
            ->orderBy('occurred_on')
            ->get();

        foreach ($educations as $edu) {
            $occurrences[] = [
                'date' => $edu->occurred_on?->toDateString() ?? $monthStart->toDateString(),
                'category' => 'education',
                'severity' => 'warning',
                'label' => 'Advertência / Educação: '.$edu->title,
                'details' => $edu->sanction_warning ?: ($edu->reason ?? ''),
                'impact_percentage' => -15,
            ];
        }

        // Fines in the month
        $fines = Deduction::query()
            ->where('tenant_id', $tenantId)
            ->where('employee_id', $employeeId)
            ->where('deduction_type', 'fine')
            ->where('status', '!=', 'cancelled')
            ->where(function ($q) use ($referenceMonth, $monthStart, $monthEnd): void {
                $q->where('reference_month', $referenceMonth)
                    ->orWhereBetween('starts_at', [$monthStart->toDateString(), $monthEnd->toDateString()]);
            })
            ->get();

        foreach ($fines as $fine) {
            $occurrences[] = [
                'date' => $fine->starts_at?->toDateString() ?? ($referenceMonth.'-01'),
                'category' => 'fine',
                'severity' => 'warning',
                'label' => 'Multa: '.$fine->name,
                'details' => number_format((float) $fine->amount, 2, ',', '.').' Kz',
                'impact_percentage' => -10,
            ];
        }

        // Bonuses in the month
        $bonuses = EmployeeBonus::query()
            ->where('tenant_id', $tenantId)
            ->where('employee_id', $employeeId)
            ->where('reference_month', $referenceMonth)
            ->where('status', '!=', 'cancelled')
            ->get();

        foreach ($bonuses as $bonus) {
            $occurrences[] = [
                'date' => $bonus->effective_date?->toDateString() ?? ($referenceMonth.'-01'),
                'category' => 'bonus',
                'severity' => 'positive',
                'label' => 'Bónus atribuído: '.$bonus->name,
                'details' => number_format((float) $bonus->amount, 2, ',', '.').' Kz',
                'impact_percentage' => 0,
            ];
        }

        usort($occurrences, static fn (array $a, array $b): int => strcmp((string) $a['date'], (string) $b['date']));

        $finalAttendanceScore = $hasVeto ? 0.0 : max(0.0, min(100.0, round($score, 2)));

        $weights = $regulation->monthly_weights ?? LoyaltyBonusRegulation::DEFAULT_MONTHLY_WEIGHTS;
        $thresholds = $regulation->grade_thresholds ?? LoyaltyBonusRegulation::DEFAULT_GRADE_THRESHOLDS;
        $wAtt = ((float) ($weights['attendance'] ?? 70)) / 100;
        $wRes = ((float) ($weights['results'] ?? 10)) / 100;
        $wQua = ((float) ($weights['quality'] ?? 10)) / 100;
        $wAtd = ((float) ($weights['attitude'] ?? 10)) / 100;

        $suggestedResults = $hasVeto ? 0.0 : 100.0;
        $suggestedQuality = $hasVeto ? 0.0 : max(0.0, round(100.0 - ($fines->count() * 10.0), 2));
        $suggestedAttitude = $hasVeto ? 0.0 : max(0.0, round(100.0 - ($educations->count() * 15.0), 2));
        $suggestedOverall = $hasVeto
            ? 0.0
            : round(
                ($finalAttendanceScore * $wAtt)
                + ($suggestedResults * $wRes)
                + ($suggestedQuality * $wQua)
                + ($suggestedAttitude * $wAtd),
                2
            );
        $suggestedGrade = $suggestedOverall >= (float) ($thresholds['A'] ?? 85)
            ? 'A'
            : ($suggestedOverall >= (float) ($thresholds['B'] ?? 70) ? 'B' : 'C');

        return [
            'attendance_score' => $finalAttendanceScore,
            'has_disciplinary_veto' => $hasVeto,
            'veto_reason' => $vetoReason,
            'grace_used' => $graceCountUsed > 0,
            'breakdown' => $breakdown,
            'journey_summary' => [
                'total_records' => $records->count(),
                'present_days' => $presentDays,
                'late_count' => $lateCount,
                'late_minutes_total' => $lateMinutesTotal,
                'early_leave_count' => $earlyLeaveCount,
                'unexcused_absences_count' => $unexcusedAbsencesCount,
                'overtime_minutes_total' => $overtimeMinutesTotal,
                'total_worked_hours' => round($totalWorkedMinutes / 60, 2),
                'anticipated_leaves_count' => $anticipatedLeaves,
                'unanticipated_leaves_count' => $unanticipatedLeaves,
                'protected_legal_leaves_count' => $protectedLegalLeaves,
                'vacation_day_off_leaves_count' => $vacationDayOffLeaves,
                'total_leave_days' => round($totalLeaveDays, 2),
                'educations_count' => $educations->count(),
                'fines_count' => $fines->count(),
                'bonuses_count' => $bonuses->count(),
            ],
            'occurrences' => $occurrences,
            'suggested_scores' => [
                'attendance' => $finalAttendanceScore,
                'results' => $suggestedResults,
                'quality' => $suggestedQuality,
                'attitude' => $suggestedAttitude,
                'overall_percentage' => $suggestedOverall,
                'grade' => $suggestedGrade,
            ],
        ];
    }

    private function parseWorkedMinutes(mixed $value): int
    {
        if ($value === null || $value === '') {
            return 0;
        }
        if (is_numeric($value)) {
            $num = (float) $value;

            return $num <= 24 ? (int) round($num * 60) : (int) round($num);
        }
        if (is_string($value) && preg_match('/^(\d+):(\d{1,2})/', $value, $m)) {
            return ((int) $m[1] * 60) + (int) $m[2];
        }

        return 0;
    }

    private function isProtectedLegalLeave(LeaveRequest $leave): bool
    {
        if (in_array($leave->occurrence_type, ['maternity', 'work_accident'], true)) {
            return true;
        }

        $typeName = mb_strtolower((string) ($leave->leaveType?->name ?? ''));

        return str_contains($typeName, 'matern')
            || str_contains($typeName, 'acidente')
            || str_contains($typeName, '工伤')
            || str_contains($typeName, '产假');
    }
}
