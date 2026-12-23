<?php

namespace App\Http\Controllers\Api\V1\Schedule;

use App\Http\Controllers\Api\V1\BaseController;
use App\Models\Employee;
use App\Models\EmployeeSchedule;
use App\Services\Report\ModuleReportPdfService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

class EmployeeScheduleController extends BaseController
{
    public function index(Request $request): JsonResponse
    {
        $this->authorize('viewAny', EmployeeSchedule::class);

        $baseQuery = EmployeeSchedule::query()
            ->when($request->filled('employee_id'), fn ($q) => $q->where('employee_id', $request->integer('employee_id')))
            ->when($request->filled('shift_id'), fn ($q) => $q->where('shift_id', $request->integer('shift_id')))
            ->when($request->filled('is_active'), fn ($q) => $q->where('is_active', $request->boolean('is_active')))
            ->when($request->filled('search'), function ($q) use ($request) {
                $term = $request->string('search')->toString();
                $q->whereHas('employee', function ($eq) use ($term) {
                    $eq->where('first_name', 'like', "%{$term}%")
                        ->orWhere('last_name', 'like', "%{$term}%")
                        ->orWhere('employee_code', 'like', "%{$term}%");
                });
            });

        $summaryRow = (clone $baseQuery)
            ->selectRaw('
                COUNT(*) as total_records,
                COUNT(DISTINCT employee_id) as unique_employees,
                COUNT(DISTINCT shift_id) as unique_shifts,
                SUM(CASE WHEN is_active = 1 THEN 1 ELSE 0 END) as active_count,
                SUM(CASE WHEN is_active = 0 OR is_active IS NULL THEN 1 ELSE 0 END) as inactive_count
            ')
            ->first();

        $summary = [
            'total_records' => (int) ($summaryRow->total_records ?? 0),
            'unique_employees' => (int) ($summaryRow->unique_employees ?? 0),
            'unique_shifts' => (int) ($summaryRow->unique_shifts ?? 0),
            'active_count' => (int) ($summaryRow->active_count ?? 0),
            'inactive_count' => (int) ($summaryRow->inactive_count ?? 0),
        ];

        $schedules = (clone $baseQuery)
            ->with(['employee:id,first_name,last_name,employee_code', 'shift:id,name,code,start_time,end_time,color,working_days,work_hours'])
            ->orderByDesc('effective_from')
            ->paginate($request->integer('per_page', 15));

        return $this->paginated($schedules->through(fn ($s) => [
            'id' => $s->id,
            'employee_id' => $s->employee_id,
            'shift_id' => $s->shift_id,
            'effective_from' => $s->effective_from?->toDateString(),
            'effective_to' => $s->effective_to?->toDateString(),
            'custom_days' => $s->custom_days,
            'is_active' => $s->is_active,
            'notes' => $s->notes,
            'employee' => $s->employee ? [
                'id' => $s->employee->id,
                'full_name' => $s->employee->full_name,
                'employee_code' => $s->employee->employee_code,
            ] : null,
            'shift' => $s->shift ? [
                'id' => $s->shift->id,
                'name' => $s->shift->name,
                'code' => $s->shift->code,
                'start_time' => $s->shift->start_time,
                'end_time' => $s->shift->end_time,
                'color' => $s->shift->color,
                'working_days' => $s->shift->working_days,
                'work_hours' => $s->shift->work_hours !== null ? (float) $s->shift->work_hours : null,
            ] : null,
            'created_at' => $s->created_at?->toIso8601String(),
        ]), extra: ['summary' => $summary]);
    }

    public function bulkDestroy(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'ids' => ['required', 'array', 'min:1'],
            'ids.*' => ['integer'],
        ]);

        $schedules = EmployeeSchedule::query()
            ->whereIn('id', $validated['ids'])
            ->get();

        foreach ($schedules as $schedule) {
            $this->authorize('delete', $schedule);
        }

        $deleted = 0;
        foreach ($schedules as $schedule) {
            $schedule->delete();
            $deleted++;
        }

        return $this->success(['deleted_count' => $deleted], "{$deleted} escala(s) eliminada(s) com sucesso.");
    }

    public function store(Request $request): JsonResponse
    {
        $this->authorize('create', EmployeeSchedule::class);

        $data = $request->validate([
            'employee_id' => ['required', 'integer', 'exists:employees,id'],
            'shift_id' => ['required', 'integer', 'exists:shifts,id'],
            'effective_from' => ['nullable', 'date'],
            'effective_to' => ['nullable', 'date', 'after_or_equal:effective_from'],
            'custom_days' => ['nullable', 'array'],
            'custom_days.*' => ['integer', 'min:0', 'max:6'],
            'is_active' => ['nullable', 'boolean'],
            'replace_previous' => ['nullable', 'boolean'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);

        $employee = Employee::query()->with('activeContract')->find($data['employee_id']);
        if (empty($data['effective_from'])) {
            $data['effective_from'] = $employee?->activeContract?->start_date?->toDateString()
                ?? now()->toDateString();
        }
        if (! array_key_exists('effective_to', $data) || $data['effective_to'] === null || $data['effective_to'] === '') {
            $data['effective_to'] = $employee?->activeContract?->end_date?->toDateString();
        }

        $replacePrevious = (bool) ($data['replace_previous'] ?? false);
        unset($data['replace_previous']);

        $data['tenant_id'] = tenant_id();
        $data['assigned_by'] = $request->user()->id;

        $isActive = $data['is_active'] ?? true;
        $data['is_active'] = $isActive;

        if ($replacePrevious && $isActive) {
            $newStart = \Carbon\Carbon::parse($data['effective_from']);
            EmployeeSchedule::query()
                ->where('employee_id', $data['employee_id'])
                ->where('is_active', true)
                ->where(function ($q) use ($newStart): void {
                    $q->whereNull('effective_to')
                        ->orWhereDate('effective_to', '>=', $newStart->toDateString());
                })
                ->get()
                ->each(function (EmployeeSchedule $existing) use ($newStart): void {
                    if ($existing->effective_from && $existing->effective_from->lt($newStart)) {
                        $existing->update([
                            'effective_to' => $newStart->copy()->subDay()->toDateString(),
                        ]);
                    } else {
                        $existing->update(['is_active' => false]);
                    }
                });
        }

        $schedule = EmployeeSchedule::query()->create($data);

        return $this->success(
            $schedule->load(['employee', 'shift']),
            'Horário atribuído com sucesso.',
            201,
        );
    }

    public function bulkByDepartment(Request $request): JsonResponse
    {
        $this->authorize('create', EmployeeSchedule::class);

        $data = $request->validate([
            'department_id' => ['required', 'integer', 'exists:departments,id'],
            'shift_id' => ['required', 'integer', 'exists:shifts,id'],
            'effective_from' => ['required', 'date'],
            'effective_to' => ['nullable', 'date', 'after_or_equal:effective_from'],
            'replace_previous' => ['nullable', 'boolean'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);

        $employees = Employee::query()
            ->where('tenant_id', tenant_id())
            ->where('department_id', $data['department_id'])
            ->whereIn('status', ['active', 'probation', 'on_leave'])
            ->get();

        if ($employees->isEmpty()) {
            return $this->error('Nenhum funcionário ativo encontrado neste departamento.', 422);
        }

        $replacePrevious = (bool) ($data['replace_previous'] ?? true);
        $newStart = \Carbon\Carbon::parse($data['effective_from']);
        $assigned = 0;

        foreach ($employees as $employee) {
            if ($replacePrevious) {
                EmployeeSchedule::query()
                    ->where('employee_id', $employee->id)
                    ->where('is_active', true)
                    ->where(function ($q) use ($newStart): void {
                        $q->whereNull('effective_to')
                            ->orWhereDate('effective_to', '>=', $newStart->toDateString());
                    })
                    ->get()
                    ->each(function (EmployeeSchedule $existing) use ($newStart): void {
                        if ($existing->effective_from && $existing->effective_from->lt($newStart)) {
                            $existing->update(['effective_to' => $newStart->copy()->subDay()->toDateString()]);
                        } else {
                            $existing->update(['is_active' => false]);
                        }
                    });
            }

            EmployeeSchedule::query()->create([
                'tenant_id' => tenant_id(),
                'employee_id' => $employee->id,
                'shift_id' => $data['shift_id'],
                'effective_from' => $data['effective_from'],
                'effective_to' => $data['effective_to'] ?? null,
                'is_active' => true,
                'assigned_by' => $request->user()->id,
                'notes' => $data['notes'] ?? 'Atribuído por departamento.',
            ]);
            $assigned++;
        }

        return $this->success(
            ['assigned_count' => $assigned],
            "Turno atribuído a {$assigned} funcionário(s) do departamento."
        );
    }

    public function show(EmployeeSchedule $employeeSchedule): JsonResponse
    {
        $this->authorize('view', $employeeSchedule);

        return $this->success(
            $employeeSchedule->load(['employee', 'shift', 'assignedBy'])
        );
    }

    public function update(Request $request, EmployeeSchedule $employeeSchedule): JsonResponse
    {
        $this->authorize('update', $employeeSchedule);

        $data = $request->validate([
            'shift_id' => ['sometimes', 'integer', 'exists:shifts,id'],
            'effective_from' => ['sometimes', 'date'],
            'effective_to' => ['nullable', 'date', 'after_or_equal:effective_from'],
            'custom_days' => ['nullable', 'array'],
            'custom_days.*' => ['integer', 'min:0', 'max:6'],
            'is_active' => ['nullable', 'boolean'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);

        $employeeSchedule->update($data);

        return $this->success(
            $employeeSchedule->fresh()->load(['employee', 'shift']),
            'Horário atualizado com sucesso.',
        );
    }

    public function destroy(EmployeeSchedule $employeeSchedule): JsonResponse
    {
        $this->authorize('delete', $employeeSchedule);

        $employeeSchedule->delete();

        return $this->success(null, 'Horário removido com sucesso.');
    }

    public function mySchedule(Request $request): JsonResponse
    {
        $employee = auth()->user()->employee;
        if (! $employee) {
            return $this->error('Utilizador sem funcionário associado.', 422);
        }

        $schedules = EmployeeSchedule::query()
            ->where('employee_id', $employee->id)
            ->where('tenant_id', tenant_id())
            ->with('shift')
            ->where(function ($q) {
                $q->where('is_active', true)
                    ->whereDate('effective_from', '<=', now()->toDateString())
                    ->where(function ($q2) {
                        $q2->whereNull('effective_to')
                            ->orWhere('effective_to', '>=', now());
                    });
            })
            ->orderByDesc('effective_from')
            ->get()
            ->filter(function (EmployeeSchedule $schedule) {
                $days = $schedule->custom_days ?? $schedule->shift?->working_days;

                return $days === null || in_array(now()->dayOfWeek, array_map('intval', $days), true);
            })
            ->map(fn ($s) => [
                'id' => $s->id,
                'shift' => $s->shift ? [
                    'id' => $s->shift->id,
                    'name' => $s->shift->name,
                    'code' => $s->shift->code,
                    'start_time' => $s->shift->start_time,
                    'end_time' => $s->shift->end_time,
                    'break_minutes' => $s->shift->break_minutes,
                    'work_hours' => (float) $s->shift->work_hours,
                    'working_days' => $s->shift->working_days ?? [],
                    'color' => $s->shift->color,
                    'is_night_shift' => $s->shift->is_night_shift,
                ] : null,
                'effective_from' => $s->effective_from?->toDateString(),
                'effective_to' => $s->effective_to?->toDateString(),
                'custom_days' => $s->custom_days,
            ])
            ->values();

        return $this->success($schedules);
    }

    public function reportPdf(Request $request, ModuleReportPdfService $pdfService): SymfonyResponse
    {
        $this->authorize('viewAny', EmployeeSchedule::class);
        $ids = array_values(array_filter((array) $request->input('ids', []), fn ($v) => is_numeric($v)));

        $items = EmployeeSchedule::query()
            ->with(['employee:id,first_name,last_name,employee_code', 'shift:id,name,start_time,end_time,work_hours'])
            ->when(count($ids) > 0, fn ($q) => $q->whereIn('id', $ids))
            ->when($request->filled('employee_id'), fn ($q) => $q->where('employee_id', $request->integer('employee_id')))
            ->when($request->filled('shift_id'), fn ($q) => $q->where('shift_id', $request->integer('shift_id')))
            ->when($request->filled('is_active'), fn ($q) => $q->where('is_active', $request->boolean('is_active')))
            ->when($request->filled('search'), function ($q) use ($request) {
                $term = (string) $request->input('search');
                $q->whereHas('employee', function ($eq) use ($term) {
                    $eq->where('first_name', 'like', "%{$term}%")
                        ->orWhere('last_name', 'like', "%{$term}%")
                        ->orWhere('employee_code', 'like', "%{$term}%");
                });
            })
            ->orderByDesc('effective_from')
            ->get();

        $rows = $items->map(fn (EmployeeSchedule $s) => [
            $s->employee?->employee_code ?? '—',
            $s->employee?->full_name ?? "#{$s->employee_id}",
            $s->shift?->name ?? '—',
            $s->shift ? "{$s->shift->start_time} – {$s->shift->end_time}" : '—',
            $s->effective_from?->format('d/m/Y') ?? '—',
            $s->effective_to?->format('d/m/Y') ?? 'Sem termo',
            $s->is_active ? 'Ativa' : 'Inativa',
        ])->values()->all();

        return $pdfService->download(
            request: $request,
            title: 'Relatório de Escalas dos Funcionários',
            subtitle: 'Atribuição de turnos e vigência das escalas',
            filename: 'relatorio-escalas-'.now()->format('Ymd-His').'.pdf',
            columns: [
                ['label' => 'Código'],
                ['label' => 'Funcionário'],
                ['label' => 'Turno'],
                ['label' => 'Horário'],
                ['label' => 'Início'],
                ['label' => 'Fim'],
                ['label' => 'Estado'],
            ],
            rows: $rows,
            isSelectedScope: count($ids) > 0,
            totals: [
                ['label' => 'Total de Escalas', 'value' => (string) count($rows)],
            ],
        );
    }
}
