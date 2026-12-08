<?php

namespace App\Models;

use App\Traits\HasTenant;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class ChatConversation extends Model
{
    use HasFactory, HasTenant;

    public const TYPE_DIRECT = 'direct';
    public const TYPE_GROUP = 'group';
    public const TYPE_CONTEXTUAL = 'contextual';

    public const TYPES = [
        self::TYPE_DIRECT,
        self::TYPE_GROUP,
        self::TYPE_CONTEXTUAL,
    ];

    public const CONTEXT_TYPES = [
        'employee',
        'payroll_period',
        'leave_request',
        'department',
        'job_opening',
        'candidate',
        'employee_document',
    ];

    protected $fillable = [
        'tenant_id',
        'type',
        'title',
        'description',
        'direct_key',
        'context_type',
        'context_id',
        'context_label',
        'context_url',
        'created_by',
        'last_message_at',
    ];

    protected function casts(): array
    {
        return [
            'context_id' => 'integer',
            'last_message_at' => 'datetime',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function participants(): HasMany
    {
        return $this->hasMany(ChatParticipant::class, 'conversation_id');
    }

    public function users(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'chat_participants', 'conversation_id', 'user_id')
            ->withPivot(['role', 'added_by', 'last_read_message_id', 'last_read_at', 'joined_at'])
            ->withTimestamps();
    }

    public function messages(): HasMany
    {
        return $this->hasMany(ChatMessage::class, 'conversation_id');
    }

    public function latestMessage(): HasOne
    {
        return $this->hasOne(ChatMessage::class, 'conversation_id')->latestOfMany('id');
    }
}
