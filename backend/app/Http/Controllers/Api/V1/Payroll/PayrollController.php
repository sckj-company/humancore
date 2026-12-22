<?php

namespace App\Http\Controllers\Api\V1\Payroll;

use App\Http\Controllers\Api\V1\BaseController;
use App\Http\Requests\V1\Payroll\StorePeriodRequest;
use App\Http\Resources\V1\PayrollPeriodResource;
use App\Http\Resources\V1\PayrollRecordResource;
use App\Models\Deduction;
use App\Models\DeductionInstallment;
use App\Models\Employee;
use App\Models\PayrollPeriod;
use App\Models\PayrollPeriodEvent;
use App\Models\PayrollRecord;
use App\Models\PayrollRecordItem;
use App\Models\Setting;
use App\Services\CloudinaryService;
use App\Services\DocumentStorageService;
use App\Services\Employee\EmployeeDuplicateChecker;
use App\Services\Payroll\PayrollEngineService;
use App\Services\Payroll\PayrollInssComparisonService;
use App\Services\Payroll\PayrollValidationService;
use App\Support\EmployeeNameSorter;
use App\Support\PdfDocument;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

class PayrollController extends BaseController
{
    public function index(Request $request): JsonResponse
    {
        $this->authorize('viewAny', PayrollPeriod::class);

        $periods = PayrollPeriod::query()
            ->with(['branch:id,name,code,is_headquarter', 'report.documents'])
            ->when($request->filled('branch_id'), fn ($q) => $q->where('branch_id', $request->integer('branch_id')))
            ->withCount('records')
            ->withSum('records', 'gross_salary')
            ->withSum('records', 'net_salary')
            ->withSum('records', 'employer_inss')
            ->withSum('records', 'total_taxes')
            ->when($request->filled('search'), fn ($q) => $q->where('name', 'like', '%'.trim((string) $request->input('search')).'%'))
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->string('status')))
            ->when($request->filled('period_type'), fn ($q) => $q->where('period_type', $request->string('period_type')))
            ->when($request->filled('year'), function ($q) use ($request): void {
                $year = $request->integer('year');
                if ($year >= 2000 && $year <= 2100) {
                    $q->whereDate('period_start', '>=', "{$year}-01-01")
                        ->whereDate('period_start', '<=', "{$year}-12-31");
                }
            })
            ->when($request->filled('month'), function ($q) use ($request): void {
                $month = trim((string) $request->input('month'));
                if (preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $month)) {
                    $start = Carbon::createFromFormat('Y-m', $month)->startOfMonth()->toDateString();
                    $end = Carbon::createFromFormat('Y-m', $month)->endOfMonth()->toDateString();
                    $q->whereDate('period_start', '<=', $end)->whereDate('period_end', '>=', $start);
                }
            })
            ->when($request->filled('date_from'), fn ($q) => $q->whereDate('period_end', '>=', $request->date('date_from')))
            ->when($request->filled('date_to'), fn ($q) => $q->whereDate('period_start', '<=', $request->date('date_to')))
            ->orderByDesc('period_start')
            ->paginate($request->integer('per_page', 15));

        $periodIds = $periods->getCollection()->pluck('id')->all();
        $inssEmployeeByPeriod = [];
        if ($periodIds !== []) {
            $inssEmployeeByPeriod = DB::table('payroll_record_items')
                ->join('payroll_records', 'payroll_records.id', '=', 'payroll_record_items.payroll_record_id')
                ->whereIn('payroll_records.payroll_period_id', $periodIds)
                ->where('payroll_record_items.code', 'inss')
                ->groupBy('payroll_records.payroll_period_id')
                ->selectRaw('payroll_records.payroll_period_id as period_id, SUM(ABS(payroll_record_items.amount)) as total_inss_employee')
                ->pluck('total_inss_employee', 'period_id')
                ->all();
        }

        $periods->getCollection()->each(function (PayrollPeriod $period) use ($inssEmployeeByPeriod): void {
            $period->setAttribute('records_sum_inss_employee', (float) ($inssEmployeeByPeriod[$period->id] ?? 0.0));
        });

        $dashboardYear = $request->filled('year') && $request->integer('year') >= 2000 && $request->integer('year') <= 2100
            ? $request->integer('year')
            : (int) now()->year;

        $calculatedStatuses = ['calculated', 'submitted', 'approved', 'paid', 'closed'];
        $yearPeriods = PayrollPeriod::query()
            ->whereDate('period_start', '>=', "{$dashboardYear}-01-01")
            ->whereDate('period_start', '<=', "{$dashboardYear}-12-31")
            ->whereIn('status', $calculatedStatuses)
            ->withCount('records')
            ->withSum('records', 'gross_salary')
            ->withSum('records', 'net_salary')
            ->withSum('records', 'employer_inss')
            ->withSum('records', 'total_taxes')
            ->orderByDesc('period_start')
            ->get();

        $yearPeriodIds = $yearPeriods->pluck('id')->all();
        $yearInssByPeriod = [];
        if ($yearPeriodIds !== []) {
            $yearInssByPeriod = DB::table('payroll_record_items')
                ->join('payroll_records', 'payroll_records.id', '=', 'payroll_record_items.payroll_record_id')
                ->whereIn('payroll_records.payroll_period_id', $yearPeriodIds)
                ->where('payroll_record_items.code', 'inss')
                ->groupBy('payroll_records.payroll_period_id')
                ->selectRaw('payroll_records.payroll_period_id as period_id, SUM(ABS(payroll_record_items.amount)) as total_inss_employee')
                ->pluck('total_inss_employee', 'period_id')
                ->all();
        }

        $annualGross = 0.0;
        $annualNet = 0.0;
        $annualInssEmp = 0.0;
        $annualInssEmpr = 0.0;
        $annualIrt = 0.0;
        foreach ($yearPeriods as $yp) {
            $annualGross += (float) ($yp->records_sum_gross_salary ?? 0);
            $annualNet += (float) ($yp->records_sum_net_salary ?? 0);
            $annualInssEmp += (float) ($yearInssByPeriod[$yp->id] ?? 0);
            $annualInssEmpr += (float) ($yp->records_sum_employer_inss ?? 0);
            $annualIrt += (float) ($yp->records_sum_total_taxes ?? 0);
        }

        $latestPeriod = $yearPeriods->first() ?? PayrollPeriod::query()
            ->whereIn('status', $calculatedStatuses)
            ->withCount('records')
            ->withSum('records', 'gross_salary')
            ->withSum('records', 'net_salary')
            ->withSum('records', 'employer_inss')
            ->withSum('records', 'total_taxes')
            ->orderByDesc('period_start')
            ->first();

        $latestSummary = null;
        if ($latestPeriod) {
            $latestInssEmp = isset($yearInssByPeriod[$latestPeriod->id])
                ? (float) $yearInssByPeriod[$latestPeriod->id]
                : (float) DB::table('payroll_record_items')
                    ->join('payroll_records', 'payroll_records.id', '=', 'payroll_record_items.payroll_record_id')
                    ->where('payroll_records.payroll_period_id', $latestPeriod->id)
                    ->where('payroll_record_items.code', 'inss')
                    ->sum(DB::raw('ABS(payroll_record_items.amount)'));
            $latestInssEmpr = (float) ($latestPeriod->records_sum_employer_inss ?? 0);

            $latestSummary = [
                'id' => $latestPeriod->id,
                'name' => $latestPeriod->displayName(),
                'status' => $latestPeriod->status,
                'period_start' => $latestPeriod->period_start?->format('Y-m-d'),
                'period_end' => $latestPeriod->period_end?->format('Y-m-d'),
                'employee_count' => (int) ($latestPeriod->records_count ?? 0),
                'total_gross' => round((float) ($latestPeriod->records_sum_gross_salary ?? 0), 2),
                'total_net' => round((float) ($latestPeriod->records_sum_net_salary ?? 0), 2),
                'total_inss_employee' => round($latestInssEmp, 2),
                'total_inss_employer' => round($latestInssEmpr, 2),
                'total_inss' => round($latestInssEmp + $latestInssEmpr, 2),
                'total_irt' => round((float) ($latestPeriod->records_sum_total_taxes ?? 0), 2),
            ];
        }

        return $this->paginated(PayrollPeriodResource::collection($periods), 'Operação realizada com sucesso', [
            'require_payroll_documents' => $this->requiresPayrollDocumentsForTenant(tenant_id()),
            'dashboard' => [
                'year' => $dashboardYear,
                'annual_totals' => [
                    'periods_count' => $yearPeriods->count(),
                    'total_gross' => round($annualGross, 2),
                    'total_net' => round($annualNet, 2),
                    'total_inss_employee' => round($annualInssEmp, 2),
                    'total_inss_employer' => round($annualInssEmpr, 2),
                    'total_inss' => round($annualInssEmp + $annualInssEmpr, 2),
                    'total_irt' => round($annualIrt, 2),
                ],
                'latest_calculated' => $latestSummary,
            ],
        ]);
    }

    public function store(StorePeriodRequest $request, DocumentStorageService $storage): JsonResponse
    {
        $this->authorize('create', PayrollPeriod::class);

        $data = $request->validated();
        $isExternal = (bool) ($data['is_external'] ?? false);
        $requestedStatus = $data['status'] ?? null;
        $snapshotInput = [
            'employees_count' => $data['employees_count'] ?? null,
            'total_gross' => $data['total_gross'] ?? null,
            'total_net' => $data['total_net'] ?? null,
            'total_inss' => $data['total_inss'] ?? null,
            'total_irt' => $data['total_irt'] ?? null,
        ];

        $referenceYear = $data['year'] ?? null;
        unset(
            $data['year'],
            $data['is_external'],
            $data['status'],
            $data['employees_count'],
            $data['total_gross'],
            $data['total_net'],
            $data['total_inss'],
            $data['total_irt'],
            $data['attachment'],
        );

        if ($isExternal) {
            $this->authorize('createHistorical', PayrollPeriod::class);
        }

        if ($this->requiresPayrollDocumentsForTenant(tenant_id()) && ! $request->hasFile('attachment')) {
            return $this->error('É obrigatório anexar o documento da folha salarial para criar este período.', 422);
        }

        if (empty($data['name'])) {
            $data['name'] = $this->resolvePeriodName(
                $data['period_type'],
                $data['period_start'],
                $data['period_end'],
                $referenceYear ? (int) $referenceYear : null,
            );
        }

        if ($isExternal) {
            $targetStatus = in_array($requestedStatus, ['closed', 'paid'], true) ? $requestedStatus : 'paid';
            $now = now();
            $data['status'] = $targetStatus;
            $data['approved_by'] = $request->user()->id;
            $data['approved_at'] = $now;
            $data['closed_at'] = $now;
            $data['totals_snapshot'] = $this->buildExternalTotalsSnapshot($snapshotInput);
        }

        $period = PayrollPeriod::query()->create($data);

        if ($request->hasFile('attachment')) {
            $stored = $storage->storeFromRequest(
                request: $request,
                fileField: 'attachment',
                localDir: "payroll-attachments/tenant-{$period->tenant_id}/period-{$period->id}",
                cloudinaryFolder: "hrms/tenant-{$period->tenant_id}/payroll-attachments",
                prefix: 'payroll_',
                mimes: 'pdf,xls,xlsx,csv,ods,doc,docx,jpg,jpeg,png,webp',
                maxKb: 20480,
            );
            if ($stored) {
                $period->update([
                    'attachment_path' => $stored['path'],
                    'attachment_name' => $stored['name'],
                    'attachment_mime' => $stored['mime'],
                    'attachment_size' => $stored['size'] ?? null,
                    'attachment_uploaded_at' => now(),
                    'attachment_uploaded_by' => $request->user()?->id,
                ]);
                $period->recordEvent('attachment_uploaded', $request->user()?->id, "Anexo da folha salarial enviado na criação: {$stored['name']}");
            }
        }

        if ($isExternal) {
            $period->recordEvent(
                'marked_historical',
                $request->user()->id,
                'Folha histórica/externa registada para envio de relatórios sem processamento.',
                $data['totals_snapshot'],
            );
        }

        $period->load(['report.documents'])->loadCount('records');

        return $this->success(new PayrollPeriodResource($period), 'Período criado com sucesso.', 201);
    }

    public function duplicate(Request $request, PayrollPeriod $period): JsonResponse
    {
        $this->authorize('duplicate', $period);

        $validated = $request->validate([
            'name' => ['nullable', 'string', 'max:255'],
            'period_type' => ['nullable', 'in:monthly,quarterly,custom,biweekly,weekly'],
            'period_start' => ['required', 'date'],
            'period_end' => ['required', 'date', 'after_or_equal:period_start'],
            'payment_date' => ['nullable', 'date'],
            'year' => ['nullable', 'integer', 'min:2000', 'max:2100'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);

        $periodType = (string) ($validated['period_type'] ?? $period->period_type ?? 'monthly');
        $referenceYear = isset($validated['year']) ? (int) $validated['year'] : null;
        $days = Carbon::parse($validated['period_start'])->diffInDays(Carbon::parse($validated['period_end'])) + 1;
        $maxDays = match ($periodType) {
            'weekly' => 7,
            'biweekly' => 16,
            'monthly' => 31,
            'quarterly' => 92,
            'custom' => 366,
            default => 31,
        };
        if ($days > $maxDays) {
            return $this->error(
                "O intervalo selecionado ({$days} dias) excede o máximo permitido de {$maxDays} dias para este tipo de período.",
                422,
            );
        }

        $name = ! empty($validated['name'])
            ? trim((string) $validated['name'])
            : $this->resolvePeriodName($periodType, $validated['period_start'], $validated['period_end'], $referenceYear);

        $newPeriod = DB::transaction(function () use ($request, $period, $validated, $periodType, $name): PayrollPeriod {
            $sourceRecords = $period->records()
                ->orderByRaw('CASE WHEN payroll_records.sort_order IS NULL THEN 1 ELSE 0 END ASC')
                ->orderBy('payroll_records.sort_order', 'asc')
                ->orderBy('payroll_records.id', 'asc')
                ->with('items')
                ->get();

            $hasRecords = $sourceRecords->isNotEmpty();

            $created = PayrollPeriod::query()->create([
                'tenant_id' => $period->tenant_id,
                'name' => $name,
                'period_type' => $periodType,
                'period_start' => $validated['period_start'],
                'period_end' => $validated['period_end'],
                'payment_date' => $validated['payment_date'] ?? null,
                'status' => $hasRecords ? 'completed' : 'open',
                'processed_by' => $hasRecords ? $request->user()->id : null,
                'processed_at' => $hasRecords ? now() : null,
                'notes' => array_key_exists('notes', $validated) ? $validated['notes'] : $period->notes,
            ]);

            foreach ($sourceRecords as $sourceRecord) {
                $clonedRecord = $sourceRecord->replicate([
                    'payroll_period_id',
                    'status',
                    'is_outdated',
                    'outdated_reason',
                    'approved_by',
                    'approved_at',
                    'paid_at',
                ]);
                $clonedRecord->payroll_period_id = $created->id;
                $clonedRecord->status = 'calculated';
                $clonedRecord->is_outdated = false;
                $clonedRecord->outdated_reason = null;
                $clonedRecord->approved_by = null;
                $clonedRecord->approved_at = null;
                $clonedRecord->paid_at = null;
                $clonedRecord->save();

                foreach ($sourceRecord->items as $sourceItem) {
                    $clonedItem = $sourceItem->replicate([
                        'payroll_record_id',
                        'deduction_installment_id',
                    ]);
                    $clonedItem->payroll_record_id = $clonedRecord->id;
                    $clonedItem->deduction_installment_id = null;
                    $clonedItem->save();
                }
            }

            $created->recordEvent(
                'processed',
                $request->user()->id,
                "Folha salarial duplicada a partir de \"{$period->displayName()}\".",
                [
                    'source_period_id' => $period->id,
                    'records_copied' => $sourceRecords->count(),
                ],
            );

            return $created;
        });

        $newPeriod->load([
            'records' => function ($query): void {
                $query->orderByRaw('CASE WHEN payroll_records.sort_order IS NULL THEN 1 ELSE 0 END ASC')
                    ->orderBy('payroll_records.sort_order', 'asc')
                    ->orderBy('payroll_records.id', 'asc')
                    ->with(['employee.department', 'contract', 'items']);
            },
            'events.actor:id,name',
            'branch:id,name,code,is_headquarter',
            'processedBy:id,name',
            'approvedBy:id,name',
            'attachmentUploadedBy:id,name',
            'report.documents.uploadedBy:id,name',
            'report.updatedBy:id,name',
        ])->loadCount('records');

        return $this->success(new PayrollPeriodResource($newPeriod), 'Folha salarial duplicada com sucesso.', 201);
    }

    private function resolvePeriodName(string $periodType, string $periodStart, string $periodEnd, ?int $referenceYear = null): string
    {
        $start = Carbon::parse($periodStart);
        $end = Carbon::parse($periodEnd);

        return match ($periodType) {
            'quarterly' => $this->formatQuarterlyName($start, $end, $referenceYear),
            'custom', 'biweekly', 'weekly' => sprintf(
                '%s – %s%s',
                $start->locale('pt_BR')->translatedFormat('d \d\e F \d\e Y'),
                $end->locale('pt_BR')->translatedFormat('d \d\e F \d\e Y'),
                $referenceYear && $referenceYear !== $start->year ? " ({$referenceYear})" : '',
            ),
            default => $start->locale('pt_BR')->translatedFormat('F/Y'),
        };
    }

    private function formatQuarterlyName(Carbon $start, Carbon $end, ?int $referenceYear = null): string
    {
        $year = $referenceYear ?? $start->year;
        $quarterMap = [1 => 1, 4 => 2, 7 => 3, 10 => 4];

        if ($start->day === 1 && isset($quarterMap[$start->month])) {
            $expectedEnd = $start->copy()->addMonths(2)->endOfMonth();
            if ($end->isSameDay($expectedEnd)) {
                return "{$quarterMap[$start->month]}º Trimestre/{$year}";
            }
        }

        return sprintf(
            '%s – %s/%d',
            ucfirst($start->locale('pt_BR')->translatedFormat('F')),
            ucfirst($end->locale('pt_BR')->translatedFormat('F')),
            $year,
        );
    }

    public function destroy(PayrollPeriod $period): JsonResponse
    {
        if ($period->status === 'closed') {
            return $this->error('Não é possível eliminar uma folha salarial já fechada.', 422);
        }

        $this->authorize('delete', $period);

        DB::transaction(function () use ($period): void {
            $linkedInstallments = DeductionInstallment::query()
                ->where('payroll_period_id', $period->id)
                ->with('deduction')
                ->get();

            foreach ($linkedInstallments as $installment) {
                if ($installment->status === 'paid' && $installment->deduction) {
                    $deduction = $installment->deduction;
                    $deduction->update([
                        'paid_amount' => max(0, round((float) $deduction->paid_amount - (float) $installment->amount, 2)),
                        'status' => 'active',
                    ]);
                }

                $installment->update([
                    'status' => 'pending',
                    'payroll_period_id' => null,
                    'payroll_record_id' => null,
                    'paid_at' => null,
                ]);
            }

            $recordIds = $period->records()->pluck('id');
            if ($recordIds->isNotEmpty()) {
                PayrollRecordItem::query()->whereIn('payroll_record_id', $recordIds)->delete();
                PayrollRecord::query()->whereIn('id', $recordIds)->delete();
            }

            PayrollPeriodEvent::query()->where('payroll_period_id', $period->id)->delete();
            if ($period->report) {
                $period->report->documents()->delete();
                $period->report->delete();
            }

            $period->delete();
        });

        return $this->success(null, 'Período e folha salarial eliminados com sucesso.');
    }

    public function show(Request $request, PayrollPeriod $period): JsonResponse
    {
        $this->authorize('view', $period);

        $allowedDeptIds = $request->user()?->allowedDepartmentIds();

        $period->load([
            'records' => function ($query) use ($allowedDeptIds) {
                if ($allowedDeptIds !== null) {
                    $query->whereHas('employee', fn ($eq) => $eq->whereIn('department_id', $allowedDeptIds));
                }
                $query->orderByRaw('CASE WHEN payroll_records.sort_order IS NULL THEN 1 ELSE 0 END ASC')
                    ->orderBy('payroll_records.sort_order', 'asc')
                    ->orderBy('payroll_records.id', 'asc')
                    ->with(['employee.department', 'contract', 'items']);
            },
            'events.actor:id,name',
            'branch:id,name,code,is_headquarter',
            'processedBy:id,name',
            'approvedBy:id,name',
            'attachmentUploadedBy:id,name',
            'report.documents.uploadedBy:id,name',
            'report.updatedBy:id,name',
        ])
            ->loadCount('records');

        return $this->success(new PayrollPeriodResource($period));
    }

    public function process(Request $request, PayrollPeriod $period, PayrollEngineService $engine): JsonResponse
    {
        $this->authorize('process', $period);

        if ($period->isClosed()) {
            return $this->error('Não é possível processar um período fechado.', 422);
        }

        $data = $request->validate([
            'branch_id' => ['nullable', 'integer', \Illuminate\Validation\Rule::exists('branches', 'id')->where('tenant_id', $period->tenant_id)],
            'employee_ids' => ['sometimes', 'array'],
            'employee_ids.*' => ['integer', 'exists:employees,id'],
            'tax_overrides' => ['sometimes', 'array'],
            'tax_overrides.*.employee_id' => ['required', 'integer', 'exists:employees,id'],
            'tax_overrides.*.apply_inss' => ['sometimes', 'boolean'],
            'tax_overrides.*.apply_irt' => ['sometimes', 'boolean'],
        ]);

        if (array_key_exists('branch_id', $data)) {
            $period->update(['branch_id' => $data['branch_id']]);
        }

        $employeeIds = $data['employee_ids'] ?? null;
        $taxOverrides = $data['tax_overrides'] ?? [];
        if (is_array($employeeIds) && $employeeIds === []) {
            return $this->error('Seleccione pelo menos um funcionário para processar.', 422);
        }

        $targetEmployees = Employee::query()
            ->where('tenant_id', $period->tenant_id)
            ->when($period->branch_id !== null && ! is_array($employeeIds), fn ($q) => $q->where('branch_id', $period->branch_id))
            ->when(
                is_array($employeeIds),
                fn ($q) => $q->whereIn('id', $employeeIds),
                fn ($q) => $q->where('status', 'active')->where('approval_status', 'approved')
            )
            ->get(['id', 'employee_code', 'first_name', 'last_name', 'id_document_number', 'tax_id', 'social_security_id', 'email']);

        $duplicateChecker = app(EmployeeDuplicateChecker::class);
        $duplicateReport = $duplicateChecker->detectDuplicatesInEmployees($targetEmployees);
        if ($duplicateReport['has_duplicates']) {
            return $this->error(
                $duplicateChecker->formatBlockingMessage($duplicateReport['groups']),
                422,
                ['duplicates' => $duplicateReport['groups']]
            );
        }

        // Processamento síncrono com lock — o utilizador vê o progresso via polling
        // do endpoint /progress enquanto o pedido está em curso.
        try {
            $result = Cache::lock("payroll:period:{$period->id}", 3600)->block(5, function () use ($period, $employeeIds, $taxOverrides, $engine): array {
                $period->refresh();
                $processed = $engine->processPeriod($period, $employeeIds, $taxOverrides);
                $period->refresh();

                return [
                    'status' => $period->status,
                    'processed' => $processed['processed'],
                    'total' => $processed['total'],
                    'progress_total' => $period->progress_total,
                    'progress_done' => $period->progress_done,
                    'progress_message' => $period->progress_message,
                ];
            });
        } catch (\Throwable $e) {
            return $this->error('Não foi possível processar o período: '.$e->getMessage(), 422);
        }

        $period->recordEvent('processed', auth()->id(), 'Processamento salarial executado.', [
            'employee_ids' => $employeeIds,
            'result' => $result,
        ]);

        return $this->success($result, 'Processamento concluído.');
    }

    public function recalculate(Request $request, PayrollPeriod $period, PayrollEngineService $engine): JsonResponse
    {
        if (in_array($period->status, ['approved', 'closed', 'paid', 'cancelled'], true) || $period->isClosed()) {
            return $this->error('Não é possível editar ou recalcular uma folha salarial já aprovada, fechada ou paga.', 422);
        }

        $this->authorize('process', $period);

        $data = $request->validate([
            'records' => ['required', 'array', 'min:1'],
            'records.*.employee_id' => ['required', 'integer', 'exists:employees,id'],
            'records.*.work_days' => ['nullable', 'numeric', 'min:0', 'max:366'],
            'records.*.absent_days' => ['nullable', 'numeric', 'min:0', 'max:366'],
            'records.*.overtime_hours' => ['nullable', 'numeric', 'min:0', 'max:500'],
            'records.*.late_minutes' => ['nullable', 'integer', 'min:0', 'max:10000'],
            'records.*.apply_inss' => ['sometimes', 'boolean'],
            'records.*.apply_irt' => ['sometimes', 'boolean'],
            'records.*.components' => ['sometimes', 'array'],
            'records.*.components.*' => ['nullable', 'numeric', 'min:0'],
            'records.*.extra_items' => ['sometimes', 'array'],
            'records.*.extra_items.*.name' => ['required', 'string', 'max:120'],
            'records.*.extra_items.*.type' => ['required', 'in:earning,deduction'],
            'records.*.extra_items.*.amount' => ['required', 'numeric', 'min:0'],
        ]);

        $user = $request->user();
        foreach ($data['records'] as $entry) {
            $components = is_array($entry['components'] ?? null) ? $entry['components'] : [];
            foreach (array_keys($components) as $compCode) {
                if (in_array((string) $compCode, PayrollEngineService::LEGAL_LOCKED_CODES, true)) {
                    return $this->error('IRT e INSS são regidos por lei e recalculados automaticamente pelo sistema.', 422);
                }
            }

            $hasAttendanceEdit = array_key_exists('work_days', $entry)
                || array_key_exists('absent_days', $entry)
                || array_key_exists('overtime_hours', $entry)
                || array_key_exists('late_minutes', $entry);
            if ($hasAttendanceEdit && ! $user->hasFieldPermission('payroll', 'attendance_metrics', 'edit')) {
                return $this->error('Sem permissão para alterar dias trabalhados, faltas, horas extras ou atrasos na folha.', 403);
            }

            if (array_key_exists('base_salary', $components)
                && ! $user->hasFieldPermission('payroll', 'base_salary', 'edit')
                && ! $user->hasFieldPermission('payroll', 'allowances', 'edit')) {
                return $this->error('Sem permissão para alterar o salário base na folha.', 403);
            }

            $deductionComponentCodes = collect(array_keys($components))
                ->filter(fn ($code) => in_array((string) $code, ['absence', 'lateness'], true) || str_starts_with((string) $code, 'deduction_'));
            $allowanceComponentCodes = collect(array_keys($components))
                ->reject(fn ($code) => $code === 'base_salary' || in_array((string) $code, ['absence', 'lateness'], true) || str_starts_with((string) $code, 'deduction_'));

            $hasAllowancesEdit = $allowanceComponentCodes->isNotEmpty()
                || collect($entry['extra_items'] ?? [])->contains(fn ($item) => ($item['type'] ?? '') === 'earning');
            if ($hasAllowancesEdit && ! $user->hasFieldPermission('payroll', 'allowances', 'edit')) {
                return $this->error('Sem permissão para alterar subsídios e abonos na folha.', 403);
            }

            $hasDeductionsEdit = $deductionComponentCodes->isNotEmpty()
                || collect($entry['extra_items'] ?? [])->contains(fn ($item) => ($item['type'] ?? '') === 'deduction');
            if ($hasDeductionsEdit && ! $user->hasFieldPermission('payroll', 'deductions', 'edit')) {
                return $this->error('Sem permissão para alterar descontos na folha.', 403);
            }
        }

        try {
            $result = $engine->recalculatePeriodRecords($period, $data['records']);
        } catch (\Throwable $e) {
            return $this->error('Não foi possível recalcular os registos: '.$e->getMessage(), 422);
        }

        $period->recordEvent('processed', auth()->id(), 'Recálculo manual de registos executado.', [
            'employee_ids' => collect($data['records'])->pluck('employee_id')->values()->all(),
            'recalculated' => $result['recalculated'],
        ]);

        $period->refresh()->load([
            'records.employee.department',
            'records.employee.position',
            'records.items',
            'events.actor:id,name',
            'branch:id,name,code,is_headquarter',
            'processedBy:id,name',
            'approvedBy:id,name',
            'attachmentUploadedBy:id,name',
            'report.documents.uploadedBy:id,name',
            'report.updatedBy:id,name',
        ])->loadCount('records');

        return $this->success(new PayrollPeriodResource($period), 'Folha recalculada com sucesso.');
    }

    public function progress(PayrollPeriod $period): JsonResponse
    {
        $this->authorize('view', $period);

        return $this->success([
            'id' => $period->id,
            'status' => $period->status,
            'progress_total' => $period->progress_total,
            'progress_done' => $period->progress_done,
            'progress_message' => $period->progress_message,
            'records_count' => $period->records()->count(),
            'processed_at' => $period->processed_at,
        ]);
    }

    public function processableEmployees(Request $request, PayrollPeriod $period): JsonResponse
    {
        $this->authorize('process', $period);

        $user = $request->user();
        $allowedDeptIds = $user?->allowedDepartmentIds();
        $canViewSalary = ! $user
            || $user->hasFieldPermission('payroll', 'base_salary', 'view')
            || $user->hasFieldPermission('employee', 'salary', 'view');

        $periodMonth = Carbon::parse($period->period_start)->format('Y-m');

        $effectiveBranchId = $request->filled('branch_id')
            ? $request->integer('branch_id')
            : $period->branch_id;

        $employees = Employee::query()
            ->where('tenant_id', $period->tenant_id)
            ->where('status', 'active')
            ->where('approval_status', 'approved')
            ->when($effectiveBranchId !== null, fn ($q) => $q->where('branch_id', $effectiveBranchId))
            ->when($allowedDeptIds !== null, fn ($q) => $q->whereIn('department_id', $allowedDeptIds))
            ->with([
                'activeContract',
                'position:id,title',
                'department:id,name',
                'deductions' => fn ($q) => $q->where('status', 'active')
                    ->where(fn ($sq) => $sq->whereNull('starts_at')->orWhereDate('starts_at', '<=', $period->period_end))
                    ->with('installments')
                    ->orderBy('id'),
                'assets' => fn ($q) => $q->where('is_settled', false),
                'documents' => fn ($q) => $q->whereNotNull('expiry_date')->whereDate('expiry_date', '<', today()),
            ])
            ->orderBy('first_name')
            ->get();

        $employeeIds = $employees->pluck('id')->all();
        $existingRecordsByEmployee = PayrollRecord::query()
            ->where('payroll_period_id', $period->id)
            ->whereIn('employee_id', $employeeIds)
            ->get(['employee_id', 'apply_inss', 'apply_irt'])
            ->keyBy('employee_id');
        $duplicateReport = app(EmployeeDuplicateChecker::class)->detectDuplicatesInEmployees($employees);
        $attendanceByEmployee = \App\Models\AttendanceRecord::query()
            ->whereIn('employee_id', $employeeIds)
            ->whereBetween('date', [$period->period_start, $period->period_end])
            ->get()
            ->groupBy('employee_id');

        $mapped = $employees->map(function (Employee $employee) use ($canViewSalary, $periodMonth, $attendanceByEmployee, $existingRecordsByEmployee, $duplicateReport) {
            $contract = $employee->activeContract;
            $isExpired = $contract?->end_date !== null
                && $contract->end_date->lt(today());
            $baseSalary = (float) ($contract?->base_salary ?? 0);

            $advancesAndDeductions = [];
            $totalDiscountThisPeriod = 0.0;

            foreach ($employee->deductions as $deduction) {
                if (! $deduction->is_recurring && $deduction->total_amount === null && (float) $deduction->paid_amount > 0) {
                    continue;
                }

                $installments = $deduction->installments->sortBy('installment_number')->values();
                $totalInstallments = $installments->count() ?: (int) ($deduction->installment_count ?? 0);
                $paidInstallmentsCount = $installments->where('status', 'paid')->count();
                $pendingInstallments = $installments->where('status', 'pending')->values();
                $remainingInstallmentsCount = $pendingInstallments->count();

                $currentInstallmentNumber = null;
                $currentReferenceMonth = $periodMonth;
                $discountThisPeriod = 0.0;

                if ($installments->isNotEmpty()) {
                    $dueInstallments = $pendingInstallments->where('reference_month', $periodMonth)->values();
                    $dueAmount = round((float) $dueInstallments->sum('amount'), 2);
                    $remainingBalance = $deduction->total_amount !== null
                        ? max(0, round((float) $deduction->total_amount - (float) $deduction->paid_amount, 2))
                        : round((float) $pendingInstallments->sum('amount'), 2);

                    $discountThisPeriod = min($dueAmount, $remainingBalance);
                    $firstDue = $dueInstallments->first() ?? $pendingInstallments->first();
                    $currentInstallmentNumber = $firstDue?->installment_number;
                    $currentReferenceMonth = $firstDue?->reference_month ?? $periodMonth;
                } else {
                    $remainingBalance = $deduction->total_amount !== null
                        ? max(0, round((float) $deduction->total_amount - (float) $deduction->paid_amount, 2))
                        : round((float) ($deduction->installment_amount ?? $deduction->amount ?? 0), 2);

                    if ($deduction->amount_type === 'percentage') {
                        $discountThisPeriod = round($baseSalary * ((float) $deduction->percentage / 100), 2);
                    } else {
                        $discountThisPeriod = (float) ($deduction->installment_amount ?? $deduction->amount ?? 0);
                    }

                    if ($deduction->total_amount !== null) {
                        if ($deduction->amount_type === 'fixed' && $totalInstallments > 0 && (float) $deduction->installment_amount > 0) {
                            $paidInstallmentsCount = (int) round((float) $deduction->paid_amount / (float) $deduction->installment_amount);
                            $remainingInstallmentsCount = max(1, $totalInstallments - $paidInstallmentsCount);
                            $currentInstallmentNumber = min($totalInstallments, $paidInstallmentsCount + 1);
                            $discountThisPeriod = min($discountThisPeriod, round($remainingBalance / $remainingInstallmentsCount, 2));
                        } else {
                            $discountThisPeriod = min($discountThisPeriod, $remainingBalance);
                        }
                    } else {
                        $totalInstallments = $totalInstallments ?: 1;
                        $currentInstallmentNumber = 1;
                        $remainingInstallmentsCount = 1;
                    }
                }

                $discountThisPeriod = round(max(0, $discountThisPeriod), 2);
                $totalDiscountThisPeriod = round($totalDiscountThisPeriod + $discountThisPeriod, 2);

                $installmentLabel = $totalInstallments > 0 && $currentInstallmentNumber !== null
                    ? "{$currentInstallmentNumber}ª de {$totalInstallments} parcelas"
                    : ($deduction->is_recurring ? 'Recorrente mensal' : 'Parcela única');

                $advancesAndDeductions[] = [
                    'id' => $deduction->id,
                    'name' => $deduction->name,
                    'deduction_type' => $deduction->deduction_type,
                    'type_label' => Deduction::TYPES[$deduction->deduction_type] ?? $deduction->deduction_type,
                    'amount_type' => $deduction->amount_type,
                    'percentage' => $deduction->percentage !== null ? (float) $deduction->percentage : null,
                    'total_amount' => $deduction->total_amount !== null ? (float) $deduction->total_amount : $discountThisPeriod,
                    'paid_amount' => (float) $deduction->paid_amount,
                    'remaining_balance' => $remainingBalance,
                    'installment_count' => $totalInstallments,
                    'paid_installments_count' => $paidInstallmentsCount,
                    'remaining_installments_count' => $remainingInstallmentsCount,
                    'current_installment_number' => $currentInstallmentNumber,
                    'current_installment_label' => $installmentLabel,
                    'current_reference_month' => $currentReferenceMonth,
                    'discount_amount_this_period' => $discountThisPeriod,
                    'will_discount_this_period' => $discountThisPeriod > 0,
                ];
            }

            $empAttendance = $attendanceByEmployee->get($employee->id, collect());
            $deductibleAbsenceDays = 0.0;
            $unjustifiedAbsenceDays = 0.0;
            foreach ($empAttendance as $att) {
                if ($att->status === 'absent') {
                    $unjustifiedAbsenceDays += 1.0;
                    if ($att->deduct_from_salary) {
                        $deductibleAbsenceDays += 1.0;
                    }
                } elseif ($att->status === 'half_day' && $att->deduct_from_salary) {
                    $deductibleAbsenceDays += 0.5;
                }
            }
            $lateMinutes = (int) $empAttendance->sum('late_minutes');
            $lateDaysCount = $empAttendance->where('late_minutes', '>', 0)->count();
            $overtimeHours = round(((int) $empAttendance->sum('overtime_minutes')) / 60, 2);

            $pendingAssets = $employee->assets->filter(fn ($a) => $a->pendingLiabilityAmount() > 0);
            $unreturnedAssetsCount = $pendingAssets->count();
            $unreturnedAssetsLiability = round((float) $pendingAssets->sum(fn ($a) => $a->pendingLiabilityAmount()), 2);

            $expiredDocuments = [];
            if ($employee->id_document_expiry !== null && $employee->id_document_expiry->lt(today())) {
                $expiredDocuments[] = [
                    'label' => 'BI / Doc. Identidade',
                    'expiry_date' => $employee->id_document_expiry->format('Y-m-d'),
                ];
            }
            foreach ($employee->documents as $doc) {
                $expiredDocuments[] = [
                    'label' => $doc->name ?: ($doc->document_type ?: 'Documento'),
                    'expiry_date' => $doc->expiry_date?->format('Y-m-d'),
                ];
            }
            $existingRec = $existingRecordsByEmployee->get($employee->id);
            $duplicateReasons = $duplicateReport['by_employee_id'][$employee->id] ?? [];

            return [
                'id' => $employee->id,
                'employee_code' => $employee->employee_code,
                'full_name' => $employee->full_name,
                'position' => $employee->position?->title,
                'department' => $employee->department?->name,
                'base_salary' => $canViewSalary ? $contract?->base_salary : null,
                'contract_end_date' => $contract?->end_date?->format('Y-m-d'),
                'is_contract_expired' => $isExpired,
                'eligible' => ! $isExpired,
                'is_duplicate' => ! empty($duplicateReasons),
                'duplicate_reasons' => $duplicateReasons,
                'has_expired_documents' => count($expiredDocuments) > 0,
                'expired_documents' => $expiredDocuments,
                'apply_inss' => $existingRec ? (bool) $existingRec->apply_inss : true,
                'apply_irt' => $existingRec ? (bool) $existingRec->apply_irt : true,
                'advances_and_deductions' => $advancesAndDeductions,
                'total_discount_this_period' => $totalDiscountThisPeriod,
                'pending_impacts' => [
                    'deductible_absence_days' => $deductibleAbsenceDays,
                    'unjustified_absence_days' => $unjustifiedAbsenceDays,
                    'late_minutes' => $lateMinutes,
                    'late_days_count' => $lateDaysCount,
                    'overtime_hours' => $overtimeHours,
                    'unreturned_assets_count' => $unreturnedAssetsCount,
                    'unreturned_assets_liability' => $unreturnedAssetsLiability,
                    'has_pending_impacts' => count($advancesAndDeductions) > 0
                        || $deductibleAbsenceDays > 0
                        || $lateMinutes > 0
                        || $unreturnedAssetsCount > 0,
                ],
            ];
        })->values();

        return $this->success($mapped);
    }

    public function destroyRecord(Request $request, PayrollPeriod $period, PayrollRecord $record, PayrollEngineService $engine): JsonResponse
    {
        if (in_array($period->status, ['approved', 'closed', 'paid', 'cancelled'], true) || $period->isClosed()) {
            return $this->error('Não é possível eliminar funcionários de uma folha já aprovada, fechada ou paga.', 422);
        }

        $this->authorize('process', $period);

        if ((int) $record->payroll_period_id !== (int) $period->id) {
            return $this->error('O registo não pertence a este período salarial.', 404);
        }

        try {
            $result = $engine->deletePeriodRecords($period, [$record->id]);
        } catch (\Throwable $e) {
            return $this->error('Não foi possível remover o funcionário da folha: '.$e->getMessage(), 422);
        }

        $period->recordEvent('processed', auth()->id(), 'Funcionário removido da folha salarial.', $result);

        $period->refresh()->load([
            'records.employee.department',
            'records.employee.position',
            'records.items',
            'events.actor:id,name',
            'branch:id,name,code,is_headquarter',
            'processedBy:id,name',
            'approvedBy:id,name',
            'attachmentUploadedBy:id,name',
            'report.documents.uploadedBy:id,name',
            'report.updatedBy:id,name',
        ])->loadCount('records');

        return $this->success(new PayrollPeriodResource($period), 'Funcionário removido da folha e totais recalculados.');
    }

    public function bulkDestroyRecords(Request $request, PayrollPeriod $period, PayrollEngineService $engine): JsonResponse
    {
        if (in_array($period->status, ['approved', 'closed', 'paid', 'cancelled'], true) || $period->isClosed()) {
            return $this->error('Não é possível eliminar funcionários de uma folha já aprovada, fechada ou paga.', 422);
        }

        $this->authorize('process', $period);

        $data = $request->validate([
            'record_ids' => ['required', 'array', 'min:1'],
            'record_ids.*' => ['integer', 'exists:payroll_records,id'],
        ]);

        try {
            $result = $engine->deletePeriodRecords($period, $data['record_ids']);
        } catch (\Throwable $e) {
            return $this->error('Não foi possível remover os funcionários selecionados: '.$e->getMessage(), 422);
        }

        $period->recordEvent('processed', auth()->id(), "Remoção em massa de {$result['deleted']} funcionário(s) da folha salarial.", $result);

        $period->refresh()->load([
            'records.employee.department',
            'records.employee.position',
            'records.items',
            'events.actor:id,name',
            'branch:id,name,code,is_headquarter',
            'processedBy:id,name',
            'approvedBy:id,name',
            'attachmentUploadedBy:id,name',
            'report.documents.uploadedBy:id,name',
            'report.updatedBy:id,name',
        ])->loadCount('records');

        return $this->success(new PayrollPeriodResource($period), 'Funcionários removidos da folha e valores recalculados com sucesso.');
    }

    public function reorderRecords(Request $request, PayrollPeriod $period): JsonResponse
    {
        $this->authorize('reorderRecords', $period);

        $validated = $request->validate([
            'record_ids' => ['required', 'array', 'min:1'],
            'record_ids.*' => ['integer', 'distinct'],
        ]);

        $submittedIds = array_values(array_map('intval', $validated['record_ids']));
        $allowedDeptIds = $request->user()?->allowedDepartmentIds();

        DB::transaction(function () use ($period, $submittedIds, $allowedDeptIds): void {
            $hasNullSortOrder = $period->records()->whereNull('sort_order')->exists();
            if ($hasNullSortOrder) {
                $allIds = $period->records()
                    ->orderByRaw('CASE WHEN payroll_records.sort_order IS NULL THEN 1 ELSE 0 END ASC')
                    ->orderBy('payroll_records.sort_order', 'asc')
                    ->orderBy('payroll_records.id', 'asc')
                    ->pluck('id');

                foreach ($allIds as $index => $recId) {
                    DB::table('payroll_records')
                        ->where('id', $recId)
                        ->update(['sort_order' => $index + 1]);
                }
            }

            $matched = $period->records()
                ->whereIn('id', $submittedIds)
                ->when($allowedDeptIds !== null, fn ($q) => $q->whereHas('employee', fn ($eq) => $eq->whereIn('department_id', $allowedDeptIds)))
                ->get(['id', 'sort_order'])
                ->keyBy('id');

            $filteredIds = array_values(array_filter($submittedIds, fn (int $id) => $matched->has($id)));
            if ($filteredIds === []) {
                return;
            }

            $slots = collect($filteredIds)
                ->map(fn (int $id) => (int) ($matched->get($id)?->sort_order ?? 0))
                ->sort()
                ->values()
                ->all();

            foreach ($filteredIds as $index => $recId) {
                DB::table('payroll_records')
                    ->where('id', $recId)
                    ->update(['sort_order' => $slots[$index]]);
            }
        });

        $period->refresh()->load([
            'records' => function ($query) use ($allowedDeptIds) {
                if ($allowedDeptIds !== null) {
                    $query->whereHas('employee', fn ($eq) => $eq->whereIn('department_id', $allowedDeptIds));
                }
                $query->orderByRaw('CASE WHEN payroll_records.sort_order IS NULL THEN 1 ELSE 0 END ASC')
                    ->orderBy('payroll_records.sort_order', 'asc')
                    ->orderBy('payroll_records.id', 'asc')
                    ->with(['employee.department', 'contract', 'items']);
            },
            'events.actor:id,name',
            'branch:id,name,code,is_headquarter',
            'processedBy:id,name',
            'approvedBy:id,name',
            'attachmentUploadedBy:id,name',
            'report.documents.uploadedBy:id,name',
            'report.updatedBy:id,name',
        ])->loadCount('records');

        return $this->success(new PayrollPeriodResource($period), 'Ordem da folha atualizada com sucesso.');
    }

    public function validations(PayrollPeriod $period, PayrollValidationService $validator): JsonResponse
    {
        $this->authorize('view', $period);

        $report = $validator->validate($period);

        return $this->success($report);
    }

    public function submit(PayrollPeriod $period, PayrollValidationService $validator): JsonResponse
    {
        $this->authorize('process', $period);

        if ($period->isClosed()) {
            return $this->error('Não é possível submeter um período fechado.', 422);
        }

        $report = $validator->validate($period);
        if (! $report['is_valid']) {
            return $this->error('O período possui erros bloqueantes que impedem a submissão para aprovação.', 422, $report);
        }

        try {
            $period->transitionTo('pending_approval');
        } catch (InvalidArgumentException $e) {
            return $this->error($e->getMessage(), 422);
        }

        $period->recordEvent('submitted', auth()->id(), 'Período submetido para aprovação executiva.', [
            'warning_count' => $report['warning_count'],
        ]);

        return $this->success(null, 'Período submetido para aprovação com sucesso.');
    }

    public function approve(PayrollPeriod $period): JsonResponse
    {
        $this->authorize('approve', $period);

        if ($period->records()->count() === 0) {
            return $this->error('Não é possível aprovar um período sem registos calculados.', 422);
        }

        $totals = [
            'total_gross' => (float) $period->records()->sum('gross_salary'),
            'total_net' => (float) $period->records()->sum('net_salary'),
            'total_inss_employee' => (float) $period->records()->sum('total_deductions'),
            'total_employer_inss' => (float) $period->records()->sum('employer_inss'),
            'total_irt' => (float) $period->records()->sum('total_taxes'),
            'total_employer_cost' => (float) $period->records()->sum('employer_cost'),
            'records_count' => $period->records()->count(),
            'approved_at' => now()->toIso8601String(),
        ];

        $period->records()->update(['status' => 'approved', 'approved_at' => now(), 'approved_by' => auth()->id()]);

        try {
            $period->transitionTo('approved');
        } catch (InvalidArgumentException $e) {
            return $this->error($e->getMessage(), 422);
        }

        $period->update([
            'approved_by' => auth()->id(),
            'approved_at' => now(),
            'totals_snapshot' => $totals,
        ]);

        $period->recordEvent('approved', auth()->id(), 'Folha salarial aprovada.', $totals);

        return $this->success(null, 'Folha aprovada com sucesso.');
    }

    public function reject(Request $request, PayrollPeriod $period): JsonResponse
    {
        $this->authorize('approve', $period);

        $data = $request->validate([
            'reason' => ['required', 'string', 'max:1000'],
        ]);

        try {
            $period->transitionTo('pending_validation');
        } catch (InvalidArgumentException $e) {
            return $this->error($e->getMessage(), 422);
        }

        $period->update(['rejection_reason' => $data['reason']]);

        $period->recordEvent('rejected', auth()->id(), 'Folha rejeitada: '.$data['reason'], [
            'reason' => $data['reason'],
        ]);

        return $this->success(null, 'Folha rejeitada; devolvida para correções.');
    }

    public function close(PayrollPeriod $period): JsonResponse
    {
        $this->authorize('close', $period);

        if ($this->requiresPayrollDocuments($period) && ! $period->hasAttachment()) {
            return $this->error(
                'Esta empresa exige o anexo da folha salarial (PDF, Excel, etc.) antes de fechar ou marcar como paga.',
                422
            );
        }

        try {
            $period->transitionTo('closed');
        } catch (InvalidArgumentException $e) {
            return $this->error($e->getMessage(), 422);
        }

        $period->update(['closed_at' => now()]);
        $period->recordEvent('closed', auth()->id(), 'Período salarial fechado definitivamente.');

        return $this->success(null, 'Período fechado com sucesso.');
    }

    public function reopen(Request $request, PayrollPeriod $period): JsonResponse
    {
        $this->authorize('reopen', $period);

        $data = $request->validate([
            'reason' => ['required', 'string', 'max:1000'],
        ]);

        $previousSnapshot = $period->totals_snapshot;

        try {
            $period->transitionTo('open');
        } catch (InvalidArgumentException $e) {
            return $this->error($e->getMessage(), 422);
        }

        $period->update([
            'rejection_reason' => null,
            'approved_at' => null,
            'approved_by' => null,
            'closed_at' => null,
        ]);

        $period->recordEvent('reopened', auth()->id(), 'Período reaberto: '.$data['reason'], [
            'reason' => $data['reason'],
            'previous_totals_snapshot' => $previousSnapshot,
        ]);

        return $this->success(null, 'Período reaberto para recálculo.');
    }

    public function pay(PayrollPeriod $period): JsonResponse
    {
        $this->authorize('pay', $period);

        if ($this->requiresPayrollDocuments($period) && ! $period->hasAttachment()) {
            return $this->error(
                'Esta empresa exige o anexo da folha salarial (PDF, Excel, etc.) antes de fechar ou marcar como paga.',
                422
            );
        }

        if (! in_array($period->status, ['approved', 'closed'], true)) {
            return $this->error('Apenas períodos aprovados ou fechados podem ser marcados como pagos.', 422);
        }

        try {
            DB::transaction(function () use ($period): void {
                $records = $period->records()->with('items')->get();
                $paidAt = now();

                foreach ($records as $record) {
                    $record->update(['status' => 'paid', 'paid_at' => $paidAt]);
                }

                $periodMonth = Carbon::parse($period->period_start)->format('Y-m');
                $deductionItems = $records->flatMap(fn ($record) => $record->items->filter(fn (PayrollRecordItem $item) => $item->deduction_id !== null));
                $deductionAmounts = $deductionItems
                    ->groupBy('deduction_id')
                    ->map(fn ($items) => $items->sum(fn (PayrollRecordItem $item) => abs((float) $item->amount)));

                foreach ($deductionAmounts as $deductionId => $amount) {
                    $deduction = Deduction::query()->lockForUpdate()->find($deductionId);
                    if (! $deduction) {
                        continue;
                    }

                    $relatedRecordIds = $deductionItems
                        ->where('deduction_id', $deductionId)
                        ->pluck('payroll_record_id')
                        ->unique()
                        ->values();

                    $installmentIds = $deductionItems
                        ->where('deduction_id', $deductionId)
                        ->pluck('deduction_installment_id')
                        ->filter()
                        ->unique()
                        ->values();

                    $installmentQuery = \App\Models\DeductionInstallment::query()
                        ->where('deduction_id', $deductionId)
                        ->where('status', 'pending');

                    if ($installmentIds->isNotEmpty()) {
                        $installmentQuery->where(function ($q) use ($installmentIds, $periodMonth): void {
                            $q->whereIn('id', $installmentIds)
                                ->orWhere('reference_month', $periodMonth);
                        });
                    } else {
                        $installmentQuery->where('reference_month', $periodMonth);
                    }

                    $installmentQuery->update([
                        'status' => 'paid',
                        'payroll_period_id' => $period->id,
                        'payroll_record_id' => $relatedRecordIds->first(),
                        'paid_at' => $paidAt,
                    ]);

                    $paidAmount = round((float) $deduction->paid_amount + $amount, 2);
                    $updates = ['paid_amount' => $paidAmount];
                    $deduction->update($updates);
                }

                // Transitar automaticamente para o mês seguinte qualquer excedente de descontos/parcelas limitado por teto ou trava de líquido 0
                foreach ($records as $record) {
                    $deferredList = $record->details['deferred_deductions'] ?? [];
                    $carryEnabled = $record->details['deduction_cap']['carry_over_enabled'] ?? true;
                    if (! $carryEnabled || ! is_array($deferredList) || $deferredList === []) {
                        continue;
                    }

                    foreach ($deferredList as $deferred) {
                        $deferredAmount = round(max(0, (float) ($deferred['deferred_amount'] ?? 0)), 2);
                        if ($deferredAmount <= 0) {
                            continue;
                        }

                        $targetMonth = (string) ($deferred['target_month'] ?? Carbon::parse($period->period_start)->addMonthNoOverflow()->format('Y-m'));
                        $appliedAmount = round(max(0, (float) ($deferred['applied_amount'] ?? 0)), 2);
                        $deductionId = $deferred['deduction_id'] ?? null;
                        $installmentId = $deferred['deduction_installment_id'] ?? null;

                        if ($deductionId) {
                            $deduction = Deduction::query()->lockForUpdate()->with('installments')->find($deductionId);
                            if (! $deduction) {
                                continue;
                            }

                            if ($deduction->installments->isNotEmpty()) {
                                if ($installmentId) {
                                    $paidInst = $deduction->installments->firstWhere('id', $installmentId);
                                    if ($paidInst) {
                                        $paidInst->update(['amount' => $appliedAmount]);
                                    }
                                }

                                $nextInstNumber = ((int) $deduction->installments()->max('installment_number')) + 1;
                                DeductionInstallment::query()->create([
                                    'tenant_id' => $period->tenant_id,
                                    'deduction_id' => $deduction->id,
                                    'employee_id' => $record->employee_id,
                                    'installment_number' => $nextInstNumber,
                                    'reference_month' => $targetMonth,
                                    'percentage' => ($deduction->total_amount && (float) $deduction->total_amount > 0)
                                        ? round(($deferredAmount / (float) $deduction->total_amount) * 100, 2)
                                        : 0,
                                    'amount' => $deferredAmount,
                                    'status' => 'pending',
                                ]);

                                $deduction->update([
                                    'installment_count' => $deduction->installments()->count(),
                                    'status' => 'active',
                                    'notes' => trim(($deduction->notes ? $deduction->notes."\n" : '')."[Excedente de ".number_format($deferredAmount, 2, ',', '.')." transitado de {$periodMonth} para {$targetMonth}]"),
                                ]);
                            } elseif ($deduction->total_amount === null) {
                                $carryDeduction = Deduction::query()->create([
                                    'tenant_id' => $period->tenant_id,
                                    'employee_id' => $record->employee_id,
                                    'name' => "Excedente transitado ({$periodMonth}): {$deduction->name}",
                                    'deduction_type' => $deduction->deduction_type,
                                    'amount_type' => 'fixed',
                                    'amount' => $deferredAmount,
                                    'total_amount' => $deferredAmount,
                                    'paid_amount' => 0,
                                    'installment_count' => 1,
                                    'installment_amount' => $deferredAmount,
                                    'starts_at' => "{$targetMonth}-01",
                                    'is_recurring' => false,
                                    'status' => 'active',
                                    'notes' => "Excedente transitado automaticamente da folha {$period->displayName()}.",
                                ]);

                                DeductionInstallment::query()->create([
                                    'tenant_id' => $period->tenant_id,
                                    'deduction_id' => $carryDeduction->id,
                                    'employee_id' => $record->employee_id,
                                    'installment_number' => 1,
                                    'reference_month' => $targetMonth,
                                    'percentage' => 100,
                                    'amount' => $deferredAmount,
                                    'status' => 'pending',
                                ]);
                            }
                        } else {
                            $carryDeduction = Deduction::query()->create([
                                'tenant_id' => $period->tenant_id,
                                'employee_id' => $record->employee_id,
                                'name' => "Excedente transitado ({$periodMonth}): ".(string) ($deferred['name'] ?? 'Desconto'),
                                'deduction_type' => 'other',
                                'amount_type' => 'fixed',
                                'amount' => $deferredAmount,
                                'total_amount' => $deferredAmount,
                                'paid_amount' => 0,
                                'installment_count' => 1,
                                'installment_amount' => $deferredAmount,
                                'starts_at' => "{$targetMonth}-01",
                                'is_recurring' => false,
                                'status' => 'active',
                                'notes' => "Excedente de desconto transitado automaticamente da folha {$period->displayName()}.",
                            ]);

                            DeductionInstallment::query()->create([
                                'tenant_id' => $period->tenant_id,
                                'deduction_id' => $carryDeduction->id,
                                'employee_id' => $record->employee_id,
                                'installment_number' => 1,
                                'reference_month' => $targetMonth,
                                'percentage' => 100,
                                'amount' => $deferredAmount,
                                'status' => 'pending',
                            ]);
                        }
                    }
                }

                // Concluir apenas os descontos sem parcelas pendentes nem saldo remanescente
                foreach ($deductionAmounts->keys() as $deductionId) {
                    $deduction = Deduction::query()->lockForUpdate()->find($deductionId);
                    if (! $deduction || $deduction->status === 'cancelled') {
                        continue;
                    }
                    $paidAmount = (float) $deduction->paid_amount;
                    $hasRemainingInstallments = $deduction->installments()->where('status', 'pending')->exists();
                    $isComplete = (! $hasRemainingInstallments && $deduction->installments()->exists())
                        || (! $hasRemainingInstallments && $deduction->total_amount !== null && $paidAmount >= (float) $deduction->total_amount)
                        || (! $hasRemainingInstallments && ! $deduction->is_recurring && $deduction->total_amount === null);

                    if ($isComplete) {
                        $deduction->update(['status' => 'completed']);
                    }
                }

                $period->transitionTo('paid');
            });
        } catch (InvalidArgumentException $e) {
            return $this->error($e->getMessage(), 422);
        }

        $period->recordEvent('paid', auth()->id(), 'Pagamento da folha salarial registado.');

        return $this->success(null, 'Pagamento registado com sucesso.');
    }

    public function markHistorical(Request $request, PayrollPeriod $period): JsonResponse
    {
        if (! in_array($period->status, ['open', 'failed'], true)) {
            return $this->error('Apenas períodos abertos ou com falha podem ser marcados como folha histórica.', 422);
        }

        if ($period->records()->count() > 0) {
            return $this->error('Este período já possui registos salariais calculados. Utilize o fluxo normal de aprovação ou remova os registos antes.', 422);
        }

        $this->authorize('markHistorical', $period);

        $validated = $request->validate([
            'status' => ['nullable', 'in:closed,paid'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'employees_count' => ['nullable', 'integer', 'min:0', 'max:1000000'],
            'total_gross' => ['nullable', 'numeric', 'min:0'],
            'total_net' => ['nullable', 'numeric', 'min:0'],
            'total_inss' => ['nullable', 'numeric', 'min:0'],
            'total_irt' => ['nullable', 'numeric', 'min:0'],
        ]);

        $now = now();
        $snapshot = $this->buildExternalTotalsSnapshot($validated);

        $updates = [
            'status' => $validated['status'] ?? 'paid',
            'approved_by' => $request->user()->id,
            'approved_at' => $now,
            'closed_at' => $now,
            'totals_snapshot' => $snapshot,
        ];

        if (array_key_exists('notes', $validated) && $validated['notes'] !== null) {
            $updates['notes'] = $validated['notes'];
        }

        $period->update($updates);
        $period->recordEvent(
            'marked_historical',
            $request->user()->id,
            'Período marcado como folha histórica para envio de relatórios sem processamento.',
            $snapshot,
        );

        $fresh = $period->fresh(['report.documents'])->loadCount('records');

        return $this->success(
            new PayrollPeriodResource($fresh),
            'Período marcado como folha histórica. Já pode enviar os relatórios.'
        );
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private function buildExternalTotalsSnapshot(array $input): array
    {
        $totalGross = isset($input['total_gross']) ? round((float) $input['total_gross'], 2) : 0.0;

        return [
            'is_external' => true,
            'employee_count' => isset($input['employees_count']) ? (int) $input['employees_count'] : 0,
            'records_count' => 0,
            'total_gross' => $totalGross,
            'total_net' => isset($input['total_net']) ? round((float) $input['total_net'], 2) : 0.0,
            'total_inss' => isset($input['total_inss']) ? round((float) $input['total_inss'], 2) : 0.0,
            'total_inss_employee' => 0.0,
            'total_employer_inss' => 0.0,
            'total_irt' => isset($input['total_irt']) ? round((float) $input['total_irt'], 2) : 0.0,
            'total_employer_cost' => $totalGross,
            'approved_at' => now()->toIso8601String(),
        ];
    }

    public function events(PayrollPeriod $period): JsonResponse
    {
        $this->authorize('view', $period);

        $events = $period->events()->with('actor:id,name')->get();

        return $this->success($events);
    }

    public function records(Request $request, PayrollPeriod $period): JsonResponse
    {
        $this->authorize('viewAny', PayrollRecord::class);

        $allowedDeptIds = $request->user()?->allowedDepartmentIds();

        $records = $period->records()
            ->when($allowedDeptIds !== null, fn ($q) => $q->whereHas('employee', fn ($eq) => $eq->whereIn('department_id', $allowedDeptIds)))
            ->when($request->filled('search'), function ($q) use ($request): void {
                $term = trim((string) $request->input('search'));
                $q->whereHas('employee', function ($eq) use ($term): void {
                    $eq->where(function ($inner) use ($term): void {
                        $inner->where('first_name', 'like', "%{$term}%")
                            ->orWhere('last_name', 'like', "%{$term}%")
                            ->orWhere('employee_code', 'like', "%{$term}%");
                    });
                });
            })
            ->when($request->filled('department_id'), fn ($q) => $q->whereHas('employee', fn ($eq) => $eq->where('department_id', $request->integer('department_id'))))
            ->when($request->filled('contract_type'), fn ($q) => $q->whereHas('contract', fn ($cq) => $cq->where('contract_type', $request->string('contract_type'))))
            ->when($request->filled('status'), function ($q) use ($request): void {
                $status = (string) $request->string('status');
                if ($status === 'outdated') {
                    $q->where('is_outdated', true);
                } elseif ($status === 'with_errors') {
                    $q->whereNotNull('validation_errors');
                } else {
                    $q->where('status', $status);
                }
            })
            ->orderByRaw('CASE WHEN payroll_records.sort_order IS NULL THEN 1 ELSE 0 END ASC')
            ->orderBy('payroll_records.sort_order', 'asc')
            ->orderBy('payroll_records.id', 'asc')
            ->with(['employee.department', 'contract', 'items'])
            ->get();

        return $this->success(PayrollRecordResource::collection($records));
    }

    public function inssOverview(Request $request, PayrollInssComparisonService $service): JsonResponse
    {
        $this->authorize('viewAny', PayrollPeriod::class);

        $periodId = $request->filled('period_id') ? $request->integer('period_id') : null;
        $month = $request->filled('month') ? $request->integer('month') : null;
        $year = $request->filled('year') ? $request->integer('year') : null;
        $allowedDeptIds = $request->user()?->allowedDepartmentIds();

        return $this->success($service->buildOverview($periodId, $allowedDeptIds, $month, $year));
    }

    public function inssCompare(Request $request, PayrollInssComparisonService $service, CloudinaryService $cloudinary): JsonResponse
    {
        $this->authorize('viewAny', PayrollPeriod::class);

        $validated = $request->validate([
            'file' => ['required_without:files', 'nullable', 'file', 'mimes:pdf,xlsx,xls,csv', 'max:20480'],
            'files' => ['required_without:file', 'nullable', 'array', 'min:1', 'max:20'],
            'files.*' => ['required', 'file', 'mimes:pdf,xlsx,xls,csv', 'max:20480'],
            'period_id' => ['nullable', 'integer'],
            'month' => ['nullable', 'integer', 'min:1', 'max:12'],
            'year' => ['nullable', 'integer', 'min:2000', 'max:2100'],
        ]);

        $uploadedFiles = $request->file('files');
        if (! is_array($uploadedFiles) || $uploadedFiles === []) {
            $single = $request->file('file');
            $uploadedFiles = $single ? [$single] : [];
        }

        $periodId = isset($validated['period_id']) ? (int) $validated['period_id'] : null;
        $selectedMonth = isset($validated['month']) ? (int) $validated['month'] : null;
        $selectedYear = isset($validated['year']) ? (int) $validated['year'] : null;
        $allowedDeptIds = $request->user()?->allowedDepartmentIds();

        $displayFilename = count($uploadedFiles) > 1
            ? count($uploadedFiles).' ficheiros: '.implode(', ', array_map(static fn ($f): string => $f->getClientOriginalName(), $uploadedFiles))
            : $uploadedFiles[0]->getClientOriginalName();

        try {
            $report = $service->compareWithFiles($uploadedFiles, $periodId, $allowedDeptIds);
            $report = $service->evaluateMonthMismatch($report, $selectedMonth, $selectedYear);

            if (! empty($report['month_mismatch'])) {
                return $this->success(
                    array_merge($report, ['persisted' => false]),
                    (string) ($report['month_mismatch_warning'] ?? 'O mês do PDF do INSS não corresponde ao mês selecionado.'),
                );
            }

            $saved = $service->persistComparison($report, $uploadedFiles[0], $cloudinary, $request->user(), $displayFilename);
        } catch (\RuntimeException $e) {
            return $this->error($e->getMessage(), 422);
        }

        return $this->success(
            array_merge($service->formatSavedComparison($saved), [
                'persisted' => true,
                'month_mismatch' => false,
                'month_mismatch_warning' => null,
            ]),
            'Comparação com o ficheiro do INSS concluída.',
        );
    }

    public function inssComparisonPdf(Request $request, PayrollInssComparisonService $service): SymfonyResponse
    {
        $this->authorize('viewAny', PayrollPeriod::class);

        $periodId = $request->filled('period_id') ? $request->integer('period_id') : null;
        $month = $request->filled('month') ? $request->integer('month') : null;
        $year = $request->filled('year') ? $request->integer('year') : null;

        $saved = $service->findSavedComparison($periodId, $month, $year);
        if (! $saved) {
            return $this->error('Nenhuma comparação de INSS guardada para este período. Carregue primeiro o PDF do INSS.', 422);
        }

        $report = $service->formatSavedComparison($saved);
        $report['rows'] = EmployeeNameSorter::sortArrayByName($report['rows'] ?? [], ['employee_name', 'name']);
        $tenant = $saved->tenant ?? current_tenant();

        $pdf = PdfDocument::make(
            view: 'pdf.inss-comparison',
            data: [
                'tenant' => $tenant,
                'comparison' => $saved,
                'report' => $report,
                'operatorName' => $request->user()?->name ?: 'Sistema',
            ],
            paper: 'a4',
            orientation: 'landscape',
            lang: $request->input('lang'),
        );

        $filename = sprintf('comparacao-inss-%04d-%02d.pdf', $saved->year, $saved->month);
        if ($request->input('disposition') === 'inline') {
            return $pdf->stream($filename);
        }

        return $pdf->download($filename);
    }

    private function requiresPayrollDocuments(PayrollPeriod $period): bool
    {
        return $this->requiresPayrollDocumentsForTenant((int) $period->tenant_id);
    }

    private function requiresPayrollDocumentsForTenant(?int $tenantId): bool
    {
        if (! $tenantId) {
            return false;
        }

        $val = Setting::query()
            ->where('tenant_id', $tenantId)
            ->where('group', 'payroll')
            ->where('key', 'documents.require_attachments')
            ->value('value');

        return filter_var($val, FILTER_VALIDATE_BOOLEAN);
    }

    public function uploadAttachment(Request $request, PayrollPeriod $period, DocumentStorageService $storage): JsonResponse
    {
        $this->authorize('manageDocuments', $period);

        $stored = $storage->storeFromRequest(
            request: $request,
            fileField: 'file',
            localDir: "payroll-attachments/tenant-{$period->tenant_id}/period-{$period->id}",
            cloudinaryFolder: "hrms/tenant-{$period->tenant_id}/payroll-attachments",
            prefix: 'payroll_',
            mimes: 'pdf,xls,xlsx,csv,ods,doc,docx,jpg,jpeg,png,webp',
            maxKb: 20480,
        );

        if (! $stored) {
            return $this->error('Selecione um ficheiro válido (PDF, Excel, Word ou imagem) para anexar à folha salarial.', 422);
        }

        if ($period->attachment_path) {
            $storage->delete($period->attachment_path);
        }

        $period->update([
            'attachment_path' => $stored['path'],
            'attachment_name' => $stored['name'],
            'attachment_mime' => $stored['mime'],
            'attachment_size' => $stored['size'] ?? null,
            'attachment_uploaded_at' => now(),
            'attachment_uploaded_by' => $request->user()?->id,
        ]);

        $period->recordEvent('attachment_uploaded', $request->user()?->id, "Anexo da folha salarial atualizado: {$stored['name']}");

        $period->refresh()->load([
            'records.employee.department',
            'records.contract',
            'records.items',
            'events.actor:id,name',
            'branch:id,name,code,is_headquarter',
            'processedBy:id,name',
            'approvedBy:id,name',
            'attachmentUploadedBy:id,name',
            'report.documents.uploadedBy:id,name',
            'report.updatedBy:id,name',
        ])->loadCount('records');

        return $this->success(new PayrollPeriodResource($period), 'Anexo da folha salarial guardado com sucesso.');
    }

    public function downloadAttachment(Request $request, PayrollPeriod $period, DocumentStorageService $storage): SymfonyResponse
    {
        $this->authorize('view', $period);

        if (! $period->hasAttachment()) {
            abort(404, 'Esta folha salarial não possui documento anexo.');
        }

        return $storage->download(
            $period->attachment_path,
            $period->attachment_name ?: "folha-{$period->id}",
            $request->boolean('inline'),
        );
    }

    public function deleteAttachment(Request $request, PayrollPeriod $period, DocumentStorageService $storage): JsonResponse
    {
        $this->authorize('manageDocuments', $period);

        if ($period->attachment_path) {
            $storage->delete($period->attachment_path);
        }

        $period->update([
            'attachment_path' => null,
            'attachment_name' => null,
            'attachment_mime' => null,
            'attachment_size' => null,
            'attachment_uploaded_at' => null,
            'attachment_uploaded_by' => null,
        ]);

        $period->recordEvent('attachment_deleted', $request->user()?->id, 'Anexo da folha salarial removido.');

        $period->refresh()->load([
            'records.employee.department',
            'records.contract',
            'records.items',
            'events.actor:id,name',
            'branch:id,name,code,is_headquarter',
            'processedBy:id,name',
            'approvedBy:id,name',
            'attachmentUploadedBy:id,name',
            'report.documents.uploadedBy:id,name',
            'report.updatedBy:id,name',
        ])->loadCount('records');

        return $this->success(new PayrollPeriodResource($period), 'Anexo da folha salarial removido.');
    }
}
