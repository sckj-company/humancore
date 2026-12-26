<?php

namespace Tests\Feature;

use App\Models\Department;
use App\Models\Employee;
use App\Models\EmployeeContract;
use App\Models\LeaveRequest;
use App\Models\LeaveType;
use App\Models\PayrollPeriod;
use App\Models\Position;
use App\Models\Setting;
use App\Models\Tenant;
use App\Models\User;
use App\Models\WorkdaySwapRequest;
use App\Services\Payroll\PayrollEngineService;
use App\Services\Tenant\TenantManager;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\SettingSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class LeavePoliciesAndWorkdaySwapTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(PermissionSeeder::class);
        $this->seed(SettingSeeder::class);
    }

    private function makeUser(Tenant $tenant, string $role = 'admin'): User
    {
        $user = User::query()->create([
            'tenant_id' => $tenant->id,
            'name' => 'Test User',
            'email' => uniqid('user_', true).'@example.com',
            'password' => Hash::make('password'),
            'is_active' => true,
        ]);
        $user->assignRole($role);

        return $user;
    }

    public function test_vacation_balance_defaults_to_22_days_and_blocks_day_off_when_company_rule_enabled(): void
    {
        $tenant = Tenant::factory()->create();
        app(TenantManager::class)->set($tenant);
        $user = $this->makeUser($tenant, 'admin');
        $employee = Employee::factory()->create([
            'tenant_id' => $tenant->id,
            'approval_status' => 'approved',
        ]);

        $vacType = LeaveType::query()->create([
            'tenant_id' => $tenant->id,
            'name' => 'Férias Anuais',
            'code' => 'vacation',
            'category' => 'vacation',
            'days_per_year' => 22,
            'is_paid' => true,
            'is_active' => true,
        ]);
        $dayOffType = LeaveType::query()->create([
            'tenant_id' => $tenant->id,
            'name' => 'Folga',
            'code' => 'day_off',
            'category' => 'personal',
            'is_paid' => true,
            'is_active' => true,
        ]);

        // Employee took 10 days of vacation in 2026
        LeaveRequest::query()->create([
            'tenant_id' => $tenant->id,
            'employee_id' => $employee->id,
            'leave_type_id' => $vacType->id,
            'occurrence_type' => 'vacation',
            'start_date' => '2026-02-01',
            'end_date' => '2026-02-10',
            'total_days' => 10,
            'status' => 'approved',
        ]);

        // Enable company rule requiring 22 vacation days exhausted before day off
        Setting::updateOrCreate(
            ['tenant_id' => $tenant->id, 'group' => 'leave', 'key' => 'require_vacation_exhausted_before_day_off'],
            ['value' => true]
        );

        $balanceRes = $this->actingAs($user)
            ->getJson("/api/v1/leave/balance?employee_id={$employee->id}&year=2026")
            ->assertOk();

        $balanceRes->assertJsonPath('data.annual_entitlement', 22);
        $balanceRes->assertJsonPath('data.days_used', 10);
        $balanceRes->assertJsonPath('data.days_remaining', 12);
        $balanceRes->assertJsonPath('data.require_vacation_exhausted_before_day_off', true);
        $balanceRes->assertJsonPath('data.can_request_day_off', false);

        // Requesting a day off must be blocked with 422
        $this->actingAs($user)
            ->postJson('/api/v1/leave', [
                'employee_id' => $employee->id,
                'leave_type_id' => $dayOffType->id,
                'occurrence_type' => 'day_off',
                'start_date' => '2026-03-10',
                'end_date' => '2026-03-10',
            ])
            ->assertStatus(422);

        // Exhaust remaining 12 vacation days
        LeaveRequest::query()->create([
            'tenant_id' => $tenant->id,
            'employee_id' => $employee->id,
            'leave_type_id' => $vacType->id,
            'occurrence_type' => 'vacation',
            'start_date' => '2026-03-01',
            'end_date' => '2026-03-12',
            'total_days' => 12,
            'status' => 'approved',
        ]);

        // Now day off is allowed!
        $this->actingAs($user)
            ->postJson('/api/v1/leave', [
                'employee_id' => $employee->id,
                'leave_type_id' => $dayOffType->id,
                'occurrence_type' => 'day_off',
                'start_date' => '2026-04-10',
                'end_date' => '2026-04-10',
            ])
            ->assertStatus(201);
    }

    public function test_workday_swap_requires_setting_protects_absence_and_updates_payroll_scheduled_dates(): void
    {
        $tenant = Tenant::factory()->create();
        app(TenantManager::class)->set($tenant);
        $user = $this->makeUser($tenant, 'admin');
        $employee = Employee::factory()->create([
            'tenant_id' => $tenant->id,
            'approval_status' => 'approved',
        ]);

        // Thursday 2026-04-09 -> Saturday 2026-04-11
        $thursday = '2026-04-09';
        $saturday = '2026-04-11';

        // Disabled by default -> 422
        $this->actingAs($user)
            ->postJson('/api/v1/workday-swaps', [
                'employee_id' => $employee->id,
                'original_work_date' => $thursday,
                'compensation_date' => $saturday,
                'reason' => 'Compromisso pessoal na quinta, compenso no sábado.',
            ])
            ->assertStatus(422);

        // Enable workday swap for this company
        Setting::updateOrCreate(
            ['tenant_id' => $tenant->id, 'group' => 'leave', 'key' => 'allow_workday_swap'],
            ['value' => true]
        );

        $createRes = $this->actingAs($user)
            ->postJson('/api/v1/workday-swaps', [
                'employee_id' => $employee->id,
                'original_work_date' => $thursday,
                'compensation_date' => $saturday,
                'reason' => 'Compromisso pessoal na quinta, compenso no sábado.',
            ])
            ->assertStatus(201);

        $swapId = (int) $createRes->json('data.id');

        // Approve the swap
        $this->actingAs($user)
            ->postJson("/api/v1/workday-swaps/{$swapId}/approve")
            ->assertOk()
            ->assertJsonPath('data.status', 'approved');

        // Upload signed document
        $file = UploadedFile::fake()->create('acordo-assinado.pdf', 50, 'application/pdf');
        $this->actingAs($user)
            ->post("/api/v1/workday-swaps/{$swapId}/signed-document", ['file' => $file])
            ->assertOk()
            ->assertJsonPath('data.has_signed_document', true);

        // Trying to manually mark absent on Thursday must be rejected!
        $this->actingAs($user)
            ->postJson('/api/v1/attendance/manual', [
                'employee_id' => $employee->id,
                'date' => $thursday,
                'status' => 'absent',
                'deduct_from_salary' => true,
            ])
            ->assertStatus(422);

        // PayrollEngineService scheduledWorkDates should remove Thursday and include Saturday
        $period = PayrollPeriod::query()->create([
            'tenant_id' => $tenant->id,
            'name' => 'Abril 2026',
            'period_start' => '2026-04-01',
            'period_end' => '2026-04-30',
            'status' => 'draft',
        ]);

        $scheduledDates = app(PayrollEngineService::class)->scheduledWorkDates($employee, $period);
        $this->assertNotContains($thursday, $scheduledDates);
        $this->assertContains($saturday, $scheduledDates);
    }

    public function test_caminhamos_juntos_overview_shows_all_employees_latest_contract_and_inline_entry_date_edit(): void
    {
        $tenant = Tenant::factory()->create();
        app(TenantManager::class)->set($tenant);
        $user = $this->makeUser($tenant, 'admin');

        $dept = Department::query()->create(['tenant_id' => $tenant->id, 'name' => 'Operações']);
        $pos = Position::query()->create([
            'tenant_id' => $tenant->id,
            'title' => 'Chefe de Departamento',
            'level' => 2,
            'is_management' => true,
            'bonus_category' => 'department_head',
        ]);

        $employee = Employee::factory()->create([
            'tenant_id' => $tenant->id,
            'status' => 'active',
            'hired_at' => '2024-01-10',
            'caminhamos_juntos_enrolled' => false,
        ]);

        EmployeeContract::query()->create([
            'tenant_id' => $tenant->id,
            'employee_id' => $employee->id,
            'department_id' => $dept->id,
            'position_id' => $pos->id,
            'contract_type' => 'permanent',
            'base_salary' => 350000,
            'start_date' => '2023-05-15',
            'is_active' => true,
        ]);

        // Overview must already list non-enrolled employees with latest contract data
        $overview = $this->actingAs($user)
            ->getJson('/api/v1/performance/caminhamos-juntos/overview?year=2026')
            ->assertOk();

        $row = collect($overview->json('data.employees'))->firstWhere('employee_id', $employee->id);
        $this->assertNotNull($row);
        $this->assertFalse($row['is_enrolled']);
        $this->assertSame('2023-05-15', $row['entry_date']);
        $this->assertSame('Chefe de Departamento', $row['position']);

        // Enroll syncs latest contract data
        $this->actingAs($user)
            ->postJson('/api/v1/performance/caminhamos-juntos/enroll', [
                'employee_ids' => [$employee->id],
            ])
            ->assertOk();

        $employee->refresh();
        $this->assertTrue((bool) $employee->caminhamos_juntos_enrolled);
        $this->assertSame($pos->id, $employee->position_id);
        $this->assertSame('2023-05-15', $employee->hired_at?->toDateString());

        // Inline entry date edit
        $this->actingAs($user)
            ->patchJson("/api/v1/performance/caminhamos-juntos/employees/{$employee->id}/entry-date", [
                'entry_date' => '2022-08-01',
            ])
            ->assertOk()
            ->assertJsonPath('data.entry_date', '2022-08-01');

        // Report PDF for selected employees
        $this->actingAs($user)
            ->post('/api/v1/performance/caminhamos-juntos/report.pdf', [
                'year' => 2026,
                'ids' => [$employee->id],
            ])
            ->assertOk();

        // Bulk remove
        $this->actingAs($user)
            ->postJson('/api/v1/performance/caminhamos-juntos/bulk-remove', [
                'employee_ids' => [$employee->id],
                'year' => 2026,
            ])
            ->assertOk()
            ->assertJsonPath('data.removed_count', 1);

        $employee->refresh();
        $this->assertFalse((bool) $employee->caminhamos_juntos_enrolled);
    }

    public function test_monthly_evaluation_enforces_granular_supervisor_manager_hr_permissions_and_blocks_self_eval(): void
    {
        $tenant = Tenant::factory()->create();
        app(TenantManager::class)->set($tenant);

        $targetEmp = Employee::factory()->create(['tenant_id' => $tenant->id, 'status' => 'active']);
        $chefeEmp = Employee::factory()->create(['tenant_id' => $tenant->id, 'status' => 'active']);

        $chefe = User::query()->create([
            'tenant_id' => $tenant->id,
            'employee_id' => $chefeEmp->id,
            'name' => 'Chefe Equipa',
            'email' => uniqid('chefe_', true).'@example.com',
            'password' => Hash::make('password'),
            'is_active' => true,
        ]);
        $chefe->givePermissionTo(['view_any_performance', 'evaluate_performance_supervisor']);

        $gerente = User::query()->create([
            'tenant_id' => $tenant->id,
            'name' => 'Gerente Geral',
            'email' => uniqid('gerente_', true).'@example.com',
            'password' => Hash::make('password'),
            'is_active' => true,
        ]);
        $gerente->givePermissionTo(['view_any_performance', 'evaluate_performance_manager']);

        $rh = $this->makeUser($tenant, 'hr-manager');

        $eval = \App\Models\PerformanceEvaluation::query()->create([
            'tenant_id' => $tenant->id,
            'target_type' => 'employee',
            'employee_id' => $targetEmp->id,
            'evaluator_id' => $rh->id,
            'period' => '2026-04',
            'reference_month' => '2026-04',
            'reference_year' => 2026,
            'cycle' => 'monthly',
            'attendance_score' => 100,
            'status' => 'draft',
        ]);

        // Chefe can score supervisor_scores, blocked from manager_scores & RH attendance
        $this->actingAs($chefe)
            ->putJson("/api/v1/performance/{$eval->id}", [
                'supervisor_scores' => ['results' => 90, 'quality' => 85, 'attitude' => 95],
            ])
            ->assertOk();

        $this->actingAs($chefe)
            ->putJson("/api/v1/performance/{$eval->id}", [
                'manager_scores' => ['results' => 80, 'quality' => 80, 'attitude' => 80],
            ])
            ->assertStatus(403);

        $this->actingAs($chefe)
            ->putJson("/api/v1/performance/{$eval->id}", [
                'attendance_score' => 50,
            ])
            ->assertStatus(403);

        // Gerente can score manager_scores, blocked from supervisor_scores
        $this->actingAs($gerente)
            ->putJson("/api/v1/performance/{$eval->id}", [
                'manager_scores' => ['results' => 88, 'quality' => 92, 'attitude' => 90],
            ])
            ->assertOk();

        $this->actingAs($gerente)
            ->putJson("/api/v1/performance/{$eval->id}", [
                'supervisor_scores' => ['results' => 10, 'quality' => 10, 'attitude' => 10],
            ])
            ->assertStatus(403);

        // RH can update attendance_score & veto, blocked from supervisor/manager scores
        $this->actingAs($rh)
            ->putJson("/api/v1/performance/{$eval->id}", [
                'attendance_score' => 95,
                'has_disciplinary_veto' => false,
            ])
            ->assertOk();

        $this->actingAs($rh)
            ->putJson("/api/v1/performance/{$eval->id}", [
                'manager_scores' => ['results' => 100, 'quality' => 100, 'attitude' => 100],
            ])
            ->assertStatus(403);

        // Self-evaluation blocked for Chefe
        $selfEval = \App\Models\PerformanceEvaluation::query()->create([
            'tenant_id' => $tenant->id,
            'target_type' => 'employee',
            'employee_id' => $chefeEmp->id,
            'evaluator_id' => $rh->id,
            'period' => '2026-04',
            'reference_month' => '2026-04',
            'reference_year' => 2026,
            'cycle' => 'monthly',
            'attendance_score' => 100,
            'status' => 'draft',
        ]);

        $this->actingAs($chefe)
            ->putJson("/api/v1/performance/{$selfEval->id}", [
                'supervisor_scores' => ['results' => 100, 'quality' => 100, 'attitude' => 100],
            ])
            ->assertStatus(403);
    }

    public function test_company_bonus_regulation_inherits_latest_pattern_with_system_fallback_and_bulk_monthly_edit_submit(): void
    {
        $tenantA = Tenant::factory()->create();
        $tenantB = Tenant::factory()->create();
        app(TenantManager::class)->set($tenantA);
        $adminA = $this->makeUser($tenantA, 'admin');

        // Configure custom pattern for tenantA in 2026
        $reg2026 = \App\Models\LoyaltyBonusRegulation::defaultForTenant($tenantA->id, 2026);
        $customTiers = \App\Models\LoyaltyBonusRegulation::DEFAULT_SENIORITY_TIERS;
        $customTiers['1'] = 40000;
        $reg2026->update([
            'seniority_tiers' => $customTiers,
            'payment_mmdd' => '12-20',
        ]);

        // 2027 for tenantA must inherit tenantA's most recent pattern
        $reg2027A = \App\Models\LoyaltyBonusRegulation::defaultForTenant($tenantA->id, 2027);
        $this->assertSame(40000, (int) $reg2027A->seniority_tiers['1']);
        $this->assertSame('12-20', $reg2027A->payment_mmdd);

        // tenantB with no custom pattern falls back to system defaults
        $reg2027B = \App\Models\LoyaltyBonusRegulation::defaultForTenant($tenantB->id, 2027);
        $this->assertSame(25000, (int) $reg2027B->seniority_tiers['1']);
        $this->assertSame('12-24', $reg2027B->payment_mmdd);

        // Bulk edit and bulk submit monthly evaluations
        $emp1 = Employee::factory()->create(['tenant_id' => $tenantA->id, 'status' => 'active']);
        $emp2 = Employee::factory()->create(['tenant_id' => $tenantA->id, 'status' => 'active']);
        $e1 = \App\Models\PerformanceEvaluation::query()->create([
            'tenant_id' => $tenantA->id,
            'target_type' => 'employee',
            'employee_id' => $emp1->id,
            'evaluator_id' => $adminA->id,
            'period' => '2026-05',
            'reference_month' => '2026-05',
            'reference_year' => 2026,
            'cycle' => 'monthly',
            'attendance_score' => 100,
            'status' => 'draft',
        ]);
        $e2 = \App\Models\PerformanceEvaluation::query()->create([
            'tenant_id' => $tenantA->id,
            'target_type' => 'employee',
            'employee_id' => $emp2->id,
            'evaluator_id' => $adminA->id,
            'period' => '2026-05',
            'reference_month' => '2026-05',
            'reference_year' => 2026,
            'cycle' => 'monthly',
            'attendance_score' => 90,
            'status' => 'draft',
        ]);

        $this->actingAs($adminA)
            ->postJson('/api/v1/performance/bulk-update', [
                'ids' => [$e1->id, $e2->id],
                'supervisor_scores' => ['results' => 80, 'quality' => 90, 'attitude' => 100],
                'manager_scores' => ['results' => 80, 'quality' => 90, 'attitude' => 100],
            ])
            ->assertOk()
            ->assertJsonPath('data.updated_count', 2);

        $this->actingAs($adminA)
            ->postJson('/api/v1/performance/bulk-submit', [
                'ids' => [$e1->id, $e2->id],
            ])
            ->assertOk()
            ->assertJsonPath('data.updated_count', 2);

        $this->assertSame('submitted', $e1->fresh()->status);
        $this->assertSame('submitted', $e2->fresh()->status);
        $this->assertSame(97.0, (float) $e1->fresh()->score);
    }
}
