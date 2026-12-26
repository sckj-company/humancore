<?php

namespace App\Http\Requests\V1\Performance;

use Illuminate\Foundation\Http\FormRequest;

class UpdatePerformanceEvaluationRequest extends FormRequest
{
    public function authorize(): bool
    {
        $evaluation = $this->route('evaluation') ?? $this->route('performance');

        return $evaluation ? $this->user()->can('update', $evaluation) : false;
    }

    public function rules(): array
    {
        return [
            'period' => ['sometimes', 'string', 'max:50'],
            'reference_year' => ['nullable', 'integer', 'min:2000', 'max:2100'],
            'reference_month' => ['nullable', 'date_format:Y-m'],
            'cycle' => ['sometimes', 'in:monthly,quarterly,semi_annual,annual,probation'],
            'period_start' => ['nullable', 'date'],
            'period_end' => ['nullable', 'date', 'after_or_equal:period_start'],
            'score' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'max_score' => ['nullable', 'numeric', 'gt:0', 'max:100'],
            'attendance_score' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'attendance_breakdown' => ['nullable', 'array'],
            'has_disciplinary_veto' => ['nullable', 'boolean'],
            'veto_reason' => ['nullable', 'string', 'max:1000'],
            'supervisor_scores' => ['nullable', 'array'],
            'supervisor_scores.results' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'supervisor_scores.quality' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'supervisor_scores.attitude' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'manager_scores' => ['nullable', 'array'],
            'manager_scores.results' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'manager_scores.quality' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'manager_scores.attitude' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'criteria' => ['nullable', 'array'],
            'criteria.*' => ['numeric', 'min:0', 'max:100'],
            'strengths' => ['nullable', 'string', 'max:5000'],
            'improvements' => ['nullable', 'string', 'max:5000'],
            'goals' => ['nullable', 'string', 'max:5000'],
            'comments' => ['nullable', 'string', 'max:5000'],
            'status' => ['sometimes', 'in:draft,submitted'],
        ];
    }
}
