<?php

namespace App\Events\Chat;

use App\Models\ChatConversation;
use App\Models\User;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class ChatConversationRead
{
    use Dispatchable, SerializesModels;

    public function __construct(
        public readonly ChatConversation $conversation,
        public readonly User $user,
        public readonly ?int $lastReadMessageId,
    ) {}
}
