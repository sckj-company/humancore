<?php

namespace App\Http\Controllers\Api\V1\Leave;

use App\Http\Controllers\Api\V1\BaseController;
use App\Http\Requests\V1\Leave\StoreLeaveRequest;
use App\Http\Resources\V1\LeaveRequestResource;
use App\Models\Employee;
use App\Models\LeaveRequest;
use App\Models\LeaveType;
use App\Models\Setting;
use App\Models\User;
use App\Notifications\LeaveRequestNotification;
use App\Services\CloudinaryService;
use App\Services\Report\ModuleReportPdfService;
use App\Support\PdfDocument;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

class LeaveController extends BaseController
{
    public function types(): JsonResponse
    {
        $this->authorize('viewAny', LeaveType::class);

        return $this->success(LeaveType::query()->where('is_active', true)->get());
    }

    public function storeType(Request $request): JsonResponse
    {
        $this->authorize('create', LeaveType::class);

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:150'],
            'code' => ['required', 'string', 'max:50', Rule::unique('leave_types', 'code')->where('tenant_id', tenant_id())],
            'category' => ['required', Rule::in(['vacation', 'sick', 'personal', 'family', 'maternity', 'paternity', 'unpaid', 'other'])],
            'days_per_year' => ['nullable', 'integer', 'min:0', 'max:365'],
            'is_paid' => ['required', 'boolean'],
            'requires_document' => ['sometimes', 'boolean'],
        ]);

        $type = LeaveType::create([
            ...$validated,
            'tenant_id' => tenant_id(),
            'requires_approval' => true,
            'is_active' => true,
        ]);

        return $this->success($type, 'Tipo de ausência criado com sucesso.', 201);
    }

    public function policies(): JsonResponse
    {
        $annual = (int) ($this->setting('leave.vacation_days_per_year') ?? 22);
        if ($annual <= 0) {
            $annual = 22;
        }

        return $this->success([
            'vacation_days_per_year' => $annual,
            'require_vacation_exhausted_before_day_off' => filter_var(
                $this->setting('leave.require_vacation_exhausted_before_day_off') ?? false,
                FILTER_VALIDATE_BOOLEAN
            ),
            'allow_workday_swap' => filter_var(
                $this->setting('leave.allow_workday_swap') ?? false,
                FILTER_VALIDATE_BOOLEAN
            ),
        ]);
    }

    public function balance(Request $request): JsonResponse
    {
        $employeeId = $request->filled('employee_id')
            ? $request->integer('employee_id')
            : auth()->user()->employee?->id;

        $employee = $employeeId ? Employee::find($employeeId) : null;
        if (! $employee) {
            return $this->error('Funcionário não encontrado.', 422);
        }

        $year = $request->integer('year', now()->year);

        return $this->success($this->annualVacationSummary($employee, $year));
    }

    /**
     * @return array<string, mixed>
     */
    protected function annualVacationSummary(Employee $employee, int $year): array
    {
        $annual = (int) ($this->setting('leave.vacation_days_per_year') ?? 22);
        if ($annual <= 0) {
            $annual = 22;
        }

        $vacationRequests = LeaveRequest::where('employee_id', $employee->id)
            ->where('status', 'approved')
            ->where(function ($q): void {
                $q->where('occurrence_type', 'vacation')
                    ->orWhereHas('leaveType', fn ($lt) => $lt->where('code', 'vacation'));
            })
            ->whereDate('start_date', '<=', "{$year}-12-31")
            ->whereDate('end_date', '>=', "{$year}-01-01")
            ->get(['start_date', 'end_date', 'total_days', 'is_hourly']);

        $yearStart = Carbon::create($year, 1, 1)->startOfDay();
        $yearEnd = Carbon::create($year, 12, 31)->startOfDay();
        $daysUsed = $vacationRequests->sum(function (LeaveRequest $leave) use ($yearStart, $yearEnd): float {
            if ($leave->is_hourly && (float) $leave->total_days > 0) {
                return (float) $leave->total_days;
            }
            $start = $leave->start_date->greaterThan($yearStart) ? $leave->start_date : $yearStart;
            $end = $leave->end_date->lessThan($yearEnd) ? $leave->end_date : $yearEnd;

            return (float) ($start->diffInDays($end) + 1);
        });

        $pending = LeaveRequest::where('employee_id', $employee->id)
            ->where('status', 'pending')
            ->where(function ($q): void {
                $q->where('occurrence_type', 'vacation')
                    ->orWhereHas('leaveType', fn ($lt) => $lt->where('code', 'vacation'));
            })
            ->whereDate('start_date', '<=', "{$year}-12-31")
            ->whereDate('end_date', '>=', "{$year}-01-01")
            ->sum('total_days');

        $daysUsedRounded = round((float) $daysUsed, 2);
        $daysRemaining = max(0.0, round($annual - $daysUsedRounded, 2));
        $requireExhausted = filter_var(
            $this->setting('leave.require_vacation_exhausted_before_day_off') ?? false,
            FILTER_VALIDATE_BOOLEAN
        );

        return [
            'employee_id' => $employee->id,
            'employee_name' => $employee->full_name,
            'annual_entitlement' => $annual,
            'days_used' => $daysUsedRounded,
            'days_remaining' => $daysRemaining,
            'days_pending' => round((float) $pending, 2),
            'year' => $year,
            'require_vacation_exhausted_before_day_off' => $requireExhausted,
            'can_request_day_off' => ! $requireExhausted || $daysRemaining <= 0,
        ];
    }

    public function index(Request $request): JsonResponse
    {
        $this->authorize('viewAny', LeaveRequest::class);
        $allowedDepartmentIds = $request->user()?->allowedDepartmentIds();

        $baseQuery = LeaveRequest::query()
            ->when($allowedDepartmentIds !== null, fn ($q) => $q->whereHas('employee', fn ($e) => $e->whereIn('department_id', $allowedDepartmentIds)))
            ->when($request->filled('employee_id'), fn ($q) => $q->where('employee_id', $request->integer('employee_id')))
            ->when($request->string('status')->toString(), fn ($q, $s) => $q->where('status', $s))
            ->when($request->filled('occurrence_type'), function ($q) use ($request) {
                $types = array_filter(array_map('trim', explode(',', (string) $request->input('occurrence_type'))));
                if (count($types) === 1) {
                    $q->where('occurrence_type', $types[0]);
                } elseif (count($types) > 1) {
                    $q->whereIn('occurrence_type', $types);
                }
            })
            ->when($request->has('is_justified') && $request->input('is_justified') !== '', fn ($q) => $q->where('is_justified', $request->boolean('is_justified')))
            ->when($request->has('deduct_from_salary') && $request->input('deduct_from_salary') !== '', fn ($q) => $q->where('deduct_from_salary', $request->boolean('deduct_from_salary')))
            ->when($request->filled('date_from'), fn ($q) => $q->whereDate('end_date', '>=', $request->string('date_from')->toString()))
            ->when($request->filled('date_to'), fn ($q) => $q->whereDate('start_date', '<=', $request->string('date_to')->toString()))
            ->when($request->filled('search'), function ($q) use ($request) {
                $term = $request->string('search')->toString();
                $q->where(function ($sq) use ($term) {
                    $sq->where('reason', 'like', "%{$term}%")
                        ->orWhereHas('employee', function ($eq) use ($term) {
                            $eq->where('first_name', 'like', "%{$term}%")
                                ->orWhere('last_name', 'like', "%{$term}%")
                                ->orWhere('employee_code', 'like', "%{$term}%");
                        });
                });
            });

        $summaryRow = (clone $baseQuery)
            ->selectRaw("
                COUNT(*) as total_records,
                COUNT(DISTINCT employee_id) as unique_employees,
                COALESCE(SUM(total_days), 0) as total_days,
                SUM(CASE WHEN status = 'approved' THEN 1 ELSE 0 END) as approved_count,
                SUM(CASE WHEN status = 'pending' THEN 1 ELSE 0 END) as pending_count,
                SUM(CASE WHEN status = 'rejected' THEN 1 ELSE 0 END) as rejected_count,
                SUM(CASE WHEN deduct_from_salary = 1 THEN 1 ELSE 0 END) as deduct_count,
                SUM(CASE WHEN deduct_from_salary = 0 OR deduct_from_salary IS NULL THEN 1 ELSE 0 END) as no_deduct_count
            ")
            ->first();

        $summary = [
            'total_records' => (int) ($summaryRow->total_records ?? 0),
            'unique_employees' => (int) ($summaryRow->unique_employees ?? 0),
            'total_days' => round((float) ($summaryRow->total_days ?? 0), 2),
            'approved_count' => (int) ($summaryRow->approved_count ?? 0),
            'pending_count' => (int) ($summaryRow->pending_count ?? 0),
            'rejected_count' => (int) ($summaryRow->rejected_count ?? 0),
            'deduct_count' => (int) ($summaryRow->deduct_count ?? 0),
            'no_deduct_count' => (int) ($summaryRow->no_deduct_count ?? 0),
        ];

        $requests = (clone $baseQuery)
            ->with(['employee', 'leaveType', 'approvedBy'])
            ->orderByDesc('created_at')
            ->paginate($request->integer('per_page', 20));

        return $this->paginated(LeaveRequestResource::collection($requests), extra: ['summary' => $summary]);
    }

    public function destroy(LeaveRequest $leave): JsonResponse
    {
        $this->authorize('delete', $leave);

        $wasApproved = $leave->status === 'approved';
        $tenantId = (int) $leave->tenant_id;
        $employeeId = (int) $leave->employee_id;
        $startDate = $leave->start_date?->toDateString();
        $endDate = $leave->end_date?->toDateString();

        $leave->delete();

        if ($wasApproved && $startDate && $endDate) {
            \App\Services\Import\Attendance\ExcelSheetHelper::markAffectedPayrollOutdated(
                tenantId: $tenantId,
                employeeIds: [$employeeId],
                minDate: $startDate,
                maxDate: $endDate,
                reason: 'Registo de folga/férias eliminado após o cálculo da folha.'
            );
        }

        return $this->success(null, 'Registo eliminado com sucesso.');
    }

    public function bulkDestroy(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'ids' => ['required', 'array', 'min:1'],
            'ids.*' => ['integer'],
        ]);

        $allowedDepartmentIds = $request->user()?->allowedDepartmentIds();

        $leaves = LeaveRequest::query()
            ->whereIn('id', $validated['ids'])
            ->when($allowedDepartmentIds !== null, fn ($q) => $q->whereHas('employee', fn ($e) => $e->whereIn('department_id', $allowedDepartmentIds)))
            ->get();

        foreach ($leaves as $leave) {
            $this->authorize('delete', $leave);
        }

        $approvedEmployeeIds = [];
        $minDate = null;
        $maxDate = null;
        $tenantId = null;
        $deleted = 0;

        foreach ($leaves as $leave) {
            if ($leave->status === 'approved') {
                $tenantId ??= (int) $leave->tenant_id;
                $approvedEmployeeIds[] = (int) $leave->employee_id;
                $s = $leave->start_date?->toDateString();
                $e = $leave->end_date?->toDateString();
                if ($s && ($minDate === null || $s < $minDate)) {
                    $minDate = $s;
                }
                if ($e && ($maxDate === null || $e > $maxDate)) {
                    $maxDate = $e;
                }
            }
            $leave->delete();
            $deleted++;
        }

        if ($tenantId !== null && ! empty($approvedEmployeeIds) && $minDate && $maxDate) {
            \App\Services\Import\Attendance\ExcelSheetHelper::markAffectedPayrollOutdated(
                tenantId: $tenantId,
                employeeIds: $approvedEmployeeIds,
                minDate: $minDate,
                maxDate: $maxDate,
                reason: 'Registos de folga/férias eliminados em massa após o cálculo da folha.'
            );
        }

        return $this->success(['deleted_count' => $deleted], "{$deleted} registo(s) eliminado(s) com sucesso.");
    }

    public function myRequests(Request $request): JsonResponse
    {
        $employee = auth()->user()->employee;
        if (! $employee) {
            return $this->error('Utilizador sem funcionário associado.', 422);
        }

        $requests = LeaveRequest::where('employee_id', $employee->id)
            ->with(['leaveType', 'approvedBy'])
            ->orderByDesc('created_at')
            ->paginate($request->integer('per_page', 20));

        return $this->paginated(LeaveRequestResource::collection($requests));
    }

    public function store(StoreLeaveRequest $request, CloudinaryService $cloudinary): JsonResponse
    {
        $this->authorize('create', LeaveRequest::class);

        $validated = $request->validated();
        $employeeId = $request->filled('employee_id')
            ? $request->integer('employee_id')
            : auth()->user()->employee?->id;

        $employee = Employee::find($employeeId);

        if (! $employee) {
            return $this->error('Funcionário não encontrado.', 422);
        }
        if (! $employee->isApproved()) {
            return $this->error('Funcionário aguarda aprovação e verificação dos documentos.', 422);
        }

        $occurrenceType = $validated['occurrence_type'] ?? 'absence';
        $leaveType = LeaveType::find($validated['leave_type_id']);
        $isDayOffRequest = $occurrenceType === 'day_off' || $leaveType?->code === 'day_off';

        if ($isDayOffRequest) {
            $requestYear = Carbon::parse($validated['start_date'])->year;
            $vacSummary = $this->annualVacationSummary($employee, $requestYear);
            if ($vacSummary['require_vacation_exhausted_before_day_off'] && $vacSummary['days_remaining'] > 0) {
                return $this->error(
                    "Esta empresa exige que o funcionário termine os seus {$vacSummary['annual_entitlement']} dias de férias anuais antes de solicitar folga. Em {$requestYear}, ainda faltam {$vacSummary['days_remaining']} dia(s) de férias.",
                    422
                );
            }
        }

        $duration = $this->computeDuration($validated, $employee);

        $isApprover = auth()->user()?->can('approve_leave');
        $status = $request->input('status', $isApprover ? 'approved' : 'pending');
        $documentFolder = 'humancore/tenants/'.$employee->tenant_id.'/leave-documents';
        $localFolder = 'tenants/'.$employee->tenant_id.'/leave-documents';
        $justificationFile = $request->file('justification_document');
        $signedFile = $request->file('signed_document');
        $justificationUrl = $justificationFile ? $this->storeLeaveFile($justificationFile, $cloudinary, $documentFolder, $localFolder) : null;
        $signedUrl = $signedFile ? $this->storeLeaveFile($signedFile, $cloudinary, $documentFolder, $localFolder) : null;

        $leave = LeaveRequest::create([
            'employee_id' => $employee->id,
            'tenant_id' => tenant_id() ?: $employee->tenant_id,
            'leave_type_id' => $validated['leave_type_id'],
            'occurrence_type' => $validated['occurrence_type'] ?? 'absence',
            'notice_type' => $validated['notice_type'] ?? null,
            'is_justified' => $validated['is_justified'] ?? null,
            'deduct_from_salary' => $validated['deduct_from_salary'] ?? false,
            ...$duration,
            'reason' => $validated['reason'] ?? null,
            'status' => $status,
            'approved_by' => $status === 'approved' ? auth()->id() : null,
            'approved_at' => $status === 'approved' ? now() : null,
            'justification_document_path' => $justificationUrl,
            'signed_document_path' => $signedUrl,
        ]);

        if ($status === 'pending') {
            $this->notifyApprovers(
                $employee->first_name.' '.$employee->last_name,
                $duration['total_days'],
                Carbon::parse($duration['start_date'])->format('d/m/Y'),
                Carbon::parse($duration['end_date'])->format('d/m/Y'),
            );
        }

        return $this->success(new LeaveRequestResource($leave->load(['employee', 'leaveType'])), 'Registo de ausência/férias criado com sucesso.', 201);
    }

    public function update(StoreLeaveRequest $request, LeaveRequest $leave): JsonResponse
    {
        $this->authorize('update', $leave);

        $validated = $request->validated();
        $duration = $this->computeDuration($validated, $leave->employee);

        $leave->update([
            'leave_type_id' => $validated['leave_type_id'],
            'occurrence_type' => $validated['occurrence_type'] ?? $leave->occurrence_type,
            'notice_type' => $validated['notice_type'] ?? $leave->notice_type,
            'is_justified' => $validated['is_justified'] ?? $leave->is_justified,
            'deduct_from_salary' => $validated['deduct_from_salary'] ?? $leave->deduct_from_salary,
            ...$duration,
            'reason' => array_key_exists('reason', $validated) ? $validated['reason'] : $leave->reason,
        ]);

        return $this->success(
            new LeaveRequestResource($leave->fresh()->load(['employee', 'leaveType', 'approvedBy'])),
            'Registo de ausência/férias atualizado com sucesso.'
        );
    }

    public function downloadDocument(LeaveRequest $leave, string $kind, CloudinaryService $cloudinary): Response|StreamedResponse|RedirectResponse|JsonResponse
    {
        $this->authorize('view', $leave);

        $path = match ($kind) {
            'justification' => $leave->justification_document_path ?? $leave->document_path,
            'signed' => $leave->signed_document_path,
            default => null,
        };

        if (! $path) {
            return $this->error('Documento não encontrado.', 404);
        }

        if ($cloudinary->isCloudinaryUrl($path)) {
            try {
                $remote = Http::timeout(20)->get($path);
                if ($remote->successful()) {
                    $ext = pathinfo((string) parse_url($path, PHP_URL_PATH), PATHINFO_EXTENSION) ?: 'pdf';
                    $contentType = $remote->header('Content-Type') ?: 'application/octet-stream';
                    $filename = "ausencia-{$leave->id}-{$kind}.{$ext}";

                    return response($remote->body(), 200, [
                        'Content-Type' => $contentType,
                        'Content-Disposition' => 'attachment; filename="'.$filename.'"',
                    ]);
                }
            } catch (\Throwable) {
                // Fall back to redirect if direct fetch fails
            }

            return redirect()->away($path);
        }

        if (! Storage::disk('local')->exists($path)) {
            return $this->error('Documento não encontrado.', 404);
        }

        return Storage::disk('local')->download($path);
    }

    public function uploadDocument(Request $request, LeaveRequest $leave, string $kind, CloudinaryService $cloudinary): JsonResponse
    {
        $this->authorize('view', $leave);

        $attribute = $kind === 'justification' ? 'justification_document_path' : 'signed_document_path';
        $oldPath = $leave->{$attribute};
        $cloudFolder = 'humancore/tenants/'.$leave->tenant_id.'/leave-documents';
        $localFolder = 'tenants/'.$leave->tenant_id.'/leave-documents';

        if ($request->filled('document_base64')) {
            $validated = $request->validate([
                'document_base64' => ['required', 'string'],
                'document_name' => ['nullable', 'string', 'max:255'],
                'document_mime' => ['nullable', 'string', 'max:100'],
            ]);

            $payload = (string) $validated['document_base64'];
            if (str_contains($payload, ',')) {
                [, $payload] = explode(',', $payload, 2);
            }
            $binary = base64_decode($payload, true);
            if ($binary === false || strlen($binary) === 0 || strlen($binary) > 10 * 1024 * 1024) {
                return $this->error('Ficheiro codificado inválido ou superior a 10 MB.', 422);
            }

            $ext = match (strtolower((string) ($validated['document_mime'] ?? ''))) {
                'application/pdf' => 'pdf',
                'image/jpeg', 'image/jpg' => 'jpg',
                'image/png' => 'png',
                'image/webp' => 'webp',
                default => strtolower(pathinfo((string) ($validated['document_name'] ?? 'documento.pdf'), PATHINFO_EXTENSION) ?: 'pdf'),
            };
            if (! in_array($ext, ['pdf', 'jpg', 'jpeg', 'png', 'webp'], true)) {
                return $this->error('Formato não suportado. Envie PDF, JPG, PNG ou WEBP.', 422);
            }

            $relativePath = $localFolder.'/'.uniqid($kind.'_', true).'.'.$ext;
            Storage::disk('local')->put($relativePath, $binary);
            $tempFilePath = Storage::disk('local')->path($relativePath);
            try {
                $newPath = $cloudinary->upload($tempFilePath, $cloudFolder, 'auto')['url'];
                Storage::disk('local')->delete($relativePath);
            } catch (\Throwable) {
                $newPath = $relativePath;
            }
        } else {
            $validated = $request->validate([
                'document' => ['required', 'file', 'mimes:pdf,jpg,jpeg,png,webp', 'max:10240'],
            ]);
            $newPath = $this->storeLeaveFile($validated['document'], $cloudinary, $cloudFolder, $localFolder);
        }

        $leave->update([$attribute => $newPath]);

        if ($oldPath) {
            if ($cloudinary->isCloudinaryUrl($oldPath)) {
                $cloudinary->delete($oldPath);
            } else {
                Storage::disk('local')->delete($oldPath);
            }
        }

        return $this->success(new LeaveRequestResource($leave->fresh()->load(['employee', 'leaveType'])), 'Documento carregado com sucesso.');
    }

    public function receiptPdf(Request $request, LeaveRequest $leave): SymfonyResponse
    {
        $this->authorize('view', $leave);

        $leave->loadMissing([
            'tenant',
            'employee.department',
            'employee.position',
            'leaveType',
            'approvedBy:id,name',
        ]);

        $pdf = PdfDocument::make(
            view: 'pdf.leave-receipt',
            data: [
                'leave' => $leave,
                'operatorName' => $request->user()?->name ?? 'Sistema',
            ],
            paper: 'a4',
            orientation: 'portrait',
            lang: $request->query('lang'),
        );

        $code = $leave->employee?->employee_code ?? $leave->employee_id;
        $filename = str_replace(['/', '\\', ' '], '-', "comprovativo-ausencia-{$code}-{$leave->id}.pdf");

        return $pdf->download($filename);
    }

    public function receiptPreviewPdf(Request $request): SymfonyResponse
    {
        $this->authorize('create', LeaveRequest::class);

        $validated = $request->validate([
            'employee_id' => ['nullable', 'integer', Rule::exists('employees', 'id')->where('tenant_id', tenant_id())],
            'leave_type_id' => ['nullable', 'integer', Rule::exists('leave_types', 'id')->where('tenant_id', tenant_id())],
            'occurrence_type' => ['nullable', 'in:absence,day_off,vacation,medical,family,maternity,paternity,bereavement,unpaid,personal,training,public_duty,other'],
            'notice_type' => ['nullable', 'in:anticipated,unanticipated'],
            'is_justified' => ['nullable', 'boolean'],
            'deduct_from_salary' => ['nullable', 'boolean'],
            'start_date' => ['required', 'date'],
            'end_date' => ['required', 'date', 'after_or_equal:start_date'],
            'reason' => ['nullable', 'string', 'max:1000'],
            'status' => ['nullable', 'in:pending,approved,rejected'],
            'lang' => ['nullable', 'string', 'max:20'],
        ]);

        $employeeId = $validated['employee_id'] ?? auth()->user()?->employee?->id;
        $employee = $employeeId
            ? Employee::with(['tenant', 'department', 'position'])->find($employeeId)
            : null;
        $leaveType = ! empty($validated['leave_type_id'])
            ? LeaveType::query()->find($validated['leave_type_id'])
            : null;

        $duration = $this->computeDuration($validated, $employee);

        $preview = new LeaveRequest([
            'tenant_id' => tenant_id() ?: $employee?->tenant_id,
            'employee_id' => $employee?->id,
            'leave_type_id' => $leaveType?->id,
            'occurrence_type' => $validated['occurrence_type'] ?? 'absence',
            'notice_type' => $validated['notice_type'] ?? 'anticipated',
            'is_justified' => (bool) ($validated['is_justified'] ?? false),
            'deduct_from_salary' => (bool) ($validated['deduct_from_salary'] ?? false),
            ...$duration,
            'reason' => $validated['reason'] ?? null,
            'status' => $validated['status'] ?? 'pending',
        ]);
        $preview->setRelation('employee', $employee);
        $preview->setRelation('leaveType', $leaveType);
        $preview->setRelation('tenant', $employee?->tenant ?? tenant());

        $pdf = PdfDocument::make(
            view: 'pdf.leave-receipt',
            data: [
                'leave' => $preview,
                'employee' => $employee,
                'leaveType' => $leaveType,
                'tenant' => $employee?->tenant ?? tenant(),
                'operatorName' => $request->user()?->name ?? 'Sistema',
            ],
            paper: 'a4',
            orientation: 'portrait',
            lang: $validated['lang'] ?? $request->query('lang'),
        );

        $code = $employee?->employee_code ?? $employee?->id ?? 'rascunho';
        $filename = str_replace(['/', '\\', ' '], '-', "comprovativo-ausencia-{$code}.pdf");

        return $pdf->download($filename);
    }

    private function storeLeaveFile(UploadedFile $file, CloudinaryService $cloudinary, string $cloudFolder, string $localFolder): string
    {
        try {
            return $cloudinary->upload($file, $cloudFolder, 'auto')['url'];
        } catch (\Throwable) {
            return $file->store($localFolder, 'local');
        }
    }

    public function approve(LeaveRequest $leave): JsonResponse
    {
        $this->authorize('approve', $leave);

        $leave->update([
            'status' => 'approved',
            'approved_by' => auth()->id(),
            'approved_at' => now(),
        ]);

        $leave->employee?->user?->notify(new LeaveRequestNotification(
            title: 'Pedido de férias aprovado',
            message: 'O seu pedido de '.$leave->total_days.' dias foi aprovado.',
            icon: 'check-circle',
            actionUrl: '/leave',
        ));

        return $this->success(new LeaveRequestResource($leave->load('leaveType')), 'Pedido aprovado.');
    }

    public function reject(Request $request, LeaveRequest $leave): JsonResponse
    {
        $this->authorize('reject', $leave);

        $validated = $request->validate(['reason' => ['nullable', 'string', 'max:1000']]);

        $leave->update([
            'status' => 'rejected',
            'rejected_reason' => $validated['reason'] ?? null,
        ]);

        $leave->employee?->user?->notify(new LeaveRequestNotification(
            title: 'Pedido de férias rejeitado',
            message: $validated['reason'] ? 'Motivo: '.$validated['reason'] : 'O seu pedido de férias foi rejeitado.',
            icon: 'x-circle',
            actionUrl: '/leave',
        ));

        return $this->success(new LeaveRequestResource($leave->load('leaveType')), 'Pedido rejeitado.');
    }

    public function cancel(LeaveRequest $leave): JsonResponse
    {
        if ($leave->employee_id !== (auth()->user()->employee_id ?? null)) {
            $this->authorize('cancel', $leave);
        }

        $leave->update(['status' => 'cancelled']);

        return $this->success(new LeaveRequestResource($leave->load('leaveType')), 'Pedido cancelado.');
    }

    protected function setting(string $key): mixed
    {
        [$group, $k] = explode('.', $key, 2);

        return Setting::where('tenant_id', tenant_id())
            ->where('group', $group)
            ->where('key', $k)
            ->value('value');
    }

    protected function computeDuration(array $validated, ?Employee $employee): array
    {
        $start = Carbon::parse($validated['start_date']);
        $isHourly = filter_var($validated['is_hourly'] ?? false, FILTER_VALIDATE_BOOLEAN);

        if ($isHourly) {
            $startTime = $validated['start_time'] ?? null;
            $endTime = $validated['end_time'] ?? null;
            $totalHours = isset($validated['total_hours']) && $validated['total_hours'] !== ''
                ? (float) $validated['total_hours']
                : null;

            if ($totalHours === null && $startTime && $endTime) {
                $t1 = Carbon::createFromFormat('H:i', $startTime);
                $t2 = Carbon::createFromFormat('H:i', $endTime);
                $diffMinutes = max(1, $t1->diffInMinutes($t2, false));
                $totalHours = round($diffMinutes / 60, 2);
            }
            $totalHours = $totalHours ?? 4.0;

            $dailyWorkHours = (float) ($employee?->schedules()
                ->where('is_active', true)
                ->with('shift')
                ->first()?->shift?->work_hours ?? 8.0);
            $dailyWorkHours = max(1.0, $dailyWorkHours);

            $totalDays = round(min(1.0, max(0.01, $totalHours / $dailyWorkHours)), 2);

            return [
                'start_date' => $start->format('Y-m-d'),
                'end_date' => $start->format('Y-m-d'),
                'is_hourly' => true,
                'start_time' => $startTime,
                'end_time' => $endTime,
                'total_hours' => $totalHours,
                'total_days' => $totalDays,
            ];
        }

        $end = Carbon::parse($validated['end_date']);

        return [
            'start_date' => $start->format('Y-m-d'),
            'end_date' => $end->format('Y-m-d'),
            'is_hourly' => false,
            'start_time' => null,
            'end_time' => null,
            'total_hours' => null,
            'total_days' => (float) ($start->diffInDays($end) + 1),
        ];
    }

    protected function notifyApprovers(string $employeeName, int|float $days, string $start, string $end): void
    {
        $approvers = User::permission('approve_leave')
            ->where('tenant_id', tenant_id())
            ->where('is_active', true)
            ->get();

        foreach ($approvers as $approver) {
            $approver->notify(new LeaveRequestNotification(
                title: 'Novo pedido de férias',
                message: $employeeName.' solicitou '.$days.' dias ('.$start.' a '.$end.').',
                icon: 'calendar',
                actionUrl: '/leave',
            ));
        }
    }

    public function reportPdf(Request $request, ModuleReportPdfService $pdfService): SymfonyResponse
    {
        $this->authorize('viewAny', LeaveRequest::class);
        $allowedDepartmentIds = $request->user()?->allowedDepartmentIds();
        $ids = array_values(array_filter((array) $request->input('ids', []), fn ($v) => is_numeric($v)));

        $items = LeaveRequest::query()
            ->with(['employee:id,first_name,last_name,employee_code,department_id', 'leaveType:id,name,code'])
            ->when($allowedDepartmentIds !== null, fn ($q) => $q->whereHas('employee', fn ($e) => $e->whereIn('department_id', $allowedDepartmentIds)))
            ->when(count($ids) > 0, fn ($q) => $q->whereIn('id', $ids))
            ->when($request->filled('employee_id'), fn ($q) => $q->where('employee_id', $request->integer('employee_id')))
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->input('status')))
            ->when($request->filled('occurrence_type'), function ($q) use ($request) {
                $types = array_filter(array_map('trim', explode(',', (string) $request->input('occurrence_type'))));
                if (count($types) === 1) {
                    $q->where('occurrence_type', $types[0]);
                } elseif (count($types) > 1) {
                    $q->whereIn('occurrence_type', $types);
                }
            })
            ->when($request->has('is_justified') && $request->input('is_justified') !== '' && $request->input('is_justified') !== null, fn ($q) => $q->where('is_justified', $request->boolean('is_justified')))
            ->when($request->filled('date_from'), fn ($q) => $q->whereDate('end_date', '>=', (string) $request->input('date_from')))
            ->when($request->filled('date_to'), fn ($q) => $q->whereDate('start_date', '<=', (string) $request->input('date_to')))
            ->when($request->filled('search'), function ($q) use ($request) {
                $term = (string) $request->input('search');
                $q->where(function ($sq) use ($term) {
                    $sq->where('reason', 'like', "%{$term}%")
                        ->orWhereHas('employee', function ($eq) use ($term) {
                            $eq->where('first_name', 'like', "%{$term}%")
                                ->orWhere('last_name', 'like', "%{$term}%")
                                ->orWhere('employee_code', 'like', "%{$term}%");
                        });
                });
            })
            ->orderByDesc('start_date')
            ->get();

        $occLabel = match ($request->input('occurrence_type')) {
            'day_off' => 'Folgas',
            'vacation' => 'Férias',
            'absence' => 'Faltas / Ausências',
            default => 'Ausências / Férias / Folgas',
        };

        $rows = $items->map(function (LeaveRequest $l) {
            $dur = $l->is_hourly
                ? ($l->total_hours ? rtrim(rtrim(number_format((float) $l->total_hours, 2, ',', '.'), '0'), ',').'h' : '').' ('.rtrim(rtrim(number_format((float) $l->total_days, 2, ',', '.'), '0'), ',').' d)'
                : rtrim(rtrim(number_format((float) $l->total_days, 2, ',', '.'), '0'), ',').' d';
            $period = $l->start_date?->format('d/m/Y').($l->is_hourly && $l->start_time && $l->end_time
                ? " ({$l->start_time}–{$l->end_time})"
                : ($l->end_date && $l->end_date->ne($l->start_date) ? ' – '.$l->end_date->format('d/m/Y') : ''));

            return [
                $l->employee?->employee_code ?? '—',
                $l->employee?->full_name ?? "#{$l->employee_id}",
                $l->leaveType?->name ?? '—',
                $period,
                $dur,
                $l->is_justified ? 'Sim' : 'Não',
                match ($l->status) {
                    'approved' => 'Aprovado',
                    'rejected' => 'Rejeitado',
                    'cancelled' => 'Cancelado',
                    default => 'Pendente',
                },
            ];
        })->values()->all();

        $totalDays = (float) $items->sum('total_days');

        return $pdfService->download(
            request: $request,
            title: "Relatório de {$occLabel}",
            subtitle: 'Registo detalhado de ocorrências, períodos e aprovações',
            filename: 'relatorio-ausencias-'.now()->format('Ymd-His').'.pdf',
            columns: [
                ['label' => 'Código'],
                ['label' => 'Funcionário'],
                ['label' => 'Tipo'],
                ['label' => 'Período / Horário'],
                ['label' => 'Duração', 'align' => 'right'],
                ['label' => 'Justificada'],
                ['label' => 'Estado'],
            ],
            rows: $rows,
            isSelectedScope: count($ids) > 0,
            filtersSummary: [
                'Categoria' => $occLabel,
                'Estado' => (string) ($request->input('status') ?? ''),
            ],
            totals: [
                ['label' => 'Registos', 'value' => (string) count($rows)],
                ['label' => 'Total de Dias', 'value' => rtrim(rtrim(number_format($totalDays, 2, ',', '.'), '0'), ',')],
            ],
        );
    }
}
