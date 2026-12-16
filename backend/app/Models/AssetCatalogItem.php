<?php

namespace App\Models;

use App\Traits\Auditable;
use App\Traits\HasTenant;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class AssetCatalogItem extends Model
{
    use Auditable;
    use HasFactory;
    use HasTenant;
    use SoftDeletes;

    protected $fillable = [
        'tenant_id',
        'name',
        'category',
        'asset_code',
        'serial_number',
        'brand_model',
        'default_condition',
        'estimated_value',
        'image_url',
        'images',
        'notes',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'estimated_value' => 'decimal:2',
            'images' => 'array',
            'is_active' => 'boolean',
        ];
    }

    public function tenant()
    {
        return $this->belongsTo(Tenant::class);
    }

    public function assignments()
    {
        return $this->hasMany(EmployeeAsset::class, 'asset_catalog_item_id');
    }
}
