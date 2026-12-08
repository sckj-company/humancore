<?php

namespace App\Events\Chat;

use App\Models\ChatMessage;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class ChatMessageSent
{
    use Dispatchable, SerializesModels;

    public function __construct(public readonly ChatMessage $message) {}
}
