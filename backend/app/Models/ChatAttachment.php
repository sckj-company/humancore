<?php

namespace App\Models;

use App\Traits\HasTenant;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ChatAttachment extends Model
{
    use HasFactory, HasTenant;

    protected $fillable = [
        'tenant_id',
        'message_id',
        'disk',
        'path',
        'original_name',
        'mime_type',
        'size',
        'is_image',
    ];

    protected function casts(): array
    {
        return [
            'size' => 'integer',
            'is_image' => 'boolean',
        ];
    }

    public function message(): BelongsTo
    {
        return $this->belongsTo(ChatMessage::class, 'message_id');
    }
}
