<?php

namespace App\Http\Controllers\Api\V1\Payroll;

use App\Http\Controllers\Api\V1\BaseController;
use App\Models\Employee;
use App\Models\EmployeeSalaryConfiguration;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class EmployeeSalaryConfigurationController extends BaseController
{
    public function index(Request $request, Employee $employee): JsonResponse
    {
        $this->authorize('view', $employee);
        $user = $request->user();
        if ((int) $user->employee_id !== (int) $employee->id && ! $user->hasFieldPermission('employee', 'salary', 'view')) {
            return $this->error('Sem permissão para consultar configurações salariais deste funcionário.', 403);
        }

        $configurations = $employee->salaryConfigurations()
            ->with('creator:id,name,email')
            ->get()
            ->values();

        $latestId = $configurations->first()?->id;

        $mapped = $configurations->map(fn (EmployeeSalaryConfiguration $config) => $this->formatConfig(
            $config,
            $config->id === $latestId,
        ));

        $activeContractBaseSalary = $employee->activeContract()->value('base_salary');

        return $this->success([
            'configurations' => $mapped->all(),
            'latest' => $mapped->first(),
            'contract_base_salary' => $activeContractBaseSalary !== null ? (float) $activeContractBaseSalary : null,
        ]);
    }

    public function store(Request $request, Employee $employee): JsonResponse
    {
        $this->authorize('update', $employee);
        if (! $request->user()->hasFieldPermission('employee', 'salary', 'edit')) {
            return $this->error('Sem permissão para criar configurações salariais deste funcionário.', 403);
        }

        $validated = $request->validate([
            'title' => ['nullable', 'string', 'max:255'],
            'base_salary' => ['required', 'numeric', 'min:0'],
            'overtime_hourly_rate' => ['nullable', 'numeric', 'min:0'],
            'meal_allowance' => ['nullable', 'numeric', 'min:0'],
            'meal_allowance_period' => ['nullable', 'in:daily,weekly,fixed'],
            'transport_allowance' => ['nullable', 'numeric', 'min:0'],
            'transport_allowance_period' => ['nullable', 'in:daily,weekly,fixed'],
            'housing_allowance' => ['nullable', 'numeric', 'min:0'],
            'function_allowance' => ['nullable', 'numeric', 'min:0'],
            'vacation_allowance' => ['nullable', 'numeric', 'min:0'],
            'christmas_allowance' => ['nullable', 'numeric', 'min:0'],
            'family_allowance' => ['nullable', 'numeric', 'min:0'],
            'additional_allowance' => ['nullable', 'numeric', 'min:0'],
            'bonus_allowance' => ['nullable', 'numeric', 'min:0'],
            'other_allowances' => ['nullable', 'array'],
            'other_allowances.*.name' => ['required_with:other_allowances', 'string', 'max:120'],
            'other_allowances.*.amount' => ['required_with:other_allowances', 'numeric', 'min:0'],
            'other_allowances.*.inss_applicable' => ['sometimes', 'boolean'],
            'other_allowances.*.irt_applicable' => ['sometimes', 'boolean'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);

        $otherAllowances = collect($validated['other_allowances'] ?? [])
            ->map(fn (array $item) => [
                'name' => trim($item['name']),
                'amount' => round((float) $item['amount'], 2),
                'inss_applicable' => (bool) ($item['inss_applicable'] ?? true),
                'irt_applicable' => (bool) ($item['irt_applicable'] ?? true),
            ])
            ->filter(fn (array $item) => $item['name'] !== '' && $item['amount'] > 0)
            ->values()
            ->all();

        $config = EmployeeSalaryConfiguration::query()->create([
            'tenant_id' => $employee->tenant_id,
            'employee_id' => $employee->id,
            'created_by' => $request->user()->id,
            'title' => isset($validated['title']) && trim($validated['title']) !== '' ? trim($validated['title']) : null,
            'base_salary' => round((float) $validated['base_salary'], 2),
            'overtime_hourly_rate' => isset($validated['overtime_hourly_rate']) && $validated['overtime_hourly_rate'] !== ''
                ? round((float) $validated['overtime_hourly_rate'], 2)
                : null,
            'meal_allowance' => round((float) ($validated['meal_allowance'] ?? 0), 2),
            'meal_allowance_period' => $validated['meal_allowance_period'] ?? 'daily',
            'transport_allowance' => round((float) ($validated['transport_allowance'] ?? 0), 2),
            'transport_allowance_period' => $validated['transport_allowance_period'] ?? 'daily',
            'housing_allowance' => round((float) ($validated['housing_allowance'] ?? 0), 2),
            'function_allowance' => round((float) ($validated['function_allowance'] ?? 0), 2),
            'vacation_allowance' => round((float) ($validated['vacation_allowance'] ?? 0), 2),
            'christmas_allowance' => round((float) ($validated['christmas_allowance'] ?? 0), 2),
            'family_allowance' => round((float) ($validated['family_allowance'] ?? 0), 2),
            'additional_allowance' => round((float) ($validated['additional_allowance'] ?? 0), 2),
            'bonus_allowance' => round((float) ($validated['bonus_allowance'] ?? 0), 2),
            'other_allowances' => $otherAllowances,
            'notes' => isset($validated['notes']) && trim($validated['notes']) !== '' ? trim($validated['notes']) : null,
        ]);

        $config->load('creator:id,name,email');

        return $this->success(
            $this->formatConfig($config, true),
            'Configuração de salário criada e definida como ativa.',
            201,
        );
    }

    private function formatConfig(EmployeeSalaryConfiguration $config, bool $isActive): array
    {
        return [
            'id' => $config->id,
            'employee_id' => $config->employee_id,
            'title' => $config->title,
            'base_salary' => (float) $config->base_salary,
            'overtime_hourly_rate' => $config->overtime_hourly_rate !== null ? (float) $config->overtime_hourly_rate : null,
            'meal_allowance' => (float) $config->meal_allowance,
            'meal_allowance_period' => $config->meal_allowance_period,
            'transport_allowance' => (float) $config->transport_allowance,
            'transport_allowance_period' => $config->transport_allowance_period,
            'housing_allowance' => (float) $config->housing_allowance,
            'function_allowance' => (float) $config->function_allowance,
            'vacation_allowance' => (float) $config->vacation_allowance,
            'christmas_allowance' => (float) $config->christmas_allowance,
            'family_allowance' => (float) $config->family_allowance,
            'additional_allowance' => (float) $config->additional_allowance,
            'bonus_allowance' => (float) $config->bonus_allowance,
            'other_allowances' => $config->other_allowances ?? [],
            'notes' => $config->notes,
            'is_active' => $isActive,
            'created_by' => $config->creator ? [
                'id' => $config->creator->id,
                'name' => $config->creator->name,
                'email' => $config->creator->email,
            ] : null,
            'created_at' => $config->created_at?->toIso8601String(),
            'updated_at' => $config->updated_at?->toIso8601String(),
        ];
    }
}
