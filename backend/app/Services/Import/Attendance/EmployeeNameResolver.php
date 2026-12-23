<?php

namespace App\Services\Import\Attendance;

use App\Models\Employee;
use App\Models\EmployeeSchedule;
use Illuminate\Support\Str;

class EmployeeNameResolver
{
    /** @var array<string, Employee> */
    private array $byNormalizedName = [];

    /** @var array<string, Employee> */
    private array $byCode = [];

    /** @var array<string, Employee> */
    private array $bySortedTokens = [];

    /** @var array<int, int|null> */
    private array $defaultShiftCache = [];

    public function __construct(private readonly int $tenantId)
    {
        $employees = Employee::query()
            ->withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->whereNull('deleted_at')
            ->get(['id', 'tenant_id', 'employee_code', 'first_name', 'last_name', 'department_id', 'status']);

        foreach ($employees as $employee) {
            $fullName = trim($employee->first_name.' '.$employee->last_name);
            $norm = self::normalize($fullName);
            if ($norm !== '' && ! isset($this->byNormalizedName[$norm])) {
                $this->byNormalizedName[$norm] = $employee;
            }

            $code = mb_strtolower(trim((string) ($employee->employee_code ?? '')));
            if ($code !== '' && ! isset($this->byCode[$code])) {
                $this->byCode[$code] = $employee;
            }

            $tokenKey = self::sortedTokenKey($norm);
            if ($tokenKey !== '' && ! isset($this->bySortedTokens[$tokenKey])) {
                $this->bySortedTokens[$tokenKey] = $employee;
            }
        }
    }

    public function resolve(?string $rawNameOrCode): ?Employee
    {
        $raw = trim((string) ($rawNameOrCode ?? ''));
        if ($raw === '') {
            return null;
        }

        $codeKey = mb_strtolower($raw);
        if (isset($this->byCode[$codeKey])) {
            return $this->byCode[$codeKey];
        }

        $norm = self::normalize($raw);
        if ($norm === '') {
            return null;
        }

        if (isset($this->byNormalizedName[$norm])) {
            return $this->byNormalizedName[$norm];
        }

        $tokenKey = self::sortedTokenKey($norm);
        if ($tokenKey !== '' && isset($this->bySortedTokens[$tokenKey])) {
            return $this->bySortedTokens[$tokenKey];
        }

        return null;
    }

    public function defaultShiftIdFor(int $employeeId): ?int
    {
        if (array_key_exists($employeeId, $this->defaultShiftCache)) {
            return $this->defaultShiftCache[$employeeId];
        }

        $shiftId = EmployeeSchedule::query()
            ->withoutGlobalScopes()
            ->where('tenant_id', $this->tenantId)
            ->where('employee_id', $employeeId)
            ->where('is_active', true)
            ->orderByDesc('effective_from')
            ->value('shift_id');

        $this->defaultShiftCache[$employeeId] = $shiftId ? (int) $shiftId : null;

        return $this->defaultShiftCache[$employeeId];
    }

    public static function normalize(string $value): string
    {
        $ascii = Str::ascii($value);
        $lower = mb_strtolower($ascii);
        $clean = preg_replace('/[^a-z0-9\s]/u', ' ', $lower) ?? $lower;
        $collapsed = preg_replace('/\s+/u', ' ', trim($clean)) ?? trim($clean);

        return $collapsed;
    }

    private static function sortedTokenKey(string $normalized): string
    {
        if ($normalized === '') {
            return '';
        }
        $tokens = array_values(array_filter(explode(' ', $normalized), static fn (string $t) => $t !== ''));
        sort($tokens);

        return implode(' ', $tokens);
    }
}
