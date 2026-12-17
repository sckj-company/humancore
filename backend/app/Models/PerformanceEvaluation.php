<?php

namespace App\Models;

use App\Traits\Auditable;
use App\Traits\HasTenant;
use Database\Factories\PerformanceEvaluationFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class PerformanceEvaluation extends Model
{
    /** @use HasFactory<PerformanceEvaluationFactory> */
    use HasFactory;

    use Auditable;
    use HasTenant;
    use SoftDeletes;

    public const STATUSES = [
        'draft' => 'Rascunho',
        'submitted' => 'Submetida',
        'approved' => 'Aprovada',
        'rejected' => 'Rejeitada',
    ];

    public const CYCLES = [
        'monthly' => 'Mensal',
        'quarterly' => 'Trimestral',
        'semi_annual' => 'Semestral',
        'annual' => 'Anual',
        'probation' => 'Período experimental',
    ];

    public const TARGET_TYPES = [
        'employee' => 'Funcionário',
        'department' => 'Departamento',
        'position' => 'Cargo',
    ];

    protected $fillable = [
        'tenant_id',
        'target_type',
        'employee_id',
        'department_id',
        'position_id',
        'evaluator_id',
        'period',
        'reference_year',
        'reference_month',
        'cycle',
        'period_start',
        'period_end',
        'score',
        'max_score',
        'percentage',
        'attendance_score',
        'attendance_breakdown',
        'has_disciplinary_veto',
        'veto_reason',
        'supervisor_id',
        'supervisor_scores',
        'supervisor_monthly_score',
        'supervisor_submitted_at',
        'manager_id',
        'manager_scores',
        'manager_monthly_score',
        'manager_submitted_at',
        'grade',
        'criteria',
        'strengths',
        'improvements',
        'goals',
        'comments',
        'status',
        'submitted_at',
        'approved_at',
        'approved_by',
    ];

    protected function casts(): array
    {
        return [
            'period_start' => 'date',
            'period_end' => 'date',
            'reference_year' => 'integer',
            'score' => 'decimal:2',
            'max_score' => 'decimal:2',
            'percentage' => 'decimal:2',
            'attendance_score' => 'decimal:2',
            'attendance_breakdown' => 'array',
            'has_disciplinary_veto' => 'boolean',
            'supervisor_scores' => 'array',
            'supervisor_monthly_score' => 'decimal:2',
            'supervisor_submitted_at' => 'datetime',
            'manager_scores' => 'array',
            'manager_monthly_score' => 'decimal:2',
            'manager_submitted_at' => 'datetime',
            'criteria' => 'array',
            'submitted_at' => 'datetime',
            'approved_at' => 'datetime',
        ];
    }

    public function employee()
    {
        return $this->belongsTo(Employee::class);
    }

    public function department()
    {
        return $this->belongsTo(Department::class);
    }

    public function position()
    {
        return $this->belongsTo(Position::class);
    }

    public function evaluator()
    {
        return $this->belongsTo(User::class, 'evaluator_id');
    }

    public function approver()
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    public function supervisor()
    {
        return $this->belongsTo(User::class, 'supervisor_id');
    }

    public function manager()
    {
        return $this->belongsTo(User::class, 'manager_id');
    }

    public function scopeForTenant($query)
    {
        return $query;
    }

    public function scopeMonthly($query)
    {
        return $query->where('cycle', 'monthly');
    }

    public function scopeAnnual($query)
    {
        return $query->where('cycle', 'annual');
    }

    public function scopeForYear($query, int $year)
    {
        return $query->where('reference_year', $year);
    }

    public function getStatusLabelAttribute(): string
    {
        return self::STATUSES[$this->status] ?? $this->status;
    }

    public function getStatusVariantAttribute(): string
    {
        return match ($this->status) {
            'approved' => 'success',
            'submitted' => 'info',
            'rejected' => 'destructive',
            default => 'secondary',
        };
    }
}
