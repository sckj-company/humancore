<?php

namespace Tests\Feature;

use App\Models\AttendanceRecord;
use App\Models\Employee;
use App\Models\EmployeeSchedule;
use App\Models\LeaveRequest;
use App\Models\LeaveType;
use App\Models\Shift;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Tenant\TenantManager;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\SettingSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class AttendancePresenceActionsAndSummaryTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    private User $admin;

    private Employee $emp1;

    private Employee $emp2;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(PermissionSeeder::class);
        $this->seed(SettingSeeder::class);

        $this->tenant = Tenant::factory()->create();
        app(TenantManager::class)->set($this->tenant);

        $this->emp1 = Employee::factory()->create([
            'tenant_id' => $this->tenant->id,
            'first_name' => 'Ana',
            'last_name' => 'Silva',
            'status' => 'active',
        ]);

        $this->emp2 = Employee::factory()->create([
            'tenant_id' => $this->tenant->id,
            'first_name' => 'Bruno',
            'last_name' => 'Costa',
            'status' => 'active',
        ]);

        $this->admin = User::factory()->create([
            'tenant_id' => $this->tenant->id,
            'password' => Hash::make('password'),
            'email_verified_at' => now(),
            'is_active' => true,
        ]);
        $this->admin->assignRole('admin');
        $this->actingAs($this->admin, 'sanctum');
    }

    public function test_attendance_dynamic_summary_and_single_and_bulk_delete(): void
    {
        $r1 = AttendanceRecord::create([
            'tenant_id' => $this->tenant->id,
            'employee_id' => $this->emp1->id,
            'date' => '2026-08-01',
            'status' => 'late',
            'late_minutes' => 25,
            'deduct_from_salary' => true,
        ]);
        $r2 = AttendanceRecord::create([
            'tenant_id' => $this->tenant->id,
            'employee_id' => $this->emp2->id,
            'date' => '2026-08-02',
            'status' => 'late',
            'late_minutes' => 15,
            'deduct_from_salary' => false,
        ]);
        $r3 = AttendanceRecord::create([
            'tenant_id' => $this->tenant->id,
            'employee_id' => $this->emp2->id,
            'date' => '2026-08-03',
            'status' => 'absent',
            'late_minutes' => 0,
            'deduct_from_salary' => true,
        ]);

        // Unfiltered lates summary
        $this->getJson('/api/v1/attendance?status=late')
            ->assertOk()
            ->assertJsonPath('data.summary.total_records', 2)
            ->assertJsonPath('data.summary.unique_employees', 2)
            ->assertJsonPath('data.summary.total_late_minutes', 40)
            ->assertJsonPath('data.summary.deduct_count', 1)
            ->assertJsonPath('data.summary.no_deduct_count', 1);

        // Filtered by deduct_from_salary=1
        $this->getJson('/api/v1/attendance?status=late&deduct_from_salary=1')
            ->assertOk()
            ->assertJsonPath('data.summary.total_records', 1)
            ->assertJsonPath('data.summary.total_late_minutes', 25)
            ->assertJsonPath('data.summary.deduct_count', 1)
            ->assertJsonPath('data.summary.no_deduct_count', 0);

        // Single delete
        $this->deleteJson("/api/v1/attendance/{$r1->id}")
            ->assertOk();
        $this->assertDatabaseMissing('attendance_records', ['id' => $r1->id]);

        // Bulk delete
        $this->postJson('/api/v1/attendance/bulk-delete', ['ids' => [$r2->id, $r3->id]])
            ->assertOk()
            ->assertJsonPath('data.deleted_count', 2);
        $this->assertSame(0, AttendanceRecord::count());
    }

    public function test_leave_dynamic_summary_and_single_and_bulk_delete(): void
    {
        $type = LeaveType::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Folga',
            'code' => 'day_off',
            'category' => 'personal',
            'days_per_year' => 0,
            'is_paid' => false,
            'requires_approval' => true,
            'is_active' => true,
        ]);

        $l1 = LeaveRequest::create([
            'tenant_id' => $this->tenant->id,
            'employee_id' => $this->emp1->id,
            'leave_type_id' => $type->id,
            'occurrence_type' => 'day_off',
            'start_date' => '2026-08-05',
            'end_date' => '2026-08-05',
            'total_days' => 0.5,
            'deduct_from_salary' => true,
            'status' => 'approved',
        ]);
        $l2 = LeaveRequest::create([
            'tenant_id' => $this->tenant->id,
            'employee_id' => $this->emp2->id,
            'leave_type_id' => $type->id,
            'occurrence_type' => 'day_off',
            'start_date' => '2026-08-06',
            'end_date' => '2026-08-07',
            'total_days' => 2,
            'deduct_from_salary' => false,
            'status' => 'pending',
        ]);

        $this->getJson('/api/v1/leave?occurrence_type=day_off')
            ->assertOk()
            ->assertJsonPath('data.summary.total_records', 2)
            ->assertJsonPath('data.summary.total_days', 2.5)
            ->assertJsonPath('data.summary.approved_count', 1)
            ->assertJsonPath('data.summary.pending_count', 1)
            ->assertJsonPath('data.summary.deduct_count', 1)
            ->assertJsonPath('data.summary.no_deduct_count', 1);

        // Filter by deduct_from_salary=1
        $this->getJson('/api/v1/leave?occurrence_type=day_off&deduct_from_salary=1')
            ->assertOk()
            ->assertJsonPath('data.summary.total_records', 1)
            ->assertJsonPath('data.summary.total_days', 0.5);

        // Single delete
        $this->deleteJson("/api/v1/leave/{$l1->id}")->assertOk();
        $this->assertDatabaseMissing('leave_requests', ['id' => $l1->id]);

        // Bulk delete
        $this->postJson('/api/v1/leave/bulk-delete', ['ids' => [$l2->id]])
            ->assertOk()
            ->assertJsonPath('data.deleted_count', 1);
        $this->assertSame(0, LeaveRequest::count());
    }

    public function test_employee_schedules_dynamic_summary_and_bulk_delete(): void
    {
        $shift = Shift::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Manhã',
            'start_time' => '08:00',
            'end_time' => '17:00',
        ]);

        $s1 = EmployeeSchedule::create([
            'tenant_id' => $this->tenant->id,
            'employee_id' => $this->emp1->id,
            'shift_id' => $shift->id,
            'effective_from' => '2026-01-01',
            'is_active' => true,
        ]);
        $s2 = EmployeeSchedule::create([
            'tenant_id' => $this->tenant->id,
            'employee_id' => $this->emp2->id,
            'shift_id' => $shift->id,
            'effective_from' => '2026-01-01',
            'is_active' => false,
        ]);

        $this->getJson('/api/v1/employee-schedules')
            ->assertOk()
            ->assertJsonPath('data.summary.total_records', 2)
            ->assertJsonPath('data.summary.unique_employees', 2)
            ->assertJsonPath('data.summary.active_count', 1)
            ->assertJsonPath('data.summary.inactive_count', 1);

        $this->postJson('/api/v1/employee-schedules/bulk-delete', ['ids' => [$s1->id, $s2->id]])
            ->assertOk()
            ->assertJsonPath('data.deleted_count', 2);

        $this->assertSame(0, EmployeeSchedule::count());
    }
}
