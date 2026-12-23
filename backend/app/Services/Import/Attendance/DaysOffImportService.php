<?php

namespace App\Services\Import\Attendance;

use App\Models\LeaveRequest;
use App\Models\LeaveType;
use App\Models\Tenant;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

class DaysOffImportService implements ContextualAttendanceImporterInterface
{
    public function context(): string
    {
        return 'days_off';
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
            'total_days' => ['请假天数', 'dias falta', 'dias folga', 'dias'],
            'deduct_from_salary' => ['是否扣薪', 'precisa deduzir', 'deduzir salario', 'deduzir salário', 'desconto'],
            'leave_category' => ['假期类别', 'categoria licenca', 'categoria licença', 'categoria', 'aviso'],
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
            'total_days' => 5,
            'deduct_from_salary' => 6,
            'leave_category' => 7,
            'reason' => 8,
            'approval_status' => 9,
            'approver' => 10,
            'approved_at' => 11,
            'doc_status' => 12,
            'attachments' => 13,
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
                'total_days' => 0.0,
                'deductible_count' => 0,
                'anticipated_count' => 0,
                'unanticipated_count' => 0,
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

            $daysRaw = ExcelSheetHelper::parseFloat($cols['total_days'] !== null ? ($row[$cols['total_days']] ?? null) : null);
            $totalDays = ($daysRaw !== null && $daysRaw > 0)
                ? round($daysRaw, 2)
                : (float) (Carbon::parse($startDate)->diffInDays(Carbon::parse($endDate)) + 1);

            $deductRaw = ExcelSheetHelper::cell($row, $cols['deduct_from_salary']);
            $deductFromSalary = $this->parseDeduct($deductRaw);
            $isJustified = $this->parseJustified($deductRaw);

            $categoryRaw = mb_strtolower(ExcelSheetHelper::cell($row, $cols['leave_category']));
            $noticeType = null;
            if (str_contains($categoryRaw, 'previa') || str_contains($categoryRaw, 'prévia') || str_contains($categoryRaw, 'antecip')) {
                $noticeType = 'anticipated';
            } elseif (str_contains($categoryRaw, 'verbal') || str_contains($categoryRaw, 'posterior') || str_contains($categoryRaw, 'nao antecip')) {
                $noticeType = 'unanticipated';
            }

            $rawReason = ExcelSheetHelper::cell($row, $cols['reason']);
            $approver = ExcelSheetHelper::cell($row, $cols['approver']);
            $approvedAt = ExcelSheetHelper::parseDateTime($cols['approved_at'] !== null ? ($row[$cols['approved_at']] ?? null) : null);
            $attachments = ExcelSheetHelper::cell($row, $cols['attachments']);

            $reason = $this->buildReason(
                externalId: $externalId,
                rawReason: $rawReason,
                approver: $approver,
                attachments: $attachments
            );

            $prepared[] = [
                'external_id' => $externalId,
                'employee_id' => $employee->id,
                'start_date' => $startDate,
                'end_date' => $endDate,
                'total_days' => $totalDays,
                'deduct_from_salary' => $deductFromSalary,
                'is_justified' => $isJustified,
                'notice_type' => $noticeType,
                'status' => $approvalStatus,
                'approved_at' => $approvalStatus === 'approved' ? $approvedAt : null,
                'reason' => $reason,
            ];

            $matchedEmployeeIds[$employee->id] = true;
            $stats['metrics']['total_days'] = round($stats['metrics']['total_days'] + $totalDays, 2);
            if ($deductFromSalary) {
                $stats['metrics']['deductible_count']++;
            }
            if ($noticeType === 'anticipated') {
                $stats['metrics']['anticipated_count']++;
            } elseif ($noticeType === 'unanticipated') {
                $stats['metrics']['unanticipated_count']++;
            }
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
                            'occurrence_type' => 'day_off',
                            'notice_type' => $item['notice_type'],
                            'is_justified' => $item['is_justified'],
                            'deduct_from_salary' => $item['deduct_from_salary'],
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
                reason: 'Folgas/licenças importadas via Excel após o cálculo da folha.'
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
            ->whereIn('code', ['day_off', 'personal'])
            ->orderByRaw("CASE WHEN code = 'day_off' THEN 0 ELSE 1 END")
            ->first();

        if ($type) {
            return $type;
        }

        return LeaveType::query()->create([
            'tenant_id' => $tenant->id,
            'name' => 'Folga / Licença',
            'code' => 'day_off',
            'category' => 'personal',
            'days_per_year' => 0,
            'is_paid' => false,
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
            ->where('occurrence_type', 'day_off');

        if ($item['external_id'] !== '') {
            $tag = '[IMPORT:folga:'.$item['external_id'].']';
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

    private function parseDeduct(string $raw): bool
    {
        $norm = mb_strtolower(trim($raw));
        if ($norm === '') {
            return false;
        }

        return str_starts_with($norm, 'sim') || str_starts_with($norm, 'yes') || $norm === '1' || $norm === 'true';
    }

    private function parseJustified(string $raw): ?bool
    {
        $norm = mb_strtolower(trim($raw));
        if ($norm === '') {
            return null;
        }

        if (str_contains($norm, 'sem motivo') || str_contains($norm, '无正当理由')) {
            return false;
        }

        if (str_starts_with($norm, 'nao') || str_starts_with($norm, 'não') || str_starts_with($norm, 'no')) {
            return true;
        }

        return null;
    }

    private function buildReason(string $externalId, string $rawReason, string $approver, string $attachments): string
    {
        $parts = [];

        if ($rawReason !== '' && mb_strtoupper($rawReason) !== 'A') {
            $parts[] = $rawReason;
        }
        if ($approver !== '') {
            $parts[] = 'Aprovador legado: '.$approver;
        }
        if ($attachments !== '') {
            $parts[] = 'Anexo legado: '.$attachments;
        }
        if ($externalId !== '') {
            $parts[] = "[IMPORT:folga:{$externalId}]";
        }

        return implode(' | ', $parts);
    }
}
