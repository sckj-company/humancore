<?php

namespace App\Http\Controllers\Api\V1\Attendance;

use App\Http\Controllers\Api\V1\BaseController;
use App\Http\Resources\V1\AttendanceResource;
use App\Models\AttendanceRecord;
use App\Models\Employee;
use App\Models\EmployeeSchedule;
use App\Models\Shift;
use App\Models\Setting;
use App\Services\Attendance\OvertimePayCalculator;
use App\Services\Attendance\WorkedHoursCalculator;
use App\Services\CloudinaryService;
use App\Services\Report\ModuleReportPdfService;
use App\Support\PdfDocument;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

class AttendanceController extends BaseController
{
    public function toggle(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'employee_id' => ['nullable', 'integer', 'exists:employees,id'],
            'shift_id' => ['nullable', 'integer', 'exists:shifts,id'],
            'date' => ['nullable', 'date', 'before_or_equal:today'],
        ]);
        $employeeId = $request->input('employee_id') ?: auth()->user()->employee?->id;
        $employee = Employee::find($employeeId);
        if (! $employee) {
            return $this->error('Funcionário não encontrado.', 422);
        }
        if (! $employee->isApproved()) {
            return $this->error('Funcionário aguarda aprovação e verificação dos documentos.', 422);
        }

        $today = $validated['date'] ?? now()->toDateString();
        if (Carbon::parse($today)->startOfDay()->isFuture()) {
            return $this->error('Não é permitido registar presenças para datas futuras.', 422);
        }

        $schedule = $this->scheduleForDate($employee, $today, $validated['shift_id'] ?? null);
        $shiftId = $schedule->shift_id;
        $record = $this->recordForShift($employee->id, $today, $shiftId)->first();

        if ($record && $record->clock_in && $record->clock_out) {
            return $this->error('A entrada e a saída de hoje já foram registadas para este funcionário.', 422);
        }

        if (! $record) {
            $record = AttendanceRecord::create([
                'employee_id' => $employee->id,
                'shift_id' => $shiftId,
                'tenant_id' => tenant_id() ?: $employee->tenant_id,
                'date' => $today,
                'status' => 'present',
            ]);
        }

        if ($record->clock_in && ! $record->clock_out) {
            $record->clock_out = now();
            $record->total_worked = $this->workedMinutes(
                Carbon::parse($record->clock_in),
                $record->clock_out,
                $schedule->shift,
                $record->break_start ? Carbon::parse($record->break_start) : null,
                $record->break_end ? Carbon::parse($record->break_end) : null,
            );
            $record->overtime_minutes = $this->overtimeMinutes($today, $record->clock_out, $employee, $schedule->shift);
            $record->overtime_amount = app(OvertimePayCalculator::class)->amount($employee, $record->overtime_minutes);
            $record->status = $this->resolveStatus($record, $schedule->shift);
            $record->save();

            return $this->success(new AttendanceResource($record->load('shift')), 'Saída registada.');
        }

        $record->clock_in = now();
        $record->late_minutes = $this->lateMinutes($today, $record->clock_in, $employee, $schedule->shift);
        $record->status = $record->late_minutes > 0 ? 'late' : 'present';
        $record->ip_address = $request->ip();
        $record->device_info = substr((string) $request->userAgent(), 0, 250);
        $record->save();

        return $this->success(new AttendanceResource($record->load('shift')), 'Entrada registada.');
    }

    public function today(Request $request): JsonResponse
    {
        $employeeId = $request->input('employee_id') ?: auth()->user()->employee?->id;
        if (! $employeeId) {
            return $this->error('Funcionário não especificado.', 422);
        }

        $query = AttendanceRecord::with('shift')
            ->where('employee_id', $employeeId)
            ->whereDate('date', now()->toDateString());
        if ($request->filled('shift_id')) {
            $query->where('shift_id', $request->integer('shift_id'));
        }
        $record = $query->latest('id')->first();

        return $this->success($record ? new AttendanceResource($record) : null);
    }

    public function storeManual(Request $request): JsonResponse
    {
        $this->authorize('create', AttendanceRecord::class);

        $validated = $request->validate([
            'employee_id' => ['required', 'integer', 'exists:employees,id'],
            'shift_id' => ['nullable', 'integer', 'exists:shifts,id'],
            'assign_shift' => ['sometimes', 'boolean'],
            'date' => ['required', 'date', 'before_or_equal:today'],
            'clock_in' => ['nullable', 'date_format:H:i'],
            'clock_out' => ['nullable', 'date_format:H:i'],
            'status' => ['required', 'in:present,absent,late,half_day,holiday,vacation,sick,justified'],
            'deduct_from_salary' => ['sometimes', 'boolean'],
            'notes' => ['nullable', 'string', 'max:500'],
        ], [
            'date.before_or_equal' => 'Não é permitido registar presenças para datas futuras.',
        ]);

        if (Carbon::parse($validated['date'])->startOfDay()->isFuture()) {
            return $this->error('Não é permitido registar presenças para datas futuras.', 422);
        }

        $employee = Employee::findOrFail($validated['employee_id']);
        if (! $employee->isApproved()) {
            return $this->error('Funcionário aguarda aprovação e verificação dos documentos.', 422);
        }

        if ($validated['status'] === 'absent') {
            $approvedSwap = \App\Models\WorkdaySwapRequest::query()
                ->where('employee_id', $employee->id)
                ->where('status', 'approved')
                ->whereDate('original_work_date', $validated['date'])
                ->first();

            if ($approvedSwap) {
                return $this->error(
                    'Não é possível marcar falta neste dia: existe uma mudança de dia de trabalho aprovada com compensação em '.$approvedSwap->compensation_date->format('d/m/Y').'.',
                    422
                );
            }
        }

        if (! empty($validated['assign_shift']) && ! empty($validated['shift_id'])) {
            EmployeeSchedule::query()->firstOrCreate(
                [
                    'tenant_id' => $employee->tenant_id,
                    'employee_id' => $employee->id,
                    'shift_id' => (int) $validated['shift_id'],
                    'is_active' => true,
                ],
                [
                    'effective_from' => $employee->activeContract?->start_date?->toDateString() ?? $validated['date'],
                    'effective_to' => $employee->activeContract?->end_date?->toDateString(),
                    'assigned_by' => $request->user()?->id,
                    'notes' => 'Vinculado ao registar presença manual.',
                ]
            );
        }

        $schedule = $this->scheduleForDate($employee, $validated['date'], $validated['shift_id'] ?? null);
        $shiftId = $schedule->shift_id;
        $existing = $this->recordForShift($employee->id, $validated['date'], $shiftId)->first();

        if ($existing && $existing->clock_in && $existing->clock_out) {
            return $this->error('A jornada deste dia já foi fechada e não permite novos registos de presença.', 422);
        }

        $totalMinutes = 0;
        $lateMinutes = 0;
        $overtimeMinutes = 0;

        $timezone = $this->tenantTimezone();
        $inDateTime = null;
        $outDateTime = null;
        if (! empty($validated['clock_in'])) {
            $inDateTime = Carbon::parse($validated['date'].' '.$validated['clock_in'], $timezone);
            $lateMinutes = $this->lateMinutes($validated['date'], $inDateTime, $employee, $schedule->shift);
        }
        if (! empty($validated['clock_out'])) {
            $outDateTime = $this->parseClockOut($validated['date'], $validated['clock_out'], $inDateTime, $schedule->shift, $timezone);
            $overtimeMinutes = $this->overtimeMinutes($validated['date'], $outDateTime, $employee, $schedule->shift);
        }
        if ($inDateTime && $outDateTime) {
            $totalMinutes = $this->workedMinutes($inDateTime, $outDateTime, $schedule->shift);
        }

        $record = AttendanceRecord::updateOrCreate(
            [
                'employee_id' => $employee->id,
                'date' => $validated['date'],
                'shift_id' => $shiftId,
            ],
            [
                'tenant_id' => tenant_id() ?: $employee->tenant_id,
                'shift_id' => $shiftId,
                'clock_in' => $inDateTime,
                'clock_out' => $outDateTime,
                'total_worked' => $totalMinutes,
                'late_minutes' => $lateMinutes,
                'overtime_minutes' => $overtimeMinutes,
                'overtime_amount' => app(OvertimePayCalculator::class)->amount($employee, $overtimeMinutes),
                'status' => $validated['status'] === 'late' || $lateMinutes > 0 ? 'late' : $validated['status'],
                'deduct_from_salary' => $request->boolean('deduct_from_salary', false),
                'notes' => $validated['notes'] ?? null,
            ]
        );

        return $this->success(new AttendanceResource($record->load(['employee', 'shift'])), 'Presença registada com sucesso.', 201);
    }

    public function index(Request $request): JsonResponse
    {
        $this->authorize('viewAny', AttendanceRecord::class);
        $allowedDepartmentIds = $request->user()?->allowedDepartmentIds();

        $baseQuery = AttendanceRecord::query()
            ->when($allowedDepartmentIds !== null, fn ($q) => $q->whereHas('employee', fn ($e) => $e->whereIn('department_id', $allowedDepartmentIds)))
            ->when($request->filled('employee_id'), fn ($q) => $q->where('employee_id', $request->integer('employee_id')))
            ->when($request->string('date')->toString(), fn ($q, $d) => $q->whereDate('date', $d))
            ->when($request->filled('date_from'), fn ($q) => $q->whereDate('date', '>=', $request->string('date_from')->toString()))
            ->when($request->filled('date_to'), fn ($q) => $q->whereDate('date', '<=', $request->string('date_to')->toString()))
            ->when($request->has('deduct_from_salary') && $request->input('deduct_from_salary') !== '', fn ($q) => $q->where('deduct_from_salary', $request->boolean('deduct_from_salary')))
            ->when($request->string('status')->toString(), function ($q, $s) {
                if ($s === 'late') {
                    $q->where(fn ($sub) => $sub->where('status', 'late')->orWhere('late_minutes', '>', 0));
                } else {
                    $q->where('status', $s);
                }
            })
            ->when($request->string('search')->toString(), function ($q, $s) {
                $q->whereHas('employee', function ($e) use ($s) {
                    $e->where(function ($inner) use ($s) {
                        $inner->where('first_name', 'like', "%{$s}%")
                            ->orWhere('last_name', 'like', "%{$s}%")
                            ->orWhere('employee_code', 'like', "%{$s}%");
                    });
                });
            });

        $summaryRow = (clone $baseQuery)
            ->selectRaw("
                COUNT(*) as total_records,
                COUNT(DISTINCT employee_id) as unique_employees,
                SUM(CASE WHEN status = 'present' THEN 1 ELSE 0 END) as present_count,
                SUM(CASE WHEN status = 'late' OR late_minutes > 0 THEN 1 ELSE 0 END) as late_count,
                SUM(CASE WHEN status = 'absent' THEN 1 ELSE 0 END) as absent_count,
                SUM(CASE WHEN deduct_from_salary = 1 THEN 1 ELSE 0 END) as deduct_count,
                SUM(CASE WHEN deduct_from_salary = 0 OR deduct_from_salary IS NULL THEN 1 ELSE 0 END) as no_deduct_count,
                COALESCE(SUM(late_minutes), 0) as total_late_minutes,
                COALESCE(SUM(overtime_minutes), 0) as total_overtime_minutes
            ")
            ->first();

        $summary = [
            'total_records' => (int) ($summaryRow->total_records ?? 0),
            'unique_employees' => (int) ($summaryRow->unique_employees ?? 0),
            'present_count' => (int) ($summaryRow->present_count ?? 0),
            'late_count' => (int) ($summaryRow->late_count ?? 0),
            'absent_count' => (int) ($summaryRow->absent_count ?? 0),
            'deduct_count' => (int) ($summaryRow->deduct_count ?? 0),
            'no_deduct_count' => (int) ($summaryRow->no_deduct_count ?? 0),
            'total_late_minutes' => (int) ($summaryRow->total_late_minutes ?? 0),
            'total_overtime_minutes' => (int) ($summaryRow->total_overtime_minutes ?? 0),
        ];

        $records = (clone $baseQuery)
            ->with(['employee', 'shift'])
            ->orderByDesc('date')
            ->paginate($request->integer('per_page', 20));

        return $this->paginated(AttendanceResource::collection($records), extra: ['summary' => $summary]);
    }

    public function destroy(AttendanceRecord $record): JsonResponse
    {
        $this->authorize('delete', $record);

        $record->delete();

        return $this->success(null, 'Registo de presença eliminado com sucesso.');
    }

    public function bulkDestroy(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'ids' => ['required', 'array', 'min:1'],
            'ids.*' => ['integer'],
        ]);

        $allowedDepartmentIds = $request->user()?->allowedDepartmentIds();

        $records = AttendanceRecord::query()
            ->whereIn('id', $validated['ids'])
            ->when($allowedDepartmentIds !== null, fn ($q) => $q->whereHas('employee', fn ($e) => $e->whereIn('department_id', $allowedDepartmentIds)))
            ->get();

        foreach ($records as $record) {
            $this->authorize('delete', $record);
        }

        $deleted = 0;
        foreach ($records as $record) {
            $record->delete();
            $deleted++;
        }

        return $this->success(['deleted_count' => $deleted], "{$deleted} registo(s) eliminado(s) com sucesso.");
    }

    public function myHistory(Request $request): JsonResponse
    {
        $employee = auth()->user()->employee;
        if (! $employee) {
            return $this->error('Utilizador sem funcionário associado.', 422);
        }

        $records = AttendanceRecord::with('shift')->where('employee_id', $employee->id)
            ->orderByDesc('date')
            ->paginate($request->integer('per_page', 20));

        return $this->paginated(AttendanceResource::collection($records));
    }

    public function update(Request $request, AttendanceRecord $record): JsonResponse
    {
        $this->authorize('update', $record);

        $validated = $request->validate([
            'date' => ['sometimes', 'required', 'date', 'before_or_equal:today'],
            'shift_id' => ['sometimes', 'nullable', 'integer', 'exists:shifts,id'],
            'clock_in' => ['sometimes', 'nullable', 'date_format:H:i'],
            'clock_out' => ['sometimes', 'nullable', 'date_format:H:i'],
            'status' => ['sometimes', 'required', 'in:present,absent,late,half_day,holiday,vacation,sick,justified'],
            'notes' => ['nullable', 'string', 'max:1000'],
            'deduct_from_salary' => ['sometimes', 'boolean'],
        ]);

        $date = $validated['date'] ?? $record->date->toDateString();
        $shiftId = array_key_exists('shift_id', $validated) ? $validated['shift_id'] : $record->shift_id;
        $attendanceChanged = array_key_exists('date', $validated)
            || array_key_exists('shift_id', $validated)
            || array_key_exists('clock_in', $validated)
            || array_key_exists('clock_out', $validated);

        if ($attendanceChanged) {
            $employee = $record->employee;
            $schedule = $this->scheduleForDate($employee, $date, $shiftId, true);
            $shiftId = $schedule->shift_id;

            $collision = $this->recordForShift($employee->id, $date, $shiftId)
                ->whereKeyNot($record->id)
                ->exists();
            if ($collision) {
                throw ValidationException::withMessages([
                    'date' => 'Já existe uma marcação para este funcionário, turno e data.',
                ]);
            }

            $timezone = $this->tenantTimezone();
            $clockIn = array_key_exists('clock_in', $validated)
                ? $validated['clock_in']
                : $record->clock_in?->format('H:i');
            $clockOut = array_key_exists('clock_out', $validated)
                ? $validated['clock_out']
                : $record->clock_out?->format('H:i');
            $inDateTime = $clockIn ? Carbon::parse($date.' '.$clockIn, $timezone) : null;
            $outDateTime = $clockOut ? $this->parseClockOut($date, $clockOut, $inDateTime, $schedule->shift, $timezone) : null;

            $validated['date'] = $date;
            $validated['shift_id'] = $shiftId;
            $validated['clock_in'] = $inDateTime;
            $validated['clock_out'] = $outDateTime;
            $validated['total_worked'] = $inDateTime && $outDateTime
                ? $this->workedMinutes($inDateTime, $outDateTime, $schedule->shift)
                : 0;
            $validated['late_minutes'] = $inDateTime
                ? $this->lateMinutes($date, $inDateTime, $employee, $schedule->shift)
                : 0;
            $validated['overtime_minutes'] = $outDateTime
                ? $this->overtimeMinutes($date, $outDateTime, $employee, $schedule->shift)
                : 0;
            $validated['overtime_amount'] = app(OvertimePayCalculator::class)->amount($employee, $validated['overtime_minutes']);
        }

        $record->update($validated);

        return $this->success(new AttendanceResource($record->fresh(['shift'])), 'Presença atualizada.');
    }

    protected function lateMinutes(string $date, \DateTimeInterface $clockIn, Employee $employee, ?Shift $shift = null): int
    {
        $time = $shift?->start_time ?: (string) ($this->setting('hr.work_start_time') ?? '');
        $grace = (int) ($shift?->late_tolerance_minutes ?? (int) ($this->setting('hr.late_grace_minutes') ?? 10));

        if (! $time) {
            return 0;
        }

        $timezone = $this->tenantTimezone();
        $expected = Carbon::parse($date.' '.$time, $timezone);
        $actual = Carbon::parse($clockIn)->setTimezone($timezone);

        $latestOnTime = $expected->copy()->addMinutes($grace);

        return $actual->greaterThan($latestOnTime)
            ? (int) $latestOnTime->diffInMinutes($actual)
            : 0;
    }

    protected function overtimeMinutes(string $date, \DateTimeInterface $clockOut, Employee $employee, ?Shift $shift = null): int
    {
        $endTime = $shift?->end_time ?: (string) ($this->setting('hr.work_end_time') ?? '');

        if (! $endTime) {
            return 0;
        }

        $timezone = $this->tenantTimezone();
        $expected = Carbon::parse($date.' '.$endTime, $timezone);
        if ($this->isNightShift($date, $endTime, $shift, $timezone)) {
            $expected->addDay();
        }

        $actual = Carbon::parse($clockOut)->setTimezone($timezone);
        if ($actual->lessThanOrEqualTo($expected)) {
            return 0;
        }

        return (int) $expected->diffInMinutes($actual);
    }

    protected function resolveStatus(AttendanceRecord $record, ?Shift $shift = null): string
    {
        $dailyHours = (float) ($shift?->work_hours ?: ($this->setting('hr.daily_hours') ?? 8));
        $threshold = (int) round($dailyHours * 30);

        if (($record->total_worked ?? 0) < $threshold) {
            return 'half_day';
        }

        return $record->late_minutes > 0 ? 'late' : 'present';
    }

    protected function setting(string $key): mixed
    {
        [$group, $k] = explode('.', $key, 2);

        return Setting::where('tenant_id', tenant_id())
            ->where('group', $group)
            ->where('key', $k)
            ->first()?->value;
    }

    public function downloadLateDeclarationPdf(Request $request, AttendanceRecord $record): SymfonyResponse
    {
        $user = $request->user();
        if (! $user || (int) $user->employee?->id !== (int) $record->employee_id) {
            $this->authorize('view', $record);
        }

        if (! in_array($record->status, ['late', 'absent'], true) && (int) $record->late_minutes <= 0) {
            return $this->error('Este registo de presença não possui atraso ou ausência registada.', 422);
        }

        $record->load(['employee.department', 'employee.activeContract.position', 'shift', 'tenant']);

        $pdf = PdfDocument::make(
            view: 'pdf.attendance-late-declaration',
            data: [
                'record' => $record,
                'employee' => $record->employee,
                'shift' => $record->shift,
                'tenant' => $record->tenant ?? current_tenant(),
                'operatorName' => $user?->name ?: 'Sistema',
            ],
            paper: 'a4',
            orientation: 'portrait',
            lang: $request->input('lang'),
        );

        $empCode = $record->employee?->employee_code ?: $record->employee_id;
        $dateStr = $record->date?->format('Y-m-d') ?: 'data';
        $prefix = $record->status === 'absent' ? 'comprovativo-ausencia' : 'comprovativo-atraso';
        $filename = "{$prefix}-{$empCode}-{$dateStr}.pdf";

        if ($request->input('disposition') === 'inline') {
            return $pdf->stream($filename);
        }

        return $pdf->download($filename);
    }

    public function uploadLateDeclaration(Request $request, AttendanceRecord $record, CloudinaryService $cloudinary): JsonResponse
    {
        $user = $request->user();
        if (! $user || (int) $user->employee?->id !== (int) $record->employee_id) {
            $this->authorize('update', $record);
        }

        if (! in_array($record->status, ['late', 'absent'], true) && (int) $record->late_minutes <= 0) {
            return $this->error('Este registo de presença não possui atraso ou ausência registada.', 422);
        }

        $validated = $request->validate([
            'file' => ['required', 'file', 'mimes:pdf,jpg,jpeg,png,webp', 'max:10240'],
        ]);

        $file = $validated['file'];
        $tenantId = (int) ($record->tenant_id ?: tenant_id());
        $upload = $cloudinary->upload($file, "humancore/attendance-late-docs/{$tenantId}", 'auto');

        if (! empty($record->late_document_public_id)) {
            try {
                $cloudinary->delete($record->late_document_public_id);
            } catch (\Throwable) {
                // Non-fatal cleanup
            }
        }

        $record->update([
            'late_document_path' => $upload['url'],
            'late_document_public_id' => $upload['public_id'] ?: null,
            'late_document_name' => $file->getClientOriginalName(),
            'late_document_uploaded_at' => now(),
            'late_document_uploaded_by' => $user?->id,
        ]);

        return $this->success(
            new AttendanceResource($record->fresh(['employee', 'shift'])),
            'Documento de atraso assinado carregado com sucesso.',
        );
    }

    private function tenantTimezone(): string
    {
        return tenant()?->timezone ?? config('app.timezone', 'Africa/Luanda');
    }

    private function isNightShift(string $date, string $endTime, ?Shift $shift, string $timezone): bool
    {
        if ($shift?->is_night_shift) {
            return true;
        }

        if (! $shift?->start_time) {
            return false;
        }

        return Carbon::parse($date.' '.$endTime, $timezone)
            ->lessThanOrEqualTo(Carbon::parse($date.' '.$shift->start_time, $timezone));
    }

    private function parseClockOut(string $date, string $clockOut, ?Carbon $inDateTime, ?Shift $shift, string $timezone): Carbon
    {
        $outDateTime = Carbon::parse($date.' '.$clockOut, $timezone);

        if ($inDateTime && $outDateTime->lessThanOrEqualTo($inDateTime)) {
            $outDateTime->addDay();
        } elseif (! $inDateTime && $shift?->end_time && $this->isNightShift($date, $shift->end_time, $shift, $timezone)) {
            $startRef = $shift->start_time ? Carbon::parse($date.' '.$shift->start_time, $timezone) : null;
            if ($startRef && $outDateTime->lessThanOrEqualTo($startRef)) {
                $outDateTime->addDay();
            }
        }

        return $outDateTime;
    }

    private function workedMinutes(
        Carbon $clockIn,
        Carbon $clockOut,
        ?Shift $shift,
        ?Carbon $breakStart = null,
        ?Carbon $breakEnd = null,
    ): int {
        return app(WorkedHoursCalculator::class)->workedMinutes($clockIn, $clockOut, $shift, $breakStart, $breakEnd);
    }

    private function recordForShift(int $employeeId, string $date, ?int $shiftId)
    {
        $query = AttendanceRecord::query()
            ->where('employee_id', $employeeId)
            ->whereDate('date', $date);

        return $shiftId === null
            ? $query->whereNull('shift_id')
            : $query->where('shift_id', $shiftId);
    }

    private function scheduleForDate(Employee $employee, string $date, ?int $shiftId, bool $includeInactive = false): EmployeeSchedule
    {
        $schedules = $employee->schedules()
            ->with('shift')
            ->whereDate('effective_from', '<=', $date)
            ->where(fn ($query) => $query->whereNull('effective_to')->orWhereDate('effective_to', '>=', $date))
            ->when(! $includeInactive, fn ($query) => $query->where('is_active', true))
            ->get()
            ->filter(function (EmployeeSchedule $schedule) use ($date) {
                if (! $schedule->shift) {
                    return false;
                }
                $days = $schedule->custom_days ?? $schedule->shift->working_days;

                return $days === null || in_array(Carbon::parse($date)->dayOfWeek, array_map('intval', $days), true);
            });

        if ($schedules->isEmpty()) {
            throw ValidationException::withMessages([
                'shift_id' => 'O funcionário não possui nenhum turno vinculado para esta data. Vincule um turno antes de registar presença.',
            ]);
        }

        if ($shiftId !== null) {
            $schedule = $schedules->firstWhere('shift_id', $shiftId);
            if (! $schedule) {
                throw ValidationException::withMessages([
                    'shift_id' => 'O turno selecionado não está atribuído ao funcionário nesta data.',
                ]);
            }

            return $schedule;
        }

        if ($schedules->count() > 1) {
            throw ValidationException::withMessages([
                'shift_id' => 'Selecione o turno correspondente a esta marcação.',
            ]);
        }

        /** @var EmployeeSchedule $schedule */
        $schedule = $schedules->first();

        return $schedule;
    }

    public function listReportPdf(Request $request, ModuleReportPdfService $pdfService): SymfonyResponse
    {
        $this->authorize('viewAny', AttendanceRecord::class);
        $allowedDepartmentIds = $request->user()?->allowedDepartmentIds();
        $ids = array_values(array_filter((array) $request->input('ids', []), fn ($v) => is_numeric($v)));

        $records = AttendanceRecord::query()
            ->with(['employee:id,first_name,last_name,employee_code,department_id', 'shift:id,name'])
            ->when($allowedDepartmentIds !== null, fn ($q) => $q->whereHas('employee', fn ($e) => $e->whereIn('department_id', $allowedDepartmentIds)))
            ->when(count($ids) > 0, fn ($q) => $q->whereIn('id', $ids))
            ->when($request->filled('employee_id'), fn ($q) => $q->where('employee_id', $request->integer('employee_id')))
            ->when($request->filled('date'), fn ($q) => $q->whereDate('date', (string) $request->input('date')))
            ->when($request->filled('date_from'), fn ($q) => $q->whereDate('date', '>=', (string) $request->input('date_from')))
            ->when($request->filled('date_to'), fn ($q) => $q->whereDate('date', '<=', (string) $request->input('date_to')))
            ->when($request->filled('status'), function ($q) use ($request) {
                $s = (string) $request->input('status');
                if ($s === 'late') {
                    $q->where(fn ($sub) => $sub->where('status', 'late')->orWhere('late_minutes', '>', 0));
                } else {
                    $q->where('status', $s);
                }
            })
            ->when($request->filled('search'), function ($q) use ($request) {
                $s = (string) $request->input('search');
                $q->whereHas('employee', function ($e) use ($s) {
                    $e->where(function ($inner) use ($s) {
                        $inner->where('first_name', 'like', "%{$s}%")
                            ->orWhere('last_name', 'like', "%{$s}%")
                            ->orWhere('employee_code', 'like', "%{$s}%");
                    });
                });
            })
            ->orderByDesc('date')
            ->get();

        $statusLabels = [
            'present' => 'Presente',
            'late' => 'Atraso',
            'absent' => 'Falta Injustificada',
            'half_day' => 'Meio Dia',
            'holiday' => 'Feriado',
            'justified' => 'Justificada',
            'sick' => 'Doença',
            'vacation' => 'Férias',
        ];

        $title = match ($request->input('status')) {
            'late' => 'Relatório de Atrasos',
            'absent' => 'Relatório de Faltas Injustificadas',
            default => 'Relatório de Registos de Presença',
        };

        $rows = $records->map(function (AttendanceRecord $r) use ($statusLabels) {
            $worked = $r->total_worked ? sprintf('%dh %02dm', intdiv((int) $r->total_worked, 60), (int) $r->total_worked % 60) : '—';

            return [
                $r->employee?->employee_code ?? '—',
                $r->employee?->full_name ?? "#{$r->employee_id}",
                $r->date?->format('d/m/Y') ?? '—',
                $r->shift?->name ?? '—',
                $r->clock_in ? Carbon::parse($r->clock_in)->format('H:i') : '—',
                $r->clock_out ? Carbon::parse($r->clock_out)->format('H:i') : '—',
                $worked,
                $r->late_minutes > 0 ? "{$r->late_minutes} min" : '—',
                $statusLabels[$r->status] ?? $r->status,
            ];
        })->values()->all();

        $totalLate = (int) $records->sum('late_minutes');

        return $pdfService->download(
            request: $request,
            title: $title,
            subtitle: 'Listagem de assiduidade, atrasos e faltas',
            filename: 'relatorio-presencas-lista-'.now()->format('Ymd-His').'.pdf',
            columns: [
                ['label' => 'Código'],
                ['label' => 'Funcionário'],
                ['label' => 'Data'],
                ['label' => 'Turno'],
                ['label' => 'Entrada'],
                ['label' => 'Saída'],
                ['label' => 'Trabalhado', 'align' => 'right'],
                ['label' => 'Atraso', 'align' => 'right'],
                ['label' => 'Estado'],
            ],
            rows: $rows,
            isSelectedScope: count($ids) > 0,
            filtersSummary: [
                'Estado' => $request->input('status') ? ($statusLabels[$request->input('status')] ?? $request->input('status')) : 'Todos',
                'De' => (string) ($request->input('date_from') ?? ''),
                'Até' => (string) ($request->input('date_to') ?? ''),
            ],
            totals: [
                ['label' => 'Registos', 'value' => (string) count($rows)],
                ['label' => 'Atraso Acumulado', 'value' => "{$totalLate} min"],
            ],
        );
    }
}
