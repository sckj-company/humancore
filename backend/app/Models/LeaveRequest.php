<?php

namespace App\Models;

use App\Services\Payroll\PayrollSyncService;
use App\Traits\Auditable;
use App\Traits\HasTenant;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class LeaveRequest extends Model
{
    use Auditable;
    use HasFactory;
    use HasTenant;

    protected static function booted(): void
    {
        static::saved(function (self $leave): void {
            if ($leave->status === 'approved' && ($leave->wasRecentlyCreated || $leave->wasChanged('status'))) {
                app(PayrollSyncService::class)->syncOnLeaveApproved($leave);
            }
        });
    }

    protected $fillable = [
        'employee_id',
        'tenant_id',
        'leave_type_id',
        'occurrence_type',
        'notice_type',
        'is_justified',
        'deduct_from_salary',
        'start_date',
        'end_date',
        'total_days',
        'is_hourly',
        'start_time',
        'end_time',
        'total_hours',
        'reason',
        'status',
        'approved_by',
        'approved_at',
        'rejected_reason',
        'document_path',
        'justification_document_path',
        'signed_document_path',
    ];

    protected function casts(): array
    {
        return [
            'start_date' => 'date',
            'end_date' => 'date',
            'total_days' => 'float',
            'is_hourly' => 'boolean',
            'total_hours' => 'float',
            'approved_at' => 'datetime',
            'is_justified' => 'boolean',
            'deduct_from_salary' => 'boolean',
        ];
    }

    public function tenant()
    {
        return $this->belongsTo(Tenant::class);
    }

    public function employee()
    {
        return $this->belongsTo(Employee::class);
    }

    public function leaveType()
    {
        return $this->belongsTo(LeaveType::class);
    }

    public function approvedBy()
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    public function scopePending(Builder $query): Builder
    {
        return $query->where('status', 'pending');
    }
}
