<?php

namespace App\Http\Resources\V1;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class LeaveRequestResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'employee_id' => $this->employee_id,
            'leave_type_id' => $this->leave_type_id,
            'occurrence_type' => $this->occurrence_type,
            'notice_type' => $this->notice_type,
            'is_justified' => $this->is_justified,
            'deduct_from_salary' => $this->deduct_from_salary,
            'has_justification_document' => (bool) ($this->justification_document_path ?? $this->document_path),
            'has_signed_document' => (bool) $this->signed_document_path,
            'justification_document_url' => $this->justification_document_path ?? $this->document_path,
            'signed_document_url' => $this->signed_document_path,
            'start_date' => $this->start_date?->format('Y-m-d'),
            'end_date' => $this->end_date?->format('Y-m-d'),
            'total_days' => (float) $this->total_days,
            'is_hourly' => (bool) $this->is_hourly,
            'start_time' => $this->start_time,
            'end_time' => $this->end_time,
            'total_hours' => $this->total_hours !== null ? (float) $this->total_hours : null,
            'reason' => $this->reason,
            'status' => $this->status,
            'approved_at' => $this->approved_at,
            'rejected_reason' => $this->rejected_reason,
            'employee' => $this->whenLoaded('employee', fn () => [
                'id' => $this->employee->id,
                'full_name' => $this->employee->full_name,
                'employee_code' => $this->employee->employee_code,
            ]),
            'leave_type' => $this->whenLoaded('leaveType', fn () => [
                'id' => $this->leaveType->id,
                'name' => $this->leaveType->name,
                'code' => $this->leaveType->code,
                'is_paid' => $this->leaveType->is_paid,
            ]),
            'approved_by' => $this->whenLoaded('approvedBy', fn () => [
                'id' => $this->approvedBy->id,
                'name' => $this->approvedBy->name,
            ]),
        ];
    }
}
