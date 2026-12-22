<?php

namespace App\Http\Controllers\Api\V1\Contract;

use App\Http\Controllers\Api\V1\BaseController;
use App\Http\Requests\V1\Employee\StoreContractRequest;
use App\Http\Resources\V1\ContractResource;
use App\Models\EmployeeAsset;
use App\Models\EmployeeContract;
use App\Models\EmployeeContractVersion;
use App\Models\EmployeeDocument;
use App\Models\Tenant;
use App\Services\CloudinaryService;
use App\Services\Contract\ContractTerminationService;
use App\Services\Contract\ContractVersioningService;
use App\Services\Report\ModuleReportPdfService;
use App\Support\PdfDocument;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\Response;

class ContractController extends BaseController
{
    public function index(Request $request): JsonResponse
    {
        $this->authorize('viewAny', EmployeeContract::class);

        $allowedDeptIds = $request->user()?->allowedDepartmentIds();

        $baseQuery = $this->buildFilteredQuery($request, $allowedDeptIds);

        $summary = [
            'total' => (clone $baseQuery)->count(),
            'active' => (clone $baseQuery)
                ->where('is_active', true)
                ->where(fn ($q) => $q->whereNull('end_date')->orWhereDate('end_date', '>=', today()))
                ->count(),
            'homologated' => (clone $baseQuery)->where('is_homologated', true)->count(),
            'non_homologated' => (clone $baseQuery)->where('is_homologated', false)->count(),
            'expiring_soon' => (clone $baseQuery)
                ->where('is_active', true)
                ->whereNotNull('end_date')
                ->whereBetween('end_date', [today(), today()->addDays(60)])
                ->count(),
            'expired' => (clone $baseQuery)
                ->whereNull('terminated_at')
                ->whereNotNull('end_date')
                ->whereDate('end_date', '<', today())
                ->count(),
            'inactive' => (clone $baseQuery)->where('is_active', false)->count(),
            'terminated' => (clone $baseQuery)->whereNotNull('terminated_at')->count(),
        ];

        $contracts = (clone $baseQuery)
            ->with(['employee:id,first_name,last_name,employee_code,department_id,nationality,status', 'position:id,title', 'department:id,name', 'latestVersion']);

        $this->applyStatusAndHomologationFilters($contracts, $request);

        $paginated = $contracts
            ->orderByDesc('created_at')
            ->paginate($request->integer('per_page', 15));

        return $this->paginated(ContractResource::collection($paginated), 'Operação realizada com sucesso', [
            'summary' => $summary,
        ]);
    }

    private function buildFilteredQuery(Request $request, ?array $allowedDeptIds)
    {
        return EmployeeContract::query()
            ->when($allowedDeptIds !== null, fn ($q) => $q->whereHas('employee', fn ($eq) => $eq->whereIn('department_id', $allowedDeptIds)))
            ->when($request->filled('employee_id'), fn ($q) => $q->where('employee_id', $request->integer('employee_id')))
            ->when($request->filled('department_id'), function ($q) use ($request): void {
                $deptId = $request->integer('department_id');
                $q->where(function ($sub) use ($deptId): void {
                    $sub->where('department_id', $deptId)
                        ->orWhereHas('employee', function ($eq) use ($deptId): void {
                            $eq->where('department_id', $deptId)
                                ->orWhereHas('departments', fn ($dq) => $dq->where('departments.id', $deptId));
                        });
                });
            })
            ->when($request->filled('type'), fn ($q) => $q->where('contract_type', (string) $request->input('type')))
            ->when($request->filled('nationality_scope'), function ($q) use ($request): void {
                $scope = strtolower((string) $request->input('nationality_scope'));
                if ($scope === 'national') {
                    $q->whereHas('employee', fn ($eq) => $eq->national());
                } elseif ($scope === 'foreign') {
                    $q->whereHas('employee', fn ($eq) => $eq->foreign());
                }
            })
            ->when($request->filled('search'), function ($q) use ($request) {
                $term = (string) $request->input('search');
                $q->where(function ($sq) use ($term) {
                    $sq->whereHas('employee', function ($eq) use ($term) {
                        $eq->where('first_name', 'like', "%{$term}%")
                            ->orWhere('last_name', 'like', "%{$term}%")
                            ->orWhere('employee_code', 'like', "%{$term}%");
                    })
                        ->orWhereHas('department', fn ($dq) => $dq->where('name', 'like', "%{$term}%"))
                        ->orWhereHas('position', fn ($pq) => $pq->where('title', 'like', "%{$term}%"));
                });
            });
    }

    private function applyStatusAndHomologationFilters($query, Request $request): void
    {
        if ($request->filled('status')) {
            $status = strtolower((string) $request->input('status'));
            if (in_array($status, ['1', 'true', 'active'], true)) {
                $query->where('is_active', true)
                    ->where(fn ($q) => $q->whereNull('end_date')->orWhereDate('end_date', '>=', today()));
            } elseif (in_array($status, ['0', 'false', 'inactive'], true)) {
                $query->where('is_active', false);
            } elseif ($status === 'expired') {
                $query->whereNull('terminated_at')
                    ->whereNotNull('end_date')
                    ->whereDate('end_date', '<', today());
            } elseif ($status === 'expiring_soon') {
                $query->where('is_active', true)
                    ->whereNotNull('end_date')
                    ->whereBetween('end_date', [today(), today()->addDays(60)]);
            } elseif ($status === 'terminated') {
                $query->whereNotNull('terminated_at');
            }
        }

        if ($request->filled('homologation')) {
            $val = strtolower((string) $request->input('homologation'));
            if (in_array($val, ['1', 'true', 'homologated'], true)) {
                $query->where('is_homologated', true);
            } elseif (in_array($val, ['0', 'false', 'non_homologated'], true)) {
                $query->where('is_homologated', false);
            }
        }

        if ($request->filled('expiring_soon')) {
            $query->whereNotNull('end_date')
                ->whereBetween('end_date', [now(), now()->addDays($request->integer('expiring_days', 60))]);
        }
    }

    public function show(EmployeeContract $contract): JsonResponse
    {
        $this->authorize('view', $contract);

        return $this->success(new ContractResource($contract->load('employee', 'position', 'department', 'manager', 'latestVersion')));
    }

    public function update(StoreContractRequest $request, EmployeeContract $contract, ContractVersioningService $versioningService): JsonResponse
    {
        $this->authorize('update', $contract);

        $data = $request->validated();
        $updateReason = trim((string) ($data['update_reason'] ?? ''));
        unset($data['update_reason']);
        $user = $request->user();
        if (
            array_key_exists('base_salary', $data)
            && (float) $data['base_salary'] !== (float) $contract->base_salary
            && ! $user->hasFieldPermission('contract', 'base_salary', 'edit')
            && ! $user->hasFieldPermission('employee', 'salary', 'edit')
        ) {
            return $this->error('Sem permissão para alterar o salário base do contrato.', 403);
        }
        unset($data['document'], $data['homologation_document']);
        $uploaded = null;
        $file = null;

        if ($request->hasFile('document')) {
            $file = $request->file('document');
            $uploaded = app(CloudinaryService::class)->upload(
                $file,
                'humancore/tenants/'.$contract->tenant_id.'/contracts',
                'auto'
            );
            $data['document_path'] = $uploaded['url'];
        }

        $homologationFile = null;
        $homologationUploaded = null;
        if ($request->hasFile('homologation_document')) {
            $homologationFile = $request->file('homologation_document');
            $homologationUploaded = app(CloudinaryService::class)->upload(
                $homologationFile,
                'humancore/tenants/'.$contract->tenant_id.'/contracts/homologations',
                'auto'
            );
            $data['homologation_document_path'] = $homologationUploaded['url'];
        }

        if (array_key_exists('is_homologated', $data)) {
            $data['is_homologated'] = (bool) $data['is_homologated'];
            $data['homologated_at'] = $data['is_homologated']
                ? ($data['homologated_at'] ?? $contract->homologated_at?->toDateString() ?? now()->toDateString())
                : null;
        }

        if ($contract->terminated_at === null && $contract->termination_type === null && ! array_key_exists('is_active', $data)) {
            $effectiveEndDate = array_key_exists('end_date', $data)
                ? $data['end_date']
                : $contract->end_date?->toDateString();

            if ($effectiveEndDate !== null && Carbon::parse($effectiveEndDate)->lt(today())) {
                $data['is_active'] = false;
            } elseif (! $contract->is_active) {
                $hasOtherActive = EmployeeContract::query()
                    ->where('employee_id', $contract->employee_id)
                    ->where('id', '!=', $contract->id)
                    ->where('is_active', true)
                    ->exists();
                if (! $hasOtherActive) {
                    $data['is_active'] = true;
                }
            }
        }

        DB::transaction(function () use ($contract, $data, $file, $uploaded, $homologationFile, $homologationUploaded, $request, $versioningService, $updateReason, $user): void {
            $versioningService->recordInitialVersionIfMissing($contract, $user?->id);
            $beforeSnapshot = $versioningService->buildSnapshot($contract);

            $contract->update($data);

            if ($file && $uploaded) {
                EmployeeDocument::query()->create([
                    'employee_id' => $contract->employee_id,
                    'tenant_id' => $contract->tenant_id,
                    'uploader_id' => $request->user()->id,
                    'name' => 'Contrato de Trabalho - '.($contract->start_date?->format('Y-m-d') ?? now()->toDateString()),
                    'document_type' => 'contract',
                    'file_path' => $uploaded['url'],
                    'original_name' => $file->getClientOriginalName(),
                    'mime_type' => $file->getMimeType(),
                    'file_size' => $uploaded['bytes'] ?? $file->getSize(),
                    'is_confidential' => false,
                ]);
            }

            if ($homologationFile && $homologationUploaded) {
                EmployeeDocument::query()->create([
                    'employee_id' => $contract->employee_id,
                    'tenant_id' => $contract->tenant_id,
                    'uploader_id' => $request->user()->id,
                    'name' => 'Comprovativo de Homologação - '.($contract->start_date?->format('Y-m-d') ?? now()->toDateString()),
                    'document_type' => 'homologation',
                    'file_path' => $homologationUploaded['url'],
                    'original_name' => $homologationFile->getClientOriginalName(),
                    'mime_type' => $homologationFile->getMimeType(),
                    'file_size' => $homologationUploaded['bytes'] ?? $homologationFile->getSize(),
                    'is_confidential' => false,
                    'is_verified' => true,
                ]);
            }

            if ($contract->is_active && $contract->employee) {
                $contract->employee->update([
                    'position_id' => $contract->position_id,
                    'department_id' => $contract->department_id,
                    'manager_id' => $contract->manager_id,
                ]);
            }

            $versioningService->recordUpdateVersion(
                contract: $contract,
                beforeSnapshot: $beforeSnapshot,
                reason: $updateReason,
                userId: $user?->id,
            );
        });

        return $this->success(
            new ContractResource($contract->fresh(['employee', 'position', 'department', 'manager', 'latestVersion'])),
            'Contrato atualizado com sucesso.'
        );
    }

    public function versions(EmployeeContract $contract, ContractVersioningService $versioningService): JsonResponse
    {
        $this->authorize('view', $contract);

        $versioningService->recordInitialVersionIfMissing($contract);

        $versions = $contract->versions()
            ->with(['changedBy:id,name,email', 'restoredFrom:id,version_number'])
            ->get()
            ->map(fn (EmployeeContractVersion $v) => [
                'id' => $v->id,
                'contract_id' => $v->contract_id,
                'version_number' => $v->version_number,
                'action' => $v->action,
                'reason' => $v->reason,
                'snapshot' => $v->snapshot,
                'changes' => $v->changes,
                'changed_by' => $v->changedBy ? [
                    'id' => $v->changedBy->id,
                    'name' => $v->changedBy->name,
                    'email' => $v->changedBy->email,
                ] : null,
                'restored_from_version_number' => $v->restoredFrom?->version_number,
                'created_at' => $v->created_at?->toIso8601String(),
            ])
            ->values();

        return $this->success([
            'current_version' => (int) ($contract->current_version ?? 1),
            'versions' => $versions,
        ]);
    }

    public function restoreVersion(
        Request $request,
        EmployeeContract $contract,
        EmployeeContractVersion $version,
        ContractVersioningService $versioningService,
    ): JsonResponse {
        $this->authorize('update', $contract);

        if ((int) $version->contract_id !== (int) $contract->id) {
            return $this->error('A versão selecionada não pertence a este contrato.', 404);
        }

        $validated = $request->validate([
            'reason' => ['nullable', 'string', 'min:3', 'max:2000'],
        ]);

        $restored = $versioningService->restoreVersion(
            contract: $contract,
            targetVersion: $version,
            reason: $validated['reason'] ?? null,
            userId: $request->user()?->id,
        );

        return $this->success(
            new ContractResource($restored),
            "Contrato restaurado para a versão v{$version->version_number}."
        );
    }

    public function homologate(Request $request, EmployeeContract $contract): JsonResponse
    {
        $this->authorize('update', $contract);

        $validated = $request->validate([
            'is_homologated' => ['required', 'boolean'],
            'homologated_at' => ['nullable', 'date'],
            'homologation_document' => ['nullable', 'file', 'mimes:pdf,doc,docx,jpg,jpeg,png,webp', 'max:10240'],
        ]);

        $isHomologated = (bool) $validated['is_homologated'];
        $contract->loadMissing('employee');

        if ($isHomologated && $contract->employee?->isForeign()) {
            $hasDocument = $request->hasFile('homologation_document') || ! empty($contract->homologation_document_path);
            if (! $hasDocument) {
                return $this->error(
                    'Para funcionários estrangeiros é obrigatório anexar o comprovativo de homologação do contrato.',
                    422,
                    ['homologation_document' => ['Para funcionários estrangeiros é obrigatório anexar o comprovativo de homologação do contrato.']],
                );
            }
        }

        $homologationPath = $contract->homologation_document_path;
        $homologationFile = null;
        $homologationUploaded = null;

        if ($request->hasFile('homologation_document')) {
            $homologationFile = $request->file('homologation_document');
            $homologationUploaded = app(CloudinaryService::class)->upload(
                $homologationFile,
                'humancore/tenants/'.$contract->tenant_id.'/contracts/homologations',
                'auto'
            );
            $homologationPath = $homologationUploaded['url'];
        }

        DB::transaction(function () use ($contract, $isHomologated, $validated, $homologationPath, $homologationFile, $homologationUploaded, $request): void {
            $contract->update([
                'is_homologated' => $isHomologated,
                'homologated_at' => $isHomologated
                    ? ($validated['homologated_at'] ?? $contract->homologated_at?->toDateString() ?? now()->toDateString())
                    : null,
                'homologation_document_path' => $homologationPath,
            ]);

            if ($homologationFile && $homologationUploaded) {
                EmployeeDocument::query()->create([
                    'employee_id' => $contract->employee_id,
                    'tenant_id' => $contract->tenant_id,
                    'uploader_id' => $request->user()->id,
                    'name' => 'Comprovativo de Homologação - '.($contract->start_date?->format('Y-m-d') ?? now()->toDateString()),
                    'document_type' => 'homologation',
                    'file_path' => $homologationUploaded['url'],
                    'original_name' => $homologationFile->getClientOriginalName(),
                    'mime_type' => $homologationFile->getMimeType(),
                    'file_size' => $homologationUploaded['bytes'] ?? $homologationFile->getSize(),
                    'is_confidential' => false,
                    'is_verified' => true,
                ]);
            }
        });

        return $this->success(
            new ContractResource($contract->fresh(['employee', 'position', 'department', 'manager'])),
            $isHomologated ? 'Contrato marcado como homologado com sucesso.' : 'Homologação do contrato removida.'
        );
    }

    public function deactivate(Request $request, EmployeeContract $contract): JsonResponse
    {
        $this->authorize('update', $contract);

        $validated = $request->validate([
            'reason' => ['required', 'string', 'max:1000'],
            'end_date' => ['nullable', 'date'],
        ]);

        $endDate = $validated['end_date'] ?? now()->toDateString();
        $reasonText = $validated['reason'];
        $updatedNotes = trim(($contract->notes ? $contract->notes . "\n" : '') . '[Desativado em ' . now()->format('Y-m-d') . ']: ' . $reasonText);

        $contract->update([
            'is_active' => false,
            'end_date' => $endDate,
            'notes' => $updatedNotes,
        ]);

        if ($contract->employee) {
            $contract->employee->update([
                'status' => 'inactive',
                'termination_at' => $endDate,
                'termination_reason' => $reasonText,
            ]);
        }

        return $this->success(new ContractResource($contract->fresh(['employee', 'position', 'department', 'manager'])), 'Contrato desativado com sucesso.');
    }

    public function terminationPreview(Request $request, EmployeeContract $contract, ContractTerminationService $service): JsonResponse
    {
        $this->authorize('view', $contract);

        $validated = $request->validate([
            'termination_type' => ['nullable', 'string', Rule::in(array_keys(ContractTerminationService::TERMINATION_TYPES))],
            'termination_date' => ['nullable', 'date'],
            'termination_reason' => ['nullable', 'string', 'max:2000'],
            'worked_days_in_month' => ['nullable', 'numeric', 'min:0', 'max:31'],
            'months_worked_in_year' => ['nullable', 'numeric', 'min:0', 'max:12'],
            'unused_vacation_days' => ['nullable', 'numeric', 'min:0', 'max:120'],
            'notice_days_required' => ['nullable', 'integer', 'min:0', 'max:180'],
            'notice_days_served' => ['nullable', 'integer', 'min:0', 'max:180'],
            'unjustified_absence_days' => ['nullable', 'numeric', 'min:0', 'max:31'],
            'custom_severance_amount' => ['nullable', 'numeric', 'min:0'],
            'include_vacation_subsidy' => ['nullable', 'boolean'],
            'include_christmas_subsidy' => ['nullable', 'boolean'],
            'include_severance' => ['nullable', 'boolean'],
            'apply_taxes' => ['nullable', 'boolean'],
            'discount_pending_deductions' => ['nullable', 'boolean'],
            'discount_unreturned_assets' => ['nullable', 'boolean'],
            'discount_attendance_pendencies' => ['nullable', 'boolean'],
            'extra_earnings' => ['nullable', 'array'],
            'extra_earnings.*.name' => ['required_with:extra_earnings', 'string', 'max:190'],
            'extra_earnings.*.amount' => ['required_with:extra_earnings', 'numeric', 'min:0'],
            'extra_deductions' => ['nullable', 'array'],
            'extra_deductions.*.name' => ['required_with:extra_deductions', 'string', 'max:190'],
            'extra_deductions.*.amount' => ['required_with:extra_deductions', 'numeric', 'min:0'],
            'asset_updates' => ['nullable', 'array'],
            'asset_updates.*.id' => ['required_with:asset_updates', 'integer'],
            'asset_updates.*.status' => ['nullable', 'string', Rule::in(array_keys(EmployeeAsset::STATUSES))],
            'asset_updates.*.condition' => ['nullable', 'string', Rule::in(array_keys(EmployeeAsset::CONDITIONS))],
            'asset_updates.*.chargeable_amount' => ['nullable', 'numeric', 'min:0'],
            'asset_updates.*.return_notes' => ['nullable', 'string', 'max:1000'],
        ]);

        return $this->success($service->calculatePreview($contract, $validated));
    }

    public function terminate(Request $request, EmployeeContract $contract, ContractTerminationService $service): JsonResponse
    {
        $this->authorize('update', $contract);

        $validated = $request->validate([
            'termination_type' => ['required', 'string', Rule::in(array_keys(ContractTerminationService::TERMINATION_TYPES))],
            'termination_date' => ['required', 'date'],
            'termination_reason' => ['required', 'string', 'max:2000'],
            'worked_days_in_month' => ['nullable', 'numeric', 'min:0', 'max:31'],
            'months_worked_in_year' => ['nullable', 'numeric', 'min:0', 'max:12'],
            'unused_vacation_days' => ['nullable', 'numeric', 'min:0', 'max:120'],
            'notice_days_required' => ['nullable', 'integer', 'min:0', 'max:180'],
            'notice_days_served' => ['nullable', 'integer', 'min:0', 'max:180'],
            'unjustified_absence_days' => ['nullable', 'numeric', 'min:0', 'max:31'],
            'custom_severance_amount' => ['nullable', 'numeric', 'min:0'],
            'include_vacation_subsidy' => ['nullable', 'boolean'],
            'include_christmas_subsidy' => ['nullable', 'boolean'],
            'include_severance' => ['nullable', 'boolean'],
            'apply_taxes' => ['nullable', 'boolean'],
            'discount_pending_deductions' => ['nullable', 'boolean'],
            'discount_unreturned_assets' => ['nullable', 'boolean'],
            'discount_attendance_pendencies' => ['nullable', 'boolean'],
            'extra_earnings' => ['nullable', 'array'],
            'extra_earnings.*.name' => ['required_with:extra_earnings', 'string', 'max:190'],
            'extra_earnings.*.amount' => ['required_with:extra_earnings', 'numeric', 'min:0'],
            'extra_deductions' => ['nullable', 'array'],
            'extra_deductions.*.name' => ['required_with:extra_deductions', 'string', 'max:190'],
            'extra_deductions.*.amount' => ['required_with:extra_deductions', 'numeric', 'min:0'],
            'asset_updates' => ['nullable', 'array'],
            'asset_updates.*.id' => ['required_with:asset_updates', 'integer'],
            'asset_updates.*.status' => ['nullable', 'string', Rule::in(array_keys(EmployeeAsset::STATUSES))],
            'asset_updates.*.condition' => ['nullable', 'string', Rule::in(array_keys(EmployeeAsset::CONDITIONS))],
            'asset_updates.*.chargeable_amount' => ['nullable', 'numeric', 'min:0'],
            'asset_updates.*.return_notes' => ['nullable', 'string', 'max:1000'],
        ]);

        $settlement = $service->executeTermination($contract, $validated, $request->user());

        return $this->success([
            'contract' => new ContractResource($contract->fresh(['employee', 'position', 'department', 'manager'])),
            'settlement' => $settlement,
        ], 'Contrato rescindido e acerto final calculado com sucesso.');
    }

    public function uploadTerminationDocument(Request $request, EmployeeContract $contract, CloudinaryService $cloudinary): JsonResponse
    {
        $this->authorize('update', $contract);

        $request->validate([
            'file' => ['required', 'file', 'mimes:pdf,jpg,jpeg,png,webp,doc,docx', 'max:10240'],
        ]);

        $file = $request->file('file');
        $folder = 'humancore/tenants/'.$contract->tenant_id.'/contracts/terminations';
        $upload = $cloudinary->upload($file, $folder, 'auto');
        $url = (string) ($upload['url'] ?? '');

        if (! str_starts_with($url, 'http://') && ! str_starts_with($url, 'https://')) {
            return $this->error('Falha ao obter URL do Cloudinary para o documento de fecho.', 502);
        }

        $originalName = $file->getClientOriginalName();

        DB::transaction(function () use ($contract, $url, $originalName, $file, $upload, $request): void {
            $contract->update([
                'termination_document_path' => $url,
                'termination_document_name' => $originalName,
                'termination_document_uploaded_at' => now(),
            ]);

            EmployeeDocument::query()->create([
                'employee_id' => $contract->employee_id,
                'tenant_id' => $contract->tenant_id,
                'uploader_id' => $request->user()?->id,
                'name' => 'Termo de Fecho de Contrato Assinado - '.($contract->termination_date?->format('Y-m-d') ?? now()->toDateString()),
                'document_type' => 'termination',
                'file_path' => $url,
                'original_name' => $originalName,
                'mime_type' => $file->getMimeType(),
                'file_size' => $upload['bytes'] ?? $file->getSize(),
                'is_confidential' => false,
                'is_verified' => true,
            ]);
        });

        return $this->success(
            new ContractResource($contract->fresh(['employee', 'position', 'department', 'manager'])),
            'Documento de fecho de contrato carregado com sucesso.'
        );
    }

    public function downloadTerminationDocument(Request $request, EmployeeContract $contract)
    {
        $this->authorize('view', $contract);

        $path = $contract->termination_document_path;
        if (empty($path)) {
            return $this->error('Nenhum documento de fecho carregado para este contrato.', 404);
        }

        if (str_starts_with($path, 'http://') || str_starts_with($path, 'https://')) {
            if (! $request->boolean('inline') && str_contains($path, 'cloudinary.com') && str_contains($path, '/upload/')) {
                $fileName = $contract->termination_document_name ?: "fecho-contrato-{$contract->id}";
                $cleanName = pathinfo($fileName, PATHINFO_FILENAME);
                $cleanName = preg_replace('/[^A-Za-z0-9_-]/', '_', $cleanName) ?: 'fecho-contrato';
                $attachmentUrl = preg_replace('#/upload/(v\d+/)?#', '/upload/fl_attachment:'.$cleanName.'/$1', $path, 1);
                if ($attachmentUrl) {
                    return redirect()->away($attachmentUrl);
                }
            }

            return redirect()->away($path);
        }

        return $this->error('Ficheiro não encontrado.', 404);
    }

    public function templatePdf(Request $request): Response
    {
        $this->authorize('viewAny', EmployeeContract::class);

        $validated = $request->validate([
            'type' => ['nullable', 'in:fixed_term,permanent'],
        ]);

        $type = $validated['type'] ?? 'permanent';
        $tenant = Tenant::query()->findOrFail(tenant_id());

        $pdf = PdfDocument::make('pdf.contract-template', [
            'tenant' => $tenant,
            'contractType' => $type,
            'contract' => null,
            'employee' => null,
        ], 'a4', 'portrait', $request->input('lang', 'pt'));

        $slug = $type === 'fixed_term' ? 'tempo-determinado' : 'tempo-indeterminado';

        return $pdf->download("modelo-contrato-{$slug}.pdf");
    }

    public function contractPdf(Request $request, EmployeeContract $contract): Response
    {
        $this->authorize('view', $contract);

        $contract->loadMissing(['employee.department', 'employee.position', 'position', 'department', 'tenant', 'latestVersion.changedBy']);
        $type = ($contract->contract_type === 'fixed_term' || $contract->end_date !== null)
            ? 'fixed_term'
            : 'permanent';

        $pdf = PdfDocument::make('pdf.contract-template', [
            'tenant' => $contract->tenant,
            'contractType' => $type,
            'contract' => $contract,
            'employee' => $contract->employee,
            'latestVersion' => $contract->latestVersion,
        ], 'a4', 'portrait', $request->input('lang', 'pt'));

        $code = $contract->employee?->employee_code ?? $contract->id;

        return $pdf->download("contrato-{$code}.pdf");
    }

    public function terminationPdf(Request $request, EmployeeContract $contract, ContractTerminationService $service): Response
    {
        $this->authorize('view', $contract);

        $contract->loadMissing(['employee.department', 'employee.position', 'position', 'department', 'tenant']);
        $settlement = is_array($contract->settlement_breakdown) && ! empty($contract->settlement_breakdown['totals'])
            ? $contract->settlement_breakdown
            : $service->calculatePreview($contract, $request->all());

        $pdf = PdfDocument::make('pdf.contract-termination', [
            'contract' => $contract,
            'employee' => $contract->employee,
            'tenant' => $contract->tenant,
            'settlement' => $settlement,
        ], 'a4', 'portrait', $request->input('lang', 'pt'));

        $code = $contract->employee?->employee_code ?? $contract->id;

        return $pdf->download("termo-rescisao-{$code}.pdf");
    }

    public function reportPdf(Request $request, ModuleReportPdfService $pdfService): Response
    {
        $this->authorize('viewAny', EmployeeContract::class);
        $allowedDeptIds = $request->user()?->allowedDepartmentIds();
        $ids = array_values(array_filter((array) $request->input('ids', []), fn ($v) => is_numeric($v)));

        $query = $this->buildFilteredQuery($request, $allowedDeptIds)
            ->with(['employee:id,first_name,last_name,employee_code,department_id,nationality,status', 'position:id,title', 'department:id,name'])
            ->when(count($ids) > 0, fn ($q) => $q->whereIn('id', $ids));

        $this->applyStatusAndHomologationFilters($query, $request);

        $contracts = $query->orderByDesc('created_at')->get();

        $rows = $contracts->map(fn (EmployeeContract $c) => [
            $c->employee?->employee_code ?? '—',
            $c->employee?->full_name ?? "#{$c->employee_id}",
            $c->contract_type,
            $c->position?->title ?? '—',
            $c->department?->name ?? '—',
            $c->start_date?->format('d/m/Y') ?? '—',
            $c->end_date?->format('d/m/Y') ?? 'Sem termo',
            number_format((float) $c->base_salary, 2, ',', '.').' AOA',
            $c->is_active ? 'Ativo' : 'Inativo',
        ])->values()->all();

        $totalBase = (float) $contracts->sum('base_salary');

        return $pdfService->download(
            request: $request,
            title: 'Relatório de Contratos',
            subtitle: 'Listagem geral de contratos de trabalho',
            filename: 'relatorio-contratos-'.now()->format('Ymd-His').'.pdf',
            columns: [
                ['label' => 'Código'],
                ['label' => 'Funcionário'],
                ['label' => 'Tipo'],
                ['label' => 'Cargo'],
                ['label' => 'Departamento'],
                ['label' => 'Início'],
                ['label' => 'Fim'],
                ['label' => 'Salário Base', 'align' => 'right'],
                ['label' => 'Estado'],
            ],
            rows: $rows,
            isSelectedScope: count($ids) > 0,
            filtersSummary: [
                'Tipo' => (string) ($request->input('type') ?? ''),
            ],
            totals: [
                ['label' => 'Contratos', 'value' => (string) count($rows)],
                ['label' => 'Soma Salários Base', 'value' => number_format($totalBase, 2, ',', '.').' AOA'],
            ],
        );
    }
}
