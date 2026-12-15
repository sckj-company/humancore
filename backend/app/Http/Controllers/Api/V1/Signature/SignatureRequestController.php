<?php

namespace App\Http\Controllers\Api\V1\Signature;

use App\Http\Controllers\Api\V1\BaseController;
use App\Models\SignatureRequest;
use App\Scopes\TenantScope;
use App\Services\Signature\SignableRegistry;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use InvalidArgumentException;

class SignatureRequestController extends BaseController
{
    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'signable_type' => ['required', 'string', Rule::in(array_keys(SignableRegistry::TYPES))],
            'signable_id' => ['required', 'integer', 'min:1'],
        ]);

        $signableClass = SignableRegistry::resolveClass($validated['signable_type']);

        $items = SignatureRequest::query()
            ->where('signable_type', $signableClass)
            ->where('signable_id', $validated['signable_id'])
            ->latest('id')
            ->get()
            ->map(function (SignatureRequest $item): array {
                $item->syncExpirationState();

                return $this->serializeRequest($item);
            });

        return $this->success($items);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'signable_type' => ['required', 'string', Rule::in(array_keys(SignableRegistry::TYPES))],
            'signable_id' => ['required', 'integer', 'min:1'],
            'signer_name' => ['required', 'string', 'min:2', 'max:150'],
            'signer_role' => ['nullable', 'string', 'max:120'],
            'signature_slot' => ['nullable', 'string', Rule::in([
                SignatureRequest::SLOT_HR,
                SignatureRequest::SLOT_MANAGER,
                SignatureRequest::SLOT_EMPLOYER,
                SignatureRequest::SLOT_EMPLOYEE,
                SignatureRequest::SLOT_OTHER,
            ])],
            'expires_in_minutes' => ['nullable', 'integer', 'min:5', 'max:10080'],
        ]);

        try {
            $signable = SignableRegistry::findSignable($validated['signable_type'], (int) $validated['signable_id']);
        } catch (InvalidArgumentException|ModelNotFoundException) {
            return $this->error('Documento não encontrado para assinatura.', 404);
        }

        $descriptor = SignableRegistry::describe($validated['signable_type'], $signable);
        $plainToken = Str::random(64);
        $expiresMinutes = (int) ($validated['expires_in_minutes'] ?? 15);

        $signatureRequest = SignatureRequest::create([
            'tenant_id' => tenant_id() ?? $signable->getAttribute('tenant_id'),
            'requested_by' => $request->user()?->id,
            'signable_type' => $signable::class,
            'signable_id' => $signable->getKey(),
            'document_title' => $descriptor['title'],
            'document_summary' => $descriptor['summary'],
            'document_hash' => $descriptor['hash'],
            'signer_name' => trim($validated['signer_name']),
            'signer_role' => isset($validated['signer_role']) ? trim($validated['signer_role']) : null,
            'signature_slot' => $validated['signature_slot'] ?? null,
            'token_hash' => hash('sha256', $plainToken),
            'status' => SignatureRequest::STATUS_PENDING,
            'expires_at' => now()->addMinutes($expiresMinutes),
        ]);

        return $this->success([
            ...$this->serializeRequest($signatureRequest),
            'sign_token' => $plainToken,
            'sign_path' => '/hrms/sign/'.$plainToken,
        ], 'Pedido de assinatura criado com sucesso.', 201);
    }

    public function saved(): JsonResponse
    {
        $items = SignatureRequest::query()
            ->where('status', SignatureRequest::STATUS_SIGNED)
            ->whereNotNull('signature_image_path')
            ->latest('signed_at')
            ->latest('id')
            ->get();

        $seen = [];
        $unique = [];
        foreach ($items as $item) {
            if (! $item->signature_image_path || ! Storage::disk('local')->exists($item->signature_image_path)) {
                continue;
            }

            $key = mb_strtolower(trim($item->signer_name)).'|'.mb_strtolower(trim((string) $item->signer_role));
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $unique[] = $this->serializeRequest($item);

            if (count($unique) >= 20) {
                break;
            }
        }

        return $this->success($unique);
    }

    public function reuse(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'source_uuid' => ['required', 'uuid'],
            'signable_type' => ['required', 'string', Rule::in(array_keys(SignableRegistry::TYPES))],
            'signable_id' => ['required', 'integer', 'min:1'],
            'signer_name' => ['nullable', 'string', 'min:2', 'max:150'],
            'signer_role' => ['nullable', 'string', 'max:120'],
            'signature_slot' => ['nullable', 'string', Rule::in([
                SignatureRequest::SLOT_HR,
                SignatureRequest::SLOT_MANAGER,
                SignatureRequest::SLOT_EMPLOYER,
                SignatureRequest::SLOT_EMPLOYEE,
                SignatureRequest::SLOT_OTHER,
            ])],
        ]);

        $source = SignatureRequest::query()
            ->where('uuid', $validated['source_uuid'])
            ->where('status', SignatureRequest::STATUS_SIGNED)
            ->first();

        if (! $source || ! $source->signature_image_path || ! Storage::disk('local')->exists($source->signature_image_path)) {
            return $this->error('Assinatura guardada não encontrada.', 404);
        }

        try {
            $signable = SignableRegistry::findSignable($validated['signable_type'], (int) $validated['signable_id']);
        } catch (InvalidArgumentException|ModelNotFoundException) {
            return $this->error('Documento não encontrado para assinatura.', 404);
        }

        $bytes = Storage::disk('local')->get($source->signature_image_path);
        if ($bytes === null || $bytes === '') {
            return $this->error('Imagem da assinatura guardada indisponível.', 404);
        }

        $descriptor = SignableRegistry::describe($validated['signable_type'], $signable);
        $tenantId = tenant_id() ?? $signable->getAttribute('tenant_id');
        $newUuid = (string) Str::uuid();
        $newRelativePath = "signatures/{$tenantId}/{$newUuid}.png";
        Storage::disk('local')->put($newRelativePath, $bytes);

        $signerName = isset($validated['signer_name']) ? trim($validated['signer_name']) : $source->signer_name;
        $signerRole = array_key_exists('signer_role', $validated)
            ? ($validated['signer_role'] !== null ? trim($validated['signer_role']) : null)
            : $source->signer_role;

        $signatureRequest = SignatureRequest::create([
            'uuid' => $newUuid,
            'tenant_id' => $tenantId,
            'requested_by' => $request->user()?->id,
            'signable_type' => $signable::class,
            'signable_id' => $signable->getKey(),
            'document_title' => $descriptor['title'],
            'document_summary' => $descriptor['summary'],
            'document_hash' => $descriptor['hash'],
            'signer_name' => $signerName,
            'signer_role' => $signerRole,
            'signature_slot' => $validated['signature_slot'] ?? $source->signature_slot,
            'token_hash' => hash('sha256', Str::random(64)),
            'status' => SignatureRequest::STATUS_SIGNED,
            'signature_image_path' => $newRelativePath,
            'signed_ip' => $request->ip(),
            'signed_user_agent' => mb_substr((string) $request->userAgent(), 0, 500),
            'signed_at' => now(),
            'expires_at' => now(),
        ]);

        return $this->success($this->serializeRequest($signatureRequest), 'Assinatura reutilizada com sucesso.', 201);
    }

    public function show(string $uuid): JsonResponse
    {
        $signatureRequest = SignatureRequest::query()->where('uuid', $uuid)->first();

        if (! $signatureRequest) {
            return $this->error('Pedido de assinatura não encontrado.', 404);
        }

        $signatureRequest->syncExpirationState();

        return $this->success($this->serializeRequest($signatureRequest));
    }

    public function destroy(string $uuid): JsonResponse
    {
        $signatureRequest = SignatureRequest::query()->where('uuid', $uuid)->first();

        if (! $signatureRequest) {
            return $this->error('Pedido de assinatura não encontrado.', 404);
        }

        if ($signatureRequest->status === SignatureRequest::STATUS_SIGNED) {
            $path = $signatureRequest->signature_image_path;
            $signatureRequest->delete();

            if ($path && Storage::disk('local')->exists($path)) {
                $stillUsed = SignatureRequest::withoutGlobalScope(TenantScope::class)
                    ->where('signature_image_path', $path)
                    ->exists();
                if (! $stillUsed) {
                    Storage::disk('local')->delete($path);
                }
            }

            return $this->success(null, 'Assinatura eliminada com sucesso.');
        }

        $signatureRequest->update(['status' => SignatureRequest::STATUS_CANCELLED]);

        return $this->success($this->serializeRequest($signatureRequest), 'Pedido de assinatura cancelado.');
    }

    public function showPublic(string $token): JsonResponse
    {
        $signatureRequest = $this->findByToken($token);

        if (! $signatureRequest) {
            return $this->error('Link de assinatura inválido ou inexistente.', 404);
        }

        $signatureRequest->syncExpirationState();

        return $this->success([
            'uuid' => $signatureRequest->uuid,
            'document_title' => $signatureRequest->document_title,
            'document_summary' => $signatureRequest->document_summary ?? [],
            'document_hash' => $signatureRequest->document_hash,
            'signer_name' => $signatureRequest->signer_name,
            'signer_role' => $signatureRequest->signer_role,
            'signature_slot' => $signatureRequest->signature_slot,
            'signature_slot_label' => match ($signatureRequest->signature_slot) {
                SignatureRequest::SLOT_HR => 'RH / 人力资源部',
                SignatureRequest::SLOT_MANAGER => 'Gerente / 经理',
                SignatureRequest::SLOT_EMPLOYER => 'Responsável da empresa / 企业负责人',
                SignatureRequest::SLOT_EMPLOYEE => 'O Trabalhador / 员工',
                SignatureRequest::SLOT_OTHER => 'Outro Responsável / 其他负责人',
                default => null,
            },
            'tenant_name' => $signatureRequest->tenant?->name,
            'status' => $signatureRequest->status,
            'expires_at' => $signatureRequest->expires_at?->toIso8601String(),
            'signed_at' => $signatureRequest->signed_at?->toIso8601String(),
        ]);
    }

    public function submitPublic(Request $request, string $token): JsonResponse
    {
        $signatureRequest = $this->findByToken($token);

        if (! $signatureRequest) {
            return $this->error('Link de assinatura inválido ou inexistente.', 404);
        }

        $signatureRequest->syncExpirationState();

        if ($signatureRequest->status === SignatureRequest::STATUS_SIGNED) {
            return $this->error('Este documento já foi assinado.', 409);
        }

        if ($signatureRequest->status === SignatureRequest::STATUS_CANCELLED) {
            return $this->error('Este pedido de assinatura foi cancelado.', 410);
        }

        if ($signatureRequest->status === SignatureRequest::STATUS_EXPIRED || $signatureRequest->isExpired()) {
            return $this->error('Este link de assinatura expirou. Solicite um novo QR Code.', 410);
        }

        $validated = $request->validate([
            'signature_data' => ['required', 'string', 'max:700000'],
        ]);

        $raw = $validated['signature_data'];
        if (! str_starts_with($raw, 'data:image/png;base64,')) {
            return $this->error('Formato de assinatura inválido. Envie uma imagem PNG.', 422);
        }

        $binary = base64_decode(substr($raw, strlen('data:image/png;base64,')), true);
        if ($binary === false || strlen($binary) > 512 * 1024 || ! str_starts_with($binary, "\x89PNG\r\n\x1a\n")) {
            return $this->error('Imagem de assinatura inválida ou demasiado grande.', 422);
        }

        $relativePath = "signatures/{$signatureRequest->tenant_id}/{$signatureRequest->uuid}.png";
        Storage::disk('local')->put($relativePath, $binary);

        $signatureRequest->status = SignatureRequest::STATUS_SIGNED;
        $signatureRequest->signature_image_path = $relativePath;
        $signatureRequest->signed_ip = $request->ip();
        $signatureRequest->signed_user_agent = mb_substr((string) $request->userAgent(), 0, 500);
        $signatureRequest->signed_at = now();
        $signatureRequest->save();

        return $this->success([
            'uuid' => $signatureRequest->uuid,
            'status' => $signatureRequest->status,
            'signed_at' => $signatureRequest->signed_at?->toIso8601String(),
        ], 'Assinatura registada com sucesso.');
    }

    private function findByToken(string $token): ?SignatureRequest
    {
        if (strlen($token) < 32) {
            return null;
        }

        return SignatureRequest::withoutGlobalScope(TenantScope::class)
            ->with('tenant:id,name')
            ->where('token_hash', hash('sha256', $token))
            ->first();
    }

    /**
     * @return array<string, mixed>
     */
    private function serializeRequest(SignatureRequest $item): array
    {
        $dataUrl = null;
        if (
            $item->status === SignatureRequest::STATUS_SIGNED
            && $item->signature_image_path
            && Storage::disk('local')->exists($item->signature_image_path)
        ) {
            $bytes = Storage::disk('local')->get($item->signature_image_path);
            if ($bytes !== null) {
                $dataUrl = 'data:image/png;base64,'.base64_encode($bytes);
            }
        }

        return [
            'uuid' => $item->uuid,
            'signable_type' => array_search($item->signable_type, SignableRegistry::TYPES, true) ?: $item->signable_type,
            'signable_id' => $item->signable_id,
            'document_title' => $item->document_title,
            'document_summary' => $item->document_summary ?? [],
            'document_hash' => $item->document_hash,
            'signer_name' => $item->signer_name,
            'signer_role' => $item->signer_role,
            'signature_slot' => $item->signature_slot,
            'status' => $item->status,
            'signature_data_url' => $dataUrl,
            'signed_ip' => $item->signed_ip,
            'signed_at' => $item->signed_at?->toIso8601String(),
            'expires_at' => $item->expires_at?->toIso8601String(),
            'created_at' => $item->created_at?->toIso8601String(),
        ];
    }
}
