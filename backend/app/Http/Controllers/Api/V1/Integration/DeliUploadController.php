<?php

namespace App\Http\Controllers\Api\V1\Integration;

use App\Http\Controllers\Controller;
use App\Models\BiometricDevice;
use App\Scopes\TenantScope;
use App\Services\Biometric\DeliSyncService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class DeliUploadController extends Controller
{
    public function __construct(
        private readonly DeliSyncService $syncService,
    ) {}

    /**
     * Endpoint PUSH oficial para o relógio Deli ES172.
     * POST /api/v1/integrations/deli/upload/{token}
     */
    public function upload(Request $request, string $token): JsonResponse
    {
        $rawBody = trim($request->getContent());
        if ($rawBody === '') {
            $body = [];
        } else {
            $decoded = json_decode($rawBody, true);
            if (json_last_error() !== JSON_ERROR_NONE || ! is_array($decoded)) {
                return response()->json(['error' => 'JSON inválido'], 400);
            }
            $body = $decoded;
        }

        /** @var BiometricDevice|null $device */
        $device = BiometricDevice::query()
            ->withoutGlobalScope(TenantScope::class)
            ->with('tenant')
            ->where('upload_token', $token)
            ->where('is_active', true)
            ->first();

        if (! $device) {
            return response()->json(['error' => 'Not found'], 404);
        }

        if ($device->tenant) {
            app()->instance('currentTenant', $device->tenant);
        }

        // 1) Handshake oficial: o relógio envia {} e pergunta de onde deve começar.
        if ($body === []) {
            $device->update([
                'last_seen_at' => now(),
                'last_error' => null,
            ]);

            if ($device->push_cursor !== null) {
                return response()->json(['next_upload_pos' => (int) $device->push_cursor]);
            }

            return response()->json((object) []);
        }

        // 2) Lote periódico de marcações.
        if (! array_key_exists('logs', $body) || ! array_key_exists('next_pos', $body) || ! is_array($body['logs'])) {
            return response()->json(['error' => 'Esperado start_pos, next_pos e logs'], 422);
        }

        $startPos = (int) ($body['start_pos'] ?? 0);
        $nextPos = (int) $body['next_pos'];

        if ($device->push_cursor !== null && $startPos !== (int) $device->push_cursor) {
            Log::warning('deli.push_cursor_mismatch', [
                'device_id' => $device->id,
                'start_pos' => $startPos,
                'push_cursor' => $device->push_cursor,
            ]);
        }

        $summary = DB::transaction(function () use ($device, $body, $startPos, $nextPos, $request): array {
            $res = $this->syncService->saveAndProcessLogs(
                device: $device,
                logs: $body['logs'],
                startPos: $startPos,
                source: 'push',
                ipAddress: $request->ip(),
            );

            $device->update([
                'push_cursor' => $nextPos,
                'last_seen_at' => now(),
                'last_sync_at' => now(),
                'last_error' => null,
            ]);

            return $res;
        });

        Log::info('deli.push_batch_processed', [
            'device_id' => $device->id,
            'start_pos' => $startPos,
            'next_pos' => $nextPos,
            'summary' => $summary,
        ]);

        return response()->json(['next_upload_pos' => $nextPos]);
    }
}
