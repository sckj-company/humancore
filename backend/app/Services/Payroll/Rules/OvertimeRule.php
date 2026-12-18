<?php

namespace App\Services\Payroll\Rules;

use App\Services\Payroll\PayrollContext;

class OvertimeRule extends AbstractPayrollRule
{
    public function getCode(): string
    {
        return 'overtime';
    }

    public function getName(): string
    {
        return 'Horas Extras';
    }

    public function getType(): string
    {
        return 'earning';
    }

    public function getPriority(): int
    {
        return 15;
    }

    public function isMandatory(): bool
    {
        return false;
    }

    public function calculate(PayrollContext $context): float
    {
        if ($context->overtimeHours <= 0) {
            return 0.0;
        }

        $amount = $context->overtimeAmount;
        if ($context->unpricedOvertimeHours <= 0) {
            return round($amount, 2);
        }

        if ($context->salaryConfiguration !== null && $context->salaryConfiguration->overtime_hourly_rate !== null) {
            return round($amount + ((float) $context->salaryConfiguration->overtime_hourly_rate * $context->unpricedOvertimeHours), 2);
        }

        if ($context->employee->overtime_hourly_rate !== null) {
            return round($amount + ((float) $context->employee->overtime_hourly_rate * $context->unpricedOvertimeHours), 2);
        }

        $overtimeComponent = $context->salaryComponents->first(
            fn ($assignment) => $assignment->component?->code === 'overtime',
        );
        $configuredHourlyRate = (float) ($overtimeComponent?->custom_value ?? $overtimeComponent?->component?->default_value ?? 0);
        if ($configuredHourlyRate > 0) {
            return round($amount + ($configuredHourlyRate * $context->unpricedOvertimeHours), 2);
        }

        $globalHourlyRate = (float) $this->setting($context, 'payroll.remuneration.overtime_hourly_rate', 0);
        if ($globalHourlyRate > 0) {
            return round($amount + ($globalHourlyRate * $context->unpricedOvertimeHours), 2);
        }

        $hourlyRate = $context->effectiveBaseSalary() / 220;
        $rate = (float) $this->setting($context, 'payroll.overtime.rate', 1.5);

        return round($amount + ($hourlyRate * $context->unpricedOvertimeHours * $rate), 2);
    }
}
