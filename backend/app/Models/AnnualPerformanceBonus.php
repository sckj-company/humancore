<?php

namespace App\Models;

use App\Traits\Auditable;
use App\Traits\HasTenant;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class AnnualPerformanceBonus extends Model
{
    use Auditable;
    use HasFactory;
    use HasTenant;
    use SoftDeletes;

    public const STATUSES = [
        'draft' => 'Calculado',
        'approved' => 'Aprovado',
        'paid' => 'Pago',
        'cancelled' => 'Cancelado',
    ];

    protected $fillable = [
        'tenant_id',
        'employee_id',
        'employee_contract_id',
        'reference_year',
        'months_evaluated',
        'average_percentage',
        'annual_bonus_target',
        'calculated_amount',
        'annual_evaluation_id',
        'employee_bonus_id',
        'payment_reference_month',
        'status',
        'approved_by',
        'approved_at',
        'notes',
    ];

    protected function casts(): array
    {
        return [
            'reference_year' => 'integer',
            'months_evaluated' => 'integer',
            'average_percentage' => 'decimal:2',
            'annual_bonus_target' => 'decimal:2',
            'calculated_amount' => 'decimal:2',
            'approved_at' => 'datetime',
        ];
    }

    public function employee()
    {
        return $this->belongsTo(Employee::class);
    }

    public function contract()
    {
        return $this->belongsTo(EmployeeContract::class, 'employee_contract_id');
    }

    public function annualEvaluation()
    {
        return $this->belongsTo(PerformanceEvaluation::class, 'annual_evaluation_id');
    }

    public function employeeBonus()
    {
        return $this->belongsTo(EmployeeBonus::class, 'employee_bonus_id');
    }

    public function approver()
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    public function getStatusLabelAttribute(): string
    {
        return self::STATUSES[$this->status] ?? $this->status;
    }
}
