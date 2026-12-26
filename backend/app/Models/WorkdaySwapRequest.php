<?php

namespace App\Models;

use App\Traits\Auditable;
use App\Traits\HasTenant;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class WorkdaySwapRequest extends Model
{
    use Auditable;
    use HasFactory;
    use HasTenant;

    protected $fillable = [
        'tenant_id',
        'employee_id',
        'original_work_date',
        'compensation_date',
        'reason',
        'status',
        'approved_by',
        'approved_at',
        'rejected_reason',
        'signed_document_path',
        'signed_document_name',
        'signed_document_uploaded_at',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'original_work_date' => 'date',
            'compensation_date' => 'date',
            'approved_at' => 'datetime',
            'signed_document_uploaded_at' => 'datetime',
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

    public function approvedBy()
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    public function createdBy()
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
