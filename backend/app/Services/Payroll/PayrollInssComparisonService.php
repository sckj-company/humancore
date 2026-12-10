<?php

namespace App\Services\Payroll;

use App\Models\PayrollInssComparison;
use App\Models\PayrollPeriod;
use App\Models\PayrollRecord;
use App\Models\User;
use App\Services\CloudinaryService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use PhpOffice\PhpSpreadsheet\IOFactory;
use RuntimeException;
use Symfony\Component\Process\Process;

class PayrollInssComparisonService
{
    /**
     * Estados considerados "calculado para frente".
     *
     * @var array<int, string>
     */
    public const ELIGIBLE_STATUSES = [
        'completed',
        'pending_validation',
        'pending_approval',
        'approved',
        'paid',
        'closed',
    ];

    /**
     * @param  array<int, int>|null  $allowedDeptIds
     * @return array<string, mixed>
     */
    public function buildOverview(
        ?int $periodId = null,
        ?array $allowedDeptIds = null,
        ?int $month = null,
        ?int $year = null,
    ): array {
        $availablePeriods = PayrollPeriod::query()
            ->whereIn('status', self::ELIGIBLE_STATUSES)
            ->orderByDesc('period_start')
            ->orderByDesc('id')
            ->limit(24)
            ->get(['id', 'name', 'period_type', 'period_start', 'period_end', 'status']);

        $period = null;
        if ($periodId !== null) {
            $period = PayrollPeriod::query()
                ->whereIn('status', self::ELIGIBLE_STATUSES)
                ->find($periodId);
        } elseif ($month !== null || $year !== null) {
            $targetYear = $year ?? (int) now()->year;
            $periodQuery = PayrollPeriod::query()
                ->whereIn('status', self::ELIGIBLE_STATUSES);

            if ($month !== null && $month >= 1 && $month <= 12) {
                $start = sprintf('%04d-%02d-01', $targetYear, $month);
                $end = date('Y-m-t', strtotime($start));
                $periodQuery->whereDate('period_start', '<=', $end)
                    ->whereDate('period_end', '>=', $start);
            } else {
                $periodQuery->whereDate('period_start', '>=', "{$targetYear}-01-01")
                    ->whereDate('period_start', '<=', "{$targetYear}-12-31");
            }

            $period = (clone $periodQuery)
                ->whereHas('records')
                ->orderByDesc('period_start')
                ->orderByDesc('id')
                ->first()
                ?? $periodQuery->orderByDesc('period_start')->orderByDesc('id')->first();
        } else {
            $period = PayrollPeriod::query()
                ->whereIn('status', self::ELIGIBLE_STATUSES)
                ->whereHas('records')
                ->orderByDesc('period_start')
                ->orderByDesc('id')
                ->first()
                ?? $availablePeriods->first();
        }

        if ($period === null) {
            return [
                'period' => null,
                'available_periods' => $availablePeriods->map(fn (PayrollPeriod $p) => [
                    'id' => $p->id,
                    'name' => $p->displayName(),
                    'period_start' => $p->period_start?->format('Y-m-d'),
                    'period_end' => $p->period_end?->format('Y-m-d'),
                    'status' => $p->status,
                ])->values()->all(),
                'rows' => [],
                'totals' => $this->emptyTotals(),
                'saved_comparison' => null,
            ];
        }

        $records = $period->records()
            ->when($allowedDeptIds !== null, fn ($q) => $q->whereHas('employee', fn ($eq) => $eq->whereIn('department_id', $allowedDeptIds)))
            ->orderByRaw('CASE WHEN payroll_records.sort_order IS NULL THEN 1 ELSE 0 END ASC')
            ->orderBy('payroll_records.sort_order', 'asc')
            ->orderBy('payroll_records.id', 'asc')
            ->with(['employee.department', 'items'])
            ->get();

        $rows = $this->mapRecordsToInssRows($records);
        $totals = $this->calculateSystemTotals($rows);
        $savedComparison = PayrollInssComparison::query()
            ->where('tenant_id', $period->tenant_id)
            ->where('payroll_period_id', $period->id)
            ->first();

        return [
            'period' => [
                'id' => $period->id,
                'name' => $period->displayName(),
                'period_type' => $period->period_type,
                'period_start' => $period->period_start?->format('Y-m-d'),
                'period_end' => $period->period_end?->format('Y-m-d'),
                'status' => $period->status,
            ],
            'available_periods' => $availablePeriods->map(fn (PayrollPeriod $p) => [
                'id' => $p->id,
                'name' => $p->displayName(),
                'period_start' => $p->period_start?->format('Y-m-d'),
                'period_end' => $p->period_end?->format('Y-m-d'),
                'status' => $p->status,
            ])->values()->all(),
            'rows' => $rows->values()->all(),
            'totals' => $totals,
            'saved_comparison' => $savedComparison ? $this->formatSavedComparison($savedComparison) : null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function formatSavedComparison(PayrollInssComparison $saved): array
    {
        $payload = is_array($saved->report_payload) ? $saved->report_payload : [];

        $aligned = (bool) $saved->aligned;
        $totalIssues = (int) $saved->total_issues;

        if (is_array($payload['rows'] ?? null)) {
            $matchedAligned = 0;
            $matchedWithDiff = 0;
            $onlyInPdf = 0;
            $onlyInSystem = 0;

            $payload['rows'] = array_map(function ($row) use (&$matchedAligned, &$matchedWithDiff, &$onlyInPdf, &$onlyInSystem) {
                if (! is_array($row)) {
                    return $row;
                }

                $diffs = array_values(array_filter(
                    is_array($row['differences'] ?? null) ? $row['differences'] : [],
                    fn ($d): bool => is_array($d) && ($d['field'] ?? null) !== 'social_security_id',
                ));
                $row['differences'] = $diffs;

                $status = $row['status'] ?? 'aligned';
                if ($status === 'mismatch' && $diffs === []) {
                    $status = 'aligned';
                    $row['status'] = 'aligned';
                }

                if ($status === 'aligned') {
                    $matchedAligned++;
                } elseif ($status === 'mismatch') {
                    $matchedWithDiff++;
                } elseif ($status === 'only_in_pdf') {
                    $onlyInPdf++;
                } elseif ($status === 'only_in_system') {
                    $onlyInSystem++;
                }

                return $row;
            }, $payload['rows']);

            $totalsDiffCount = count(is_array($payload['totals_differences'] ?? null) ? $payload['totals_differences'] : []);
            $totalIssues = $matchedWithDiff + $onlyInPdf + $onlyInSystem + $totalsDiffCount;
            $aligned = $totalIssues === 0;
            $payload['summary'] = [
                'matched_aligned' => $matchedAligned,
                'matched_with_differences' => $matchedWithDiff,
                'only_in_pdf' => $onlyInPdf,
                'only_in_system' => $onlyInSystem,
                'total_issues' => $totalIssues,
            ];
        }

        return array_merge($payload, [
            'id' => $saved->id,
            'pdf_url' => $saved->pdf_url,
            'pdf_filename' => $saved->pdf_filename,
            'pdf_total_inss' => (float) $saved->pdf_total_inss,
            'system_total_inss' => (float) $saved->system_total_inss,
            'aligned' => $aligned,
            'total_issues' => $totalIssues,
            'compared_at' => $saved->compared_at?->toIso8601String(),
        ]);
    }

    /**
     * @param  array<string, mixed>  $report
     */
    public function persistComparison(
        array $report,
        UploadedFile $pdfFile,
        CloudinaryService $cloudinary,
        ?User $actor = null,
        ?string $displayFilename = null,
    ): PayrollInssComparison {
        $periodId = (int) ($report['period']['id'] ?? 0);
        $period = PayrollPeriod::query()->findOrFail($periodId);
        $tenantId = (int) $period->tenant_id;

        $refDate = $period->period_start ?? $period->period_end ?? now();
        $year = (int) $refDate->format('Y');
        $month = (int) $refDate->format('m');

        $existing = PayrollInssComparison::query()
            ->where('tenant_id', $tenantId)
            ->where('payroll_period_id', $periodId)
            ->first();

        $upload = $cloudinary->upload(
            $pdfFile,
            "humancore/inss-comparisons/{$tenantId}/{$year}-".str_pad((string) $month, 2, '0', STR_PAD_LEFT),
            'auto',
        );

        if ($existing && ! empty($existing->pdf_public_id)) {
            try {
                $cloudinary->delete($existing->pdf_public_id, 'raw');
            } catch (\Throwable) {
                // Non-fatal cleanup failure
            }
        }

        $pdfTotalInss = (float) ($report['pdf_meta']['totals']['total_inss'] ?? 0);
        $systemTotalInss = (float) ($report['system_totals']['total_inss'] ?? 0);

        return PayrollInssComparison::query()->updateOrCreate(
            [
                'tenant_id' => $tenantId,
                'payroll_period_id' => $periodId,
            ],
            [
                'year' => $year,
                'month' => $month,
                'pdf_url' => $upload['url'],
                'pdf_public_id' => $upload['public_id'] ?: null,
                'pdf_filename' => Str::limit($displayFilename ?: $pdfFile->getClientOriginalName(), 255, ''),
                'pdf_total_inss' => round($pdfTotalInss, 2),
                'system_total_inss' => round($systemTotalInss, 2),
                'aligned' => (bool) ($report['aligned'] ?? false),
                'total_issues' => (int) ($report['summary']['total_issues'] ?? 0),
                'totals_differences' => $report['totals_differences'] ?? [],
                'report_payload' => $report,
                'compared_by' => $actor?->id,
                'compared_at' => now(),
            ],
        );
    }

    public function findSavedComparison(?int $periodId = null, ?int $month = null, ?int $year = null): ?PayrollInssComparison
    {
        if ($periodId !== null) {
            return PayrollInssComparison::query()
                ->where('payroll_period_id', $periodId)
                ->first();
        }

        $overview = $this->buildOverview(null, null, $month, $year);
        if (! empty($overview['period']['id'])) {
            return PayrollInssComparison::query()
                ->where('payroll_period_id', (int) $overview['period']['id'])
                ->first();
        }

        return null;
    }

    /**
     * Verifica se o mês/ano extraído do PDF do INSS difere do período selecionado.
     *
     * @param  array<string, mixed>  $report
     * @return array<string, mixed>
     */
    public function evaluateMonthMismatch(array $report, ?int $selectedMonth = null, ?int $selectedYear = null): array
    {
        $targetMonth = $selectedMonth;
        $targetYear = $selectedYear;

        if (($targetMonth === null || $targetYear === null) && ! empty($report['period']['period_start'])) {
            $parts = explode('-', (string) $report['period']['period_start']);
            if (count($parts) >= 2) {
                $targetYear ??= (int) $parts[0];
                $targetMonth ??= (int) $parts[1];
            }
        }

        $pdfLabel = $report['pdf_meta']['month_label'] ?? null;
        $parsed = $this->parseMonthYearFromLabel(is_string($pdfLabel) ? $pdfLabel : null);

        $mismatch = false;
        if ($parsed !== null && $targetMonth !== null) {
            if ($parsed['month'] !== $targetMonth) {
                $mismatch = true;
            } elseif ($parsed['year'] !== null && $targetYear !== null && $parsed['year'] !== $targetYear) {
                $mismatch = true;
            }
        }

        $warning = null;
        if ($mismatch) {
            $targetFormatted = $targetMonth !== null && $targetYear !== null
                ? sprintf('%02d/%04d', $targetMonth, $targetYear)
                : (string) ($report['period']['name'] ?? 'selecionado');
            $warning = "O PDF do INSS refere-se a \"{$pdfLabel}\", que é diferente do mês selecionado ({$targetFormatted}). A comparação é exibida apenas para consulta e não foi guardada nem enviada para o Cloudinary.";
        }

        $report['month_mismatch'] = $mismatch;
        $report['month_mismatch_warning'] = $warning;

        return $report;
    }

    /**
     * @return array{month: int, year: ?int}|null
     */
    public function parseMonthYearFromLabel(?string $label): ?array
    {
        if (! is_string($label) || trim($label) === '') {
            return null;
        }

        $normalized = mb_strtolower(trim($label));
        $normalized = strtr($normalized, [
            'á' => 'a', 'à' => 'a', 'â' => 'a', 'ã' => 'a',
            'é' => 'e', 'ê' => 'e',
            'í' => 'i',
            'ó' => 'o', 'ô' => 'o', 'õ' => 'o',
            'ú' => 'u',
            'ç' => 'c',
        ]);

        $months = [
            'janeiro' => 1, 'fevereiro' => 2, 'marco' => 3, 'abril' => 4,
            'maio' => 5, 'junho' => 6, 'julho' => 7, 'agosto' => 8,
            'setembro' => 9, 'outubro' => 10, 'novembro' => 11, 'dezembro' => 12,
        ];

        $year = null;
        if (preg_match('/\b(20\d{2})\b/', $normalized, $ym)) {
            $year = (int) $ym[1];
        }

        foreach ($months as $name => $num) {
            if (str_contains($normalized, $name)) {
                return ['month' => $num, 'year' => $year];
            }
        }

        if (preg_match('/\b(\d{1,2})[\/\-](20\d{2})\b/', $normalized, $m)) {
            $month = (int) $m[1];
            if ($month >= 1 && $month <= 12) {
                return ['month' => $month, 'year' => (int) $m[2]];
            }
        }

        if (preg_match('/\b(20\d{2})[\/\-](\d{1,2})\b/', $normalized, $m)) {
            $month = (int) $m[2];
            if ($month >= 1 && $month <= 12) {
                return ['month' => $month, 'year' => (int) $m[1]];
            }
        }

        return null;
    }

    /**
     * @param  array<int, int>|null  $allowedDeptIds
     * @return array<string, mixed>
     */
    public function compareWithPdf(UploadedFile $file, ?int $periodId = null, ?array $allowedDeptIds = null): array
    {
        return $this->compareWithFile($file, $periodId, $allowedDeptIds);
    }

    /**
     * @param  array<int, int>|null  $allowedDeptIds
     * @return array<string, mixed>
     */
    public function compareWithFile(UploadedFile $file, ?int $periodId = null, ?array $allowedDeptIds = null): array
    {
        return $this->compareWithFiles([$file], $periodId, $allowedDeptIds);
    }

    /**
     * Compara um ou mais ficheiros (PDF, Excel ou CSV) com a folha salarial do sistema.
     *
     * @param  array<int, UploadedFile>  $files
     * @param  array<int, int>|null  $allowedDeptIds
     * @return array<string, mixed>
     */
    public function compareWithFiles(array $files, ?int $periodId = null, ?array $allowedDeptIds = null): array
    {
        if ($files === []) {
            throw new RuntimeException('Nenhum ficheiro enviado para comparação.');
        }

        $mergedRows = [];
        $monthLabel = null;
        $allFilesHaveFooterTotals = true;
        $summedFooterTotals = [];

        foreach ($files as $file) {
            $parsed = $this->parseFileToInssStructure($file);

            if ($monthLabel === null && ! empty($parsed['month_label'])) {
                $monthLabel = $parsed['month_label'];
            }

            foreach (($parsed['rows'] ?? []) as $row) {
                $mergedRows[] = $row;
            }

            $ft = $parsed['footer_totals'] ?? [];
            if (empty($ft) || ! isset($ft['total_inss'])) {
                $allFilesHaveFooterTotals = false;
            } else {
                foreach ($ft as $k => $v) {
                    $summedFooterTotals[$k] = round(($summedFooterTotals[$k] ?? 0.0) + (float) $v, 2);
                }
            }
        }

        $mergedParsed = [
            'month_label' => $monthLabel,
            'rows' => $mergedRows,
            'footer_totals' => $allFilesHaveFooterTotals ? $summedFooterTotals : [],
        ];

        return $this->compareParsedPdfWithSystem($mergedParsed, $periodId, $allowedDeptIds);
    }

    /**
     * @return array{month_label: ?string, rows: array<int, array<string, mixed>>, footer_totals: array<string, float>}
     */
    public function parseFileToInssStructure(UploadedFile $file): array
    {
        $ext = strtolower($file->getClientOriginalExtension() ?: $file->guessExtension() ?: '');

        if (in_array($ext, ['xlsx', 'xls', 'csv'], true)) {
            return $this->parseInssSpreadsheet($file);
        }

        $text = '';
        try {
            $text = $this->extractPdfText($file);
        } catch (RuntimeException $e) {
            if (! filled(config('services.groq.key'))) {
                throw $e;
            }
        }

        $parsed = null;
        if ($text !== '') {
            $regexParsed = $this->parseInssVirtualPdf($text);
            if (! empty($regexParsed['rows'])) {
                $parsed = $regexParsed;
            }
        }

        if ($parsed === null && filled(config('services.groq.key'))) {
            try {
                $aiParsed = $this->parseInssPdfWithAi($file, $text !== '' ? $text : null);
                if (! empty($aiParsed['rows'])) {
                    $parsed = $aiParsed;
                }
            } catch (\Throwable $e) {
                Log::warning('PayrollInssComparisonService: falha na extração por IA Groq, a usar fallback regex.', [
                    'error' => $e->getMessage(),
                ]);
            }
        }

        if ($parsed === null) {
            if ($text === '') {
                $text = $this->extractPdfText($file);
            }
            $parsed = $this->parseInssVirtualPdf($text);
        }

        return $parsed;
    }

    /**
     * Faz o parsing de um ficheiro Excel/CSV exportado do portal INSS Virtual.
     *
     * @return array{month_label: ?string, rows: array<int, array<string, mixed>>, footer_totals: array<string, float>}
     */
    public function parseInssSpreadsheet(UploadedFile $file): array
    {
        $realPath = $file->getRealPath();
        if (! $realPath || ! is_file($realPath)) {
            throw new RuntimeException('Ficheiro Excel/CSV inválido ou inacessível.');
        }

        $spreadsheet = IOFactory::load($realPath);
        $sheet = $spreadsheet->getActiveSheet();
        $highestRow = $sheet->getHighestDataRow();
        $highestColumn = $sheet->getHighestDataColumn();

        if ($highestRow < 2) {
            return [
                'month_label' => null,
                'rows' => [],
                'footer_totals' => [],
            ];
        }

        $rawRows = $sheet->rangeToArray("A1:{$highestColumn}{$highestRow}", null, true, false, false);

        $monthLabel = null;
        $headerRowIndex = null;
        $columnMap = [];

        $scanLimit = min(25, count($rawRows));
        for ($r = 0; $r < $scanLimit; $r++) {
            $rowText = trim(implode(' ', array_map(static fn ($v): string => trim((string) ($v ?? '')), $rawRows[$r])));
            if ($monthLabel === null && $rowText !== '' && preg_match('/FOLHA\s+DE\s+REMUNERA[ÇC][ÕO]ES\s+DO\s+M[ÊE]S\s+DE\s+([^\r\n]+)/iu', $rowText, $m)) {
                $monthLabel = trim($m[1]);
            }

            $candidateMap = [];
            foreach ($rawRows[$r] as $colIdx => $cell) {
                $canonical = $this->mapInssSpreadsheetHeader((string) ($cell ?? ''));
                if ($canonical !== null && ! in_array($canonical, $candidateMap, true)) {
                    $candidateMap[$colIdx] = $canonical;
                }
            }

            if (count($candidateMap) >= 2 && in_array('name', $candidateMap, true)) {
                $headerRowIndex = $r;
                $columnMap = $candidateMap;
                break;
            }
        }

        if ($headerRowIndex === null || $columnMap === []) {
            return [
                'month_label' => $monthLabel,
                'rows' => [],
                'footer_totals' => [],
            ];
        }

        $rows = [];
        $footerTotals = [];

        $colByField = array_flip($columnMap);

        for ($r = $headerRowIndex + 1; $r < count($rawRows); $r++) {
            $rawRow = $rawRows[$r];
            $joinedText = trim(implode(' ', array_map(static fn ($v): string => trim((string) ($v ?? '')), $rawRow)));
            if ($joinedText === '') {
                continue;
            }

            // Captura totais de rodapé se existirem na folha Excel
            if (preg_match('/Total\s+Remunera[çc][õo]es/iu', $joinedText)) {
                $baseCell = isset($colByField['base_salary']) ? $rawRow[$colByField['base_salary']] : null;
                $addCell = isset($colByField['additional_remunerations']) ? $rawRow[$colByField['additional_remunerations']] : null;
                $totCell = isset($colByField['total']) ? $rawRow[$colByField['total']] : null;
                if ($baseCell !== null && $baseCell !== '') {
                    $footerTotals['total_base_salary'] = $this->parseFlexibleNumber($baseCell);
                }
                if ($addCell !== null && $addCell !== '') {
                    $footerTotals['total_additional_remunerations'] = $this->parseFlexibleNumber($addCell);
                }
                if ($totCell !== null && $totCell !== '') {
                    $footerTotals['total_inss_base'] = $this->parseFlexibleNumber($totCell);
                }
                continue;
            }

            if (preg_match('/Total\s+Parcela\s+Segurado/iu', $joinedText)) {
                $totCell = isset($colByField['total']) ? $rawRow[$colByField['total']] : null;
                if ($totCell !== null && $totCell !== '') {
                    $footerTotals['total_employee_inss'] = $this->parseFlexibleNumber($totCell);
                }
                continue;
            }

            if (preg_match('/Total\s+Parcela\s+Contribuinte/iu', $joinedText)) {
                $totCell = isset($colByField['total']) ? $rawRow[$colByField['total']] : null;
                if ($totCell !== null && $totCell !== '') {
                    $footerTotals['total_employer_inss'] = $this->parseFlexibleNumber($totCell);
                }
                continue;
            }

            if (preg_match('/Total\s+Contribui[çc][õo]es/iu', $joinedText)) {
                $totCell = isset($colByField['total']) ? $rawRow[$colByField['total']] : null;
                if ($totCell !== null && $totCell !== '') {
                    $footerTotals['total_inss'] = $this->parseFlexibleNumber($totCell);
                }
                continue;
            }

            $nameRaw = isset($colByField['name']) ? (string) ($rawRow[$colByField['name']] ?? '') : '';
            $name = trim((string) preg_replace('/\s+/u', ' ', $nameRaw));
            $nissRaw = isset($colByField['social_security_id']) ? (string) ($rawRow[$colByField['social_security_id']] ?? '') : '';
            $niss = trim((string) preg_replace('/\D+/', '', $nissRaw));

            if ($name === '' && $niss === '') {
                continue;
            }
            if (preg_match('/^(total|subtotal|mostrando|exportar|guia)\b/iu', $name)) {
                continue;
            }

            $employeeRate = isset($colByField['employee_rate']) ? $this->parseExcelRate($rawRow[$colByField['employee_rate']] ?? null, 3.0) : 3.0;
            $employerRate = isset($colByField['employer_rate']) ? $this->parseExcelRate($rawRow[$colByField['employer_rate']] ?? null, 8.0) : 8.0;

            $hasBase = isset($colByField['base_salary']) && trim((string) ($rawRow[$colByField['base_salary']] ?? '')) !== '';
            $hasAdd = isset($colByField['additional_remunerations']) && trim((string) ($rawRow[$colByField['additional_remunerations']] ?? '')) !== '';
            $hasTotal = isset($colByField['total']) && trim((string) ($rawRow[$colByField['total']] ?? '')) !== '';

            $baseSalary = $hasBase ? $this->parseFlexibleNumber($rawRow[$colByField['base_salary']]) : 0.0;
            $additional = $hasAdd ? $this->parseFlexibleNumber($rawRow[$colByField['additional_remunerations']]) : 0.0;
            $total = $hasTotal ? $this->parseFlexibleNumber($rawRow[$colByField['total']]) : round($baseSalary + $additional, 2);

            if (! $hasBase && $total > 0) {
                $baseSalary = max(0.0, round($total - $additional, 2));
            }

            $rows[] = [
                'name' => $name,
                'social_security_id' => $niss,
                'employee_rate' => $employeeRate,
                'employer_rate' => $employerRate,
                'base_salary' => $baseSalary,
                'additional_remunerations' => $additional,
                'total' => $total,
                'employee_inss' => round($total * ($employeeRate / 100), 2),
                'employer_inss' => round($total * ($employerRate / 100), 2),
            ];
        }

        return [
            'month_label' => $monthLabel,
            'rows' => $rows,
            'footer_totals' => $footerTotals,
        ];
    }

    private function parseExcelRate(mixed $raw, float $default): float
    {
        if ($raw === null || trim((string) $raw) === '') {
            return $default;
        }

        $str = trim((string) $raw);
        $hasPercentSign = str_contains($str, '%');
        $val = $this->parseFlexibleNumber($str);
        if ($val <= 0) {
            return $default;
        }
        // Excel guarda células percentuais (ex.: 3%) como 0.03
        if (! $hasPercentSign && $val > 0 && $val < 1) {
            return round($val * 100, 2);
        }

        return $val;
    }

    private function mapInssSpreadsheetHeader(string $header): ?string
    {
        $norm = trim(Str::ascii(mb_strtolower($header)));
        $norm = trim((string) preg_replace('/[^a-z0-9]+/', ' ', $norm));
        if ($norm === '') {
            return null;
        }

        $map = [
            'name' => ['nome', 'nome completo', 'nome do funcionario', 'nome funcionario', 'funcionario', 'trabalhador', 'colaborador', 'segurado', 'full name', 'name', 'employee'],
            'social_security_id' => ['inscricao no inss', 'inscricao inss', 'n inss', 'no inss', 'inss', 'niss', 'seguranca social', 'n seg social', 'social security', 'social security id'],
            'employee_rate' => ['taxa segurado', 'taxa trabalhador', 'employee rate'],
            'employer_rate' => ['taxa contribuinte', 'taxa entidade', 'taxa empregador', 'employer rate'],
            'base_salary' => ['salario base', 'vencimento base', 'remuneracao base', 'base salary', 'salario'],
            'additional_remunerations' => ['remuneracoes adicionais', 'adicionais', 'remuneracao adicional', 'additional remunerations'],
            'total' => ['total', 'total remuneracoes', 'base inss', 'remuneracao total'],
        ];

        foreach ($map as $field => $aliases) {
            if (in_array($norm, $aliases, true)) {
                return $field;
            }
        }

        return null;
    }

    /**
     * Extrai os registos da folha do INSS usando a API Groq (texto por página com fallback visual para PDFs digitalizados).
     *
     * @return array{month_label: ?string, rows: array<int, array<string, mixed>>, footer_totals: array<string, float>}
     */
    public function parseInssPdfWithAi(UploadedFile $pdfFile, ?string $extractedText = null): array
    {
        $apiKey = (string) config('services.groq.key');
        if (trim($apiKey) === '') {
            throw new RuntimeException('Chave da API Groq não configurada.');
        }

        $monthLabel = null;
        $rows = [];
        $footerTotals = [];

        $text = $extractedText;
        if ($text === null) {
            try {
                $text = $this->extractPdfText($pdfFile);
            } catch (RuntimeException) {
                $text = '';
            }
        }

        $pages = collect(explode("\f", $text))
            ->map(fn (string $page): string => trim($page))
            ->filter(fn (string $page): bool => $page !== '')
            ->values();

        if ($pages->isNotEmpty()) {
            foreach ($pages->chunk(2) as $chunk) {
                $chunkText = $chunk->implode("\n\n--- PÁGINA SEGUINTE ---\n\n");
                $decoded = $this->callGroqForInssExtraction([[
                    'type' => 'text',
                    'text' => $this->inssAiPrompt()."\n\nTexto extraído do PDF:\n".$chunkText,
                ]]);
                $this->mergeAiInssChunk($decoded, $monthLabel, $rows, $footerTotals);
            }
        } else {
            $realPath = $pdfFile->getRealPath();
            if (! $realPath || ! is_file($realPath)) {
                throw new RuntimeException('Ficheiro PDF inválido ou inacessível.');
            }

            $tempDir = sys_get_temp_dir().'/humancore-inss-ocr-'.Str::uuid();
            File::makeDirectory($tempDir, 0700, true);
            try {
                $prefix = $tempDir.'/page';
                $render = new Process(['pdftoppm', '-jpeg', '-scale-to', '1800', $realPath, $prefix]);
                $render->setTimeout(120);
                $render->run();
                if (! $render->isSuccessful()) {
                    throw new RuntimeException('Não foi possível converter as páginas do PDF para leitura por IA.');
                }

                $pagePaths = glob($prefix.'-*.jpg') ?: [];
                sort($pagePaths, SORT_NATURAL);
                if ($pagePaths === []) {
                    throw new RuntimeException('Nenhuma página foi gerada a partir do PDF.');
                }

                foreach (array_chunk($pagePaths, 2) as $chunkPaths) {
                    $content = [['type' => 'text', 'text' => $this->inssAiPrompt()]];
                    foreach ($chunkPaths as $pagePath) {
                        $bytes = file_get_contents($pagePath);
                        if ($bytes === false) {
                            continue;
                        }
                        $content[] = [
                            'type' => 'image_url',
                            'image_url' => ['url' => 'data:image/jpeg;base64,'.base64_encode($bytes)],
                        ];
                    }
                    $decoded = $this->callGroqForInssExtraction($content);
                    $this->mergeAiInssChunk($decoded, $monthLabel, $rows, $footerTotals);
                }
            } finally {
                File::deleteDirectory($tempDir);
            }
        }

        if ($monthLabel === null && $text !== '' && preg_match('/FOLHA\s+DE\s+REMUNERA[ÇC][ÕO]ES\s+DO\s+M[ÊE]S\s+DE\s+([^\r\n]+)/iu', $text, $m)) {
            $monthLabel = trim($m[1]);
        }

        return [
            'month_label' => $monthLabel,
            'rows' => $rows,
            'footer_totals' => $footerTotals,
        ];
    }

    /**
     * @param  array<int, array<string, mixed>>  $content
     * @return array<string, mixed>
     */
    private function callGroqForInssExtraction(array $content): array
    {
        $baseUrl = rtrim((string) config('services.groq.base_url'), '/');
        $response = Http::timeout(90)
            ->connectTimeout(10)
            ->retry(2, 600, null, false)
            ->withToken((string) config('services.groq.key'))
            ->post($baseUrl.'/chat/completions', [
                'model' => config('services.groq.model'),
                'temperature' => 0,
                'max_completion_tokens' => 8192,
                'response_format' => ['type' => 'json_object'],
                'messages' => [[
                    'role' => 'user',
                    'content' => $content,
                ]],
            ]);

        if (! $response->successful()) {
            throw new RuntimeException('Falha na comunicação com o serviço de IA Groq (HTTP '.$response->status().').');
        }

        $raw = data_get($response->json(), 'choices.0.message.content');
        if (! is_string($raw) || trim($raw) === '') {
            throw new RuntimeException('O serviço de IA Groq devolveu uma resposta vazia.');
        }

        $decoded = json_decode($raw, true);
        if (! is_array($decoded)) {
            if (preg_match('/\{.*\}/s', $raw, $m)) {
                $decoded = json_decode($m[0], true);
            }
        }

        if (! is_array($decoded)) {
            throw new RuntimeException('Não foi possível interpretar o JSON devolvido pelo serviço de IA.');
        }

        return $decoded;
    }

    /**
     * @param  array<string, mixed>  $decoded
     * @param  array<int, array<string, mixed>>  $rows
     * @param  array<string, float>  $footerTotals
     */
    private function mergeAiInssChunk(array $decoded, ?string &$monthLabel, array &$rows, array &$footerTotals): void
    {
        if ($monthLabel === null && is_string($decoded['month_label'] ?? null) && trim($decoded['month_label']) !== '') {
            $monthLabel = trim($decoded['month_label']);
        }

        foreach (($decoded['rows'] ?? []) as $item) {
            if (! is_array($item)) {
                continue;
            }
            $name = trim((string) preg_replace('/\s+/', ' ', (string) ($item['name'] ?? '')));
            $niss = trim((string) preg_replace('/\D+/', '', (string) ($item['social_security_id'] ?? '')));
            if ($name === '' && $niss === '') {
                continue;
            }

            $employeeRate = $this->parseFlexibleNumber($item['employee_rate'] ?? 3.0);
            $employerRate = $this->parseFlexibleNumber($item['employer_rate'] ?? 8.0);
            if ($employeeRate <= 0) {
                $employeeRate = 3.0;
            }
            if ($employerRate <= 0) {
                $employerRate = 8.0;
            }

            $baseSalary = $this->parseFlexibleNumber($item['base_salary'] ?? 0);
            $additional = $this->parseFlexibleNumber($item['additional_remunerations'] ?? 0);
            $total = $this->parseFlexibleNumber($item['total'] ?? ($baseSalary + $additional));

            $rows[] = [
                'name' => $name,
                'social_security_id' => $niss,
                'employee_rate' => $employeeRate,
                'employer_rate' => $employerRate,
                'base_salary' => $baseSalary,
                'additional_remunerations' => $additional,
                'total' => $total,
                'employee_inss' => round($total * ($employeeRate / 100), 2),
                'employer_inss' => round($total * ($employerRate / 100), 2),
            ];
        }

        $footer = $decoded['footer_totals'] ?? null;
        if (is_array($footer)) {
            foreach ([
                'total_base_salary',
                'total_additional_remunerations',
                'total_inss_base',
                'total_employee_inss',
                'total_employer_inss',
                'total_inss',
            ] as $key) {
                if (array_key_exists($key, $footer) && $footer[$key] !== null && $footer[$key] !== '') {
                    $footerTotals[$key] = $this->parseFlexibleNumber($footer[$key]);
                }
            }
        }
    }

    private function inssAiPrompt(): string
    {
        return 'Extract all employee rows from this Angolan INSS Virtual "Folha de Remunerações" PDF. '
            .'Join multi-line employee names into one full name string without truncation. '
            .'Return JSON only with keys: '
            .'month_label (string or null, e.g. "NOVEMBRO DE 2026"), '
            .'rows (array of {name: string, social_security_id: string, employee_rate: number, employer_rate: number, base_salary: number, additional_remunerations: number, total: number}), '
            .'footer_totals (object or null with {total_base_salary, total_additional_remunerations, total_inss_base, total_employee_inss, total_employer_inss, total_inss}). '
            .'Use plain decimal numbers (e.g. 100000.00). Never invent rows.';
    }

    private function parseFlexibleNumber(mixed $raw): float
    {
        if (is_int($raw) || is_float($raw)) {
            return round((float) $raw, 2);
        }

        $str = trim((string) $raw);
        if ($str === '') {
            return 0.0;
        }
        $str = str_replace(['%', ' '], '', $str);

        if (preg_match('/^\d{1,3}(\.\d{3})*,\d{1,2}$/', $str) || (str_contains($str, ',') && ! str_contains($str, '.'))) {
            return $this->parsePtNumber($str);
        }

        $clean = str_replace(',', '', $str);

        return round((float) $clean, 2);
    }

    /**
     * @param  array<string, mixed>  $parsed
     * @param  array<int, int>|null  $allowedDeptIds
     * @return array<string, mixed>
     */
    public function compareParsedPdfWithSystem(array $parsed, ?int $periodId = null, ?array $allowedDeptIds = null): array
    {
        $overview = $this->buildOverview($periodId, $allowedDeptIds);
        if ($overview['period'] === null) {
            throw new RuntimeException('Não existe nenhuma folha salarial no estado calculado (ou posterior) para comparar.');
        }

        $systemRows = collect($overview['rows']);
        $pdfRows = collect($parsed['rows'] ?? []);

        if ($pdfRows->isEmpty()) {
            throw new RuntimeException('Não foi possível identificar linhas de funcionários no ficheiro enviado. Certifique-se de que é um PDF ou Excel/CSV exportado do portal INSS Virtual.');
        }

        $systemByNiss = [];
        $systemByName = [];
        foreach ($systemRows as $idx => $row) {
            $nissKey = $this->normalizeNiss($row['social_security_id'] ?? null);
            if ($nissKey !== '') {
                $systemByNiss[$nissKey][] = $idx;
            }
            $nameKey = $this->normalizeName($row['full_name'] ?? '');
            if ($nameKey !== '') {
                $systemByName[$nameKey][] = $idx;
            }
        }

        $usedSystemIndices = [];
        $comparisonRows = [];
        $matchedAligned = 0;
        $matchedWithDiff = 0;
        $onlyInPdf = 0;
        $onlyInSystem = 0;

        foreach ($pdfRows as $pdfRow) {
            $pdfNissKey = $this->normalizeNiss($pdfRow['social_security_id'] ?? null);
            $pdfNameKey = $this->normalizeName($pdfRow['name'] ?? '');

            $matchedIdx = null;
            if ($pdfNissKey !== '' && isset($systemByNiss[$pdfNissKey])) {
                foreach ($systemByNiss[$pdfNissKey] as $candidateIdx) {
                    if (! isset($usedSystemIndices[$candidateIdx])) {
                        $matchedIdx = $candidateIdx;
                        break;
                    }
                }
            }

            if ($matchedIdx === null && $pdfNameKey !== '' && isset($systemByName[$pdfNameKey])) {
                foreach ($systemByName[$pdfNameKey] as $candidateIdx) {
                    if (! isset($usedSystemIndices[$candidateIdx])) {
                        $matchedIdx = $candidateIdx;
                        break;
                    }
                }
            }

            if ($matchedIdx === null) {
                $pdfBase = round((float) ($pdfRow['base_salary'] ?? 0), 2);
                $pdfTotal = round((float) ($pdfRow['total'] ?? 0), 2);
                if ($pdfBase < 0.01 && $pdfTotal < 0.01) {
                    continue;
                }

                $onlyInPdf++;
                $onlyPdfMessage = $pdfBase >= 0.01
                    ? sprintf(
                        'Consta no PDF do INSS (Salário Base: %s) mas não está incluído nesta folha salarial (0,00 no sistema).',
                        number_format($pdfBase, 2, ',', '.'),
                    )
                    : 'Consta no PDF do INSS mas não está incluído nesta folha salarial.';

                $comparisonRows[] = [
                    'status' => 'only_in_pdf',
                    'employee_name' => $pdfRow['name'],
                    'social_security_id' => $pdfRow['social_security_id'],
                    'system' => null,
                    'pdf' => $pdfRow,
                    'differences' => [[
                        'field' => 'presence',
                        'label' => 'Funcionário ausente no sistema',
                        'system_value' => null,
                        'pdf_value' => $pdfRow['total'],
                        'difference' => null,
                        'message' => $onlyPdfMessage,
                    ]],
                ];

                continue;
            }

            $usedSystemIndices[$matchedIdx] = true;
            $sysRow = $systemRows->get($matchedIdx);

            $sysBase = round((float) ($sysRow['base_salary'] ?? 0), 2);
            $pdfBase = round((float) ($pdfRow['base_salary'] ?? 0), 2);
            if ($sysBase < 0.01 && $pdfBase < 0.01) {
                continue;
            }

            $differences = $this->diffRow($sysRow, $pdfRow);

            if ($differences === []) {
                $matchedAligned++;
                $status = 'aligned';
            } else {
                $matchedWithDiff++;
                $status = 'mismatch';
            }

            $comparisonRows[] = [
                'status' => $status,
                'employee_name' => $sysRow['full_name'],
                'social_security_id' => $sysRow['social_security_id'] ?: $pdfRow['social_security_id'],
                'system' => $sysRow,
                'pdf' => $pdfRow,
                'differences' => $differences,
            ];
        }

        foreach ($systemRows as $idx => $sysRow) {
            if (isset($usedSystemIndices[$idx])) {
                continue;
            }

            $sysBase = round((float) ($sysRow['base_salary'] ?? 0), 2);
            $sysInssBase = round((float) ($sysRow['inss_base'] ?? 0), 2);
            if ($sysBase < 0.01 && $sysInssBase < 0.01) {
                continue;
            }

            $onlyInSystem++;
            $onlySystemMessage = $sysBase >= 0.01
                ? sprintf(
                    'Consta na folha do sistema (Salário Base: %s) mas não aparece no PDF do INSS enviado.',
                    number_format($sysBase, 2, ',', '.'),
                )
                : 'Consta na folha do sistema mas não aparece no PDF do INSS enviado.';

            $comparisonRows[] = [
                'status' => 'only_in_system',
                'employee_name' => $sysRow['full_name'],
                'social_security_id' => $sysRow['social_security_id'],
                'system' => $sysRow,
                'pdf' => null,
                'differences' => [[
                    'field' => 'presence',
                    'label' => 'Funcionário ausente no PDF do INSS',
                    'system_value' => $sysRow['inss_base'],
                    'pdf_value' => null,
                    'difference' => null,
                    'message' => $onlySystemMessage,
                ]],
            ];
        }

        $pdfTotals = $this->buildPdfTotals($pdfRows, $parsed['footer_totals'] ?? []);
        $totalsDifferences = $this->diffTotals($overview['totals'], $pdfTotals);

        $totalIssues = $matchedWithDiff + $onlyInPdf + $onlyInSystem + count($totalsDifferences);

        return [
            'aligned' => $totalIssues === 0,
            'period' => $overview['period'],
            'summary' => [
                'matched_aligned' => $matchedAligned,
                'matched_with_differences' => $matchedWithDiff,
                'only_in_pdf' => $onlyInPdf,
                'only_in_system' => $onlyInSystem,
                'total_issues' => $totalIssues,
            ],
            'pdf_meta' => [
                'month_label' => $parsed['month_label'] ?? null,
                'total_rows' => $pdfRows->count(),
                'totals' => $pdfTotals,
            ],
            'system_totals' => $overview['totals'],
            'totals_differences' => $totalsDifferences,
            'rows' => $comparisonRows,
        ];
    }

    /**
     * Extrai texto com layout preservado usando pdftotext (poppler-utils).
     */
    protected function extractPdfText(UploadedFile $pdfFile): string
    {
        $realPath = $pdfFile->getRealPath();
        if (! $realPath || ! is_file($realPath)) {
            throw new RuntimeException('Ficheiro PDF inválido ou inacessível.');
        }

        $process = new Process(['pdftotext', '-layout', $realPath, '-']);
        $process->setTimeout(60);
        $process->run();

        if (! $process->isSuccessful()) {
            throw new RuntimeException('Não foi possível ler o PDF enviado: '.trim($process->getErrorOutput()));
        }

        return $process->getOutput();
    }

    /**
     * Faz o parsing do texto extraído da folha de remunerações do portal INSS Virtual.
     *
     * @return array{month_label: ?string, rows: array<int, array<string, mixed>>, footer_totals: array<string, float>}
     */
    public function parseInssVirtualPdf(string $text): array
    {
        $text = str_replace("\f", "\n", $text);
        $lines = preg_split("/\r\n|\n|\r/", $text) ?: [];

        $monthLabel = null;
        if (preg_match('/FOLHA\s+DE\s+REMUNERA[ÇC][ÕO]ES\s+DO\s+M[ÊE]S\s+DE\s+([^\r\n]+)/iu', $text, $m)) {
            $monthLabel = trim($m[1]);
        }

        $rows = [];
        $footerTotals = [];

        $rowRegex = '/^(?:(.*?)\s+)?(\d{6,15})\s+(\d+(?:[.,]\d+)?)\s*%\s+(\d+(?:[.,]\d+)?)\s*%\s+([\d.]+,\d{2})\s+([\d.]+,\d{2})\s+([\d.]+,\d{2})\s*$/u';

        $count = count($lines);
        $lastConsumedLineIdx = -1;

        for ($i = 0; $i < $count; $i++) {
            $line = trim($lines[$i]);
            if ($line === '') {
                continue;
            }

            if (preg_match('/^Total\s+Remunera[çc][õo]es\s+([\d.]+,\d{2})\s+([\d.]+,\d{2})\s+([\d.]+,\d{2})/iu', $line, $tm)) {
                $footerTotals['total_base_salary'] = $this->parsePtNumber($tm[1]);
                $footerTotals['total_additional_remunerations'] = $this->parsePtNumber($tm[2]);
                $footerTotals['total_inss_base'] = $this->parsePtNumber($tm[3]);
                $lastConsumedLineIdx = $i;

                continue;
            }

            if (preg_match('/^Total\s+Parcela\s+Segurado(?:\s+\d+(?:[.,]\d+)?%)?\s+([\d.]+,\d{2})\s+([\d.]+,\d{2})\s+([\d.]+,\d{2})/iu', $line, $sm)) {
                $footerTotals['total_employee_inss'] = $this->parsePtNumber($sm[3]);
                $lastConsumedLineIdx = $i;

                continue;
            }

            if (preg_match('/^Total\s+Parcela\s+Contribuinte(?:\s+\d+(?:[.,]\d+)?%)?\s+([\d.]+,\d{2})\s+([\d.]+,\d{2})\s+([\d.]+,\d{2})/iu', $line, $cm)) {
                $footerTotals['total_employer_inss'] = $this->parsePtNumber($cm[3]);
                $lastConsumedLineIdx = $i;

                continue;
            }

            if (preg_match('/^Total\s+Contribui[çc][õo]es\s+([\d.]+,\d{2})/iu', $line, $totm)) {
                $footerTotals['total_inss'] = $this->parsePtNumber($totm[1]);
                $lastConsumedLineIdx = $i;

                continue;
            }

            if ($this->isInssHeaderOrNoiseLine($line)) {
                $lastConsumedLineIdx = $i;

                continue;
            }

            if (preg_match($rowRegex, $line, $rm)) {
                $inlineName = trim(preg_replace('/\s+/', ' ', (string) ($rm[1] ?? '')) ?? '');

                // Recolhe linhas de continuação do nome imediatamente acima (ex: quando pdftotext coloca o NISS na linha do meio)
                $beforeParts = [];
                for ($j = $i - 1; $j > $lastConsumedLineIdx && ($i - $j) <= 3; $j--) {
                    $prevLine = trim($lines[$j]);
                    if ($prevLine === '' || ! $this->isNameContinuationLine($prevLine)) {
                        break;
                    }
                    array_unshift($beforeParts, $prevLine);
                }

                // Recolhe linhas de continuação do nome imediatamente abaixo (suporta nomes em 2 ou 3 linhas)
                $afterParts = [];
                for ($k = $i + 1; $k < $count && count($afterParts) < 3; $k++) {
                    $nextLine = trim($lines[$k]);
                    if ($nextLine === '' || preg_match($rowRegex, $nextLine) || ! $this->isNameContinuationLine($nextLine)) {
                        break;
                    }

                    // Se a linha seguinte a $k for uma linha de dados que precisa de prefixo de nome, não consumir $lines[$k]
                    if ($k + 1 < $count && preg_match($rowRegex, trim($lines[$k + 1]), $nextRowMatch)) {
                        $nextRowInline = trim(preg_replace('/\s+/', ' ', (string) ($nextRowMatch[1] ?? '')) ?? '');
                        if ($nextRowInline === '') {
                            break;
                        }
                        $collectedSoFar = trim(implode(' ', array_filter(array_merge($beforeParts, [$inlineName], $afterParts))));
                        $collectedWordCount = $collectedSoFar !== '' ? count(preg_split('/\s+/u', $collectedSoFar) ?: []) : 0;
                        $nextWordCount = count(preg_split('/\s+/u', $nextRowInline) ?: []);
                        if ($collectedWordCount >= 2 && $nextWordCount <= 1) {
                            break;
                        }
                    }

                    $afterParts[] = $nextLine;
                    $i = $k;
                }

                $nameParts = array_values(array_filter(
                    array_merge($beforeParts, [$inlineName], $afterParts),
                    static fn (string $part): bool => $part !== '',
                ));
                $name = trim(preg_replace('/\s+/', ' ', implode(' ', $nameParts)) ?? '');
                $lastConsumedLineIdx = $i;

                $employeeRate = $this->parsePtNumber($rm[3]);
                $employerRate = $this->parsePtNumber($rm[4]);
                $baseSalary = $this->parsePtNumber($rm[5]);
                $additional = $this->parsePtNumber($rm[6]);
                $total = $this->parsePtNumber($rm[7]);

                $rows[] = [
                    'name' => $name,
                    'social_security_id' => trim($rm[2]),
                    'employee_rate' => $employeeRate,
                    'employer_rate' => $employerRate,
                    'base_salary' => $baseSalary,
                    'additional_remunerations' => $additional,
                    'total' => $total,
                    'employee_inss' => round($total * ($employeeRate / 100), 2),
                    'employer_inss' => round($total * ($employerRate / 100), 2),
                ];
            }
        }

        return [
            'month_label' => $monthLabel,
            'rows' => $rows,
            'footer_totals' => $footerTotals,
        ];
    }

    /**
     * @param  Collection<int, PayrollRecord>  $records
     * @return Collection<int, array<string, mixed>>
     */
    private function mapRecordsToInssRows(Collection $records): Collection
    {
        return $records
            ->filter(fn (PayrollRecord $record): bool => $record->apply_inss !== false)
            ->map(function (PayrollRecord $record): array {
            $items = $record->items;
            $inssItem = $items->firstWhere('code', 'inss');
            $employerInssItem = $items->firstWhere('code', 'employer_inss');
            $breakdown = collect($record->details['breakdown'] ?? []);

            $employeeInss = $inssItem
                ? abs((float) $inssItem->amount)
                : abs((float) ($breakdown->firstWhere('code', 'inss')['amount'] ?? 0));
            $employerInss = $employerInssItem
                ? abs((float) $employerInssItem->amount)
                : (float) ($record->employer_inss ?? 0);

            $gross = (float) ($record->gross_salary ?? 0);
            $rawBase = (float) ($record->base_salary ?? 0);
            $rawInssBase = (float) ($record->inss_base ?? 0);
            $usedGrossFallback = $rawInssBase <= 0 || ($rawInssBase <= $rawBase && $gross > $rawBase);
            // Usa o bruto como fallback quando inss_base está vazio ou não inclui nenhum adicional (inss_base <= base_salary mas gross > base_salary)
            $inssBase = $usedGrossFallback ? $gross : $rawInssBase;
            $employerInssBase = (float) ($record->employer_inss_base > 0 && ! $usedGrossFallback ? $record->employer_inss_base : $inssBase);
            $rateBase = ($usedGrossFallback && $rawInssBase > 0) ? $rawInssBase : $inssBase;

            // Garante que base_salary + additional_remunerations == inss_base
            $displayBase = min($rawBase, $inssBase);
            $additionalRemunerations = max(0.0, round($inssBase - $displayBase, 2));

            $employeeRate = $inssItem && (float) $inssItem->rate > 0
                ? (float) $inssItem->rate
                : ($rateBase > 0 && $employeeInss > 0 ? round(($employeeInss / $rateBase) * 100, 2) : 3.0);
            $employerRate = $employerInssItem && (float) $employerInssItem->rate > 0
                ? (float) $employerInssItem->rate
                : ($rateBase > 0 && $employerInss > 0 ? round(($employerInss / $rateBase) * 100, 2) : 8.0);

            if ($usedGrossFallback && $inssBase > $rawInssBase) {
                $employeeInss = round($inssBase * ($employeeRate / 100), 2);
                $employerInss = round($employerInssBase * ($employerRate / 100), 2);
            }

            $emp = $record->employee;

            return [
                'record_id' => $record->id,
                'employee_id' => $record->employee_id,
                'employee_code' => $emp?->employee_code ?? '—',
                'full_name' => $emp?->full_name ?? "#{$record->employee_id}",
                'social_security_id' => $emp?->social_security_id ?? '',
                'department' => $emp?->department?->name ?? '—',
                'employee_rate' => round($employeeRate, 2),
                'employer_rate' => round($employerRate, 2),
                'base_salary' => round($displayBase, 2),
                'additional_remunerations' => round($additionalRemunerations, 2),
                'inss_base' => round($inssBase, 2),
                'employee_inss' => round($employeeInss, 2),
                'employer_inss' => round($employerInss, 2),
                'total_inss' => round($employeeInss + $employerInss, 2),
            ];
        });
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $rows
     * @return array<string, float>
     */
    private function calculateSystemTotals(Collection $rows): array
    {
        return [
            'total_base_salary' => round((float) $rows->sum('base_salary'), 2),
            'total_additional_remunerations' => round((float) $rows->sum('additional_remunerations'), 2),
            'total_inss_base' => round((float) $rows->sum('inss_base'), 2),
            'total_employee_inss' => round((float) $rows->sum('employee_inss'), 2),
            'total_employer_inss' => round((float) $rows->sum('employer_inss'), 2),
            'total_inss' => round((float) $rows->sum('total_inss'), 2),
        ];
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $pdfRows
     * @param  array<string, float>  $footerTotals
     * @return array<string, float>
     */
    private function buildPdfTotals(Collection $pdfRows, array $footerTotals): array
    {
        $base = $footerTotals['total_base_salary'] ?? round((float) $pdfRows->sum('base_salary'), 2);
        $additional = $footerTotals['total_additional_remunerations'] ?? round((float) $pdfRows->sum('additional_remunerations'), 2);
        $inssBase = $footerTotals['total_inss_base'] ?? round((float) $pdfRows->sum('total'), 2);
        $empInss = $footerTotals['total_employee_inss'] ?? round((float) $pdfRows->sum('employee_inss'), 2);
        $employerInss = $footerTotals['total_employer_inss'] ?? round((float) $pdfRows->sum('employer_inss'), 2);
        $totalInss = $footerTotals['total_inss'] ?? round($empInss + $employerInss, 2);

        return [
            'total_base_salary' => round((float) $base, 2),
            'total_additional_remunerations' => round((float) $additional, 2),
            'total_inss_base' => round((float) $inssBase, 2),
            'total_employee_inss' => round((float) $empInss, 2),
            'total_employer_inss' => round((float) $employerInss, 2),
            'total_inss' => round((float) $totalInss, 2),
        ];
    }

    /**
     * @param  array<string, mixed>  $sysRow
     * @param  array<string, mixed>  $pdfRow
     * @return array<int, array<string, mixed>>
     */
    private function diffRow(array $sysRow, array $pdfRow): array
    {
        $diffs = [];

        $numericChecks = [
            ['field' => 'employee_rate', 'pdfKey' => 'employee_rate', 'label' => 'Taxa Segurado (%)'],
            ['field' => 'employer_rate', 'pdfKey' => 'employer_rate', 'label' => 'Taxa Contribuinte (%)'],
            ['field' => 'base_salary', 'pdfKey' => 'base_salary', 'label' => 'Salário Base'],
            ['field' => 'additional_remunerations', 'pdfKey' => 'additional_remunerations', 'label' => 'Remunerações Adicionais'],
            ['field' => 'inss_base', 'pdfKey' => 'total', 'label' => 'Total Remunerações (Base INSS)'],
        ];

        foreach ($numericChecks as $check) {
            $sysVal = round((float) ($sysRow[$check['field']] ?? 0), 2);
            $pdfVal = round((float) ($pdfRow[$check['pdfKey']] ?? 0), 2);
            $delta = round($sysVal - $pdfVal, 2);

            if (abs($delta) > 0.01) {
                $label = $check['label'];
                $message = sprintf(
                    '%s divergente: sistema (%s) vs PDF (%s).',
                    $check['label'],
                    number_format($sysVal, 2, ',', '.'),
                    number_format($pdfVal, 2, ',', '.'),
                );

                if ($check['field'] === 'base_salary') {
                    if ($sysVal < 0.01 && $pdfVal >= 0.01) {
                        $label = 'Salário Base (Zero no Sistema)';
                        $message = sprintf(
                            'Alerta: Salário base está 0,00 no sistema mas consta %s no PDF do INSS.',
                            number_format($pdfVal, 2, ',', '.'),
                        );
                    } elseif ($sysVal >= 0.01 && $pdfVal < 0.01) {
                        $label = 'Salário Base (Zero no PDF INSS)';
                        $message = sprintf(
                            'Alerta: Salário base consta %s no sistema mas está 0,00 no PDF do INSS.',
                            number_format($sysVal, 2, ',', '.'),
                        );
                    }
                }

                $diffs[] = [
                    'field' => $check['field'],
                    'label' => $label,
                    'system_value' => $sysVal,
                    'pdf_value' => $pdfVal,
                    'difference' => $delta,
                    'message' => $message,
                ];
            }
        }

        return $diffs;
    }

    /**
     * @param  array<string, float>  $sysTotals
     * @param  array<string, float>  $pdfTotals
     * @return array<int, array<string, mixed>>
     */
    private function diffTotals(array $sysTotals, array $pdfTotals): array
    {
        $checks = [
            'total_base_salary' => 'Total Salário Base',
            'total_additional_remunerations' => 'Total Remunerações Adicionais',
            'total_inss_base' => 'Total Remunerações (Base INSS)',
            'total_employee_inss' => 'Total Parcela Segurado (3%)',
            'total_employer_inss' => 'Total Parcela Contribuinte (8%)',
            'total_inss' => 'Total Contribuições INSS',
        ];

        $diffs = [];
        foreach ($checks as $key => $label) {
            $sysVal = round((float) ($sysTotals[$key] ?? 0), 2);
            $pdfVal = round((float) ($pdfTotals[$key] ?? 0), 2);
            $delta = round($sysVal - $pdfVal, 2);
            if (abs($delta) > 0.05) {
                $diffs[] = [
                    'field' => $key,
                    'label' => $label,
                    'system_value' => $sysVal,
                    'pdf_value' => $pdfVal,
                    'difference' => $delta,
                ];
            }
        }

        return $diffs;
    }

    private function isInssHeaderOrNoiseLine(string $line): bool
    {
        if (preg_match('/^(Total|Mostrando|EXPORTAR|Guia\s|GUIA\s|CANCELAR\s+GUIA|IMPRIMIR\s+GUIA|©|https?:\/\/|Vers[aã]o\b|GOVERNO\s+DE\s+ANGOLA|FOLHA\s+DE\s+REMUNERA|E\s+FOLHA\s+DE\s+REMUNERA|GERIR\s+FOLHAS|CONTA\s+DE\s+OUTREM|INSSVIRTUAL|VINCULAR\s+SEGURADO|NISS:|P[aá]gina\s+\d+)/iu', $line)) {
            return true;
        }

        if (preg_match('/^(?:\d{2}\/\d{2}\/\d{2,4},?\s+\d{2}:\d{2}|\d+\/\d+)$/u', $line)) {
            return true;
        }

        if (preg_match('/^(Nome|Inscri[çc][aã]o(?:\s+no)?|INSS|Taxa|Segurado|Contribuinte|Sal[aá]rio\s+Base|Remunera[çc][õo]es|Adicionais|Total|ANO|PESQUISAR|Menu|PDF|Excel|Comprovativo\s+em\s+valida[çc][aã]o|Folha\s+em\s+digita[çc][aã]o)$/iu', $line)) {
            return true;
        }

        if (preg_match('/\b(Inscri[çc][aã]o\s+no|Sal[aá]rio\s+Base|Remunera[çc][õo]es\s+Adicionais|Taxa\s+Segurado|Taxa\s+Contribuinte)\b/iu', $line)) {
            return true;
        }

        // Linha de separadores de meses (2 ou mais meses na mesma linha)
        $monthsPattern = '(?:Janeiro|Fevereiro|Mar[çc]o|Abril|Maio|Junho|Julho|Agosto|Setembro|Outubro|Novembro|Dezembro)';
        if (preg_match('/\b'.$monthsPattern.'\b.*\b'.$monthsPattern.'\b/iu', $line)) {
            return true;
        }

        return false;
    }

    private function isNameContinuationLine(string $line): bool
    {
        if ($line === '' || preg_match('/\d/', $line)) {
            return false;
        }
        if ($this->isInssHeaderOrNoiseLine($line)) {
            return false;
        }

        return (bool) preg_match('/^[\p{L}\s.\'-]{2,80}$/u', $line);
    }

    private function parsePtNumber(string $raw): float
    {
        $clean = str_replace(['.', ' '], '', trim($raw));
        $clean = str_replace(',', '.', $clean);

        return round((float) $clean, 2);
    }

    private function normalizeNiss(?string $niss): string
    {
        $digits = preg_replace('/\D+/', '', (string) $niss) ?? '';
        if ($digits === '') {
            return '';
        }

        return ltrim($digits, '0') ?: '0';
    }

    private function normalizeName(string $name): string
    {
        $ascii = Str::ascii(mb_strtoupper(trim($name)));

        return trim((string) preg_replace('/\s+/', ' ', $ascii));
    }

    /**
     * @return array<string, float>
     */
    private function emptyTotals(): array
    {
        return [
            'total_base_salary' => 0.0,
            'total_additional_remunerations' => 0.0,
            'total_inss_base' => 0.0,
            'total_employee_inss' => 0.0,
            'total_employer_inss' => 0.0,
            'total_inss' => 0.0,
        ];
    }
}
