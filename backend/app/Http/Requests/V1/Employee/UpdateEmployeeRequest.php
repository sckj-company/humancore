<?php

namespace App\Http\Requests\V1\Employee;

use App\Models\Employee;
use App\Services\Employee\EmployeeDuplicateChecker;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class UpdateEmployeeRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('update_employee');
    }

    public function rules(): array
    {
        return [
            'first_name' => ['sometimes', 'string', 'max:150'],
            'last_name' => ['nullable', 'string', 'max:150'],
            'employee_code' => ['sometimes', 'string', 'max:50'],
            'email' => [
                'nullable',
                'email',
                'max:255',
                Rule::unique('employees', 'email')
                    ->ignore($this->employee)
                    ->where('tenant_id', tenant_id())
                    ->whereNull('deleted_at'),
            ],
            'phone' => ['nullable', 'string', 'max:50'],
            'alternative_phone' => ['nullable', 'string', 'max:50'],
            'birth_date' => ['nullable', 'date', 'before:today'],
            'gender' => ['nullable', Rule::in(['male', 'female', 'other'])],
            'marital_status' => ['nullable', Rule::in(['single', 'married', 'divorced', 'widowed'])],
            'nationality' => ['nullable', 'string', 'max:100'],
            'foreign_residency_type' => ['nullable', Rule::in(['work_visa', 'resident_card'])],
            'address' => ['nullable', 'string'],
            'city' => ['nullable', 'string', 'max:150'],
            'state' => ['nullable', 'string', 'max:100'],
            'country' => ['nullable', 'string', 'max:100'],
            'postal_code' => ['nullable', 'string', 'max:20'],
            'id_document_type' => ['nullable', 'string', 'max:50'],
            'id_document_number' => ['nullable', 'string', 'max:100'],
            'id_document_expiry' => ['nullable', 'date'],
            'tax_id' => ['nullable', 'string', 'max:100'],
            'social_security_id' => ['nullable', 'string', 'max:100'],
            'overtime_hourly_rate' => ['nullable', 'numeric', 'min:0'],
            'photo' => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:2048'],
            'status' => ['sometimes', Rule::in(['active', 'inactive', 'suspended', 'terminated'])],
            'hide_from_listing' => ['sometimes', 'boolean'],
            'is_in_rent' => ['sometimes', 'boolean'],
            'approval_status' => ['sometimes', Rule::in(['pending', 'approved'])],
            'hired_at' => ['nullable', 'date'],
            'probation_end' => ['nullable', 'date', 'after_or_equal:hired_at'],
            'department_id' => ['nullable', 'integer', Rule::exists('departments', 'id')->where('tenant_id', tenant_id())],
            'branch_id' => ['nullable', 'integer', Rule::exists('branches', 'id')->where('tenant_id', tenant_id())],
            'position_id' => ['nullable', 'integer', Rule::exists('positions', 'id')->where('tenant_id', tenant_id())],
            'manager_id' => ['nullable', 'integer', Rule::exists('employees', 'id')->where('tenant_id', tenant_id())],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }

            $routeEmployee = $this->route('employee');
            $employee = $routeEmployee instanceof Employee
                ? $routeEmployee
                : Employee::query()->find($routeEmployee);

            if (! $employee) {
                return;
            }

            $tenantId = (int) ($employee->tenant_id ?: (tenant_id() ?? 0));
            if ($tenantId <= 0) {
                return;
            }

            $merged = [
                'first_name' => $this->has('first_name') ? $this->input('first_name') : $employee->first_name,
                'last_name' => $this->has('last_name') ? $this->input('last_name') : $employee->last_name,
                'id_document_number' => $this->has('id_document_number') ? $this->input('id_document_number') : $employee->id_document_number,
                'tax_id' => $this->has('tax_id') ? $this->input('tax_id') : $employee->tax_id,
                'social_security_id' => $this->has('social_security_id') ? $this->input('social_security_id') : $employee->social_security_id,
                'email' => $this->has('email') ? $this->input('email') : $employee->email,
            ];

            $conflicts = app(EmployeeDuplicateChecker::class)->findConflictsForPayload($tenantId, $merged, (int) $employee->id);
            foreach ($conflicts as $conflict) {
                $validator->errors()->add($conflict['error_field'], $conflict['message']);
            }
        });
    }
}
