<?php

namespace App\Http\Controllers\Api\V1\Payroll;

use App\Http\Controllers\Api\V1\BaseController;
use App\Models\Deduction;
use App\Models\Employee;
use App\Models\EmployeeSalaryComponent;
use App\Models\PayrollRecord;
use App\Models\PayrollRecordItem;
use App\Models\SalaryComponent;
use App\Models\Setting;
use App\Services\Payroll\RemunerationDefaultsService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class EmployeePayrollSettingsController extends BaseController
{
    public function show(Request $request, Employee $employee): JsonResponse
    {
        $this->authorize('view', $employee);
        $user = $request->user();
        if ((int) $user->employee_id !== (int) $employee->id && ! $user->hasFieldPermission('employee', 'salary', 'view')) {
            return $this->error('Sem permissão para consultar dados salariais deste funcionário.', 403);
        }

        $validated = $request->validate([
            'period' => ['sometimes', 'date_format:Y-m'],
        ]);

        return $this->success($this->settingsFor($employee, $validated['period'] ?? null));
    }

    public function update(Request $request, Employee $employee): JsonResponse
    {
        $this->authorize('update', $employee);
        if (! $request->user()->hasFieldPermission('employee', 'salary', 'edit')) {
            return $this->error('Sem permissão para alterar dados salariais deste funcionário.', 403);
        }

        $validated = $request->validate([
            'allowances' => ['required', 'array'],
            'allowances.meal.amount' => ['nullable', 'numeric', 'min:0'],
            'allowances.meal.period' => ['required', 'in:daily,weekly,fixed'],
            'allowances.meal.use_global' => ['sometimes', 'boolean'],
            'allowances.transport.amount' => ['nullable', 'numeric', 'min:0'],
            'allowances.transport.period' => ['required', 'in:daily,weekly,fixed'],
            'allowances.transport.use_global' => ['sometimes', 'boolean'],
            'allowances.vacation.amount' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'allowances.vacation.use_global' => ['sometimes', 'boolean'],
            'allowances.christmas.amount' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'allowances.christmas.use_global' => ['sometimes', 'boolean'],
            'allowances.family.amount' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'allowances.family.use_global' => ['sometimes', 'boolean'],
            'allowances.additional.amount' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'allowances.additional.use_global' => ['sometimes', 'boolean'],
            'allowances.bonus.amount' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'allowances.bonus.use_global' => ['sometimes', 'boolean'],
        ]);

        $contract = $employee->activeContract()->first();
        if (! $contract) {
            return $this->error('O funcionário não possui contrato ativo para configurar remunerações.', 422);
        }

        DB::transaction(function () use ($employee, $contract, $validated): void {
            foreach (RemunerationDefaultsService::ALLOWANCES as $key => $definition) {
                if (! array_key_exists($key, $validated['allowances'])) {
                    continue;
                }

                $entry = $validated['allowances'][$key];
                $useGlobal = (bool) ($entry['use_global'] ?? false) || ($entry['amount'] ?? null) === null;

                $component = SalaryComponent::query()
                    ->where('tenant_id', $employee->tenant_id)
                    ->where('code', $definition['code'])
                    ->first();

                if ($useGlobal) {
                    if ($component) {
                        EmployeeSalaryComponent::query()
                            ->where('employee_id', $employee->id)
                            ->where('contract_id', $contract->id)
                            ->where('salary_component_id', $component->id)
                            ->delete();
                    }

                    continue;
                }

                $component ??= SalaryComponent::query()->create([
                    'tenant_id' => $employee->tenant_id,
                    'code' => $definition['code'],
                    'name' => $definition['name'],
                    'type' => 'benefit',
                    'calculation_type' => 'fixed',
                    'default_value' => 0,
                    'is_taxable' => false,
                    'is_mandatory' => false,
                    'is_active' => true,
                ]);

                if (! $component->is_active) {
                    $component->update(['is_active' => true]);
                }

                EmployeeSalaryComponent::query()->updateOrCreate(
                    [
                        'employee_id' => $employee->id,
                        'contract_id' => $contract->id,
                        'salary_component_id' => $component->id,
                    ],
                    [
                        'tenant_id' => $employee->tenant_id,
                        'custom_value' => $entry['amount'],
                        'calculation_period' => $entry['period'] ?? $definition['period'],
                        'start_date' => $contract->start_date,
                        'end_date' => $contract->end_date,
                        'is_active' => true,
                    ],
                );
            }
        });

        return $this->success($this->settingsFor($employee), 'Subsídios do funcionário atualizados.');
    }

    private function settingsFor(Employee $employee, ?string $month = null): array
    {
        $monthStart = Carbon::createFromFormat('Y-m', $month ?? now()->format('Y-m'))->startOfMonth();
        $monthEnd = $monthStart->copy()->endOfMonth();
        $advanceMonthlyLimit = max(0, (float) (Setting::query()
            ->where('tenant_id', $employee->tenant_id)
            ->where('group', 'payroll')
            ->where('key', 'advance.monthly_limit')
            ->value('value') ?? 0));
        $advanceMonthlyUsed = (float) PayrollRecordItem::query()
            ->whereHas('deduction', fn ($query) => $query
                ->where('employee_id', $employee->id)
                ->where('deduction_type', 'advance'))
            ->whereHas('payrollRecord', fn ($query) => $query
                ->where('employee_id', $employee->id)
                ->whereIn('status', ['calculated', 'approved', 'paid'])
                ->whereHas('period', fn ($periodQuery) => $periodQuery
                    ->whereBetween('period_start', [$monthStart->toDateString(), $monthEnd->toDateString()])))
            ->get(['amount'])
            ->sum(fn (PayrollRecordItem $item) => abs((float) $item->amount));
        $advanceMonthlyReserved = Deduction::query()
            ->where('employee_id', $employee->id)
            ->where('deduction_type', 'advance')
            ->where('amount_type', 'fixed')
            ->where('status', 'active')
            ->where(fn ($query) => $query->whereNull('starts_at')->orWhereDate('starts_at', '<=', $monthEnd))
            ->get()
            ->sum(function (Deduction $deduction) use ($employee, $monthStart, $monthEnd): float {
                $alreadyInPayroll = PayrollRecordItem::query()
                    ->where('deduction_id', $deduction->id)
                    ->whereHas('payrollRecord', fn ($query) => $query
                        ->where('employee_id', $employee->id)
                        ->whereIn('status', ['calculated', 'approved', 'paid'])
                        ->whereHas('period', fn ($periodQuery) => $periodQuery
                            ->whereBetween('period_start', [$monthStart->toDateString(), $monthEnd->toDateString()])))
                    ->exists();
                if ($alreadyInPayroll) {
                    return 0.0;
                }

                if (! $deduction->is_recurring && $deduction->total_amount === null && (float) $deduction->paid_amount > 0) {
                    return 0.0;
                }

                $installment = (float) ($deduction->installment_amount ?? $deduction->amount);
                $balance = $deduction->total_amount !== null
                    ? max(0, (float) $deduction->total_amount - (float) $deduction->paid_amount)
                    : $installment;

                return min($installment, $balance);
            });

        $contract = $employee->activeContract()->first();
        $assignments = $contract
            ? $employee->salaryComponents()
                ->where('contract_id', $contract->id)
                ->where('is_active', true)
                ->with('component:id,code,default_value')
                ->get()
                ->keyBy(fn (EmployeeSalaryComponent $assignment) => $assignment->component?->code)
            : collect();

        $globalDefaults = RemunerationDefaultsService::forTenant($employee->tenant_id);

        $allowances = [];
        foreach (RemunerationDefaultsService::ALLOWANCES as $key => $definition) {
            $assignment = $assignments->get($definition['code']);
            $global = $globalDefaults['allowances'][$key] ?? ['amount' => 0.0, 'period' => $definition['period']];
            $allowances[$key] = [
                'amount' => $assignment
                    ? (float) ($assignment->custom_value ?? $assignment->component?->default_value ?? 0)
                    : (float) $global['amount'],
                'period' => $assignment
                    ? ($assignment->calculation_period ?? $definition['period'])
                    : $global['period'],
                'configured' => $assignment !== null,
                'global_amount' => (float) $global['amount'],
                'global_period' => $global['period'],
            ];
        }

        return [
            'has_active_contract' => $contract !== null,
            'allowances' => $allowances,
            'global_overtime_hourly_rate' => $globalDefaults['overtime_hourly_rate'],
            'advance_month' => $monthStart->format('Y-m'),
            'advance_monthly_limit' => null,
            'advance_monthly_used' => $advanceMonthlyUsed,
            'advance_monthly_reserved' => $advanceMonthlyReserved,
            'advance_monthly_remaining' => null,
        ];
    }

    public function history(Request $request, Employee $employee): JsonResponse
    {
        $this->authorize('view', $employee);
        $user = $request->user();
        if ((int) $user->employee_id !== (int) $employee->id && ! $user->hasFieldPermission('employee', 'salary', 'view')) {
            return $this->error('Sem permissão para consultar o histórico salarial deste funcionário.', 403);
        }

        $validated = $request->validate([
            'year' => ['sometimes', 'nullable', 'integer', 'min:2000', 'max:2100'],
        ]);

        $allRecords = PayrollRecord::query()
            ->where('employee_id', $employee->id)
            ->with(['period', 'items'])
            ->get()
            ->sortByDesc(fn (PayrollRecord $r) => sprintf(
                '%s-%010d',
                $r->period?->period_start?->format('Y-m-d') ?? '0000-00-00',
                $r->id
            ))
            ->values();

        $availableYears = $allRecords
            ->map(fn (PayrollRecord $r) => $r->period?->period_start?->year)
            ->filter()
            ->unique()
            ->sortDesc()
            ->values()
            ->all();

        $selectedYear = isset($validated['year']) ? (int) $validated['year'] : null;
        $filtered = $selectedYear !== null
            ? $allRecords->filter(fn (PayrollRecord $r) => $r->period?->period_start?->year === $selectedYear)->values()
            : $allRecords;

        $mapped = $filtered->map(function (PayrollRecord $record): array {
            $items = $record->items;
            $breakdown = collect($record->details['breakdown'] ?? []);

            if ($items->isNotEmpty()) {
                $earningsItems = $items
                    ->where('category', 'earning')
                    ->map(fn (PayrollRecordItem $item) => [
                        'code' => $item->code,
                        'name' => $item->name,
                        'amount' => round(abs((float) $item->amount), 2),
                        'category' => $item->category,
                    ])
                    ->values()
                    ->all();

                $deductionItems = $items
                    ->whereIn('category', ['deduction', 'tax'])
                    ->map(fn (PayrollRecordItem $item) => [
                        'code' => $item->code,
                        'name' => $item->name,
                        'amount' => round(abs((float) $item->amount), 2),
                        'category' => $item->category,
                    ])
                    ->values()
                    ->all();
            } else {
                $earningsItems = $breakdown
                    ->where('type', 'earning')
                    ->map(fn (array $b) => [
                        'code' => (string) ($b['code'] ?? 'earning'),
                        'name' => (string) ($b['name'] ?? 'Provento'),
                        'amount' => round(abs((float) ($b['amount'] ?? 0)), 2),
                        'category' => 'earning',
                    ])
                    ->values()
                    ->all();

                $deductionItems = $breakdown
                    ->whereIn('type', ['deduction', 'tax'])
                    ->map(fn (array $b) => [
                        'code' => (string) ($b['code'] ?? 'deduction'),
                        'name' => (string) ($b['name'] ?? 'Desconto'),
                        'amount' => round(abs((float) ($b['amount'] ?? 0)), 2),
                        'category' => (string) ($b['type'] ?? 'deduction'),
                    ])
                    ->values()
                    ->all();
            }

            $inssEmployee = (float) (collect($deductionItems)->firstWhere('code', 'inss')['amount'] ?? 0.0);
            $irt = (float) ($record->total_taxes ?? 0);
            $nonTaxDeductions = (float) ($record->total_deductions ?? 0);
            $otherDeductions = round(max(0.0, $nonTaxDeductions - $inssEmployee), 2);
            $totalDeductionsAll = round($nonTaxDeductions + $irt, 2);

            $period = $record->period;

            return [
                'record_id' => $record->id,
                'period_id' => $record->payroll_period_id,
                'period_name' => $period ? $period->displayName() : "#{$record->payroll_period_id}",
                'period_type' => $period?->period_type ?? 'monthly',
                'period_start' => $period?->period_start?->format('Y-m-d'),
                'period_end' => $period?->period_end?->format('Y-m-d'),
                'period_status' => $period?->status ?? $record->status,
                'record_status' => $record->status,
                'base_salary' => round((float) ($record->base_salary ?? 0), 2),
                'gross_salary' => round((float) ($record->gross_salary ?? 0), 2),
                'inss_employee' => round($inssEmployee, 2),
                'irt' => round($irt, 2),
                'other_deductions' => $otherDeductions,
                'total_deductions' => $totalDeductionsAll,
                'net_salary' => round((float) ($record->net_salary ?? 0), 2),
                'employer_inss' => round((float) ($record->employer_inss ?? 0), 2),
                'employer_cost' => round((float) ($record->employer_cost ?? 0), 2),
                'earnings_items' => $earningsItems,
                'deduction_items' => $deductionItems,
            ];
        })->values();

        $summary = [
            'periods_count' => $mapped->count(),
            'total_base_salary' => round((float) $mapped->sum('base_salary'), 2),
            'total_earnings' => round((float) $mapped->sum('gross_salary'), 2),
            'total_deductions' => round((float) $mapped->sum('total_deductions'), 2),
            'total_inss' => round((float) $mapped->sum('inss_employee'), 2),
            'total_irt' => round((float) $mapped->sum('irt'), 2),
            'total_other_deductions' => round((float) $mapped->sum('other_deductions'), 2),
            'total_net' => round((float) $mapped->sum('net_salary'), 2),
            'total_employer_inss' => round((float) $mapped->sum('employer_inss'), 2),
            'total_employer_cost' => round((float) $mapped->sum('employer_cost'), 2),
        ];

        $employee->loadMissing('tenant:id,currency');

        return $this->success([
            'currency' => $employee->tenant?->currency ?? 'AOA',
            'available_years' => $availableYears,
            'summary' => $summary,
            'records' => $mapped->all(),
        ]);
    }
}
