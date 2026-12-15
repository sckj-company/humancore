<?php

namespace App\Models;

use App\Scopes\TenantScope;
use App\Traits\Auditable;
use App\Traits\HasTenant;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Support\Str;

class SignatureRequest extends Model
{
    use Auditable;
    use HasFactory;
    use HasTenant;

    public const STATUS_PENDING = 'pending';

    public const STATUS_SIGNED = 'signed';

    public const STATUS_EXPIRED = 'expired';

    public const STATUS_CANCELLED = 'cancelled';

    public const SLOT_HR = 'hr';

    public const SLOT_MANAGER = 'manager';

    public const SLOT_EMPLOYER = 'employer';

    public const SLOT_EMPLOYEE = 'employee';

    public const SLOT_OTHER = 'other';

    protected $fillable = [
        'uuid',
        'tenant_id',
        'requested_by',
        'signable_type',
        'signable_id',
        'document_title',
        'document_summary',
        'document_hash',
        'signer_name',
        'signer_role',
        'signature_slot',
        'token_hash',
        'status',
        'signature_image_path',
        'signed_ip',
        'signed_user_agent',
        'signed_at',
        'expires_at',
    ];

    protected function casts(): array
    {
        return [
            'document_summary' => 'array',
            'signed_at' => 'datetime',
            'expires_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (SignatureRequest $request): void {
            if (empty($request->uuid)) {
                $request->uuid = (string) Str::uuid();
            }
        });
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    public function signable(): MorphTo
    {
        return $this->morphTo();
    }

    public function isPending(): bool
    {
        return $this->status === self::STATUS_PENDING && ! $this->isExpired();
    }

    public function isExpired(): bool
    {
        return $this->expires_at !== null && $this->expires_at->isPast();
    }

    public function syncExpirationState(): void
    {
        if ($this->status === self::STATUS_PENDING && $this->isExpired()) {
            $this->status = self::STATUS_EXPIRED;
            static::withoutGlobalScope(TenantScope::class)
                ->whereKey($this->id)
                ->update(['status' => self::STATUS_EXPIRED]);
        }
    }
}
