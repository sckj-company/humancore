<?php

namespace App\Http\Resources\V1;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class PayrollPeriodResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $user = $request->user();
        $canGross = ! $user || $user->hasFieldPermission('payroll', 'gross_salary', 'view');
        $canNet = ! $user || $user->hasFieldPermission('payroll', 'net_salary', 'view');
        $isExternal = $this->isExternalHistorical();
        $snapshot = is_array($this->totals_snapshot) ? $this->totals_snapshot : [];

        $recordsCount = $this->records_count !== null
            ? (int) $this->records_count
            : ($this->relationLoaded('records') ? $this->records->count() : null);

        $employeeCount = $recordsCount;
        if ($isExternal && ($recordsCount === null || $recordsCount === 0) && isset($snapshot['employee_count'])) {
            $employeeCount = (int) $snapshot['employee_count'];
        }

        $totalGross = null;
        if ($canGross) {
            if ($this->records_sum_gross_salary !== null) {
                $totalGross = (float) $this->records_sum_gross_salary;
            } elseif ($this->relationLoaded('records') && $this->records->isNotEmpty()) {
                $totalGross = (float) $this->records->sum('gross_salary');
            } elseif ($isExternal && isset($snapshot['total_gross'])) {
                $totalGross = (float) $snapshot['total_gross'];
            }
        }

        $totalNet = null;
        if ($canNet) {
            if ($this->records_sum_net_salary !== null) {
                $totalNet = (float) $this->records_sum_net_salary;
            } elseif ($this->relationLoaded('records') && $this->records->isNotEmpty()) {
                $totalNet = (float) $this->records->sum('net_salary');
            } elseif ($isExternal && isset($snapshot['total_net'])) {
                $totalNet = (float) $snapshot['total_net'];
            }
        }

        $totalInssEmployee = null;
        if ($this->records_sum_inss_employee !== null) {
            $totalInssEmployee = round((float) $this->records_sum_inss_employee, 2);
        }

        $totalInssEmployer = null;
        if ($this->records_sum_employer_inss !== null) {
            $totalInssEmployer = round((float) $this->records_sum_employer_inss, 2);
        } elseif ($this->relationLoaded('records') && $this->records->isNotEmpty()) {
            $totalInssEmployer = round((float) $this->records->sum('employer_inss'), 2);
        }

        $totalInss = ($totalInssEmployee !== null || $totalInssEmployer !== null)
            ? round((float) ($totalInssEmployee ?? 0) + (float) ($totalInssEmployer ?? 0), 2)
            : ($isExternal && isset($snapshot['total_inss']) ? (float) $snapshot['total_inss'] : null);

        $totalIrt = null;
        if ($this->records_sum_total_taxes !== null) {
            $totalIrt = round((float) $this->records_sum_total_taxes, 2);
        } elseif ($this->relationLoaded('records') && $this->records->isNotEmpty()) {
            $totalIrt = round((float) $this->records->sum('total_taxes'), 2);
        } elseif ($isExternal && isset($snapshot['total_irt'])) {
            $totalIrt = (float) $snapshot['total_irt'];
        }

        return [
            'id' => $this->id,
            'tenant_id' => $this->tenant_id,
            'branch_id' => $this->branch_id,
            'branch' => $this->whenLoaded('branch', fn () => $this->branch ? [
                'id' => $this->branch->id,
                'name' => $this->branch->name,
                'code' => $this->branch->code,
                'is_headquarter' => (bool) $this->branch->is_headquarter,
            ] : null),
            'name' => $this->displayName(),
            'period_type' => $this->period_type,
            'period_start' => $this->period_start?->format('Y-m-d'),
            'period_end' => $this->period_end?->format('Y-m-d'),
            'payment_date' => $this->payment_date?->format('Y-m-d'),
            'status' => $this->status,
            'is_external' => $isExternal,
            'processed_at' => $this->processed_at,
            'processed_by' => $this->processed_by,
            'processed_by_user' => $this->whenLoaded('processedBy', fn () => $this->processedBy ? [
                'id' => $this->processedBy->id,
                'name' => $this->processedBy->name,
            ] : null),
            'approved_at' => $this->approved_at,
            'approved_by' => $this->approved_by,
            'approved_by_user' => $this->whenLoaded('approvedBy', fn () => $this->approvedBy ? [
                'id' => $this->approvedBy->id,
                'name' => $this->approvedBy->name,
            ] : null),
            'closed_at' => $this->closed_at,
            'rejection_reason' => $this->rejection_reason,
            'totals_snapshot' => ($canGross || $canNet) ? $this->totals_snapshot : null,
            'progress_total' => $this->progress_total,
            'progress_done' => $this->progress_done,
            'progress_message' => $this->progress_message,
            'employee_count' => $employeeCount,
            'total_gross' => $totalGross,
            'total_net' => $totalNet,
            'total_inss_employee' => $totalInssEmployee,
            'total_inss_employer' => $totalInssEmployer,
            'total_inss' => $totalInss,
            'total_irt' => $totalIrt,
            'records' => PayrollRecordResource::collection($this->whenLoaded('records')),
            'events' => $this->whenLoaded('events'),
            'is_reportable' => $this->isReportable(),
            'can_attach_documents' => $this->canAttachDocuments(),
            'has_attachment' => $this->hasAttachment(),
            'attachment' => $this->hasAttachment() ? [
                'name' => $this->attachment_name,
                'mime' => $this->attachment_mime,
                'size' => $this->attachment_size,
                'uploaded_at' => $this->attachment_uploaded_at?->toIso8601String(),
                'uploaded_by_name' => $this->whenLoaded('attachmentUploadedBy', fn () => $this->attachmentUploadedBy?->name),
            ] : null,
            'require_payroll_documents' => filter_var(
                \App\Models\Setting::query()
                    ->where('tenant_id', $this->tenant_id)
                    ->where('group', 'payroll')
                    ->where('key', 'documents.require_attachments')
                    ->value('value'),
                FILTER_VALIDATE_BOOLEAN,
            ),
            'report' => $this->whenLoaded('report', fn () => $this->report ? new PayrollPeriodReportResource($this->report) : null),
            'created_at' => $this->created_at,
        ];
    }
}
