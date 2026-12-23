<?php

namespace App\Services\Payroll;

use App\Models\CompanyMonthlyReport;
use App\Models\PayrollInssComparison;
use App\Models\PayrollPeriod;
use App\Models\PayrollPeriodReport;
use App\Models\PayrollRecord;
use App\Models\Tenant;
use App\Models\User;
use App\Scopes\TenantScope;
use App\Services\Attendance\AttendanceReportService;
use App\Services\DocumentStorageService;
use App\Services\Tenant\TenantManager;
use App\Support\EmployeeNameSorter;
use App\Support\PdfDocument;
use App\Support\PdfMergerService;
use Barryvdh\DomPDF\PDF as DomPdfDocument;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use ZipArchive;

class CompanyPayrollDossierService
{
    public const DOSSIER_SECTIONS = [
        'payroll_sheet',
        'payslips',
        'inss_map',
        'irt_map',
        'inss_guide',
        'inss_payment_proof',
        'attendance',
    ];

    public const PERIODICITIES = ['monthly', 'quarterly', 'semiannual', 'annual'];

    public function __construct(
        private readonly PayslipPdfService $payslipPdf,
        private readonly AttendanceReportService $attendanceReport,
        private readonly DocumentStorageService $storage,
        private readonly PdfMergerService $merger,
        private readonly TenantManager $tenantManager,
    ) {}

    /**
     * Resolve start/end dates and localized labels for monthly, quarterly, semiannual, or annual periods.
     *
     * @return array<string, mixed>
     */
    public function resolvePeriodRange(
        string $periodicity,
        int $year,
        ?int $month = null,
        ?int $quarter = null,
        ?int $semester = null,
    ): array {
        $norm = in_array($periodicity, self::PERIODICITIES, true) ? $periodicity : 'monthly';
        $safeYear = max(2000, min(2100, $year));

        if ($norm === 'quarterly') {
            $q = max(1, min(4, $quarter ?? 1));
            $startMonth = (($q - 1) * 3) + 1;
            $start = Carbon::create($safeYear, $startMonth, 1)->startOfDay();
            $end = $start->copy()->addMonths(2)->endOfMonth()->startOfDay();

            return [
                'periodicity' => 'quarterly',
                'year' => $safeYear,
                'month' => null,
                'quarter' => $q,
                'semester' => null,
                'start' => $start,
                'end' => $end,
                'start_date' => $start->toDateString(),
                'end_date' => $end->toDateString(),
                'label' => "{$q}º Trimestre de {$safeYear}",
                'label_zh' => "{$safeYear}年 第{$q}季度",
                'code' => "{$safeYear}-T{$q}",
            ];
        }

        if ($norm === 'semiannual') {
            $s = max(1, min(2, $semester ?? 1));
            $startMonth = $s === 1 ? 1 : 7;
            $start = Carbon::create($safeYear, $startMonth, 1)->startOfDay();
            $end = $start->copy()->addMonths(5)->endOfMonth()->startOfDay();

            return [
                'periodicity' => 'semiannual',
                'year' => $safeYear,
                'month' => null,
                'quarter' => null,
                'semester' => $s,
                'start' => $start,
                'end' => $end,
                'start_date' => $start->toDateString(),
                'end_date' => $end->toDateString(),
                'label' => "{$s}º Semestre de {$safeYear}",
                'label_zh' => "{$safeYear}年 ".($s === 1 ? '上半年' : '下半年'),
                'code' => "{$safeYear}-S{$s}",
            ];
        }

        if ($norm === 'annual') {
            $start = Carbon::create($safeYear, 1, 1)->startOfDay();
            $end = Carbon::create($safeYear, 12, 31)->startOfDay();

            return [
                'periodicity' => 'annual',
                'year' => $safeYear,
                'month' => null,
                'quarter' => null,
                'semester' => null,
                'start' => $start,
                'end' => $end,
                'start_date' => $start->toDateString(),
                'end_date' => $end->toDateString(),
                'label' => "Ano {$safeYear}",
                'label_zh' => "{$safeYear}年度",
                'code' => (string) $safeYear,
            ];
        }

        $m = max(1, min(12, $month ?? (int) now()->month));
        $start = Carbon::create($safeYear, $m, 1)->startOfDay();
        $end = $start->copy()->endOfMonth()->startOfDay();
        $monthPt = ucfirst($start->locale('pt_BR')->translatedFormat('F'));

        return [
            'periodicity' => 'monthly',
            'year' => $safeYear,
            'month' => $m,
            'quarter' => null,
            'semester' => null,
            'start' => $start,
            'end' => $end,
            'start_date' => $start->toDateString(),
            'end_date' => $end->toDateString(),
            'label' => "{$monthPt} de {$safeYear}",
            'label_zh' => "{$safeYear}年{$m}月",
            'code' => sprintf('%04d-%02d', $safeYear, $m),
        ];
    }

    public function findPeriodForTenantMonth(Tenant $tenant, int $year, int $month, ?int $periodId = null): ?PayrollPeriod
    {
        if ($periodId !== null) {
            return PayrollPeriod::withoutGlobalScope(TenantScope::class)
                ->where('tenant_id', $tenant->id)
                ->where('id', $periodId)
                ->first();
        }

        $start = Carbon::create($year, $month, 1)->toDateString();
        $end = Carbon::create($year, $month, 1)->endOfMonth()->toDateString();

        $approvedPeriods = PayrollPeriod::withoutGlobalScope(TenantScope::class)
            ->where('tenant_id', $tenant->id)
            ->whereIn('status', PayrollPeriodReport::REPORTABLE_PERIOD_STATUSES)
            ->whereDate('period_start', '<=', $end)
            ->whereDate('period_end', '>=', $start)
            ->with([
                'report' => fn ($q) => $q->withoutGlobalScope(TenantScope::class),
                'report.documents' => fn ($q) => $q->withoutGlobalScope(TenantScope::class),
            ])
            ->get();

        if ($approvedPeriods->isNotEmpty()) {
            return $approvedPeriods->sortByDesc(function (PayrollPeriod $p): array {
                $report = $p->report;
                if ($report) {
                    $report->setRelation('period', $p);
                }
                $hasProof = ($report?->hasInssPaymentProof() ?? false)
                    || ($report?->isDocumentNotNeeded('inss_payment_proof') ?? false);

                return [
                    $hasProof ? 1 : 0,
                    $report !== null ? 1 : 0,
                    $p->period_end?->timestamp ?? 0,
                    $p->id,
                ];
            })->first();
        }

        return PayrollPeriod::withoutGlobalScope(TenantScope::class)
            ->where('tenant_id', $tenant->id)
            ->whereDate('period_start', '<=', $end)
            ->whereDate('period_end', '>=', $start)
            ->orderByDesc('period_end')
            ->first();
    }

    /**
     * Inspect readiness and compliance blockers for generating a company's complete dossier PDF.
     *
     * @return array<string, mixed>
     */
    public function inspectTenantMonth(Tenant $tenant, int $year, int $month, ?int $periodId = null): array
    {
        return $this->withTenantContext($tenant, function () use ($tenant, $year, $month, $periodId): array {
            $period = $this->findPeriodForTenantMonth($tenant, $year, $month, $periodId);

            $availablePeriods = PayrollPeriod::withoutGlobalScope(TenantScope::class)
                ->where('tenant_id', $tenant->id)
                ->whereIn('status', PayrollPeriodReport::REPORTABLE_PERIOD_STATUSES)
                ->with('report.documents')
                ->orderByDesc('period_end')
                ->limit(24)
                ->get()
                ->map(function (PayrollPeriod $p): array {
                    $pReport = $p->report;
                    if ($pReport) {
                        $pReport->setRelation('period', $p);
                    }

                    return [
                        'id' => $p->id,
                        'name' => $p->displayName(),
                        'status' => $p->status,
                        'period_start' => $p->period_start?->format('Y-m-d'),
                        'period_end' => $p->period_end?->format('Y-m-d'),
                        'has_inss_payment_proof' => (bool) (
                            ($pReport?->hasInssPaymentProof() ?? false)
                            || ($pReport?->isDocumentNotNeeded('inss_payment_proof') ?? false)
                        ),
                        'inss_paid' => (bool) ($pReport?->inss_paid ?? false),
                    ];
                })
                ->values()
                ->all();

            $report = $period?->report()->with(['documents.uploadedBy:id,name', 'updatedBy:id,name'])->first();
            if ($report && $period) {
                $report->setRelation('period', $period);
            }
            $inssProofNotNeeded = $report?->isDocumentNotNeeded('inss_payment_proof') ?? false;
            $hasProof = ($report?->hasInssPaymentProof() ?? false) || $inssProofNotNeeded;
            $isReportable = $period?->isReportable() ?? false;
            $inssPaid = ! ($report?->isFlagNotNeeded('inss_payment_proof', 'paid') ?? false)
                && (bool) ($report?->inss_paid || ($report?->inssPaymentProofDocument()?->is_paid ?? false));
            $inssProofSent = ! $inssProofNotNeeded
                && (bool) ($report?->inss_payment_proof_sent || ($report?->inssPaymentProofDocument()?->is_sent ?? false));

            $blockingReason = null;
            if (! $period) {
                $blockingReason = 'Nenhum período salarial encontrado para esta empresa no mês selecionado.';
            } elseif (! $isReportable) {
                $blockingReason = 'A folha salarial do período selecionado ainda não foi aprovada.';
            } elseif (! $hasProof) {
                $blockingReason = 'Não é possível imprimir o resumo completo sem o comprovativo de pagamento do INSS anexado no relatório da folha.';
            }

            $periodFinancials = $period ? $this->extractPeriodFinancials(
                $period->loadMissing(['records.employee.department', 'records.contract.position', 'records.items.deduction'])
            ) : null;

            return [
                'tenant' => [
                    'id' => $tenant->id,
                    'name' => $tenant->name,
                    'slug' => $tenant->slug,
                    'tax_id' => $tenant->tax_id,
                    'inss_number' => $tenant->inss_number,
                    'currency' => $tenant->currency ?? 'AOA',
                ],
                'period' => $period ? [
                    'id' => $period->id,
                    'name' => $period->displayName(),
                    'period_type' => $period->period_type,
                    'period_start' => $period->period_start?->format('Y-m-d'),
                    'period_end' => $period->period_end?->format('Y-m-d'),
                    'status' => $period->status,
                    'is_reportable' => $isReportable,
                    'is_external' => $period->isExternalHistorical(),
                    'records_count' => $period->records->count(),
                    'employees_count' => $periodFinancials['employees_count'] ?? 0,
                    'total_gross' => $periodFinancials['total_gross'] ?? 0.0,
                    'total_net' => $periodFinancials['total_net'] ?? 0.0,
                    'total_inss' => $periodFinancials['total_inss'] ?? 0.0,
                    'total_irt' => $periodFinancials['total_irt'] ?? 0.0,
                ] : null,
                'has_inss_payment_proof' => $hasProof,
                'inss_paid' => $inssPaid,
                'inss_payment_proof_sent' => $inssProofSent,
                'mandatory_status' => $report?->mandatoryStatus(),
                'can_print' => $blockingReason === null,
                'blocking_reason' => $blockingReason,
                'available_periods' => $availablePeriods,
            ];
        });
    }

    /**
     * Extract financial totals, INSS remittance rows, and IRT tax rows from a loaded period.
     *
     * @param  Collection<int, PayrollRecord>|null  $records
     * @return array<string, mixed>
     */
    public function extractPeriodFinancials(PayrollPeriod $period, ?Collection $records = null): array
    {
        if ($records === null) {
            $records = $period->relationLoaded('records')
                ? $period->records
                : $period->records()->with(['employee.department', 'contract.position', 'items.deduction'])->get();
        }

        $inssRows = [];
        $irtRows = [];

        $totals = [
            'employees_count' => $records->count(),
            'total_base_salary' => 0.0,
            'total_gross' => 0.0,
            'total_inss_base' => 0.0,
            'total_inss_employee' => 0.0,
            'total_inss_employer' => 0.0,
            'total_inss' => 0.0,
            'total_irt_base' => 0.0,
            'total_irt' => 0.0,
            'total_deductions' => 0.0,
            'total_net' => 0.0,
            'total_employer_cost' => 0.0,
        ];

        $sorted = EmployeeNameSorter::sortPayrollRecords($records);

        foreach ($sorted as $record) {
            $items = $record->items;
            $irtItem = $items->firstWhere('code', 'irt');

            $inssData = $this->resolveRecordInssData($record);
            $applyInss = $inssData['apply_inss'];
            $applyIrt = $record->apply_irt !== false;

            $inssEmpAmount = $inssData['employee_inss'];
            $inssEmployerAmount = $inssData['employer_inss'];
            $irtAmount = $applyIrt
                ? ($irtItem
                    ? abs((float) $irtItem->amount)
                    : (float) ($record->total_taxes ?? 0))
                : 0.0;

            $baseSalary = (float) ($record->base_salary ?? 0);
            $gross = (float) ($record->gross_salary ?? 0);
            $inssBase = $inssData['inss_base'];
            $employerInssBase = $inssData['employer_inss_base'];
            $irtBase = $applyIrt ? (float) ($record->irt_taxable_base > 0 ? $record->irt_taxable_base : max(0, $gross - $inssEmpAmount)) : 0.0;
            $deductions = (float) ($record->total_deductions ?? 0);
            $net = (float) ($record->net_salary ?? 0);
            $employerCost = (float) ($record->employer_cost > 0 ? $record->employer_cost : ($gross + $inssEmployerAmount));

            $empRate = $inssData['employee_rate'];
            $employerRate = $inssData['employer_rate'];

            $emp = $record->employee;
            if ($applyInss) {
                $inssRows[] = [
                    'employee_code' => $emp?->employee_code ?? '—',
                    'full_name' => $emp?->full_name ?? '—',
                    'social_security_id' => $emp?->social_security_id ?? '—',
                    'tax_id' => $emp?->tax_id ?? '—',
                    'department' => $emp?->department?->name ?? '—',
                    'position' => $record->contract?->position?->title ?? '—',
                    'inss_base' => round($inssBase, 2),
                    'employee_rate' => round($empRate, 2),
                    'employee_inss' => round($inssEmpAmount, 2),
                    'employer_rate' => round($employerRate, 2),
                    'employer_inss' => round($inssEmployerAmount, 2),
                    'total_inss' => round($inssEmpAmount + $inssEmployerAmount, 2),
                ];
            }

            if ($applyIrt) {
                $irtRows[] = [
                    'employee_code' => $emp?->employee_code ?? '—',
                    'full_name' => $emp?->full_name ?? '—',
                    'tax_id' => $emp?->tax_id ?? '—',
                    'department' => $emp?->department?->name ?? '—',
                    'position' => $record->contract?->position?->title ?? '—',
                    'gross_salary' => round($gross, 2),
                    'employee_inss' => round($inssEmpAmount, 2),
                    'irt_taxable_base' => round($irtBase, 2),
                    'irt_amount' => round($irtAmount, 2),
                    'net_salary' => round($net, 2),
                ];
            }

            $totals['total_base_salary'] += $baseSalary;
            $totals['total_gross'] += $gross;
            $totals['total_inss_base'] += $inssBase;
            $totals['total_inss_employee'] += $inssEmpAmount;
            $totals['total_inss_employer'] += $inssEmployerAmount;
            $totals['total_inss'] += ($inssEmpAmount + $inssEmployerAmount);
            $totals['total_irt_base'] += $irtBase;
            $totals['total_irt'] += $irtAmount;
            $totals['total_deductions'] += $deductions;
            $totals['total_net'] += $net;
            $totals['total_employer_cost'] += $employerCost;
        }

        foreach ($totals as $k => $v) {
            if ($k !== 'employees_count') {
                $totals[$k] = round((float) $v, 2);
            }
        }

        if ($records->isEmpty() && $period->isExternalHistorical() && is_array($period->totals_snapshot)) {
            $snap = $period->totals_snapshot;
            $totals['employees_count'] = (int) ($snap['employee_count'] ?? 0);
            $totals['total_gross'] = round((float) ($snap['total_gross'] ?? 0), 2);
            $totals['total_inss_employee'] = round((float) ($snap['total_inss_employee'] ?? 0), 2);
            $totals['total_inss_employer'] = round((float) ($snap['total_employer_inss'] ?? 0), 2);
            $totals['total_inss'] = round((float) ($snap['total_inss'] ?? ($totals['total_inss_employee'] + $totals['total_inss_employer'])), 2);
            $totals['total_irt'] = round((float) ($snap['total_irt'] ?? 0), 2);
            $totals['total_net'] = round((float) ($snap['total_net'] ?? 0), 2);
            $totals['total_employer_cost'] = round((float) ($snap['total_employer_cost'] ?? $totals['total_gross']), 2);
        }

        return [
            'employees_count' => $totals['employees_count'],
            'totals' => $totals,
            'inss_rows' => $inssRows,
            'irt_rows' => $irtRows,
        ] + $totals;
    }

    /**
     * Build the combined multi-section dossier PDF for one company.
     *
     * @param  array<int, string>  $sections
     * @return array{binary: string, filename: string, period: PayrollPeriod, inss_paid: bool}
     */
    public function buildCompanyDossierPdf(
        Tenant $tenant,
        ?int $periodId,
        int $year,
        int $month,
        array $sections,
        ?string $lang,
        User $actor,
    ): array {
        return $this->withTenantContext($tenant, function () use ($tenant, $periodId, $year, $month, $sections, $lang, $actor): array {
            PdfDocument::ensureExecutionHeadroom(300, '768M');

            $period = $this->findPeriodForTenantMonth($tenant, $year, $month, $periodId);

            if (! $period || ! $period->isReportable()) {
                throw ValidationException::withMessages([
                    'period' => 'A empresa selecionada não possui uma folha salarial aprovada para o período indicado.',
                ]);
            }

            $period->load([
                'tenant',
                'processedBy:id,name',
                'approvedBy:id,name',
                'records' => fn ($q) => $q->withoutGlobalScope(TenantScope::class)->orderBy('id'),
                'records.employee' => fn ($q) => $q->withoutGlobalScope(TenantScope::class)->withTrashed()->with([
                    'department' => fn ($dq) => $dq->withoutGlobalScope(TenantScope::class),
                    'branch' => fn ($bq) => $bq->withoutGlobalScope(TenantScope::class),
                ]),
                'records.contract' => fn ($q) => $q->withoutGlobalScope(TenantScope::class),
                'records.contract.position' => fn ($q) => $q->withoutGlobalScope(TenantScope::class),
                'records.items' => fn ($q) => $q->withoutGlobalScope(TenantScope::class),
                'records.items.deduction' => fn ($q) => $q->withoutGlobalScope(TenantScope::class),
                'report' => fn ($q) => $q->withoutGlobalScope(TenantScope::class),
                'report.documents' => fn ($q) => $q->withoutGlobalScope(TenantScope::class)->orderBy('id'),
                'report.documents.uploadedBy:id,name',
                'report.updatedBy:id,name',
            ]);

            foreach ($period->records as $record) {
                $record->setRelation('period', $period);
                $record->setRelation('tenant', $tenant);
            }

            $report = $period->report;
            if ($report) {
                $report->setRelation('period', $period);
            }
            $inssGuideDoc = $report?->inssGuideDocument();
            $inssProofDoc = $report?->inssPaymentProofDocument();
            $inssProofNotNeeded = $report?->isDocumentNotNeeded('inss_payment_proof') ?? false;
            if (! $inssProofDoc && ! $inssProofNotNeeded) {
                throw ValidationException::withMessages([
                    'inss_payment_proof' => 'Não é possível imprimir o resumo completo sem o comprovativo de pagamento do INSS enviado no relatório da folha salarial.',
                ]);
            }

            $normalizedSections = collect($sections)
                ->filter(fn ($s) => in_array($s, self::DOSSIER_SECTIONS, true))
                ->values()
                ->all();

            if ($normalizedSections === []) {
                $normalizedSections = self::DOSSIER_SECTIONS;
            }

            $financials = $this->extractPeriodFinancials($period);
            $mandatoryStatus = $report ? $report->mandatoryStatus() : [];
            $inssPaidNotNeeded = (bool) ($mandatoryStatus['inss_paid_not_needed'] ?? false);
            $inssProofSentNotNeeded = (bool) ($mandatoryStatus['inss_payment_proof_not_needed'] ?? false);
            $inssGuideSent = (bool) (($report?->inss_guide_sent ?? false) || ($inssGuideDoc?->is_sent ?? false));
            $inssGuidePaid = (bool) (($inssGuideDoc?->is_paid ?? false) || ($report?->inss_paid ?? false));
            $inssPaid = ! $inssPaidNotNeeded && (bool) (($report?->inss_paid ?? false) || ($inssProofDoc?->is_paid ?? false));
            $inssProofSent = ! $inssProofSentNotNeeded && (bool) (($report?->inss_payment_proof_sent ?? false) || ($inssProofDoc?->is_sent ?? false));
            $operatorName = $actor->name ?: 'Sistema';

            $chunks = [];

            // 1. Cover & Compliance Executive Sheet
            $chunks[] = PdfDocument::make(
                view: 'pdf.company-dossier-cover',
                data: [
                    'tenant' => $tenant,
                    'period' => $period,
                    'report' => $report,
                    'mandatoryStatus' => $mandatoryStatus,
                    'financials' => $financials,
                    'sections' => $normalizedSections,
                    'inssPaid' => $inssPaid,
                    'inssPaidNotNeeded' => $inssPaidNotNeeded,
                    'inssProofSent' => $inssProofSent,
                    'inssProofSentNotNeeded' => $inssProofSentNotNeeded,
                    'inssProofDoc' => $inssProofDoc,
                    'operatorName' => $operatorName,
                ],
                paper: 'a4',
                orientation: 'portrait',
                lang: $lang,
            )->output();

            // Historical single complete report PDF: return cover + uploaded complete PDF directly
            if ($period->records->isEmpty() && $report?->completeReportDocument() !== null) {
                $completePdf = $this->extractUploadedPdfBinary($report, 'complete_report');
                if ($completePdf !== null) {
                    $chunks[] = $completePdf;
                    $mergedBinary = $this->merger->merge($chunks);
                    $ym = $period->period_start?->format('Y-m') ?? sprintf('%04d-%02d', $year, $month);
                    $slug = preg_replace('/[^a-z0-9-]+/i', '-', strtolower($tenant->slug ?: "empresa-{$tenant->id}"));

                    return [
                        'binary' => $mergedBinary,
                        'filename' => "resumo-completo-{$slug}-{$ym}.pdf",
                        'period' => $period,
                        'inss_paid' => $inssPaid,
                    ];
                }
            }

            // 2. Payroll Sheet (Landscape)
            if (in_array('payroll_sheet', $normalizedSections, true)) {
                if ($period->records->isEmpty()) {
                    $uploadedSheet = $this->extractUploadedPdfBinary($report, 'payroll_sheet');
                    if ($uploadedSheet !== null) {
                        $chunks[] = $uploadedSheet;
                    }
                } else {
                    $chunks[] = $this->payslipPdf->renderPeriod($period, $lang)->output();
                }
            }

            // 3. Employee Payslips (Portrait, mirrored — push chunks directly to avoid double-merge timeouts)
            if (in_array('payslips', $normalizedSections, true)) {
                if ($period->records->isNotEmpty()) {
                    $sortedRecords = EmployeeNameSorter::sortPayrollRecords($period->records);
                    foreach ($this->payslipPdf->renderBulkChunks($sortedRecords, $lang) as $payslipChunk) {
                        $chunks[] = $payslipChunk;
                    }
                } else {
                    $uploadedPayslips = $this->extractUploadedPdfBinary($report, 'payslips_summary_pdf');
                    if ($uploadedPayslips !== null) {
                        $chunks[] = $uploadedPayslips;
                    }
                }
            }

            // 4. INSS Map (Landscape)
            if (in_array('inss_map', $normalizedSections, true) && ! ($period->records->isEmpty() && $report?->completeReportDocument() !== null)) {
                $chunks[] = PdfDocument::make(
                    view: 'pdf.inss-map',
                    data: [
                        'tenant' => $tenant,
                        'period' => $period,
                        'rows' => $financials['inss_rows'],
                        'totals' => $financials['totals'],
                        'inssPaid' => $inssPaid,
                        'inssProofSent' => $inssProofSent,
                        'operatorName' => $operatorName,
                    ],
                    paper: 'a4',
                    orientation: 'landscape',
                    lang: $lang,
                )->output();
            }

            // 5. IRT Map (Landscape)
            if (in_array('irt_map', $normalizedSections, true) && ! ($period->records->isEmpty() && $report?->completeReportDocument() !== null)) {
                $chunks[] = PdfDocument::make(
                    view: 'pdf.irt-map',
                    data: [
                        'tenant' => $tenant,
                        'period' => $period,
                        'rows' => $financials['irt_rows'],
                        'totals' => $financials['totals'],
                        'operatorName' => $operatorName,
                    ],
                    paper: 'a4',
                    orientation: 'landscape',
                    lang: $lang,
                )->output();
            }

            // 6. INSS Payment Guide (Guia de Pagamento do INSS — Cover + Embedded image or appended PDF)
            $includeInssGuide = in_array('inss_guide', $normalizedSections, true)
                || in_array('inss_payment_proof', $normalizedSections, true);
            if ($includeInssGuide && $inssGuideDoc !== null) {
                $this->appendUploadedDocumentSection(
                    chunks: $chunks,
                    tenant: $tenant,
                    period: $period,
                    document: $inssGuideDoc,
                    docTitle: 'GUIA DE PAGAMENTO INSS',
                    docTitleZh: '社保缴费单',
                    isPaid: $inssGuidePaid,
                    isSent: $inssGuideSent,
                    operatorName: $operatorName,
                    lang: $lang,
                );
            }

            // 7. INSS Payment Proof (Comprovativo de Pagamento do INSS — Cover + Embedded image or appended PDF)
            if (
                in_array('inss_payment_proof', $normalizedSections, true)
                && $inssProofDoc !== null
                && $inssProofDoc->id !== $inssGuideDoc?->id
            ) {
                $this->appendUploadedDocumentSection(
                    chunks: $chunks,
                    tenant: $tenant,
                    period: $period,
                    document: $inssProofDoc,
                    docTitle: 'COMPROVATIVO DE PAGAMENTO INSS',
                    docTitleZh: '社保付款凭证',
                    isPaid: $inssPaid,
                    isSent: $inssProofSent,
                    operatorName: $operatorName,
                    lang: $lang,
                );
            }

            // 7. Attendance Report (Landscape)
            if (in_array('attendance', $normalizedSections, true)) {
                $uploadedAttendance = $period->records->isEmpty()
                    ? $this->extractUploadedPdfBinary($report, 'attendance_report')
                    : null;

                if ($uploadedAttendance !== null) {
                    $chunks[] = $uploadedAttendance;
                } elseif (! ($period->records->isEmpty() && $report?->completeReportDocument() !== null)) {
                    $attendanceData = $this->buildTenantAttendanceReport($tenant, $period);
                    $chunks[] = PdfDocument::make(
                        view: 'pdf.attendance-report',
                        data: [
                            'report' => $attendanceData,
                            'operatorName' => $operatorName,
                            'isSingleEmployee' => false,
                        ],
                        paper: 'a4',
                        orientation: 'landscape',
                        lang: $lang,
                    )->output();
                }
            }

            $mergedBinary = $this->merger->merge($chunks);
            $ym = $period->period_start?->format('Y-m') ?? sprintf('%04d-%02d', $year, $month);
            $slug = preg_replace('/[^a-z0-9-]+/i', '-', strtolower($tenant->slug ?: "empresa-{$tenant->id}"));

            return [
                'binary' => $mergedBinary,
                'filename' => "resumo-completo-{$slug}-{$ym}.pdf",
                'period' => $period,
                'inss_paid' => $inssPaid,
            ];
        });
    }

    /**
     * Generate a ZIP archive containing one complete dossier PDF per eligible company for the chosen month.
     *
     * @param  Collection<int, Tenant>  $tenants
     * @param  array<int, string>  $sections
     * @return array{path: string, filename: string, included_count: int, skipped: array<int, array<string, mixed>>}
     */
    public function buildBulkSingularZip(
        Collection $tenants,
        int $year,
        int $month,
        array $sections,
        ?string $lang,
        User $actor,
    ): array {
        PdfDocument::ensureExecutionHeadroom(600, '768M');

        $range = $this->resolvePeriodRange('monthly', $year, $month);
        $ym = $range['code'];

        $tmpZip = tempnam(sys_get_temp_dir(), 'hrms_bulk_zip_');
        if ($tmpZip === false) {
            throw new RuntimeException('Não foi possível criar o ficheiro ZIP temporário.');
        }
        $zipPath = $tmpZip.'.zip';
        @unlink($tmpZip);

        $zip = new ZipArchive;
        if ($zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('Não foi possível inicializar o arquivo ZIP.');
        }

        $included = 0;
        $skipped = [];
        $usedFilenames = [];
        $zipOpen = true;

        try {
            foreach ($tenants as $tenant) {
                $inspection = $this->inspectTenantMonth($tenant, $year, $month);
                if (! $inspection['can_print']) {
                    $skipped[] = [
                        'tenant_id' => $tenant->id,
                        'tenant_name' => $tenant->name,
                        'tax_id' => $tenant->tax_id,
                        'reason' => $inspection['blocking_reason'],
                    ];
                    continue;
                }

                try {
                    $result = $this->buildCompanyDossierPdf(
                        tenant: $tenant,
                        periodId: $inspection['period']['id'],
                        year: $year,
                        month: $month,
                        sections: $sections,
                        lang: $lang,
                        actor: $actor,
                    );

                    $entryName = $result['filename'];
                    if (isset($usedFilenames[$entryName])) {
                        $usedFilenames[$entryName]++;
                        $entryName = str_replace('.pdf', "-{$tenant->id}.pdf", $entryName);
                    } else {
                        $usedFilenames[$entryName] = 1;
                    }

                    $zip->addFromString($entryName, $result['binary']);
                    $included++;
                } catch (\Throwable $e) {
                    $skipped[] = [
                        'tenant_id' => $tenant->id,
                        'tenant_name' => $tenant->name,
                        'tax_id' => $tenant->tax_id,
                        'reason' => $e->getMessage(),
                    ];
                }
            }

            if ($included === 0) {
                $zip->close();
                $zipOpen = false;
                @unlink($zipPath);

                $details = collect($skipped)
                    ->take(3)
                    ->map(fn ($s) => "{$s['tenant_name']}: {$s['reason']}")
                    ->implode(' | ');

                throw ValidationException::withMessages([
                    'tenants' => 'Nenhuma empresa está apta para gerar o relatório no mês selecionado (verifique se as folhas estão aprovadas e com comprovativo do INSS).'.($details !== '' ? " {$details}" : ''),
                ]);
            }

            // Include batch index summary PDF inside the ZIP
            $overview = $this->buildOverview($tenants, $range);
            $indexPdf = $this->renderGeneralSummaryPdf(
                overview: $overview,
                scopeLabel: count($tenants) === 1 ? $tenants->first()->name : "Lote de {$tenants->count()} empresas",
                lang: $lang,
                actor: $actor,
                skippedCompanies: $skipped,
            )->output();
            $zip->addFromString("00-indice-resumo-geral-{$ym}.pdf", $indexPdf);

            $zip->close();
            $zipOpen = false;
        } catch (\Throwable $e) {
            if ($zipOpen) {
                try {
                    $zip->close();
                } catch (\Throwable) {
                    // ignore cleanup close errors
                }
            }
            if (file_exists($zipPath)) {
                @unlink($zipPath);
            }
            throw $e;
        }

        return [
            'path' => $zipPath,
            'filename' => "relatorios-empresas-{$ym}.zip",
            'included_count' => $included,
            'skipped' => $skipped,
        ];
    }

    /**
     * Build consolidated multi-company (or single-company) compliance & financial overview for a periodicity.
     *
     * @param  Collection<int, Tenant>  $tenants
     * @param  array<string, mixed>  $range
     * @return array<string, mixed>
     */
    public function buildOverview(Collection $tenants, array $range): array
    {
        $tenantIds = $tenants->pluck('id')->all();

        $periods = empty($tenantIds)
            ? collect()
            : PayrollPeriod::withoutGlobalScope(TenantScope::class)
                ->whereIn('tenant_id', $tenantIds)
                ->whereIn('status', PayrollPeriodReport::REPORTABLE_PERIOD_STATUSES)
                ->whereDate('period_start', '<=', $range['end_date'])
                ->whereDate('period_end', '>=', $range['start_date'])
                ->with([
                    'tenant',
                    'records' => fn ($q) => $q->withoutGlobalScope(TenantScope::class),
                    'records.employee' => fn ($q) => $q->withoutGlobalScope(TenantScope::class),
                    'records.employee.department' => fn ($q) => $q->withoutGlobalScope(TenantScope::class),
                    'records.contract' => fn ($q) => $q->withoutGlobalScope(TenantScope::class),
                    'records.contract.position' => fn ($q) => $q->withoutGlobalScope(TenantScope::class),
                    'records.items' => fn ($q) => $q->withoutGlobalScope(TenantScope::class),
                    'records.items.deduction' => fn ($q) => $q->withoutGlobalScope(TenantScope::class),
                    'report' => fn ($q) => $q->withoutGlobalScope(TenantScope::class),
                    'report.documents' => fn ($q) => $q->withoutGlobalScope(TenantScope::class),
                ])
                ->orderBy('period_start')
                ->orderBy('id')
                ->get();

        $periodsByTenant = $periods->groupBy('tenant_id');
        $monthlyReportsByTenant = ($range['periodicity'] === 'monthly' && ! empty($tenantIds) && ! empty($range['month']))
            ? CompanyMonthlyReport::query()
                ->whereIn('tenant_id', $tenantIds)
                ->where('year', (int) $range['year'])
                ->where('month', (int) $range['month'])
                ->get()
                ->keyBy('tenant_id')
            : collect();
        $inssComparisonsByTenant = ($range['periodicity'] === 'monthly' && ! empty($tenantIds) && ! empty($range['month']))
            ? PayrollInssComparison::withoutGlobalScope(TenantScope::class)
                ->whereIn('tenant_id', $tenantIds)
                ->where('year', (int) $range['year'])
                ->where('month', (int) $range['month'])
                ->orderByDesc('compared_at')
                ->orderByDesc('id')
                ->get()
                ->unique('tenant_id')
                ->keyBy('tenant_id')
            : collect();
        $companies = [];
        $periodRows = [];
        $monthlyTimeline = [];

        $grand = [
            'companies_total' => $tenants->count(),
            'companies_with_approved_payroll' => 0,
            'companies_ready_for_dossier' => 0,
            'periods_count' => 0,
            'reports_complete_count' => 0,
            'inss_paid_periods_count' => 0,
            'inss_proof_attached_count' => 0,
            'employees_count' => 0,
            'total_gross' => 0.0,
            'total_inss_employee' => 0.0,
            'total_inss_employer' => 0.0,
            'total_inss' => 0.0,
            'total_irt' => 0.0,
            'total_deductions' => 0.0,
            'total_net' => 0.0,
            'total_employer_cost' => 0.0,
        ];

        foreach ($tenants as $tenant) {
            $tPeriods = $periodsByTenant->get($tenant->id, collect());
            $cGross = 0.0;
            $cInssEmp = 0.0;
            $cInssEmployer = 0.0;
            $cInss = 0.0;
            $cIrt = 0.0;
            $cDeductions = 0.0;
            $cNet = 0.0;
            $cEmployerCost = 0.0;
            $cEmployees = 0;

            $completePeriods = 0;
            $inssPaidPeriods = 0;
            $inssGuideSentPeriods = 0;
            $inssProofSentPeriods = 0;
            $inssProofAttachedPeriods = 0;
            $payslipsSentPeriods = 0;
            $payrollSheetSentPeriods = 0;
            $inssGuideNotNeededPeriods = 0;
            $inssProofSentNotNeededPeriods = 0;
            $inssPaidNotNeededPeriods = 0;
            $payslipsNotNeededPeriods = 0;
            $payrollSheetNotNeededPeriods = 0;
            $docsTotal = 0;
            $companyPeriodDetails = [];

            foreach ($tPeriods as $p) {
                $fin = $this->extractPeriodFinancials($p);
                $report = $p->report;
                if ($report) {
                    $report->setRelation('period', $p);
                }
                $mandatory = $report?->mandatoryStatus();

                $inssGuideSent = (bool) ($mandatory['inss_guide']['is_sent'] ?? false);
                $inssGuideNotNeeded = (bool) ($mandatory['inss_guide']['sent_not_needed'] ?? false);
                $inssProofAttached = (bool) ($mandatory['has_inss_payment_proof'] ?? false);
                $inssProofSent = (bool) ($mandatory['inss_payment_proof']['is_sent'] ?? false);
                $inssProofSentNotNeeded = (bool) ($mandatory['inss_payment_proof']['sent_not_needed'] ?? false);
                $inssPaid = (bool) ($mandatory['inss_paid'] ?? false);
                $inssPaidNotNeeded = (bool) ($mandatory['inss_paid_not_needed'] ?? false);
                $payslipsSent = (bool) ($mandatory['payslips_summary_pdf']['is_sent'] ?? false);
                $payslipsNotNeeded = (bool) ($mandatory['payslips_summary_pdf']['sent_not_needed'] ?? false);
                $payrollSheetSent = (bool) ($mandatory['payroll_sheet']['is_sent'] ?? false);
                $payrollSheetNotNeeded = (bool) ($mandatory['payroll_sheet']['sent_not_needed'] ?? false);
                $isComplete = (bool) ($mandatory['is_summary_complete'] ?? false);
                $docsCount = $report ? $report->documents->count() : 0;

                if ($inssGuideSent) {
                    $inssGuideSentPeriods++;
                }
                if ($inssGuideNotNeeded) {
                    $inssGuideNotNeededPeriods++;
                }
                if ($inssProofAttached) {
                    $inssProofAttachedPeriods++;
                }
                if ($inssProofSent) {
                    $inssProofSentPeriods++;
                }
                if ($inssProofSentNotNeeded) {
                    $inssProofSentNotNeededPeriods++;
                }
                if ($inssPaid) {
                    $inssPaidPeriods++;
                }
                if ($inssPaidNotNeeded) {
                    $inssPaidNotNeededPeriods++;
                }
                if ($payslipsSent) {
                    $payslipsSentPeriods++;
                }
                if ($payslipsNotNeeded) {
                    $payslipsNotNeededPeriods++;
                }
                if ($payrollSheetSent) {
                    $payrollSheetSentPeriods++;
                }
                if ($payrollSheetNotNeeded) {
                    $payrollSheetNotNeededPeriods++;
                }
                if ($isComplete) {
                    $completePeriods++;
                }
                $docsTotal += $docsCount;

                $cGross += $fin['total_gross'];
                $cInssEmp += $fin['total_inss_employee'];
                $cInssEmployer += $fin['total_inss_employer'];
                $cInss += $fin['total_inss'];
                $cIrt += $fin['total_irt'];
                $cDeductions += $fin['total_deductions'];
                $cNet += $fin['total_net'];
                $cEmployerCost += $fin['total_employer_cost'];
                $cEmployees = max($cEmployees, $fin['employees_count']);

                $periodEntry = [
                    'period_id' => $p->id,
                    'tenant_id' => $tenant->id,
                    'tenant_name' => $tenant->name,
                    'tenant_tax_id' => $tenant->tax_id,
                    'period_name' => $p->displayName(),
                    'period_type' => $p->period_type,
                    'period_start' => $p->period_start?->format('Y-m-d'),
                    'period_end' => $p->period_end?->format('Y-m-d'),
                    'month_key' => $p->period_start?->format('Y-m') ?? '',
                    'status' => $p->status,
                    'employees_count' => $fin['employees_count'],
                    'total_gross' => $fin['total_gross'],
                    'total_inss_employee' => $fin['total_inss_employee'],
                    'total_inss_employer' => $fin['total_inss_employer'],
                    'total_inss' => $fin['total_inss'],
                    'total_irt' => $fin['total_irt'],
                    'total_deductions' => $fin['total_deductions'],
                    'total_net' => $fin['total_net'],
                    'total_employer_cost' => $fin['total_employer_cost'],
                    'inss_guide_sent' => $inssGuideSent,
                    'inss_guide_not_needed' => $inssGuideNotNeeded,
                    'inss_payment_proof_attached' => $inssProofAttached,
                    'inss_payment_proof_sent' => $inssProofSent,
                    'inss_payment_proof_sent_not_needed' => $inssProofSentNotNeeded,
                    'inss_paid' => $inssPaid,
                    'inss_paid_not_needed' => $inssPaidNotNeeded,
                    'payslips_summary_sent' => $payslipsSent,
                    'payslips_summary_not_needed' => $payslipsNotNeeded,
                    'payroll_sheet_sent' => $payrollSheetSent,
                    'payroll_sheet_not_needed' => $payrollSheetNotNeeded,
                    'is_summary_complete' => $isComplete,
                    'documents_count' => $docsCount,
                ];

                $companyPeriodDetails[] = $periodEntry;
                $periodRows[] = $periodEntry;

                $monthKey = $periodEntry['month_key'];
                if ($monthKey !== '') {
                    if (! isset($monthlyTimeline[$monthKey])) {
                        $monthlyTimeline[$monthKey] = [
                            'month' => $monthKey,
                            'periods_count' => 0,
                            'employees_count' => 0,
                            'total_gross' => 0.0,
                            'total_inss' => 0.0,
                            'total_irt' => 0.0,
                            'total_net' => 0.0,
                            'inss_paid_count' => 0,
                            'complete_count' => 0,
                        ];
                    }
                    $monthlyTimeline[$monthKey]['periods_count']++;
                    $monthlyTimeline[$monthKey]['employees_count'] += $fin['employees_count'];
                    $monthlyTimeline[$monthKey]['total_gross'] = round($monthlyTimeline[$monthKey]['total_gross'] + $fin['total_gross'], 2);
                    $monthlyTimeline[$monthKey]['total_inss'] = round($monthlyTimeline[$monthKey]['total_inss'] + $fin['total_inss'], 2);
                    $monthlyTimeline[$monthKey]['total_irt'] = round($monthlyTimeline[$monthKey]['total_irt'] + $fin['total_irt'], 2);
                    $monthlyTimeline[$monthKey]['total_net'] = round($monthlyTimeline[$monthKey]['total_net'] + $fin['total_net'], 2);
                    if ($inssPaid) {
                        $monthlyTimeline[$monthKey]['inss_paid_count']++;
                    }
                    if ($isComplete) {
                        $monthlyTimeline[$monthKey]['complete_count']++;
                    }
                }
            }

            $pCount = $tPeriods->count();
            $hasApproved = $pCount > 0;
            $latestPeriod = $tPeriods->sortByDesc('period_end')->first();
            $latestReport = $latestPeriod?->report;
            $readyForDossier = $hasApproved && ($inssProofAttachedPeriods > 0);
            /** @var CompanyMonthlyReport|null $monthlyReport */
            $monthlyReport = $monthlyReportsByTenant->get($tenant->id);
            /** @var PayrollInssComparison|null $inssComparison */
            $inssComparison = $inssComparisonsByTenant->get($tenant->id);

            $allDocsSent = $hasApproved
                && $inssGuideSentPeriods === $pCount
                && $inssProofSentPeriods === $pCount
                && $payslipsSentPeriods === $pCount
                && $payrollSheetSentPeriods === $pCount;
            $anyDocsSent = $inssGuideSentPeriods > 0
                || $inssProofSentPeriods > 0
                || $inssProofAttachedPeriods > 0
                || $inssPaidPeriods > 0
                || $payslipsSentPeriods > 0
                || $payrollSheetSentPeriods > 0
                || $docsTotal > 0;

            $computedApprovalStatus = $allDocsSent
                ? CompanyMonthlyReport::APPROVAL_AUTHORIZED
                : ($anyDocsSent ? CompanyMonthlyReport::APPROVAL_PENDING : CompanyMonthlyReport::APPROVAL_NO);
            $effectiveApprovalStatus = ($monthlyReport && $monthlyReport->approval_status_manual && $monthlyReport->approval_status)
                ? $monthlyReport->approval_status
                : $computedApprovalStatus;

            if ($hasApproved) {
                $grand['companies_with_approved_payroll']++;
            }
            if ($readyForDossier) {
                $grand['companies_ready_for_dossier']++;
            }

            $grand['periods_count'] += $pCount;
            $grand['reports_complete_count'] += $completePeriods;
            $grand['inss_paid_periods_count'] += $inssPaidPeriods;
            $grand['inss_proof_attached_count'] += $inssProofAttachedPeriods;
            $grand['employees_count'] += $cEmployees;
            $grand['total_gross'] = round($grand['total_gross'] + $cGross, 2);
            $grand['total_inss_employee'] = round($grand['total_inss_employee'] + $cInssEmp, 2);
            $grand['total_inss_employer'] = round($grand['total_inss_employer'] + $cInssEmployer, 2);
            $grand['total_inss'] = round($grand['total_inss'] + $cInss, 2);
            $grand['total_irt'] = round($grand['total_irt'] + $cIrt, 2);
            $grand['total_deductions'] = round($grand['total_deductions'] + $cDeductions, 2);
            $grand['total_net'] = round($grand['total_net'] + $cNet, 2);
            $grand['total_employer_cost'] = round($grand['total_employer_cost'] + $cEmployerCost, 2);

            $companies[] = [
                'tenant_id' => $tenant->id,
                'name' => $tenant->name,
                'slug' => $tenant->slug,
                'status' => $tenant->status,
                'tax_id' => $tenant->tax_id,
                'inss_number' => $tenant->inss_number,
                'currency' => $tenant->currency ?? 'AOA',
                'periods_count' => $pCount,
                'has_approved_payroll' => $hasApproved,
                'ready_for_dossier' => $readyForDossier,
                'latest_period_id' => $latestPeriod?->id,
                'latest_period_name' => $latestPeriod?->displayName(),
                'latest_report_id' => $latestReport?->id,
                'employees_count' => $cEmployees,
                'total_gross' => round($cGross, 2),
                'total_inss_employee' => round($cInssEmp, 2),
                'total_inss_employer' => round($cInssEmployer, 2),
                'total_inss' => round($cInss, 2),
                'total_irt' => round($cIrt, 2),
                'total_deductions' => round($cDeductions, 2),
                'total_net' => round($cNet, 2),
                'total_employer_cost' => round($cEmployerCost, 2),
                'documents_count' => $docsTotal,
                'compliance' => [
                    'inss_guide_sent' => $hasApproved && $inssGuideSentPeriods === $pCount,
                    'inss_guide_not_needed' => $hasApproved && $inssGuideNotNeededPeriods === $pCount,
                    'inss_payment_proof_attached' => $hasApproved && $inssProofAttachedPeriods > 0,
                    'inss_payment_proof_sent' => $hasApproved && $inssProofSentPeriods === $pCount,
                    'inss_payment_proof_sent_not_needed' => $hasApproved && $inssProofSentNotNeededPeriods === $pCount,
                    'inss_paid' => $hasApproved && $inssPaidPeriods === $pCount,
                    'inss_paid_not_needed' => $hasApproved && $inssPaidNotNeededPeriods === $pCount,
                    'payslips_summary_sent' => $hasApproved && $payslipsSentPeriods === $pCount,
                    'payslips_summary_not_needed' => $hasApproved && $payslipsNotNeededPeriods === $pCount,
                    'payroll_sheet_sent' => $hasApproved && $payrollSheetSentPeriods === $pCount,
                    'payroll_sheet_not_needed' => $hasApproved && $payrollSheetNotNeededPeriods === $pCount,
                    'is_summary_complete' => $hasApproved && $completePeriods === $pCount,
                    'counts' => [
                        'inss_guide_sent' => $inssGuideSentPeriods,
                        'inss_payment_proof_attached' => $inssProofAttachedPeriods,
                        'inss_payment_proof_sent' => $inssProofSentPeriods,
                        'inss_paid' => $inssPaidPeriods,
                        'payslips_summary_sent' => $payslipsSentPeriods,
                        'payroll_sheet_sent' => $payrollSheetSentPeriods,
                        'complete' => $completePeriods,
                    ],
                ],
                'periods' => $companyPeriodDetails,
                'service_type' => $tenant->service_type,
                'monthly_report' => [
                    'status' => $monthlyReport?->status ?? CompanyMonthlyReport::STATUS_IN_PROGRESS,
                    'approval_status' => $effectiveApprovalStatus,
                    'computed_approval_status' => $computedApprovalStatus,
                    'approval_status_manual' => (bool) ($monthlyReport?->approval_status_manual ?? false),
                    'observation' => $monthlyReport?->observation ?? '',
                    'situation' => $monthlyReport?->situation ?? '',
                    'updated_at' => $monthlyReport?->updated_at?->toIso8601String(),
                ],
                'inss_comparison' => $inssComparison ? [
                    'pdf_total_inss' => (float) $inssComparison->pdf_total_inss,
                    'system_total_inss' => (float) $inssComparison->system_total_inss,
                    'is_equal' => abs((float) $inssComparison->pdf_total_inss - round($cInss, 2)) < 0.01,
                    'difference' => round(round($cInss, 2) - (float) $inssComparison->pdf_total_inss, 2),
                    'aligned' => (bool) $inssComparison->aligned,
                    'total_issues' => (int) $inssComparison->total_issues,
                    'pdf_url' => $inssComparison->pdf_url,
                    'pdf_filename' => $inssComparison->pdf_filename,
                    'compared_at' => $inssComparison->compared_at?->toIso8601String(),
                ] : null,
            ];
        }

        ksort($monthlyTimeline);

        return [
            'range' => [
                'periodicity' => $range['periodicity'],
                'year' => $range['year'],
                'month' => $range['month'],
                'quarter' => $range['quarter'],
                'semester' => $range['semester'],
                'start_date' => $range['start_date'],
                'end_date' => $range['end_date'],
                'label' => $range['label'],
                'label_zh' => $range['label_zh'],
                'code' => $range['code'],
            ],
            'totals' => $grand,
            'companies' => $companies,
            'period_rows' => $periodRows,
            'monthly_timeline' => array_values($monthlyTimeline),
        ];
    }

    /**
     * Render general or single-company summary PDF across any periodicity.
     *
     * @param  array<string, mixed>  $overview
     * @param  array<int, array<string, mixed>>  $skippedCompanies
     */
    public function renderGeneralSummaryPdf(
        array $overview,
        string $scopeLabel,
        ?string $lang,
        User $actor,
        array $skippedCompanies = [],
    ): DomPdfDocument {
        return PdfDocument::make(
            view: 'pdf.companies-general-summary',
            data: [
                'overview' => $overview,
                'scopeLabel' => $scopeLabel,
                'skippedCompanies' => $skippedCompanies,
                'operatorName' => $actor->name ?: 'Sistema',
            ],
            paper: 'a4',
            orientation: 'landscape',
            lang: $lang,
        );
    }

    /**
     * Upsert monthly status/observation/situation entries for accessible companies.
     *
     * @param  array<int, array{tenant_id: int, status: string, observation?: ?string, situation?: ?string}>  $entries
     * @return Collection<int, CompanyMonthlyReport>
     */
    public function upsertMonthlyCompanyReports(
        Collection $accessibleTenants,
        int $year,
        int $month,
        array $entries,
        User $actor,
    ): Collection {
        $accessibleIds = $accessibleTenants->pluck('id')->flip();

        return DB::transaction(function () use ($accessibleIds, $year, $month, $entries, $actor): Collection {
            $saved = collect();
            foreach ($entries as $entry) {
                $tenantId = (int) $entry['tenant_id'];
                if (! $accessibleIds->has($tenantId)) {
                    abort(403, 'Sem acesso a uma das empresas selecionadas.');
                }

                $payload = [
                    'status' => (string) $entry['status'],
                    'observation' => isset($entry['observation']) && trim((string) $entry['observation']) !== ''
                        ? trim((string) $entry['observation'])
                        : null,
                    'situation' => isset($entry['situation']) && trim((string) $entry['situation']) !== ''
                        ? trim((string) $entry['situation'])
                        : null,
                    'updated_by' => $actor->id,
                ];
                if (array_key_exists('approval_status', $entry) && $entry['approval_status'] !== null) {
                    $payload['approval_status'] = (string) $entry['approval_status'];
                }
                if (array_key_exists('approval_status_manual', $entry)) {
                    $payload['approval_status_manual'] = (bool) $entry['approval_status_manual'];
                }

                $record = CompanyMonthlyReport::query()->updateOrCreate(
                    [
                        'tenant_id' => $tenantId,
                        'year' => $year,
                        'month' => $month,
                    ],
                    $payload,
                );
                $saved->put($tenantId, $record);
            }

            return $saved;
        });
    }

    /**
     * Render editable monthly companies status/observation/situation PDF.
     *
     * @param  Collection<int, Tenant>  $tenants
     */
    public function renderMonthlyCompaniesPdf(
        Collection $tenants,
        int $year,
        int $month,
        string $scopeLabel,
        ?string $lang,
        User $actor,
    ): DomPdfDocument {
        $range = $this->resolvePeriodRange('monthly', $year, $month);
        $overview = $this->buildOverview($tenants, $range);
        $overviewByTenant = collect($overview['companies'] ?? [])->keyBy('tenant_id');
        $reportDate = now()->format('d/m/Y');

        $counts = [
            'total' => $tenants->count(),
            'ok' => 0,
            'andamento' => 0,
            'cancelado' => 0,
        ];

        $inssSummary = [
            'total_system_inss' => 0.0,
            'total_pdf_inss' => 0.0,
            'companies_with_pdf' => 0,
            'equal_count' => 0,
            'diff_count' => 0,
        ];

        $rows = $tenants->map(function (Tenant $tenant) use ($overviewByTenant, &$counts, &$inssSummary, $reportDate): array {
            $companyData = $overviewByTenant->get($tenant->id);
            $monthly = $companyData['monthly_report'] ?? [];
            $status = $monthly['status'] ?? CompanyMonthlyReport::STATUS_IN_PROGRESS;
            if (isset($counts[$status])) {
                $counts[$status]++;
            } else {
                $counts['andamento']++;
            }

            $systemInss = (float) ($companyData['total_inss'] ?? 0);
            $inssComp = $companyData['inss_comparison'] ?? null;
            $pdfInss = $inssComp !== null ? (float) $inssComp['pdf_total_inss'] : null;
            $isEqual = $inssComp !== null ? (bool) $inssComp['is_equal'] : null;
            $diff = $inssComp !== null ? (float) $inssComp['difference'] : null;

            $inssSummary['total_system_inss'] = round($inssSummary['total_system_inss'] + $systemInss, 2);
            if ($pdfInss !== null) {
                $inssSummary['total_pdf_inss'] = round($inssSummary['total_pdf_inss'] + $pdfInss, 2);
                $inssSummary['companies_with_pdf']++;
                if ($isEqual) {
                    $inssSummary['equal_count']++;
                } else {
                    $inssSummary['diff_count']++;
                }
            }

            return [
                'tenant_id' => $tenant->id,
                'name' => $tenant->name,
                'tax_id' => $tenant->tax_id,
                'company_status' => $tenant->status,
                'service_provided' => Tenant::SERVICE_TYPES[$tenant->service_type] ?? 'Serviço de Recursos humanos - Mensal',
                'status' => $status,
                'approval_status' => $monthly['approval_status'] ?? CompanyMonthlyReport::APPROVAL_NO,
                'observation' => $monthly['observation'] ?? '',
                'situation' => $monthly['situation'] ?? '',
                'system_total_inss' => $systemInss,
                'pdf_total_inss' => $pdfInss,
                'inss_is_equal' => $isEqual,
                'inss_difference' => $diff,
                'report_date' => $reportDate,
            ];
        })->values()->all();

        return PdfDocument::make(
            view: 'pdf.companies-monthly-status',
            data: [
                'range' => $range,
                'rows' => $rows,
                'counts' => $counts,
                'inssSummary' => $inssSummary,
                'reportDate' => $reportDate,
                'scopeLabel' => $scopeLabel,
                'operatorName' => $actor->name ?: 'Sistema',
            ],
            paper: 'a4',
            orientation: 'landscape',
            lang: $lang,
        );
    }

    /**
     * Render standalone INSS contribution map PDF for a single payroll period.
     *
     * @param  array<int, int>|null  $allowedDeptIds
     * @return array{pdf: DomPdfDocument, filename: string, period: PayrollPeriod, inss_paid: bool}
     */
    public function renderInssMapPdf(
        PayrollPeriod $period,
        ?string $lang,
        User $actor,
        ?array $allowedDeptIds = null,
    ): array {
        $tenant = $period->tenant ?? Tenant::query()->findOrFail($period->tenant_id);

        return $this->withTenantContext($tenant, function () use ($tenant, $period, $lang, $actor, $allowedDeptIds): array {
            $period->loadMissing(['tenant', 'processedBy:id,name', 'approvedBy:id,name', 'report.documents']);

            $records = $period->records()
                ->when($allowedDeptIds !== null, fn ($q) => $q->whereHas('employee', fn ($eq) => $eq->whereIn('department_id', $allowedDeptIds)))
                ->with(['employee.department', 'contract.position', 'items.deduction'])
                ->get();

            if ($records->isEmpty()) {
                throw ValidationException::withMessages([
                    'period' => 'Não existem registos salariais calculados neste período para gerar o mapa.',
                ]);
            }

            $financials = $this->extractPeriodFinancials($period, $records);
            $operatorName = $actor->name ?: 'Sistema';
            $report = $period->report;
            $proofDoc = $report?->inssPaymentProofDocument();
            $inssPaid = (bool) (($report?->inss_paid ?? false) || ($proofDoc?->is_paid ?? false));
            $inssProofSent = (bool) (($report?->inss_payment_proof_sent ?? false) || ($proofDoc?->is_sent ?? false));

            $pdf = PdfDocument::make(
                view: 'pdf.inss-map',
                data: [
                    'tenant' => $tenant,
                    'period' => $period,
                    'rows' => $financials['inss_rows'],
                    'totals' => $financials['totals'],
                    'inssPaid' => $inssPaid,
                    'inssProofSent' => $inssProofSent,
                    'operatorName' => $operatorName,
                ],
                paper: 'a4',
                orientation: 'landscape',
                lang: $lang,
            );

            $tenantSlug = $this->sanitizeFilenameSlug($tenant->slug ?: "empresa-{$tenant->id}");
            $periodCode = $period->period_start?->format('Y-m') ?? (string) $period->id;

            return [
                'pdf' => $pdf,
                'filename' => "mapa-inss-{$tenantSlug}-{$periodCode}.pdf",
                'period' => $period,
                'inss_paid' => $inssPaid,
            ];
        });
    }

    /**
     * Render standalone IRT withholding map PDF for a single payroll period.
     *
     * @param  array<int, int>|null  $allowedDeptIds
     * @return array{pdf: DomPdfDocument, filename: string, period: PayrollPeriod}
     */
    public function renderIrtMapPdf(
        PayrollPeriod $period,
        ?string $lang,
        User $actor,
        ?array $allowedDeptIds = null,
    ): array {
        $tenant = $period->tenant ?? Tenant::query()->findOrFail($period->tenant_id);

        return $this->withTenantContext($tenant, function () use ($tenant, $period, $lang, $actor, $allowedDeptIds): array {
            $period->loadMissing(['tenant', 'processedBy:id,name', 'approvedBy:id,name']);

            $records = $period->records()
                ->when($allowedDeptIds !== null, fn ($q) => $q->whereHas('employee', fn ($eq) => $eq->whereIn('department_id', $allowedDeptIds)))
                ->with(['employee.department', 'contract.position', 'items.deduction'])
                ->get();

            if ($records->isEmpty()) {
                throw ValidationException::withMessages([
                    'period' => 'Não existem registos salariais calculados neste período para gerar o mapa.',
                ]);
            }

            $financials = $this->extractPeriodFinancials($period, $records);
            $operatorName = $actor->name ?: 'Sistema';

            $pdf = PdfDocument::make(
                view: 'pdf.irt-map',
                data: [
                    'tenant' => $tenant,
                    'period' => $period,
                    'rows' => $financials['irt_rows'],
                    'totals' => $financials['totals'],
                    'operatorName' => $operatorName,
                ],
                paper: 'a4',
                orientation: 'landscape',
                lang: $lang,
            );

            $tenantSlug = $this->sanitizeFilenameSlug($tenant->slug ?: "empresa-{$tenant->id}");
            $periodCode = $period->period_start?->format('Y-m') ?? (string) $period->id;

            return [
                'pdf' => $pdf,
                'filename' => "mapa-irt-{$tenantSlug}-{$periodCode}.pdf",
                'period' => $period,
            ];
        });
    }

    /**
     * Resolve period for a tenant/month and build an independent INSS or IRT map PDF without blocking on INSS proof.
     *
     * @return array<string, mixed>
     */
    public function buildCompanyTaxMapPdf(
        Tenant $tenant,
        string $mapType,
        ?int $periodId,
        int $year,
        int $month,
        ?string $lang,
        User $actor,
    ): array {
        return $this->withTenantContext($tenant, function () use ($tenant, $mapType, $periodId, $year, $month, $lang, $actor): array {
            $period = $this->findPeriodForTenantMonth($tenant, $year, $month, $periodId);

            if (! $period) {
                throw ValidationException::withMessages([
                    'period' => 'Nenhum período salarial encontrado para esta empresa no período indicado.',
                ]);
            }

            return $mapType === 'inss'
                ? $this->renderInssMapPdf($period, $lang, $actor)
                : $this->renderIrtMapPdf($period, $lang, $actor);
        });
    }

    /**
     * Build attendance report data for a specific tenant without breaking the caller's TenantManager state.
     *
     * @return array<string, mixed>
     */
    private function buildTenantAttendanceReport(Tenant $tenant, PayrollPeriod $period): array
    {
        return $this->withTenantContext($tenant, function () use ($tenant, $period): array {
            $synthetic = Request::create('/api/v1/attendance/report', 'GET', [
                'period_type' => 'custom',
                'start_date' => $period->period_start?->format('Y-m-d') ?? now()->startOfMonth()->toDateString(),
                'end_date' => $period->period_end?->format('Y-m-d') ?? now()->endOfMonth()->toDateString(),
            ]);

            $report = $this->attendanceReport->build($synthetic, null);
            $report['tenant'] = $tenant;

            return $report;
        });
    }

    private function withTenantContext(Tenant $tenant, callable $callback): mixed
    {
        $previousTenant = $this->tenantManager->get();
        $this->tenantManager->set($tenant);

        try {
            return $callback();
        } finally {
            if ($previousTenant !== null) {
                $this->tenantManager->set($previousTenant);
            } else {
                $this->tenantManager->clear();
            }
        }
    }


    /**
     * Render a cover sheet + embedded image or normalized original PDF for an uploaded compliance document.
     *
     * @param  array<int, string>  $chunks
     */
    private function appendUploadedDocumentSection(
        array &$chunks,
        Tenant $tenant,
        PayrollPeriod $period,
        \App\Models\PayrollPeriodReportDocument $document,
        string $docTitle,
        string $docTitleZh,
        bool $isPaid,
        bool $isSent,
        string $operatorName,
        ?string $lang,
    ): void {
        $file = $this->storage->readBinary($document->file_path);
        $imageDataUri = null;
        $externalPdfBinary = null;

        if ($file !== null) {
            if (in_array($file['extension'], ['png', 'jpg', 'jpeg', 'webp'], true) || str_starts_with($file['mime'], 'image/')) {
                $mime = $file['mime'] !== 'application/octet-stream'
                    ? $file['mime']
                    : 'image/'.($file['extension'] === 'jpg' ? 'jpeg' : $file['extension']);
                $imageDataUri = 'data:'.$mime.';base64,'.base64_encode($file['contents']);
            } elseif ($file['extension'] === 'pdf' || str_contains($file['mime'], 'pdf') || $this->merger->isValidPdf($file['contents'])) {
                $externalPdfBinary = $this->merger->normalizeExternalPdf($file['contents']);
            }
        }

        $chunks[] = PdfDocument::make(
            view: 'pdf.inss-proof-sheet',
            data: [
                'tenant' => $tenant,
                'period' => $period,
                'document' => $document,
                'docTitle' => $docTitle,
                'docTitleZh' => $docTitleZh,
                'inssPaid' => $isPaid,
                'inssProofSent' => $isSent,
                'imageDataUri' => $imageDataUri,
                'hasAttachedPdf' => $externalPdfBinary !== null,
                'hasFile' => $file !== null,
                'operatorName' => $operatorName,
            ],
            paper: 'a4',
            orientation: 'portrait',
            lang: $lang,
        )->output();

        if ($externalPdfBinary !== null) {
            $chunks[] = $externalPdfBinary;
        }
    }

    private function extractUploadedPdfBinary(?PayrollPeriodReport $report, string $docType): ?string
    {
        $doc = $report?->latestDocumentOfType($docType);
        if (! $doc) {
            return null;
        }

        $file = $this->storage->readBinary($doc->file_path);
        if ($file === null) {
            return null;
        }

        if ($file['extension'] === 'pdf' || str_contains($file['mime'], 'pdf') || $this->merger->isValidPdf($file['contents'])) {
            return $this->merger->normalizeExternalPdf($file['contents']);
        }

        return null;
    }

    /**
     * Resolve tenant by NIF (tax_id) or normalized company name for cross-system sync.
     */
    public function findTenantByTaxIdOrName(?string $nif, ?string $name = null): ?Tenant
    {
        $normNif = preg_replace('/[^0-9A-Za-z]/', '', strtoupper((string) $nif)) ?? '';
        $normName = preg_replace('/[^a-z0-9]/', '', mb_strtolower((string) $name)) ?? '';

        $tenants = Tenant::query()->orderBy('id')->get();
        if ($normNif !== '') {
            $exact = $tenants->first(function (Tenant $t) use ($normNif): bool {
                $tNif = preg_replace('/[^0-9A-Za-z]/', '', strtoupper((string) $t->tax_id)) ?? '';

                return $tNif !== '' && $tNif === $normNif;
            });
            if ($exact) {
                return $exact;
            }
        }

        if ($normName !== '') {
            $byName = $tenants->first(function (Tenant $t) use ($normName): bool {
                $tName = preg_replace('/[^a-z0-9]/', '', mb_strtolower((string) $t->name)) ?? '';

                return $tName !== '' && $tName === $normName;
            });
            if ($byName) {
                return $byName;
            }
        }

        return null;
    }

  /**
     * Pick the best payroll period for a given tenant/year/month (reportable + non-empty first).
     */
    private function selectBestPeriodForMonth(Collection $periods, int $year, int $month): ?PayrollPeriod
    {
        $start = Carbon::create($year, $month, 1)->toDateString();
        $end = Carbon::create($year, $month, 1)->endOfMonth()->toDateString();

        $matching = $periods->filter(function (PayrollPeriod $p) use ($start, $end): bool {
            if (in_array($p->status, ['cancelled', 'failed'], true)) {
                return false;
            }
            $ps = $p->period_start?->toDateString();
            $pe = $p->period_end?->toDateString();

            return $ps !== null && $pe !== null && $ps <= $end && $pe >= $start;
        });

        if ($matching->isEmpty()) {
            return null;
        }

        return $matching->sortByDesc(function (PayrollPeriod $p): array {
            $hasRecords = ($p->relationLoaded('records') ? $p->records->count() : (int) ($p->records_count ?? 0)) > 0 ? 1 : 0;
            $isReportable = $p->isReportable() ? 1 : 0;

            return [
                $hasRecords,
                $isReportable,
                $p->period_end?->timestamp ?? 0,
                $p->id,
            ];
        })->first();
    }

    /**
     * Export structured worker payroll sheet(s) for a tenant (single month or full year) for accounting consumption.
     *
     * @return array<string, mixed>
     */
    public function buildTenantPayrollSheet(Tenant $tenant, int $year, ?int $month = null): array
    {
        return $this->withTenantContext($tenant, function () use ($tenant, $year, $month): array {
            $yearStart = Carbon::create($year, 1, 1)->toDateString();
            $yearEnd = Carbon::create($year, 12, 31)->toDateString();

            $allPeriods = PayrollPeriod::withoutGlobalScope(TenantScope::class)
                ->where('tenant_id', $tenant->id)
                ->whereNotIn('status', ['cancelled', 'failed'])
                ->whereDate('period_start', '<=', $yearEnd)
                ->whereDate('period_end', '>=', $yearStart)
                ->with([
                    'records' => fn ($q) => $q->withoutGlobalScope(TenantScope::class)
                        ->with(['employee.department', 'contract.position', 'items']),
                    'report.documents',
                ])
                ->orderByDesc('period_end')
                ->orderByDesc('id')
                ->get();

            $monthsToBuild = $month !== null ? [$month] : range(1, 12);
            $periodsPayload = [];

            foreach ($monthsToBuild as $m) {
                $period = $this->selectBestPeriodForMonth($allPeriods, $year, $m);
                if (! $period || $period->records->isEmpty()) {
                    continue;
                }

                $fin = $this->extractPeriodFinancials($period, $period->records);
                $report = $period->report;
                $inssProof = $report?->inssPaymentProofDocument();
                $sortedRecords = EmployeeNameSorter::sortPayrollRecords($period->records);

                $workers = [];
                foreach ($sortedRecords as $idx => $record) {
                    $items = $record->items;
                    $inssItem = $items->firstWhere('code', 'inss');
                    $employerInssItem = $items->firstWhere('code', 'employer_inss');
                    $irtItem = $items->firstWhere('code', 'irt');
                    $breakdown = collect($record->details['breakdown'] ?? []);

                    $inssEmpAmount = $inssItem
                        ? abs((float) $inssItem->amount)
                        : abs((float) ($breakdown->firstWhere('code', 'inss')['amount'] ?? 0));
                    $inssEmployerAmount = $employerInssItem
                        ? abs((float) $employerInssItem->amount)
                        : (float) ($record->employer_inss ?? 0);
                    $irtAmount = $irtItem
                        ? abs((float) $irtItem->amount)
                        : (float) ($record->total_taxes ?? 0);

                    $baseSalary = (float) ($record->base_salary ?? 0);
                    $gross = (float) ($record->gross_salary ?? 0);
                    $irtBase = (float) ($record->irt_taxable_base > 0
                        ? $record->irt_taxable_base
                        : max(0.0, $gross - $inssEmpAmount));
                    $net = (float) ($record->net_salary ?? 0);
                    $emp = $record->employee;

                    $workers[] = [
                        'numero' => $idx + 1,
                        'employee_id' => $emp?->id,
                        'employee_code' => $emp?->employee_code ?? '',
                        'nome' => $emp?->full_name ?? '—',
                        'tax_id' => $emp?->tax_id ?? '',
                        'social_security_id' => $emp?->social_security_id ?? '',
                        'categoria' => $record->contract?->position?->title ?: ($emp?->department?->name ?? ''),
                        'departamento' => $emp?->department?->name ?? '',
                        'data_admissao' => $emp?->hire_date?->format('Y-m-d'),
                        'faltas' => round((float) ($record->absent_days ?? 0), 2),
                        'salario_base' => round($baseSalary, 2),
                        'subsidios' => round(max(0.0, $gross - $baseSalary), 2),
                        'salario_bruto' => round($gross, 2),
                        'paga_inss' => ($inssEmpAmount + $inssEmployerAmount) > 0,
                        'inss_trabalhador' => round($inssEmpAmount, 2),
                        'inss_empresa' => round($inssEmployerAmount, 2),
                        'base_irt' => round($irtBase, 2),
                        'irt_retido' => round($irtAmount, 2),
                        'salario_liquido' => round($net, 2),
                    ];
                }

                $periodsPayload[] = [
                    'year' => $year,
                    'month' => $m,
                    'period' => [
                        'id' => $period->id,
                        'name' => $period->displayName(),
                        'period_type' => $period->period_type,
                        'period_start' => $period->period_start?->format('Y-m-d'),
                        'period_end' => $period->period_end?->format('Y-m-d'),
                        'status' => $period->status,
                        'is_reportable' => $period->isReportable(),
                        'has_inss_payment_proof' => $inssProof !== null,
                        'inss_paid' => (bool) (($report?->inss_paid ?? false) || ($inssProof?->is_paid ?? false)),
                        'inss_payment_proof_sent' => (bool) (($report?->inss_payment_proof_sent ?? false) || ($inssProof?->is_sent ?? false)),
                    ],
                    'totals' => $fin['totals'],
                    'workers' => $workers,
                ];
            }

            return [
                'tenant' => [
                    'id' => $tenant->id,
                    'name' => $tenant->name,
                    'slug' => $tenant->slug,
                    'tax_id' => $tenant->tax_id,
                    'inss_number' => $tenant->inss_number,
                    'currency' => $tenant->currency ?? 'AOA',
                ],
                'year' => $year,
                'month' => $month,
                'periods' => $periodsPayload,
            ];
        });
    }

    private function sanitizeFilenameSlug(string $value): string
    {
        $slug = trim((string) preg_replace('/[^a-z0-9-]+/i', '-', strtolower($value)), '-');

        return $slug !== '' ? $slug : 'doc';
    }

    /**
     * Constrói os dados do Relatório de Aprovação do INSS apenas para empresas com funcionários que pagam INSS no mês.
     *
     * @param  Collection<int, Tenant>  $tenants
     * @return array<string, mixed>
     */
    public function buildInssApprovalReport(Collection $tenants, int $year, int $month): array
    {
        $range = $this->resolvePeriodRange('monthly', $year, $month);
        $tenantIds = $tenants->pluck('id')->all();

        $periodsByTenant = empty($tenantIds)
            ? collect()
            : PayrollPeriod::withoutGlobalScope(TenantScope::class)
                ->whereIn('tenant_id', $tenantIds)
                ->whereIn('status', PayrollInssComparisonService::ELIGIBLE_STATUSES)
                ->whereDate('period_start', '<=', $range['end_date'])
                ->whereDate('period_end', '>=', $range['start_date'])
                ->with([
                    'records' => fn ($q) => $q->withoutGlobalScope(TenantScope::class),
                    'records.items' => fn ($q) => $q->withoutGlobalScope(TenantScope::class),
                ])
                ->orderBy('period_start')
                ->orderBy('id')
                ->get()
                ->groupBy('tenant_id');

        $comparisonsByTenant = empty($tenantIds)
            ? collect()
            : PayrollInssComparison::withoutGlobalScope(TenantScope::class)
                ->whereIn('tenant_id', $tenantIds)
                ->where('year', $year)
                ->where('month', $month)
                ->orderByDesc('compared_at')
                ->orderByDesc('id')
                ->get()
                ->unique('tenant_id')
                ->keyBy('tenant_id');

        $rows = [];
        $totals = [
            'companies_count' => 0,
            'companies_with_inss_count' => 0,
            'not_needed_count' => 0,
            'compared_count' => 0,
            'aligned_count' => 0,
            'divergent_count' => 0,
            'not_compared_count' => 0,
            'paying_employees' => 0,
            'non_paying_employees' => 0,
            'system_inss_3' => 0.0,
            'system_inss_8' => 0.0,
            'system_inss_11' => 0.0,
            'file_inss_11' => 0.0,
        ];

        foreach ($tenants as $tenant) {
            $tPeriods = $periodsByTenant->get($tenant->id, collect());
            $period = $this->selectBestPeriodForMonth($tPeriods, $year, $month);

            $payingCount = 0;
            $nonPayingCount = 0;
            $sysInss3 = 0.0;
            $sysInss8 = 0.0;

            if ($period) {
                foreach ($period->records as $record) {
                    $inssData = $this->resolveRecordInssData($record);
                    $applyInss = $inssData['apply_inss'];
                    $empAmount = $inssData['employee_inss'];
                    $employerAmount = $inssData['employer_inss'];

                    if ($applyInss && ($empAmount > 0.005 || $employerAmount > 0.005)) {
                        $payingCount++;
                        $sysInss3 += $empAmount;
                        $sysInss8 += $employerAmount;
                    } else {
                        $nonPayingCount++;
                    }
                }
            }

            $needsInss = $payingCount > 0;
            $sysInss3 = round($sysInss3, 2);
            $sysInss8 = round($sysInss8, 2);
            $sysInss11 = round($sysInss3 + $sysInss8, 2);

            /** @var PayrollInssComparison|null $comparison */
            $comparison = $comparisonsByTenant->get($tenant->id);
            $hasComparison = $comparison !== null;
            $fileInss11 = $hasComparison ? round((float) $comparison->pdf_total_inss, 2) : null;
            $fileTotals = $hasComparison && is_array($comparison->report_payload['pdf_meta']['totals'] ?? null)
                ? $comparison->report_payload['pdf_meta']['totals']
                : [];
            $fileInss3 = isset($fileTotals['total_employee_inss']) ? round((float) $fileTotals['total_employee_inss'], 2) : null;
            $fileInss8 = isset($fileTotals['total_employer_inss']) ? round((float) $fileTotals['total_employer_inss'], 2) : null;
            $diff11 = $fileInss11 !== null ? round($sysInss11 - $fileInss11, 2) : null;

            if (! $needsInss) {
                $comparisonState = 'not_needed';
                $totals['not_needed_count']++;
            } elseif ($hasComparison) {
                $comparisonState = $comparison->aligned ? 'aligned' : 'divergent';
                $totals['companies_with_inss_count']++;
                $totals['compared_count']++;
                if ($comparison->aligned) {
                    $totals['aligned_count']++;
                } else {
                    $totals['divergent_count']++;
                }
                $totals['file_inss_11'] = round($totals['file_inss_11'] + (float) $fileInss11, 2);
            } else {
                $comparisonState = 'not_compared';
                $totals['companies_with_inss_count']++;
                $totals['not_compared_count']++;
            }

            $totals['companies_count']++;
            $totals['paying_employees'] += $payingCount;
            $totals['non_paying_employees'] += $nonPayingCount;
            $totals['system_inss_3'] = round($totals['system_inss_3'] + $sysInss3, 2);
            $totals['system_inss_8'] = round($totals['system_inss_8'] + $sysInss8, 2);
            $totals['system_inss_11'] = round($totals['system_inss_11'] + $sysInss11, 2);

            $rows[] = [
                'tenant_id' => $tenant->id,
                'name' => $tenant->name,
                'tax_id' => $tenant->tax_id,
                'inss_number' => $tenant->inss_number,
                'period_name' => $period?->displayName() ?? '—',
                'period_status' => $period?->status ?? 'none',
                'needs_inss' => $needsInss,
                'has_comparison' => $hasComparison,
                'comparison_state' => $comparisonState,
                'total_issues' => $hasComparison ? (int) $comparison->total_issues : null,
                'pdf_filename' => $hasComparison ? $comparison->pdf_filename : null,
                'compared_at' => $hasComparison ? $comparison->compared_at?->format('d/m/Y H:i') : null,
                'paying_employees' => $payingCount,
                'non_paying_employees' => $nonPayingCount,
                'system_inss_3' => $sysInss3,
                'system_inss_8' => $sysInss8,
                'system_inss_11' => $sysInss11,
                'file_inss_3' => $fileInss3,
                'file_inss_8' => $fileInss8,
                'file_inss_11' => $fileInss11,
                'difference_11' => $diff11,
            ];
        }

        return [
            'range' => $range,
            'rows' => $rows,
            'totals' => $totals,
        ];
    }

    /**
     * Renderiza o PDF do Relatório de Aprovação do INSS.
     *
     * @param  Collection<int, Tenant>  $tenants
     */
    /**
     * Resolve a base e os valores de INSS (3% e 8%) de um registo salarial,
     * usando o salário bruto como fallback quando inss_base não inclui adicionais.
     *
     * @return array{
     *   apply_inss: bool,
     *   inss_base: float,
     *   employer_inss_base: float,
     *   employee_rate: float,
     *   employer_rate: float,
     *   employee_inss: float,
     *   employer_inss: float,
     * }
     */
    private function resolveRecordInssData(PayrollRecord $record): array
    {
        $applyInss = $record->apply_inss !== false;
        if (! $applyInss) {
            return [
                'apply_inss' => false,
                'inss_base' => 0.0,
                'employer_inss_base' => 0.0,
                'employee_rate' => 0.0,
                'employer_rate' => 0.0,
                'employee_inss' => 0.0,
                'employer_inss' => 0.0,
            ];
        }

        $items = $record->items;
        $inssItem = $items->firstWhere('code', 'inss');
        $employerInssItem = $items->firstWhere('code', 'employer_inss');
        $breakdown = collect($record->details['breakdown'] ?? []);

        $rawEmpInss = $inssItem
            ? abs((float) $inssItem->amount)
            : abs((float) ($breakdown->firstWhere('code', 'inss')['amount'] ?? 0));
        $rawEmployerInss = $employerInssItem
            ? abs((float) $employerInssItem->amount)
            : (float) ($record->employer_inss ?? 0);

        $baseSalary = (float) ($record->base_salary ?? 0);
        $gross = (float) ($record->gross_salary ?? 0);
        $rawInssBase = (float) ($record->inss_base ?? 0);
        $usedGrossFallback = $rawInssBase <= 0 || ($rawInssBase <= $baseSalary && $gross > $baseSalary);
        $inssBase = $usedGrossFallback ? $gross : $rawInssBase;
        $employerInssBase = (float) ($record->employer_inss_base > 0 && ! $usedGrossFallback ? $record->employer_inss_base : $inssBase);
        $rateBase = ($usedGrossFallback && $rawInssBase > 0) ? $rawInssBase : $inssBase;

        $empRate = $inssItem && (float) $inssItem->rate > 0
            ? (float) $inssItem->rate
            : ($rateBase > 0 && $rawEmpInss > 0 ? round(($rawEmpInss / $rateBase) * 100, 2) : 3.0);
        $employerRate = $employerInssItem && (float) $employerInssItem->rate > 0
            ? (float) $employerInssItem->rate
            : ($rateBase > 0 && $rawEmployerInss > 0 ? round(($rawEmployerInss / $rateBase) * 100, 2) : 8.0);

        $inssEmpAmount = ($usedGrossFallback && $inssBase > $rawInssBase)
            ? round($inssBase * ($empRate / 100), 2)
            : $rawEmpInss;
        $inssEmployerAmount = ($usedGrossFallback && $employerInssBase > $rawInssBase)
            ? round($employerInssBase * ($employerRate / 100), 2)
            : $rawEmployerInss;

        return [
            'apply_inss' => true,
            'inss_base' => $inssBase,
            'employer_inss_base' => $employerInssBase,
            'employee_rate' => $empRate,
            'employer_rate' => $employerRate,
            'employee_inss' => $inssEmpAmount,
            'employer_inss' => $inssEmployerAmount,
        ];
    }

    public function renderInssApprovalPdf(
        Collection $tenants,
        int $year,
        int $month,
        string $scopeLabel,
        ?string $lang,
        User $actor,
    ): DomPdfDocument {
        $report = $this->buildInssApprovalReport($tenants, $year, $month);

        return PdfDocument::make(
            view: 'pdf.companies-inss-approval',
            data: [
                'report' => $report,
                'scopeLabel' => $scopeLabel,
                'operatorName' => $actor->name ?: 'Sistema',
            ],
            paper: 'a4',
            orientation: 'landscape',
            lang: $lang,
        );
    }
}
