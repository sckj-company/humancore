<?php

namespace App\Models;

use App\Traits\Auditable;
use App\Traits\HasTenant;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

class BiometricDevice extends Model
{
    use Auditable;
    use HasFactory;
    use HasTenant;

    protected $fillable = [
        'tenant_id',
        'branch_id',
        'name',
        'model',
        'device_uid',
        'ip',
        'port',
        'use_https',
        'verify_tls',
        'api_key',
        'upload_token',
        'timezone',
        'upload_interval',
        'push_cursor',
        'pull_cursor',
        'last_seen_at',
        'last_sync_at',
        'last_error',
        'capabilities',
        'version_info',
        'is_active',
    ];

    protected $hidden = [
        'api_key',
    ];

    protected static function booted(): void
    {
        static::creating(function (self $device): void {
            if (empty($device->upload_token)) {
                $device->upload_token = Str::random(40);
            }
        });
    }

    protected function casts(): array
    {
        return [
            'port' => 'integer',
            'use_https' => 'boolean',
            'verify_tls' => 'boolean',
            'api_key' => 'encrypted',
            'upload_interval' => 'integer',
            'push_cursor' => 'integer',
            'pull_cursor' => 'integer',
            'last_seen_at' => 'datetime',
            'last_sync_at' => 'datetime',
            'capabilities' => 'array',
            'version_info' => 'array',
            'is_active' => 'boolean',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function attendLogs(): HasMany
    {
        return $this->hasMany(BiometricAttendLog::class);
    }

    public function controlBaseUrl(): string
    {
        $scheme = $this->use_https ? 'https' : 'http';
        $host = $this->port ? "{$this->ip}:{$this->port}" : $this->ip;

        return "{$scheme}://{$host}/control";
    }
}
