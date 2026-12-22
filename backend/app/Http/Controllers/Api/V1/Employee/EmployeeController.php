<?php

namespace App\Http\Controllers\Api\V1\Employee;

use App\Http\Controllers\Api\V1\BaseController;
use App\Http\Requests\V1\Employee\StoreContractRequest;
use App\Http\Requests\V1\Employee\StoreEmployeeRequest;
use App\Http\Requests\V1\Employee\UpdateEmployeeRequest;
use App\Http\Resources\V1\ContractResource;
use App\Http\Resources\V1\EmployeeListResource;
use App\Http\Resources\V1\EmployeeResource;
use App\Models\Employee;
use App\Models\EmployeeContract;
use App\Models\EmployeeDocument;
use App\Services\CloudinaryService;
use App\Services\Employee\EmployeeHistoryService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class EmployeeController extends BaseController
{
    public function index(Request $request): JsonResponse
    {
        $this->authorize('viewAny', Employee::class);

        $allowedDeptIds = $request->user()?->allowedDepartmentIds();

        $baseQuery = Employee::query()
            ->when($allowedDeptIds !== null, function ($q) use ($allowedDeptIds): void {
                $q->where(function ($sub) use ($allowedDeptIds): void {
                    $sub->whereIn('department_id', $allowedDeptIds)
                        ->orWhereHas('departments', fn ($dq) => $dq->whereIn('departments.id', $allowedDeptIds));
                });
            })
            ->when($request->filled('search'), fn ($q) => $q->search($request->string('search')))
            ->when($request->filled('department_id'), function ($q) use ($request): void {
                $deptId = $request->integer('department_id');
                $q->where(function ($sub) use ($deptId): void {
                    $sub->where('department_id', $deptId)
                        ->orWhereHas('departments', fn ($dq) => $dq->where('departments.id', $deptId));
                });
            })
            ->when($request->filled('position_id'), fn ($q) => $q->where('position_id', $request->integer('position_id')))
            ->when($request->filled('branch_id'), fn ($q) => $q->where('branch_id', $request->integer('branch_id')));

        $hiddenCount = (clone $baseQuery)->where('hide_from_listing', true)->count();

        $visibility = $request->string('visibility', 'visible')->toString();
        if ($visibility === 'hidden') {
            $baseQuery->where('hide_from_listing', true);
        } elseif ($visibility !== 'all') {
            $baseQuery->where('hide_from_listing', false);
        }

        $expiredContractConstraint = function ($q): void {
            $q->where('status', 'active')
                ->where(function ($sub): void {
                    $sub->whereHas('activeContract', fn ($cq) => $cq->whereNotNull('end_date')->whereDate('end_date', '<', today()))
                        ->orWhere(function ($noActive): void {
                            $noActive->whereDoesntHave('activeContract')
                                ->whereHas('latestContract', fn ($cq) => $cq->whereNotNull('end_date')->whereDate('end_date', '<', today()));
                        });
                });
        };

        $summary = [
            'total' => (clone $baseQuery)->count(),
            'hidden' => $hiddenCount,
            'with_contract' => (clone $baseQuery)->whereHas('activeContract')->count(),
            'with_contract_nationals' => (clone $baseQuery)->whereHas('activeContract')->national()->count(),
            'with_contract_foreigners' => (clone $baseQuery)->whereHas('activeContract')->foreign()->count(),
            'without_contract' => (clone $baseQuery)->whereDoesntHave('activeContract')->count(),
            'without_contract_nationals' => (clone $baseQuery)->whereDoesntHave('activeContract')->national()->count(),
            'without_contract_foreigners' => (clone $baseQuery)->whereDoesntHave('activeContract')->foreign()->count(),
            'terminated' => (clone $baseQuery)->where('status', 'terminated')->count(),
            'terminated_nationals' => (clone $baseQuery)->where('status', 'terminated')->national()->count(),
            'terminated_foreigners' => (clone $baseQuery)->where('status', 'terminated')->foreign()->count(),
            'inactive' => (clone $baseQuery)->where('status', 'inactive')->count(),
            'expired_contracts' => (clone $baseQuery)->where($expiredContractConstraint)->count(),
            'homologated_contracts' => (clone $baseQuery)->whereHas('activeContract', fn ($q) => $q->where('is_homologated', true))->count(),
            'non_homologated_contracts' => (clone $baseQuery)->whereHas('activeContract', fn ($q) => $q->where('is_homologated', false))->count(),
            'homologated_nationals' => (clone $baseQuery)->whereHas('activeContract', fn ($q) => $q->where('is_homologated', true))->national()->count(),
            'homologated_foreigners' => (clone $baseQuery)->whereHas('activeContract', fn ($q) => $q->where('is_homologated', true))->foreign()->count(),
            'non_homologated_nationals' => (clone $baseQuery)->whereHas('activeContract', fn ($q) => $q->where('is_homologated', false))->national()->count(),
            'non_homologated_foreigners' => (clone $baseQuery)->whereHas('activeContract', fn ($q) => $q->where('is_homologated', false))->foreign()->count(),
            'nationals' => (clone $baseQuery)->national()->count(),
            'foreigners' => (clone $baseQuery)->foreign()->count(),
            'active_nationals' => (clone $baseQuery)->where('status', 'active')->national()->count(),
            'active_foreigners' => (clone $baseQuery)->where('status', 'active')->foreign()->count(),
        ];

        $employees = (clone $baseQuery)
            ->with([
                'department',
                'branch:id,name,code,is_headquarter',
                'departments:id,name',
                'position',
                'activeContract',
                'latestContract',
                'documents' => fn ($dq) => $dq->select('id', 'employee_id', 'name', 'document_type', 'file_path', 'original_name', 'mime_type', 'created_at')->orderByDesc('id'),
            ])
            ->when($request->filled('nationality_scope'), function ($q) use ($request): void {
                $scope = $request->string('nationality_scope')->toString();
                if ($scope === 'national') {
                    $q->national();
                } elseif ($scope === 'foreign') {
                    $q->foreign();
                }
            })
            ->when($request->filled('approval_status'), fn ($q) => $q->where('approval_status', $request->string('approval_status')))
            ->when($request->filled('contract_status'), function ($q) use ($request, $expiredContractConstraint): void {
                $cs = $request->string('contract_status')->toString();
                if ($cs === 'with_contract') {
                    $q->whereHas('activeContract');
                } elseif ($cs === 'without_contract') {
                    $q->whereDoesntHave('activeContract');
                } elseif ($cs === 'expired_contract') {
                    $q->where($expiredContractConstraint);
                }
            })
            ->when($request->filled('homologation'), function ($q) use ($request): void {
                $hom = strtolower($request->string('homologation')->toString());
                if (in_array($hom, ['1', 'true', 'homologated'], true)) {
                    $q->whereHas('activeContract', fn ($cq) => $cq->where('is_homologated', true));
                } elseif (in_array($hom, ['0', 'false', 'non_homologated'], true)) {
                    $q->whereHas('activeContract', fn ($cq) => $cq->where('is_homologated', false));
                }
            })
            ->when($request->filled('status'), function ($q) use ($request, $expiredContractConstraint) {
                $statusFilter = $request->string('status')->toString();
                if ($statusFilter === 'pending') {
                    $q->where('approval_status', 'pending');
                } elseif ($statusFilter === 'expired_contract') {
                    $q->where($expiredContractConstraint);
                } else {
                    $q->where('status', $statusFilter);
                }
            })
            ->when($request->filled('sort_by'), function ($q) use ($request): void {
                $q->orderBy($request->string('sort_by'), $request->string('sort_dir', 'asc'));
            }, function ($q): void {
                $q->orderByRaw('CASE WHEN sort_order IS NULL THEN 1 ELSE 0 END ASC')
                    ->orderBy('sort_order', 'asc')
                    ->orderBy('first_name', 'asc')
                    ->orderBy('id', 'asc');
            })
            ->paginate($request->integer('per_page', 15));

        return $this->paginated(EmployeeListResource::collection($employees), 'Operação realizada com sucesso', [
            'summary' => $summary,
        ]);
    }

    public function store(StoreEmployeeRequest $request): JsonResponse
    {
        $this->authorize('create', Employee::class);

        $validated = $request->validated();
        $allowedDeptIds = $request->user()?->allowedDepartmentIds();
        if ($allowedDeptIds !== null) {
            $deptId = isset($validated['department_id']) ? (int) $validated['department_id'] : null;
            if (! $deptId || ! in_array($deptId, $allowedDeptIds, true)) {
                return $this->error('Sem permissão para criar funcionário fora dos departamentos atribuídos.', 403);
            }
        }

        $employee = DB::transaction(function () use ($request, $validated) {
            $employeeData = collect($validated)->except([
                'contract_type',
                'base_salary',
                'annual_bonus_target',
                'salary_frequency',
                'work_hours_per_week',
                'contract_start_date',
                'contract_end_date',
                'contract_signed_at',
                'contract_notes',
                'contract_file',
                'contract_is_homologated',
                'contract_homologated_at',
                'contract_homologation_document',
                'documents',
                'document_names',
                'document_types',
            ])->toArray();

            if (empty($employeeData['employee_code'])) {
                $employeeData['employee_code'] = $this->generateEmployeeCode(
                    isset($employeeData['tenant_id']) ? (int) $employeeData['tenant_id'] : null
                );
            }

            if ($request->hasFile('photo')) {
                $photoFile = $request->file('photo');
                $cldPhoto = app(CloudinaryService::class)->upload(
                    $photoFile,
                    'humancore/tenants/'.($employeeData['tenant_id'] ?? tenant_id()).'/photos',
                    'image'
                );
                $employeeData['photo_path'] = $cldPhoto['url'];
            }

            /** @var Employee $employee */
            $employeeData['approval_status'] = 'pending';
            $employeeData['approved_by'] = null;
            $employeeData['approved_at'] = null;
            $employee = Employee::query()->create($employeeData);

            // 1. Criar contrato caso tenham sido preenchidas informações de contrato
            $hasContractInfo = $request->filled('contract_type') ||
                $request->filled('base_salary') ||
                $request->filled('contract_start_date') ||
                $request->hasFile('contract_file');

            if ($hasContractInfo) {
                $contractDocPath = null;
                $contractFile = null;
                if ($request->hasFile('contract_file')) {
                    $contractFile = $request->file('contract_file');
                    $cldContract = app(CloudinaryService::class)->upload(
                        $contractFile,
                        'humancore/tenants/'.$employee->tenant_id.'/contracts',
                        'auto'
                    );
                    $contractDocPath = $cldContract['url'];
                }

                $homologationDocPath = null;
                $homologationFile = null;
                $homologationUpload = null;
                if ($request->hasFile('contract_homologation_document')) {
                    $homologationFile = $request->file('contract_homologation_document');
                    $homologationUpload = app(CloudinaryService::class)->upload(
                        $homologationFile,
                        'humancore/tenants/'.$employee->tenant_id.'/contracts/homologations',
                        'auto'
                    );
                    $homologationDocPath = $homologationUpload['url'];
                }

                $isHomologated = $request->boolean('contract_is_homologated');

                EmployeeContract::query()->create([
                    'employee_id' => $employee->id,
                    'tenant_id' => $employee->tenant_id,
                    'position_id' => $employee->position_id,
                    'department_id' => $employee->department_id,
                    'manager_id' => $employee->manager_id,
                    'contract_type' => $validated['contract_type'] ?? 'permanent',
                    'base_salary' => $validated['base_salary'] ?? 0,
                    'annual_bonus_target' => $validated['annual_bonus_target'] ?? null,
                    'salary_frequency' => $validated['salary_frequency'] ?? 'monthly',
                    'work_hours_per_week' => $validated['work_hours_per_week'] ?? 40,
                    'start_date' => $validated['contract_start_date'] ?? ($employee->hired_at ?? now()->toDateString()),
                    'end_date' => $validated['contract_end_date'] ?? null,
                    'signed_at' => $validated['contract_signed_at'] ?? null,
                    'document_path' => $contractDocPath,
                    'notes' => $validated['contract_notes'] ?? null,
                    'is_active' => true,
                    'is_homologated' => $isHomologated,
                    'homologated_at' => $isHomologated ? ($validated['contract_homologated_at'] ?? now()->toDateString()) : null,
                    'homologation_document_path' => $homologationDocPath,
                ]);

                if ($homologationDocPath && $homologationFile) {
                    EmployeeDocument::query()->create([
                        'employee_id' => $employee->id,
                        'tenant_id' => $employee->tenant_id,
                        'uploader_id' => $request->user()->id,
                        'name' => 'Comprovativo de Homologação do Contrato',
                        'document_type' => 'homologation',
                        'file_path' => $homologationDocPath,
                        'original_name' => $homologationFile->getClientOriginalName(),
                        'mime_type' => $homologationFile->getMimeType(),
                        'file_size' => $homologationUpload['bytes'] ?? $homologationFile->getSize(),
                        'is_confidential' => false,
                        'is_verified' => true,
                    ]);
                }

                if ($contractDocPath && $contractFile) {
                    EmployeeDocument::query()->create([
                        'employee_id' => $employee->id,
                        'tenant_id' => $employee->tenant_id,
                        'uploader_id' => $request->user()->id,
                        'name' => 'Contrato de Trabalho',
                        'document_type' => 'contract',
                        'file_path' => $contractDocPath,
                        'original_name' => $contractFile->getClientOriginalName(),
                        'mime_type' => $contractFile->getMimeType(),
                        'file_size' => $contractFile->getSize(),
                        'is_confidential' => false,
                        'is_verified' => false,
                    ]);
                }
            }

            // 2. Registar documentos adicionais enviados (Imagens ou PDFs)
            if ($request->hasFile('documents')) {
                $files = $request->file('documents');
                $docNames = $request->input('document_names', []);
                $docTypes = $request->input('document_types', []);
                $cld = app(CloudinaryService::class);

                foreach ($files as $idx => $docFile) {
                    $folder = 'humancore/tenants/'.$employee->tenant_id.'/documents';
                    $uploadRes = $cld->upload($docFile, $folder, 'auto');
                    $docUrl = $uploadRes['url'];

                    EmployeeDocument::query()->create([
                        'employee_id' => $employee->id,
                        'tenant_id' => $employee->tenant_id,
                        'uploader_id' => $request->user()->id,
                        'name' => $docNames[$idx] ?? $docFile->getClientOriginalName(),
                        'document_type' => $docTypes[$idx] ?? 'other',
                        'file_path' => $docUrl,
                        'original_name' => $docFile->getClientOriginalName(),
                        'mime_type' => $docFile->getMimeType(),
                        'file_size' => $uploadRes['bytes'] ?? $docFile->getSize(),
                        'is_confidential' => false,
                        'is_verified' => false,
                    ]);
                }
            }

            return $employee;
        });

        return $this->success(
            new EmployeeResource($employee->load('department', 'branch', 'position', 'manager', 'activeContract', 'documents')),
            'Funcionário criado com sucesso.',
            201,
        );
    }

    public function show(Employee $employee): JsonResponse
    {
        $this->authorize('view', $employee);

        return $this->success(new EmployeeResource($employee->load('department', 'branch', 'departments:id,name', 'position', 'manager', 'activeContract', 'latestContract', 'activeSchedule.shift')));
    }

    public function update(UpdateEmployeeRequest $request, Employee $employee): JsonResponse
    {
        $this->authorize('update', $employee);

        $data = $request->validated();
        $user = $request->user();
        $fieldGroups = [
            'personal_identity' => ['first_name', 'last_name', 'birth_date', 'gender', 'marital_status', 'nationality', 'foreign_residency_type', 'id_document_type', 'id_document_number', 'id_document_expiry'],
            'fiscal_ids' => ['tax_id', 'social_security_id'],
            'contact_address' => ['email', 'phone', 'alternative_phone', 'address', 'city', 'state', 'country', 'postal_code'],
            'organization' => ['department_id', 'branch_id', 'position_id', 'manager_id', 'hired_at', 'probation_end', 'status', 'is_in_rent', 'termination_at', 'termination_reason'],
            'salary' => ['overtime_hourly_rate'],
        ];

        foreach ($fieldGroups as $fieldGroup => $columns) {
            if ($user->hasFieldPermission('employee', $fieldGroup, 'edit')) {
                continue;
            }
            foreach ($columns as $column) {
                if (! array_key_exists($column, $data)) {
                    continue;
                }
                $currentValue = $employee->{$column};
                if ($currentValue instanceof \DateTimeInterface) {
                    $currentValue = $currentValue->format('Y-m-d');
                }
                if ((string) ($data[$column] ?? '') !== (string) ($currentValue ?? '')) {
                    return $this->error("Sem permissão para alterar o campo {$column}.", 403);
                }
                unset($data[$column]);
            }
        }

        if ($request->hasFile('photo')) {
            $tenantId = tenant_id() ?? $employee->tenant_id;
            $cld = app(CloudinaryService::class)->upload(
                $request->file('photo'),
                'humancore/tenants/'.$tenantId.'/photos',
                'image'
            );
            $data['photo_path'] = $cld['url'];
        }

        if (array_key_exists('approval_status', $data) && $data['approval_status'] !== ($employee->approval_status ?? 'approved')) {
            if ($data['approval_status'] === 'approved' && $employee->documents()->where('is_verified', false)->exists()) {
                return $this->error('Verifique todos os documentos anexados antes de aprovar o funcionário.', 422);
            }
            $data['approved_by'] = $data['approval_status'] === 'approved' ? $user->id : null;
            $data['approved_at'] = $data['approval_status'] === 'approved' ? now() : null;
        }

        if (($data['status'] ?? null) === 'active' && $employee->status !== 'active') {
            $data['termination_at'] = null;
            $data['termination_reason'] = null;
        }

        $employee->update($data);

        return $this->success(new EmployeeResource($employee->fresh()->load('department', 'position', 'manager', 'activeContract', 'latestContract', 'activeSchedule.shift')), 'Funcionário atualizado com sucesso.');
    }

    public function reactivate(Request $request, Employee $employee): JsonResponse
    {
        $this->authorize('update', $employee);

        if (! $request->user()->hasFieldPermission('employee', 'organization', 'edit')) {
            return $this->error('Sem permissão para alterar o estado do funcionário.', 403);
        }

        DB::transaction(function () use ($employee): void {
            $employee->update([
                'status' => 'active',
                'termination_at' => null,
                'termination_reason' => null,
            ]);
        });

        return $this->success(
            new EmployeeResource($employee->fresh()->load('department', 'departments:id,name', 'position', 'manager', 'activeContract', 'latestContract', 'activeSchedule.shift')),
            'Funcionário reativado com sucesso.',
        );
    }

    public function toggleListingVisibility(Request $request, Employee $employee): JsonResponse
    {
        $this->authorize('update', $employee);

        $validated = $request->validate([
            'hide_from_listing' => ['required', 'boolean'],
        ]);

        $employee->update([
            'hide_from_listing' => (bool) $validated['hide_from_listing'],
        ]);

        $msg = $employee->hide_from_listing
            ? 'Funcionário ocultado da listagem.'
            : 'Funcionário restaurado na listagem.';

        return $this->success(
            new EmployeeListResource($employee->fresh(['department', 'departments:id,name', 'position', 'activeContract', 'latestContract'])),
            $msg,
        );
    }

    public function toggleRent(Request $request, Employee $employee): JsonResponse
    {
        $this->authorize('update', $employee);

        if (! $request->user()->hasFieldPermission('employee', 'organization', 'edit')) {
            return $this->error('Sem permissão para alterar a situação RENT do funcionário.', 403);
        }

        $validated = $request->validate([
            'is_in_rent' => ['required', 'boolean'],
        ]);

        $employee->update([
            'is_in_rent' => (bool) $validated['is_in_rent'],
        ]);

        $msg = $employee->is_in_rent
            ? 'Funcionário marcado como incluído na lista RENT.'
            : 'Funcionário marcado como não incluído na lista RENT.';

        return $this->success(
            new EmployeeListResource($employee->fresh(['department', 'departments:id,name', 'position', 'activeContract', 'latestContract'])),
            $msg,
        );
    }

    public function updateApproval(Request $request, Employee $employee): JsonResponse
    {
        $user = $request->user();
        if (! $user->can('approve_employee') && ! $user->can('update_employee') && ! $user->hasRole('super-admin')) {
            $this->authorize('update', $employee);
        }

        $allowedDeptIds = $user->allowedDepartmentIds();
        if ($allowedDeptIds !== null && ! in_array((int) $employee->department_id, $allowedDeptIds, true)) {
            return $this->error('Sem permissão para aprovar funcionários fora dos departamentos atribuídos.', 403);
        }

        $validated = $request->validate([
            'approval_status' => ['required', 'in:pending,approved'],
        ]);

        $targetStatus = $validated['approval_status'];
        if ($targetStatus === 'approved' && $employee->documents()->where('is_verified', false)->exists()) {
            return $this->error('Todos os documentos anexados devem ser verificados antes de aprovar o funcionário.', 422);
        }

        $employee->update([
            'approval_status' => $targetStatus,
            'approved_by' => $targetStatus === 'approved' ? $user->id : null,
            'approved_at' => $targetStatus === 'approved' ? now() : null,
        ]);

        return $this->success(
            new EmployeeResource($employee->fresh()->load('department', 'position', 'manager', 'activeContract', 'latestContract', 'activeSchedule.shift')),
            $targetStatus === 'approved' ? 'Funcionário aprovado com sucesso.' : 'Funcionário movido para pendente.',
        );
    }

    public function destroy(Employee $employee): JsonResponse
    {
        $this->authorize('delete', $employee);

        $employee->update(['status' => 'inactive']);
        $employee->delete();

        return $this->success(null, 'Funcionário eliminado com sucesso.');
    }

    public function contracts(Employee $employee): JsonResponse
    {
        $this->authorize('viewAny', EmployeeContract::class);

        return $this->success(ContractResource::collection(
            $employee->contracts()->with('position', 'department')->orderByDesc('start_date')->orderByDesc('id')->get()
        ));
    }

    public function storeContract(StoreContractRequest $request, Employee $employee): JsonResponse
    {
        $this->authorize('create', EmployeeContract::class);

        if (! $employee->isApproved()) {
            return $this->error('O funcionário aguarda aprovação e verificação dos documentos.', 422);
        }

        $data = $request->validated();
        $data['employee_id'] = $employee->id;
        $data['tenant_id'] = $employee->tenant_id;

        $documentPath = null;
        $uploadedDocument = null;
        $contractFile = null;
        if ($request->hasFile('document')) {
            $contractFile = $request->file('document');
            $uploadedDocument = app(CloudinaryService::class)->upload(
                $contractFile,
                'humancore/tenants/'.$employee->tenant_id.'/contracts',
                'auto'
            );
            $documentPath = $uploadedDocument['url'];
        }
        unset($data['document']);
        $data['document_path'] = $documentPath;

        $homologationFile = null;
        $uploadedHomologation = null;
        if ($request->hasFile('homologation_document')) {
            $homologationFile = $request->file('homologation_document');
            $uploadedHomologation = app(CloudinaryService::class)->upload(
                $homologationFile,
                'humancore/tenants/'.$employee->tenant_id.'/contracts/homologations',
                'auto'
            );
            $data['homologation_document_path'] = $uploadedHomologation['url'];
        }
        unset($data['homologation_document']);

        if (array_key_exists('is_homologated', $data)) {
            $data['is_homologated'] = (bool) $data['is_homologated'];
            $data['homologated_at'] = $data['is_homologated']
                ? ($data['homologated_at'] ?? now()->toDateString())
                : null;
        }

        $contract = DB::transaction(function () use ($employee, $data, $request, $contractFile, $uploadedDocument, $homologationFile, $uploadedHomologation) {
            EmployeeContract::query()
                ->where('employee_id', $employee->id)
                ->update(['is_active' => false]);
            $data['is_active'] = true;
            $contract = EmployeeContract::query()->create($data);
            $employee->update([
                'status' => 'active',
                'termination_at' => null,
                'termination_reason' => null,
                'position_id' => $contract->position_id,
                'department_id' => $contract->department_id,
                'manager_id' => $contract->manager_id,
            ]);

            if ($contractFile && $uploadedDocument) {
                EmployeeDocument::query()->create([
                    'employee_id' => $employee->id,
                    'tenant_id' => $employee->tenant_id,
                    'uploader_id' => $request->user()->id,
                    'name' => 'Contrato de Trabalho - '.$contract->start_date->format('Y-m-d'),
                    'document_type' => 'contract',
                    'file_path' => $uploadedDocument['url'],
                    'original_name' => $contractFile->getClientOriginalName(),
                    'mime_type' => $contractFile->getMimeType(),
                    'file_size' => $uploadedDocument['bytes'] ?? $contractFile->getSize(),
                    'is_confidential' => false,
                ]);
            }

            if ($homologationFile && $uploadedHomologation) {
                EmployeeDocument::query()->create([
                    'employee_id' => $employee->id,
                    'tenant_id' => $employee->tenant_id,
                    'uploader_id' => $request->user()->id,
                    'name' => 'Comprovativo de Homologação - '.$contract->start_date->format('Y-m-d'),
                    'document_type' => 'homologation',
                    'file_path' => $uploadedHomologation['url'],
                    'original_name' => $homologationFile->getClientOriginalName(),
                    'mime_type' => $homologationFile->getMimeType(),
                    'file_size' => $uploadedHomologation['bytes'] ?? $homologationFile->getSize(),
                    'is_confidential' => false,
                    'is_verified' => true,
                ]);
            }

            return $contract;
        });

        return $this->success(new ContractResource($contract->load('position', 'department')), 'Contrato criado com sucesso.', 201);
    }

    public function timeline(Request $request, Employee $employee, EmployeeHistoryService $historyService): JsonResponse
    {
        $this->authorize('view', $employee);

        $timeline = $historyService->forEmployee($employee, [
            'category' => $request->input('category'),
            'search' => $request->input('search'),
        ]);

        return $this->success($timeline);
    }

    public function reorder(Request $request): JsonResponse
    {
        $this->authorize('reorder', Employee::class);

        $validated = $request->validate([
            'employee_ids' => ['required', 'array', 'min:1'],
            'employee_ids.*' => ['integer', 'distinct'],
        ]);

        $submittedIds = array_values(array_map('intval', $validated['employee_ids']));
        $allowedDeptIds = $request->user()?->allowedDepartmentIds();

        $orderedIds = DB::transaction(function () use ($submittedIds, $allowedDeptIds): array {
            $hasNullSortOrder = Employee::query()->whereNull('sort_order')->exists();
            if ($hasNullSortOrder) {
                $allIds = Employee::query()
                    ->orderByRaw('CASE WHEN sort_order IS NULL THEN 1 ELSE 0 END ASC')
                    ->orderBy('sort_order', 'asc')
                    ->orderBy('first_name', 'asc')
                    ->orderBy('id', 'asc')
                    ->pluck('id');

                foreach ($allIds as $index => $empId) {
                    DB::table('employees')
                        ->where('id', $empId)
                        ->update(['sort_order' => $index + 1]);
                }
            }

            $matched = Employee::query()
                ->whereIn('id', $submittedIds)
                ->when($allowedDeptIds !== null, function ($q) use ($allowedDeptIds): void {
                    $q->where(function ($sub) use ($allowedDeptIds): void {
                        $sub->whereIn('department_id', $allowedDeptIds)
                            ->orWhereHas('departments', fn ($dq) => $dq->whereIn('departments.id', $allowedDeptIds));
                    });
                })
                ->get(['id', 'sort_order'])
                ->keyBy('id');

            $filteredIds = array_values(array_filter($submittedIds, fn (int $id) => $matched->has($id)));
            if ($filteredIds === []) {
                return [];
            }

            $slots = collect($filteredIds)
                ->map(fn (int $id) => (int) ($matched->get($id)?->sort_order ?? 0))
                ->sort()
                ->values()
                ->all();

            foreach ($filteredIds as $index => $empId) {
                DB::table('employees')
                    ->where('id', $empId)
                    ->update(['sort_order' => $slots[$index]]);
            }

            return $filteredIds;
        });

        return $this->success(['employee_ids' => $orderedIds], 'Ordem dos funcionários atualizada com sucesso.');
    }

    protected function generateEmployeeCode(?int $tenantId = null): string
    {
        $baseQuery = Employee::withTrashed()
            ->when($tenantId !== null, fn ($q) => $q->forTenant($tenantId));

        $maxNumber = (clone $baseQuery)
            ->where('employee_code', 'like', 'EMP-%')
            ->pluck('employee_code')
            ->reduce(function (int $carry, mixed $code): int {
                if (preg_match('/^EMP-(\d+)$/i', (string) $code, $matches)) {
                    return max($carry, (int) $matches[1]);
                }

                return $carry;
            }, 0);

        $nextNumber = $maxNumber + 1;
        do {
            $candidate = 'EMP-'.str_pad((string) $nextNumber, 4, '0', STR_PAD_LEFT);
            $nextNumber++;
        } while ((clone $baseQuery)->where('employee_code', $candidate)->exists());

        return $candidate;
    }
}
