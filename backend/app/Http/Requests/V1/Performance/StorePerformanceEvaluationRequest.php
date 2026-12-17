<?php

namespace App\Http\Requests\V1\Performance;

use App\Models\PerformanceEvaluation;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StorePerformanceEvaluationRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('create', PerformanceEvaluation::class);
    }

    public function rules(): array
    {
        return [
            'target_type' => ['nullable', 'in:employee,department,position'],
            'employee_id' => [
                Rule::requiredIf(fn () => ($this->input('target_type') ?? 'employee') === 'employee'),
                'nullable',
                'integer',
                Rule::exists('employees', 'id')->where('tenant_id', tenant_id()),
            ],
            'department_id' => [
                'required_if:target_type,department',
                'nullable',
                'integer',
                Rule::exists('departments', 'id')->where('tenant_id', tenant_id()),
            ],
            'position_id' => [
                'required_if:target_type,position',
                'nullable',
                'integer',
                Rule::exists('positions', 'id')->where('tenant_id', tenant_id()),
            ],
            'period' => ['required', 'string', 'max:50'],
            'reference_year' => ['nullable', 'integer', 'min:2000', 'max:2100'],
            'reference_month' => ['nullable', 'date_format:Y-m'],
            'cycle' => ['nullable', 'in:monthly,quarterly,semi_annual,annual,probation'],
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
            'status' => ['nullable', 'in:draft,submitted'],
        ];
    }
}
