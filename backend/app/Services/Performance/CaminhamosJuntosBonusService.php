<?php

namespace App\Services\Performance;

use App\Models\AnnualPerformanceBonus;
use App\Models\Employee;
use App\Models\EmployeeBonus;
use App\Models\EmployeeContract;
use App\Models\LoyaltyBonusRegulation;
use App\Models\PerformanceEvaluation;
use App\Models\SignatureRequest;
use App\Models\User;
use App\Services\Signature\SignableRegistry;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

class CaminhamosJuntosBonusService
{
    public const MODE = 'caminhamos_juntos';

    public function resolveLatestContract(Employee $employee): ?EmployeeContract
    {
        return EmployeeContract::query()
            ->where('employee_id', $employee->id)
            ->with(['department:id,name', 'position:id,title,bonus_category,bonus_factor'])
            ->orderByDesc('is_active')
            ->orderByDesc('updated_at')
            ->orderByDesc('id')
            ->first();
    }

    public function resolveEffectiveEntryDate(Employee $employee, ?EmployeeContract $contract = null): ?Carbon
    {
        if ($contract?->start_date !== null) {
            return Carbon::parse($contract->start_date)->startOfDay();
        }
        if ($employee->hired_at !== null) {
            return Carbon::parse($employee->hired_at)->startOfDay();
        }

        return null;
    }

    /**
     * Calculate completed years of seniority starting from regulation seniority_start_date (2023-01-01).
     * Employees with < 1 full year are ineligible (returns 0).
     */
    public function calculateSeniorityYears(
        Employee $employee,
        int $referenceYear,
        ?LoyaltyBonusRegulation $regulation = null,
        ?EmployeeContract $contract = null
    ): int {
        $entryDate = $this->resolveEffectiveEntryDate($employee, $contract);
        if ($entryDate === null) {
            return 0;
        }

        $startDateFloor = $regulation?->seniority_start_date?->copy()->startOfDay()
            ?? Carbon::create(2023, 1, 1, 0, 0, 0);

        $effectiveStart = $entryDate->greaterThan($startDateFloor) ? $entryDate : $startDateFloor;

        $yearEndPlusOne = Carbon::create($referenceYear, 12, 31, 0, 0, 0)->addDay();
        if ($effectiveStart->greaterThanOrEqualTo($yearEndPlusOne)) {
            return 0;
        }

        return (int) $effectiveStart->diffInYears($yearEndPlusOne);
    }

    public function resolveSeniorityBase(int $seniorityYears, LoyaltyBonusRegulation $regulation): float
    {
        if ($seniorityYears < 1) {
            return 0.0;
        }

        $tiers = $regulation->seniority_tiers ?? LoyaltyBonusRegulation::DEFAULT_SENIORITY_TIERS;
        $capped = min($seniorityYears, 10);

        return (float) ($tiers[(string) $capped] ?? $tiers[$capped] ?? 0.0);
    }

    /**
     * Build overview for all active employees for the Caminhamos Juntos program.
     *
     * @param  array<int>|null  $allowedDepartmentIds
     * @return array{regulation: LoyaltyBonusRegulation, employees: Collection}
     */
    public function getAnnualOverview(
        int $tenantId,
        int $year,
        ?int $departmentId = null,
        ?string $search = null,
        ?array $allowedDepartmentIds = null
    ): array {
        $regulation = LoyaltyBonusRegulation::defaultForTenant($tenantId, $year);

        $employees = Employee::query()
            ->where('tenant_id', $tenantId)
            ->where('status', 'active')
            ->with([
                'department:id,name',
                'position:id,title,bonus_category,bonus_factor',
                'activeContract',
            ])
            ->when($allowedDepartmentIds !== null, fn ($q) => $q->whereIn('department_id', $allowedDepartmentIds))
            ->when($departmentId !== null, fn ($q) => $q->where('department_id', $departmentId))
            ->when($search !== null && $search !== '', function ($q) use ($search): void {
                $q->where(function ($qq) use ($search): void {
                    $qq->where('first_name', 'like', "%{$search}%")
                        ->orWhere('last_name', 'like', "%{$search}%")
                        ->orWhere('employee_code', 'like', "%{$search}%");
                });
            })
            ->orderByDesc('caminhamos_juntos_enrolled')
            ->orderBy('first_name')
            ->orderBy('last_name')
            ->get();

        if ($employees->isEmpty()) {
            return [
                'regulation' => $regulation,
                'employees' => collect(),
            ];
        }

        $employeeIds = $employees->pluck('id')->all();

        $latestContractsByEmployee = EmployeeContract::query()
            ->whereIn('employee_id', $employeeIds)
            ->with(['department:id,name', 'position:id,title,bonus_category,bonus_factor'])
            ->orderByDesc('is_active')
            ->orderByDesc('updated_at')
            ->orderByDesc('id')
            ->get()
            ->groupBy('employee_id')
            ->map(fn (Collection $group) => $group->first());

        $monthlyEvaluations = PerformanceEvaluation::query()
            ->where('tenant_id', $tenantId)
            ->whereIn('employee_id', $employeeIds)
            ->where('cycle', 'monthly')
            ->where('reference_year', $year)
            ->get()
            ->groupBy('employee_id');

        $savedBonuses = AnnualPerformanceBonus::query()
            ->where('tenant_id', $tenantId)
            ->where('calculation_mode', self::MODE)
            ->whereIn('employee_id', $employeeIds)
            ->where('reference_year', $year)
            ->with(['signatureRequest:id,uuid,status,signed_at'])
            ->get()
            ->keyBy('employee_id');

        $rows = $employees->map(function (Employee $employee) use ($regulation, $monthlyEvaluations, $savedBonuses, $latestContractsByEmployee, $year) {
            /** @var EmployeeContract|null $latestContract */
            $latestContract = $latestContractsByEmployee->get($employee->id);
            $effectivePosition = $latestContract?->position ?? $employee->position;
            $effectiveDepartment = $latestContract?->department ?? $employee->department;
            $effectiveEntryDate = $this->resolveEffectiveEntryDate($employee, $latestContract);

            $seniorityYears = $this->calculateSeniorityYears($employee, $year, $regulation, $latestContract);
            $isEligible = $seniorityYears >= 1;
            $ineligibilityReason = $isEligible
                ? null
                : ($effectiveEntryDate === null
                    ? 'Sem data de entrada registada'
                    : 'Antiguidade inferior a 1 ano completo desde 2023-01-01');

            $seniorityBase = $this->resolveSeniorityBase($seniorityYears, $regulation);
            $positionFactor = $effectivePosition
                ? $effectivePosition->resolvedBonusFactor($regulation->position_factors)
                : (float) ($regulation->position_factors['other'] ?? 0.70);

            $evals = $monthlyEvaluations->get($employee->id, collect());
            $a1Values = [];
            $a2Values = [];
            $months = [];
            $vetoMonths = 0;

            foreach ($evals as $eval) {
                $monthKey = $eval->reference_month ? substr($eval->reference_month, 5, 2) : null;
                if ($monthKey === null || $monthKey === '') {
                    continue;
                }

                $supScore = $eval->supervisor_monthly_score !== null
                    ? (float) $eval->supervisor_monthly_score
                    : (float) ($eval->percentage ?? $eval->score ?? 0);
                $mgrScore = $eval->manager_monthly_score !== null
                    ? (float) $eval->manager_monthly_score
                    : (float) ($eval->percentage ?? $eval->score ?? 0);

                if ($eval->has_disciplinary_veto) {
                    $supScore = 0.0;
                    $mgrScore = 0.0;
                    $vetoMonths++;
                }

                $months[$monthKey] = [
                    'id' => $eval->id,
                    'score' => (float) $eval->score,
                    'percentage' => (float) ($eval->percentage ?? $eval->score ?? 0),
                    'supervisor_monthly_score' => $supScore,
                    'manager_monthly_score' => $mgrScore,
                    'grade' => $eval->grade,
                    'has_disciplinary_veto' => (bool) $eval->has_disciplinary_veto,
                    'status' => $eval->status,
                ];

                if ($eval->status === 'approved') {
                    $a1Values[] = min(1.0, max(0.0, $supScore / 100));
                    $a2Values[] = min(1.0, max(0.0, $mgrScore / 100));
                }
            }

            $a1 = count($a1Values) > 0 ? round(array_sum($a1Values) / count($a1Values), 4) : 0.0;
            $a2 = count($a2Values) > 0 ? round(array_sum($a2Values) / count($a2Values), 4) : 0.0;

            $saved = $savedBonuses->get($employee->id);
            $b = $saved && $saved->b_score !== null ? (float) $saved->b_score : 1.0;
            $annualPerfFactor = round($a1 * $a2 * $b, 4);
            $projectedMonthly = $isEligible
                ? round($seniorityBase * $positionFactor * $annualPerfFactor, 2)
                : 0.0;
            $projectedAnnual = round($projectedMonthly * 12, 2);

            return [
                'employee_id' => $employee->id,
                'employee_code' => $employee->employee_code,
                'full_name' => $employee->full_name,
                'is_enrolled' => (bool) $employee->caminhamos_juntos_enrolled,
                'hired_at' => $employee->hired_at?->toDateString(),
                'entry_date' => $effectiveEntryDate?->toDateString(),
                'contract_id' => $latestContract?->id,
                'contract_base_salary' => $latestContract ? (float) $latestContract->base_salary : null,
                'contract_updated_at' => $latestContract?->updated_at?->toISOString(),
                'department' => $effectiveDepartment?->name,
                'position' => $effectivePosition?->title,
                'position_category' => $effectivePosition?->bonus_category ?? 'other',
                'reference_year' => $year,
                'is_eligible' => $isEligible,
                'ineligibility_reason' => $ineligibilityReason,
                'seniority_years' => $seniorityYears,
                'seniority_base_amount' => $seniorityBase,
                'position_factor' => $positionFactor,
                'months' => $months,
                'months_evaluated' => count($a1Values),
                'veto_months' => $vetoMonths,
                'a1_score' => $a1,
                'a2_score' => $a2,
                'b_score' => $b,
                'annual_performance_factor' => $annualPerfFactor,
                'projected_monthly_amount' => $projectedMonthly,
                'projected_annual_amount' => $projectedAnnual,
                'has_enrollment_document' => ! empty($employee->caminhamos_juntos_document_path),
                'enrollment_document_name' => $employee->caminhamos_juntos_document_name,
                'enrollment_document_url' => $employee->caminhamos_juntos_document_path,
                'annual_bonus' => $saved ? $this->serializeBonus($saved) : null,
            ];
        })->values();

        return [
            'regulation' => $regulation,
            'employees' => $rows,
        ];
    }

    /**
     * Stage 1 (Apr 1-15): Finance pre-evaluates eligible employees.
     *
     * @param  array<int>|null  $employeeIds
     * @param  array<int, array<string, mixed>>|null  $overrides
     */
    public function preEvaluate(
        int $tenantId,
        int $year,
        User $actor,
        ?array $employeeIds = null,
        ?array $overrides = null
    ): Collection {
        $overview = $this->getAnnualOverview($tenantId, $year);
        $regulation = $overview['regulation'];
        $rows = $overview['employees'];

        if ($employeeIds !== null && count($employeeIds) > 0) {
            $rows = $rows->whereIn('employee_id', $employeeIds);
        } else {
            $rows = $rows->where('is_enrolled', true);
        }

        $createdOrUpdated = collect();

        foreach ($rows as $row) {
            if (! $row['is_eligible']) {
                if ($employeeIds !== null && count($employeeIds) === 1) {
                    throw new InvalidArgumentException($row['ineligibility_reason'] ?? 'Colaborador inelegível para o prémio.');
                }

                continue;
            }

            $empId = $row['employee_id'];
            $existing = AnnualPerformanceBonus::query()
                ->where('tenant_id', $tenantId)
                ->where('employee_id', $empId)
                ->where('reference_year', $year)
                ->where('calculation_mode', self::MODE)
                ->first();

            if ($existing && in_array($existing->status, ['observation', 'paid', 'paid_partial_50', 'revoked', 'forfeited'], true)) {
                continue;
            }

            $empOverride = $overrides[$empId] ?? [];
            $a1 = isset($empOverride['a1_score']) ? min(1.0, max(0.0, (float) $empOverride['a1_score'])) : (float) $row['a1_score'];
            $a2 = isset($empOverride['a2_score']) ? min(1.0, max(0.0, (float) $empOverride['a2_score'])) : (float) $row['a2_score'];
            $b = $existing?->b_score !== null ? (float) $existing->b_score : 1.0;

            $annualFactor = round($a1 * $a2 * $b, 4);
            $monthlyBonus = round((float) $row['seniority_base_amount'] * (float) $row['position_factor'] * $annualFactor, 2);
            $annualBonusAmount = round($monthlyBonus * 12, 2);

            $contract = EmployeeContract::query()
                ->where('employee_id', $empId)
                ->orderByDesc('is_active')
                ->orderByDesc('updated_at')
                ->orderByDesc('id')
                ->first();

            $payload = [
                'tenant_id' => $tenantId,
                'employee_id' => $empId,
                'employee_contract_id' => $contract?->id,
                'calculation_mode' => self::MODE,
                'regulation_id' => $regulation->id,
                'reference_year' => $year,
                'months_evaluated' => $row['months_evaluated'],
                'average_percentage' => round((($a1 + $a2) / 2) * 100, 2),
                'annual_bonus_target' => round((float) $row['seniority_base_amount'] * (float) $row['position_factor'] * 12, 2),
                'seniority_years' => $row['seniority_years'],
                'seniority_base_amount' => $row['seniority_base_amount'],
                'position_factor' => $row['position_factor'],
                'a1_score' => $a1,
                'a2_score' => $a2,
                'b_score' => $b,
                'annual_performance_factor' => $annualFactor,
                'monthly_bonus_amount' => $monthlyBonus,
                'calculated_amount' => $annualBonusAmount,
                'payout_percentage' => 100.00,
                'paying_tenant_id' => $tenantId,
                'payment_reference_month' => sprintf('%04d-12', $year + 1),
                'scheduled_payment_date' => sprintf('%04d-%s', $year + 1, $regulation->payment_mmdd ?: '12-24'),
                'status' => 'pre_evaluated',
                'pre_evaluated_by' => $actor->id,
                'pre_evaluated_at' => now(),
                'notes' => $empOverride['notes'] ?? null,
            ];

            if ($existing) {
                $existing->update($payload);
                $createdOrUpdated->push($existing->fresh());
            } else {
                $createdOrUpdated->push(AnnualPerformanceBonus::query()->create($payload));
            }
        }

        return $createdOrUpdated;
    }

    /**
     * Stage 2 (Apr 15-20): General Director sets company efficiency & employee annual factor (B).
     */
    public function directorReview(
        AnnualPerformanceBonus $bonus,
        float $companyEfficiencyFactor,
        float $employeeAnnualFactor,
        User $actor,
        ?string $notes = null
    ): AnnualPerformanceBonus {
        $this->ensureMode($bonus);
        if (! in_array($bonus->status, ['pre_evaluated', 'director_reviewed'], true)) {
            throw new InvalidArgumentException('Apenas prémios em pré-avaliação ou reavaliação podem ser avaliados pelo Diretor-Geral.');
        }

        $company = min(1.0, max(0.0, $companyEfficiencyFactor));
        $employee = min(1.0, max(0.0, $employeeAnnualFactor));
        $b = round($company * $employee, 4);

        $a1 = (float) ($bonus->a1_score ?? 0);
        $a2 = (float) ($bonus->a2_score ?? 0);
        $annualFactor = round($a1 * $a2 * $b, 4);

        $monthlyBonus = round((float) $bonus->seniority_base_amount * (float) $bonus->position_factor * $annualFactor, 2);
        $annualAmount = round($monthlyBonus * 12, 2);

        $bonus->update([
            'company_efficiency_factor' => $company,
            'employee_annual_factor' => $employee,
            'b_score' => $b,
            'annual_performance_factor' => $annualFactor,
            'monthly_bonus_amount' => $monthlyBonus,
            'calculated_amount' => $annualAmount,
            'status' => 'director_reviewed',
            'director_reviewed_by' => $actor->id,
            'director_reviewed_at' => now(),
            'notes' => $notes ?? $bonus->notes,
        ]);

        return $bonus->fresh(['employee', 'signatureRequest']);
    }

    /**
     * Stage 3 (by Apr 30): Approve and publish, entering the May-Dec observation period.
     */
    public function publish(AnnualPerformanceBonus $bonus, User $actor): AnnualPerformanceBonus
    {
        $this->ensureMode($bonus);
        if ($bonus->status !== 'director_reviewed') {
            throw new InvalidArgumentException('O prémio deve passar pela reavaliação do Diretor-Geral antes de ser aprovado e publicado.');
        }

        $bonus->update([
            'status' => 'observation',
            'published_by' => $actor->id,
            'published_at' => now(),
            'approved_by' => $actor->id,
            'approved_at' => now(),
        ]);

        return $bonus->fresh(['employee', 'signatureRequest']);
    }

    /**
     * Stage 4 (May-Dec Observation): Revoke bonus for serious disciplinary violation or company loss.
     */
    public function revoke(AnnualPerformanceBonus $bonus, string $reason, User $actor): AnnualPerformanceBonus
    {
        $this->ensureMode($bonus);
        if (! in_array($bonus->status, ['pre_evaluated', 'director_reviewed', 'observation'], true)) {
            throw new InvalidArgumentException('Este prémio já não pode ser revogado no estado atual.');
        }

        $bonus->update([
            'status' => 'revoked',
            'revoked_by' => $actor->id,
            'revoked_at' => now(),
            'revocation_reason' => trim($reason),
        ]);

        return $bonus->fresh(['employee', 'signatureRequest']);
    }

    /**
     * Stage 5a: Request employee confirmation signature prior to Dec 24 payout.
     */
    public function requestConfirmationSignature(AnnualPerformanceBonus $bonus, User $actor): SignatureRequest
    {
        $this->ensureMode($bonus);
        if ($bonus->status !== 'observation') {
            throw new InvalidArgumentException('A assinatura de confirmação só pode ser solicitada durante o período de observação aprovado.');
        }

        $bonus->loadMissing('employee');
        $descriptor = SignableRegistry::describe('annual_performance_bonus', $bonus);
        $plainToken = Str::random(64);

        $sigRequest = SignatureRequest::query()->create([
            'tenant_id' => $bonus->tenant_id,
            'requested_by' => $actor->id,
            'signable_type' => AnnualPerformanceBonus::class,
            'signable_id' => $bonus->id,
            'document_title' => $descriptor['title'],
            'document_summary' => $descriptor['summary'],
            'document_hash' => $descriptor['hash'],
            'signer_name' => $bonus->employee?->full_name ?? 'Colaborador',
            'signer_role' => 'Colaborador Premiado',
            'signature_slot' => SignatureRequest::SLOT_EMPLOYEE,
            'token_hash' => hash('sha256', $plainToken),
            'status' => SignatureRequest::STATUS_PENDING,
            'expires_at' => now()->addDays(30),
        ]);

        $bonus->update(['signature_request_id' => $sigRequest->id]);

        return $sigRequest;
    }

    /**
     * Stage 5b (Dec 24): Execute payout and generate taxable EmployeeBonus for IRT retention.
     */
    public function pay(
        AnnualPerformanceBonus $bonus,
        string $paymentMethod,
        ?int $payingTenantId,
        ?string $paymentMonth,
        User $actor,
        bool $skipSignatureCheck = false
    ): AnnualPerformanceBonus {
        $this->ensureMode($bonus);
        if ($bonus->status !== 'observation') {
            throw new InvalidArgumentException('O pagamento só pode ser efetuado para prémios em estado de observação aprovado.');
        }

        $bonus->loadMissing(['employee', 'signatureRequest']);
        if (! $bonus->employee || $bonus->employee->status !== 'active') {
            throw new InvalidArgumentException('O colaborador não se encontra ativo na data de pagamento.');
        }

        if (! $skipSignatureCheck) {
            $sig = $bonus->signatureRequest;
            if (! $sig || $sig->status !== SignatureRequest::STATUS_SIGNED) {
                throw new InvalidArgumentException('É obrigatória a assinatura de confirmação do colaborador antes do pagamento.');
            }
        }

        $effectiveTenantId = $payingTenantId ?: $bonus->tenant_id;
        $effectiveMonth = $paymentMonth ?: ($bonus->payment_reference_month ?: sprintf('%04d-12', $bonus->reference_year + 1));

        return DB::transaction(function () use ($bonus, $paymentMethod, $effectiveTenantId, $effectiveMonth, $actor): AnnualPerformanceBonus {
            $employeeBonus = EmployeeBonus::query()->create([
                'tenant_id' => $effectiveTenantId,
                'employee_id' => $bonus->employee_id,
                'bonus_type' => 'caminha_juntos',
                'name' => sprintf('Prémio Caminhamos Juntos %d', $bonus->reference_year),
                'amount_type' => 'fixed',
                'amount' => round((float) $bonus->calculated_amount, 2),
                'reference_month' => $effectiveMonth,
                'effective_date' => now()->toDateString(),
                'is_recurring' => false,
                'is_taxable' => true,
                'status' => 'active',
                'notes' => sprintf(
                    'Prémio Caminhamos Juntos %d (%s) — Antiguidade: %d anos, Base: %.2f, Fator Cargo: %.2f, A1×A2×B: %.4f.',
                    $bonus->reference_year,
                    $paymentMethod,
                    (int) $bonus->seniority_years,
                    (float) $bonus->seniority_base_amount,
                    (float) $bonus->position_factor,
                    (float) $bonus->annual_performance_factor
                ),
                'approved_by' => $actor->id,
                'approved_at' => now(),
            ]);

            $bonus->update([
                'employee_bonus_id' => $employeeBonus->id,
                'paying_tenant_id' => $effectiveTenantId,
                'payment_method' => $paymentMethod,
                'payment_reference_month' => $effectiveMonth,
                'status' => 'paid',
                'paid_at' => now(),
            ]);

            return $bonus->fresh(['employee', 'employeeBonus', 'signatureRequest']);
        });
    }

    /**
     * Evaluate or apply early termination rules for prior-year Caminhamos Juntos bonus.
     *
     * @return array<string, mixed>|null
     */
    public function handleEmployeeTermination(
        Employee $employee,
        string $terminationType,
        Carbon $terminationDate,
        bool $apply = false,
        ?User $actor = null
    ): ?array {
        $priorYear = $terminationDate->year - 1;

        $bonus = AnnualPerformanceBonus::query()
            ->where('tenant_id', $employee->tenant_id)
            ->where('employee_id', $employee->id)
            ->where('calculation_mode', self::MODE)
            ->where('reference_year', $priorYear)
            ->whereIn('status', ['pre_evaluated', 'director_reviewed', 'observation'])
            ->first();

        if (! $bonus) {
            return null;
        }

        $regulation = $bonus->regulation_id
            ? LoyaltyBonusRegulation::query()->find($bonus->regulation_id)
            : LoyaltyBonusRegulation::defaultForTenant($employee->tenant_id, $priorYear);

        $cutoffMmDd = $regulation?->mutual_agreement_cutoff_mmdd ?: '05-01';
        $paymentMmDd = $regulation?->payment_mmdd ?: '12-24';
        $payoutRate = (float) ($regulation?->mutual_agreement_payout_rate ?? 0.50);

        $cutoffDate = Carbon::createFromFormat('Y-m-d', sprintf('%04d-%s', $terminationDate->year, $cutoffMmDd))->startOfDay();
        $paymentDate = Carbon::createFromFormat('Y-m-d', sprintf('%04d-%s', $terminationDate->year, $paymentMmDd))->startOfDay();

        if ($terminationDate->greaterThanOrEqualTo($paymentDate)) {
            return null;
        }

        $isMutualAgreement = $terminationType === 'mutual_agreement';
        $isAfterCutoff = $terminationDate->greaterThanOrEqualTo($cutoffDate);

        if ($isMutualAgreement && $isAfterCutoff) {
            $payoutAmount = round((float) $bonus->calculated_amount * $payoutRate, 2);
            $entitlement = 'partial_50';
            $reason = sprintf(
                'Acordo mútuo após %s: direito a %.0f%% do prémio de %d.',
                $cutoffDate->format('d/m/Y'),
                $payoutRate * 100,
                $priorYear
            );
        } else {
            $payoutAmount = 0.0;
            $entitlement = 'forfeited';
            $reason = $isMutualAgreement
                ? sprintf('Acordo mútuo antes de %s: sem direito ao prémio de %d.', $cutoffDate->format('d/m/Y'), $priorYear)
                : sprintf('Saída por %s antes de %s: sem direito ao prémio de %d.', $terminationType, $paymentDate->format('d/m/Y'), $priorYear);
        }

        if ($apply) {
            if ($entitlement === 'partial_50') {
                $employeeBonus = EmployeeBonus::query()->create([
                    'tenant_id' => $bonus->paying_tenant_id ?: $bonus->tenant_id,
                    'employee_id' => $bonus->employee_id,
                    'bonus_type' => 'caminha_juntos',
                    'name' => sprintf('Prémio Caminhamos Juntos %d (50%% Acordo Mútuo)', $priorYear),
                    'amount_type' => 'fixed',
                    'amount' => $payoutAmount,
                    'reference_month' => $terminationDate->format('Y-m'),
                    'effective_date' => $terminationDate->toDateString(),
                    'is_recurring' => false,
                    'is_taxable' => true,
                    'status' => 'active',
                    'notes' => $reason,
                    'approved_by' => $actor?->id,
                    'approved_at' => now(),
                ]);

                $bonus->update([
                    'employee_bonus_id' => $employeeBonus->id,
                    'payout_percentage' => round($payoutRate * 100, 2),
                    'calculated_amount' => $payoutAmount,
                    'status' => 'paid_partial_50',
                    'paid_at' => now(),
                    'notes' => trim(($bonus->notes ? $bonus->notes."\n" : '').$reason),
                ]);
            } else {
                $bonus->update([
                    'payout_percentage' => 0.00,
                    'status' => 'forfeited',
                    'revoked_by' => $actor?->id,
                    'revoked_at' => now(),
                    'revocation_reason' => $reason,
                ]);
            }
        }

        return [
            'annual_bonus_id' => $bonus->id,
            'reference_year' => $priorYear,
            'original_amount' => (float) $bonus->calculated_amount,
            'entitlement' => $entitlement,
            'payout_rate' => $entitlement === 'partial_50' ? $payoutRate : 0.0,
            'payout_amount' => $payoutAmount,
            'reason' => $reason,
        ];
    }

    private function ensureMode(AnnualPerformanceBonus $bonus): void
    {
        if ($bonus->calculation_mode !== self::MODE) {
            throw new InvalidArgumentException('Este registo não pertence ao programa Prémio Caminhamos Juntos.');
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function serializeBonus(AnnualPerformanceBonus $bonus): array
    {
        return [
            'id' => $bonus->id,
            'calculation_mode' => $bonus->calculation_mode,
            'status' => $bonus->status,
            'status_label' => $bonus->status_label,
            'seniority_years' => $bonus->seniority_years,
            'seniority_base_amount' => $bonus->seniority_base_amount !== null ? (float) $bonus->seniority_base_amount : null,
            'position_factor' => $bonus->position_factor !== null ? (float) $bonus->position_factor : null,
            'a1_score' => $bonus->a1_score !== null ? (float) $bonus->a1_score : null,
            'a2_score' => $bonus->a2_score !== null ? (float) $bonus->a2_score : null,
            'company_efficiency_factor' => $bonus->company_efficiency_factor !== null ? (float) $bonus->company_efficiency_factor : null,
            'employee_annual_factor' => $bonus->employee_annual_factor !== null ? (float) $bonus->employee_annual_factor : null,
            'b_score' => $bonus->b_score !== null ? (float) $bonus->b_score : null,
            'annual_performance_factor' => $bonus->annual_performance_factor !== null ? (float) $bonus->annual_performance_factor : null,
            'monthly_bonus_amount' => $bonus->monthly_bonus_amount !== null ? (float) $bonus->monthly_bonus_amount : null,
            'calculated_amount' => (float) $bonus->calculated_amount,
            'payout_percentage' => (float) ($bonus->payout_percentage ?? 100),
            'payment_method' => $bonus->payment_method,
            'payment_reference_month' => $bonus->payment_reference_month,
            'scheduled_payment_date' => $bonus->scheduled_payment_date?->toDateString(),
            'pre_evaluated_at' => $bonus->pre_evaluated_at?->toIso8601String(),
            'director_reviewed_at' => $bonus->director_reviewed_at?->toIso8601String(),
            'published_at' => $bonus->published_at?->toIso8601String(),
            'revoked_at' => $bonus->revoked_at?->toIso8601String(),
            'revocation_reason' => $bonus->revocation_reason,
            'paid_at' => $bonus->paid_at?->toIso8601String(),
            'signature_request' => $bonus->relationLoaded('signatureRequest') && $bonus->signatureRequest ? [
                'id' => $bonus->signatureRequest->id,
                'uuid' => $bonus->signatureRequest->uuid,
                'status' => $bonus->signatureRequest->status,
                'signed_at' => $bonus->signatureRequest->signed_at?->toIso8601String(),
            ] : null,
        ];
    }
}
