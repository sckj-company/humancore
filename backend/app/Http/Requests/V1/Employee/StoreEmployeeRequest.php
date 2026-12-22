<?php

namespace App\Http\Requests\V1\Employee;

use App\Models\Setting;
use App\Services\Employee\EmployeeDuplicateChecker;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class StoreEmployeeRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('create_employee');
    }

    public function rules(): array
    {
        return [
            'first_name' => ['required', 'string', 'max:150'],
            'last_name' => ['nullable', 'string', 'max:150'],
            'employee_code' => ['nullable', 'string', 'max:50'],
            'email' => [
                'nullable',
                'email',
                'max:255',
                Rule::unique('employees', 'email')
                    ->where('tenant_id', tenant_id())
                    ->whereNull('deleted_at'),
            ],
            'phone' => ['nullable', 'required_without:alternative_phone', 'string', 'max:50'],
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
            'tax_id' => ['required', 'string', 'max:100'],
            'social_security_id' => ['nullable', 'string', 'max:100'],
            'photo' => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:2048'],
            'status' => ['required', Rule::in(['active', 'inactive', 'suspended', 'terminated'])],
            'is_in_rent' => ['sometimes', 'boolean'],
            'hired_at' => ['nullable', 'date'],
            'probation_end' => ['nullable', 'date', 'after_or_equal:hired_at'],
            'department_id' => ['nullable', 'integer', Rule::exists('departments', 'id')->where('tenant_id', tenant_id())],
            'branch_id' => ['nullable', 'integer', Rule::exists('branches', 'id')->where('tenant_id', tenant_id())],
            'position_id' => ['nullable', 'integer', Rule::exists('positions', 'id')->where('tenant_id', tenant_id())],
            'manager_id' => ['nullable', 'integer', Rule::exists('employees', 'id')->where('tenant_id', tenant_id())],
            'user_id' => ['nullable', 'integer', Rule::exists('users', 'id')->where('tenant_id', tenant_id())],

            // Informações Contratuais (Aba Contrato)
            'contract_type' => ['nullable', Rule::in(['permanent', 'fixed_term', 'temporary', 'probation', 'internship', 'outsourced'])],
            'base_salary' => ['nullable', 'numeric', 'min:0'],
            'annual_bonus_target' => ['nullable', 'numeric', 'min:0'],
            'salary_frequency' => ['nullable', Rule::in(['monthly', 'biweekly', 'weekly', 'hourly'])],
            'work_hours_per_week' => ['nullable', 'numeric', 'min:1', 'max:168'],
            'contract_start_date' => ['nullable', 'date'],
            'contract_end_date' => ['nullable', 'date', 'after_or_equal:contract_start_date'],
            'contract_signed_at' => ['nullable', 'date'],
            'contract_notes' => ['nullable', 'string'],
            'contract_file' => ['nullable', 'file', 'mimes:pdf,jpg,jpeg,png,webp,doc,docx', 'max:10240'],
            'contract_is_homologated' => ['sometimes', 'boolean'],
            'contract_homologated_at' => ['nullable', 'date'],
            'contract_homologation_document' => ['nullable', 'file', 'mimes:pdf,jpg,jpeg,png,webp,doc,docx', 'max:10240'],

            // Documentos Anexados (Imagens ou PDFs)
            'documents' => ['nullable', 'array'],
            'documents.*' => ['file', 'mimes:pdf,jpg,jpeg,png,webp,doc,docx', 'max:10240'],
            'document_names' => ['nullable', 'array'],
            'document_names.*' => ['nullable', 'string', 'max:255'],
            'document_types' => ['nullable', 'array'],
            'document_types.*' => ['nullable', 'string', 'max:50'],
            'optional_document_types' => ['nullable', 'array'],
            'optional_document_types.*' => ['nullable', 'string', 'max:50'],
            'required_document_types' => ['nullable', 'array'],
            'required_document_types.*' => ['nullable', 'string', 'max:50'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }

            $tenantId = (int) (tenant_id() ?? 0);
            if ($tenantId > 0) {
                $conflicts = app(EmployeeDuplicateChecker::class)->findConflictsForPayload($tenantId, $this->all());
                foreach ($conflicts as $conflict) {
                    $validator->errors()->add($conflict['error_field'], $conflict['message']);
                }
            }

            $residencyType = trim((string) $this->input('foreign_residency_type', ''));
            $nationality = mb_strtolower(trim((string) $this->input('nationality', '')));
            $isForeign = $residencyType !== '' || ($nationality !== '' && ! in_array($nationality, ['angolana', 'angolano', 'angola', 'ao'], true));

            $hasContractInfo = $this->filled('base_salary')
                || $this->filled('contract_start_date')
                || $this->hasFile('contract_file')
                || $this->boolean('contract_is_homologated')
                || $this->hasFile('contract_homologation_document');

            if ($isForeign && $hasContractInfo) {
                $docType = mb_strtolower(trim((string) $this->input('id_document_type', '')));
                $effectiveResidency = $residencyType !== ''
                    ? $residencyType
                    : (in_array($docType, ['cartão de residente', 'cartao de residente', 'residence_permit'], true) ? 'resident_card' : '');

                if ($effectiveResidency !== 'resident_card' && $this->input('contract_type') === 'permanent') {
                    $validator->errors()->add(
                        'contract_type',
                        'Funcionários estrangeiros com Visto de Trabalho devem ter contrato a termo determinado. Apenas estrangeiros com Cartão de Residente podem ter contrato por tempo indeterminado.'
                    );
                }

                if ($this->boolean('contract_is_homologated') && ! $this->hasFile('contract_homologation_document')) {
                    $validator->errors()->add(
                        'contract_homologation_document',
                        'Para funcionários estrangeiros é obrigatório anexar o comprovativo de homologação do contrato.'
                    );
                }
            }

            $requiredDocuments = Setting::query()
                ->where('group', 'documents')
                ->where('key', 'required')
                ->first()?->value ?? [];

            $settingsRequiredTypes = is_array($requiredDocuments)
                ? collect($requiredDocuments)
                    ->filter(fn ($document) => is_array($document) ? (bool) ($document['required'] ?? true) : true)
                    ->map(fn ($document) => is_array($document) ? ($document['type'] ?? null) : $document)
                    ->filter(fn ($type) => is_string($type) && $type !== '')
                : collect();

            $optionalOverrides = collect($this->input('optional_document_types', []))
                ->filter(fn ($type) => is_string($type) && $type !== '');
            $requiredOverrides = collect($this->input('required_document_types', []))
                ->filter(fn ($type) => is_string($type) && $type !== '');

            $requiredTypes = $settingsRequiredTypes
                ->reject(fn (string $type) => $optionalOverrides->contains($type))
                ->merge($requiredOverrides)
                ->unique()
                ->values();

            if ($requiredTypes->isEmpty()) {
                return;
            }

            $documentTypes = $this->input('document_types', []);
            $uploadedTypes = collect($this->file('documents', []))
                ->keys()
                ->map(fn ($index) => $documentTypes[$index] ?? null)
                ->filter()
                ->values();

            $missingTypes = $requiredTypes->diff($uploadedTypes);

            if ($missingTypes->isNotEmpty()) {
                $validator->errors()->add(
                    'documents',
                    'Documentos obrigatórios em falta: '.$missingTypes->implode(', ').'.',
                );
            }
        });
    }

    public function messages(): array
    {
        return [
            'first_name.required' => 'O nome é obrigatório.',
            'tax_id.required' => 'O NIF é obrigatório.',
            'phone.required_without' => 'Pelo menos um número de telefone (principal ou alternativo) é obrigatório.',
            'email.email' => 'Insira um email válido.',
            'email.unique' => 'Já existe um funcionário com este email.',
            'status.required' => 'O estado é obrigatório.',
            'contract_end_date.after_or_equal' => 'A data de término do contrato deve ser posterior ou igual à data de início.',
        ];
    }
}
