<?php

namespace App\Services\Payroll;

use App\Models\PayrollPeriod;
use App\Models\PayrollRecord;
use App\Services\Signature\PdfSignatureResolver;
use App\Support\EmployeeNameSorter;
use App\Support\PdfDocument;
use App\Support\PdfMergerService;
use Barryvdh\DomPDF\PDF as DomPdfDocument;
use Illuminate\Support\Collection;

class PayslipPdfService
{
    public function __construct(private readonly ?PdfMergerService $merger = null) {}

    public function render(PayrollRecord $record, ?string $lang = null): DomPdfDocument
    {
        $operatorName = auth()->user()?->name
            ?? $record->period?->processedBy?->name
            ?? $record->approvedBy?->name
            ?? 'Sistema';

        return PdfDocument::make(
            view: 'pdf.payslip',
            data: [
                'record' => $record,
                'operatorName' => $operatorName,
            ],
            paper: 'a4',
            orientation: 'portrait',
            lang: $lang,
        );
    }

    /**
     * @param  Collection<int, PayrollRecord>  $records
     * @param  array<int, array<string, mixed>>|null  $digitalSignatures
     */
    public function renderBulk(Collection $records, ?string $lang = null, ?array $digitalSignatures = null): DomPdfDocument
    {
        $sortedRecords = EmployeeNameSorter::sortPayrollRecords($records);
        $first = $sortedRecords->first();
        $operatorName = auth()->user()?->name
            ?? $first?->period?->processedBy?->name
            ?? $first?->approvedBy?->name
            ?? 'Sistema';

        $data = [
            'records' => $sortedRecords,
            'operatorName' => $operatorName,
        ];
        if ($digitalSignatures !== null) {
            $data['digitalSignatures'] = $digitalSignatures;
        }

        return PdfDocument::make(
            view: 'pdf.payslips-bulk',
            data: $data,
            paper: 'a4',
            orientation: 'portrait',
            lang: $lang,
        );
    }

    /**
     * Render large batches of payslips in bounded memory chunks and return the ordered PDF binaries.
     *
     * @param  Collection<int, PayrollRecord>  $records
     * @return array<int, string>
     */
    public function renderBulkChunks(Collection $records, ?string $lang = null, int $chunkSize = 10): array
    {
        PdfDocument::ensureExecutionHeadroom(300, '768M');

        $sortedRecords = EmployeeNameSorter::sortPayrollRecords($records);
        if ($sortedRecords->isEmpty()) {
            return [];
        }

        $digitalSignatures = PdfSignatureResolver::resolveFromViewData(['records' => $sortedRecords]);

        if ($sortedRecords->count() <= $chunkSize) {
            return [$this->renderBulk($sortedRecords, $lang, $digitalSignatures)->output()];
        }

        $chunks = [];
        foreach ($sortedRecords->chunk(max(1, $chunkSize)) as $slice) {
            if ((int) ini_get('max_execution_time') > 0) {
                @set_time_limit(300);
            }
            $pdf = $this->renderBulk($slice->values(), $lang, $digitalSignatures);
            $chunks[] = $pdf->output();
            unset($pdf);
            gc_collect_cycles();
        }

        return $chunks;
    }

    /**
     * Render large batches of payslips in bounded memory chunks and merge them into one PDF binary.
     *
     * @param  Collection<int, PayrollRecord>  $records
     */
    public function renderBulkBinary(Collection $records, ?string $lang = null, int $chunkSize = 10): string
    {
        $chunks = $this->renderBulkChunks($records, $lang, $chunkSize);
        if (count($chunks) === 1) {
            return $chunks[0];
        }

        $merger = $this->merger ?? app(PdfMergerService::class);

        return $merger->merge($chunks);
    }

    public function renderPeriod(PayrollPeriod $period, ?string $lang = null): DomPdfDocument
    {
        $records = $period->relationLoaded('records')
            ? $period->records
            : $period->records()->with(['employee.department', 'employee.position', 'contract.position', 'items.deduction'])->get();
        $period->setRelation('records', EmployeeNameSorter::sortPayrollRecords($records));

        $operatorName = auth()->user()?->name
            ?? $period->processedBy?->name
            ?? $period->approvedBy?->name
            ?? 'Sistema';

        return PdfDocument::make(
            view: 'pdf.payroll-period',
            data: [
                'period' => $period,
                'operatorName' => $operatorName,
            ],
            paper: 'a4',
            orientation: 'landscape',
            lang: $lang,
        );
    }
}
