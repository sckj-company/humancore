<?php

namespace App\Http\Controllers\Api\V1\Employee;

use App\Http\Controllers\Api\V1\BaseController;
use App\Models\Employee;
use App\Models\EmployeeAsset;
use App\Services\Report\ModuleReportPdfService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

class EmployeeAssetController extends BaseController
{
    public function index(Request $request, Employee $employee): JsonResponse
    {
        $this->authorize('view', $employee);

        $assets = EmployeeAsset::query()
            ->where('employee_id', $employee->id)
            ->with('assignedByUser:id,name')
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

        $data = $request->validate([
            'name' => ['required', 'string', 'max:190'],
            'category' => ['required', 'string', Rule::in(array_keys(EmployeeAsset::CATEGORIES))],
            'asset_code' => ['nullable', 'string', 'max:100'],
            'serial_number' => ['nullable', 'string', 'max:150'],
            'brand_model' => ['nullable', 'string', 'max:150'],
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

        $asset = EmployeeAsset::query()->create([
            'tenant_id' => $employee->tenant_id,
            'employee_id' => $employee->id,
            'name' => $data['name'],
            'category' => $data['category'],
            'asset_code' => $data['asset_code'] ?? null,
            'serial_number' => $data['serial_number'] ?? null,
            'brand_model' => $data['brand_model'] ?? null,
            'condition' => $data['condition'],
            'status' => $data['status'],
            'estimated_value' => (float) ($data['estimated_value'] ?? 0),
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

    public function destroy(Request $request, Employee $employee, EmployeeAsset $asset): JsonResponse
    {
        $this->authorize('update', $employee);

        if ((int) $asset->employee_id !== (int) $employee->id) {
            return $this->error('O activo não pertence a este funcionário.', 404);
        }

        $asset->delete();

        return $this->success(null, 'Activo removido com sucesso.');
    }

    public function indexGeneral(Request $request): JsonResponse
    {
        $this->authorize('viewAny', Employee::class);
        $allowedDepartmentIds = $request->user()?->allowedDepartmentIds();

        $assets = EmployeeAsset::query()
            ->with(['employee:id,first_name,last_name,employee_code,department_id', 'assignedByUser:id,name'])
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

    public function destroyGeneral(Request $request, EmployeeAsset $asset): JsonResponse
    {
        $employee = Employee::findOrFail($asset->employee_id);

        return $this->destroy($request, $employee, $asset);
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

    protected function formatAsset(EmployeeAsset $asset): array
    {
        return [
            'id' => $asset->id,
            'employee_id' => $asset->employee_id,
            'tenant_id' => $asset->tenant_id,
            'name' => $asset->name,
            'category' => $asset->category,
            'category_label' => EmployeeAsset::CATEGORIES[$asset->category] ?? $asset->category,
            'asset_code' => $asset->asset_code,
            'serial_number' => $asset->serial_number,
            'brand_model' => $asset->brand_model,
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
            'created_at' => $asset->created_at?->toIso8601String(),
            'updated_at' => $asset->updated_at?->toIso8601String(),
        ];
    }
}
