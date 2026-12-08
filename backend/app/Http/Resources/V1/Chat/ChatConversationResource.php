<?php

namespace App\Http\Resources\V1\Chat;

use App\Models\ChatConversation;
use App\Services\Chat\ChatService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class ChatConversationResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $currentUser = $request->user();
        $participants = $this->relationLoaded('participants') ? $this->participants : collect();

        $displayTitle = $this->title;
        if ($this->type === ChatConversation::TYPE_DIRECT && $currentUser) {
            $other = $participants->firstWhere('user_id', '!=', $currentUser->id);
            $displayTitle = $other?->user?->name ?? $this->title ?? 'Conversa direta';
        } elseif (! $displayTitle && $this->type === ChatConversation::TYPE_CONTEXTUAL) {
            $displayTitle = $this->context_label ?: 'Chat contextual';
        }

        $unreadCount = $currentUser
            ? app(ChatService::class)->unreadCountForConversation($this->resource, $currentUser)
            : 0;

        return [
            'id' => $this->id,
            'tenant_id' => $this->tenant_id,
            'tenant_name' => $this->relationLoaded('tenant') ? $this->tenant?->name : null,
            'type' => $this->type,
            'title' => $this->title,
            'display_title' => $displayTitle ?: 'Conversa',
            'description' => $this->description,
            'context_type' => $this->context_type,
            'context_id' => $this->context_id,
            'context_label' => $this->context_label,
            'context_url' => $this->context_url,
            'created_by' => $this->created_by,
            'last_message_at' => $this->last_message_at?->toISOString(),
            'unread_count' => $unreadCount,
            'latest_message' => $this->whenLoaded('latestMessage', fn () => $this->latestMessage
                ? new ChatMessageResource($this->latestMessage)
                : null),
            'participants' => $participants->map(fn ($p) => [
                'id' => $p->id,
                'user_id' => $p->user_id,
                'name' => $p->user?->name ?? 'Utilizador',
                'email' => $p->user?->email,
                'avatar' => $p->user?->employee?->avatar,
                'position' => $p->user?->employee?->position?->name,
                'role' => $p->role,
                'last_read_message_id' => $p->last_read_message_id,
                'last_read_at' => $p->last_read_at?->toISOString(),
                'joined_at' => $p->joined_at?->toISOString(),
            ])->values(),
            'created_at' => $this->created_at?->toISOString(),
            'updated_at' => $this->updated_at?->toISOString(),
        ];
    }
}
