<?php

namespace App\Http\Controllers\Api\V1\Chat;

use App\Http\Controllers\Api\V1\BaseController;
use App\Http\Resources\V1\Chat\ChatConversationResource;
use App\Http\Resources\V1\Chat\ChatMessageResource;
use App\Models\ChatAttachment;
use App\Models\ChatConversation;
use App\Models\User;
use App\Services\Chat\ChatService;
use App\Services\Document\DocxPreviewService;
use App\Services\Tenant\TenantManager;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ChatController extends BaseController
{
    public function __construct(
        private readonly ChatService $chatService,
        private readonly TenantManager $tenantManager,
    ) {}

    public function colleagues(Request $request): JsonResponse
    {
        $search = $request->string('search')->toString();
        $includeSelf = $request->boolean('include_self', false);

        $colleagues = $this->chatService->listColleagues(
            $request->user(),
            $search !== '' ? $search : null,
            $includeSelf,
        );

        return $this->success($colleagues->map(fn (User $u) => [
            'id' => $u->id,
            'name' => $u->name,
            'email' => $u->email,
            'avatar' => $u->employee?->avatar,
            'position' => $u->employee?->position?->name,
            'department' => $u->employee?->department?->name,
        ])->values());
    }

    public function unreadCount(Request $request): JsonResponse
    {
        $unread = $this->chatService->unreadCountForUser($request->user());

        return $this->success(['unread' => $unread]);
    }

    public function sync(Request $request): JsonResponse
    {
        $user = $request->user();

        $conversations = ChatConversation::query()
            ->whereHas('participants', fn ($q) => $q->where('user_id', $user->id))
            ->with([
                'tenant:id,name',
                'participants.user:id,name,email,employee_id',
                'participants.user.employee:id,avatar,position_id',
                'participants.user.employee.position:id,name',
                'latestMessage.sender:id,name,email',
                'latestMessage.attachments',
            ])
            ->orderByDesc('last_message_at')
            ->orderByDesc('id')
            ->limit(50)
            ->get();

        $unread = $this->chatService->unreadCountForUser($user);

        return $this->success([
            'unread' => $unread,
            'conversations' => ChatConversationResource::collection($conversations),
            'server_time' => now()->toISOString(),
        ]);
    }

    public function index(Request $request): JsonResponse
    {
        $user = $request->user();

        $type = $request->string('type')->toString();
        $search = trim($request->string('search')->toString());
        $contextType = $request->string('context_type')->toString();
        $contextId = $request->integer('context_id');

        $conversations = ChatConversation::query()
            ->whereHas('participants', fn ($q) => $q->where('user_id', $user->id))
            ->when(in_array($type, ChatConversation::TYPES, true), fn ($q) => $q->where('type', $type))
            ->when($contextType !== '', fn ($q) => $q->where('context_type', $contextType))
            ->when($contextId > 0, fn ($q) => $q->where('context_id', $contextId))
            ->when($search !== '', function ($q) use ($search) {
                $term = '%'.$search.'%';
                $q->where(function ($sub) use ($term) {
                    $sub->where('title', 'like', $term)
                        ->orWhere('context_label', 'like', $term)
                        ->orWhereHas('participants.user', fn ($uq) => $uq->where('name', 'like', $term));
                });
            })
            ->with([
                'tenant:id,name',
                'participants.user:id,name,email,employee_id',
                'participants.user.employee:id,avatar,position_id',
                'participants.user.employee.position:id,name',
                'latestMessage.sender:id,name,email',
                'latestMessage.attachments',
            ])
            ->orderByDesc('last_message_at')
            ->orderByDesc('id')
            ->limit(60)
            ->get();

        return $this->success(ChatConversationResource::collection($conversations));
    }

    public function store(Request $request): JsonResponse
    {
        $user = $request->user();
        $currentTenantId = $this->tenantManager->get()?->id ?: $user->activeTenantId();

        $validated = $request->validate([
            'type' => ['required', Rule::in(ChatConversation::TYPES)],
            'user_id' => ['required_if:type,direct', 'nullable', 'integer'],
            'title' => ['required_if:type,group', 'nullable', 'string', 'max:160'],
            'description' => ['nullable', 'string', 'max:500'],
            'participant_ids' => ['nullable', 'array'],
            'participant_ids.*' => ['integer'],
            'tenant_id' => ['nullable', 'integer'],
            'context_type' => ['required_if:type,contextual', 'nullable', Rule::in(ChatConversation::CONTEXT_TYPES)],
            'context_id' => ['required_if:type,contextual', 'nullable', 'integer'],
            'context_label' => ['nullable', 'string', 'max:180'],
            'context_url' => ['nullable', 'string', 'max:255'],
        ]);

        $conversation = match ($validated['type']) {
            ChatConversation::TYPE_DIRECT => $this->chatService->createOrOpenDirect(
                $user,
                (int) $validated['user_id'],
                $currentTenantId ? (int) $currentTenantId : null,
            ),
            ChatConversation::TYPE_GROUP => $this->chatService->createGroup(
                $user,
                (string) $validated['title'],
                $validated['participant_ids'] ?? [],
                $validated['description'] ?? null,
                $currentTenantId ? (int) $currentTenantId : null,
            ),
            ChatConversation::TYPE_CONTEXTUAL => $this->chatService->createOrOpenContextual(
                (int) (($validated['tenant_id'] ?? null) ?: ($currentTenantId ?: $this->tenantManager->requireTenant()->id)),
                $user,
                (string) $validated['context_type'],
                (int) $validated['context_id'],
                $validated['context_label'] ?? null,
                $validated['context_url'] ?? null,
                $validated['participant_ids'] ?? [],
            ),
        };

        return $this->success(new ChatConversationResource($conversation), 'Conversa pronta.', 201);
    }

    public function openContextual(Request $request): JsonResponse
    {
        $user = $request->user();
        $validated = $request->validate([
            'tenant_id' => ['nullable', 'integer'],
            'context_type' => ['required', Rule::in(ChatConversation::CONTEXT_TYPES)],
            'context_id' => ['required', 'integer', 'min:1'],
            'context_label' => ['nullable', 'string', 'max:180'],
            'context_url' => ['nullable', 'string', 'max:255'],
            'participant_ids' => ['nullable', 'array'],
            'participant_ids.*' => ['integer'],
        ]);

        $tenantId = (int) (($validated['tenant_id'] ?? null) ?: ($this->tenantManager->get()?->id ?: ($user->activeTenantId() ?: $this->tenantManager->requireTenant()->id)));

        $conversation = $this->chatService->createOrOpenContextual(
            $tenantId,
            $user,
            (string) $validated['context_type'],
            (int) $validated['context_id'],
            $validated['context_label'] ?? null,
            $validated['context_url'] ?? null,
            $validated['participant_ids'] ?? [],
        );

        return $this->success(new ChatConversationResource($conversation));
    }

    public function show(Request $request, ChatConversation $conversation): JsonResponse
    {
        $this->chatService->assertParticipant($conversation, $request->user());

        return $this->success(new ChatConversationResource($this->chatService->loadConversation($conversation)));
    }

    public function update(Request $request, ChatConversation $conversation): JsonResponse
    {
        $this->chatService->assertParticipant($conversation, $request->user());

        if ($conversation->type === ChatConversation::TYPE_DIRECT) {
            return $this->error('Não é possível renomear uma conversa direta.', 422);
        }

        $validated = $request->validate([
            'title' => ['sometimes', 'required', 'string', 'max:160'],
            'description' => ['nullable', 'string', 'max:500'],
        ]);

        $conversation->update($validated);

        return $this->success(new ChatConversationResource($this->chatService->loadConversation($conversation->fresh())));
    }

    public function messages(Request $request, ChatConversation $conversation): JsonResponse
    {
        $this->chatService->assertParticipant($conversation, $request->user());

        $afterId = $request->integer('after_id');
        $beforeId = $request->integer('before_id');
        $limit = min(max($request->integer('limit', 50), 1), 100);

        $query = $conversation->messages()
            ->with(['sender:id,name,email,employee_id', 'sender.employee:id,avatar', 'attachments']);

        if ($afterId > 0) {
            $messages = $query->where('id', '>', $afterId)->orderBy('id')->limit($limit)->get();
        } elseif ($beforeId > 0) {
            $messages = $query->where('id', '<', $beforeId)->orderByDesc('id')->limit($limit)->get()->reverse()->values();
        } else {
            $messages = $query->orderByDesc('id')->limit($limit)->get()->reverse()->values();
        }

        $participants = $conversation->participants()
            ->with(['user:id,name,email,employee_id', 'user.employee:id,avatar,position_id', 'user.employee.position:id,name'])
            ->get();

        return $this->success([
            'messages' => ChatMessageResource::collection($messages),
            'has_more' => $afterId <= 0 && $messages->isNotEmpty()
                ? $conversation->messages()->where('id', '<', $messages->first()->id)->exists()
                : false,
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
        ]);
    }

    public function sendMessage(Request $request, ChatConversation $conversation): JsonResponse
    {
        $validated = $request->validate([
            'body' => ['nullable', 'string', 'max:5000'],
            'files' => ['nullable', 'array', 'max:5'],
            'files.*' => [
                'file',
                'max:15360',
                'mimes:jpg,jpeg,png,gif,webp,pdf,doc,docx,xls,xlsx,ppt,pptx,csv,txt,zip',
            ],
        ]);

        $files = $request->file('files', []);
        if (! is_array($files)) {
            $files = $files ? [$files] : [];
        }

        $message = $this->chatService->sendMessage(
            $conversation,
            $request->user(),
            $validated['body'] ?? null,
            $files,
        );

        return $this->success(new ChatMessageResource($message), 'Mensagem enviada.', 201);
    }

    public function markAsRead(Request $request, ChatConversation $conversation): JsonResponse
    {
        $validated = $request->validate([
            'message_id' => ['nullable', 'integer', 'min:1'],
        ]);

        $participant = $this->chatService->markAsRead(
            $conversation,
            $request->user(),
            isset($validated['message_id']) ? (int) $validated['message_id'] : null,
        );

        return $this->success([
            'conversation_id' => $conversation->id,
            'last_read_message_id' => $participant->last_read_message_id,
            'last_read_at' => $participant->last_read_at?->toISOString(),
        ]);
    }

    public function addParticipants(Request $request, ChatConversation $conversation): JsonResponse
    {
        $validated = $request->validate([
            'user_ids' => ['required', 'array', 'min:1'],
            'user_ids.*' => ['integer'],
            'group_title' => ['nullable', 'string', 'max:160'],
        ]);

        $updated = $this->chatService->addParticipants(
            $conversation,
            $request->user(),
            $validated['user_ids'],
            $validated['group_title'] ?? null,
        );

        return $this->success(new ChatConversationResource($updated), 'Colegas adicionados à conversa.');
    }

    public function removeParticipant(Request $request, ChatConversation $conversation, User $user): JsonResponse
    {
        $updated = $this->chatService->removeParticipant($conversation, $request->user(), (int) $user->id);

        return $this->success(new ChatConversationResource($updated), 'Participante atualizado.');
    }

    public function downloadAttachment(Request $request, ChatAttachment $attachment): StreamedResponse|RedirectResponse|JsonResponse
    {
        $message = $attachment->message()->with('conversation')->first();
        if (! $message || ! $message->conversation) {
            return $this->error('Anexo não encontrado.', 404);
        }

        $this->chatService->assertParticipant($message->conversation, $request->user());

        $path = (string) ($attachment->path ?? '');
        if (str_starts_with($path, 'http://') || str_starts_with($path, 'https://')) {
            if (! $request->boolean('inline') && str_contains($path, 'res.cloudinary.com') && str_contains($path, '/upload/')) {
                $cleanName = pathinfo((string) $attachment->original_name, PATHINFO_FILENAME);
                $cleanName = preg_replace('/[^A-Za-z0-9_-]/', '_', $cleanName) ?: 'download';
                $attachmentUrl = preg_replace('#/upload/(v\d+/)?#', '/upload/fl_attachment:'.$cleanName.'/$1', $path, 1);
                if ($attachmentUrl) {
                    return redirect()->away($attachmentUrl);
                }
            }

            return redirect()->away($path);
        }

        $disk = Storage::disk($attachment->disk ?: 'local');
        if (! $disk->exists($path)) {
            return $this->error('Ficheiro não encontrado no armazenamento.', 404);
        }

        return $disk->download($path, $attachment->original_name, [
            'Content-Type' => $attachment->mime_type,
        ]);
    }

    public function previewAttachment(Request $request, ChatAttachment $attachment, DocxPreviewService $docxPreview): JsonResponse
    {
        $message = $attachment->message()->with('conversation')->first();
        if (! $message || ! $message->conversation) {
            return $this->error('Anexo não encontrado.', 404);
        }

        $this->chatService->assertParticipant($message->conversation, $request->user());

        $fileName = strtolower((string) $attachment->original_name);
        $mimeType = strtolower((string) $attachment->mime_type);
        $path = (string) ($attachment->path ?? '');
        $isDocx = str_ends_with($fileName, '.docx')
            || str_contains($mimeType, 'officedocument.wordprocessingml.document')
            || str_ends_with(strtolower($path), '.docx');

        if (! $isDocx) {
            return $this->error('A pré-visualização estruturada de texto é exclusiva para documentos .docx.', 422);
        }

        $binary = null;
        if (str_starts_with($path, 'http://') || str_starts_with($path, 'https://')) {
            try {
                $contents = @file_get_contents($path);
                $binary = $contents !== false ? $contents : null;
            } catch (\Throwable) {
                $binary = null;
            }
        } else {
            $disk = Storage::disk($attachment->disk ?: 'local');
            if ($disk->exists($path)) {
                $binary = $disk->get($path);
            }
        }

        if ($binary === null) {
            return $this->error('Não foi possível carregar o ficheiro .docx para pré-visualização.', 404);
        }

        try {
            $parsed = $docxPreview->convertBinaryToHtml($binary);
        } catch (\Throwable $e) {
            return $this->error('Não foi possível processar o documento .docx: '.$e->getMessage(), 422);
        }

        return $this->success([
            'id' => $attachment->id,
            'name' => $attachment->original_name,
            'original_name' => $attachment->original_name,
            'mime_type' => $attachment->mime_type,
            'format' => 'docx',
            ...$parsed,
        ]);
    }
}
