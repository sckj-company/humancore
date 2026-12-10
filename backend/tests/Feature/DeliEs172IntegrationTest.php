<?php

namespace Tests\Feature;

use App\Models\AttendanceRecord;
use App\Models\BiometricAttendLog;
use App\Models\BiometricDevice;
use App\Models\Department;
use App\Models\Employee;
use App\Models\EmployeeSchedule;
use App\Models\Shift;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Biometric\DeliClient;
use App\Services\Biometric\DeliException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpClientRequest;
use Illuminate\Support\Facades\Http;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class DeliEs172IntegrationTest extends TestCase
{
    use RefreshDatabase;

    private function setupTenant(): array
    {
        $tenant = Tenant::factory()->create([
            'currency' => 'AOA',
            'timezone' => 'Africa/Luanda',
        ]);
        $user = User::factory()->create(['tenant_id' => $tenant->id]);
        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        $user->assignRole('admin');

        $department = Department::factory()->create([
            'tenant_id' => $tenant->id,
            'name' => 'Operações',
        ]);

        $shift = Shift::query()->create([
            'tenant_id' => $tenant->id,
            'name' => 'Turno Manhã',
            'code' => 'TM-01',
            'start_time' => '08:00:00',
            'end_time' => '17:00:00',
            'late_tolerance_minutes' => 10,
            'work_hours' => 8,
            'working_days' => [1, 2, 3, 4, 5],
            'is_active' => true,
        ]);

        $employee = Employee::factory()->create([
            'tenant_id' => $tenant->id,
            'department_id' => $department->id,
            'employee_code' => 'EMP-001',
            'biometric_code' => '1',
            'first_name' => 'Carlos',
            'last_name' => 'Mendes',
            'status' => 'active',
            'approval_status' => 'approved',
        ]);

        EmployeeSchedule::query()->create([
            'tenant_id' => $tenant->id,
            'employee_id' => $employee->id,
            'shift_id' => $shift->id,
            'effective_from' => '2026-01-01',
            'is_active' => true,
        ]);

        return [$tenant, $user, $employee];
    }

    public function test_push_handshake_and_idempotent_batch_processing(): void
    {
        [$tenant, , $employee] = $this->setupTenant();

        $device = BiometricDevice::query()->create([
            'tenant_id' => $tenant->id,
            'name' => 'Recepção ES172',
            'ip' => '192.168.1.80',
            'api_key' => 'secret-key',
            'timezone' => 'Africa/Luanda',
        ]);

        // Token desconhecido -> 404
        $this->postJson('/api/v1/integrations/deli/upload/token-invalido', [])
            ->assertStatus(404);

        // JSON inválido -> 400
        $this->call(
            'POST',
            "/api/v1/integrations/deli/upload/{$device->upload_token}",
            [],
            [],
            [],
            ['CONTENT_TYPE' => 'application/json'],
            '{invalido'
        )->assertStatus(400);

        // 1º Handshake {} -> deve devolver {}
        $handshake1 = $this->call(
            'POST',
            "/api/v1/integrations/deli/upload/{$device->upload_token}",
            [],
            [],
            [],
            ['CONTENT_TYPE' => 'application/json'],
            '{}'
        );
        $handshake1->assertOk();
        $this->assertSame('{}', $handshake1->getContent());

        // Lote com marcação de entrada e saída (incluindo espaço extra em "face ")
        $batch = [
            'start_pos' => 0,
            'next_pos' => 2,
            'logs' => [
                ['user_id' => '1', 'time' => '2026-10-21T08:05:00', 'mode' => 'face '],
                ['user_id' => '1', 'time' => '2026-10-21T17:10:00', 'mode' => 'card,fp'],
            ],
        ];

        $this->postJson("/api/v1/integrations/deli/upload/{$device->upload_token}", $batch)
            ->assertOk()
            ->assertExactJson(['next_upload_pos' => 2]);

        // Reenvio idêntico não deve duplicar
        $this->postJson("/api/v1/integrations/deli/upload/{$device->upload_token}", $batch)
            ->assertOk()
            ->assertExactJson(['next_upload_pos' => 2]);

        // Handshake seguinte retoma da posição 2
        $this->call(
            'POST',
            "/api/v1/integrations/deli/upload/{$device->upload_token}",
            [],
            [],
            [],
            ['CONTENT_TYPE' => 'application/json'],
            '{}'
        )->assertOk()->assertExactJson(['next_upload_pos' => 2]);

        $this->assertSame(2, BiometricAttendLog::query()->where('biometric_device_id', $device->id)->count());

        $firstLog = BiometricAttendLog::query()
            ->where('biometric_device_id', $device->id)
            ->orderBy('punched_at')
            ->firstOrFail();

        $this->assertSame('face', $firstLog->modes);
        $this->assertSame('2026-10-21 08:05:00', $firstLog->punched_at->format('Y-m-d H:i:s'));
        $this->assertSame('2026-10-21 07:05:00', $firstLog->punched_at_utc->format('Y-m-d H:i:s'));
        $this->assertSame('processed', $firstLog->ingest_status);
        $this->assertSame($employee->id, $firstLog->employee_id);

        $attendance = AttendanceRecord::query()
            ->where('employee_id', $employee->id)
            ->whereDate('date', '2026-10-21')
            ->firstOrFail();

        $this->assertNotNull($attendance->clock_in);
        $this->assertNotNull($attendance->clock_out);
    }

    public function test_deli_client_validates_mid_and_handles_protocol_errors(): void
    {
        Http::fake(function (HttpClientRequest $request) {
            $body = $request->data();
            $this->assertSame('k123', $request->header('api_key')[0] ?? parse_url($request->url(), PHP_URL_QUERY) ? 'k123' : null);
            $this->assertLessThanOrEqual(32, strlen((string) $body['mid']));

            if ($body['cmd'] === 'GetUserInfo') {
                return Http::response([
                    'mid' => $body['mid'],
                    'result' => 'Error',
                    'payload' => ['code' => 'user_id_not_exists', 'arguments' => [12]],
                ], 200);
            }

            return Http::response([
                'mid' => 'wrong-mid',
                'result' => 'Success',
                'payload' => [],
            ], 200);
        });

        $client = new DeliClient('http://10.0.0.9/control', 'k123');

        try {
            $client->getUser('12');
            $this->fail('Esperava DeliException para user_id_not_exists');
        } catch (DeliException $e) {
            $this->assertSame('user_id_not_exists', $e->errorCode);
            $this->assertSame([12], $e->arguments);
        }

        try {
            $client->versionInfo();
            $this->fail('Esperava DeliException para mid_mismatch');
        } catch (DeliException $e) {
            $this->assertSame('mid_mismatch', $e->errorCode);
        }
    }

    public function test_device_crud_provision_pull_and_sync_employees(): void
    {
        [$tenant, $user, $employee] = $this->setupTenant();

        $commandsSeen = [];

        Http::fake(function (HttpClientRequest $request) use (&$commandsSeen) {
            $body = $request->data();
            $mid = $body['mid'];
            $cmd = $body['cmd'];
            $commandsSeen[] = $cmd;

            return match ($cmd) {
                'GetDeviceCapabilities' => Http::response([
                    'mid' => $mid,
                    'result' => 'DeviceCapabilities',
                    'payload' => ['ethernet' => true, 'wifi' => true, 'face' => true, 'fp' => true],
                ]),
                'GetDeviceUid' => Http::response([
                    'mid' => $mid,
                    'result' => 'DeviceUid',
                    'payload' => ['device_uid' => 'ES172-AABBCCDD'],
                ]),
                'GetVersionInfo' => Http::response([
                    'mid' => $mid,
                    'result' => 'VersionInfo',
                    'payload' => ['firmware' => '1.0.5'],
                ]),
                'GetCapacityLimit' => Http::response([
                    'mid' => $mid,
                    'result' => 'CapacityLimit',
                    'payload' => ['user_limit' => 3000, 'log_limit' => 100000],
                ]),
                'GetCurrentUsage' => Http::response([
                    'mid' => $mid,
                    'result' => 'CurrentUsage',
                    'payload' => ['user_count' => 1, 'log_count' => 2],
                ]),
                'GetAttendLogUploaderStatus' => Http::response([
                    'mid' => $mid,
                    'result' => 'AttendLogUploaderStatus',
                    'payload' => ['status' => 'active', 'pending_count' => 0],
                ]),
                'GetAttendLog' => (function () use ($mid, $body) {
                    $pos = $body['payload']['start_pos'] ?? 0;
                    if ($pos === 0) {
                        return Http::response([
                            'mid' => $mid,
                            'result' => 'AttendLog',
                            'payload' => [
                                'start_pos' => 0,
                                'next_pos' => 1,
                                'logs' => [
                                    ['user_id' => '1', 'time' => '2026-10-22T08:02:00', 'mode' => 'face'],
                                ],
                            ],
                        ]);
                    }

                    return Http::response([
                        'mid' => $mid,
                        'result' => 'AttendLog',
                        'payload' => [
                            'start_pos' => 1,
                            'next_pos' => 1,
                            'logs' => [],
                        ],
                    ]);
                })(),
                default => Http::response([
                    'mid' => $mid,
                    'result' => 'Success',
                    'payload' => [],
                ]),
            };
        });

        // 1) Criar dispositivo via API
        $createRes = $this->actingAs($user, 'sanctum')
            ->postJson('/api/v1/integrations/biometric/devices', [
                'name' => 'Portaria Principal',
                'ip' => '192.168.1.90',
                'api_key' => 'api-key-teste',
                'upload_interval' => 30,
            ])
            ->assertCreated();

        $deviceId = $createRes->json('data.id');
        $this->assertNotNull($deviceId);

        // 2) Provisionar
        $this->actingAs($user, 'sanctum')
            ->postJson("/api/v1/integrations/biometric/devices/{$deviceId}/provision", [
                'public_base_url' => 'http://192.168.1.50:8000',
            ])
            ->assertOk()
            ->assertJsonPath('data.device.device_uid', 'ES172-AABBCCDD');

        // 3) PULL incremental
        $this->actingAs($user, 'sanctum')
            ->postJson("/api/v1/integrations/biometric/devices/{$deviceId}/pull")
            ->assertOk()
            ->assertJsonPath('data.received', 1)
            ->assertJsonPath('data.pull_cursor', 1);

        // Segundo PULL não duplica
        $this->actingAs($user, 'sanctum')
            ->postJson("/api/v1/integrations/biometric/devices/{$deviceId}/pull")
            ->assertOk()
            ->assertJsonPath('data.received', 0);

        // 4) Sincronizar funcionários para o relógio (com LockDevice)
        $this->actingAs($user, 'sanctum')
            ->postJson("/api/v1/integrations/biometric/devices/{$deviceId}/sync-employees")
            ->assertOk()
            ->assertJsonPath('data.synced', 1);

        $this->assertContains('LockDevice', $commandsSeen);
        $this->assertContains('SetUserInfo', $commandsSeen);
        $this->assertContains('ConfigAttendLogUploader', $commandsSeen);
    }
}
