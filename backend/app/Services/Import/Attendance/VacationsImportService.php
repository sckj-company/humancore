<?php

namespace App\Services\Import\Attendance;

use App\Models\LeaveRequest;
use App\Models\LeaveType;
use App\Models\Tenant;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

class VacationsImportService implements ContextualAttendanceImporterInterface
{
    public function context(): string
    {
        return 'vacations';
    }

    public function execute(string $filePath, Tenant $tenant, bool $dryRun = true, array $options = []): array
    {
        $startTime = microtime(true);
        $sheet = ExcelSheetHelper::readSheet($filePath);

        $cols = ExcelSheetHelper::mapColumns($sheet['headers'], [
            'id' => ['id'],
            'employee' => ['员工姓名', 'funcionario', 'funcionário', 'nome', 'colaborador'],
            'department' => ['部门', 'departamento'],
            'start_date' => ['开始日期', 'data inicio', 'data início'],
            'end_date' => ['结束日期', 'data fim'],
            'days_decimal' => ['年假天数(小数)', 'dias ferias decimal', 'dias férias decimal', 'decimal'],
            'days_int' => ['年假天数(整数)', 'dias ferias', 'dias férias', 'dias'],
            'notes' => ['备注', 'obs', 'observa', 'motivo', 'razao', 'razão'],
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
            'days_int' => 5,
            'days_decimal' => 6,
            'notes' => 7,
            'approval_status' => 8,
            'approver' => 9,
            'approved_at' => 10,
            'doc_status' => 11,
            'attachments' => 12,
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
                'total_vacation_days' => 0.0,
            ],
            'anomalies' => [
                'missing_employee_name' => [],
                'unmatched_employees' => [],
                'missing_date' => [],
                'inverted_dates_swapped' => [],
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

            $employee = $resolver->resolve($employeeName);
            if (! $employee) {
                $unmatchedCounts[$employeeName] = ($unmatchedCounts[$employeeName] ?? 0) + 1;
                $stats['imported']['records_skipped']++;

                continue;
            }

            $daysDecimal = ExcelSheetHelper::parseFloat($cols['days_decimal'] !== null ? ($row[$cols['days_decimal']] ?? null) : null);
            $daysInt = ExcelSheetHelper::parseFloat($cols['days_int'] !== null ? ($row[$cols['days_int']] ?? null) : null);

            if ($daysDecimal !== null && $daysDecimal > 0) {
                $totalDays = round($daysDecimal, 2);
            } elseif ($daysInt !== null && $daysInt > 0) {
                $totalDays = round($daysInt, 2);
            } else {
                $totalDays = (float) (Carbon::parse($startDate)->diffInDays(Carbon::parse($endDate)) + 1);
            }

            $rawNotes = ExcelSheetHelper::cell($row, $cols['notes']);
            $approver = ExcelSheetHelper::cell($row, $cols['approver']);
            $approvedAt = ExcelSheetHelper::parseDateTime($cols['approved_at'] !== null ? ($row[$cols['approved_at']] ?? null) : null);
            $attachments = ExcelSheetHelper::cell($row, $cols['attachments']);

            $reason = $this->buildReason(
                externalId: $externalId,
                rawNotes: $rawNotes,
                approver: $approver,
                attachments: $attachments
            );

            $prepared[] = [
                'external_id' => $externalId,
                'employee_id' => $employee->id,
                'start_date' => $startDate,
                'end_date' => $endDate,
                'total_days' => $totalDays,
                'status' => $approvalStatus,
                'approved_at' => $approvalStatus === 'approved' ? $approvedAt : null,
                'reason' => $reason,
            ];

            $matchedEmployeeIds[$employee->id] = true;
            $stats['metrics']['total_vacation_days'] = round($stats['metrics']['total_vacation_days'] + $totalDays, 2);
        }

        foreach ($unmatchedCounts as $name => $count) {
            $stats['anomalies']['unmatched_employees'][] = [
                'name' => $name,
                'rows_count' => $count,
            ];
        }

        $stats['ready_records'] = count($prepared);
        $stats['unique_employees_matched'] = count($matchedEmployeeIds);

        if (! $dryRun && ! empty($prepared)) {
            $leaveType = $this->resolveOrCreateLeaveType($tenant);
            $approvedEmployeeIds = [];
            $minDate = null;
            $maxDate = null;

            DB::transaction(function () use ($prepared, $tenant, $leaveType, &$stats, &$approvedEmployeeIds, &$minDate, &$maxDate): void {
                LeaveRequest::withoutEvents(function () use ($prepared, $tenant, $leaveType, &$stats, &$approvedEmployeeIds, &$minDate, &$maxDate): void {
                    foreach ($prepared as $item) {
                        $existing = $this->findExisting($tenant->id, $item);

                        $payload = [
                            'tenant_id' => $tenant->id,
                            'employee_id' => $item['employee_id'],
                            'leave_type_id' => $leaveType->id,
                            'occurrence_type' => 'vacation',
                            'notice_type' => 'anticipated',
                            'is_justified' => true,
                            'deduct_from_salary' => false,
                            'start_date' => $item['start_date'],
                            'end_date' => $item['end_date'],
                            'total_days' => $item['total_days'],
                            'is_hourly' => false,
                            'reason' => $item['reason'],
                            'status' => $item['status'],
                            'approved_at' => $item['approved_at'],
                        ];

                        if ($existing) {
                            $existing->update($payload);
                            $stats['imported']['records_updated']++;
                        } else {
                            LeaveRequest::query()->create($payload);
                            $stats['imported']['records_created']++;
                        }

                        if ($item['status'] === 'approved') {
                            $approvedEmployeeIds[] = $item['employee_id'];
                            $minDate = $minDate === null || $item['start_date'] < $minDate ? $item['start_date'] : $minDate;
                            $maxDate = $maxDate === null || $item['end_date'] > $maxDate ? $item['end_date'] : $maxDate;
                        }
                    }
                });
            });

            $stats['imported']['payroll_records_marked_outdated'] = ExcelSheetHelper::markAffectedPayrollOutdated(
                tenantId: $tenant->id,
                employeeIds: $approvedEmployeeIds,
                minDate: $minDate,
                maxDate: $maxDate,
                reason: 'Férias importadas via Excel após o cálculo da folha.'
            );
        }

        $stats['duration_seconds'] = round(microtime(true) - $startTime, 2);

        return $stats;
    }

    private function resolveOrCreateLeaveType(Tenant $tenant): LeaveType
    {
        $type = LeaveType::query()
            ->withoutGlobalScopes()
            ->where('tenant_id', $tenant->id)
            ->where('is_active', true)
            ->where(fn ($q) => $q->where('code', 'vacation')->orWhere('category', 'vacation'))
            ->first();

        if ($type) {
            return $type;
        }

        return LeaveType::query()->create([
            'tenant_id' => $tenant->id,
            'name' => 'Férias Anuais',
            'code' => 'vacation',
            'category' => 'vacation',
            'days_per_year' => 22,
            'is_paid' => true,
            'requires_approval' => true,
            'requires_document' => false,
            'is_active' => true,
        ]);
    }

    /**
     * @param  array<string, mixed>  $item
     */
    private function findExisting(int $tenantId, array $item): ?LeaveRequest
    {
        $base = LeaveRequest::query()
            ->withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where('employee_id', $item['employee_id'])
            ->where('occurrence_type', 'vacation');

        if ($item['external_id'] !== '') {
            $tag = '[IMPORT:ferias:'.$item['external_id'].']';
            $byTag = (clone $base)->where('reason', 'like', '%'.$tag.'%')->first();
            if ($byTag) {
                return $byTag;
            }
        }

        return (clone $base)
            ->whereDate('start_date', $item['start_date'])
            ->whereDate('end_date', $item['end_date'])
            ->where('total_days', $item['total_days'])
            ->first();
    }

    private function buildReason(string $externalId, string $rawNotes, string $approver, string $attachments): string
    {
        $parts = [];

        if ($rawNotes !== '' && mb_strtoupper($rawNotes) !== 'A') {
            $parts[] = $rawNotes;
        }
        if ($approver !== '') {
            $parts[] = 'Aprovador legado: '.$approver;
        }
        if ($attachments !== '') {
            $parts[] = 'Anexo legado: '.$attachments;
        }
        if ($externalId !== '') {
            $parts[] = "[IMPORT:ferias:{$externalId}]";
        }

        return implode(' | ', $parts);
    }
}
