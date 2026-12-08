<?php

namespace App\Services\Chat;

use App\Events\Chat\ChatConversationRead;
use App\Events\Chat\ChatMessageSent;
use App\Events\Chat\ChatParticipantsAdded;
use App\Models\Candidate;
use App\Models\ChatAttachment;
use App\Models\ChatConversation;
use App\Models\ChatMessage;
use App\Models\ChatParticipant;
use App\Models\Department;
use App\Models\Employee;
use App\Models\EmployeeDocument;
use App\Models\JobOpening;
use App\Models\LeaveRequest;
use App\Models\PayrollPeriod;
use App\Models\User;
use App\Services\CloudinaryService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

class ChatService
{
    public function __construct(private readonly CloudinaryService $cloudinary) {}

    /**
     * Retorna os IDs de empresas acessíveis para o utilizador ou null se for super-admin global.
     *
     * @return array<int, int>|null
     */
    public function accessibleTenantIdsFor(User $user): ?array
    {
        if ($user->hasRole('super-admin')) {
            return null;
        }

        $ids = $user->accessibleTenants()
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();

        if ($user->tenant_id) {
            $ids[] = (int) $user->tenant_id;
        }

        return array_values(array_unique(array_filter($ids, fn ($id) => $id > 0)));
    }

    /**
     * Lista colegas ativos que partilham pelo menos uma empresa acessível com o utilizador autenticado.
     */
    public function listColleagues(User $currentUser, ?string $search = null, bool $includeSelf = false): Collection
    {
        $accessibleTenantIds = $this->accessibleTenantIdsFor($currentUser);

        $query = User::query()
            ->select(['users.id', 'users.name', 'users.email', 'users.employee_id', 'users.tenant_id'])
            ->with([
                'employee:id,first_name,last_name,avatar,position_id,department_id',
                'employee.position:id,name',
                'employee.department:id,name',
            ])
            ->where('users.is_active', true);

        if ($accessibleTenantIds !== null) {
            if (empty($accessibleTenantIds)) {
                return collect();
            }

            $query->where(function ($q) use ($accessibleTenantIds) {
                $q->whereIn('users.tenant_id', $accessibleTenantIds)
                    ->orWhereHas('tenantAccesses', function ($accessQuery) use ($accessibleTenantIds) {
                        $accessQuery->whereIn('tenant_id', $accessibleTenantIds)
                            ->where('is_active', true);
                    });
            });
        }

        if (! $includeSelf) {
            $query->where('users.id', '!=', $currentUser->id);
        }

        if ($search !== null && trim($search) !== '') {
            $term = '%'.trim($search).'%';
            $query->where(function ($q) use ($term) {
                $q->where('users.name', 'like', $term)
                    ->orWhere('users.email', 'like', $term);
            });
        }

        return $query->orderBy('users.name')->limit(100)->get();
    }

    /**
     * Valida e retorna os IDs de utilizadores ativos acessíveis pelo utilizador ator.
     *
     * @param  array<int, int|string>  $userIds
     * @return array<int, int>
     */
    public function resolveAccessibleUserIds(User $actor, array $userIds): array
    {
        $cleanIds = collect($userIds)
            ->map(fn ($id) => (int) $id)
            ->filter(fn ($id) => $id > 0)
            ->unique()
            ->values()
            ->all();

        if (empty($cleanIds)) {
            return [];
        }

        $accessibleTenantIds = $this->accessibleTenantIdsFor($actor);

        $query = User::query()
            ->whereIn('id', $cleanIds)
            ->where('is_active', true);

        if ($accessibleTenantIds !== null) {
            if (empty($accessibleTenantIds)) {
                throw ValidationException::withMessages([
                    'participant_ids' => ['Sem empresas acessíveis para adicionar colegas.'],
                ]);
            }

            $query->where(function ($q) use ($accessibleTenantIds) {
                $q->whereIn('tenant_id', $accessibleTenantIds)
                    ->orWhereHas('tenantAccesses', function ($accessQuery) use ($accessibleTenantIds) {
                        $accessQuery->whereIn('tenant_id', $accessibleTenantIds)
                            ->where('is_active', true);
                    });
            });
        }

        $validIds = $query->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();

        if (count($validIds) !== count($cleanIds)) {
            throw ValidationException::withMessages([
                'participant_ids' => ['Um ou mais colegas selecionados não pertencem às suas empresas ou estão inativos.'],
            ]);
        }

        return $validIds;
    }

    public function createOrOpenDirect(User $creator, int $targetUserId, ?int $tenantId = null): ChatConversation
    {
        if ($targetUserId === (int) $creator->id) {
            throw ValidationException::withMessages([
                'user_id' => ['Selecione outro colega para iniciar uma conversa direta.'],
            ]);
        }

        $this->resolveAccessibleUserIds($creator, [$targetUserId]);

        $ids = [(int) $creator->id, $targetUserId];
        sort($ids);
        $directKey = implode(':', $ids);

        return DB::transaction(function () use ($creator, $targetUserId, $directKey, $tenantId) {
            $existing = ChatConversation::query()
                ->where('direct_key', $directKey)
                ->first();

            if ($existing) {
                return $this->loadConversation($existing);
            }

            $conversation = ChatConversation::create([
                'tenant_id' => $tenantId,
                'type' => ChatConversation::TYPE_DIRECT,
                'direct_key' => $directKey,
                'created_by' => $creator->id,
            ]);

            $now = now();
            ChatParticipant::create([
                'conversation_id' => $conversation->id,
                'user_id' => $creator->id,
                'role' => ChatParticipant::ROLE_OWNER,
                'added_by' => $creator->id,
                'joined_at' => $now,
            ]);

            ChatParticipant::create([
                'conversation_id' => $conversation->id,
                'user_id' => $targetUserId,
                'role' => ChatParticipant::ROLE_MEMBER,
                'added_by' => $creator->id,
                'joined_at' => $now,
            ]);

            return $this->loadConversation($conversation);
        });
    }

    /**
     * @param  array<int, int|string>  $participantIds
     */
    public function createGroup(User $creator, string $title, array $participantIds, ?string $description = null, ?int $tenantId = null): ChatConversation
    {
        $validParticipantIds = collect($this->resolveAccessibleUserIds($creator, $participantIds))
            ->reject(fn ($id) => $id === (int) $creator->id)
            ->values()
            ->all();

        if (empty($validParticipantIds)) {
            throw ValidationException::withMessages([
                'participant_ids' => ['Selecione pelo menos um colega para criar um grupo.'],
            ]);
        }

        return DB::transaction(function () use ($creator, $title, $validParticipantIds, $description, $tenantId) {
            $now = now();
            $conversation = ChatConversation::create([
                'tenant_id' => $tenantId,
                'type' => ChatConversation::TYPE_GROUP,
                'title' => trim($title),
                'description' => $description ? trim($description) : null,
                'created_by' => $creator->id,
                'last_message_at' => $now,
            ]);

            ChatParticipant::create([
                'conversation_id' => $conversation->id,
                'user_id' => $creator->id,
                'role' => ChatParticipant::ROLE_OWNER,
                'added_by' => $creator->id,
                'joined_at' => $now,
            ]);

            foreach ($validParticipantIds as $userId) {
                ChatParticipant::create([
                    'conversation_id' => $conversation->id,
                    'user_id' => $userId,
                    'role' => ChatParticipant::ROLE_MEMBER,
                    'added_by' => $creator->id,
                    'joined_at' => $now,
                ]);
            }

            $systemMsg = $this->createSystemMessage(
                $conversation,
                $creator,
                sprintf('%s criou o grupo "%s".', $creator->name, $conversation->title),
                ['event' => 'group_created']
            );

            $conversation->participants()
                ->where('user_id', $creator->id)
                ->update([
                    'last_read_message_id' => $systemMsg->id,
                    'last_read_at' => $now,
                ]);

            return $this->loadConversation($conversation);
        });
    }

    /**
     * @param  array<int, int|string>  $participantIds
     */
    public function createOrOpenContextual(
        int $tenantId,
        User $creator,
        string $contextType,
        int $contextId,
        ?string $contextLabel = null,
        ?string $contextUrl = null,
        array $participantIds = [],
    ): ChatConversation {
        if (! $creator->canAccessTenant($tenantId)) {
            throw new AccessDeniedHttpException('Sem permissão para aceder à empresa solicitada.');
        }

        $resolvedLabel = $this->verifyAndResolveContextLabel($tenantId, $contextType, $contextId, $contextLabel);
        $validParticipantIds = $this->resolveAccessibleUserIds($creator, $participantIds);

        return DB::transaction(function () use ($tenantId, $creator, $contextType, $contextId, $resolvedLabel, $contextUrl, $validParticipantIds) {
            $now = now();

            $conversation = ChatConversation::query()
                ->where('tenant_id', $tenantId)
                ->where('context_type', $contextType)
                ->where('context_id', $contextId)
                ->first();

            $isNew = false;

            if (! $conversation) {
                $isNew = true;
                $conversation = ChatConversation::create([
                    'tenant_id' => $tenantId,
                    'type' => ChatConversation::TYPE_CONTEXTUAL,
                    'title' => $resolvedLabel,
                    'context_type' => $contextType,
                    'context_id' => $contextId,
                    'context_label' => $resolvedLabel,
                    'context_url' => $contextUrl,
                    'created_by' => $creator->id,
                    'last_message_at' => $now,
                ]);
            } elseif ($contextUrl && ! $conversation->context_url) {
                $conversation->update(['context_url' => $contextUrl]);
            }

            $existingUserIds = $conversation->participants()->pluck('user_id')->map(fn ($id) => (int) $id)->all();
            $toAdd = collect(array_merge([(int) $creator->id], $validParticipantIds))
                ->unique()
                ->reject(fn ($id) => in_array($id, $existingUserIds, true))
                ->values()
                ->all();

            foreach ($toAdd as $userId) {
                ChatParticipant::create([
                    'conversation_id' => $conversation->id,
                    'user_id' => $userId,
                    'role' => ($isNew && $userId === (int) $creator->id)
                        ? ChatParticipant::ROLE_OWNER
                        : ChatParticipant::ROLE_MEMBER,
                    'added_by' => $creator->id,
                    'joined_at' => $now,
                ]);
            }

            if ($isNew) {
                $systemMsg = $this->createSystemMessage(
                    $conversation,
                    $creator,
                    sprintf('%s iniciou uma conversa sobre %s.', $creator->name, $resolvedLabel),
                    ['event' => 'contextual_created', 'context_type' => $contextType, 'context_id' => $contextId]
                );

                $conversation->participants()
                    ->where('user_id', $creator->id)
                    ->update([
                        'last_read_message_id' => $systemMsg->id,
                        'last_read_at' => $now,
                    ]);
            } elseif (! empty($toAdd)) {
                $addedNames = User::query()->whereIn('id', $toAdd)->pluck('name')->implode(', ');
                if ($addedNames !== '') {
                    $this->createSystemMessage(
                        $conversation,
                        $creator,
                        sprintf('%s entrou na conversa.', $addedNames),
                        ['event' => 'participants_added', 'added_user_ids' => $toAdd]
                    );
                }
            }

            return $this->loadConversation($conversation);
        });
    }

    /**
     * @param  array<int, int|string>  $userIds
     */
    public function addParticipants(
        ChatConversation $conversation,
        User $actor,
        array $userIds,
        ?string $groupTitle = null,
    ): ChatConversation {
        $this->assertParticipant($conversation, $actor);

        $validUserIds = $this->resolveAccessibleUserIds($actor, $userIds);

        return DB::transaction(function () use ($conversation, $actor, $validUserIds, $groupTitle) {
            $existingIds = $conversation->participants()
                ->pluck('user_id')
                ->map(fn ($id) => (int) $id)
                ->all();

            $newIds = collect($validUserIds)
                ->reject(fn ($id) => in_array($id, $existingIds, true))
                ->values()
                ->all();

            if (empty($newIds)) {
                throw ValidationException::withMessages([
                    'user_ids' => ['Os colegas selecionados já participam desta conversa.'],
                ]);
            }

            $wasDirect = $conversation->type === ChatConversation::TYPE_DIRECT;
            $now = now();

            foreach ($newIds as $userId) {
                ChatParticipant::create([
                    'conversation_id' => $conversation->id,
                    'user_id' => $userId,
                    'role' => ChatParticipant::ROLE_MEMBER,
                    'added_by' => $actor->id,
                    'joined_at' => $now,
                ]);
            }

            if ($wasDirect) {
                $allNames = User::query()
                    ->whereIn('id', array_merge($existingIds, $newIds))
                    ->orderBy('name')
                    ->pluck('name')
                    ->take(4)
                    ->implode(', ');

                $conversation->update([
                    'type' => ChatConversation::TYPE_GROUP,
                    'direct_key' => null,
                    'title' => ($groupTitle && trim($groupTitle) !== '') ? trim($groupTitle) : $allNames,
                ]);
            }

            $addedNames = User::query()->whereIn('id', $newIds)->pluck('name')->implode(', ');
            $body = $wasDirect
                ? sprintf('%s adicionou %s e converteu a conversa em grupo.', $actor->name, $addedNames)
                : sprintf('%s adicionou %s à conversa.', $actor->name, $addedNames);

            $this->createSystemMessage($conversation, $actor, $body, [
                'event' => 'participants_added',
                'added_user_ids' => $newIds,
                'promoted_to_group' => $wasDirect,
            ]);

            event(new ChatParticipantsAdded($conversation->fresh(), $actor, $newIds));

            return $this->loadConversation($conversation->fresh());
        });
    }

    public function removeParticipant(ChatConversation $conversation, User $actor, int $targetUserId): ChatConversation
    {
        $actorParticipant = $this->assertParticipant($conversation, $actor);

        if ($conversation->type === ChatConversation::TYPE_DIRECT) {
            throw ValidationException::withMessages([
                'conversation' => ['Não é possível remover participantes de uma conversa direta.'],
            ]);
        }

        $isSelf = (int) $actor->id === $targetUserId;
        $canManage = $actorParticipant->role === ChatParticipant::ROLE_OWNER
            || $actor->hasRole('admin')
            || $actor->hasRole('super-admin');

        if (! $isSelf && ! $canManage) {
            throw new AccessDeniedHttpException('Apenas o criador ou administrador pode remover outros participantes.');
        }

        $targetParticipant = $conversation->participants()
            ->where('user_id', $targetUserId)
            ->first();

        if (! $targetParticipant) {
            throw new NotFoundHttpException('Participante não encontrado nesta conversa.');
        }

        return DB::transaction(function () use ($conversation, $actor, $targetParticipant, $isSelf) {
            $targetName = $targetParticipant->user?->name ?? 'Colega';
            $targetParticipant->delete();

            $body = $isSelf
                ? sprintf('%s saiu da conversa.', $targetName)
                : sprintf('%s removeu %s da conversa.', $actor->name, $targetName);

            $this->createSystemMessage($conversation, $actor, $body, [
                'event' => 'participant_removed',
                'removed_user_id' => $targetParticipant->user_id,
            ]);

            return $this->loadConversation($conversation->fresh());
        });
    }

    /**
     * @param  array<int, UploadedFile>  $files
     */
    public function sendMessage(ChatConversation $conversation, User $sender, ?string $body, array $files = []): ChatMessage
    {
        $participant = $this->assertParticipant($conversation, $sender);

        $trimmedBody = $body !== null ? trim($body) : null;
        if (($trimmedBody === null || $trimmedBody === '') && empty($files)) {
            throw ValidationException::withMessages([
                'body' => ['Escreva uma mensagem ou anexe pelo menos um ficheiro.'],
            ]);
        }

        $uploadedItems = [];
        $folderTenant = $conversation->tenant_id ?: 'global';
        $folder = sprintf('humancore/tenants/%s/chat/%d', $folderTenant, $conversation->id);

        try {
            foreach ($files as $file) {
                if (! $file instanceof UploadedFile) {
                    continue;
                }

                $mime = (string) ($file->getMimeType() ?: $file->getClientMimeType() ?: 'application/octet-stream');
                $isImage = str_starts_with($mime, 'image/');
                $uploadResult = $this->cloudinary->upload($file, $folder, 'auto');

                $uploadedItems[] = [
                    'url' => $uploadResult['url'],
                    'original_name' => $file->getClientOriginalName(),
                    'mime_type' => $mime,
                    'size' => (int) ($uploadResult['bytes'] ?? $file->getSize() ?: 0),
                    'is_image' => $isImage,
                ];
            }

            return DB::transaction(function () use ($conversation, $sender, $participant, $trimmedBody, $uploadedItems) {
                $now = now();

                $message = ChatMessage::create([
                    'tenant_id' => $conversation->tenant_id,
                    'conversation_id' => $conversation->id,
                    'sender_id' => $sender->id,
                    'type' => ChatMessage::TYPE_TEXT,
                    'body' => $trimmedBody !== '' ? $trimmedBody : null,
                ]);

                foreach ($uploadedItems as $item) {
                    ChatAttachment::create([
                        'tenant_id' => $conversation->tenant_id,
                        'message_id' => $message->id,
                        'disk' => 'cloudinary',
                        'path' => $item['url'],
                        'original_name' => $item['original_name'],
                        'mime_type' => $item['mime_type'],
                        'size' => $item['size'],
                        'is_image' => $item['is_image'],
                    ]);
                }

                $conversation->update(['last_message_at' => $now]);

                if ((int) ($participant->last_read_message_id ?? 0) < $message->id) {
                    $participant->update([
                        'last_read_message_id' => $message->id,
                        'last_read_at' => $now,
                    ]);
                }

                $message->load(['sender:id,name,email,employee_id', 'sender.employee:id,avatar', 'attachments']);

                event(new ChatMessageSent($message));

                return $message;
            });
        } catch (\Throwable $e) {
            foreach ($uploadedItems as $item) {
                $this->cloudinary->delete($item['url']);
            }
            throw $e;
        }
    }

    public function markAsRead(ChatConversation $conversation, User $user, ?int $messageId = null): ChatParticipant
    {
        $participant = $this->assertParticipant($conversation, $user);

        $targetMessageId = $messageId;
        if ($targetMessageId !== null) {
            $belongs = $conversation->messages()->where('id', $targetMessageId)->exists();
            if (! $belongs) {
                $targetMessageId = null;
            }
        }

        if ($targetMessageId === null) {
            $targetMessageId = $conversation->messages()->max('id');
        }

        if ($targetMessageId !== null && (int) ($participant->last_read_message_id ?? 0) < (int) $targetMessageId) {
            $participant->update([
                'last_read_message_id' => (int) $targetMessageId,
                'last_read_at' => now(),
            ]);

            event(new ChatConversationRead($conversation, $user, (int) $targetMessageId));
        }

        return $participant->fresh();
    }

    public function unreadCountForConversation(ChatConversation $conversation, User $user): int
    {
        $participant = $conversation->participants->firstWhere('user_id', $user->id);
        if (! $participant) {
            return 0;
        }

        $lastReadId = (int) ($participant->last_read_message_id ?? 0);

        return $conversation->messages()
            ->where('id', '>', $lastReadId)
            ->where(function ($q) use ($user) {
                $q->whereNull('sender_id')
                    ->orWhere('sender_id', '!=', $user->id);
            })
            ->count();
    }

    public function unreadCountForUser(User $user): int
    {
        $total = DB::table('chat_messages as m')
            ->join('chat_participants as p', 'p.conversation_id', '=', 'm.conversation_id')
            ->where('p.user_id', $user->id)
            ->where(function ($q) {
                $q->whereNull('p.last_read_message_id')
                    ->orWhereColumn('m.id', '>', 'p.last_read_message_id');
            })
            ->where(function ($q) use ($user) {
                $q->whereNull('m.sender_id')
                    ->orWhere('m.sender_id', '!=', $user->id);
            })
            ->count();

        return (int) $total;
    }

    public function assertParticipant(ChatConversation $conversation, User $user): ChatParticipant
    {
        $participant = $conversation->participants()
            ->where('user_id', $user->id)
            ->first();

        if (! $participant) {
            throw new AccessDeniedHttpException('Você não participa desta conversa.');
        }

        return $participant;
    }

    public function loadConversation(ChatConversation $conversation): ChatConversation
    {
        return $conversation->load([
            'tenant:id,name',
            'participants.user:id,name,email,employee_id',
            'participants.user.employee:id,avatar,position_id',
            'participants.user.employee.position:id,name',
            'latestMessage.sender:id,name,email',
            'latestMessage.attachments',
        ]);
    }

    private function createSystemMessage(ChatConversation $conversation, User $actor, string $body, array $metadata = []): ChatMessage
    {
        $now = now();
        $message = ChatMessage::create([
            'tenant_id' => $conversation->tenant_id,
            'conversation_id' => $conversation->id,
            'sender_id' => $actor->id,
            'type' => ChatMessage::TYPE_SYSTEM,
            'body' => $body,
            'metadata' => $metadata,
        ]);

        $conversation->update(['last_message_at' => $now]);

        return $message;
    }

    private function verifyAndResolveContextLabel(int $tenantId, string $contextType, int $contextId, ?string $fallbackLabel): string
    {
        $entityLabel = match ($contextType) {
            'employee' => Employee::query()->where('tenant_id', $tenantId)->find($contextId)?->full_name,
            'payroll_period' => PayrollPeriod::query()->where('tenant_id', $tenantId)->find($contextId)?->name,
            'leave_request' => ($leave = LeaveRequest::query()->where('tenant_id', $tenantId)->with('employee:id,first_name,last_name')->find($contextId))
                ? ('Pedido de Férias/Ausência #'.$leave->id.($leave->employee ? ' — '.$leave->employee->full_name : ''))
                : null,
            'department' => Department::query()->where('tenant_id', $tenantId)->find($contextId)?->name,
            'job_opening' => JobOpening::query()->where('tenant_id', $tenantId)->find($contextId)?->title,
            'candidate' => Candidate::query()->where('tenant_id', $tenantId)->find($contextId)?->name,
            'employee_document' => EmployeeDocument::query()->where('tenant_id', $tenantId)->find($contextId)?->name,
            default => null,
        };

        if ($entityLabel === null) {
            throw ValidationException::withMessages([
                'context_id' => ['O registo contextual selecionado não foi encontrado na empresa ativa.'],
            ]);
        }

        $trimmedFallback = $fallbackLabel !== null ? trim($fallbackLabel) : '';

        return $trimmedFallback !== '' ? $trimmedFallback : (string) $entityLabel;
    }
}
