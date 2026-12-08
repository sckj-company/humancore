<?php

namespace Tests\Feature;

use App\Models\ChatAttachment;
use App\Models\ChatConversation;
use App\Models\Employee;
use App\Models\LeaveRequest;
use App\Models\LeaveType;
use App\Models\PayrollPeriod;
use App\Models\Tenant;
use App\Models\User;
use App\Models\UserTenantAccess;
use App\Services\CloudinaryService;
use App\Services\Tenant\TenantManager;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class ChatTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PermissionSeeder::class);
    }

    protected function createTenantWithUsers(int $count = 3): array
    {
        $tenant = Tenant::factory()->create();
        app(TenantManager::class)->set($tenant);

        $users = [];
        for ($i = 1; $i <= $count; $i++) {
            $user = User::factory()->create([
                'tenant_id' => $tenant->id,
                'name' => "Colega {$i}",
                'password' => Hash::make('password'),
                'email_verified_at' => now(),
                'is_active' => true,
            ]);
            $user->assignRole($i === 1 ? 'admin' : 'employee');
            $users[] = $user;
        }

        return [$tenant, $users];
    }

    public function test_direct_conversation_is_idempotent_for_same_colleagues(): void
    {
        [$tenant, $users] = $this->createTenantWithUsers(2);
        [$userA, $userB] = $users;

        $this->actingAs($userA, 'sanctum');

        $first = $this->postJson('/api/v1/chat/conversations', [
            'type' => 'direct',
            'user_id' => $userB->id,
        ])->assertCreated();

        $convId = $first->json('data.id');
        $this->assertSame('direct', $first->json('data.type'));
        $this->assertSame('Colega 2', $first->json('data.display_title'));

        $this->actingAs($userB, 'sanctum');

        $second = $this->postJson('/api/v1/chat/conversations', [
            'type' => 'direct',
            'user_id' => $userA->id,
        ])->assertCreated();

        $this->assertSame($convId, $second->json('data.id'));
    }

    public function test_group_conversation_and_adding_colleague_to_direct_promotes_to_group(): void
    {
        [$tenant, $users] = $this->createTenantWithUsers(3);
        [$userA, $userB, $userC] = $users;

        $this->actingAs($userA, 'sanctum');

        // Criar grupo explicitamente
        $groupResp = $this->postJson('/api/v1/chat/conversations', [
            'type' => 'group',
            'title' => 'Equipa de RH',
            'description' => 'Alinhamento diário',
            'participant_ids' => [$userB->id, $userC->id],
        ])->assertCreated();

        $this->assertSame('group', $groupResp->json('data.type'));
        $this->assertCount(3, $groupResp->json('data.participants'));

        // Criar chat direto A <-> B e depois adicionar C
        $directResp = $this->postJson('/api/v1/chat/conversations', [
            'type' => 'direct',
            'user_id' => $userB->id,
        ])->assertCreated();

        $directId = $directResp->json('data.id');

        $promoted = $this->postJson("/api/v1/chat/conversations/{$directId}/participants", [
            'user_ids' => [$userC->id],
            'group_title' => 'Trio Operações',
        ])->assertOk();

        $this->assertSame('group', $promoted->json('data.type'));
        $this->assertSame('Trio Operações', $promoted->json('data.title'));
        $this->assertCount(3, $promoted->json('data.participants'));
    }

    public function test_contextual_conversations_for_employee_payroll_and_leave_are_idempotent(): void
    {
        [$tenant, $users] = $this->createTenantWithUsers(2);
        [$userA, $userB] = $users;

        $employee = Employee::factory()->create([
            'tenant_id' => $tenant->id,
            'first_name' => 'Maria',
            'last_name' => 'Silva',
        ]);

        $payrollPeriod = PayrollPeriod::create([
            'tenant_id' => $tenant->id,
            'name' => 'Folha Dezembro 2026',
            'period_type' => 'monthly',
            'period_start' => '2026-12-01',
            'period_end' => '2026-12-31',
            'status' => 'open',
        ]);

        $leaveType = LeaveType::create([
            'tenant_id' => $tenant->id,
            'name' => 'Férias',
            'code' => 'vacation',
            'category' => 'vacation',
            'days_per_year' => 22,
            'is_paid' => true,
            'is_active' => true,
        ]);

        $leave = LeaveRequest::create([
            'tenant_id' => $tenant->id,
            'employee_id' => $employee->id,
            'leave_type_id' => $leaveType->id,
            'occurrence_type' => 'vacation',
            'start_date' => '2026-12-10',
            'end_date' => '2026-12-12',
            'total_days' => 3,
            'status' => 'pending',
        ]);

        $this->actingAs($userA, 'sanctum');

        $empChat1 = $this->postJson('/api/v1/chat/conversations/contextual', [
            'context_type' => 'employee',
            'context_id' => $employee->id,
            'context_url' => "/employees/{$employee->id}",
            'participant_ids' => [$userB->id],
        ])->assertOk();

        $empChat2 = $this->postJson('/api/v1/chat/conversations/contextual', [
            'context_type' => 'employee',
            'context_id' => $employee->id,
        ])->assertOk();

        $this->assertSame($empChat1->json('data.id'), $empChat2->json('data.id'));
        $this->assertSame('contextual', $empChat1->json('data.type'));

        $this->postJson('/api/v1/chat/conversations/contextual', [
            'context_type' => 'payroll_period',
            'context_id' => $payrollPeriod->id,
        ])->assertOk()->assertJsonPath('data.context_type', 'payroll_period');

        $this->postJson('/api/v1/chat/conversations/contextual', [
            'context_type' => 'leave_request',
            'context_id' => $leave->id,
        ])->assertOk()->assertJsonPath('data.context_type', 'leave_request');
    }

    public function test_send_emoji_and_file_attachments_and_mark_messages_as_read(): void
    {
        [$tenant, $users] = $this->createTenantWithUsers(3);
        [$userA, $userB, $outsiderParticipant] = $users;

        $this->actingAs($userA, 'sanctum');

        $convResp = $this->postJson('/api/v1/chat/conversations', [
            'type' => 'direct',
            'user_id' => $userB->id,
        ])->assertCreated();

        $convId = $convResp->json('data.id');
        $expectedFolder = "humancore/tenants/{$tenant->id}/chat/{$convId}";

        $cloudinaryMock = $this->mock(CloudinaryService::class);
        $cloudinaryMock->shouldReceive('upload')
            ->twice()
            ->withArgs(fn ($file, string $folder, string $resourceType) => $folder === $expectedFolder && $resourceType === 'auto')
            ->andReturn(
                [
                    'url' => 'https://res.cloudinary.com/demo/image/upload/v1/comprovativo.png',
                    'public_id' => 'comprovativo',
                    'resource_type' => 'image',
                    'bytes' => 2048,
                    'format' => 'png',
                ],
                [
                    'url' => 'https://res.cloudinary.com/demo/raw/upload/v1/contrato.pdf',
                    'public_id' => 'contrato.pdf',
                    'resource_type' => 'raw',
                    'bytes' => 122880,
                    'format' => 'pdf',
                ],
            );

        $image = UploadedFile::fake()->image('comprovativo.png', 200, 200);
        $pdf = UploadedFile::fake()->create('contrato.pdf', 120, 'application/pdf');

        $sendResp = $this->post("/api/v1/chat/conversations/{$convId}/messages", [
            'body' => 'Bom dia! Seguem os ficheiros 👍📄🚀',
            'files' => [$image, $pdf],
        ], ['Accept' => 'application/json'])->assertCreated();

        $msgId = $sendResp->json('data.id');
        $this->assertSame('Bom dia! Seguem os ficheiros 👍📄🚀', $sendResp->json('data.body'));
        $this->assertCount(2, $sendResp->json('data.attachments'));
        $this->assertSame('https://res.cloudinary.com/demo/image/upload/v1/comprovativo.png', $sendResp->json('data.attachments.0.url'));
        $this->assertSame('https://res.cloudinary.com/demo/raw/upload/v1/contrato.pdf', $sendResp->json('data.attachments.1.url'));

        $attachment = ChatAttachment::query()->orderBy('id')->firstOrFail();
        $this->assertSame('cloudinary', $attachment->disk);
        $this->assertSame('https://res.cloudinary.com/demo/image/upload/v1/comprovativo.png', $attachment->path);

        // User B vê 1 mensagem não lida
        $this->actingAs($userB, 'sanctum');

        $this->getJson('/api/v1/chat/unread-count')
            ->assertOk()
            ->assertJsonPath('data.unread', 1);

        // User B descarrega o anexo (redirect para Cloudinary com fl_attachment)
        $this->get("/api/v1/chat/attachments/{$attachment->id}/download")
            ->assertRedirect('https://res.cloudinary.com/demo/image/upload/fl_attachment:comprovativo/v1/comprovativo.png');

        // User B visualiza inline (redirect direto sem fl_attachment)
        $this->get("/api/v1/chat/attachments/{$attachment->id}/download?inline=1")
            ->assertRedirect('https://res.cloudinary.com/demo/image/upload/v1/comprovativo.png');

        // User B marca como visualizada
        $this->postJson("/api/v1/chat/conversations/{$convId}/read", [
            'message_id' => $msgId,
        ])->assertOk()
            ->assertJsonPath('data.last_read_message_id', $msgId);

        $this->getJson('/api/v1/chat/unread-count')
            ->assertOk()
            ->assertJsonPath('data.unread', 0);

        // User A consulta mensagens e vê que User B visualizou até $msgId
        $this->actingAs($userA, 'sanctum');
        $messagesResp = $this->getJson("/api/v1/chat/conversations/{$convId}/messages")
            ->assertOk();

        $participants = collect($messagesResp->json('data.participants'));
        $participantB = $participants->firstWhere('user_id', $userB->id);
        $this->assertSame($msgId, $participantB['last_read_message_id']);
        $this->assertNotNull($participantB['last_read_at']);

        // Sincronização incremental after_id
        $this->getJson("/api/v1/chat/conversations/{$convId}/messages?after_id={$msgId}")
            ->assertOk()
            ->assertJsonCount(0, 'data.messages');

        // Colega fora da conversa não pode aceder
        $this->actingAs($outsiderParticipant, 'sanctum');
        $this->getJson("/api/v1/chat/conversations/{$convId}/messages")->assertForbidden();
        $this->getJson("/api/v1/chat/attachments/{$attachment->id}/download")->assertForbidden();
    }

    public function test_tenant_isolation_prevents_cross_tenant_chat_access(): void
    {
        [$tenantA, $usersA] = $this->createTenantWithUsers(2);
        [$userA1, $userA2] = $usersA;

        $this->actingAs($userA1, 'sanctum');
        $convResp = $this->postJson('/api/v1/chat/conversations', [
            'type' => 'direct',
            'user_id' => $userA2->id,
        ])->assertCreated();
        $convId = $convResp->json('data.id');

        [$tenantB, $usersB] = $this->createTenantWithUsers(1);
        [$userB1] = $usersB;

        app(TenantManager::class)->set($tenantB);
        $this->actingAs($userB1, 'sanctum');

        $this->getJson('/api/v1/chat/conversations')
            ->assertOk()
            ->assertJsonCount(0, 'data');

        $this->postJson('/api/v1/chat/conversations', [
            'type' => 'direct',
            'user_id' => $userA1->id,
        ])->assertUnprocessable();

        // Mesmo tentando acessar por ID da conversa do Tenant A sem participar
        $this->getJson("/api/v1/chat/conversations/{$convId}")->assertForbidden();
    }

    public function test_users_receive_and_read_messages_in_realtime_even_with_different_selected_companies(): void
    {
        [$tenant1, $users1] = $this->createTenantWithUsers(2);
        [$userA, $userB] = $users1;
        $tenant2 = Tenant::factory()->create();

        UserTenantAccess::query()->create([
            'user_id' => $userB->id,
            'tenant_id' => $tenant2->id,
            'is_active' => true,
        ]);

        // User A está com a Empresa 1 selecionada e envia mensagem
        $this->actingAs($userA, 'sanctum');
        $convResp = $this->withHeaders(['X-Tenant-ID' => (string) $tenant1->id])
            ->postJson('/api/v1/chat/conversations', [
                'type' => 'direct',
                'user_id' => $userB->id,
            ])->assertCreated();

        $convId = $convResp->json('data.id');

        $msgResp = $this->withHeaders(['X-Tenant-ID' => (string) $tenant1->id])
            ->postJson("/api/v1/chat/conversations/{$convId}/messages", [
                'body' => 'Olá colega, estou na empresa 1!',
            ])->assertCreated();

        $msgId = $msgResp->json('data.id');

        // User B está com a Empresa 2 selecionada e recebe normalmente em tempo real
        $this->actingAs($userB, 'sanctum');
        $headersB = ['X-Tenant-ID' => (string) $tenant2->id];

        $this->withHeaders($headersB)
            ->getJson('/api/v1/chat/unread-count')
            ->assertOk()
            ->assertJsonPath('data.unread', 1);

        $this->withHeaders($headersB)
            ->getJson('/api/v1/chat/conversations')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $convId);

        $this->withHeaders($headersB)
            ->getJson("/api/v1/chat/conversations/{$convId}/messages?after_id=0")
            ->assertOk()
            ->assertJsonCount(1, 'data.messages')
            ->assertJsonPath('data.messages.0.body', 'Olá colega, estou na empresa 1!');

        // User B marca como lida estando na Empresa 2
        $this->withHeaders($headersB)
            ->postJson("/api/v1/chat/conversations/{$convId}/read", ['message_id' => $msgId])
            ->assertOk()
            ->assertJsonPath('data.last_read_message_id', $msgId);

        // Abrir conversa direta novamente a partir da Empresa 2 reutiliza o mesmo ID
        $reopened = $this->withHeaders($headersB)
            ->postJson('/api/v1/chat/conversations', [
                'type' => 'direct',
                'user_id' => $userA->id,
            ])->assertCreated();
        $this->assertSame($convId, $reopened->json('data.id'));

        // User A (na Empresa 1) vê imediatamente que User B visualizou
        $this->actingAs($userA, 'sanctum');
        $aMessages = $this->withHeaders(['X-Tenant-ID' => (string) $tenant1->id])
            ->getJson("/api/v1/chat/conversations/{$convId}/messages")
            ->assertOk();

        $participantB = collect($aMessages->json('data.participants'))->firstWhere('user_id', $userB->id);
        $this->assertSame($msgId, $participantB['last_read_message_id']);
    }
}
