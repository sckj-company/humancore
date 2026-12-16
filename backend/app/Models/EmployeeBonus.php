<?php

namespace App\Models;

use App\Traits\Auditable;
use App\Traits\HasTenant;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class EmployeeBonus extends Model
{
    use Auditable;
    use HasFactory;
    use HasTenant;
    use SoftDeletes;

    public const TYPES = [
        'performance' => 'Bónus de Desempenho',
        'caminha_juntos' => 'Bónus Caminha Juntos',
        'other' => 'Outros Bónus',
    ];

    public const AMOUNT_TYPES = [
        'fixed' => 'Valor fixo',
        'percentage' => 'Percentagem',
    ];

    public const STATUSES = [
        'active' => 'Ativo',
        'paid' => 'Pago',
        'cancelled' => 'Cancelado',
    ];

    protected $fillable = [
        'tenant_id',
        'employee_id',
        'department_id',
        'bonus_type',
        'name',
        'amount_type',
        'amount',
        'percentage',
        'reference_month',
        'effective_date',
        'is_recurring',
        'is_taxable',
        'status',
        'notes',
        'approved_by',
        'approved_at',
    ];

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'percentage' => 'decimal:2',
            'effective_date' => 'date',
            'is_recurring' => 'boolean',
            'is_taxable' => 'boolean',
            'approved_at' => 'datetime',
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

    public function department()
    {
        return $this->belongsTo(Department::class);
    }

    public function approver()
    {
        return $this->belongsTo(User::class, 'approved_by');
    }
}
