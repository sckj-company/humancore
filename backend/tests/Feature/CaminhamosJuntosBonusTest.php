<?php

namespace Tests\Feature;

use App\Models\AnnualPerformanceBonus;
use App\Models\AttendanceRecord;
use App\Models\Deduction;
use App\Models\Employee;
use App\Models\EmployeeContract;
use App\Models\EmployeeEducation;
use App\Models\LeaveRequest;
use App\Models\LeaveType;
use App\Models\LoyaltyBonusRegulation;
use App\Models\PerformanceEvaluation;
use App\Models\Position;
use App\Models\SignatureRequest;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Contract\ContractTerminationService;
use App\Services\Performance\CaminhamosJuntosBonusService;
use App\Services\Performance\MonthlyAttendanceScoringService;
use App\Services\Tenant\TenantManager;
use Carbon\Carbon;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\SettingSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class CaminhamosJuntosBonusTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(PermissionSeeder::class);
        $this->seed(SettingSeeder::class);
    }

    public function test_seniority_starts_from_2023_and_under_one_year_is_ineligible(): void
    {
        $tenant = Tenant::factory()->create();
        app(TenantManager::class)->set($tenant);
        $regulation = LoyaltyBonusRegulation::defaultForTenant($tenant->id, 2026);
        $service = app(CaminhamosJuntosBonusService::class);

        $hired2020 = Employee::factory()->create(['tenant_id' => $tenant->id, 'hired_at' => '2020-03-10']);
        $hired2026Mid = Employee::factory()->create(['tenant_id' => $tenant->id, 'hired_at' => '2026-06-01']);

        $this->assertSame(4, $service->calculateSeniorityYears($hired2020, 2026, $regulation));
        $this->assertSame(0, $service->calculateSeniorityYears($hired2026Mid, 2026, $regulation));
        $this->assertSame(0.0, $service->resolveSeniorityBase(0, $regulation));
        $this->assertSame(100000.0, $service->resolveSeniorityBase(4, $regulation));
    }

    public function test_exact_presentation_examples_calculation(): void
    {
        $tenant = Tenant::factory()->create();
        app(TenantManager::class)->set($tenant);
        $user = $this->makeUser($tenant, 'hr-manager');

        $managerPos = Position::query()->create([
            'tenant_id' => $tenant->id,
            'title' => 'Gerente',
            'level' => 1,
            'is_management' => true,
            'bonus_category' => 'manager',
        ]);
        $deptHeadPos = Position::query()->create([
            'tenant_id' => $tenant->id,
            'title' => 'Chefe de Departamento',
            'level' => 2,
            'is_management' => true,
            'bonus_category' => 'department_head',
        ]);

        // Example 1: 5 years seniority (reference_year 2027 from 2023-01-01 = 5 years), Gerente (1.0), A1=1, A2=1, B=1 -> 125.000/mês, 1.500.000/ano
        $emp1 = Employee::factory()->create([
            'tenant_id' => $tenant->id,
            'position_id' => $managerPos->id,
            'hired_at' => '2022-01-01',
            'status' => 'active',
        ]);
        // Example 2: 3 years seniority (hired 2025-01-01, ref_year 2027 = 3 years), Chefe de Depto (0.9), A1=1, A2=0.9, B=0.8 -> 48.600/mês, 583.200/ano
        $emp2 = Employee::factory()->create([
            'tenant_id' => $tenant->id,
            'position_id' => $deptHeadPos->id,
            'hired_at' => '2025-01-01',
            'status' => 'active',
        ]);

        $service = app(CaminhamosJuntosBonusService::class);
        $bonuses = $service->preEvaluate($tenant->id, 2027, $user, [$emp1->id, $emp2->id], [
            $emp1->id => ['a1_score' => 1.0, 'a2_score' => 1.0],
            $emp2->id => ['a1_score' => 1.0, 'a2_score' => 0.9],
        ]);

        $b1 = $service->directorReview($bonuses->firstWhere('employee_id', $emp1->id), 1.0, 1.0, $user);
        $b2 = $service->directorReview($bonuses->firstWhere('employee_id', $emp2->id), 0.8, 1.0, $user);

        $this->assertEquals(125000.00, (float) $b1->monthly_bonus_amount);
        $this->assertEquals(1500000.00, (float) $b1->calculated_amount);

        $this->assertEquals(48600.00, (float) $b2->monthly_bonus_amount);
        $this->assertEquals(583200.00, (float) $b2->calculated_amount);
    }

    public function test_monthly_attendance_scoring_rules_and_veto(): void
    {
        $tenant = Tenant::factory()->create();
        app(TenantManager::class)->set($tenant);
        $emp = Employee::factory()->create(['tenant_id' => $tenant->id, 'status' => 'active']);

        $leaveType = LeaveType::query()->create([
            'tenant_id' => $tenant->id,
            'name' => 'Dispensa Pessoal',
            'code' => 'PERSONAL',
            'category' => 'unpaid',
            'days_per_year' => 10,
            'is_paid' => false,
            'is_active' => true,
        ]);
        $maternityType = LeaveType::query()->create([
            'tenant_id' => $tenant->id,
            'name' => 'Licença de Maternidade',
            'code' => 'MAT',
            'category' => 'maternity',
            'days_per_year' => 90,
            'is_paid' => true,
            'is_active' => true,
        ]);

        // 1st late <= 30m (grace -> 0), 2nd late (-20)
        AttendanceRecord::query()->create([
            'tenant_id' => $tenant->id,
            'employee_id' => $emp->id,
            'date' => '2026-03-02',
            'status' => 'late',
            'late_minutes' => 15,
        ]);
        AttendanceRecord::query()->create([
            'tenant_id' => $tenant->id,
            'employee_id' => $emp->id,
            'date' => '2026-03-05',
            'status' => 'late',
            'late_minutes' => 10,
        ]);
        // Anticipated leave (-20)
        LeaveRequest::query()->create([
            'tenant_id' => $tenant->id,
            'employee_id' => $emp->id,
            'leave_type_id' => $leaveType->id,
            'occurrence_type' => 'personal',
            'notice_type' => 'anticipated',
            'start_date' => '2026-03-10',
            'end_date' => '2026-03-10',
            'total_days' => 1,
            'status' => 'approved',
        ]);
        // Unanticipated leave (-25)
        LeaveRequest::query()->create([
            'tenant_id' => $tenant->id,
            'employee_id' => $emp->id,
            'leave_type_id' => $leaveType->id,
            'occurrence_type' => 'absence',
            'notice_type' => 'unanticipated',
            'start_date' => '2026-03-12',
            'end_date' => '2026-03-12',
            'total_days' => 1,
            'status' => 'approved',
        ]);
        // Protected maternity leave (0 penalty)
        LeaveRequest::query()->create([
            'tenant_id' => $tenant->id,
            'employee_id' => $emp->id,
            'leave_type_id' => $maternityType->id,
            'occurrence_type' => 'maternity',
            'notice_type' => 'anticipated',
            'start_date' => '2026-03-20',
            'end_date' => '2026-03-22',
            'total_days' => 3,
            'status' => 'approved',
        ]);

        $scoring = app(MonthlyAttendanceScoringService::class);
        $res = $scoring->calculateForEmployeeMonth($tenant->id, $emp->id, '2026-03');

        // 100 - 0 (grace) - 20 (2nd late) - 20 (anticipated) - 25 (unanticipated) - 0 (maternity) = 35
        $this->assertTrue($res['grace_used']);
        $this->assertFalse($res['has_disciplinary_veto']);
        $this->assertEquals(35.0, $res['attendance_score']);

        // Unexcused absence triggers veto (0 score)
        AttendanceRecord::query()->create([
            'tenant_id' => $tenant->id,
            'employee_id' => $emp->id,
            'date' => '2026-03-25',
            'status' => 'absent',
        ]);
        $vetoRes = $scoring->calculateForEmployeeMonth($tenant->id, $emp->id, '2026-03');
        $this->assertTrue($vetoRes['has_disciplinary_veto']);
        $this->assertEquals(0.0, $vetoRes['attendance_score']);
    }

    public function test_full_five_stage_lifecycle_and_revocation_via_api(): void
    {
        $tenant = Tenant::factory()->create();
        app(TenantManager::class)->set($tenant);
        $hr = $this->makeUser($tenant, 'hr-manager');

        $pos = Position::query()->create([
            'tenant_id' => $tenant->id,
            'title' => 'Encarregado',
            'level' => 3,
            'bonus_category' => 'team_lead',
        ]);

        $emp = Employee::factory()->create([
            'tenant_id' => $tenant->id,
            'position_id' => $pos->id,
            'hired_at' => '2023-01-01',
            'status' => 'active',
        ]);
        $emp2 = Employee::factory()->create([
            'tenant_id' => $tenant->id,
            'position_id' => $pos->id,
            'hired_at' => '2023-01-01',
            'status' => 'active',
        ]);

        foreach ([$emp, $emp2] as $e) {
            PerformanceEvaluation::query()->create([
                'tenant_id' => $tenant->id,
                'target_type' => 'employee',
                'employee_id' => $e->id,
                'evaluator_id' => $hr->id,
                'period' => '2026-01',
                'reference_year' => 2026,
                'reference_month' => '2026-01',
                'cycle' => 'monthly',
                'score' => 100,
                'max_score' => 100,
                'percentage' => 100,
                'supervisor_monthly_score' => 100,
                'manager_monthly_score' => 100,
                'status' => 'approved',
            ]);
        }

        // 1. Pre-evaluate
        $this->actingAs($hr, 'sanctum')
            ->postJson('/api/v1/performance/caminhamos-juntos/pre-evaluate', [
                'reference_year' => 2026,
                'employee_ids' => [$emp->id, $emp2->id],
            ])
            ->assertOk()
            ->assertJsonPath('data.count', 2);

        $bonus1 = AnnualPerformanceBonus::query()->where('employee_id', $emp->id)->firstOrFail();
        $bonus2 = AnnualPerformanceBonus::query()->where('employee_id', $emp2->id)->firstOrFail();

        // 2. Director review
        $this->actingAs($hr, 'sanctum')
            ->postJson("/api/v1/performance/caminhamos-juntos/{$bonus1->id}/director-review", [
                'company_efficiency_factor' => 1.0,
                'employee_annual_factor' => 1.0,
            ])
            ->assertOk()
            ->assertJsonPath('data.status', 'director_reviewed');

        $this->actingAs($hr, 'sanctum')
            ->postJson("/api/v1/performance/caminhamos-juntos/{$bonus2->id}/director-review", [
                'company_efficiency_factor' => 1.0,
                'employee_annual_factor' => 1.0,
            ])
            ->assertOk();

        // 3. Publish -> observation
        $this->actingAs($hr, 'sanctum')
            ->postJson("/api/v1/performance/caminhamos-juntos/{$bonus1->id}/publish")
            ->assertOk()
            ->assertJsonPath('data.status', 'observation');
        $this->actingAs($hr, 'sanctum')
            ->postJson("/api/v1/performance/caminhamos-juntos/{$bonus2->id}/publish")
            ->assertOk();

        // 4. Revoke bonus2 and verify payment is blocked
        $this->actingAs($hr, 'sanctum')
            ->postJson("/api/v1/performance/caminhamos-juntos/{$bonus2->id}/revoke", [
                'reason' => 'Infração grave no período de observação',
            ])
            ->assertOk()
            ->assertJsonPath('data.status', 'revoked');

        $this->actingAs($hr, 'sanctum')
            ->postJson("/api/v1/performance/caminhamos-juntos/{$bonus2->id}/pay", [
                'payment_method' => 'bank_transfer',
                'skip_signature_check' => true,
            ])
            ->assertStatus(422);

        // 5. Request signature & sign, then pay bonus1
        $sigRes = $this->actingAs($hr, 'sanctum')
            ->postJson("/api/v1/performance/caminhamos-juntos/{$bonus1->id}/request-signature")
            ->assertCreated();

        $sigId = $sigRes->json('data.signature_request_id');
        SignatureRequest::query()->whereKey($sigId)->update([
            'status' => SignatureRequest::STATUS_SIGNED,
            'signed_at' => now(),
        ]);

        $this->actingAs($hr, 'sanctum')
            ->postJson("/api/v1/performance/caminhamos-juntos/{$bonus1->id}/pay", [
                'payment_method' => 'bank_transfer',
            ])
            ->assertOk()
            ->assertJsonPath('data.status', 'paid');

        $this->assertDatabaseHas('employee_bonuses', [
            'employee_id' => $emp->id,
            'bonus_type' => 'caminha_juntos',
            'is_taxable' => true,
            'reference_month' => '2027-12',
        ]);
    }

    public function test_termination_rules_forfeited_vs_mutual_agreement_50_percent(): void
    {
        $tenant = Tenant::factory()->create();
        app(TenantManager::class)->set($tenant);
        $hr = $this->makeUser($tenant, 'hr-manager');
        $terminationService = app(ContractTerminationService::class);

        $makeEmployeeWithApprovedBonus = function (string $code) use ($tenant, $hr): array {
            $emp = Employee::factory()->create([
                'tenant_id' => $tenant->id,
                'employee_code' => $code,
                'hired_at' => '2023-01-01',
                'status' => 'active',
            ]);
            $contract = EmployeeContract::query()->create([
                'tenant_id' => $tenant->id,
                'employee_id' => $emp->id,
                'contract_type' => 'permanent',
                'base_salary' => 200000,
                'start_date' => '2023-01-01',
                'is_active' => true,
            ]);
            $bonus = AnnualPerformanceBonus::query()->create([
                'tenant_id' => $tenant->id,
                'employee_id' => $emp->id,
                'employee_contract_id' => $contract->id,
                'calculation_mode' => CaminhamosJuntosBonusService::MODE,
                'reference_year' => 2026,
                'seniority_years' => 4,
                'seniority_base_amount' => 100000,
                'position_factor' => 1.0,
                'calculated_amount' => 1200000,
                'status' => 'observation',
                'approved_by' => $hr->id,
                'approved_at' => now(),
            ]);

            return [$emp, $contract, $bonus];
        };

        // Case A: Employee resignation before Dec 24 -> forfeited (0%)
        [, $cResign, $bResign] = $makeEmployeeWithApprovedBonus('EMP-RES');
        $terminationService->executeTermination($cResign, [
            'termination_type' => 'employee_resignation',
            'termination_date' => '2027-06-15',
            'termination_reason' => 'Pedido próprio',
        ], $hr);
        $this->assertSame('forfeited', $bResign->fresh()->status);

        // Case B: Mutual agreement before May 1 (2027-04-30) -> forfeited (0%)
        [, $cEarly, $bEarly] = $makeEmployeeWithApprovedBonus('EMP-MA-APR');
        $terminationService->executeTermination($cEarly, [
            'termination_type' => 'mutual_agreement',
            'termination_date' => '2027-04-30',
            'termination_reason' => 'Acordo em abril',
        ], $hr);
        $this->assertSame('forfeited', $bEarly->fresh()->status);

        // Case C: Mutual agreement on/after May 1 (2027-05-01) -> 50% (600.000) in settlement + EmployeeBonus
        [$eLate, $cLate, $bLate] = $makeEmployeeWithApprovedBonus('EMP-MA-MAY');
        $preview = $terminationService->calculatePreview($cLate, [
            'termination_type' => 'mutual_agreement',
            'termination_date' => '2027-05-01',
        ]);
        $this->assertSame('partial_50', $preview['caminhamos_juntos_bonus']['entitlement']);
        $this->assertEquals(600000.00, $preview['caminhamos_juntos_bonus']['payout_amount']);

        $terminationService->executeTermination($cLate, [
            'termination_type' => 'mutual_agreement',
            'termination_date' => '2027-05-01',
            'termination_reason' => 'Acordo em maio',
        ], $hr);

        $this->assertSame('paid_partial_50', $bLate->fresh()->status);
        $this->assertEquals(600000.00, (float) $bLate->fresh()->calculated_amount);
        $this->assertDatabaseHas('employee_bonuses', [
            'employee_id' => $eLate->id,
            'bonus_type' => 'caminha_juntos',
            'amount' => 600000.00,
        ]);
    }

    public function test_multi_tenant_isolation_on_caminhamos_juntos(): void
    {
        $tenantA = Tenant::factory()->create();
        $tenantB = Tenant::factory()->create();

        app(TenantManager::class)->set($tenantA);
        $hrA = $this->makeUser($tenantA, 'hr-manager');
        $empA = Employee::factory()->create(['tenant_id' => $tenantA->id, 'hired_at' => '2023-01-01']);
        $bonusA = AnnualPerformanceBonus::query()->create([
            'tenant_id' => $tenantA->id,
            'employee_id' => $empA->id,
            'calculation_mode' => CaminhamosJuntosBonusService::MODE,
            'reference_year' => 2026,
            'calculated_amount' => 300000,
            'status' => 'pre_evaluated',
        ]);

        app(TenantManager::class)->set($tenantB);
        $hrB = $this->makeUser($tenantB, 'hr-manager');

        $this->actingAs($hrB, 'sanctum')
            ->postJson("/api/v1/performance/caminhamos-juntos/{$bonusA->id}/director-review", [
                'company_efficiency_factor' => 1.0,
                'employee_annual_factor' => 1.0,
            ])
            ->assertNotFound();
    }

    public function test_monthly_journey_endpoint_returns_occurrences_and_deduced_percentages(): void
    {
        $tenant = Tenant::factory()->create();
        app(TenantManager::class)->set($tenant);
        $hr = $this->makeUser($tenant, 'hr-manager');
        $emp = Employee::factory()->create(['tenant_id' => $tenant->id, 'status' => 'active']);

        AttendanceRecord::query()->create([
            'tenant_id' => $tenant->id,
            'employee_id' => $emp->id,
            'date' => '2026-04-03',
            'status' => 'late',
            'late_minutes' => 45,
        ]);
        EmployeeEducation::query()->create([
            'tenant_id' => $tenant->id,
            'employee_id' => $emp->id,
            'created_by' => $hr->id,
            'title' => 'Advertência Escrita',
            'reason' => 'Desrespeito a procedimento',
            'occurred_on' => '2026-04-10',
        ]);
        Deduction::query()->create([
            'tenant_id' => $tenant->id,
            'employee_id' => $emp->id,
            'name' => 'Multa por dano',
            'deduction_type' => 'fine',
            'amount_type' => 'fixed',
            'amount' => 5000,
            'reference_month' => '2026-04',
            'status' => 'active',
        ]);

        $res = $this->actingAs($hr, 'sanctum')
            ->getJson("/api/v1/performance/monthly-attendance-score?employee_id={$emp->id}&reference_month=2026-04")
            ->assertOk();

        $res->assertJsonPath('data.attendance_score', 80);
        $res->assertJsonPath('data.journey_summary.late_count', 1);
        $res->assertJsonPath('data.journey_summary.educations_count', 1);
        $res->assertJsonPath('data.journey_summary.fines_count', 1);
        $res->assertJsonPath('data.suggested_scores.quality', 90);
        $res->assertJsonPath('data.suggested_scores.attitude', 85);
        // 80*0.7 + 100*0.1 + 90*0.1 + 85*0.1 = 56 + 10 + 9 + 8.5 = 83.5%
        $res->assertJsonPath('data.suggested_scores.overall_percentage', 83.5);
        $res->assertJsonPath('data.suggested_scores.grade', 'B');
    }

    private function makeUser(Tenant $tenant, ?string $role): User
    {
        $user = User::query()->create([
            'tenant_id' => $tenant->id,
            'name' => 'Test User',
            'email' => uniqid('user_', true).'@example.com',
            'password' => Hash::make('password'),
            'is_active' => true,
        ]);

        if ($role !== null) {
            $user->assignRole($role);
        }

        return $user;
    }
}
