<?php

namespace App\Services\Import\Attendance;

use App\Models\AttendanceRecord;
use App\Models\Tenant;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

class UnjustifiedAbsencesImportService implements ContextualAttendanceImporterInterface
{
    private const MAX_EXPANSION_DAYS = 366;

    public function context(): string
    {
        return 'unjustified_absences';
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
            'start_date' => ['开始日期', 'data inicio', 'data início', 'data'],
            'end_date' => ['结束日期', 'data fim'],
            'days' => ['旷工天数', 'dias kuanggong', 'dias falta', 'dias'],
            'reason' => ['原因', 'razao', 'razão', 'motivo', 'observa'],
            'approval_status' => ['审批结果', 'resultado aprovacao', 'resultado aprovação', 'estado'],
            'approver' => ['审批人', 'aprovador'],
            'approved_at' => ['审批日期', 'data aprovacao', 'data aprovação'],
            'doc_status' => ['文件上传状态', 'estado envio'],
            'attachments' => ['附件文件名', 'anexos', 'anexo'],
        ], [
            'id' => 0,
            'employee' => 1,
            'department' => 2,
            'start_date' => 3,
            'end_date' => 4,
            'days' => 5,
            'reason' => 6,
            'approval_status' => 7,
            'approver' => 8,
            'approved_at' => 9,
            'doc_status' => 10,
            'attachments' => 11,
        ]);

        $resolver = new EmployeeNameResolver($tenant->id);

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
                'total_days_expanded' => 0,
                'source_rows_matched' => 0,
            ],
            'anomalies' => [
                'missing_employee_name' => [],
                'unmatched_employees' => [],
                'missing_date' => [],
                'inverted_dates_swapped' => [],
                'rejected_skipped' => [],
            ],
            'imported' => [
                'records_created' => 0,
                'records_updated' => 0,
                'records_skipped' => 0,
                'payroll_records_marked_outdated' => 0,
            ],
            'duration_seconds' => 0.0,
        ];

        $preparedDaily = [];
        $matchedEmployeeIds = [];
        $unmatchedCounts = [];

        foreach ($sheet['rows'] as $rowNum => $row) {
            $externalId = ExcelSheetHelper::cell($row, $cols['id']);
            $employeeName = ExcelSheetHelper::cell($row, $cols['employee']);
            $startDate = ExcelSheetHelper::parseDate($cols['start_date'] !== null ? ($row[$cols['start_date']] ?? null) : null);
            $endDate = ExcelSheetHelper::parseDate($cols['end_date'] !== null ? ($row[$cols['end_date']] ?? null) : null);
            $approvalStatus = ExcelSheetHelper::parseApprovalStatus(ExcelSheetHelper::cell($row, $cols['approval_status']));

            $stats['status_breakdown'][$approvalStatus] = ($stats['status_breakdown'][$approvalStatus] ?? 0) + 1;

            if ($employeeName === '') {
                $stats['anomalies']['missing_employee_name'][] = [
                    'row' => $rowNum,
                    'external_id' => $externalId,
                    'start_date' => $startDate,
                ];
                $stats['imported']['records_skipped']++;

                continue;
            }

            if ($startDate === null && $endDate === null) {
                $stats['anomalies']['missing_date'][] = [
                    'row' => $rowNum,
                    'external_id' => $externalId,
                    'employee' => $employeeName,
                ];
                $stats['imported']['records_skipped']++;

                continue;
            }

            $startDate ??= $endDate;
            $endDate ??= $startDate;

            if ($startDate > $endDate) {
                $stats['anomalies']['inverted_dates_swapped'][] = [
                    'row' => $rowNum,
                    'external_id' => $externalId,
                    'employee' => $employeeName,
                    'original_start' => $startDate,
                    'original_end' => $endDate,
                ];
                [$startDate, $endDate] = [$endDate, $startDate];
            }

            if ($approvalStatus === 'rejected' && ! $includeRejected) {
                $stats['anomalies']['rejected_skipped'][] = [
                    'row' => $rowNum,
                    'external_id' => $externalId,
                    'employee' => $employeeName,
                    'start_date' => $startDate,
                    'end_date' => $endDate,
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

            $rawReason = ExcelSheetHelper::cell($row, $cols['reason']);
            $approver = ExcelSheetHelper::cell($row, $cols['approver']);
            $attachments = ExcelSheetHelper::cell($row, $cols['attachments']);
            $declaredDays = ExcelSheetHelper::parseFloat($cols['days'] !== null ? ($row[$cols['days']] ?? null) : null);

            $notes = $this->buildNotes(
                externalId: $externalId,
                rawReason: $rawReason,
                declaredDays: $declaredDays,
                approvalStatus: $approvalStatus,
                approver: $approver,
                attachments: $attachments
            );

            $shiftId = $resolver->defaultShiftIdFor($employee->id);
            $cursor = Carbon::parse($startDate)->startOfDay();
            $limit = Carbon::parse($endDate)->startOfDay();
            $expandedCount = 0;

            while ($cursor->lte($limit) && $expandedCount < self::MAX_EXPANSION_DAYS) {
                $dayStr = $cursor->toDateString();
                $key = $employee->id.'|'.$dayStr;
                $preparedDaily[$key] = [
                    'employee_id' => $employee->id,
                    'shift_id' => $shiftId,
                    'date' => $dayStr,
                    'notes' => $notes,
                ];
                $cursor->addDay();
                $expandedCount++;
            }

            $matchedEmployeeIds[$employee->id] = true;
            $stats['metrics']['source_rows_matched']++;
        }

        foreach ($unmatchedCounts as $name => $count) {
            $stats['anomalies']['unmatched_employees'][] = [
                'name' => $name,
                'rows_count' => $count,
            ];
        }

        $stats['ready_records'] = count($preparedDaily);
        $stats['metrics']['total_days_expanded'] = count($preparedDaily);
        $stats['unique_employees_matched'] = count($matchedEmployeeIds);

        if (! $dryRun && ! empty($preparedDaily)) {
            $minDate = null;
            $maxDate = null;

            DB::transaction(function () use ($preparedDaily, $tenant, &$stats, &$minDate, &$maxDate): void {
                AttendanceRecord::withoutEvents(function () use ($preparedDaily, $tenant, &$stats, &$minDate, &$maxDate): void {
                    foreach ($preparedDaily as $item) {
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
                            $existing->status = 'absent';
                            $existing->deduct_from_salary = true;
                            $existing->late_minutes = 0;
                            $existing->notes = $item['notes'];
                            $existing->save();
                            $stats['imported']['records_updated']++;
                        } else {
                            AttendanceRecord::query()->create([
                                'tenant_id' => $tenant->id,
                                'employee_id' => $item['employee_id'],
                                'shift_id' => $item['shift_id'],
                                'date' => $date,
                                'status' => 'absent',
                                'deduct_from_salary' => true,
                                'late_minutes' => 0,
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
                reason: 'Faltas injustificadas importadas via Excel após o cálculo da folha.'
            );
        }

        $stats['duration_seconds'] = round(microtime(true) - $startTime, 2);

        return $stats;
    }

    private function buildNotes(
        string $externalId,
        string $rawReason,
        ?float $declaredDays,
        string $approvalStatus,
        string $approver,
        string $attachments
    ): string {
        $parts = [];

        if ($rawReason !== '' && mb_strtoupper($rawReason) !== 'A') {
            $parts[] = $rawReason;
        }
        if ($declaredDays !== null && $declaredDays > 0) {
            $parts[] = 'Dias registados: '.$declaredDays;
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
            $parts[] = "[IMPORT:kuanggong:{$externalId}]";
        }

        return implode(' | ', $parts);
    }
}
