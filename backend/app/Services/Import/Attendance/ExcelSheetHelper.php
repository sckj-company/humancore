<?php

namespace App\Services\Import\Attendance;

use App\Models\PayrollRecord;
use App\Services\Payroll\PayrollSyncService;
use Carbon\Carbon;
use Illuminate\Support\Str;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;

class ExcelSheetHelper
{
    /**
     * Load the active worksheet and return ['headers' => string[], 'rows' => array<int, array<int, mixed>>].
     * Row keys are 1-based Excel row numbers (starting at 2 for data rows).
     *
     * @return array{sheet_title: string, headers: array<int, string>, rows: array<int, array<int, mixed>>}
     */
    public static function readSheet(string $filePath): array
    {
        $reader = IOFactory::createReaderForFile($filePath);
        $reader->setReadDataOnly(true);
        $spreadsheet = $reader->load($filePath);
        $sheet = $spreadsheet->getActiveSheet();
        $sheetTitle = (string) $sheet->getTitle();
        $rawRows = $sheet->toArray(null, true, false, false);

        if (empty($rawRows)) {
            return ['sheet_title' => $sheetTitle, 'headers' => [], 'rows' => []];
        }

        $headerRow = array_shift($rawRows);
        $headers = array_map(static fn ($v) => trim((string) ($v ?? '')), $headerRow);

        $rows = [];
        foreach ($rawRows as $index => $row) {
            $excelRowNumber = $index + 2;
            $hasAnyValue = false;
            foreach ($row as $cell) {
                if (trim((string) ($cell ?? '')) !== '') {
                    $hasAnyValue = true;
                    break;
                }
            }
            if ($hasAnyValue) {
                $rows[$excelRowNumber] = $row;
            }
        }

        $spreadsheet->disconnectWorksheets();

        return [
            'sheet_title' => $sheetTitle,
            'headers' => $headers,
            'rows' => $rows,
        ];
    }

    /**
     * Map logical field names to column indices using keyword aliases, with optional positional fallbacks.
     *
     * @param  array<int, string>  $headers
     * @param  array<string, array<int, string>>  $aliases
     * @param  array<string, int>  $fallbackPositions
     * @return array<string, int|null>
     */
    public static function mapColumns(array $headers, array $aliases, array $fallbackPositions = []): array
    {
        $normalizedHeaders = [];
        foreach ($headers as $idx => $header) {
            $normalizedHeaders[$idx] = self::normalizeHeader($header);
        }

        $mapped = [];
        $usedIndices = [];

        foreach ($aliases as $field => $candidates) {
            $found = null;
            foreach ($candidates as $candidate) {
                $normCandidate = self::normalizeHeader($candidate);
                foreach ($normalizedHeaders as $idx => $normHeader) {
                    if (in_array($idx, $usedIndices, true)) {
                        continue;
                    }
                    if ($normHeader === $normCandidate || ($normCandidate !== '' && str_contains($normHeader, $normCandidate))) {
                        $found = $idx;
                        break 2;
                    }
                }
            }

            if ($found !== null) {
                $usedIndices[] = $found;
            }
            $mapped[$field] = $found;
        }

        foreach ($fallbackPositions as $field => $pos) {
            if (($mapped[$field] ?? null) === null && array_key_exists($pos, $headers) && ! in_array($pos, $usedIndices, true)) {
                $mapped[$field] = $pos;
            }
        }

        return $mapped;
    }

    public static function cell(array $row, ?int $index): string
    {
        if ($index === null || ! array_key_exists($index, $row) || $row[$index] === null) {
            return '';
        }

        return trim((string) $row[$index]);
    }

    public static function parseDate(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        if (is_numeric($value)) {
            $num = (float) $value;
            if ($num > 20000 && $num < 100000) {
                try {
                    return Carbon::instance(ExcelDate::excelToDateTimeObject($num))->toDateString();
                } catch (\Throwable) {
                    return null;
                }
            }

            return null;
        }

        $str = trim((string) $value);
        if ($str === '') {
            return null;
        }

        if (preg_match('/^(\d{4}-\d{2}-\d{2})/', $str, $m)) {
            try {
                return Carbon::createFromFormat('Y-m-d', $m[1])->toDateString();
            } catch (\Throwable) {
                return null;
            }
        }

        if (preg_match('/^(\d{2})\/(\d{2})\/(\d{4})$/', $str, $m)) {
            try {
                return Carbon::createFromFormat('d/m/Y', $str)->toDateString();
            } catch (\Throwable) {
                return null;
            }
        }

        try {
            return Carbon::parse($str)->toDateString();
        } catch (\Throwable) {
            return null;
        }
    }

    public static function parseDateTime(mixed $value): ?Carbon
    {
        if ($value === null || $value === '') {
            return null;
        }

        if (is_numeric($value)) {
            $num = (float) $value;
            if ($num > 20000 && $num < 100000) {
                try {
                    return Carbon::instance(ExcelDate::excelToDateTimeObject($num));
                } catch (\Throwable) {
                    return null;
                }
            }

            return null;
        }

        $str = trim((string) $value);
        if ($str === '') {
            return null;
        }

        try {
            return Carbon::parse($str);
        } catch (\Throwable) {
            return null;
        }
    }

    public static function parseTime(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        if (is_numeric($value)) {
            $num = (float) $value;
            if ($num >= 0 && $num < 1) {
                $totalSeconds = (int) round($num * 86400);
                $hours = intdiv($totalSeconds, 3600) % 24;
                $minutes = intdiv($totalSeconds % 3600, 60);
                $seconds = $totalSeconds % 60;

                return sprintf('%02d:%02d:%02d', $hours, $minutes, $seconds);
            }
        }

        $str = trim((string) $value);
        if (preg_match('/^(\d{1,2}):(\d{2})(?::(\d{2}))?$/', $str, $m)) {
            return sprintf('%02d:%02d:%02d', (int) $m[1], (int) $m[2], (int) ($m[3] ?? 0));
        }

        return null;
    }

    public static function parseFloat(mixed $value): ?float
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (is_numeric($value)) {
            return (float) $value;
        }

        $clean = str_replace([' ', ','], ['', '.'], trim((string) $value));

        return is_numeric($clean) ? (float) $clean : null;
    }

    /**
     * Normalize legacy approval strings into 'pending', 'approved', or 'rejected'.
     */
    public static function parseApprovalStatus(string $raw): string
    {
        $norm = mb_strtolower(trim($raw));
        if ($norm === '') {
            return 'pending';
        }

        if (str_contains($norm, 'rejeit') || str_contains($norm, 'reject') || str_contains($norm, '未批准')) {
            return 'rejected';
        }

        if (str_contains($norm, 'aprov') || str_contains($norm, 'approv') || str_contains($norm, '已批准')) {
            return 'approved';
        }

        return 'pending';
    }

    /**
     * Mark any affected open payroll records as outdated in a single batch query without recalculating mid-import.
     *
     * @param  array<int, int>  $employeeIds
     */
    public static function markAffectedPayrollOutdated(
        int $tenantId,
        array $employeeIds,
        ?string $minDate,
        ?string $maxDate,
        string $reason
    ): int {
        $uniqueIds = array_values(array_unique(array_filter($employeeIds)));
        if (empty($uniqueIds) || ! $minDate || ! $maxDate) {
            return 0;
        }

        return PayrollRecord::query()
            ->whereIn('employee_id', $uniqueIds)
            ->whereHas('period', fn ($q) => $q
                ->where('tenant_id', $tenantId)
                ->whereIn('status', PayrollSyncService::RECALCULABLE_STATUSES)
                ->whereDate('period_start', '<=', $maxDate)
                ->whereDate('period_end', '>=', $minDate))
            ->update([
                'is_outdated' => true,
                'outdated_reason' => $reason,
            ]);
    }

    private static function normalizeHeader(string $header): string
    {
        $lower = mb_strtolower(trim($header));
        $ascii = Str::ascii($lower);

        // Keep original Chinese characters alongside ascii-normalized text for bilingual headers
        return trim($lower.' '.$ascii);
    }
}
