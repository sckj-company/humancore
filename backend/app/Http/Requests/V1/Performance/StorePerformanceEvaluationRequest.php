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
            'employee_id' => ['required', 'integer', Rule::exists('employees', 'id')->where('tenant_id', tenant_id())],
            'period' => ['required', 'string', 'max:50'],
            'reference_year' => ['nullable', 'integer', 'min:2000', 'max:2100'],
            'reference_month' => ['nullable', 'date_format:Y-m'],
            'cycle' => ['nullable', 'in:monthly,quarterly,semi_annual,annual,probation'],
            'period_start' => ['nullable', 'date'],
            'period_end' => ['nullable', 'date', 'after_or_equal:period_start'],
            'score' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'max_score' => ['nullable', 'numeric', 'gt:0', 'max:100'],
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
