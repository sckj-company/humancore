<?php

namespace App\Http\Resources\V1;

use App\Models\PerformanceEvaluation;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class PerformanceEvaluationResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $targetType = $this->target_type ?? 'employee';

        return [
            'id' => $this->id,
            'target_type' => $targetType,
            'target_type_label' => PerformanceEvaluation::TARGET_TYPES[$targetType] ?? $targetType,
            'employee_id' => $this->employee_id,
            'department_id' => $this->department_id,
            'position_id' => $this->position_id,
            'period' => $this->period,
            'reference_year' => $this->reference_year,
            'reference_month' => $this->reference_month,
            'cycle' => $this->cycle,
            'cycle_label' => PerformanceEvaluation::CYCLES[$this->cycle] ?? $this->cycle,
            'period_start' => $this->period_start?->toDateString(),
            'period_end' => $this->period_end?->toDateString(),
            'score' => (float) $this->score,
            'max_score' => (float) ($this->max_score ?? 100),
            'percentage' => $this->percentage !== null ? (float) $this->percentage : null,
            'attendance_score' => $this->attendance_score !== null ? (float) $this->attendance_score : null,
            'attendance_breakdown' => $this->attendance_breakdown ?? [],
            'has_disciplinary_veto' => (bool) $this->has_disciplinary_veto,
            'veto_reason' => $this->veto_reason,
            'supervisor_scores' => $this->supervisor_scores ?? new \stdClass,
            'supervisor_monthly_score' => $this->supervisor_monthly_score !== null ? (float) $this->supervisor_monthly_score : null,
            'supervisor_submitted_at' => $this->supervisor_submitted_at?->toIso8601String(),
            'manager_scores' => $this->manager_scores ?? new \stdClass,
            'manager_monthly_score' => $this->manager_monthly_score !== null ? (float) $this->manager_monthly_score : null,
            'manager_submitted_at' => $this->manager_submitted_at?->toIso8601String(),
            'grade' => $this->grade,
            'criteria' => $this->criteria ?? new \stdClass,
            'strengths' => $this->strengths,
            'improvements' => $this->improvements,
            'goals' => $this->goals,
            'comments' => $this->comments,
            'status' => $this->status,
            'status_label' => $this->status_label,
            'status_variant' => $this->status_variant,
            'submitted_at' => $this->submitted_at?->toIso8601String(),
            'approved_at' => $this->approved_at?->toIso8601String(),
            'employee' => $this->whenLoaded('employee', fn () => $this->employee ? [
                'id' => $this->employee->id,
                'full_name' => $this->employee->full_name,
                'employee_code' => $this->employee->employee_code,
            ] : null),
            'department' => $this->whenLoaded('department', fn () => $this->department ? [
                'id' => $this->department->id,
                'name' => $this->department->name,
            ] : null),
            'position' => $this->whenLoaded('position', fn () => $this->position ? [
                'id' => $this->position->id,
                'title' => $this->position->title,
            ] : null),
            'evaluator' => $this->whenLoaded('evaluator', fn () => $this->evaluator ? [
                'id' => $this->evaluator->id,
                'name' => $this->evaluator->name,
            ] : null),
            'approver' => $this->whenLoaded('approver', fn () => $this->approver ? [
                'id' => $this->approver->id,
                'name' => $this->approver->name,
            ] : null),
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
