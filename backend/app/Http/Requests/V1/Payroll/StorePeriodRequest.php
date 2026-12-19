<?php

namespace App\Http\Requests\V1\Payroll;

use App\Models\PayrollPeriod;
use Carbon\Carbon;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class StorePeriodRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('create', PayrollPeriod::class);
    }

    public function rules(): array
    {
        return [
            'name' => ['nullable', 'string', 'max:255'],
            'branch_id' => ['nullable', 'integer', Rule::exists('branches', 'id')->where('tenant_id', tenant_id())],
            'period_type' => ['required', Rule::in(['monthly', 'quarterly', 'custom', 'biweekly', 'weekly'])],
            'period_start' => ['required', 'date'],
            'period_end' => ['required', 'date', 'after_or_equal:period_start'],
            'payment_date' => ['nullable', 'date'],
            'year' => ['nullable', 'integer', 'min:2000', 'max:2100'],
            'is_external' => ['sometimes', 'boolean'],
            'status' => ['nullable', Rule::in(['closed', 'paid'])],
            'notes' => ['nullable', 'string', 'max:2000'],
            'employees_count' => ['nullable', 'integer', 'min:0', 'max:1000000'],
            'total_gross' => ['nullable', 'numeric', 'min:0'],
            'total_net' => ['nullable', 'numeric', 'min:0'],
            'total_inss' => ['nullable', 'numeric', 'min:0'],
            'total_irt' => ['nullable', 'numeric', 'min:0'],
            'attachment' => ['nullable', 'file', 'mimes:pdf,xls,xlsx,csv,ods,doc,docx,jpg,jpeg,png,webp', 'max:20480'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            $start = $this->input('period_start');
            $end = $this->input('period_end');
            $type = $this->input('period_type');

            if (! $start || ! $end || ! $type) {
                return;
            }

            try {
                $days = Carbon::parse($start)->diffInDays(Carbon::parse($end)) + 1;
            } catch (\Throwable) {
                return;
            }

            $maxDays = match ($type) {
                'weekly' => 7,
                'biweekly' => 16,
                'monthly' => 31,
                'quarterly' => 92,
                'custom' => 366,
                default => 31,
            };

            if ($days > $maxDays) {
                $validator->errors()->add(
                    'period_end',
                    "O intervalo selecionado ({$days} dias) excede o máximo permitido de {$maxDays} dias para este tipo de período."
                );
            }
        });
    }
}
