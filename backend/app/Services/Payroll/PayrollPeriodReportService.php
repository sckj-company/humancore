<?php

namespace App\Services\Payroll;

use App\Models\PayrollPeriod;
use App\Models\PayrollPeriodReport;
use App\Models\PayrollPeriodReportDocument;
use App\Models\User;
use App\Services\Attendance\AttendanceReportService;
use App\Services\DocumentStorageService;
use App\Services\Tenant\TenantManager;
use App\Support\EmployeeNameSorter;
use App\Support\PdfDocument;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class PayrollPeriodReportService
{
    public function __construct(private readonly DocumentStorageService $storage) {}

    public function assertReportable(PayrollPeriod $period): void
    {
        if (! $period->isReportable()) {
            throw ValidationException::withMessages([
                'payroll_period_id' => 'O relatório de conformidade e anexos só está disponível para folhas aprovadas, fechadas ou pagas.',
            ]);
        }
    }

    public function assertAttachable(PayrollPeriod $period): void
    {
        if (! $period->canAttachDocuments()) {
            throw ValidationException::withMessages([
                'payroll_period_id' => 'Não é possível anexar documentos a uma folha salarial cancelada ou com falha.',
            ]);
        }
    }

    /**
     * Load existing report payload or build default checklist structure for a period.
     *
     * @return array<string, mixed>
     */
    public function getPayload(PayrollPeriod $period): array
    {
        $report = $period->report()
            ->with(['documents.uploadedBy:id,name', 'updatedBy:id,name'])
            ->first();
        $recordsCount = $period->records()->count();
        $isExternal = $period->isExternalHistorical();
        $includedItems = $this->normalizeIncludedItems($period->totals_snapshot['complete_report_items'] ?? []);
        $notNeededFlags = $this->normalizeNotNeededFlags($period->totals_snapshot['not_needed_report_flags'] ?? []);

        if (! $report) {
            $inssGuideNN = (bool) ($notNeededFlags['inss_guide']['sent'] ?? false);
            $inssProofNN = (bool) ($notNeededFlags['inss_payment_proof']['sent'] ?? false);
            $inssPaidNN = (bool) ($notNeededFlags['inss_payment_proof']['paid'] ?? false);
            $payslipsNN = (bool) ($notNeededFlags['payslips_summary_pdf']['sent'] ?? false);
            $sheetNN = (bool) ($notNeededFlags['payroll_sheet']['sent'] ?? false);

            return [
                'id' => null,
                'tenant_id' => $period->tenant_id,
                'payroll_period_id' => $period->id,
                'is_reportable' => $period->isReportable(),
                'can_attach_documents' => $period->canAttachDocuments(),
                'is_external' => $isExternal,
                'records_count' => $recordsCount,
                'included_items' => $includedItems,
                'not_needed_flags' => $notNeededFlags,
                'title' => null,
                'notes' => null,
                'inss_guide_sent' => false,
                'inss_payment_proof_sent' => false,
                'inss_paid' => false,
                'payslips_summary_sent' => false,
                'payroll_sheet_sent' => false,
                'is_summary_complete' => false,
                'submitted_at' => null,
                'updated_by' => null,
                'updated_by_user' => null,
                'has_inss_payment_proof' => $inssProofNN,
                'mandatory_status' => [
                    'inss_guide' => ['attached' => false, 'document_id' => null, 'file_name' => null, 'is_sent' => false, 'is_paid' => false, 'sent_not_needed' => $inssGuideNN, 'paid_not_needed' => (bool) ($notNeededFlags['inss_guide']['paid'] ?? false), 'not_needed' => $inssGuideNN],
                    'inss_payment_proof' => ['attached' => false, 'document_id' => null, 'file_name' => null, 'is_sent' => false, 'is_paid' => false, 'sent_not_needed' => $inssProofNN, 'paid_not_needed' => $inssPaidNN, 'not_needed' => $inssProofNN || $inssPaidNN],
                    'payslips_summary_pdf' => ['attached' => false, 'document_id' => null, 'file_name' => null, 'is_sent' => false, 'is_paid' => false, 'sent_not_needed' => $payslipsNN, 'paid_not_needed' => (bool) ($notNeededFlags['payslips_summary_pdf']['paid'] ?? false), 'not_needed' => $payslipsNN],
                    'payroll_sheet' => ['attached' => false, 'document_id' => null, 'file_name' => null, 'is_sent' => false, 'is_paid' => false, 'sent_not_needed' => $sheetNN, 'paid_not_needed' => (bool) ($notNeededFlags['payroll_sheet']['paid'] ?? false), 'not_needed' => $sheetNN],
                    'all_mandatory_attached' => $inssGuideNN && $inssProofNN && $payslipsNN && $sheetNN,
                    'all_mandatory_sent' => $inssGuideNN && $inssProofNN && $payslipsNN && $sheetNN,
                    'has_inss_payment_proof' => $inssProofNN,
                    'inss_payment_proof_not_needed' => $inssProofNN,
                    'inss_paid' => false,
                    'inss_paid_not_needed' => $inssPaidNN,
                    'is_summary_complete' => false,
                ],
                'documents_count' => 0,
                'documents' => [],
            ];
        }

        $report->setRelation('period', $period);

        return [
            'id' => $report->id,
            'tenant_id' => $report->tenant_id,
            'payroll_period_id' => $report->payroll_period_id,
            'is_reportable' => $period->isReportable(),
            'can_attach_documents' => $period->canAttachDocuments(),
            'is_external' => $isExternal,
            'records_count' => $recordsCount,
            'included_items' => $includedItems,
            'not_needed_flags' => $notNeededFlags,
            'title' => $report->title,
            'notes' => $report->notes,
            'inss_guide_sent' => (bool) $report->inss_guide_sent,
            'inss_payment_proof_sent' => (bool) $report->inss_payment_proof_sent,
            'inss_paid' => (bool) $report->inss_paid,
            'payslips_summary_sent' => (bool) $report->payslips_summary_sent,
            'payroll_sheet_sent' => (bool) $report->payroll_sheet_sent,
            'is_summary_complete' => (bool) $report->is_summary_complete,
            'submitted_at' => $report->submitted_at?->toIso8601String(),
            'updated_by' => $report->updated_by,
            'updated_by_user' => $report->updatedBy ? [
                'id' => $report->updatedBy->id,
                'name' => $report->updatedBy->name,
            ] : null,
            'has_inss_payment_proof' => $report->hasInssPaymentProof(),
            'mandatory_status' => $report->mandatoryStatus(),
            'documents_count' => $report->documents->count(),
            'documents' => $report->documents->map(fn (PayrollPeriodReportDocument $doc) => [
                'id' => $doc->id,
                'document_type' => $doc->document_type,
                'title' => $doc->title,
                'file_name' => $doc->file_name,
                'mime_type' => $doc->mime_type,
                'file_size' => $doc->file_size,
                'is_paid' => (bool) $doc->is_paid,
                'is_sent' => (bool) $doc->is_sent,
                'paid_at' => $doc->paid_at?->toIso8601String(),
                'sent_at' => $doc->sent_at?->toIso8601String(),
                'notes' => $doc->notes,
                'uploaded_by' => $doc->uploaded_by,
                'uploaded_by_user' => $doc->uploadedBy ? [
                    'id' => $doc->uploadedBy->id,
                    'name' => $doc->uploadedBy->name,
                ] : null,
                'created_at' => $doc->created_at?->toIso8601String(),
                'updated_at' => $doc->updated_at?->toIso8601String(),
            ])->values()->all(),
        ];
    }

    /**
     * Create or update the mandatory checklist statuses and summary flags for a period report.
     *
     * @param  array<string, mixed>  $data
     */
    public function upsertReport(PayrollPeriod $period, array $data, User $actor): PayrollPeriodReport
    {
        $this->assertReportable($period);

        return DB::transaction(function () use ($period, $data, $actor): PayrollPeriodReport {
            if (array_key_exists('included_items', $data)) {
                $this->persistIncludedItems($period, $data['included_items']);
            }
            if (array_key_exists('not_needed_flags', $data)) {
                $this->persistNotNeededFlags($period, $data['not_needed_flags']);
            }

            $notNeededFlags = $this->normalizeNotNeededFlags($period->totals_snapshot['not_needed_report_flags'] ?? []);

            $report = PayrollPeriodReport::query()->firstOrNew([
                'payroll_period_id' => $period->id,
            ]);
            $report->tenant_id = $period->tenant_id;

            $inssGuideSent = ! (bool) ($notNeededFlags['inss_guide']['sent'] ?? false) && (bool) $data['inss_guide_sent'];
            $inssProofSent = ! (bool) ($notNeededFlags['inss_payment_proof']['sent'] ?? false) && (bool) $data['inss_payment_proof_sent'];
            $inssPaid = ! (bool) ($notNeededFlags['inss_payment_proof']['paid'] ?? false) && (bool) $data['inss_paid'];
            $payslipsSent = ! (bool) ($notNeededFlags['payslips_summary_pdf']['sent'] ?? false) && (bool) $data['payslips_summary_sent'];
            $payrollSheetSent = ! (bool) ($notNeededFlags['payroll_sheet']['sent'] ?? false) && (bool) $data['payroll_sheet_sent'];

            $isComplete = (bool) $data['is_summary_complete'];
            $report->fill([
                'title' => array_key_exists('title', $data) ? $data['title'] : $report->title,
                'notes' => array_key_exists('notes', $data) ? $data['notes'] : $report->notes,
                'inss_guide_sent' => $inssGuideSent,
                'inss_payment_proof_sent' => $inssProofSent,
                'inss_paid' => $inssPaid,
                'payslips_summary_sent' => $payslipsSent,
                'payroll_sheet_sent' => $payrollSheetSent,
                'is_summary_complete' => $isComplete,
                'submitted_at' => $isComplete ? ($report->submitted_at ?? now()) : null,
                'updated_by' => $actor->id,
            ]);
            $report->save();

            // Sync matching mandatory document types with checklist changes
            $this->syncDocumentTypeFlags($report, 'inss_guide', $inssGuideSent, null);
            $this->syncDocumentTypeFlags($report, 'inss_payment_proof', $inssProofSent, $inssPaid);
            $this->syncDocumentTypeFlags($report, 'payslips_summary_pdf', $payslipsSent, null);
            $this->syncDocumentTypeFlags($report, 'payroll_sheet', $payrollSheetSent, null);

            $completeIsSent = array_key_exists('is_sent', $data)
                ? (bool) $data['is_sent']
                : ($inssGuideSent || $inssProofSent || $payslipsSent || $payrollSheetSent);
            $this->syncDocumentTypeFlags($report, 'complete_report', $completeIsSent, $inssPaid);

            $period->recordEvent('report_updated', $actor->id, 'Estados do relatório da folha atualizados.', [
                'is_summary_complete' => $report->is_summary_complete,
                'inss_paid' => $report->inss_paid,
                'inss_payment_proof_sent' => $report->inss_payment_proof_sent,
            ]);

            return $report->fresh(['documents.uploadedBy:id,name', 'updatedBy:id,name']);
        });
    }

    /**
     * Store a new uploaded document under the payroll period report.
     *
     * @param  array<string, mixed>  $validated
     */
    public function addDocument(PayrollPeriod $period, array $validated, Request $request, User $actor): PayrollPeriodReportDocument
    {
        $this->assertReportable($period);

        $stored = $this->storage->storeFromRequest(
            request: $request,
            fileField: 'file',
            localDir: "payroll-reports/tenant-{$period->tenant_id}/period-{$period->id}",
            cloudinaryFolder: "hrms/tenant-{$period->tenant_id}/payroll-reports",
            prefix: 'report_',
            mimes: 'pdf,jpg,jpeg,png,webp,doc,docx,xls,xlsx,csv,ods',
            maxKb: 20480,
        );

        if (! $stored) {
            throw ValidationException::withMessages([
                'file' => 'Selecione um ficheiro válido para anexar ao relatório.',
            ]);
        }

        return DB::transaction(function () use ($period, $validated, $stored, $actor): PayrollPeriodReportDocument {
            if ($validated['document_type'] === 'complete_report' && array_key_exists('included_items', $validated)) {
                $this->persistIncludedItems($period, $validated['included_items']);
            }
            if (array_key_exists('not_needed_flags', $validated)) {
                $this->persistNotNeededFlags($period, $validated['not_needed_flags']);
            }

            $report = $this->firstOrCreateReport($period, $actor);

            $sentNotNeeded = (bool) ($validated['sent_not_needed'] ?? false);
            $paidNotNeeded = (bool) ($validated['paid_not_needed'] ?? false);
            $isPaid = ! $paidNotNeeded && (bool) $validated['is_paid'];
            $isSent = ! $sentNotNeeded && (bool) $validated['is_sent'];

            $document = $report->documents()->create([
                'tenant_id' => $period->tenant_id,
                'document_type' => (string) $validated['document_type'],
                'title' => (string) $validated['title'],
                'file_path' => $stored['path'],
                'file_name' => $stored['name'],
                'mime_type' => $stored['mime'],
                'file_size' => $stored['size'] ?? null,
                'is_paid' => $isPaid,
                'is_sent' => $isSent,
                'paid_at' => $isPaid ? now() : null,
                'sent_at' => $isSent ? now() : null,
                'notes' => $validated['notes'] ?? null,
                'uploaded_by' => $actor->id,
            ]);

            if (array_key_exists('sent_not_needed', $validated) || array_key_exists('paid_not_needed', $validated)) {
                $flagKey = $document->document_type === 'other' ? "doc_{$document->id}" : $document->document_type;
                $this->mergeDocumentNotNeededFlag(
                    $period,
                    $flagKey,
                    array_key_exists('sent_not_needed', $validated) ? $sentNotNeeded : null,
                    array_key_exists('paid_not_needed', $validated) ? $paidNotNeeded : null,
                );
            }

            if ($document->document_type === 'complete_report') {
                $this->syncReportFromCompleteDocument($report, $period, $document, $validated, $actor);
            } else {
                $this->syncReportFromMandatoryDocument($report, $document, $actor);
            }

            $period->recordEvent('report_document_uploaded', $actor->id, "Documento anexado ao relatório: {$document->title}", [
                'document_id' => $document->id,
                'document_type' => $document->document_type,
                'is_paid' => $document->is_paid,
                'is_sent' => $document->is_sent,
            ]);

            return $document->load('uploadedBy:id,name');
        });
    }

    /**
     * Render and attach a system-generated PDF directly into the period report.
     */
    public function attachSystemDocument(
        PayrollPeriod $period,
        string $documentType,
        bool $isSent,
        bool $isPaid,
        ?string $lang,
        User $actor,
        PayslipPdfService $payslips,
    ): PayrollPeriodReportDocument {
        $this->assertReportable($period);

        if (! in_array($documentType, ['payroll_sheet', 'payslips_summary_pdf', 'attendance_report'], true)) {
            throw ValidationException::withMessages([
                'document_type' => 'Só é possível gerar automaticamente pelo sistema a Folha de Salário, o PDF de Recibos ou o Relatório de Assiduidade.',
            ]);
        }

        $period->loadMissing([
            'tenant',
            'processedBy:id,name',
            'approvedBy:id,name',
            'records.employee',
            'records.contract.position',
            'records.items.deduction',
        ]);

        if ($period->records->isEmpty() && in_array($documentType, ['payroll_sheet', 'payslips_summary_pdf'], true)) {
            throw ValidationException::withMessages([
                'document_type' => 'Esta folha histórica não foi processada no sistema. Anexe diretamente o ficheiro já pronto neste item.',
            ]);
        }

        if ($documentType === 'payroll_sheet') {
            $binary = $payslips->renderPeriod($period, $lang)->output();
            $filename = "folha-salarios-periodo-{$period->id}.pdf";
            $title = 'Folha de Salário — '.($period->displayName() ?: "#{$period->id}");
        } elseif ($documentType === 'payslips_summary_pdf') {
            $records = $period->records
                ->sortBy(fn ($r) => mb_strtolower((string) ($r->employee?->full_name ?? '')))
                ->values();

            if ($records->isEmpty()) {
                throw ValidationException::withMessages([
                    'document_type' => 'A folha selecionada não possui recibos de funcionários para anexar.',
                ]);
            }

            $binary = $payslips->renderBulkBinary($records, $lang);
            $filename = "resumo-recibos-periodo-{$period->id}.pdf";
            $title = 'PDF Resumo de Todos os Recibos — '.($period->displayName() ?: "#{$period->id}");
        } else {
            $binary = $this->renderAttendancePdfBinary($period, $actor, $lang);
            $filename = "assiduidade-periodo-{$period->id}.pdf";
            $title = 'Relatório de Assiduidade — '.($period->displayName() ?: "#{$period->id}");
        }

        $stored = $this->storage->storeBinary(
            binary: $binary,
            filename: $filename,
            mime: 'application/pdf',
            localDir: "payroll-reports/tenant-{$period->tenant_id}/period-{$period->id}",
            cloudinaryFolder: "hrms/tenant-{$period->tenant_id}/payroll-reports",
            prefix: 'sys_',
        );

        return DB::transaction(function () use ($period, $documentType, $title, $stored, $isPaid, $isSent, $actor): PayrollPeriodReportDocument {
            $report = $this->firstOrCreateReport($period, $actor);

            $document = $report->documents()->create([
                'tenant_id' => $period->tenant_id,
                'document_type' => $documentType,
                'title' => $title,
                'file_path' => $stored['path'],
                'file_name' => $stored['name'],
                'mime_type' => $stored['mime'],
                'file_size' => $stored['size'],
                'is_paid' => $isPaid,
                'is_sent' => $isSent,
                'paid_at' => $isPaid ? now() : null,
                'sent_at' => $isSent ? now() : null,
                'notes' => 'Gerado automaticamente pelo sistema.',
                'uploaded_by' => $actor->id,
            ]);

            $this->syncReportFromMandatoryDocument($report, $document, $actor);

            $period->recordEvent('report_document_uploaded', $actor->id, "Documento do sistema anexado: {$document->title}", [
                'document_id' => $document->id,
                'document_type' => $document->document_type,
                'system_generated' => true,
            ]);

            return $document->load('uploadedBy:id,name');
        });
    }

    /**
     * Update an attached document's metadata or paid/sent flags.
     *
     * @param  array<string, mixed>  $validated
     */
    public function updateDocument(PayrollPeriodReportDocument $document, array $validated, User $actor): PayrollPeriodReportDocument
    {
        return DB::transaction(function () use ($document, $validated, $actor): PayrollPeriodReportDocument {
            $updates = [];

            if (array_key_exists('document_type', $validated)) {
                $updates['document_type'] = $validated['document_type'];
            }
            if (array_key_exists('title', $validated)) {
                $updates['title'] = $validated['title'];
            }
            if (array_key_exists('notes', $validated)) {
                $updates['notes'] = $validated['notes'];
            }
            if (array_key_exists('is_paid', $validated)) {
                $isPaid = (bool) $validated['is_paid'];
                $updates['is_paid'] = $isPaid;
                $updates['paid_at'] = $isPaid ? ($document->paid_at ?? now()) : null;
            }
            if (array_key_exists('is_sent', $validated)) {
                $isSent = (bool) $validated['is_sent'];
                $updates['is_sent'] = $isSent;
                $updates['sent_at'] = $isSent ? ($document->sent_at ?? now()) : null;
            }

            if ($updates !== []) {
                $document->update($updates);
            }
            $document->refresh();

            $report = $document->report;
            if ($report) {
                $period = $report->period;
                if ($period && (array_key_exists('sent_not_needed', $validated) || array_key_exists('paid_not_needed', $validated))) {
                    $flagKey = $document->document_type === 'other' ? "doc_{$document->id}" : $document->document_type;
                    $this->mergeDocumentNotNeededFlag(
                        $period,
                        $flagKey,
                        array_key_exists('sent_not_needed', $validated) ? (bool) $validated['sent_not_needed'] : null,
                        array_key_exists('paid_not_needed', $validated) ? (bool) $validated['paid_not_needed'] : null,
                    );
                }
                $this->syncReportFromMandatoryDocument($report, $document, $actor);
            }

            return $document->load('uploadedBy:id,name');
        });
    }

    public function deleteDocument(PayrollPeriodReportDocument $document, User $actor): void
    {
        $report = $document->report;
        $docType = $document->document_type;
        $filePath = $document->file_path;

        DB::transaction(function () use ($document, $report, $docType, $actor): void {
            $document->delete();

            if (! $report) {
                return;
            }

            if ($docType === 'complete_report') {
                $hasRemainingComplete = $report->documents()->where('document_type', 'complete_report')->exists();
                if (! $hasRemainingComplete) {
                    $docs = $report->documents()->get();
                    $report->update([
                        'updated_by' => $actor->id,
                        'inss_guide_sent' => $docs->where('document_type', 'inss_guide')->contains('is_sent', true),
                        'inss_payment_proof_sent' => $docs->where('document_type', 'inss_payment_proof')->contains('is_sent', true),
                        'payslips_summary_sent' => $docs->where('document_type', 'payslips_summary_pdf')->contains('is_sent', true),
                        'payroll_sheet_sent' => $docs->where('document_type', 'payroll_sheet')->contains('is_sent', true),
                        'inss_paid' => $docs->where('document_type', 'inss_payment_proof')->contains('is_paid', true),
                    ]);
                }

                return;
            }

            $remaining = $report->documents()->where('document_type', $docType)->get();
            $sentColumn = $this->sentColumnForType($docType);
            $patch = ['updated_by' => $actor->id];

            if ($sentColumn !== null) {
                $patch[$sentColumn] = $remaining->contains('is_sent', true);
            }
            if ($docType === 'inss_payment_proof') {
                $patch['inss_paid'] = $remaining->contains('is_paid', true);
            }

            $report->update($patch);
        });

        $this->storage->delete($filePath);
    }

    private function renderAttendancePdfBinary(PayrollPeriod $period, User $actor, ?string $lang): string
    {
        $tenantManager = app(TenantManager::class);
        $previousTenant = $tenantManager->get();
        if ($period->tenant) {
            $tenantManager->set($period->tenant);
        }

        try {
            $synthetic = Request::create('/api/v1/attendance/report', 'GET', [
                'period_type' => 'custom',
                'start_date' => $period->period_start?->format('Y-m-d') ?? now()->startOfMonth()->toDateString(),
                'end_date' => $period->period_end?->format('Y-m-d') ?? now()->endOfMonth()->toDateString(),
            ]);

            $report = app(AttendanceReportService::class)->build($synthetic, null);
            $report['employees'] = EmployeeNameSorter::sortArrayByName($report['employees'] ?? [], ['full_name', 'name', 'employee_name']);
            $report['tenant'] = $period->tenant;

            return PdfDocument::make(
                view: 'pdf.attendance-report',
                data: [
                    'report' => $report,
                    'operatorName' => $actor->name ?: 'Sistema',
                    'isSingleEmployee' => false,
                ],
                paper: 'a4',
                orientation: 'landscape',
                lang: $lang,
            )->output();
        } finally {
            if ($previousTenant !== null) {
                $tenantManager->set($previousTenant);
            } else {
                $tenantManager->clear();
            }
        }
    }

    private function firstOrCreateReport(PayrollPeriod $period, User $actor): PayrollPeriodReport
    {
        $report = PayrollPeriodReport::query()->firstOrCreate(
            ['payroll_period_id' => $period->id],
            [
                'tenant_id' => $period->tenant_id,
                'updated_by' => $actor->id,
            ],
        );

        return $report;
    }

    private function syncReportFromMandatoryDocument(PayrollPeriodReport $report, PayrollPeriodReportDocument $document, User $actor): void
    {
        if ($document->document_type === 'complete_report') {
            $period = $report->period;
            if ($period) {
                $this->syncReportFromCompleteDocument($report, $period, $document, [], $actor);
            }

            return;
        }

        $patch = ['updated_by' => $actor->id];
        $sentColumn = $this->sentColumnForType($document->document_type);

        if ($sentColumn !== null) {
            $patch[$sentColumn] = (bool) $document->is_sent;
        }
        if ($document->document_type === 'inss_payment_proof') {
            $patch['inss_paid'] = (bool) $document->is_paid;
        }

        $report->update($patch);
    }

    /**
     * @param  array<string, mixed>  $validated
     */
    private function syncReportFromCompleteDocument(
        PayrollPeriodReport $report,
        PayrollPeriod $period,
        PayrollPeriodReportDocument $document,
        array $validated,
        User $actor,
    ): void {
        $items = $this->normalizeIncludedItems(
            $validated['included_items'] ?? ($period->totals_snapshot['complete_report_items'] ?? [])
        );

        $isSent = (bool) $document->is_sent;
        $isPaid = (bool) $document->is_paid;

        $patch = [
            'updated_by' => $actor->id,
            'inss_guide_sent' => $isSent && in_array('inss_guide', $items, true),
            'inss_payment_proof_sent' => $isSent && in_array('inss_payment_proof', $items, true),
            'payslips_summary_sent' => $isSent && in_array('payslips_summary_pdf', $items, true),
            'payroll_sheet_sent' => $isSent && in_array('payroll_sheet', $items, true),
            'inss_paid' => $isPaid,
        ];

        if (array_key_exists('title', $validated) && trim((string) $validated['title']) !== '') {
            $patch['title'] = (string) $validated['title'];
        }
        if (array_key_exists('notes', $validated) && $validated['notes'] !== null) {
            $patch['notes'] = (string) $validated['notes'];
        }
        if (array_key_exists('is_summary_complete', $validated)) {
            $isComplete = (bool) $validated['is_summary_complete'];
            $patch['is_summary_complete'] = $isComplete;
            $patch['submitted_at'] = $isComplete ? ($report->submitted_at ?? now()) : null;
        }

        $report->update($patch);
    }

    /**
     * @param  mixed  $rawItems
     * @return array<int, string>
     */
    private function normalizeIncludedItems(mixed $rawItems): array
    {
        if (! is_array($rawItems)) {
            return [];
        }

        return array_values(array_unique(array_filter($rawItems, 'is_string')));
    }

    /**
     * @param  mixed  $rawItems
     */
    private function persistIncludedItems(PayrollPeriod $period, mixed $rawItems): void
    {
        $items = $this->normalizeIncludedItems($rawItems);
        $snapshot = is_array($period->totals_snapshot) ? $period->totals_snapshot : [];
        $snapshot['complete_report_items'] = $items;
        $period->update(['totals_snapshot' => $snapshot]);
    }

    /**
     * @param  mixed  $rawFlags
     * @return array<string, array{sent: bool, paid: bool}>
     */
    private function normalizeNotNeededFlags(mixed $rawFlags): array
    {
        if (! is_array($rawFlags)) {
            return [];
        }

        $normalized = [];
        foreach ($rawFlags as $key => $entry) {
            if (! is_string($key) || ! is_array($entry)) {
                continue;
            }
            $sent = (bool) ($entry['sent'] ?? false);
            $paid = (bool) ($entry['paid'] ?? false);
            if ($sent || $paid) {
                $normalized[$key] = ['sent' => $sent, 'paid' => $paid];
            }
        }

        return $normalized;
    }

    /**
     * @param  mixed  $rawFlags
     */
    private function persistNotNeededFlags(PayrollPeriod $period, mixed $rawFlags): void
    {
        $flags = $this->normalizeNotNeededFlags($rawFlags);
        $snapshot = is_array($period->totals_snapshot) ? $period->totals_snapshot : [];
        $snapshot['not_needed_report_flags'] = $flags;
        $period->update(['totals_snapshot' => $snapshot]);
        $period->totals_snapshot = $snapshot;
    }

    private function mergeDocumentNotNeededFlag(
        PayrollPeriod $period,
        string $key,
        ?bool $sentNotNeeded,
        ?bool $paidNotNeeded,
    ): void {
        $flags = $this->normalizeNotNeededFlags($period->totals_snapshot['not_needed_report_flags'] ?? []);
        $current = $flags[$key] ?? ['sent' => false, 'paid' => false];
        if ($sentNotNeeded !== null) {
            $current['sent'] = $sentNotNeeded;
        }
        if ($paidNotNeeded !== null) {
            $current['paid'] = $paidNotNeeded;
        }
        if ($current['sent'] || $current['paid']) {
            $flags[$key] = $current;
        } else {
            unset($flags[$key]);
        }
        $this->persistNotNeededFlags($period, $flags);
    }

    private function syncDocumentTypeFlags(PayrollPeriodReport $report, string $type, bool $isSent, ?bool $isPaid): void
    {
        $docs = $report->documents()->where('document_type', $type)->get();
        foreach ($docs as $doc) {
            $updates = [
                'is_sent' => $isSent,
                'sent_at' => $isSent ? ($doc->sent_at ?? now()) : null,
            ];
            if ($isPaid !== null) {
                $updates['is_paid'] = $isPaid;
                $updates['paid_at'] = $isPaid ? ($doc->paid_at ?? now()) : null;
            }
            $doc->update($updates);
        }
    }

    private function sentColumnForType(string $type): ?string
    {
        return match ($type) {
            'inss_guide' => 'inss_guide_sent',
            'inss_payment_proof' => 'inss_payment_proof_sent',
            'payslips_summary_pdf' => 'payslips_summary_sent',
            'payroll_sheet' => 'payroll_sheet_sent',
            default => null,
        };
    }
}
