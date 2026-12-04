<?php

namespace App\Models;

use App\Traits\Auditable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CompanyMonthlyReport extends Model
{
    use Auditable;
    use HasFactory;

    public const STATUS_IN_PROGRESS = 'andamento';
    public const STATUS_CANCELLED = 'cancelado';
    public const STATUS_OK = 'ok';

    public const STATUSES = [
        self::STATUS_IN_PROGRESS,
        self::STATUS_CANCELLED,
        self::STATUS_OK,
    ];

    public const APPROVAL_PENDING = 'pendente';
    public const APPROVAL_AUTHORIZED = 'autorizado';
    public const APPROVAL_NO = 'nao';

    public const APPROVAL_STATUSES = [
        self::APPROVAL_PENDING,
        self::APPROVAL_AUTHORIZED,
        self::APPROVAL_NO,
    ];

    protected $fillable = [
        'tenant_id',
        'year',
        'month',
        'status',
        'approval_status',
        'approval_status_manual',
        'observation',
        'situation',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'tenant_id' => 'integer',
            'year' => 'integer',
            'month' => 'integer',
            'approval_status_manual' => 'boolean',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function updatedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }
}
