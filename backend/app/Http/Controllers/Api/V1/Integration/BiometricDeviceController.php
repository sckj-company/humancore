<?php

namespace App\Http\Controllers\Api\V1\Integration;

use App\Http\Controllers\Api\V1\BaseController;
use App\Models\AttendanceRecord;
use App\Models\BiometricAttendLog;
use App\Models\BiometricDevice;
use App\Models\Employee;
use App\Services\Biometric\DeliSyncService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class BiometricDeviceController extends BaseController
{
    public function __construct(
        private readonly DeliSyncService $syncService,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $this->authorize('viewAny', AttendanceRecord::class);

        $devices = BiometricDevice::query()
            ->with('branch:id,name')
            ->withCount('attendLogs')
            ->orderBy('name')
            ->get()
            ->map(fn (BiometricDevice $device): array => $this->serializeDevice($device));

        return $this->success($devices);
    }

    public function store(Request $request): JsonResponse
    {
        $this->authorize('create', AttendanceRecord::class);

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:80'],
            'model' => ['nullable', 'string', 'max:60'],
            'branch_id' => ['nullable', 'integer', 'exists:branches,id'],
            'ip' => ['required', 'string', 'max:255'],
            'port' => ['nullable', 'integer', 'min:1', 'max:65535'],
            'use_https' => ['sometimes', 'boolean'],
            'verify_tls' => ['sometimes', 'boolean'],
            'api_key' => ['required', 'string', 'max:255'],
            'timezone' => ['nullable', 'string', 'max:64', 'timezone:all'],
            'upload_interval' => ['nullable', 'integer', 'min:5', 'max:3600'],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        $device = BiometricDevice::query()->create([
            'tenant_id' => (int) tenant_id(),
            'branch_id' => $validated['branch_id'] ?? null,
            'name' => $validated['name'],
            'model' => $validated['model'] ?? 'Deli ES172',
            'ip' => $validated['ip'],
            'port' => $validated['port'] ?? null,
            'use_https' => (bool) ($validated['use_https'] ?? false),
            'verify_tls' => (bool) ($validated['verify_tls'] ?? true),
            'api_key' => $validated['api_key'],
            'timezone' => $validated['timezone'] ?? (tenant()?->timezone ?? config('app.timezone', 'Africa/Luanda')),
            'upload_interval' => (int) ($validated['upload_interval'] ?? 60),
            'is_active' => (bool) ($validated['is_active'] ?? true),
        ]);

        $device->load('branch:id,name');

        return $this->success(
            $this->serializeDevice($device),
            'Terminal biométrico registado com sucesso.',
            201,
        );
    }

    public function show(BiometricDevice $device): JsonResponse
    {
        $this->authorize('viewAny', AttendanceRecord::class);
        $device->load('branch:id,name')->loadCount('attendLogs');

        return $this->success($this->serializeDevice($device));
    }

    public function update(Request $request, BiometricDevice $device): JsonResponse
    {
        $this->authorize('create', AttendanceRecord::class);

        $validated = $request->validate([
            'name' => ['sometimes', 'string', 'max:80'],
            'model' => ['sometimes', 'string', 'max:60'],
            'branch_id' => ['nullable', 'integer', 'exists:branches,id'],
            'ip' => ['sometimes', 'string', 'max:255'],
            'port' => ['nullable', 'integer', 'min:1', 'max:65535'],
            'use_https' => ['sometimes', 'boolean'],
            'verify_tls' => ['sometimes', 'boolean'],
            'api_key' => ['nullable', 'string', 'max:255'],
            'timezone' => ['sometimes', 'string', 'max:64', 'timezone:all'],
            'upload_interval' => ['sometimes', 'integer', 'min:5', 'max:3600'],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        if (array_key_exists('api_key', $validated) && ($validated['api_key'] === null || $validated['api_key'] === '')) {
            unset($validated['api_key']);
        }

        $device->update($validated);
        $device->load('branch:id,name')->loadCount('attendLogs');

        return $this->success($this->serializeDevice($device), 'Terminal biométrico atualizado.');
    }

    public function destroy(BiometricDevice $device): JsonResponse
    {
        $this->authorize('create', AttendanceRecord::class);

        $device->delete();

        return $this->success(null, 'Terminal biométrico removido.');
    }

    public function provision(Request $request, BiometricDevice $device): JsonResponse
    {
        $this->authorize('create', AttendanceRecord::class);

        $validated = $request->validate([
            'public_base_url' => ['nullable', 'url', 'max:255'],
        ]);

        try {
            $info = $this->syncService->provision(
                $device,
                $validated['public_base_url'] ?? null,
            );
        } catch (\Throwable $e) {
            $device->update(['last_error' => $e->getMessage()]);

            return $this->error('Falha ao provisionar o terminal: '.$e->getMessage(), 502);
        }

        return $this->success([
            'device' => $this->serializeDevice($device->fresh('branch:id,name')),
            'info' => $info,
        ], 'Terminal provisionado com sucesso.');
    }

    public function status(BiometricDevice $device): JsonResponse
    {
        $this->authorize('viewAny', AttendanceRecord::class);

        try {
            $status = $this->syncService->getLiveStatus($device);
        } catch (\Throwable $e) {
            $device->update(['last_error' => $e->getMessage()]);

            return $this->error('Falha ao consultar o terminal: '.$e->getMessage(), 502);
        }

        return $this->success($status);
    }

    public function pull(BiometricDevice $device): JsonResponse
    {
        $this->authorize('create', AttendanceRecord::class);

        try {
            $result = $this->syncService->pullLogs($device);
        } catch (\Throwable $e) {
            $device->update(['last_error' => $e->getMessage()]);

            return $this->error('Falha ao puxar marcações do terminal: '.$e->getMessage(), 502);
        }

        return $this->success($result, 'Sincronização PULL concluída.');
    }

    public function syncTime(BiometricDevice $device): JsonResponse
    {
        $this->authorize('create', AttendanceRecord::class);

        try {
            $deviceTime = $this->syncService->syncTime($device);
        } catch (\Throwable $e) {
            $device->update(['last_error' => $e->getMessage()]);

            return $this->error('Falha ao acertar hora no terminal: '.$e->getMessage(), 502);
        }

        return $this->success(['device_time' => $deviceTime], 'Hora sincronizada no terminal.');
    }

    public function syncEmployees(Request $request, BiometricDevice $device): JsonResponse
    {
        $this->authorize('create', AttendanceRecord::class);

        $validated = $request->validate([
            'employee_ids' => ['nullable', 'array'],
            'employee_ids.*' => ['integer'],
        ]);

        $employees = Employee::query()
            ->where('tenant_id', (int) tenant_id())
            ->where('status', 'active')
            ->where('approval_status', 'approved')
            ->when(! empty($validated['employee_ids']), fn ($q) => $q->whereIn('id', $validated['employee_ids']))
            ->with('department:id,name')
            ->orderBy('id')
            ->get();

        try {
            $result = $this->syncService->pushEmployeesToDevice($device, $employees);
        } catch (\Throwable $e) {
            $device->update(['last_error' => $e->getMessage()]);

            return $this->error('Falha ao enviar funcionários para o terminal: '.$e->getMessage(), 502);
        }

        return $this->success($result, 'Funcionários sincronizados com o terminal.');
    }

    public function logs(Request $request, BiometricDevice $device): JsonResponse
    {
        $this->authorize('viewAny', AttendanceRecord::class);

        $perPage = min(max((int) $request->input('per_page', 30), 1), 100);
        $paginator = BiometricAttendLog::query()
            ->where('biometric_device_id', $device->id)
            ->with('employee:id,first_name,last_name,employee_code,biometric_code')
            ->orderByDesc('punched_at')
            ->orderByDesc('id')
            ->paginate($perPage);

        return $this->paginated($paginator);
    }

    /**
     * @return array<string, mixed>
     */
    private function serializeDevice(BiometricDevice $device): array
    {
        $baseUrl = rtrim((string) config('app.url'), '/');

        return [
            'id' => $device->id,
            'tenant_id' => $device->tenant_id,
            'branch_id' => $device->branch_id,
            'branch' => $device->relationLoaded('branch') ? $device->branch : null,
            'name' => $device->name,
            'model' => $device->model,
            'device_uid' => $device->device_uid,
            'ip' => $device->ip,
            'port' => $device->port,
            'use_https' => (bool) $device->use_https,
            'verify_tls' => (bool) $device->verify_tls,
            'upload_token' => $device->upload_token,
            'upload_url' => "{$baseUrl}/api/v1/integrations/deli/upload/{$device->upload_token}",
            'timezone' => $device->timezone,
            'upload_interval' => $device->upload_interval,
            'push_cursor' => $device->push_cursor,
            'pull_cursor' => $device->pull_cursor,
            'last_seen_at' => $device->last_seen_at?->toIso8601String(),
            'last_sync_at' => $device->last_sync_at?->toIso8601String(),
            'last_error' => $device->last_error,
            'capabilities' => $device->capabilities,
            'version_info' => $device->version_info,
            'is_active' => (bool) $device->is_active,
            'attend_logs_count' => $device->attend_logs_count ?? null,
            'created_at' => $device->created_at?->toIso8601String(),
        ];
    }
}
