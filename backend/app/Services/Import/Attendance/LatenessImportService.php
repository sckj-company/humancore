<?php

namespace App\Services\Import\Attendance;

use App\Models\AttendanceRecord;
use App\Models\Tenant;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

class LatenessImportService implements ContextualAttendanceImporterInterface
{
    public function context(): string
    {
        return 'lates';
    }

    public function execute(string $filePath, Tenant $tenant, bool $dryRun = true, array $options = []): array
    {
        $startTime = microtime(true);
        $includeRejected = (bool) ($options['include_rejected'] ?? false);
        $sheet = ExcelSheetHelper::readSheet($filePath);

        $cols = ExcelSheetHelper::mapColumns($sheet['headers'], [
            'id' => ['id'],
            'employee' => ['员工姓名', 'funcionario', 'funcionário', 'nome', 'colaborador'],
            'department' => ['部门', 'departamento'],
            'date' => ['日期', 'data'],
            'normal_time' => ['正常上班时间', 'horario normal', 'horário normal'],
            'arrival_time' => ['实际到达时间', 'horario de chegada', 'horário de chegada', 'chegada', 'entrada'],
            'late_minutes' => ['迟到时长', 'tempo total', 'minutos', 'atraso'],
            'bonus_deduction' => ['扣除奖金', 'deducao bonus', 'dedução bónus', 'desconto'],
            'penalty_reason' => ['处罚原因', 'motivo penalidade', 'penalidade'],
            'notes' => ['备注', 'razao', 'razão', 'observa', 'obs'],
            'approval_status' => ['审批结果', 'resultado aprovacao', 'resultado aprovação', 'estado'],
            'approver' => ['审批人', 'aprovador'],
            'approved_at' => ['审批日期', 'data aprovacao', 'data aprovação'],
            'attachments' => ['附件文件名', 'anexos', 'anexo'],
        ], [
            'id' => 0,
            'employee' => 1,
            'department' => 2,
            'date' => 3,
            'normal_time' => 4,
            'arrival_time' => 5,
            'late_minutes' => 6,
            'bonus_deduction' => 7,
            'penalty_reason' => 8,
            'notes' => 9,
            'approval_status' => 10,
            'approver' => 11,
            'approved_at' => 12,
            'attachments' => 13,
        ]);

        $resolver = new EmployeeNameResolver($tenant->id);
        $timezone = $tenant->timezone ?: config('app.timezone', 'Africa/Luanda');

        $stats = [
            'context' => $this->context(),
            'sheet_title' => $sheet['sheet_title'],
            'dry_run' => $dryRun,
            'total_rows' => count($sheet['rows']),
            'ready_records' => 0,
            'unique_employees_matched' => 0,
            'status_breakdown' => [
                'pending' => 0,
                'approved' => 0,
                'rejected' => 0,
            ],
            'metrics' => [
                'total_late_minutes' => 0,
                'deductible_count' => 0,
                'total_bonus_deduction' => 0.0,
            ],
            'anomalies' => [
                'missing_employee_name' => [],
                'unmatched_employees' => [],
                'missing_date' => [],
                'rejected_skipped' => [],
                'duplicates_in_file' => [],
            ],
            'imported' => [
                'records_created' => 0,
                'records_updated' => 0,
                'records_skipped' => 0,
                'payroll_records_marked_outdated' => 0,
            ],
            'duration_seconds' => 0.0,
        ];

        $prepared = [];
        $seenKeys = [];
        $matchedEmployeeIds = [];
        $unmatchedCounts = [];

        foreach ($sheet['rows'] as $rowNum => $row) {
            $externalId = ExcelSheetHelper::cell($row, $cols['id']);
            $employeeName = ExcelSheetHelper::cell($row, $cols['employee']);
            $date = ExcelSheetHelper::parseDate($cols['date'] !== null ? ($row[$cols['date']] ?? null) : null);
            $approvalStatus = ExcelSheetHelper::parseApprovalStatus(ExcelSheetHelper::cell($row, $cols['approval_status']));

            $stats['status_breakdown'][$approvalStatus] = ($stats['status_breakdown'][$approvalStatus] ?? 0) + 1;

            if ($employeeName === '') {
                $stats['anomalies']['missing_employee_name'][] = [
                    'row' => $rowNum,
                    'external_id' => $externalId,
                    'date' => $date,
                ];
                $stats['imported']['records_skipped']++;

                continue;
            }

            if ($date === null) {
                $stats['anomalies']['missing_date'][] = [
                    'row' => $rowNum,
                    'external_id' => $externalId,
                    'employee' => $employeeName,
                ];
                $stats['imported']['records_skipped']++;

                continue;
            }

            if ($approvalStatus === 'rejected' && ! $includeRejected) {
                $stats['anomalies']['rejected_skipped'][] = [
                    'row' => $rowNum,
                    'external_id' => $externalId,
                    'employee' => $employeeName,
                    'date' => $date,
                ];
                $stats['imported']['records_skipped']++;

                continue;
            }

            $employee = $resolver->resolve($employeeName);
            if (! $employee) {
                $unmatchedCounts[$employeeName] = ($unmatchedCounts[$employeeName] ?? 0) + 1;
                $stats['imported']['records_skipped']++;

                continue;
            }

            $normalTime = ExcelSheetHelper::parseTime($cols['normal_time'] !== null ? ($row[$cols['normal_time']] ?? null) : null);
            $arrivalTime = ExcelSheetHelper::parseTime($cols['arrival_time'] !== null ? ($row[$cols['arrival_time']] ?? null) : null);
            $lateMinutesRaw = ExcelSheetHelper::parseFloat($cols['late_minutes'] !== null ? ($row[$cols['late_minutes']] ?? null) : null);

            $lateMinutes = $lateMinutesRaw !== null ? max(0, (int) round($lateMinutesRaw)) : 0;
            if ($lateMinutes === 0 && $normalTime !== null && $arrivalTime !== null) {
                try {
                    $normDt = Carbon::parse($date.' '.$normalTime, $timezone);
                    $arrDt = Carbon::parse($date.' '.$arrivalTime, $timezone);
                    if ($arrDt->greaterThan($normDt)) {
                        $lateMinutes = (int) round($normDt->diffInSeconds($arrDt) / 60);
                    }
                } catch (\Throwable) {
                    // Keep 0 if times cannot be parsed
                }
            }

            $bonusDeduction = ExcelSheetHelper::parseFloat($cols['bonus_deduction'] !== null ? ($row[$cols['bonus_deduction']] ?? null) : null);
            $penaltyReason = ExcelSheetHelper::cell($row, $cols['penalty_reason']);
            $rawNotes = ExcelSheetHelper::cell($row, $cols['notes']);
            $approver = ExcelSheetHelper::cell($row, $cols['approver']);
            $attachments = ExcelSheetHelper::cell($row, $cols['attachments']);

            $deductFromSalary = $this->shouldDeduct($bonusDeduction, $penaltyReason);

            $dedupKey = $employee->id.'|'.$date;
            if (isset($seenKeys[$dedupKey])) {
                $stats['anomalies']['duplicates_in_file'][] = [
                    'row' => $rowNum,
                    'employee' => $employeeName,
                    'date' => $date,
                    'external_id' => $externalId,
                ];
            }
            $seenKeys[$dedupKey] = true;

            $clockIn = null;
            if ($arrivalTime !== null) {
                try {
                    $clockIn = Carbon::parse($date.' '.$arrivalTime, $timezone);
                } catch (\Throwable) {
                    $clockIn = null;
                }
            }

            $notes = $this->buildNotes(
                externalId: $externalId,
                rawNotes: $rawNotes,
                penaltyReason: $penaltyReason,
                bonusDeduction: $bonusDeduction,
                normalTime: $normalTime,
                approvalStatus: $approvalStatus,
                approver: $approver,
                attachments: $attachments
            );

            $prepared[$dedupKey] = [
                'employee_id' => $employee->id,
                'shift_id' => $resolver->defaultShiftIdFor($employee->id),
                'date' => $date,
                'clock_in' => $clockIn,
                'late_minutes' => $lateMinutes,
                'deduct_from_salary' => $deductFromSalary,
                'late_document_name' => $attachments !== '' ? mb_substr($attachments, 0, 255) : null,
                'notes' => $notes,
                'bonus_deduction' => max(0.0, (float) ($bonusDeduction ?? 0.0)),
            ];

            $matchedEmployeeIds[$employee->id] = true;
        }

        foreach ($unmatchedCounts as $name => $count) {
            $stats['anomalies']['unmatched_employees'][] = [
                'name' => $name,
                'rows_count' => $count,
            ];
        }

        $stats['ready_records'] = count($prepared);
        $stats['unique_employees_matched'] = count($matchedEmployeeIds);

        foreach ($prepared as $item) {
            $stats['metrics']['total_late_minutes'] += $item['late_minutes'];
            if ($item['deduct_from_salary']) {
                $stats['metrics']['deductible_count']++;
            }
            $stats['metrics']['total_bonus_deduction'] = round(
                $stats['metrics']['total_bonus_deduction'] + $item['bonus_deduction'],
                2
            );
        }

        if (! $dryRun && ! empty($prepared)) {
            $minDate = null;
            $maxDate = null;

            DB::transaction(function () use ($prepared, $tenant, &$stats, &$minDate, &$maxDate): void {
                AttendanceRecord::withoutEvents(function () use ($prepared, $tenant, &$stats, &$minDate, &$maxDate): void {
                    foreach ($prepared as $item) {
                        $date = $item['date'];
                        $minDate = $minDate === null || $date < $minDate ? $date : $minDate;
                        $maxDate = $maxDate === null || $date > $maxDate ? $date : $maxDate;

                        $existing = AttendanceRecord::query()
                            ->withoutGlobalScopes()
                            ->where('tenant_id', $tenant->id)
                            ->where('employee_id', $item['employee_id'])
                            ->whereDate('date', $date)
                            ->orderBy('id')
                            ->first();

                        if ($existing) {
                            $existing->status = $existing->status === 'absent' ? 'absent' : 'late';
                            $existing->late_minutes = $item['late_minutes'];
                            $existing->deduct_from_salary = $item['deduct_from_salary'];
                            if ($existing->clock_in === null && $item['clock_in'] !== null) {
                                $existing->clock_in = $item['clock_in'];
                            }
                            if ($existing->late_document_name === null && $item['late_document_name'] !== null) {
                                $existing->late_document_name = $item['late_document_name'];
                            }
                            $existing->notes = $item['notes'];
                            $existing->save();
                            $stats['imported']['records_updated']++;
                        } else {
                            AttendanceRecord::query()->create([
                                'tenant_id' => $tenant->id,
                                'employee_id' => $item['employee_id'],
                                'shift_id' => $item['shift_id'],
                                'date' => $date,
                                'clock_in' => $item['clock_in'],
                                'status' => 'late',
                                'late_minutes' => $item['late_minutes'],
                                'deduct_from_salary' => $item['deduct_from_salary'],
                                'late_document_name' => $item['late_document_name'],
                                'notes' => $item['notes'],
                            ]);
                            $stats['imported']['records_created']++;
                        }
                    }
                });
            });

            $stats['imported']['payroll_records_marked_outdated'] = ExcelSheetHelper::markAffectedPayrollOutdated(
                tenantId: $tenant->id,
                employeeIds: array_keys($matchedEmployeeIds),
                minDate: $minDate,
                maxDate: $maxDate,
                reason: 'Atrasos importados via Excel após o cálculo da folha.'
            );
        }

        $stats['duration_seconds'] = round(microtime(true) - $startTime, 2);

        return $stats;
    }

    private function shouldDeduct(?float $bonusDeduction, string $penaltyReason): bool
    {
        if ($bonusDeduction !== null && $bonusDeduction > 0) {
            return true;
        }

        $norm = mb_strtolower(trim($penaltyReason));
        if (str_contains($norm, 'sem_penalidade') || str_contains($norm, 'sem penaliza') || str_contains($norm, '不处罚')) {
            return false;
        }

        if ($bonusDeduction !== null && $bonusDeduction <= 0) {
            return false;
        }

        return str_contains($norm, 'punicao_necessaria') || str_contains($norm, 'punição necessária');
    }

    private function buildNotes(
        string $externalId,
        string $rawNotes,
        string $penaltyReason,
        ?float $bonusDeduction,
        ?string $normalTime,
        string $approvalStatus,
        string $approver,
        string $attachments
    ): string {
        $parts = [];

        if ($rawNotes !== '' && mb_strtoupper($rawNotes) !== 'A') {
            $parts[] = $rawNotes;
        }
        if ($penaltyReason !== '') {
            $parts[] = 'Penalidade: '.$penaltyReason;
        }
        if ($bonusDeduction !== null && $bonusDeduction > 0) {
            $parts[] = 'Dedução Bónus: '.number_format($bonusDeduction, 0, ',', '.').' Kz';
        }
        if ($normalTime !== null) {
            $parts[] = 'Horário Normal: '.substr($normalTime, 0, 5);
        }
        if ($approver !== '') {
            $parts[] = "Aprovação: {$approvalStatus} ({$approver})";
        } elseif ($approvalStatus !== 'pending') {
            $parts[] = "Aprovação: {$approvalStatus}";
        }
        if ($attachments !== '') {
            $parts[] = 'Anexo legado: '.$attachments;
        }
        if ($externalId !== '') {
            $parts[] = "[IMPORT:atraso:{$externalId}]";
        }

        return implode(' | ', $parts);
    }
}
