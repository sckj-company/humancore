<?php

namespace App\Services\Payroll;

use App\Models\AttendanceRecord;
use App\Models\Employee;
use App\Models\EmployeeBonus;
use App\Models\EmployeeContract;
use App\Models\EmployeeLatenessEvent;
use App\Models\EmployeeSalaryConfiguration;
use App\Models\EmployeeSchedule;
use App\Models\LeaveRequest;
use App\Models\PayrollInssRule;
use App\Models\PayrollIrtTable;
use App\Models\PayrollPeriod;
use App\Models\PayrollRecord;
use App\Models\PayrollRecordItem;
use App\Models\SalaryComponent;
use App\Models\WorkdaySwapRequest;
use App\Services\Payroll\RemunerationDefaultsService;
use App\Services\Payroll\Rules\AbsenceRule;
use App\Services\Payroll\Rules\BaseSalaryRule;
use App\Services\Payroll\Rules\INSSRule;
use App\Services\Payroll\Rules\IRTRule;
use App\Services\Payroll\Rules\LatenessRule;
use App\Services\Payroll\Rules\OvertimeRule;
use App\Services\Payroll\Rules\SubsidyRule;
use App\Services\Payroll\SalaryComponentFormulaEvaluator;
use Carbon\Carbon;
use DateTimeImmutable;
use Illuminate\Support\Facades\DB;

class PayrollEngineService
{
    public const LEGAL_LOCKED_CODES = ['inss', 'irt', 'employer_inss'];

    public const DEFAULT_INSS_EXEMPT_CODES = ['family_allowance'];

    /**
     * @var PayrollRuleInterface[]
     */
    protected array $rules = [];

    public function __construct()
    {
        $this->registerDefaultRules();
    }

    protected function registerDefaultRules(): void
    {
        $this->rules = [
            new BaseSalaryRule,
            new SubsidyRule,
            new OvertimeRule,
            new AbsenceRule,
            new LatenessRule,
            new INSSRule,
            new IRTRule,
        ];
    }

    public function registerRule(PayrollRuleInterface $rule): void
    {
        $this->rules[] = $rule;
        usort($this->rules, fn ($a, $b) => $a->getPriority() <=> $b->getPriority());
    }

    public function getRules(): array
    {
        return $this->rules;
    }

    /**
     * Calculate a single employee's payroll for a period.
     * Returns the PayrollRecord (created in DB if it doesn't exist).
     */
    public function calculateForEmployee(PayrollPeriod $period, Employee $employee, ?array $manualAdjustments = null): PayrollRecord
    {
        $contract = $this->resolveContract($period, $employee);

        if (! $contract) {
            $hasExpired = EmployeeContract::query()
                ->where('employee_id', $employee->id)
                ->expired()
                ->exists();

            if ($hasExpired) {
                throw new \RuntimeException("Funcionário {$employee->full_name} tem contrato expirado e foi excluído do processamento.");
            }

            throw new \RuntimeException("Funcionário {$employee->full_name} sem contrato ativo.");
        }

        if ($manualAdjustments === null) {
            $existingRecord = PayrollRecord::query()
                ->where('payroll_period_id', $period->id)
                ->where('employee_id', $employee->id)
                ->first(['manual_adjustments', 'apply_inss', 'apply_irt']);
            $manualAdjustments = $existingRecord?->manual_adjustments ?? [];
            if ($existingRecord !== null) {
                $manualAdjustments['apply_inss'] ??= (bool) $existingRecord->apply_inss;
                $manualAdjustments['apply_irt'] ??= (bool) $existingRecord->apply_irt;
            }
        }

        $context = $this->buildContext($employee, $contract, $period, $manualAdjustments);
        $effectiveBaseSalary = $context->effectiveBaseSalary();
        $componentBreakdown = $this->calculateSalaryComponents($context);
        $manualComponents = $context->manualAdjustments['components'] ?? [];

        $breakdown = [];

        foreach ($this->rules as $rule) {
            $ruleCode = $rule->getCode();
            $isLegalLocked = in_array($ruleCode, self::LEGAL_LOCKED_CODES, true);
            $hasManualOverride = ! $isLegalLocked
                && array_key_exists($ruleCode, $manualComponents)
                && $manualComponents[$ruleCode] !== null;

            if (! $hasManualOverride && ! $rule->applies($context)) {
                continue;
            }

            if ($hasManualOverride) {
                $raw = abs((float) $manualComponents[$ruleCode]);
                $amount = in_array($rule->getType(), ['deduction', 'tax'], true) ? -$raw : $raw;
            } else {
                $amount = $rule->calculate($context);
            }
            $amount = round((float) $amount, 2);

            $ruleQuantity = match ($ruleCode) {
                'meal_subsidy' => match ((string) ($context->setting('payroll.remuneration.meal.period', 'daily') ?: 'daily')) {
                    'fixed' => null,
                    'weekly' => round($context->workDays / 5, 2),
                    default => $context->workDays,
                },
                'overtime' => $context->overtimeHours,
                'absence' => $context->absentDays,
                'lateness' => $context->lateMinutes,
                default => null,
            };

            $ruleBaseAmount = match ($ruleCode) {
                'meal_subsidy' => (function () use ($context): ?float {
                    $period = (string) ($context->setting('payroll.remuneration.meal.period', 'daily') ?: 'daily');
                    if ($period === 'fixed') {
                        return null;
                    }
                    $val = $context->setting('payroll.remuneration.meal.amount') ?? $context->setting('payroll.subsidies.meal.daily', 0);

                    return max(0, (float) $val);
                })(),
                'absence' => max(0, (float) $context->setting('payroll.discounts.absence_daily_amount', 0)),
                'lateness' => ((int) $context->setting('payroll.discounts.lateness_weekly_accumulation_minutes', 0) === 0
                    && (float) $context->setting('payroll.discounts.lateness_accumulation_amount', 0) <= 0)
                    ? (function () use ($context, $effectiveBaseSalary): ?float {
                        $configured = max(0, (float) $context->setting('payroll.discounts.lateness_hourly_amount', 0));
                        if ($configured > 0) {
                            return $configured;
                        }
                        if (isset($context->manualAdjustments['late_minutes']) && (int) $context->manualAdjustments['late_minutes'] > 0) {
                            return round($effectiveBaseSalary / 220, 2);
                        }

                        return 0.0;
                    })()
                    : null,
                'overtime' => (function () use ($context, $amount, $effectiveBaseSalary): ?float {
                    if ($context->overtimeHours > 0 && $amount > 0) {
                        return round(abs($amount) / $context->overtimeHours, 2);
                    }
                    if ($context->salaryConfiguration?->overtime_hourly_rate !== null) {
                        return (float) $context->salaryConfiguration->overtime_hourly_rate;
                    }
                    if ($context->employee->overtime_hourly_rate !== null) {
                        return (float) $context->employee->overtime_hourly_rate;
                    }
                    $globalRate = (float) $context->setting('payroll.remuneration.overtime_hourly_rate', 0);
                    if ($globalRate > 0) {
                        return $globalRate;
                    }
                    $rate = (float) $context->setting('payroll.overtime.rate', 1.5);

                    return round(($effectiveBaseSalary / 220) * $rate, 2);
                })(),
                default => null,
            };

            $breakdown[] = [
                'code' => $ruleCode,
                'name' => $rule->getName(),
                'type' => $rule->getType(),
                'priority' => $rule->getPriority(),
                'amount' => $amount,
                'quantity' => $ruleQuantity,
                'base_amount' => $ruleBaseAmount,
            ];

            if ($ruleCode === 'inss') {
                $context->inssAmount = abs($amount);
            } elseif (in_array($ruleCode, ['overtime', 'meal_subsidy'], true) && $amount > 0) {
                $context->inssBase += $amount;
                $context->employerInssBase += $amount;
                if ($ruleCode === 'overtime') {
                    $context->irtBase += $amount;
                }
            }
        }

        $breakdown = array_merge($breakdown, $componentBreakdown, $this->calculateEmployeeBonuses($context));
        $grossForPercentageDeductions = collect($breakdown)
            ->whereIn('type', ['earning', 'benefit'])
            ->sum(fn ($item) => max(0, $item['amount']));
        $breakdown = array_merge(
            $breakdown,
            $this->calculateEmployeeDeductions($context, $grossForPercentageDeductions),
        );

        $totalEarnings = collect($breakdown)
            ->whereIn('type', ['earning', 'benefit'])
            ->sum(fn ($item) => max(0, $item['amount']));
        $totalTaxes = collect($breakdown)
            ->where('type', 'tax')
            ->sum(fn ($item) => abs($item['amount']));
        $employerComponentCosts = collect($breakdown)
            ->where('type', 'contribution')
            ->sum(fn ($item) => max(0, $item['amount']));

        $gross = round($totalEarnings, 2);
        $inssEmployeeAmount = round($context->inssAmount, 2);

        $rawNonTaxDeductions = round(
            collect($breakdown)
                ->filter(fn ($item) => ($item['type'] ?? '') === 'deduction' && ($item['code'] ?? '') !== 'inss')
                ->sum(fn ($item) => abs(min(0, (float) $item['amount']))),
            2
        );
        $originalNetBeforeCap = round($gross - $inssEmployeeAmount - $rawNonTaxDeductions - $totalTaxes, 2);

        $maxNonTaxPercent = max(0.0, min(100.0, (float) ($context->setting('payroll.discounts.max_non_tax_deduction_percent', 0) ?? 0)));
        $rawCarryOverSetting = $context->setting('payroll.discounts.carry_over_excess_deductions', true);
        $carryOverEnabled = $rawCarryOverSetting === null
            ? true
            : (filter_var($rawCarryOverSetting, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? true);

        $afterTaxAvailable = max(0.0, round($gross - $inssEmployeeAmount - $totalTaxes, 2));
        $legalPercentCap = ($maxNonTaxPercent > 0 && $maxNonTaxPercent <= 100)
            ? round($effectiveBaseSalary * ($maxNonTaxPercent / 100), 2)
            : null;
        $maxAllowedNonTax = $legalPercentCap !== null
            ? min($afterTaxAvailable, $legalPercentCap)
            : $afterTaxAvailable;

        $deferredDeductions = [];
        $targetNextMonth = Carbon::parse($period->period_start)->addMonthNoOverflow()->format('Y-m');
        $capReason = ($legalPercentCap !== null && $legalPercentCap < $afterTaxAvailable)
            ? 'legal_cap'
            : 'zero_net_floor';

        if ($rawNonTaxDeductions > $maxAllowedNonTax + 0.009) {
            $nonTaxIndexes = [];
            foreach ($breakdown as $idx => $item) {
                if (($item['type'] ?? '') === 'deduction' && ($item['code'] ?? '') !== 'inss' && abs(min(0, (float) $item['amount'])) > 0) {
                    $code = (string) ($item['code'] ?? '');
                    $priorityGroup = match (true) {
                        str_starts_with($code, 'deduction_') => 1,
                        in_array($code, ['absence', 'lateness'], true) => 2,
                        str_starts_with($code, 'manual_deduction_') => 3,
                        default => 2,
                    };
                    $nonTaxIndexes[] = ['idx' => $idx, 'group' => $priorityGroup];
                }
            }

            usort($nonTaxIndexes, fn ($a, $b) => ($a['group'] <=> $b['group']) ?: ($a['idx'] <=> $b['idx']));

            $remainingBudget = $maxAllowedNonTax;
            foreach ($nonTaxIndexes as $entry) {
                $idx = $entry['idx'];
                $item = $breakdown[$idx];
                $requested = round(abs(min(0, (float) $item['amount'])), 2);
                $applied = round(min($requested, max(0.0, $remainingBudget)), 2);
                $deferred = round(max(0.0, $requested - $applied), 2);
                $remainingBudget = round(max(0.0, $remainingBudget - $applied), 2);

                $breakdown[$idx]['amount'] = $applied > 0 ? -$applied : 0.0;

                if ($deferred > 0) {
                    $deferredDeductions[] = [
                        'code' => (string) ($item['code'] ?? 'deduction'),
                        'name' => (string) ($item['name'] ?? 'Desconto'),
                        'deduction_id' => $item['deduction_id'] ?? null,
                        'deduction_installment_id' => $item['deduction_installment_id'] ?? null,
                        'requested_amount' => $requested,
                        'applied_amount' => $applied,
                        'deferred_amount' => $deferred,
                        'target_month' => $targetNextMonth,
                        'reason' => $capReason,
                    ];
                }
            }

            $totalDeferredAmount = round((float) collect($deferredDeductions)->sum('deferred_amount'), 2);
            $carryMsg = $carryOverEnabled
                ? " O excedente de {$totalDeferredAmount} AOA transita automaticamente para {$targetNextMonth}."
                : '';

            if ($originalNetBeforeCap < 0) {
                $context->validationWarnings[] = [
                    'code' => 'net_negative',
                    'severity' => 'warning',
                    'message' => 'Os descontos ultrapassam o salário líquido disponível; o valor líquido a pagar foi protegido em 0,00 AOA.'.$carryMsg,
                    'params' => [
                        'deferred_amount' => $totalDeferredAmount,
                        'target_month' => $targetNextMonth,
                    ],
                ];
            } else {
                $context->validationWarnings[] = [
                    'code' => 'deduction_cap_applied',
                    'severity' => 'warning',
                    'message' => "Teto legal de descontos ({$maxNonTaxPercent}% do salário base) aplicado.{$carryMsg}",
                    'params' => [
                        'max_percent' => $maxNonTaxPercent,
                        'deferred_amount' => $totalDeferredAmount,
                        'target_month' => $targetNextMonth,
                    ],
                ];
            }
        }

        $totalDeductions = round(
            collect($breakdown)
                ->where('type', 'deduction')
                ->sum(fn ($item) => abs(min(0, (float) $item['amount']))),
            2
        );
        $net = round($gross - $totalDeductions - $totalTaxes, 2);
        $appliedNonTaxDeductions = round(max(0.0, $totalDeductions - $inssEmployeeAmount), 2);
        $totalDeferredSummary = round((float) collect($deferredDeductions)->sum('deferred_amount'), 2);

        $inssBase = $context->applyInss ? ($context->inssBase ?: $effectiveBaseSalary) : 0.0;
        $employerInssBase = $context->applyInss ? ($context->employerInssBase ?: $effectiveBaseSalary) : 0.0;
        $employerInssRate = (float) ($context->inssRule?->employer_rate ?? (float) ($context->setting('payroll.inss.employer_rate', 8.0)));
        $employerInss = $context->applyInss ? round($employerInssBase * ($employerInssRate / 100), 2) : 0.0;
        $irtTaxableBase = $context->applyIrt ? max(0, $context->irtBase - $inssEmployeeAmount) : 0.0;
        $employerCost = round($gross + $employerInss + $employerComponentCosts, 2);

        return DB::transaction(function () use (
            $period,
            $employee,
            $contract,
            $context,
            $effectiveBaseSalary,
            $breakdown,
            $gross,
            $net,
            $totalDeductions,
            $totalTaxes,
            $inssBase,
            $employerInssBase,
            $employerInssRate,
            $employerInss,
            $irtTaxableBase,
            $employerCost,
            $deferredDeductions,
            $maxNonTaxPercent,
            $maxAllowedNonTax,
            $rawNonTaxDeductions,
            $appliedNonTaxDeductions,
            $totalDeferredSummary,
            $carryOverEnabled,
            $targetNextMonth
        ) {
            $record = PayrollRecord::updateOrCreate(
                [
                    'payroll_period_id' => $period->id,
                    'employee_id' => $employee->id,
                ],
                [
                    'tenant_id' => $period->tenant_id,
                    'branch_id' => $period->branch_id ?? $employee->branch_id,
                    'contract_id' => $contract->id,
                    'base_salary' => $effectiveBaseSalary,
                    'gross_salary' => $gross,
                    'total_earnings' => $gross,
                    'total_deductions' => $totalDeductions,
                    'total_taxes' => $totalTaxes,
                    'net_salary' => $net,
                    'inss_base' => $inssBase,
                    'employer_inss_base' => $employerInssBase,
                    'employer_inss' => $employerInss,
                    'irt_taxable_base' => $irtTaxableBase,
                    'apply_inss' => $context->applyInss,
                    'apply_irt' => $context->applyIrt,
                    'employer_cost' => $employerCost,
                    'work_days' => $context->workDays,
                    'absent_days' => $context->absentDays,
                    'overtime_hours' => $context->overtimeHours,
                    'overtime_amount' => collect($breakdown)->firstWhere('code', 'overtime')['amount'] ?? 0,
                    'currency' => $period->tenant?->currency ?? 'AOA',
                    'details' => [
                        'breakdown' => $breakdown,
                        'work_days' => $context->workDays,
                        'scheduled_work_days' => $context->scheduledWorkDays,
                        'absent_days' => $context->absentDays,
                        'late_minutes' => $context->lateMinutes,
                        'overtime_hours' => $context->overtimeHours,
                        'deferred_deductions' => $deferredDeductions,
                        'deduction_cap' => [
                            'max_non_tax_percent' => $maxNonTaxPercent,
                            'max_allowed_non_tax_deductions' => $maxAllowedNonTax,
                            'total_requested_non_tax_deductions' => $rawNonTaxDeductions,
                            'total_applied_non_tax_deductions' => $appliedNonTaxDeductions,
                            'total_deferred_amount' => $totalDeferredSummary,
                            'carry_over_enabled' => $carryOverEnabled,
                            'target_month' => $targetNextMonth,
                        ],
                    ],
                    'manual_adjustments' => $context->manualAdjustments ?: null,
                    'snapshot' => [
                        'contract_id' => $contract->id,
                        'inss_rule_id' => $context->inssRule?->id,
                        'inss_employee_rate' => $context->inssRule?->employee_rate ?? 3.0,
                        'inss_employer_rate' => $employerInssRate,
                        'irt_table_id' => $context->irtTable?->id,
                        'irt_brackets_count' => count($context->irtTable?->brackets ?? []),
                        'engine_version' => '2.0.0',
                        'calculated_at' => now()->toIso8601String(),
                    ],
                    'engine_version' => '2.0.0',
                    'validation_errors' => $context->validationWarnings ?: null,
                    'status' => $period->status === 'approved' ? 'approved' : 'calculated',
                    'approved_at' => $period->status === 'approved' ? ($period->approved_at ?? now()) : null,
                    'approved_by' => $period->status === 'approved' ? ($period->approved_by ?? auth()->id()) : null,
                    'is_outdated' => false,
                    'outdated_reason' => null,
                ],
            );

            if ($record->sort_order === null && $employee->sort_order !== null) {
                $record->forceFill(['sort_order' => $employee->sort_order])->saveQuietly();
            }

            // Itemização em payroll_record_items
            $record->items()->delete();

            $itemsToCreate = [];
            foreach ($breakdown as $item) {
                $category = match ($item['type']) {
                    'earning', 'benefit' => 'earning',
                    'deduction' => 'deduction',
                    'tax' => 'tax',
                    'contribution' => 'employer_contribution',
                    default => 'earning',
                };

                $itemsToCreate[] = [
                    'tenant_id' => $period->tenant_id,
                    'payroll_record_id' => $record->id,
                    'category' => $category,
                    'code' => $item['code'],
                    'name' => $item['name'],
                    'salary_component_id' => $item['salary_component_id'] ?? null,
                    'deduction_id' => $item['deduction_id'] ?? null,
                    'deduction_installment_id' => $item['deduction_installment_id'] ?? null,
                    'regulation_id' => $item['regulation_id'] ?? null,
                    'base_amount' => $item['base_amount'] ?? match ($item['code']) {
                        'base_salary' => $effectiveBaseSalary,
                        'inss' => $inssBase,
                        'irt' => $irtTaxableBase,
                        default => null,
                    },
                    'quantity' => $item['quantity'] ?? null,
                    'rate' => $item['rate'] ?? match ($item['code']) {
                        'inss' => $context->inssRule?->employee_rate ?? (float) $context->setting('payroll.inss.employee_rate', 3.0),
                        default => null,
                    },
                    'amount' => $item['amount'],
                    'inss_rule_id' => $item['code'] === 'inss' ? $context->inssRule?->id : null,
                    'irt_table_id' => $item['code'] === 'irt' ? $context->irtTable?->id : null,
                    'created_at' => now(),
                    'updated_at' => now(),
                ];
            }

            if ($context->applyInss && $employerInss > 0) {
                $itemsToCreate[] = [
                    'tenant_id' => $period->tenant_id,
                    'payroll_record_id' => $record->id,
                    'category' => 'employer_contribution',
                    'code' => 'employer_inss',
                    'name' => 'INSS Patronal',
                    'salary_component_id' => null,
                    'deduction_id' => null,
                    'deduction_installment_id' => null,
                    'regulation_id' => null,
                    'base_amount' => $inssBase,
                    'quantity' => null,
                    'rate' => $employerInssRate,
                    'amount' => $employerInss,
                    'inss_rule_id' => $context->inssRule?->id,
                    'irt_table_id' => null,
                    'created_at' => now(),
                    'updated_at' => now(),
                ];
            }

            PayrollRecordItem::query()->insert($itemsToCreate);

            $historyStart = Carbon::parse($period->period_start)
                ->subMonthNoOverflow()
                ->startOfMonth()
                ->toDateString();
            EmployeeLatenessEvent::query()
                ->where('employee_id', $employee->id)
                ->whereBetween('occurred_on', [$historyStart, $period->period_end])
                ->delete();

            foreach ($context->latenessEvents as $event) {
                $sequence = $event['details']['sequence'] ?? 1;
                EmployeeLatenessEvent::query()->create([
                    'tenant_id' => $period->tenant_id,
                    'employee_id' => $employee->id,
                    'event_key' => implode(':', [$event['event_type'], $event['occurred_on'], $sequence]),
                    ...$event,
                ]);
            }

            return $record;
        });
    }

    /**
     * @param  array<int, array<string, mixed>>  $recordsPayload
     * @return array{recalculated: int}
     */
    public function recalculatePeriodRecords(PayrollPeriod $period, array $recordsPayload): array
    {
        if ($period->isClosed() || in_array($period->status, ['approved', 'closed', 'paid', 'cancelled'], true)) {
            throw new \RuntimeException('Não é possível editar ou recalcular uma folha salarial já aprovada, fechada ou paga.');
        }

        $recalculated = 0;

        DB::transaction(function () use ($period, $recordsPayload, &$recalculated): void {
            foreach ($recordsPayload as $entry) {
                $employee = Employee::query()->findOrFail((int) $entry['employee_id']);
                $existingRecord = PayrollRecord::query()
                    ->where('payroll_period_id', $period->id)
                    ->where('employee_id', $employee->id)
                    ->first(['apply_inss', 'apply_irt']);
                $adjustments = [
                    'apply_inss' => array_key_exists('apply_inss', $entry)
                        ? (bool) $entry['apply_inss']
                        : (bool) ($existingRecord?->apply_inss ?? true),
                    'apply_irt' => array_key_exists('apply_irt', $entry)
                        ? (bool) $entry['apply_irt']
                        : (bool) ($existingRecord?->apply_irt ?? true),
                ];

                foreach (['work_days', 'absent_days', 'overtime_hours'] as $numericField) {
                    if (array_key_exists($numericField, $entry) && $entry[$numericField] !== null) {
                        $adjustments[$numericField] = max(0, (float) $entry[$numericField]);
                    }
                }
                if (array_key_exists('late_minutes', $entry) && $entry['late_minutes'] !== null) {
                    $adjustments['late_minutes'] = max(0, (int) $entry['late_minutes']);
                }
                if (! empty($entry['components']) && is_array($entry['components'])) {
                    $components = [];
                    foreach ($entry['components'] as $code => $val) {
                        $normalizedCode = (string) $code;
                        if (in_array($normalizedCode, self::LEGAL_LOCKED_CODES, true)) {
                            continue;
                        }
                        if ($val !== null) {
                            $components[$normalizedCode] = max(0, (float) $val);
                        }
                    }
                    if ($components !== []) {
                        $adjustments['components'] = $components;
                    }
                }
                if (! empty($entry['extra_items']) && is_array($entry['extra_items'])) {
                    $extraItems = [];
                    foreach ($entry['extra_items'] as $item) {
                        if (! empty($item['name']) && isset($item['amount'])) {
                            $extraItems[] = [
                                'name' => trim((string) $item['name']),
                                'type' => ($item['type'] ?? 'earning') === 'deduction' ? 'deduction' : 'earning',
                                'amount' => max(0, (float) $item['amount']),
                            ];
                        }
                    }
                    if ($extraItems !== []) {
                        $adjustments['extra_items'] = $extraItems;
                    }
                }

                $this->calculateForEmployee($period, $employee, $adjustments);
                $recalculated++;
            }

            $period->update([
                'processed_by' => auth()->id() ?? $period->processed_by,
                'processed_at' => now(),
            ]);

            $this->refreshPeriodTotals($period);
        });

        return ['recalculated' => $recalculated];
    }

    public function refreshPeriodTotals(PayrollPeriod $period): void
    {
        $records = $period->records()->get();
        $totalGross = (float) $records->sum('gross_salary');
        $totalNet = (float) $records->sum('net_salary');
        $totalEmployerCost = (float) $records->sum('employer_cost');
        $totalInssEmployee = (float) $records->sum('total_deductions');
        $totalEmployerInss = (float) $records->sum('employer_inss');
        $totalIrt = (float) $records->sum('total_taxes');
        $count = $records->count();

        $period->update([
            'progress_total' => $count,
            'progress_done' => $count,
            'totals_snapshot' => [
                'total_gross' => $totalGross,
                'total_net' => $totalNet,
                'total_inss_employee' => $totalInssEmployee,
                'total_employer_inss' => $totalEmployerInss,
                'total_irt' => $totalIrt,
                'total_employer_cost' => $totalEmployerCost,
                'employee_count' => $count,
                'records_count' => $count,
                'approved_at' => $period->approved_at?->toIso8601String(),
            ],
        ]);
    }

    /**
     * Remove um ou vários registos de funcionários da folha salarial (até ao estado aprovado) e recalcula os totais do período.
     *
     * @param  array<int>  $recordIds
     * @return array{deleted: int, remaining: int, employee_ids: array<int>}
     */
    public function deletePeriodRecords(PayrollPeriod $period, array $recordIds): array
    {
        if ($period->isClosed() || in_array($period->status, ['approved', 'closed', 'paid', 'cancelled'], true)) {
            throw new \RuntimeException('Não é possível eliminar funcionários de uma folha já aprovada, fechada ou paga.');
        }

        $deleted = 0;
        $employeeIds = [];

        DB::transaction(function () use ($period, $recordIds, &$deleted, &$employeeIds): void {
            $records = $period->records()
                ->whereIn('id', array_values(array_unique(array_map('intval', $recordIds))))
                ->get();

            foreach ($records as $record) {
                $employeeIds[] = (int) $record->employee_id;

                // Caso alguma parcela estivesse vinculada a este registo, libertamo-la para pending
                $linkedInstallments = \App\Models\DeductionInstallment::query()
                    ->where('payroll_record_id', $record->id)
                    ->get();

                foreach ($linkedInstallments as $installment) {
                    if ($installment->status === 'paid' && $installment->deduction) {
                        $deduction = $installment->deduction;
                        $newPaid = max(0, round((float) $deduction->paid_amount - (float) $installment->amount, 2));
                        $deduction->update([
                            'paid_amount' => $newPaid,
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

                $record->items()->delete();
                $record->delete();
                $deleted++;
            }

            $this->refreshPeriodTotals($period);
        });

        return [
            'deleted' => $deleted,
            'remaining' => $period->records()->count(),
            'employee_ids' => $employeeIds,
        ];
    }

    /**
     * @param  array<int>|null  $employeeIds  IDs seleccionados; null = todos os activos
     * @param  array<int, array{employee_id: int, apply_inss?: bool, apply_irt?: bool}>  $taxOverrides
     * @return array{processed: int, total: int}
     */
    public function processPeriod(PayrollPeriod $period, ?array $employeeIds = null, array $taxOverrides = []): array
    {
        if ($period->isClosed()) {
            throw new \RuntimeException('Não é possível processar um período fechado.');
        }

        $overridesByEmp = [];
        foreach ($taxOverrides as $override) {
            if (isset($override['employee_id'])) {
                $overridesByEmp[(int) $override['employee_id']] = $override;
            }
        }

        $period->update([
            'status' => 'processing',
            'processed_at' => now(),
            'processed_by' => auth()->id(),
        ]);

        // Desativa contratos expirados antes do processamento (não altera o estado do funcionário)
        EmployeeContract::deactivateExpired();

        $baseQuery = Employee::query()->where('status', 'active')->where('approval_status', 'approved');
        if ($period->branch_id !== null && $employeeIds === null) {
            $baseQuery->where('branch_id', $period->branch_id);
        }
        if ($employeeIds !== null) {
            $baseQuery->whereIn('id', array_values(array_unique(array_map('intval', $employeeIds))));
        }

        $total = (clone $baseQuery)->count();
        $period->update([
            'progress_total' => $total,
            'progress_done' => 0,
            'progress_message' => 'A preparar processamento…',
        ]);

        $count = 0;
        $done = 0;
        $hasBlockingErrors = false;
        $hasWarnings = false;

        $baseQuery->chunkById(50, function ($employees) use (
            $period,
            $overridesByEmp,
            &$count,
            &$done,
            &$hasBlockingErrors,
            &$hasWarnings
        ) {
            foreach ($employees as $employee) {
                $period->update([
                    'progress_done' => $done,
                    'progress_message' => "A processar {$employee->full_name}…",
                ]);

                $contract = $this->resolveContract($period, $employee);

                if (! $contract) {
                    $hasExpired = EmployeeContract::query()
                        ->where('employee_id', $employee->id)
                        ->expired()
                        ->exists();

                    if ($hasExpired) {
                        // Contrato expirado: alerta (não bloqueia) e exclui do processamento
                        $hasWarnings = true;
                        logger()->info('Payroll: employee skipped due to expired contract', [
                            'employee_id' => $employee->id,
                            'period_id' => $period->id,
                        ]);
                        $done++;

                        continue;
                    }

                    $hasBlockingErrors = true;
                    PayrollRecord::updateOrCreate(
                        [
                            'payroll_period_id' => $period->id,
                            'employee_id' => $employee->id,
                        ],
                        [
                            'tenant_id' => $period->tenant_id,
                            'branch_id' => $period->branch_id ?? $employee->branch_id,
                            'contract_id' => null,
                            'base_salary' => 0,
                            'gross_salary' => 0,
                            'total_earnings' => 0,
                            'total_deductions' => 0,
                            'total_taxes' => 0,
                            'net_salary' => 0,
                            'currency' => $period->tenant?->currency ?? 'AOA',
                            'status' => 'draft',
                            'validation_errors' => [[
                                'employee_id' => $employee->id,
                                'code' => 'MISSING_CONTRACT',
                                'message' => "Funcionário {$employee->full_name} sem contrato ativo.",
                                'is_blocking' => true,
                                'severity' => 'error',
                            ]],
                        ]
                    );
                    $done++;

                    continue;
                }

                try {
                    $empAdjustments = null;
                    if (isset($overridesByEmp[$employee->id])) {
                        $existing = PayrollRecord::query()
                            ->where('payroll_period_id', $period->id)
                            ->where('employee_id', $employee->id)
                            ->first(['manual_adjustments', 'apply_inss', 'apply_irt']);
                        $empAdjustments = $existing?->manual_adjustments ?? [];
                        $override = $overridesByEmp[$employee->id];
                        $empAdjustments['apply_inss'] = array_key_exists('apply_inss', $override)
                            ? (bool) $override['apply_inss']
                            : (bool) ($existing?->apply_inss ?? true);
                        $empAdjustments['apply_irt'] = array_key_exists('apply_irt', $override)
                            ? (bool) $override['apply_irt']
                            : (bool) ($existing?->apply_irt ?? true);
                    }
                    $record = $this->calculateForEmployee($period, $employee, $empAdjustments);
                    if (! empty($record->validation_errors)) {
                        foreach ($record->validation_errors as $err) {
                            if (! empty($err['is_blocking'])) {
                                $hasBlockingErrors = true;
                            } else {
                                $hasWarnings = true;
                            }
                        }
                    }
                    $count++;
                } catch (\Throwable $e) {
                    logger()->error('Payroll calc error', [
                        'employee_id' => $employee->id,
                        'period_id' => $period->id,
                        'error' => $e->getMessage(),
                    ]);

                    $blockingError = [
                        'employee_id' => $employee->id,
                        'code' => 'CALC_ERROR',
                        'message' => $e->getMessage(),
                        'is_blocking' => true,
                        'severity' => 'error',
                    ];

                    $hasBlockingErrors = true;

                    PayrollRecord::updateOrCreate(
                        [
                            'payroll_period_id' => $period->id,
                            'employee_id' => $employee->id,
                        ],
                        [
                            'tenant_id' => $period->tenant_id,
                            'branch_id' => $period->branch_id ?? $employee->branch_id,
                            'contract_id' => $contract->id,
                            'base_salary' => 0,
                            'gross_salary' => 0,
                            'total_earnings' => 0,
                            'total_deductions' => 0,
                            'total_taxes' => 0,
                            'net_salary' => 0,
                            'currency' => $period->tenant?->currency ?? 'AOA',
                            'status' => 'draft',
                            'validation_errors' => [$blockingError],
                        ]
                    );
                }

                $done++;
                $period->update([
                    'progress_done' => $done,
                    'progress_message' => "Concluído {$employee->full_name} ({$done}/{$period->progress_total})",
                ]);
            }
        });

        if ($hasBlockingErrors) {
            $period->update(['status' => 'failed', 'progress_message' => 'Processamento concluído com erros.']);
        } elseif ($hasWarnings) {
            $period->update(['status' => 'pending_validation', 'progress_message' => 'Processamento concluído com avisos.']);
        } else {
            $period->update(['status' => 'completed', 'progress_message' => 'Processamento concluído com sucesso.']);
        }

        return ['processed' => $count, 'total' => $total];
    }

    protected function resolveContract(PayrollPeriod $period, Employee $employee): ?EmployeeContract
    {
        $covering = EmployeeContract::query()
            ->where('employee_id', $employee->id)
            ->where('start_date', '<=', $period->period_start)
            ->where(fn ($q) => $q->whereNull('end_date')->orWhere('end_date', '>=', $period->period_end))
            // Contrato ativo, ou desativado por expiração mas que ainda cobre o período (reprocessamento histórico)
            ->where(fn ($q) => $q->where('is_active', true)->orWhereNotNull('end_date'))
            ->orderByDesc('start_date')
            ->first();

        if ($covering) {
            return $covering;
        }

        // Fallback: contrato ativo não expirado (contratos que iniciaram a meio do período)
        $active = $employee->activeContract()->first();

        if ($active && ($active->end_date === null || ! $active->end_date->lt(today()))) {
            return $active;
        }

        return null;
    }

    protected function buildContext(Employee $employee, EmployeeContract $contract, PayrollPeriod $period, array $manualAdjustments = []): PayrollContext
    {
        $context = new PayrollContext($employee, $contract, $period);
        $context->manualAdjustments = $manualAdjustments;
        $context->salaryConfiguration = $employee->latestSalaryConfiguration()->first();

        $periodStart = new DateTimeImmutable($period->period_start->toDateString());
        $periodEnd = new DateTimeImmutable($period->period_end->toDateString());
        $context->inssRule = PayrollInssRule::query()
            ->effectiveForPeriod($periodStart, $periodEnd, 'AO', 'standard')
            ->first();

        $context->irtTable = PayrollIrtTable::query()
            ->effectiveForPeriod($periodStart, $periodEnd, 'AO', 'standard')
            ->first();

        $attendance = AttendanceRecord::query()
            ->where('employee_id', $employee->id)
            ->whereBetween('date', [$period->period_start, $period->period_end])
            ->whereIn('status', ['present', 'late', 'absent', 'justified', 'vacation', 'holiday', 'half_day', 'sick'])
            ->get();

        $leaves = LeaveRequest::query()
            ->where('employee_id', $employee->id)
            ->where('status', 'approved')
            ->where('start_date', '<=', $period->period_end)
            ->where('end_date', '>=', $period->period_start)
            ->with('leaveType')
            ->get();

        $scheduledDates = $this->scheduledWorkDates($employee, $period);
        $scheduledDateSet = array_fill_keys($scheduledDates, true);
        $nonWorkedDates = [];
        $halfDays = [];
        $partialLeaveDays = [];
        $deductibleAbsences = [];

        foreach ($attendance as $record) {
            $date = \Carbon\Carbon::parse($record->date)->toDateString();
            if (! isset($scheduledDateSet[$date])) {
                continue;
            }

            if (in_array($record->status, ['absent', 'justified', 'vacation', 'holiday', 'sick'], true)) {
                $nonWorkedDates[$date] = true;
            } elseif ($record->status === 'half_day') {
                $halfDays[$date] = true;
            }

            if ($record->status === 'absent' && $record->deduct_from_salary) {
                $deductibleAbsences[$date] = 1.0;
            } elseif ($record->status === 'half_day' && $record->deduct_from_salary) {
                $deductibleAbsences[$date] = max($deductibleAbsences[$date] ?? 0, 0.5);
            }
        }

        foreach ($leaves as $leave) {
            $isPartialLeave = (bool) $leave->is_hourly || ((float) $leave->total_days > 0 && (float) $leave->total_days < 1.0);
            $partialFraction = $isPartialLeave ? min(1.0, max(0.0, (float) $leave->total_days)) : 1.0;

            $date = $leave->start_date->copy()->startOfDay();
            $end = $leave->end_date->copy()->startOfDay();
            while ($date->lessThanOrEqualTo($end)) {
                $dateKey = $date->toDateString();
                if (isset($scheduledDateSet[$dateKey])) {
                    if ($isPartialLeave) {
                        $partialLeaveDays[$dateKey] = min(1.0, ($partialLeaveDays[$dateKey] ?? 0.0) + $partialFraction);
                    } else {
                        $nonWorkedDates[$dateKey] = true;
                    }
                    if ($leave->deduct_from_salary || $leave->leaveType?->is_paid === false) {
                        $deductibleAbsences[$dateKey] = min(1.0, max($deductibleAbsences[$dateKey] ?? 0.0, $partialFraction));
                    }
                }
                $date->addDay();
            }
        }

        $halfDays = array_diff_key($halfDays, $nonWorkedDates);
        $partialLeaveDays = array_diff_key($partialLeaveDays, $nonWorkedDates);
        $partialDaysSum = 0.0;
        foreach ($scheduledDates as $dateKey) {
            if (isset($nonWorkedDates[$dateKey])) {
                continue;
            }
            $dayFraction = max(isset($halfDays[$dateKey]) ? 0.5 : 0.0, $partialLeaveDays[$dateKey] ?? 0.0);
            $partialDaysSum += min(1.0, $dayFraction);
        }
        $context->scheduledWorkDays = count($scheduledDates);
        $context->workDays = max(0, count($scheduledDates) - count($nonWorkedDates) - $partialDaysSum);
        $context->absentDays = array_sum($deductibleAbsences);
        $context->lateMinutes = $attendance->sum('late_minutes');
        $context->overtimeHours = $attendance->sum('overtime_minutes') / 60;
        $context->overtimeAmount = $attendance
            ->sum(fn ($record) => $record->overtime_amount !== null ? (float) $record->overtime_amount : 0);
        $context->unpricedOvertimeHours = $attendance
            ->sum(fn ($record) => $record->overtime_amount === null ? (int) $record->overtime_minutes : 0) / 60;

        $context->attendance = $attendance;
        $context->leaves = $leaves;
        $context->salaryComponents = $employee->salaryComponents()
            ->where('contract_id', $contract->id)
            ->where('is_active', true)
            ->where(fn ($query) => $query->whereNull('start_date')->orWhereDate('start_date', '<=', $period->period_end))
            ->where(fn ($query) => $query->whereNull('end_date')->orWhereDate('end_date', '>=', $period->period_start))
            ->whereHas('component', fn ($query) => $query->where('is_active', true))
            ->with(['component.regulations' => function ($query) use ($period): void {
                $query->where('status', 'active')
                    ->where('country_code', 'AO')
                    ->where('regime_code', 'standard')
                    ->whereDate('effective_from', '<=', $period->period_start)
                    ->where(fn ($regulations) => $regulations->whereNull('effective_to')->orWhereDate('effective_to', '>=', $period->period_end))
                    ->whereNotNull('validated_at')
                    ->whereNotNull('validated_by')
                    ->orderByDesc('version');
            }])
            ->get();

        $context->deductions = $employee->deductions()
            ->with('installments')
            ->where('status', 'active')
            ->where(fn ($query) => $query->whereNull('starts_at')
                ->orWhereDate('starts_at', '<=', $period->period_end))
            ->orderBy('id')
            ->get();

        $hasManualWorkDays = array_key_exists('work_days', $manualAdjustments) && $manualAdjustments['work_days'] !== null;
        $hasManualAbsentDays = array_key_exists('absent_days', $manualAdjustments) && $manualAdjustments['absent_days'] !== null;

        if ($hasManualWorkDays) {
            $context->workDays = max(0, (float) $manualAdjustments['work_days']);
            if (! $hasManualAbsentDays) {
                $context->absentDays = max(0, $context->scheduledWorkDays - $context->workDays);
            }
        }
        if ($hasManualAbsentDays) {
            $context->absentDays = max(0, (float) $manualAdjustments['absent_days']);
            if (! $hasManualWorkDays) {
                $context->workDays = max(0, $context->scheduledWorkDays - $context->absentDays);
            }
        }
        if (array_key_exists('overtime_hours', $manualAdjustments) && $manualAdjustments['overtime_hours'] !== null) {
            $context->overtimeHours = max(0, (float) $manualAdjustments['overtime_hours']);
            $context->unpricedOvertimeHours = $context->overtimeHours;
            $context->overtimeAmount = 0.0;
        }
        if (array_key_exists('late_minutes', $manualAdjustments) && $manualAdjustments['late_minutes'] !== null) {
            $context->lateMinutes = max(0, (int) $manualAdjustments['late_minutes']);
        }
        $context->applyInss = array_key_exists('apply_inss', $manualAdjustments)
            ? (bool) $manualAdjustments['apply_inss']
            : true;
        $context->applyIrt = array_key_exists('apply_irt', $manualAdjustments)
            ? (bool) $manualAdjustments['apply_irt']
            : true;

        return $context;
    }

    /**
     * @return array<int, array{code: string, name: string, type: string, amount: float, deduction_id: int, deduction_installment_id: ?int, base_amount: ?float, rate: ?float}>
     */
    protected function calculateEmployeeDeductions(PayrollContext $context, float $gross): array
    {
        $breakdown = [];
        $periodMonth = Carbon::parse($context->period->period_start)->format('Y-m');

        foreach ($context->deductions as $deduction) {
            if (! $deduction->is_recurring && filled($deduction->reference_month) && $deduction->reference_month !== $periodMonth) {
                continue;
            }
            if (! $deduction->is_recurring && $deduction->total_amount === null && (float) $deduction->paid_amount > 0) {
                continue;
            }

            $installments = $deduction->relationLoaded('installments')
                ? $deduction->installments
                : $deduction->installments()->get();

            $deductionInstallmentId = null;

            if ($installments->isNotEmpty()) {
                $dueInstallments = $installments
                    ->where('reference_month', $periodMonth)
                    ->where('status', 'pending');

                if ($dueInstallments->isEmpty()) {
                    continue;
                }

                $amount = round((float) $dueInstallments->sum('amount'), 2);
                $remaining = $deduction->total_amount !== null
                    ? max(0, (float) $deduction->total_amount - (float) $deduction->paid_amount)
                    : $amount;
                $amount = min($amount, $remaining);
                $baseAmount = $deduction->total_amount !== null ? (float) $deduction->total_amount : null;
                $rate = round((float) $dueInstallments->sum('percentage'), 2);
                $deductionInstallmentId = $dueInstallments->first()?->id;
            } else {
                $baseAmount = $deduction->amount_type === 'percentage' ? $gross : null;
                $rate = $deduction->amount_type === 'percentage' ? (float) $deduction->percentage : null;
                $amount = $deduction->amount_type === 'percentage'
                    ? (float) $baseAmount * ((float) $rate / 100)
                    : (float) ($deduction->installment_amount ?? $deduction->amount);

                if ($deduction->total_amount !== null) {
                    $remaining = max(0, (float) $deduction->total_amount - (float) $deduction->paid_amount);
                    if (
                        $deduction->amount_type === 'fixed'
                        && $deduction->installment_count !== null
                        && (float) $deduction->installment_amount > 0
                    ) {
                        $paidInstallments = (int) round((float) $deduction->paid_amount / (float) $deduction->installment_amount);
                        $remainingInstallments = max(1, (int) $deduction->installment_count - $paidInstallments);
                        $amount = min($amount, round($remaining / $remainingInstallments, 2));
                    } else {
                        $amount = min($amount, $remaining);
                    }
                }
            }

            $amount = round($amount, 2);
            $manualComponents = $context->manualAdjustments['components'] ?? [];
            $deductionCode = 'deduction_'.$deduction->id;
            if (array_key_exists($deductionCode, $manualComponents) && $manualComponents[$deductionCode] !== null) {
                $amount = round(abs((float) $manualComponents[$deductionCode]), 2);
            }

            if ($amount <= 0) {
                continue;
            }

            $breakdown[] = [
                'code' => $deductionCode,
                'name' => $deduction->name,
                'type' => 'deduction',
                'amount' => -$amount,
                'deduction_id' => $deduction->id,
                'deduction_installment_id' => $deductionInstallmentId,
                'base_amount' => $baseAmount,
                'rate' => $rate,
            ];
        }

        foreach (($context->manualAdjustments['extra_items'] ?? []) as $idx => $extraItem) {
            if (($extraItem['type'] ?? 'earning') !== 'deduction') {
                continue;
            }
            $extraAmount = round(abs((float) ($extraItem['amount'] ?? 0)), 2);
            if ($extraAmount <= 0) {
                continue;
            }
            $breakdown[] = [
                'code' => 'manual_deduction_'.$idx,
                'name' => (string) ($extraItem['name'] ?? 'Desconto manual'),
                'type' => 'deduction',
                'amount' => -$extraAmount,
                'deduction_id' => null,
                'base_amount' => null,
                'rate' => null,
            ];
        }

        return $breakdown;
    }

    protected function calculateEmployeeBonuses(PayrollContext $context): array
    {
        $periodMonth = Carbon::parse($context->period->period_start)->format('Y-m');

        $bonuses = EmployeeBonus::query()
            ->where('employee_id', $context->employee->id)
            ->where('status', 'active')
            ->where(function ($query) use ($periodMonth): void {
                $query->where('is_recurring', true)
                    ->orWhere('reference_month', $periodMonth);
            })
            ->orderBy('id')
            ->get();

        $items = [];
        $baseSalary = $context->effectiveBaseSalary();
        foreach ($bonuses as $bonus) {
            $isPercentage = $bonus->amount_type === 'percentage';
            $amount = $isPercentage
                ? round(max(0, $baseSalary * ((float) ($bonus->percentage ?? 0) / 100)), 2)
                : round(max(0, (float) $bonus->amount), 2);
            if ($amount <= 0) {
                continue;
            }

            if ($bonus->is_taxable) {
                $context->inssBase += $amount;
                $context->employerInssBase += $amount;
                $context->irtBase += $amount;
            }

            $items[] = [
                'code' => 'bonus_'.$bonus->bonus_type.'_'.$bonus->id,
                'name' => $bonus->name,
                'type' => 'earning',
                'priority' => 25,
                'amount' => $amount,
                'quantity' => null,
                'base_amount' => $isPercentage ? $baseSalary : null,
                'rate' => $isPercentage ? (float) ($bonus->percentage ?? 0) : null,
            ];
        }

        return $items;
    }

    protected function calculateSalaryComponents(PayrollContext $context): array
    {
        $baseSalary = $context->effectiveBaseSalary();
        $componentAmounts = [
            'base_salary' => $baseSalary,
            'gross_salary' => $baseSalary,
            'work_days' => $context->workDays,
            'absent_days' => $context->absentDays,
            'overtime_hours' => $context->overtimeHours,
            'late_minutes' => $context->lateMinutes,
        ];
        $breakdown = [];
        $inssBase = $baseSalary;
        $employerInssBase = $baseSalary;
        $irtBase = $baseSalary;

        if ($context->salaryConfiguration !== null) {
            return $this->calculateSalaryComponentsFromConfig(
                $context,
                $context->salaryConfiguration,
                $inssBase,
                $employerInssBase,
                $irtBase,
                $componentAmounts,
            );
        }

        foreach ($context->salaryComponents->sortBy(fn ($assignment) => $assignment->component?->priority ?? 0) as $assignment) {
            $component = $assignment->component;
            if (! $component || in_array($component->code, ['base_salary', 'overtime'], true)) {
                continue;
            }

            $percentageOf = strtolower((string) ($component->percentage_of ?: 'base_salary'));
            $baseAmount = (float) ($componentAmounts[$percentageOf] ?? $baseSalary);
            $percentage = (float) ($assignment->custom_percentage ?? $component->default_value);
            $unitRate = (float) ($assignment->custom_value ?? $component->default_value);
            $quantity = null;
            $rate = null;
            $itemBaseAmount = null;

            $amount = match (true) {
                in_array($component->code, ['meal_allowance', 'meal_subsidy', 'transport_allowance'], true)
                    && in_array($assignment->calculation_period, ['daily', 'weekly'], true)
                    => (function () use ($unitRate, $context, $assignment, &$quantity, &$itemBaseAmount): float {
                        $quantity = $assignment->calculation_period === 'weekly'
                            ? round($context->workDays / 5, 2)
                            : $context->workDays;
                        $itemBaseAmount = $unitRate;

                        return $unitRate * $context->workDays / ($assignment->calculation_period === 'weekly' ? 5 : 1);
                    })(),
                $component->calculation_type === 'percentage'
                    => ($rate = $percentage) > 0 ? $baseAmount * ($percentage / 100) : 0,
                $component->calculation_type === 'hours'
                    => ($quantity = $context->overtimeHours) > 0 ? (($rate = $unitRate) * $quantity) : 0,
                $component->calculation_type === 'formula'
                    => app(SalaryComponentFormulaEvaluator::class)->evaluate((string) $component->formula, $componentAmounts) ?? 0,
                default => $unitRate,
            };

            $amount = match ($component->type) {
                'deduction', 'tax' => -abs($amount),
                default => abs($amount),
            };

            $manualComponents = $context->manualAdjustments['components'] ?? [];
            if (array_key_exists($component->code, $manualComponents) && $manualComponents[$component->code] !== null) {
                $manualVal = abs((float) $manualComponents[$component->code]);
                $amount = in_array($component->type, ['deduction', 'tax'], true) ? -$manualVal : $manualVal;
            }

            $regulation = $component->regulations->first();
            $defaultInssApplicable = in_array($component->type, ['earning', 'benefit'], true)
                && ! in_array($component->code, self::DEFAULT_INSS_EXEMPT_CODES, true);
            $employeeInssApplicable = (bool) ($regulation?->employee_inss_applicable ?? $defaultInssApplicable);
            $employerInssApplicable = (bool) ($regulation?->employer_inss_applicable ?? $defaultInssApplicable);
            $irtApplicable = (bool) ($regulation?->irt_applicable ?? $component->is_taxable);

            if ($amount > 0 && $employeeInssApplicable) {
                $inssBase += $amount;
            }
            if ($amount > 0 && $employerInssApplicable) {
                $employerInssBase += $amount;
            }
            if ($amount > 0 && $irtApplicable && in_array($component->type, ['earning', 'benefit'], true)) {
                $irtBase += $amount;
            }

            $breakdown[] = [
                'code' => $component->code,
                'name' => $component->name,
                'type' => $component->type,
                'priority' => (int) $component->priority,
                'amount' => round($amount, 2),
                'salary_component_id' => $component->id,
                'regulation_id' => $regulation?->id,
                'base_amount' => $component->calculation_type === 'percentage' ? $baseAmount : $itemBaseAmount,
                'quantity' => $quantity,
                'rate' => $rate,
            ];

            $componentAmounts[$component->code] = max(0, $amount);
            if (in_array($component->type, ['earning', 'benefit'], true)) {
                $componentAmounts['gross_salary'] += max(0, $amount);
            }
        }

        $assignedCodes = $context->salaryComponents
            ->map(fn ($assignment) => $assignment->component?->code)
            ->filter()
            ->values()
            ->all();

        $globalDefaults = RemunerationDefaultsService::forTenant((int) $context->period->tenant_id);
        $manualComponents = $context->manualAdjustments['components'] ?? [];
        foreach (RemunerationDefaultsService::ALLOWANCES as $key => $definition) {
            if (in_array($definition['code'], $assignedCodes, true)) {
                continue;
            }

            if ($key === 'meal' && ! (array_key_exists('meal_allowance', $manualComponents) && $manualComponents['meal_allowance'] !== null)) {
                continue;
            }

            $globalQuantity = null;
            $globalBaseAmount = null;
            if (array_key_exists($definition['code'], $manualComponents) && $manualComponents[$definition['code']] !== null) {
                $amount = round(abs((float) $manualComponents[$definition['code']]), 2);
            } else {
                $global = $globalDefaults['allowances'][$key] ?? null;
                if (! $global || $global['amount'] <= 0) {
                    continue;
                }

                if ($definition['code'] === 'transport_allowance' && in_array($global['period'], ['daily', 'weekly'], true)) {
                    $globalQuantity = $global['period'] === 'weekly' ? round($context->workDays / 5, 2) : $context->workDays;
                    $globalBaseAmount = (float) $global['amount'];
                    $amount = $global['amount'] * $context->workDays / ($global['period'] === 'weekly' ? 5 : 1);
                } else {
                    $amount = $global['amount'];
                }
                $amount = round(abs((float) $amount), 2);
            }

            if ($amount <= 0) {
                continue;
            }

            $component = SalaryComponent::query()
                ->where('tenant_id', $context->period->tenant_id)
                ->where('code', $definition['code'])
                ->with(['regulations' => function ($query) use ($context): void {
                    $query->where('status', 'active')
                        ->where('country_code', 'AO')
                        ->where('regime_code', 'standard')
                        ->whereDate('effective_from', '<=', $context->period->period_start)
                        ->where(fn ($regulations) => $regulations->whereNull('effective_to')->orWhereDate('effective_to', '>=', $context->period->period_end))
                        ->whereNotNull('validated_at')
                        ->whereNotNull('validated_by')
                        ->orderByDesc('version');
                }])
                ->first();

            $regulation = $component?->regulations->first();
            $defaultInssApplicable = ! in_array($definition['code'], self::DEFAULT_INSS_EXEMPT_CODES, true);
            $employeeInssApplicable = (bool) ($regulation?->employee_inss_applicable ?? $defaultInssApplicable);
            $employerInssApplicable = (bool) ($regulation?->employer_inss_applicable ?? $defaultInssApplicable);
            $irtApplicable = (bool) ($regulation?->irt_applicable ?? ($component?->is_taxable ?? false));

            if ($employeeInssApplicable) {
                $inssBase += $amount;
            }
            if ($employerInssApplicable) {
                $employerInssBase += $amount;
            }
            if ($irtApplicable) {
                $irtBase += $amount;
            }

            $breakdown[] = [
                'code' => $definition['code'],
                'name' => $component?->name ?? $definition['name'],
                'type' => $component?->type ?? 'benefit',
                'priority' => (int) ($component?->priority ?? 0),
                'amount' => $amount,
                'salary_component_id' => $component?->id,
                'regulation_id' => $regulation?->id,
                'base_amount' => $globalBaseAmount,
                'quantity' => $globalQuantity,
                'rate' => null,
            ];

            $componentAmounts[$definition['code']] = $amount;
            $componentAmounts['gross_salary'] += $amount;
        }

        // Garante que qualquer componente adicional ou manual (ex: subsídios extras/adicionais não listados acima)
        // entre no breakdown, nos itens da folha e no salário bruto.
        $handledCodes = array_merge(
            $assignedCodes,
            array_column(RemunerationDefaultsService::ALLOWANCES, 'code'),
            ['base_salary', 'overtime', 'meal_subsidy', 'absence', 'lateness', 'inss', 'irt', 'employer_inss']
        );
        foreach ($manualComponents as $manualCode => $manualVal) {
            $code = (string) $manualCode;
            if ($manualVal === null || in_array($code, $handledCodes, true) || str_starts_with($code, 'deduction_')) {
                continue;
            }

            $amount = round(abs((float) $manualVal), 2);
            if ($amount <= 0) {
                continue;
            }

            $component = SalaryComponent::query()
                ->where('tenant_id', $context->period->tenant_id)
                ->where('code', $code)
                ->with(['regulations' => function ($query) use ($context): void {
                    $query->where('status', 'active')
                        ->where('country_code', 'AO')
                        ->where('regime_code', 'standard')
                        ->whereDate('effective_from', '<=', $context->period->period_start)
                        ->where(fn ($regulations) => $regulations->whereNull('effective_to')->orWhereDate('effective_to', '>=', $context->period->period_end))
                        ->whereNotNull('validated_at')
                        ->whereNotNull('validated_by')
                        ->orderByDesc('version');
                }])
                ->first();

            $type = $component?->type ?? 'earning';
            $isDeduction = in_array($type, ['deduction', 'tax'], true);
            $signedAmount = $isDeduction ? -$amount : $amount;

            if (! $isDeduction) {
                $regulation = $component?->regulations->first();
                $defaultInssApplicable = ! in_array($code, self::DEFAULT_INSS_EXEMPT_CODES, true);
                $employeeInssApplicable = (bool) ($regulation?->employee_inss_applicable ?? $defaultInssApplicable);
                $employerInssApplicable = (bool) ($regulation?->employer_inss_applicable ?? $defaultInssApplicable);
                $irtApplicable = (bool) ($regulation?->irt_applicable ?? ($component?->is_taxable ?? false));

                if ($employeeInssApplicable) {
                    $inssBase += $amount;
                }
                if ($employerInssApplicable) {
                    $employerInssBase += $amount;
                }
                if ($irtApplicable) {
                    $irtBase += $amount;
                }
                $componentAmounts['gross_salary'] += $amount;
            }

            $breakdown[] = [
                'code' => $code,
                'name' => $component?->name ?? ucfirst(str_replace('_', ' ', $code)),
                'type' => $type,
                'priority' => (int) ($component?->priority ?? 55),
                'amount' => $signedAmount,
                'salary_component_id' => $component?->id,
                'regulation_id' => isset($regulation) ? $regulation?->id : null,
                'base_amount' => null,
                'quantity' => null,
                'rate' => null,
            ];
            $componentAmounts[$code] = $amount;
        }

        foreach (($context->manualAdjustments['extra_items'] ?? []) as $idx => $extraItem) {
            if (($extraItem['type'] ?? 'earning') !== 'earning') {
                continue;
            }
            $extraAmount = round(abs((float) ($extraItem['amount'] ?? 0)), 2);
            if ($extraAmount <= 0) {
                continue;
            }
            $breakdown[] = [
                'code' => 'manual_earning_'.$idx,
                'name' => (string) ($extraItem['name'] ?? 'Rendimento manual'),
                'type' => 'earning',
                'priority' => 90,
                'amount' => $extraAmount,
                'salary_component_id' => null,
                'regulation_id' => null,
                'base_amount' => null,
                'quantity' => null,
                'rate' => null,
            ];
            $inssBase += $extraAmount;
            $employerInssBase += $extraAmount;
            $irtBase += $extraAmount;
            $componentAmounts['gross_salary'] += $extraAmount;
        }

        $this->appendMandatoryContractAllowances(
            $context,
            $breakdown,
            $inssBase,
            $employerInssBase,
            $irtBase,
            $componentAmounts,
        );

        $context->inssBase = $inssBase;
        $context->employerInssBase = $employerInssBase;
        $context->irtBase = $irtBase;

        return $breakdown;
    }

    protected function appendMandatoryContractAllowances(
        PayrollContext $context,
        array &$breakdown,
        float &$inssBase,
        float &$employerInssBase,
        float &$irtBase,
        array &$componentAmounts,
    ): void {
        $contract = $context->contract;
        if (! $contract) {
            return;
        }

        $existingCodes = array_values(array_unique(array_filter(array_column($breakdown, 'code'))));
        $manualComponents = $context->manualAdjustments['components'] ?? [];

        $mandatory = [
            [
                'code' => 'meal_allowance',
                'field' => 'meal_allowance',
                'name' => 'Subsídio de Alimentação',
                'type' => 'benefit',
                'priority' => 20,
            ],
            [
                'code' => 'transport_allowance',
                'field' => 'transport_allowance',
                'name' => 'Subsídio de Transporte',
                'type' => 'benefit',
                'priority' => 21,
            ],
            [
                'code' => 'service_allowance',
                'field' => 'service_allowance',
                'name' => 'Subsídio de Atendimento',
                'type' => 'benefit',
                'priority' => 24,
            ],
            [
                'code' => 'attendance_bonus',
                'field' => 'attendance_bonus',
                'name' => 'Bónus de Presença',
                'type' => 'earning',
                'priority' => 25,
            ],
        ];

        foreach ($mandatory as $item) {
            $code = $item['code'];
            if (in_array($code, $existingCodes, true)) {
                continue;
            }
            if (array_key_exists($code, $manualComponents) && $manualComponents[$code] !== null) {
                continue;
            }

            $amount = round(max(0.0, (float) ($contract->{$item['field']} ?? 0)), 2);
            if ($amount <= 0) {
                continue;
            }

            $component = SalaryComponent::query()
                ->where('tenant_id', $context->period->tenant_id)
                ->where('code', $code)
                ->with(['regulations' => function ($query) use ($context): void {
                    $query->where('status', 'active')
                        ->where('country_code', 'AO')
                        ->where('regime_code', 'standard')
                        ->whereDate('effective_from', '<=', $context->period->period_start)
                        ->where(fn ($regulations) => $regulations->whereNull('effective_to')->orWhereDate('effective_to', '>=', $context->period->period_end))
                        ->whereNotNull('validated_at')
                        ->whereNotNull('validated_by')
                        ->orderByDesc('version');
                }])
                ->first();

            $regulation = $component?->regulations->first();
            $defaultInssApplicable = ! in_array($code, self::DEFAULT_INSS_EXEMPT_CODES, true);
            $employeeInssApplicable = (bool) ($regulation?->employee_inss_applicable ?? $defaultInssApplicable);
            $employerInssApplicable = (bool) ($regulation?->employer_inss_applicable ?? $defaultInssApplicable);
            $irtApplicable = (bool) ($regulation?->irt_applicable ?? ($component?->is_taxable ?? ($item['type'] === 'earning')));

            if ($employeeInssApplicable) {
                $inssBase += $amount;
            }
            if ($employerInssApplicable) {
                $employerInssBase += $amount;
            }
            if ($irtApplicable) {
                $irtBase += $amount;
            }

            $breakdown[] = [
                'code' => $code,
                'name' => $component?->name ?? $item['name'],
                'type' => $component?->type ?? $item['type'],
                'priority' => (int) ($component?->priority ?? $item['priority']),
                'amount' => $amount,
                'salary_component_id' => $component?->id,
                'regulation_id' => $regulation?->id,
                'base_amount' => null,
                'quantity' => null,
                'rate' => null,
            ];

            $componentAmounts[$code] = $amount;
            $componentAmounts['gross_salary'] += $amount;
            $existingCodes[] = $code;
        }
    }

    protected function calculateSalaryComponentsFromConfig(
        PayrollContext $context,
        EmployeeSalaryConfiguration $config,
        float $inssBase,
        float $employerInssBase,
        float $irtBase,
        array $componentAmounts,
    ): array {
        $breakdown = [];
        $manualComponents = $context->manualAdjustments['components'] ?? [];

        $entries = [
            [
                'code' => 'meal_allowance',
                'name' => 'Subsídio de Alimentação',
                'type' => 'benefit',
                'priority' => 20,
                'amount' => (float) $config->meal_allowance,
                'period' => $config->meal_allowance_period ?: 'daily',
            ],
            [
                'code' => 'transport_allowance',
                'name' => 'Subsídio de Transporte',
                'type' => 'benefit',
                'priority' => 21,
                'amount' => (float) $config->transport_allowance,
                'period' => $config->transport_allowance_period ?: 'daily',
            ],
            [
                'code' => 'housing_allowance',
                'name' => 'Subsídio de Habitação',
                'type' => 'benefit',
                'priority' => 22,
                'amount' => (float) $config->housing_allowance,
                'period' => 'fixed',
            ],
            [
                'code' => 'function_allowance',
                'name' => 'Subsídio de Função',
                'type' => 'earning',
                'priority' => 23,
                'amount' => (float) $config->function_allowance,
                'period' => 'fixed',
            ],
            [
                'code' => 'vacation_subsidy',
                'name' => 'Subsídio de Férias',
                'type' => 'benefit',
                'priority' => 50,
                'amount' => (float) $config->vacation_allowance,
                'period' => 'fixed',
            ],
            [
                'code' => 'christmas_subsidy',
                'name' => 'Subsídio de Natal',
                'type' => 'benefit',
                'priority' => 51,
                'amount' => (float) $config->christmas_allowance,
                'period' => 'fixed',
            ],
            [
                'code' => 'family_allowance',
                'name' => 'Abono de Família',
                'type' => 'benefit',
                'priority' => 52,
                'amount' => (float) $config->family_allowance,
                'period' => 'fixed',
            ],
            [
                'code' => 'additional_allowance',
                'name' => 'Abono Adicional',
                'type' => 'earning',
                'priority' => 53,
                'amount' => (float) $config->additional_allowance,
                'period' => 'fixed',
            ],
            [
                'code' => 'bonus',
                'name' => 'Bónus / Prémio',
                'type' => 'earning',
                'priority' => 54,
                'amount' => (float) $config->bonus_allowance,
                'period' => 'fixed',
            ],
        ];

        $handledCodes = ['base_salary', 'overtime', 'meal_subsidy', 'absence', 'lateness', 'inss', 'irt', 'employer_inss'];

        foreach ($entries as $entry) {
            $code = $entry['code'];
            $handledCodes[] = $code;
            $quantity = null;
            $baseAmount = null;

            if (array_key_exists($code, $manualComponents) && $manualComponents[$code] !== null) {
                $amount = round(abs((float) $manualComponents[$code]), 2);
            } else {
                $unitRate = max(0.0, (float) $entry['amount']);
                if ($unitRate <= 0) {
                    continue;
                }

                if ($entry['period'] === 'daily') {
                    $quantity = $context->workDays;
                    $baseAmount = $unitRate;
                    $amount = round($unitRate * $context->workDays, 2);
                } elseif ($entry['period'] === 'weekly') {
                    $quantity = round($context->workDays / 5, 2);
                    $baseAmount = $unitRate;
                    $amount = round($unitRate * $context->workDays / 5, 2);
                } else {
                    $amount = round($unitRate, 2);
                }
            }

            if ($amount <= 0) {
                continue;
            }

            $component = SalaryComponent::query()
                ->where('tenant_id', $context->period->tenant_id)
                ->where('code', $code)
                ->with(['regulations' => function ($query) use ($context): void {
                    $query->where('status', 'active')
                        ->where('country_code', 'AO')
                        ->where('regime_code', 'standard')
                        ->whereDate('effective_from', '<=', $context->period->period_start)
                        ->where(fn ($regulations) => $regulations->whereNull('effective_to')->orWhereDate('effective_to', '>=', $context->period->period_end))
                        ->whereNotNull('validated_at')
                        ->whereNotNull('validated_by')
                        ->orderByDesc('version');
                }])
                ->first();

            $regulation = $component?->regulations->first();
            $defaultInssApplicable = ! in_array($code, self::DEFAULT_INSS_EXEMPT_CODES, true);
            $employeeInssApplicable = (bool) ($regulation?->employee_inss_applicable ?? $defaultInssApplicable);
            $employerInssApplicable = (bool) ($regulation?->employer_inss_applicable ?? $defaultInssApplicable);
            $irtApplicable = (bool) ($regulation?->irt_applicable ?? ($component?->is_taxable ?? false));

            if ($employeeInssApplicable) {
                $inssBase += $amount;
            }
            if ($employerInssApplicable) {
                $employerInssBase += $amount;
            }
            if ($irtApplicable) {
                $irtBase += $amount;
            }

            $breakdown[] = [
                'code' => $code,
                'name' => $component?->name ?? $entry['name'],
                'type' => $component?->type ?? $entry['type'],
                'priority' => (int) ($component?->priority ?? $entry['priority']),
                'amount' => $amount,
                'salary_component_id' => $component?->id,
                'regulation_id' => $regulation?->id,
                'base_amount' => $baseAmount,
                'quantity' => $quantity,
                'rate' => null,
            ];

            $componentAmounts[$code] = $amount;
            $componentAmounts['gross_salary'] += $amount;
        }

        foreach (($config->other_allowances ?? []) as $idx => $other) {
            $otherAmount = round(abs((float) ($other['amount'] ?? 0)), 2);
            $otherName = trim((string) ($other['name'] ?? ''));
            if ($otherAmount <= 0 || $otherName === '') {
                continue;
            }

            $code = 'other_allowance_'.$idx;
            $handledCodes[] = $code;
            $inssApplicable = (bool) ($other['inss_applicable'] ?? true);
            $irtApplicable = (bool) ($other['irt_applicable'] ?? true);

            if ($inssApplicable) {
                $inssBase += $otherAmount;
                $employerInssBase += $otherAmount;
            }
            if ($irtApplicable) {
                $irtBase += $otherAmount;
            }

            $breakdown[] = [
                'code' => $code,
                'name' => $otherName,
                'type' => 'earning',
                'priority' => 60 + (int) $idx,
                'amount' => $otherAmount,
                'salary_component_id' => null,
                'regulation_id' => null,
                'base_amount' => null,
                'quantity' => null,
                'rate' => null,
            ];

            $componentAmounts[$code] = $otherAmount;
            $componentAmounts['gross_salary'] += $otherAmount;
        }

        foreach ($manualComponents as $manualCode => $manualVal) {
            $code = (string) $manualCode;
            if ($manualVal === null || in_array($code, $handledCodes, true) || str_starts_with($code, 'deduction_')) {
                continue;
            }

            $amount = round(abs((float) $manualVal), 2);
            if ($amount <= 0) {
                continue;
            }

            $breakdown[] = [
                'code' => $code,
                'name' => $code,
                'type' => 'earning',
                'priority' => 85,
                'amount' => $amount,
                'salary_component_id' => null,
                'regulation_id' => null,
                'base_amount' => null,
                'quantity' => null,
                'rate' => null,
            ];
            $inssBase += $amount;
            $employerInssBase += $amount;
            $irtBase += $amount;
            $componentAmounts['gross_salary'] += $amount;
        }

        foreach (($context->manualAdjustments['extra_items'] ?? []) as $idx => $extraItem) {
            if (($extraItem['type'] ?? 'earning') !== 'earning') {
                continue;
            }
            $extraAmount = round(abs((float) ($extraItem['amount'] ?? 0)), 2);
            if ($extraAmount <= 0) {
                continue;
            }
            $breakdown[] = [
                'code' => 'manual_earning_'.$idx,
                'name' => (string) ($extraItem['name'] ?? 'Rendimento manual'),
                'type' => 'earning',
                'priority' => 90,
                'amount' => $extraAmount,
                'salary_component_id' => null,
                'regulation_id' => null,
                'base_amount' => null,
                'quantity' => null,
                'rate' => null,
            ];
            $inssBase += $extraAmount;
            $employerInssBase += $extraAmount;
            $irtBase += $extraAmount;
            $componentAmounts['gross_salary'] += $extraAmount;
        }

        $this->appendMandatoryContractAllowances(
            $context,
            $breakdown,
            $inssBase,
            $employerInssBase,
            $irtBase,
            $componentAmounts,
        );

        $context->inssBase = $inssBase;
        $context->employerInssBase = $employerInssBase;
        $context->irtBase = $irtBase;

        return $breakdown;
    }

    public function scheduledWorkDates(Employee $employee, PayrollPeriod $period): array
    {
        $schedules = EmployeeSchedule::query()
            ->where('employee_id', $employee->id)
            ->where('is_active', true)
            ->whereDate('effective_from', '<=', $period->period_end)
            ->where(fn ($query) => $query->whereNull('effective_to')->orWhereDate('effective_to', '>=', $period->period_start))
            ->with('shift')
            ->orderByDesc('effective_from')
            ->get();
        $scheduledDates = [];
        $date = $period->period_start->copy()->startOfDay();
        $periodEnd = $period->period_end->copy()->startOfDay();

        while ($date->lessThanOrEqualTo($periodEnd)) {
            $schedule = $schedules->first(fn ($item) =>
                $item->effective_from->lessThanOrEqualTo($date)
                && (! $item->effective_to || $item->effective_to->greaterThanOrEqualTo($date))
            );

            if (! $schedule) {
                $workingDays = [1, 2, 3, 4, 5];
            } elseif (is_array($schedule->custom_days) && count($schedule->custom_days) > 0) {
                $workingDays = $schedule->custom_days;
            } elseif (is_array($schedule->shift?->working_days) && count($schedule->shift->working_days) > 0) {
                $workingDays = $schedule->shift->working_days;
            } else {
                $workingDays = [1, 2, 3, 4, 5];
            }

            if (in_array((int) $date->dayOfWeek, array_map('intval', $workingDays), true)) {
                $scheduledDates[] = $date->toDateString();
            }
            $date->addDay();
        }

        // Apply approved workday swaps (remove original_work_date, add compensation_date)
        $approvedSwaps = WorkdaySwapRequest::query()
            ->where('employee_id', $employee->id)
            ->where('status', 'approved')
            ->where(function ($q) use ($period): void {
                $q->whereBetween('original_work_date', [$period->period_start, $period->period_end])
                    ->orWhereBetween('compensation_date', [$period->period_start, $period->period_end]);
            })
            ->get(['original_work_date', 'compensation_date']);

        if ($approvedSwaps->isNotEmpty()) {
            $dateSet = array_fill_keys($scheduledDates, true);
            $periodStartStr = $period->period_start->toDateString();
            $periodEndStr = $period->period_end->toDateString();

            foreach ($approvedSwaps as $swap) {
                $orig = $swap->original_work_date?->toDateString();
                $comp = $swap->compensation_date?->toDateString();

                if ($orig && isset($dateSet[$orig])) {
                    unset($dateSet[$orig]);
                }
                if ($comp && $comp >= $periodStartStr && $comp <= $periodEndStr) {
                    $dateSet[$comp] = true;
                }
            }

            $scheduledDates = array_keys($dateSet);
            sort($scheduledDates);
        }

        return $scheduledDates;
    }
}
