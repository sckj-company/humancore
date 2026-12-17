<?php

namespace App\Models;

use App\Traits\Auditable;
use App\Traits\HasTenant;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class Position extends Model
{
    use Auditable;
    use HasFactory;
    use HasTenant;
    use SoftDeletes;

    public const BONUS_CATEGORIES = [
        'manager' => ['label' => 'Gerente', 'factor' => 1.00],
        'department_head' => ['label' => 'Chefe de Departamento', 'factor' => 0.90],
        'team_lead' => ['label' => 'Encarregado', 'factor' => 0.80],
        'other' => ['label' => 'Outros Cargos', 'factor' => 0.70],
        'support_staff' => ['label' => 'Recepção, Limpeza e Cozinha', 'factor' => 0.35],
    ];

    protected $fillable = [
        'tenant_id',
        'department_id',
        'parent_id',
        'level',
        'title',
        'code',
        'description',
        'requirements',
        'salary_min',
        'salary_max',
        'is_management',
        'bonus_category',
        'bonus_factor',
        'permission_group_id',
        'default_permissions',
        'default_role_name',
    ];

    protected static function booted(): void
    {
        static::saved(static fn () => User::clearDepartmentPermissionCache());
        static::deleted(static fn () => User::clearDepartmentPermissionCache());
    }

    protected function casts(): array
    {
        return [
            'level' => 'integer',
            'is_management' => 'boolean',
            'salary_min' => 'decimal:2',
            'salary_max' => 'decimal:2',
            'bonus_factor' => 'decimal:2',
            'default_permissions' => 'array',
        ];
    }

    public function tenant()
    {
        return $this->belongsTo(Tenant::class);
    }

    public function department()
    {
        return $this->belongsTo(Department::class);
    }

    public function parent()
    {
        return $this->belongsTo(self::class, 'parent_id');
    }

    public function children()
    {
        return $this->hasMany(self::class, 'parent_id');
    }

    public function permissionGroup()
    {
        return $this->belongsTo(PermissionGroup::class);
    }

    public function employees()
    {
        return $this->hasMany(Employee::class);
    }

    public function hasConfiguredPermissions(): bool
    {
        return $this->permission_group_id !== null
            || (is_array($this->default_permissions) && $this->default_permissions !== []);
    }

    /**
     * @return array<int, string>
     */
    public function resolvedPermissions(): array
    {
        $groupPermissions = $this->permissionGroup?->permissions ?? [];
        $customPermissions = is_array($this->default_permissions) ? $this->default_permissions : [];

        return array_values(array_unique(array_map('strval', array_merge($groupPermissions, $customPermissions))));
    }

    /**
     * Resolve the bonus factor for Caminhamos Juntos.
     *
     * @param  array<string, numeric>|null  $regulationFactors
     */
    public function resolvedBonusFactor(?array $regulationFactors = null): float
    {
        if ($this->bonus_factor !== null) {
            return (float) $this->bonus_factor;
        }

        $category = $this->bonus_category ?: 'other';
        if ($regulationFactors !== null && isset($regulationFactors[$category])) {
            return (float) $regulationFactors[$category];
        }

        return (float) (self::BONUS_CATEGORIES[$category]['factor'] ?? 0.70);
    }
}
