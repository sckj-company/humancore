<?php

namespace App\Models;

use App\Traits\Auditable;
use App\Traits\HasTenant;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PayrollInssComparison extends Model
{
    use Auditable;
    use HasFactory;
    use HasTenant;

    protected $fillable = [
        'tenant_id',
        'payroll_period_id',
        'year',
        'month',
        'pdf_url',
        'pdf_public_id',
        'pdf_filename',
        'pdf_total_inss',
        'system_total_inss',
        'aligned',
        'total_issues',
        'totals_differences',
        'report_payload',
        'compared_by',
        'compared_at',
    ];

    protected function casts(): array
    {
        return [
            'tenant_id' => 'integer',
            'payroll_period_id' => 'integer',
            'year' => 'integer',
            'month' => 'integer',
            'pdf_total_inss' => 'decimal:2',
            'system_total_inss' => 'decimal:2',
            'aligned' => 'boolean',
            'total_issues' => 'integer',
            'totals_differences' => 'array',
            'report_payload' => 'array',
            'compared_at' => 'datetime',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function period(): BelongsTo
    {
        return $this->belongsTo(PayrollPeriod::class, 'payroll_period_id');
    }

    public function comparedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'compared_by');
    }
}
