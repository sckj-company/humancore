<?php

namespace App\Models;

use App\Traits\HasTenant;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class BiometricAttendLog extends Model
{
    use HasFactory;
    use HasTenant;

    protected $fillable = [
        'tenant_id',
        'biometric_device_id',
        'employee_id',
        'device_user_id',
        'punched_at',
        'punched_at_utc',
        'modes',
        'device_pos',
        'source',
        'ingest_status',
        'ingest_message',
        'received_at',
    ];

    protected function casts(): array
    {
        return [
            'punched_at' => 'datetime',
            'punched_at_utc' => 'datetime',
            'device_pos' => 'integer',
            'received_at' => 'datetime',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function device(): BelongsTo
    {
        return $this->belongsTo(BiometricDevice::class, 'biometric_device_id');
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }
}
