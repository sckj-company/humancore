<?php

namespace App\Models;

use App\Traits\Auditable;
use App\Traits\HasTenant;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

class LoyaltyBonusRegulation extends Model
{
    use Auditable;
    use HasFactory;
    use HasTenant;
    use SoftDeletes;

    public const DEFAULT_SENIORITY_TIERS = [
        '1' => 25000,
        '2' => 50000,
        '3' => 75000,
        '4' => 100000,
        '5' => 125000,
        '6' => 145000,
        '7' => 165000,
        '8' => 185000,
        '9' => 205000,
        '10' => 225000,
    ];

    public const DEFAULT_POSITION_FACTORS = [
        'manager' => 1.00,
        'department_head' => 0.90,
        'team_lead' => 0.80,
        'other' => 0.70,
        'support_staff' => 0.35,
    ];

    public const DEFAULT_MONTHLY_WEIGHTS = [
        'attendance' => 70,
        'results' => 10,
        'quality' => 10,
        'attitude' => 10,
    ];

    public const DEFAULT_EVALUATOR_WEIGHTS = [
        'supervisor' => 60,
        'manager' => 40,
    ];

    public const DEFAULT_ATTENDANCE_RULES = [
        'grace_count' => 1,
        'grace_max_minutes' => 30,
        'late_penalty' => 20,
        'early_leave_penalty' => 20,
        'anticipated_leave_penalty' => 20,
        'retroactive_leave_penalty' => 25,
        'unexcused_veto_penalty' => 100,
    ];

    public const DEFAULT_GRADE_THRESHOLDS = [
        'A' => 85,
        'B' => 70,
    ];

    protected $fillable = [
        'tenant_id',
        'reference_year',
        'name',
        'seniority_start_date',
        'seniority_tiers',
        'position_factors',
        'monthly_weights',
        'evaluator_weights',
        'attendance_rules',
        'grade_thresholds',
        'mutual_agreement_cutoff_mmdd',
        'mutual_agreement_payout_rate',
        'payment_mmdd',
        'published_at',
        'is_active',
        'notes',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'reference_year' => 'integer',
            'seniority_start_date' => 'date',
            'seniority_tiers' => 'array',
            'position_factors' => 'array',
            'monthly_weights' => 'array',
            'evaluator_weights' => 'array',
            'attendance_rules' => 'array',
            'grade_thresholds' => 'array',
            'mutual_agreement_payout_rate' => 'decimal:4',
            'published_at' => 'datetime',
            'is_active' => 'boolean',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public static function defaultForTenant(int $tenantId, int $year): self
    {
        $existing = static::query()
            ->where('tenant_id', $tenantId)
            ->where('reference_year', $year)
            ->where('is_active', true)
            ->orderByDesc('updated_at')
            ->orderByDesc('id')
            ->first();

        if ($existing) {
            return $existing;
        }

        // Herdar sempre o padrão mais recente configurado para esta empresa; se não existir, usar o padrão atual do sistema como fallback
        $latestCompanyPattern = static::query()
            ->where('tenant_id', $tenantId)
            ->where('is_active', true)
            ->orderByDesc('updated_at')
            ->orderByDesc('reference_year')
            ->orderByDesc('id')
            ->first();

        return static::query()->create([
            'tenant_id' => $tenantId,
            'reference_year' => $year,
            'name' => sprintf('Prémio Caminhamos Juntos %d', $year),
            'seniority_start_date' => $latestCompanyPattern?->seniority_start_date?->toDateString() ?? '2023-01-01',
            'seniority_tiers' => $latestCompanyPattern?->seniority_tiers ?? self::DEFAULT_SENIORITY_TIERS,
            'position_factors' => $latestCompanyPattern?->position_factors ?? self::DEFAULT_POSITION_FACTORS,
            'monthly_weights' => $latestCompanyPattern?->monthly_weights ?? self::DEFAULT_MONTHLY_WEIGHTS,
            'evaluator_weights' => $latestCompanyPattern?->evaluator_weights ?? self::DEFAULT_EVALUATOR_WEIGHTS,
            'attendance_rules' => $latestCompanyPattern?->attendance_rules ?? self::DEFAULT_ATTENDANCE_RULES,
            'grade_thresholds' => $latestCompanyPattern?->grade_thresholds ?? self::DEFAULT_GRADE_THRESHOLDS,
            'mutual_agreement_cutoff_mmdd' => $latestCompanyPattern?->mutual_agreement_cutoff_mmdd ?? '05-01',
            'mutual_agreement_payout_rate' => $latestCompanyPattern?->mutual_agreement_payout_rate ?? 0.5000,
            'payment_mmdd' => $latestCompanyPattern?->payment_mmdd ?? '12-24',
            'is_active' => true,
        ]);
    }
}
