<?php

namespace App\Models;

use App\Services\Payroll\PayrollSyncService;
use App\Traits\Auditable;
use App\Traits\HasTenant;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class AttendanceRecord extends Model
{
    use Auditable;
    use HasFactory;
    use HasTenant;

    protected static function booted(): void
    {
        static::saved(fn (self $record) => app(PayrollSyncService::class)->markOutdatedForAttendance($record));
        static::deleted(fn (self $record) => app(PayrollSyncService::class)->markOutdatedForAttendance($record));
    }

    protected $fillable = [
        'employee_id',
        'shift_id',
        'tenant_id',
        'date',
        'clock_in',
        'clock_out',
        'break_start',
        'break_end',
        'total_worked',
        'status',
        'deduct_from_salary',
        'late_minutes',
        'overtime_minutes',
        'overtime_amount',
        'qr_code_hash',
        'ip_address',
        'device_info',
        'notes',
        'late_document_path',
        'late_document_public_id',
        'late_document_name',
        'late_document_uploaded_at',
        'late_document_uploaded_by',
    ];

    protected function casts(): array
    {
        return [
            'date' => 'date',
            'deduct_from_salary' => 'boolean',
            'overtime_amount' => 'decimal:2',
            'clock_in' => 'datetime',
            'clock_out' => 'datetime',
            'break_start' => 'datetime',
            'break_end' => 'datetime',
            'late_document_uploaded_at' => 'datetime',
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

    public function shift()
    {
        return $this->belongsTo(Shift::class);
    }
}
