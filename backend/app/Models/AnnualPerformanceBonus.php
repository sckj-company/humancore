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
        'pre_evaluated' => 'Pré-avaliado (Finanças)',
        'director_reviewed' => 'Reavaliado (Diretor-Geral)',
        'observation' => 'Em Observação (Aprovado)',
        'revoked' => 'Revogado',
        'forfeited' => 'Perdido por Saída',
        'paid_partial_50' => 'Pago Parcial (50% Acordo Mútuo)',
    ];

    protected $fillable = [
        'tenant_id',
        'employee_id',
        'employee_contract_id',
        'calculation_mode',
        'regulation_id',
        'seniority_years',
        'seniority_base_amount',
        'position_factor',
        'a1_score',
        'a2_score',
        'company_efficiency_factor',
        'employee_annual_factor',
        'b_score',
        'annual_performance_factor',
        'monthly_bonus_amount',
        'reference_year',
        'months_evaluated',
        'average_percentage',
        'annual_bonus_target',
        'calculated_amount',
        'payout_percentage',
        'paying_tenant_id',
        'annual_evaluation_id',
        'employee_bonus_id',
        'payment_reference_month',
        'payment_method',
        'scheduled_payment_date',
        'status',
        'pre_evaluated_by',
        'pre_evaluated_at',
        'director_reviewed_by',
        'director_reviewed_at',
        'published_by',
        'published_at',
        'approved_by',
        'approved_at',
        'revoked_by',
        'revoked_at',
        'revocation_reason',
        'signature_request_id',
        'paid_at',
        'notes',
    ];

    protected function casts(): array
    {
        return [
            'reference_year' => 'integer',
            'months_evaluated' => 'integer',
            'seniority_years' => 'integer',
            'seniority_base_amount' => 'decimal:2',
            'position_factor' => 'decimal:2',
            'a1_score' => 'decimal:4',
            'a2_score' => 'decimal:4',
            'company_efficiency_factor' => 'decimal:4',
            'employee_annual_factor' => 'decimal:4',
            'b_score' => 'decimal:4',
            'annual_performance_factor' => 'decimal:4',
            'monthly_bonus_amount' => 'decimal:2',
            'average_percentage' => 'decimal:2',
            'annual_bonus_target' => 'decimal:2',
            'calculated_amount' => 'decimal:2',
            'payout_percentage' => 'decimal:2',
            'scheduled_payment_date' => 'date',
            'pre_evaluated_at' => 'datetime',
            'director_reviewed_at' => 'datetime',
            'published_at' => 'datetime',
            'approved_at' => 'datetime',
            'revoked_at' => 'datetime',
            'paid_at' => 'datetime',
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

    public function regulation()
    {
        return $this->belongsTo(LoyaltyBonusRegulation::class, 'regulation_id');
    }

    public function signatureRequest()
    {
        return $this->belongsTo(SignatureRequest::class, 'signature_request_id');
    }

    public function payingTenant()
    {
        return $this->belongsTo(Tenant::class, 'paying_tenant_id');
    }

    public function preEvaluator()
    {
        return $this->belongsTo(User::class, 'pre_evaluated_by');
    }

    public function directorReviewer()
    {
        return $this->belongsTo(User::class, 'director_reviewed_by');
    }

    public function publisher()
    {
        return $this->belongsTo(User::class, 'published_by');
    }

    public function revoker()
    {
        return $this->belongsTo(User::class, 'revoked_by');
    }

    public function getStatusLabelAttribute(): string
    {
        return self::STATUSES[$this->status] ?? $this->status;
    }
}
