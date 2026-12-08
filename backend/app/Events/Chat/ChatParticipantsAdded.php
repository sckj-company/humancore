<?php

namespace App\Events\Chat;

use App\Models\ChatConversation;
use App\Models\User;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class ChatParticipantsAdded
{
    use Dispatchable, SerializesModels;

    /**
     * @param  array<int, int>  $addedUserIds
     */
    public function __construct(
        public readonly ChatConversation $conversation,
        public readonly User $actor,
        public readonly array $addedUserIds,
    ) {}
}
