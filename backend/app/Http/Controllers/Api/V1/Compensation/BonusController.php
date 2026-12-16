<?php

namespace App\Http\Controllers\Api\V1\Compensation;

use App\Http\Controllers\Api\V1\BaseController;
use App\Models\Employee;
use App\Models\EmployeeBonus;
use App\Services\Report\ModuleReportPdfService;
use App\Support\PdfDocument;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

class BonusController extends BaseController
{
    public function index(Request $request): JsonResponse
    {
        $this->authorizeAccess($request, 'view');
        $allowedDepartmentIds = $request->user()?->allowedDepartmentIds();

        $bonuses = EmployeeBonus::query()
            ->with(['employee:id,first_name,last_name,employee_code,department_id', 'department:id,name', 'approver:id,name'])
            ->when($allowedDepartmentIds !== null, fn ($q) => $q->whereHas('employee', fn ($eq) => $eq->whereIn('department_id', $allowedDepartmentIds)))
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
            ->when($request->filled('bonus_type'), fn ($q) => $q->where('bonus_type', $request->string('bonus_type')->toString()))
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->string('status')->toString()))
            ->when($request->filled('employee_id'), fn ($q) => $q->where('employee_id', $request->integer('employee_id')))
            ->when($request->filled('reference_month'), fn ($q) => $q->where('reference_month', $request->string('reference_month')->toString()))
            ->when($request->filled('search'), function ($q) use ($request) {
                $term = $request->string('search')->toString();
                $q->where(function ($sq) use ($term) {
                    $sq->where('name', 'like', "%{$term}%")
                        ->orWhere('notes', 'like', "%{$term}%")
                        ->orWhereHas('employee', function ($eq) use ($term) {
                            $eq->where('first_name', 'like', "%{$term}%")
                                ->orWhere('last_name', 'like', "%{$term}%")
                                ->orWhere('employee_code', 'like', "%{$term}%");
                        });
                });
            })
            ->orderByDesc('created_at')
            ->paginate($request->integer('per_page', 20));

        return $this->paginated($bonuses->through(fn (EmployeeBonus $bonus) => $this->formatBonus($bonus)));
    }

    public function store(Request $request): JsonResponse
    {
        $this->authorizeAccess($request, 'write');

        $data = $request->validate([
            'employee_id' => ['required', 'integer', Rule::exists('employees', 'id')->where('tenant_id', tenant_id())],
            'bonus_type' => ['required', Rule::in(array_keys(EmployeeBonus::TYPES))],
            'name' => ['required', 'string', 'max:255'],
            'amount_type' => ['sometimes', Rule::in(array_keys(EmployeeBonus::AMOUNT_TYPES))],
            'amount' => [
                Rule::requiredIf(fn () => $request->input('amount_type', 'fixed') === 'fixed'),
                'nullable',
                'numeric',
                'min:0',
            ],
            'percentage' => [
                'required_if:amount_type,percentage',
                'nullable',
                'numeric',
                'gt:0',
                'lte:100',
            ],
            'reference_month' => ['nullable', 'date_format:Y-m'],
            'effective_date' => ['nullable', 'date'],
            'is_recurring' => ['sometimes', 'boolean'],
            'is_taxable' => ['sometimes', 'boolean'],
            'status' => ['sometimes', Rule::in(array_keys(EmployeeBonus::STATUSES))],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);

        $amountType = $data['amount_type'] ?? 'fixed';
        if ($amountType === 'fixed' && (float) ($data['amount'] ?? 0) <= 0) {
            return $this->error('O valor do bónus deve ser superior a zero.', 422);
        }

        $employee = Employee::find($data['employee_id']);
        if ($employee && ! $employee->isApproved()) {
            return $this->error('Funcionário aguarda aprovação e verificação dos documentos.', 422);
        }

        $bonus = EmployeeBonus::query()->create([
            'tenant_id' => tenant_id() ?: $employee->tenant_id,
            'employee_id' => $data['employee_id'],
            'bonus_type' => $data['bonus_type'],
            'name' => $data['name'],
            'amount_type' => $amountType,
            'amount' => $amountType === 'fixed' ? round((float) $data['amount'], 2) : 0,
            'percentage' => $amountType === 'percentage' ? round((float) $data['percentage'], 2) : null,
            'reference_month' => $data['reference_month'] ?? now()->format('Y-m'),
            'effective_date' => $data['effective_date'] ?? now()->toDateString(),
            'is_recurring' => (bool) ($data['is_recurring'] ?? false),
            'is_taxable' => array_key_exists('is_taxable', $data) ? (bool) $data['is_taxable'] : true,
            'status' => $data['status'] ?? 'active',
            'notes' => $data['notes'] ?? null,
            'approved_by' => $request->user()?->id,
            'approved_at' => now(),
        ]);

        $bonus->load(['employee:id,first_name,last_name,employee_code', 'department:id,name', 'approver:id,name']);

        return $this->success($this->formatBonus($bonus), 'Bónus registado com sucesso.', 201);
    }

    public function storeDepartment(Request $request): JsonResponse
    {
        $this->authorizeAccess($request, 'write');

        $data = $request->validate([
            'department_id' => ['required', 'integer', Rule::exists('departments', 'id')->where('tenant_id', tenant_id())],
            'bonus_type' => ['required', Rule::in(array_keys(EmployeeBonus::TYPES))],
            'name' => ['required', 'string', 'max:255'],
            'amount_type' => ['required', Rule::in(array_keys(EmployeeBonus::AMOUNT_TYPES))],
            'amount' => [
                'required_if:amount_type,fixed',
                'nullable',
                'numeric',
                'gt:0',
            ],
            'percentage' => [
                'required_if:amount_type,percentage',
                'nullable',
                'numeric',
                'gt:0',
                'lte:100',
            ],
            'reference_month' => ['required_unless:is_recurring,true', 'nullable', 'date_format:Y-m'],
            'effective_date' => ['nullable', 'date'],
            'is_recurring' => ['sometimes', 'boolean'],
            'is_taxable' => ['sometimes', 'boolean'],
            'status' => ['sometimes', Rule::in(array_keys(EmployeeBonus::STATUSES))],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);

        $deptId = (int) $data['department_id'];
        $allowedDepartmentIds = $request->user()?->allowedDepartmentIds();
        if ($allowedDepartmentIds !== null && ! in_array($deptId, $allowedDepartmentIds, true)) {
            return $this->error('Sem permissão para atribuir bónus neste departamento.', 403);
        }

        $employees = Employee::query()
            ->where('status', 'active')
            ->where(function ($q): void {
                $q->whereNull('approval_status')->orWhere('approval_status', 'approved');
            })
            ->where(function ($q) use ($deptId): void {
                $q->where('department_id', $deptId)
                    ->orWhereHas('departments', fn ($dq) => $dq->where('departments.id', $deptId));
            })
            ->orderBy('id')
            ->get();

        if ($employees->isEmpty()) {
            return $this->error('Não existem funcionários ativos e aprovados neste departamento.', 422);
        }

        $amountType = $data['amount_type'];
        $isRecurring = (bool) ($data['is_recurring'] ?? false);
        $created = DB::transaction(function () use ($employees, $deptId, $data, $amountType, $isRecurring, $request) {
            $list = [];
            foreach ($employees as $employee) {
                $list[] = EmployeeBonus::query()->create([
                    'tenant_id' => tenant_id() ?: $employee->tenant_id,
                    'employee_id' => $employee->id,
                    'department_id' => $deptId,
                    'bonus_type' => $data['bonus_type'],
                    'name' => $data['name'],
                    'amount_type' => $amountType,
                    'amount' => $amountType === 'fixed' ? round((float) $data['amount'], 2) : 0,
                    'percentage' => $amountType === 'percentage' ? round((float) $data['percentage'], 2) : null,
                    'reference_month' => $isRecurring ? null : ($data['reference_month'] ?? now()->format('Y-m')),
                    'effective_date' => $data['effective_date'] ?? now()->toDateString(),
                    'is_recurring' => $isRecurring,
                    'is_taxable' => array_key_exists('is_taxable', $data) ? (bool) $data['is_taxable'] : true,
                    'status' => $data['status'] ?? 'active',
                    'notes' => $data['notes'] ?? null,
                    'approved_by' => $request->user()?->id,
                    'approved_at' => now(),
                ]);
            }

            return $list;
        });

        $items = \Illuminate\Database\Eloquent\Collection::make($created)
            ->load(['employee:id,first_name,last_name,employee_code', 'department:id,name', 'approver:id,name'])
            ->map(fn (EmployeeBonus $b) => $this->formatBonus($b))
            ->values();

        return $this->success([
            'created_count' => $items->count(),
            'department_id' => $deptId,
            'items' => $items,
        ], "Bónus atribuído a {$items->count()} funcionário(s) do departamento.", 201);
    }

    public function show(Request $request, EmployeeBonus $bonus): JsonResponse
    {
        $this->authorizeAccess($request, 'view');
        $bonus->load(['employee:id,first_name,last_name,employee_code', 'approver:id,name']);

        return $this->success($this->formatBonus($bonus));
    }

    public function update(Request $request, EmployeeBonus $bonus): JsonResponse
    {
        $this->authorizeAccess($request, 'write');

        $data = $request->validate([
            'employee_id' => ['sometimes', 'required', 'integer', Rule::exists('employees', 'id')->where('tenant_id', tenant_id())],
            'bonus_type' => ['sometimes', 'required', Rule::in(array_keys(EmployeeBonus::TYPES))],
            'name' => ['sometimes', 'required', 'string', 'max:255'],
            'amount_type' => ['sometimes', Rule::in(array_keys(EmployeeBonus::AMOUNT_TYPES))],
            'amount' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'percentage' => ['sometimes', 'nullable', 'numeric', 'gt:0', 'lte:100'],
            'reference_month' => ['nullable', 'date_format:Y-m'],
            'effective_date' => ['nullable', 'date'],
            'is_recurring' => ['sometimes', 'boolean'],
            'is_taxable' => ['sometimes', 'boolean'],
            'status' => ['sometimes', Rule::in(array_keys(EmployeeBonus::STATUSES))],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);

        $nextAmountType = $data['amount_type'] ?? $bonus->amount_type ?? 'fixed';
        if ($nextAmountType === 'percentage') {
            $nextPct = $data['percentage'] ?? $bonus->percentage;
            if (! $nextPct || (float) $nextPct <= 0) {
                return $this->error('Informe uma percentagem válida.', 422);
            }
            $data['amount'] = 0;
            $data['percentage'] = round((float) $nextPct, 2);
        } elseif (array_key_exists('amount', $data)) {
            if ((float) $data['amount'] <= 0) {
                return $this->error('O valor do bónus deve ser superior a zero.', 422);
            }
            $data['amount'] = round((float) $data['amount'], 2);
            $data['percentage'] = null;
        }

        $bonus->update($data);
        $bonus->load(['employee:id,first_name,last_name,employee_code', 'department:id,name', 'approver:id,name']);

        return $this->success($this->formatBonus($bonus), 'Bónus atualizado com sucesso.');
    }

    public function destroy(Request $request, EmployeeBonus $bonus): JsonResponse
    {
        $this->authorizeAccess($request, 'write');
        $bonus->delete();

        return $this->success(null, 'Bónus removido com sucesso.');
    }

    public function reportPdf(Request $request, ModuleReportPdfService $pdfService): SymfonyResponse
    {
        $this->authorizeAccess($request, 'view');
        $allowedDepartmentIds = $request->user()?->allowedDepartmentIds();

        $ids = array_values(array_filter((array) $request->input('ids', []), fn ($v) => is_numeric($v)));
        $bonusType = $request->input('bonus_type');

        $items = EmployeeBonus::query()
            ->with(['employee:id,first_name,last_name,employee_code,department_id', 'department:id,name'])
            ->when($allowedDepartmentIds !== null, fn ($q) => $q->whereHas('employee', fn ($eq) => $eq->whereIn('department_id', $allowedDepartmentIds)))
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
            ->when(count($ids) > 0, fn ($q) => $q->whereIn('id', $ids))
            ->when($bonusType, fn ($q) => $q->where('bonus_type', $bonusType))
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->input('status')))
            ->when($request->filled('employee_id'), fn ($q) => $q->where('employee_id', $request->integer('employee_id')))
            ->when($request->filled('reference_month'), fn ($q) => $q->where('reference_month', $request->input('reference_month')))
            ->when($request->filled('search'), function ($q) use ($request) {
                $term = (string) $request->input('search');
                $q->where(function ($sq) use ($term) {
                    $sq->where('name', 'like', "%{$term}%")
                        ->orWhereHas('employee', function ($eq) use ($term) {
                            $eq->where('first_name', 'like', "%{$term}%")
                                ->orWhere('last_name', 'like', "%{$term}%")
                                ->orWhere('employee_code', 'like', "%{$term}%");
                        });
                });
            })
            ->orderByDesc('created_at')
            ->get();

        $typeTitle = $bonusType ? (EmployeeBonus::TYPES[$bonusType] ?? 'Bónus') : 'Bónus';
        $rows = $items->map(fn (EmployeeBonus $b) => [
            $b->employee?->employee_code ?? '—',
            $b->employee?->full_name ?? "#{$b->employee_id}",
            $b->name,
            EmployeeBonus::TYPES[$b->bonus_type] ?? $b->bonus_type,
            $b->is_recurring ? 'Recorrente' : ($b->reference_month ?? '—'),
            $b->amount_type === 'percentage'
                ? number_format((float) $b->percentage, 2, ',', '.').'%'
                : number_format((float) $b->amount, 2, ',', '.').' AOA',
            EmployeeBonus::STATUSES[$b->status] ?? $b->status,
        ])->values()->all();

        $totalAmount = (float) $items->sum('amount');

        return $pdfService->download(
            request: $request,
            title: "Relatório de {$typeTitle}",
            subtitle: 'Listagem e apuramento de bónus atribuídos',
            filename: 'relatorio-bonus-'.now()->format('Ymd-His').'.pdf',
            columns: [
                ['label' => 'Código'],
                ['label' => 'Funcionário'],
                ['label' => 'Descrição'],
                ['label' => 'Tipo'],
                ['label' => 'Mês Ref. / Recorrência'],
                ['label' => 'Valor', 'align' => 'right'],
                ['label' => 'Estado'],
            ],
            rows: $rows,
            isSelectedScope: count($ids) > 0,
            filtersSummary: [
                'Tipo' => $bonusType ? (EmployeeBonus::TYPES[$bonusType] ?? $bonusType) : 'Todos',
                'Mês Ref.' => (string) ($request->input('reference_month') ?? ''),
                'Estado' => $request->input('status') ? (EmployeeBonus::STATUSES[$request->input('status')] ?? $request->input('status')) : '',
            ],
            totals: [
                ['label' => 'Total de Registos', 'value' => (string) count($rows)],
                ['label' => 'Valor Total', 'value' => number_format($totalAmount, 2, ',', '.').' AOA'],
            ],
        );
    }

    private function formatBonus(EmployeeBonus $bonus): array
    {
        return [
            'id' => $bonus->id,
            'employee_id' => $bonus->employee_id,
            'department_id' => $bonus->department_id,
            'bonus_type' => $bonus->bonus_type,
            'bonus_type_label' => EmployeeBonus::TYPES[$bonus->bonus_type] ?? $bonus->bonus_type,
            'name' => $bonus->name,
            'amount_type' => $bonus->amount_type ?? 'fixed',
            'amount' => (float) $bonus->amount,
            'percentage' => $bonus->percentage !== null ? (float) $bonus->percentage : null,
            'reference_month' => $bonus->reference_month,
            'effective_date' => $bonus->effective_date?->format('Y-m-d'),
            'is_recurring' => (bool) $bonus->is_recurring,
            'is_taxable' => (bool) $bonus->is_taxable,
            'status' => $bonus->status,
            'status_label' => EmployeeBonus::STATUSES[$bonus->status] ?? $bonus->status,
            'notes' => $bonus->notes,
            'employee' => $bonus->employee ? [
                'id' => $bonus->employee->id,
                'full_name' => $bonus->employee->full_name,
                'employee_code' => $bonus->employee->employee_code,
            ] : null,
            'department' => $bonus->department ? [
                'id' => $bonus->department->id,
                'name' => $bonus->department->name,
            ] : null,
            'approver' => $bonus->approver ? [
                'id' => $bonus->approver->id,
                'name' => $bonus->approver->name,
            ] : null,
            'created_at' => $bonus->created_at?->toIso8601String(),
        ];
    }

    public function receiptPdf(Request $request, EmployeeBonus $bonus): SymfonyResponse
    {
        $this->authorizeAccess($request, 'view');

        $bonus->load(['employee.department', 'employee.position', 'tenant', 'approver']);
        $tenant = $bonus->tenant ?? (function_exists('current_tenant') ? current_tenant() : null);

        $pdf = PdfDocument::make(
            view: 'pdf.bonus-receipt',
            data: [
                'bonus' => $bonus,
                'employee' => $bonus->employee,
                'tenant' => $tenant,
                'operatorName' => $request->user()?->name ?? 'Sistema',
            ],
            paper: 'a4',
            orientation: 'portrait',
            lang: $request->input('lang') ?? $request->query('lang'),
        );

        return $pdf->download("comprovativo-bonus-{$bonus->id}.pdf");
    }

    private function authorizeAccess(Request $request, string $mode): void
    {
        $user = $request->user();
        if (! $user) {
            abort(401);
        }

        if ($user->hasAnyRole(['super-admin', 'admin', 'hr-manager', 'manager'])) {
            return;
        }

        $allowed = $mode === 'view'
            ? ($user->can('view_any_benefit') || $user->can('view_any_payroll') || $user->can('view_any_employee'))
            : ($user->can('create_benefit') || $user->can('update_benefit') || $user->can('create_payroll'));

        if (! $allowed) {
            abort(403, 'Sem permissão para gerir bónus.');
        }
    }
}
