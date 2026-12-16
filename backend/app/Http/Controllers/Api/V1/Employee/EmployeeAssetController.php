<?php

namespace App\Http\Controllers\Api\V1\Employee;

use App\Http\Controllers\Api\V1\BaseController;
use App\Models\AssetCatalogItem;
use App\Models\Employee;
use App\Models\EmployeeAsset;
use App\Services\DocumentStorageService;
use App\Services\Report\ModuleReportPdfService;
use App\Support\PdfDocument;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

class EmployeeAssetController extends BaseController
{
    public function index(Request $request, Employee $employee): JsonResponse
    {
        $this->authorize('view', $employee);

        $assets = EmployeeAsset::query()
            ->where('employee_id', $employee->id)
            ->with(['assignedByUser:id,name', 'catalogItem:id,name,image_url,images'])
            ->orderByRaw("CASE status WHEN 'assigned' THEN 1 WHEN 'damaged_pending' THEN 2 WHEN 'lost_unreturned' THEN 3 WHEN 'maintenance' THEN 4 ELSE 5 END")
            ->orderByDesc('assigned_at')
            ->orderByDesc('id')
            ->get();

        $formatted = $assets->map(fn (EmployeeAsset $asset) => $this->formatAsset($asset))->values();

        $summary = [
            'total_count' => $assets->count(),
            'assigned_count' => $assets->where('status', 'assigned')->count(),
            'returned_count' => $assets->where('status', 'returned')->count(),
            'issue_count' => $assets->filter(fn (EmployeeAsset $a) => in_array($a->status, ['damaged_pending', 'lost_unreturned'], true) || in_array($a->condition, ['damaged', 'lost'], true))->count(),
            'total_estimated_value' => round((float) $assets->sum('estimated_value'), 2),
            'active_assigned_value' => round((float) $assets->where('status', 'assigned')->sum('estimated_value'), 2),
            'pending_liability_amount' => round((float) $assets->sum(fn (EmployeeAsset $a) => $a->pendingLiabilityAmount()), 2),
        ];

        return $this->success([
            'items' => $formatted,
            'summary' => $summary,
        ]);
    }

    public function store(Request $request, Employee $employee): JsonResponse
    {
        $this->authorize('update', $employee);

        if ($request->has('items')) {
            $data = $request->validate([
                'assigned_at' => ['nullable', 'date'],
                'deduct_on_termination' => ['nullable', 'boolean'],
                'notes' => ['nullable', 'string', 'max:1000'],
                'items' => ['required', 'array', 'min:1', 'max:50'],
                'items.*.asset_catalog_item_id' => ['nullable', 'integer', Rule::exists('asset_catalog_items', 'id')->where('tenant_id', $employee->tenant_id)],
                'items.*.name' => ['required_without:items.*.asset_catalog_item_id', 'nullable', 'string', 'max:190'],
                'items.*.category' => ['required_without:items.*.asset_catalog_item_id', 'nullable', 'string', Rule::in(array_keys(EmployeeAsset::CATEGORIES))],
                'items.*.asset_code' => ['nullable', 'string', 'max:100'],
                'items.*.serial_number' => ['nullable', 'string', 'max:150'],
                'items.*.brand_model' => ['nullable', 'string', 'max:150'],
                'items.*.image_url' => ['nullable', 'string', 'max:1000'],
                'items.*.condition' => ['nullable', 'string', Rule::in(array_keys(EmployeeAsset::CONDITIONS))],
                'items.*.status' => ['nullable', 'string', Rule::in(array_keys(EmployeeAsset::STATUSES))],
                'items.*.estimated_value' => ['nullable', 'numeric', 'min:0'],
                'items.*.chargeable_amount' => ['nullable', 'numeric', 'min:0'],
                'items.*.deduct_on_termination' => ['nullable', 'boolean'],
                'items.*.is_settled' => ['nullable', 'boolean'],
                'items.*.assigned_at' => ['nullable', 'date'],
                'items.*.expected_return_at' => ['nullable', 'date'],
                'items.*.returned_at' => ['nullable', 'date'],
                'items.*.return_notes' => ['nullable', 'string', 'max:1000'],
                'items.*.notes' => ['nullable', 'string', 'max:1000'],
            ]);

            $batchCode = 'TRM-'.now()->format('Ymd').'-'.strtoupper(Str::random(5));
            $defaultAssignedAt = $data['assigned_at'] ?? now()->toDateString();
            $defaultDeduct = (bool) ($data['deduct_on_termination'] ?? true);
            $defaultNotes = $data['notes'] ?? null;
            $assignedById = $request->user()?->id;

            $created = DB::transaction(function () use ($data, $employee, $batchCode, $defaultAssignedAt, $defaultDeduct, $defaultNotes, $assignedById) {
                $collection = collect();
                foreach ($data['items'] as $item) {
                    $catalogItem = ! empty($item['asset_catalog_item_id'])
                        ? AssetCatalogItem::find($item['asset_catalog_item_id'])
                        : null;
                    $status = $item['status'] ?? 'assigned';
                    $asset = EmployeeAsset::query()->create([
                        'tenant_id' => $employee->tenant_id,
                        'employee_id' => $employee->id,
                        'asset_catalog_item_id' => $catalogItem?->id,
                        'receipt_batch_code' => $batchCode,
                        'name' => $item['name'] ?? $catalogItem?->name,
                        'category' => $item['category'] ?? $catalogItem?->category,
                        'asset_code' => $item['asset_code'] ?? $catalogItem?->asset_code,
                        'serial_number' => $item['serial_number'] ?? $catalogItem?->serial_number,
                        'brand_model' => $item['brand_model'] ?? $catalogItem?->brand_model,
                        'image_url' => $item['image_url'] ?? $catalogItem?->image_url,
                        'condition' => $item['condition'] ?? $catalogItem?->default_condition ?? 'good',
                        'status' => $status,
                        'estimated_value' => (float) ($item['estimated_value'] ?? $catalogItem?->estimated_value ?? 0),
                        'chargeable_amount' => (float) ($item['chargeable_amount'] ?? 0),
                        'deduct_on_termination' => array_key_exists('deduct_on_termination', $item)
                            ? (bool) $item['deduct_on_termination']
                            : $defaultDeduct,
                        'is_settled' => (bool) ($item['is_settled'] ?? false),
                        'assigned_at' => $item['assigned_at'] ?? $defaultAssignedAt,
                        'expected_return_at' => $item['expected_return_at'] ?? null,
                        'returned_at' => $item['returned_at'] ?? ($status === 'returned' ? now()->toDateString() : null),
                        'assigned_by' => $assignedById,
                        'return_notes' => $item['return_notes'] ?? null,
                        'notes' => $item['notes'] ?? $defaultNotes,
                    ]);
                    $collection->push($asset);
                }

                return $collection;
            });

            $created->each->load([
                'assignedByUser:id,name',
                'employee:id,first_name,last_name,employee_code,department_id',
            ]);

            $formatted = $created->map(fn (EmployeeAsset $asset) => $this->formatAsset($asset))->values();

            return $this->success([
                'items' => $formatted,
                'ids' => $created->pluck('id')->values()->all(),
                'receipt_batch_code' => $batchCode,
                'employee_id' => $employee->id,
            ], $created->count() > 1 ? 'Activos atribuídos com sucesso.' : 'Activo atribuído com sucesso.', 201);
        }

        $data = $request->validate([
            'asset_catalog_item_id' => ['nullable', 'integer', Rule::exists('asset_catalog_items', 'id')->where('tenant_id', $employee->tenant_id)],
            'name' => ['required_without:asset_catalog_item_id', 'nullable', 'string', 'max:190'],
            'category' => ['required_without:asset_catalog_item_id', 'nullable', 'string', Rule::in(array_keys(EmployeeAsset::CATEGORIES))],
            'asset_code' => ['nullable', 'string', 'max:100'],
            'serial_number' => ['nullable', 'string', 'max:150'],
            'brand_model' => ['nullable', 'string', 'max:150'],
            'image_url' => ['nullable', 'string', 'max:1000'],
            'condition' => ['required', 'string', Rule::in(array_keys(EmployeeAsset::CONDITIONS))],
            'status' => ['required', 'string', Rule::in(array_keys(EmployeeAsset::STATUSES))],
            'estimated_value' => ['nullable', 'numeric', 'min:0'],
            'chargeable_amount' => ['nullable', 'numeric', 'min:0'],
            'deduct_on_termination' => ['nullable', 'boolean'],
            'is_settled' => ['nullable', 'boolean'],
            'assigned_at' => ['nullable', 'date'],
            'expected_return_at' => ['nullable', 'date'],
            'returned_at' => ['nullable', 'date'],
            'return_notes' => ['nullable', 'string', 'max:1000'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ]);

        $catalogItem = ! empty($data['asset_catalog_item_id'])
            ? AssetCatalogItem::find($data['asset_catalog_item_id'])
            : null;

        $batchCode = 'TRM-'.now()->format('Ymd').'-'.strtoupper(Str::random(5));

        $asset = EmployeeAsset::query()->create([
            'tenant_id' => $employee->tenant_id,
            'employee_id' => $employee->id,
            'asset_catalog_item_id' => $catalogItem?->id,
            'receipt_batch_code' => $batchCode,
            'name' => $data['name'] ?? $catalogItem?->name,
            'category' => $data['category'] ?? $catalogItem?->category,
            'asset_code' => $data['asset_code'] ?? $catalogItem?->asset_code,
            'serial_number' => $data['serial_number'] ?? $catalogItem?->serial_number,
            'brand_model' => $data['brand_model'] ?? $catalogItem?->brand_model,
            'image_url' => $data['image_url'] ?? $catalogItem?->image_url,
            'condition' => $data['condition'],
            'status' => $data['status'],
            'estimated_value' => (float) ($data['estimated_value'] ?? $catalogItem?->estimated_value ?? 0),
            'chargeable_amount' => (float) ($data['chargeable_amount'] ?? 0),
            'deduct_on_termination' => (bool) ($data['deduct_on_termination'] ?? true),
            'is_settled' => (bool) ($data['is_settled'] ?? false),
            'assigned_at' => $data['assigned_at'] ?? now()->toDateString(),
            'expected_return_at' => $data['expected_return_at'] ?? null,
            'returned_at' => $data['returned_at'] ?? ($data['status'] === 'returned' ? now()->toDateString() : null),
            'assigned_by' => $request->user()?->id,
            'return_notes' => $data['return_notes'] ?? null,
            'notes' => $data['notes'] ?? null,
        ]);

        $asset->load('assignedByUser:id,name');

        return $this->success($this->formatAsset($asset), 'Activo atribuído com sucesso.', 201);
    }

    public function update(Request $request, Employee $employee, EmployeeAsset $asset): JsonResponse
    {
        $this->authorize('update', $employee);

        if ((int) $asset->employee_id !== (int) $employee->id) {
            return $this->error('O activo não pertence a este funcionário.', 404);
        }

        $data = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:190'],
            'category' => ['sometimes', 'required', 'string', Rule::in(array_keys(EmployeeAsset::CATEGORIES))],
            'asset_code' => ['nullable', 'string', 'max:100'],
            'serial_number' => ['nullable', 'string', 'max:150'],
            'brand_model' => ['nullable', 'string', 'max:150'],
            'condition' => ['sometimes', 'required', 'string', Rule::in(array_keys(EmployeeAsset::CONDITIONS))],
            'status' => ['sometimes', 'required', 'string', Rule::in(array_keys(EmployeeAsset::STATUSES))],
            'estimated_value' => ['nullable', 'numeric', 'min:0'],
            'chargeable_amount' => ['nullable', 'numeric', 'min:0'],
            'deduct_on_termination' => ['nullable', 'boolean'],
            'is_settled' => ['nullable', 'boolean'],
            'assigned_at' => ['nullable', 'date'],
            'expected_return_at' => ['nullable', 'date'],
            'returned_at' => ['nullable', 'date'],
            'return_notes' => ['nullable', 'string', 'max:1000'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ]);

        if (($data['status'] ?? null) === 'returned' && empty($data['returned_at']) && ! $asset->returned_at) {
            $data['returned_at'] = now()->toDateString();
        }

        $asset->update($data);
        $asset->load('assignedByUser:id,name');

        return $this->success($this->formatAsset($asset), 'Activo atualizado com sucesso.');
    }

    public function destroy(Request $request, Employee $employee, EmployeeAsset $asset, DocumentStorageService $storage): JsonResponse
    {
        $this->authorize('update', $employee);

        if ((int) $asset->employee_id !== (int) $employee->id) {
            return $this->error('O activo não pertence a este funcionário.', 404);
        }

        $oldPath = $asset->signed_document_path;
        $asset->delete();

        if ($oldPath && ! EmployeeAsset::query()->where('signed_document_path', $oldPath)->exists()) {
            $storage->delete($oldPath);
        }

        return $this->success(null, 'Activo removido com sucesso.');
    }

    public function indexGeneral(Request $request): JsonResponse
    {
        $this->authorize('viewAny', Employee::class);
        $allowedDepartmentIds = $request->user()?->allowedDepartmentIds();

        $assets = EmployeeAsset::query()
            ->with(['employee:id,first_name,last_name,employee_code,department_id', 'assignedByUser:id,name', 'catalogItem:id,name,image_url,images'])
            ->when($allowedDepartmentIds !== null, fn ($q) => $q->whereHas('employee', fn ($eq) => $eq->whereIn('department_id', $allowedDepartmentIds)))
            ->when($request->filled('employee_id'), fn ($q) => $q->where('employee_id', $request->integer('employee_id')))
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->string('status')->toString()))
            ->when($request->filled('category'), fn ($q) => $q->where('category', $request->string('category')->toString()))
            ->when($request->filled('search'), function ($q) use ($request) {
                $term = $request->string('search')->toString();
                $q->where(function ($sq) use ($term) {
                    $sq->where('name', 'like', "%{$term}%")
                        ->orWhere('asset_code', 'like', "%{$term}%")
                        ->orWhere('serial_number', 'like', "%{$term}%")
                        ->orWhereHas('employee', function ($eq) use ($term) {
                            $eq->where('first_name', 'like', "%{$term}%")
                                ->orWhere('last_name', 'like', "%{$term}%")
                                ->orWhere('employee_code', 'like', "%{$term}%");
                        });
                });
            })
            ->orderByDesc('assigned_at')
            ->orderByDesc('id')
            ->paginate($request->integer('per_page', 20));

        return $this->paginated($assets->through(fn (EmployeeAsset $asset) => $this->formatAsset($asset)));
    }

    public function storeGeneral(Request $request): JsonResponse
    {
        $data = $request->validate([
            'employee_id' => ['required', 'integer', Rule::exists('employees', 'id')->where('tenant_id', tenant_id())],
        ]);
        $employee = Employee::findOrFail($data['employee_id']);

        return $this->store($request, $employee);
    }

    public function updateGeneral(Request $request, EmployeeAsset $asset): JsonResponse
    {
        $employee = Employee::findOrFail($asset->employee_id);

        return $this->update($request, $employee, $asset);
    }

    public function destroyGeneral(Request $request, EmployeeAsset $asset, DocumentStorageService $storage): JsonResponse
    {
        $employee = Employee::findOrFail($asset->employee_id);

        return $this->destroy($request, $employee, $asset, $storage);
    }

    public function reportPdf(Request $request, ModuleReportPdfService $pdfService): SymfonyResponse
    {
        $this->authorize('viewAny', Employee::class);
        $allowedDepartmentIds = $request->user()?->allowedDepartmentIds();
        $ids = array_values(array_filter((array) $request->input('ids', []), fn ($v) => is_numeric($v)));

        $assets = EmployeeAsset::query()
            ->with(['employee:id,first_name,last_name,employee_code,department_id'])
            ->when($allowedDepartmentIds !== null, fn ($q) => $q->whereHas('employee', fn ($eq) => $eq->whereIn('department_id', $allowedDepartmentIds)))
            ->when(count($ids) > 0, fn ($q) => $q->whereIn('id', $ids))
            ->when($request->filled('employee_id'), fn ($q) => $q->where('employee_id', $request->integer('employee_id')))
            ->when($request->filled('status'), fn ($q) => $q->where('status', (string) $request->input('status')))
            ->when($request->filled('category'), fn ($q) => $q->where('category', (string) $request->input('category')))
            ->when($request->filled('search'), function ($q) use ($request) {
                $term = (string) $request->input('search');
                $q->where(function ($sq) use ($term) {
                    $sq->where('name', 'like', "%{$term}%")
                        ->orWhere('asset_code', 'like', "%{$term}%")
                        ->orWhereHas('employee', function ($eq) use ($term) {
                            $eq->where('first_name', 'like', "%{$term}%")
                                ->orWhere('last_name', 'like', "%{$term}%")
                                ->orWhere('employee_code', 'like', "%{$term}%");
                        });
                });
            })
            ->orderByDesc('assigned_at')
            ->get();

        $rows = $assets->map(fn (EmployeeAsset $a) => [
            $a->employee?->employee_code ?? '—',
            $a->employee?->full_name ?? "#{$a->employee_id}",
            $a->name,
            EmployeeAsset::CATEGORIES[$a->category] ?? $a->category,
            $a->asset_code ?? $a->serial_number ?? '—',
            number_format((float) $a->estimated_value, 2, ',', '.').' AOA',
            EmployeeAsset::STATUSES[$a->status] ?? $a->status,
        ])->values()->all();

        $totalValue = (float) $assets->sum('estimated_value');

        return $pdfService->download(
            request: $request,
            title: 'Relatório de Activos e Bens Atribuídos',
            subtitle: 'Inventário de equipamentos e bens sob responsabilidade de funcionários',
            filename: 'relatorio-activos-'.now()->format('Ymd-His').'.pdf',
            columns: [
                ['label' => 'Código'],
                ['label' => 'Funcionário'],
                ['label' => 'Activo'],
                ['label' => 'Categoria'],
                ['label' => 'Ref. / Série'],
                ['label' => 'Valor Estimado', 'align' => 'right'],
                ['label' => 'Estado'],
            ],
            rows: $rows,
            isSelectedScope: count($ids) > 0,
            filtersSummary: [
                'Categoria' => $request->input('category') ? (EmployeeAsset::CATEGORIES[$request->input('category')] ?? $request->input('category')) : '',
                'Estado' => $request->input('status') ? (EmployeeAsset::STATUSES[$request->input('status')] ?? $request->input('status')) : '',
            ],
            totals: [
                ['label' => 'Activos', 'value' => (string) count($rows)],
                ['label' => 'Valor Total Estimado', 'value' => number_format($totalValue, 2, ',', '.').' AOA'],
            ],
        );
    }

    public function receiptPdf(Request $request, Employee $employee, EmployeeAsset $asset): SymfonyResponse
    {
        $this->authorize('view', $employee);

        if ((int) $asset->employee_id !== (int) $employee->id) {
            return $this->error('O activo não pertence a este funcionário.', 404);
        }

        if ($request->boolean('batch', true) && ! empty($asset->receipt_batch_code)) {
            $assets = EmployeeAsset::query()
                ->where('employee_id', $employee->id)
                ->where('receipt_batch_code', $asset->receipt_batch_code)
                ->orderBy('id')
                ->get();
        } else {
            $assets = collect([$asset]);
        }

        return $this->renderReceiptPdf($request, $employee, $assets, $asset->receipt_batch_code);
    }

    public function receiptPdfGeneral(Request $request, EmployeeAsset $asset): SymfonyResponse
    {
        $employee = Employee::findOrFail($asset->employee_id);

        return $this->receiptPdf($request, $employee, $asset);
    }

    public function receiptPdfForEmployee(Request $request, Employee $employee): SymfonyResponse
    {
        $this->authorize('view', $employee);

        $ids = collect(array_merge(
            (array) $request->input('ids', []),
            (array) $request->input('asset_ids', []),
        ))->filter(fn ($v) => is_numeric($v))->map(fn ($v) => (int) $v)->unique()->values()->all();

        $query = EmployeeAsset::query()->where('employee_id', $employee->id);

        if ($ids !== []) {
            $assets = $query->whereIn('id', $ids)->orderBy('id')->get();
            if ($assets->isEmpty()) {
                return $this->error('Nenhum activo selecionado encontrado para este funcionário.', 422);
            }
        } else {
            $assets = (clone $query)->where('status', 'assigned')->orderBy('id')->get();
            if ($assets->isEmpty()) {
                $assets = $query->orderBy('id')->get();
            }
            if ($assets->isEmpty()) {
                return $this->error('Este funcionário não possui activos atribuídos para gerar o termo de recebimento.', 422);
            }
        }

        $batchCodes = $assets->pluck('receipt_batch_code')->filter()->unique();
        $batchCode = $batchCodes->count() === 1 ? $batchCodes->first() : null;

        return $this->renderReceiptPdf($request, $employee, $assets, $batchCode);
    }

    public function receiptPdfBatch(Request $request): SymfonyResponse
    {
        $this->authorize('viewAny', Employee::class);

        $request->validate([
            'ids' => ['nullable', 'array'],
            'asset_ids' => ['nullable', 'array'],
            'employee_id' => ['nullable', 'integer', Rule::exists('employees', 'id')->where('tenant_id', tenant_id())],
            'lang' => ['nullable', 'string'],
        ]);

        $ids = collect(array_merge(
            (array) $request->input('ids', []),
            (array) $request->input('asset_ids', []),
        ))->filter(fn ($v) => is_numeric($v))->map(fn ($v) => (int) $v)->unique()->values()->all();

        if ($ids === []) {
            return $this->error('Nenhum activo selecionado para gerar o termo de recebimento.', 422);
        }

        $allowedDepartmentIds = $request->user()?->allowedDepartmentIds();

        $assets = EmployeeAsset::query()
            ->whereIn('id', $ids)
            ->when($allowedDepartmentIds !== null, fn ($q) => $q->whereHas('employee', fn ($eq) => $eq->whereIn('department_id', $allowedDepartmentIds)))
            ->when($request->filled('employee_id'), fn ($q) => $q->where('employee_id', $request->integer('employee_id')))
            ->orderBy('id')
            ->get();

        if ($assets->isEmpty()) {
            return $this->error('Nenhum activo selecionado para gerar o termo de recebimento.', 422);
        }

        $employeeIds = $assets->pluck('employee_id')->unique()->values();
        if ($employeeIds->count() > 1) {
            return $this->error('Selecione apenas activos pertencentes ao mesmo funcionário para gerar um único termo de recebimento.', 422);
        }

        $employee = Employee::with(['tenant', 'department', 'position'])->findOrFail((int) $employeeIds->first());
        $this->authorize('view', $employee);

        $batchCodes = $assets->pluck('receipt_batch_code')->filter()->unique();
        $batchCode = $batchCodes->count() === 1 ? $batchCodes->first() : null;

        return $this->renderReceiptPdf($request, $employee, $assets, $batchCode);
    }

    public function uploadSignedDocument(Request $request, Employee $employee, EmployeeAsset $asset, DocumentStorageService $storage): JsonResponse
    {
        $this->authorize('update', $employee);

        if ((int) $asset->employee_id !== (int) $employee->id) {
            return $this->error('O activo não pertence a este funcionário.', 404);
        }

        $stored = $storage->storeFromRequest(
            request: $request,
            fileField: 'document',
            localDir: 'tenants/'.$asset->tenant_id.'/asset-documents',
            cloudinaryFolder: 'humancore/tenants/'.$asset->tenant_id.'/asset-documents',
            prefix: 'asset_signed_',
        );

        if (! $stored) {
            return $this->error('Selecione um documento assinado válido.', 422);
        }

        $oldPath = $asset->signed_document_path;
        $payload = [
            'signed_document_path' => $stored['path'],
            'signed_document_name' => $stored['name'],
            'signed_document_mime' => $stored['mime'],
            'signed_document_uploaded_at' => now(),
        ];

        $asset->update($payload);

        if (! empty($asset->receipt_batch_code)) {
            EmployeeAsset::query()
                ->where('employee_id', $employee->id)
                ->where('receipt_batch_code', $asset->receipt_batch_code)
                ->where('id', '!=', $asset->id)
                ->update($payload);
        }

        if ($oldPath && $oldPath !== $stored['path'] && ! EmployeeAsset::query()->where('signed_document_path', $oldPath)->exists()) {
            $storage->delete($oldPath);
        }

        $asset->refresh()->load(['assignedByUser:id,name', 'employee:id,first_name,last_name,employee_code,department_id']);

        return $this->success($this->formatAsset($asset), 'Termo assinado carregado com sucesso.');
    }

    public function uploadSignedDocumentGeneral(Request $request, EmployeeAsset $asset, DocumentStorageService $storage): JsonResponse
    {
        $employee = Employee::findOrFail($asset->employee_id);

        return $this->uploadSignedDocument($request, $employee, $asset, $storage);
    }

    public function downloadSignedDocument(Employee $employee, EmployeeAsset $asset, DocumentStorageService $storage): SymfonyResponse
    {
        $this->authorize('view', $employee);

        if ((int) $asset->employee_id !== (int) $employee->id) {
            return $this->error('O activo não pertence a este funcionário.', 404);
        }

        if (! $asset->signed_document_path) {
            return $this->error('Documento assinado não encontrado.', 404);
        }

        return $storage->download(
            $asset->signed_document_path,
            $asset->signed_document_name ?: "termo-activos-assinado-{$asset->id}",
        );
    }

    public function downloadSignedDocumentGeneral(EmployeeAsset $asset, DocumentStorageService $storage): SymfonyResponse
    {
        $employee = Employee::findOrFail($asset->employee_id);

        return $this->downloadSignedDocument($employee, $asset, $storage);
    }

    protected function renderReceiptPdf(Request $request, Employee $employee, Collection $assets, ?string $batchCode = null): SymfonyResponse
    {
        $employee->loadMissing(['tenant', 'department', 'position']);
        $assets->loadMissing('assignedByUser:id,name');

        $firstAsset = $assets->first();
        $documentCode = $batchCode ?: sprintf('TRM-%05d', $firstAsset?->id ?? 0);
        $operatorName = $request->user()?->name ?? ($firstAsset?->assignedByUser?->name ?? 'Sistema');

        $pdf = PdfDocument::make(
            view: 'pdf.asset-receipt',
            data: [
                'tenant' => $employee->tenant,
                'employee' => $employee,
                'asset' => $firstAsset,
                'assets' => $assets,
                'documentCode' => $documentCode,
                'operatorName' => $operatorName,
            ],
            paper: 'a4',
            orientation: 'portrait',
            lang: $request->input('lang') ?? $request->query('lang'),
        );

        $slug = Str::slug($employee->employee_code ?: $employee->full_name ?: 'funcionario');
        $filename = 'termo-recebimento-'.$slug.'-'.now()->format('Ymd').'.pdf';

        if ($request->boolean('inline')) {
            return $pdf->stream($filename);
        }

        return $pdf->download($filename);
    }

    protected function formatAsset(EmployeeAsset $asset): array
    {
        return [
            'id' => $asset->id,
            'employee_id' => $asset->employee_id,
            'asset_catalog_item_id' => $asset->asset_catalog_item_id,
            'tenant_id' => $asset->tenant_id,
            'receipt_batch_code' => $asset->receipt_batch_code,
            'name' => $asset->name,
            'category' => $asset->category,
            'category_label' => EmployeeAsset::CATEGORIES[$asset->category] ?? $asset->category,
            'asset_code' => $asset->asset_code,
            'serial_number' => $asset->serial_number,
            'brand_model' => $asset->brand_model,
            'image_url' => $asset->image_url ?: ($asset->relationLoaded('catalogItem') ? $asset->catalogItem?->image_url : null),
            'condition' => $asset->condition,
            'condition_label' => EmployeeAsset::CONDITIONS[$asset->condition] ?? $asset->condition,
            'status' => $asset->status,
            'status_label' => EmployeeAsset::STATUSES[$asset->status] ?? $asset->status,
            'estimated_value' => (float) $asset->estimated_value,
            'chargeable_amount' => (float) $asset->chargeable_amount,
            'pending_liability_amount' => $asset->pendingLiabilityAmount(),
            'deduct_on_termination' => (bool) $asset->deduct_on_termination,
            'is_settled' => (bool) $asset->is_settled,
            'assigned_at' => $asset->assigned_at?->format('Y-m-d'),
            'expected_return_at' => $asset->expected_return_at?->format('Y-m-d'),
            'returned_at' => $asset->returned_at?->format('Y-m-d'),
            'assigned_by' => $asset->assignedByUser ? [
                'id' => $asset->assignedByUser->id,
                'name' => $asset->assignedByUser->name,
            ] : null,
            'employee' => $asset->relationLoaded('employee') && $asset->employee ? [
                'id' => $asset->employee->id,
                'full_name' => $asset->employee->full_name,
                'employee_code' => $asset->employee->employee_code,
            ] : null,
            'return_notes' => $asset->return_notes,
            'notes' => $asset->notes,
            'has_signed_document' => ! empty($asset->signed_document_path),
            'signed_document_name' => $asset->signed_document_name,
            'signed_document_url' => $asset->signed_document_path && str_starts_with($asset->signed_document_path, 'http')
                ? $asset->signed_document_path
                : null,
            'signed_document_uploaded_at' => $asset->signed_document_uploaded_at?->toIso8601String(),
            'created_at' => $asset->created_at?->toIso8601String(),
            'updated_at' => $asset->updated_at?->toIso8601String(),
        ];
    }
}
