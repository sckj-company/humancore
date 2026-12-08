<?php

namespace App\Support;

use App\Models\PayrollRecord;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

class EmployeeNameSorter
{
    public static function sortKey(?string $name): string
    {
        $trimmed = trim((string) $name);
        if ($trimmed === '') {
            return '';
        }

        $ascii = trim(Str::ascii($trimmed));

        return $ascii !== '' ? mb_strtolower($ascii) : mb_strtolower($trimmed);
    }

    /**
     * @param  Collection<int, PayrollRecord>  $records
     * @return Collection<int, PayrollRecord>
     */
    public static function sortPayrollRecords(Collection $records): Collection
    {
        return $records->sortBy(function (PayrollRecord $record): array {
            return [
                self::sortKey($record->employee?->full_name ?? ''),
                mb_strtolower((string) ($record->employee?->employee_code ?? '')),
                (int) $record->id,
            ];
        })->values();
    }

    /**
     * @param  array<int, array<string, mixed>>  $rows
     * @param  array<int, string>|string  $nameKeys
     * @return array<int, array<string, mixed>>
     */
    public static function sortArrayByName(array $rows, array|string $nameKeys = ['employee_name', 'full_name', 'name']): array
    {
        $keys = is_array($nameKeys) ? $nameKeys : [$nameKeys];

        usort($rows, function ($a, $b) use ($keys): int {
            $nameA = self::extractName($a, $keys);
            $nameB = self::extractName($b, $keys);

            return strcmp(self::sortKey($nameA), self::sortKey($nameB));
        });

        return array_values($rows);
    }

    /**
     * @param  array<string, mixed>|object  $item
     * @param  array<int, string>  $keys
     */
    private static function extractName(array|object $item, array $keys): string
    {
        foreach ($keys as $key) {
            if (is_array($item) && ! empty($item[$key])) {
                return (string) $item[$key];
            }
            if (is_object($item) && ! empty($item->{$key})) {
                return (string) $item->{$key};
            }
        }

        return '';
    }
}
