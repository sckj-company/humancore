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

    protected $fillable = [
        'tenant_id',
        'year',
        'month',
        'status',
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
