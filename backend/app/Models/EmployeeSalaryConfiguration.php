<?php

namespace App\Models;

use App\Traits\Auditable;
use App\Traits\HasTenant;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class EmployeeSalaryConfiguration extends Model
{
    use Auditable, HasFactory, HasTenant;

    protected $fillable = [
        'tenant_id',
        'employee_id',
        'created_by',
        'title',
        'base_salary',
        'overtime_hourly_rate',
        'meal_allowance',
        'meal_allowance_period',
        'transport_allowance',
        'transport_allowance_period',
        'housing_allowance',
        'function_allowance',
        'vacation_allowance',
        'christmas_allowance',
        'family_allowance',
        'additional_allowance',
        'bonus_allowance',
        'other_allowances',
        'notes',
    ];

    protected function casts(): array
    {
        return [
            'base_salary' => 'decimal:2',
            'overtime_hourly_rate' => 'decimal:2',
            'meal_allowance' => 'decimal:2',
            'transport_allowance' => 'decimal:2',
            'housing_allowance' => 'decimal:2',
            'function_allowance' => 'decimal:2',
            'vacation_allowance' => 'decimal:2',
            'christmas_allowance' => 'decimal:2',
            'family_allowance' => 'decimal:2',
            'additional_allowance' => 'decimal:2',
            'bonus_allowance' => 'decimal:2',
            'other_allowances' => 'array',
        ];
    }

    public function employee()
    {
        return $this->belongsTo(Employee::class);
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
