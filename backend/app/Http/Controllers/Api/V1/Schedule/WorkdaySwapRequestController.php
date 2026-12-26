<?php

namespace App\Http\Controllers\Api\V1\Schedule;

use App\Http\Controllers\Api\V1\BaseController;
use App\Models\AttendanceRecord;
use App\Models\Employee;
use App\Models\Setting;
use App\Models\WorkdaySwapRequest;
use App\Services\DocumentStorageService;
use App\Services\Import\Attendance\ExcelSheetHelper;
use App\Support\PdfDocument;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

class WorkdaySwapRequestController extends BaseController
{
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        $isManager = $user->hasAnyRole(['super-admin', 'admin', 'hr-manager', 'manager'])
            || $user->can('view_any_leave')
            || $user->can('view_any_attendance');
        $allowedDepartmentIds = $user->allowedDepartmentIds();

        $baseQuery = WorkdaySwapRequest::query()
            ->when(! $isManager, fn ($q) => $q->where('employee_id', $user->employee?->id ?? 0))
            ->when($isManager && $allowedDepartmentIds !== null, fn ($q) => $q->whereHas('employee', fn ($e) => $e->whereIn('department_id', $allowedDepartmentIds)))
            ->when($request->filled('employee_id'), fn ($q) => $q->where('employee_id', $request->integer('employee_id')))
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->string('status')->toString()))
            ->when($request->filled('search'), function ($q) use ($request): void {
                $term = $request->string('search')->toString();
                $q->where(function ($sq) use ($term): void {
                    $sq->where('reason', 'like', "%{$term}%")
                        ->orWhereHas('employee', function ($eq) use ($term): void {
                            $eq->where('first_name', 'like', "%{$term}%")
                                ->orWhere('last_name', 'like', "%{$term}%")
                                ->orWhere('employee_code', 'like', "%{$term}%");
                        });
                });
            });

        $summaryRow = (clone $baseQuery)
            ->selectRaw("
                COUNT(*) as total_records,
                SUM(CASE WHEN status = 'pending' THEN 1 ELSE 0 END) as pending_count,
                SUM(CASE WHEN status = 'approved' THEN 1 ELSE 0 END) as approved_count,
                SUM(CASE WHEN status = 'rejected' THEN 1 ELSE 0 END) as rejected_count,
                SUM(CASE WHEN signed_document_path IS NOT NULL AND signed_document_path != '' THEN 1 ELSE 0 END) as signed_count
            ")
            ->first();

        $paginated = (clone $baseQuery)
            ->with(['employee:id,first_name,last_name,employee_code,department_id,position_id', 'approvedBy:id,name'])
            ->orderByDesc('created_at')
            ->paginate($request->integer('per_page', 20));

        $paginated->setCollection(
            $paginated->getCollection()->map(fn (WorkdaySwapRequest $swap) => $this->serializeSwap($swap))
        );

        return $this->paginated($paginated, extra: [
            'allow_workday_swap' => $this->isWorkdaySwapEnabled(),
            'summary' => [
                'total_records' => (int) ($summaryRow->total_records ?? 0),
                'pending_count' => (int) ($summaryRow->pending_count ?? 0),
                'approved_count' => (int) ($summaryRow->approved_count ?? 0),
                'rejected_count' => (int) ($summaryRow->rejected_count ?? 0),
                'signed_count' => (int) ($summaryRow->signed_count ?? 0),
            ],
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        if (! $this->isWorkdaySwapEnabled()) {
            return $this->error(
                'A mudança de dia de trabalho não está ativada nas configurações desta empresa.',
                422
            );
        }

        $validated = $request->validate([
            'employee_id' => ['nullable', 'integer', Rule::exists('employees', 'id')->where('tenant_id', tenant_id())],
            'original_work_date' => ['required', 'date'],
            'compensation_date' => ['required', 'date', 'different:original_work_date'],
            'reason' => ['nullable', 'string', 'max:1000'],
            'status' => ['sometimes', 'in:pending,approved'],
        ]);

        $user = $request->user();
        $isApprover = $user->hasAnyRole(['super-admin', 'admin', 'hr-manager', 'manager'])
            || $user->can('approve_leave')
            || $user->can('approve_attendance');

        $employeeId = ($isApprover && ! empty($validated['employee_id']))
            ? (int) $validated['employee_id']
            : ($user->employee?->id ?? (! empty($validated['employee_id']) ? (int) $validated['employee_id'] : null));

        $employee = $employeeId ? Employee::find($employeeId) : null;
        if (! $employee) {
            return $this->error('Funcionário não encontrado.', 422);
        }

        $duplicate = WorkdaySwapRequest::query()
            ->where('employee_id', $employee->id)
            ->whereIn('status', ['pending', 'approved'])
            ->where(function ($q) use ($validated): void {
                $q->whereDate('original_work_date', $validated['original_work_date'])
                    ->orWhereDate('compensation_date', $validated['compensation_date']);
            })
            ->exists();

        if ($duplicate) {
            return $this->error('Já existe um pedido de mudança de dia ativo para uma destas datas.', 422);
        }

        $status = $isApprover && ($validated['status'] ?? null) === 'approved' ? 'approved' : 'pending';

        $swap = WorkdaySwapRequest::query()->create([
            'tenant_id' => tenant_id() ?: $employee->tenant_id,
            'employee_id' => $employee->id,
            'original_work_date' => $validated['original_work_date'],
            'compensation_date' => $validated['compensation_date'],
            'reason' => $validated['reason'] ?? null,
            'status' => $status,
            'approved_by' => $status === 'approved' ? $user->id : null,
            'approved_at' => $status === 'approved' ? now() : null,
            'created_by' => $user->id,
        ]);

        if ($status === 'approved') {
            $this->onSwapApproved($swap);
        }

        return $this->success(
            $this->serializeSwap($swap->load(['employee:id,first_name,last_name,employee_code', 'approvedBy:id,name'])),
            'Pedido de mudança de dia de trabalho registado com sucesso.',
            201
        );
    }

    public function approve(Request $request, WorkdaySwapRequest $swap): JsonResponse
    {
        $user = $request->user();
        if (! $user->hasAnyRole(['super-admin', 'admin', 'hr-manager', 'manager']) && ! $user->can('approve_leave') && ! $user->can('approve_attendance')) {
            abort(403);
        }

        $swap->update([
            'status' => 'approved',
            'approved_by' => $user->id,
            'approved_at' => now(),
            'rejected_reason' => null,
        ]);

        $this->onSwapApproved($swap);

        return $this->success(
            $this->serializeSwap($swap->fresh()->load(['employee:id,first_name,last_name,employee_code', 'approvedBy:id,name'])),
            'Mudança de dia de trabalho aprovada.'
        );
    }

    public function reject(Request $request, WorkdaySwapRequest $swap): JsonResponse
    {
        $user = $request->user();
        if (! $user->hasAnyRole(['super-admin', 'admin', 'hr-manager', 'manager']) && ! $user->can('reject_leave') && ! $user->can('approve_attendance')) {
            abort(403);
        }

        $validated = $request->validate([
            'reason' => ['nullable', 'string', 'max:1000'],
        ]);

        $wasApproved = $swap->status === 'approved';
        $swap->update([
            'status' => 'rejected',
            'approved_by' => $user->id,
            'approved_at' => now(),
            'rejected_reason' => $validated['reason'] ?? null,
        ]);

        if ($wasApproved) {
            $this->markPayrollOutdated($swap, 'Mudança de dia de trabalho rejeitada após cálculo da folha.');
        }

        return $this->success(
            $this->serializeSwap($swap->fresh()->load(['employee:id,first_name,last_name,employee_code', 'approvedBy:id,name'])),
            'Mudança de dia de trabalho rejeitada.'
        );
    }

    public function destroy(Request $request, WorkdaySwapRequest $swap): JsonResponse
    {
        $user = $request->user();
        $isOwner = $user->employee?->id === $swap->employee_id && $swap->status === 'pending';
        $isAdmin = $user->hasAnyRole(['super-admin', 'admin', 'hr-manager', 'manager']) || $user->can('delete_leave');

        if (! $isOwner && ! $isAdmin) {
            abort(403);
        }

        $wasApproved = $swap->status === 'approved';
        $swap->delete();

        if ($wasApproved) {
            $this->markPayrollOutdated($swap, 'Mudança de dia de trabalho eliminada após cálculo da folha.');
        }

        return $this->success(null, 'Registo eliminado com sucesso.');
    }

    public function documentPdf(Request $request, WorkdaySwapRequest $swap): SymfonyResponse
    {
        $swap->loadMissing([
            'tenant',
            'employee.department',
            'employee.position',
            'approvedBy:id,name',
        ]);

        $pdf = PdfDocument::make(
            view: 'pdf.workday-swap',
            data: [
                'swap' => $swap,
                'tenant' => $swap->tenant ?? tenant(),
                'employee' => $swap->employee,
                'operatorName' => $request->user()?->name ?: 'Sistema',
            ],
            paper: 'a4',
            orientation: 'portrait',
            lang: $request->query('lang'),
        );

        $code = $swap->employee?->employee_code ?: $swap->employee_id;
        $filename = str_replace(['/', '\\', ' '], '-', "mudanca-dia-trabalho-{$code}-{$swap->id}.pdf");

        return $pdf->download($filename);
    }

    public function uploadSignedDocument(
        Request $request,
        WorkdaySwapRequest $swap,
        DocumentStorageService $storage
    ): JsonResponse {
        $tenantId = (int) $swap->tenant_id;
        $stored = $storage->storeFromRequest(
            $request,
            'file',
            "tenants/{$tenantId}/workday-swaps",
            "humancore/tenants/{$tenantId}/workday-swaps",
            "swap_{$swap->id}_",
            'pdf,jpg,jpeg,png,webp',
            10240
        );

        if (! $stored) {
            return $this->error('Selecione um ficheiro válido (PDF ou imagem até 10 MB).', 422);
        }

        $swap->update([
            'signed_document_path' => $stored['path'],
            'signed_document_name' => $stored['name'] ?? $request->file('file')?->getClientOriginalName() ?? "acordo-troca-{$swap->id}.pdf",
            'signed_document_uploaded_at' => now(),
        ]);

        return $this->success(
            $this->serializeSwap($swap->fresh()->load(['employee:id,first_name,last_name,employee_code', 'approvedBy:id,name'])),
            'Documento assinado carregado com sucesso.'
        );
    }

    public function downloadSignedDocument(
        WorkdaySwapRequest $swap,
        DocumentStorageService $storage
    ): SymfonyResponse {
        if (empty($swap->signed_document_path)) {
            abort(404);
        }

        $path = $swap->signed_document_path;
        if (str_starts_with($path, 'http://') || str_starts_with($path, 'https://')) {
            return redirect()->away($path);
        }

        return $storage->download($path, $swap->signed_document_name ?: "acordo-troca-{$swap->id}.pdf");
    }

    protected function onSwapApproved(WorkdaySwapRequest $swap): void
    {
        // Se já existia falta marcada automaticamente/manualmente no dia original, anular o desconto/falta
        AttendanceRecord::query()
            ->where('employee_id', $swap->employee_id)
            ->whereDate('date', $swap->original_work_date->toDateString())
            ->where('status', 'absent')
            ->update([
                'status' => 'justified',
                'deduct_from_salary' => false,
                'notes' => 'Dia compensado por mudança de dia de trabalho para '.$swap->compensation_date->format('d/m/Y').'.',
            ]);

        $this->markPayrollOutdated($swap, 'Mudança de dia de trabalho aprovada após o cálculo da folha.');
    }

    protected function markPayrollOutdated(WorkdaySwapRequest $swap, string $reason): void
    {
        $dates = [
            $swap->original_work_date?->toDateString(),
            $swap->compensation_date?->toDateString(),
        ];
        $dates = array_values(array_filter($dates));
        if (empty($dates)) {
            return;
        }

        ExcelSheetHelper::markAffectedPayrollOutdated(
            tenantId: (int) $swap->tenant_id,
            employeeIds: [(int) $swap->employee_id],
            minDate: min($dates),
            maxDate: max($dates),
            reason: $reason
        );
    }

    protected function isWorkdaySwapEnabled(): bool
    {
        $val = Setting::where('tenant_id', tenant_id())
            ->where('group', 'leave')
            ->where('key', 'allow_workday_swap')
            ->value('value');

        return filter_var($val ?? false, FILTER_VALIDATE_BOOLEAN);
    }

    /**
     * @return array<string, mixed>
     */
    protected function serializeSwap(WorkdaySwapRequest $swap): array
    {
        return [
            'id' => $swap->id,
            'tenant_id' => $swap->tenant_id,
            'employee_id' => $swap->employee_id,
            'original_work_date' => $swap->original_work_date?->toDateString(),
            'compensation_date' => $swap->compensation_date?->toDateString(),
            'reason' => $swap->reason,
            'status' => $swap->status,
            'approved_by' => $swap->approvedBy ? [
                'id' => $swap->approvedBy->id,
                'name' => $swap->approvedBy->name,
            ] : null,
            'approved_at' => $swap->approved_at?->toISOString(),
            'rejected_reason' => $swap->rejected_reason,
            'has_signed_document' => ! empty($swap->signed_document_path),
            'signed_document_name' => $swap->signed_document_name,
            'signed_document_uploaded_at' => $swap->signed_document_uploaded_at?->toISOString(),
            'employee' => $swap->employee ? [
                'id' => $swap->employee->id,
                'full_name' => $swap->employee->full_name,
                'employee_code' => $swap->employee->employee_code,
            ] : null,
            'created_at' => $swap->created_at?->toISOString(),
        ];
    }
}
