<?php

namespace App\Services\Biometric;

use App\Models\BiometricAttendLog;
use App\Models\BiometricDevice;
use App\Models\Employee;
use App\Services\Attendance\BiometricAttendanceService;
use Carbon\Carbon;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class DeliSyncService
{
    public function __construct(
        private readonly BiometricAttendanceService $attendanceService,
    ) {}

    public function parseModes(?string $raw): string
    {
        if ($raw === null || trim($raw) === '') {
            return '';
        }

        $parts = array_filter(array_map(
            static fn (string $item): string => strtolower(trim($item)),
            explode(',', $raw),
        ));

        $unique = array_values(array_unique($parts));
        sort($unique);

        return implode(',', $unique);
    }

    /**
     * Converte ISO 8601 do relógio em [localNaive, utc].
     *
     * @return array{0: Carbon, 1: Carbon}
     */
    public function parseTime(string $raw, string $tzName): array
    {
        $trimmed = trim($raw);
        if ($trimmed === '') {
            throw new \InvalidArgumentException('Timestamp vazio.');
        }

        $hasExplicitOffset = (bool) preg_match('/(?:Z|[+-]\d{2}:?\d{2})$/i', $trimmed);
        if ($hasExplicitOffset) {
            $dt = Carbon::parse($trimmed);
            $utc = $dt->copy()->setTimezone('UTC');
            $localNaive = Carbon::createFromFormat('Y-m-d H:i:s', $dt->format('Y-m-d H:i:s'), $tzName);

            return [$localNaive, $utc];
        }

        $local = Carbon::parse($trimmed, $tzName);
        $utc = $local->copy()->setTimezone('UTC');

        return [$local, $utc];
    }

    /**
     * Persiste marcações de forma idempotente em biometric_attend_logs e encaminha para BiometricAttendanceService.
     *
     * @param  array<int, array<string, mixed>>  $logs
     * @return array{received: int, inserted_raw: int, processed: int, duplicates: int, errors: int}
     */
    public function saveAndProcessLogs(
        BiometricDevice $device,
        array $logs,
        int $startPos,
        string $source,
        ?string $ipAddress = null,
    ): array {
        $summary = [
            'received' => count($logs),
            'inserted_raw' => 0,
            'processed' => 0,
            'duplicates' => 0,
            'errors' => 0,
        ];

        $toIngest = [];

        foreach ($logs as $index => $item) {
            if (! is_array($item) || empty($item['user_id']) || empty($item['time'])) {
                Log::warning('deli.invalid_log_skipped', [
                    'device_id' => $device->id,
                    'source' => $source,
                    'item' => $item,
                ]);
                $summary['errors']++;

                continue;
            }

            $deviceUserId = trim((string) $item['user_id']);
            try {
                [$local, $utc] = $this->parseTime((string) $item['time'], $device->timezone);
            } catch (\Throwable $e) {
                Log::warning('deli.invalid_time_skipped', [
                    'device_id' => $device->id,
                    'source' => $source,
                    'item' => $item,
                    'error' => $e->getMessage(),
                ]);
                $summary['errors']++;

                continue;
            }

            $modes = $this->parseModes(isset($item['mode']) ? (string) $item['mode'] : null);
            $localFormatted = $local->format('Y-m-d H:i:s');
            $utcFormatted = $utc->format('Y-m-d H:i:s');

            try {
                $rawLog = DB::transaction(function () use ($device, $deviceUserId, $localFormatted, $utcFormatted, $modes, $startPos, $index, $source): BiometricAttendLog {
                    return BiometricAttendLog::query()->create([
                        'tenant_id' => $device->tenant_id,
                        'biometric_device_id' => $device->id,
                        'device_user_id' => $deviceUserId,
                        'punched_at' => $localFormatted,
                        'punched_at_utc' => $utcFormatted,
                        'modes' => $modes,
                        'device_pos' => $startPos + $index,
                        'source' => $source,
                        'ingest_status' => 'pending',
                        'received_at' => now(),
                    ]);
                });

                $summary['inserted_raw']++;
                $toIngest[] = [
                    'raw_log' => $rawLog,
                    'payload' => [
                        'biometric_code' => $deviceUserId,
                        'punched_at' => $localFormatted,
                        'device_name' => $device->name,
                        'device_id' => $device->device_uid ?: (string) $device->id,
                        'notes' => $modes !== '' ? "Deli ES172 ({$modes})" : 'Deli ES172',
                    ],
                ];
            } catch (QueryException $e) {
                if ($this->isUniqueConstraintViolation($e)) {
                    $summary['duplicates']++;

                    continue;
                }

                throw $e;
            }
        }

        if ($toIngest !== []) {
            $batchItems = array_column($toIngest, 'payload');
            $ingestResult = $this->attendanceService->ingestBatch(
                tenantId: (int) $device->tenant_id,
                items: $batchItems,
                defaultDevice: $device->name,
                ipAddress: $ipAddress,
            );

            foreach ($ingestResult['results'] as $idx => $res) {
                /** @var BiometricAttendLog|null $rawLog */
                $rawLog = $toIngest[$idx]['raw_log'] ?? null;
                if (! $rawLog) {
                    continue;
                }

                $action = $res['action'] ?? 'error';
                $status = match ($action) {
                    'created', 'updated' => 'processed',
                    'ignored_duplicate' => 'ignored_duplicate',
                    default => 'error',
                };

                if ($status === 'error') {
                    $summary['errors']++;
                } else {
                    $summary['processed']++;
                }

                $rawLog->update([
                    'employee_id' => $res['employee_id'] ?? null,
                    'ingest_status' => $status,
                    'ingest_message' => isset($res['message']) ? mb_substr((string) $res['message'], 0, 500) : null,
                ]);
            }
        }

        return $summary;
    }

    /**
     * Provisiona o terminal Deli ES172: valida rede, regista UID, acerta hora e activa o PUSH.
     *
     * @return array<string, mixed>
     */
    public function provision(BiometricDevice $device, ?string $publicBaseUrl = null): array
    {
        $client = DeliClient::forDevice($device);

        $caps = $client->capabilities();
        if (empty($caps['ethernet']) && empty($caps['wifi'])) {
            throw new \RuntimeException('Este aparelho não reporta interface de rede (ethernet/wifi) para envio PUSH.');
        }

        $uid = $client->deviceUid();
        $version = $client->versionInfo();
        $capacity = $client->capacity();
        $usage = $client->usage();

        $nowLocal = Carbon::now($device->timezone)->format('Y-m-d\TH:i:s');
        $client->setTime($nowLocal);

        $baseUrl = rtrim($publicBaseUrl ?: (string) config('app.url'), '/');
        $targetUri = "{$baseUrl}/api/v1/integrations/deli/upload/{$device->upload_token}";

        $client->configUploader($targetUri, (int) $device->upload_interval);
        $uploaderStatus = $client->uploaderStatus();

        $device->update([
            'device_uid' => $uid !== '' ? $uid : $device->device_uid,
            'capabilities' => $caps,
            'version_info' => $version,
            'last_seen_at' => now(),
            'last_sync_at' => now(),
            'last_error' => null,
        ]);

        return [
            'device_uid' => $device->device_uid,
            'version' => $version,
            'capabilities' => $caps,
            'capacity' => $capacity,
            'usage' => $usage,
            'upload_target' => $targetUri,
            'uploader_status' => $uploaderStatus,
        ];
    }

    /**
     * PULL incremental de marcações a partir do pull_cursor.
     *
     * @return array{pages: int, received: int, inserted_raw: int, processed: int, duplicates: int, errors: int, pull_cursor: ?int}
     */
    public function pullLogs(BiometricDevice $device, int $maxPages = 10000): array
    {
        $client = DeliClient::forDevice($device);
        $pos = (int) ($device->pull_cursor ?? 0);

        $totals = [
            'pages' => 0,
            'received' => 0,
            'inserted_raw' => 0,
            'processed' => 0,
            'duplicates' => 0,
            'errors' => 0,
            'pull_cursor' => $device->pull_cursor,
        ];

        for ($i = 0; $i < $maxPages; $i++) {
            $page = $client->getAttendLog($pos);
            $logs = is_array($page['logs'] ?? null) ? $page['logs'] : [];
            $startPos = (int) ($page['start_pos'] ?? $pos);
            $nextPos = (int) ($page['next_pos'] ?? $pos);

            $totals['pages']++;

            if ($logs !== []) {
                $res = $this->saveAndProcessLogs($device, $logs, $startPos, 'pull');
                $totals['received'] += $res['received'];
                $totals['inserted_raw'] += $res['inserted_raw'];
                $totals['processed'] += $res['processed'];
                $totals['duplicates'] += $res['duplicates'];
                $totals['errors'] += $res['errors'];
            }

            if ($logs === [] || $nextPos <= $pos) {
                break;
            }

            $pos = $nextPos;
            $device->update([
                'pull_cursor' => $pos,
                'last_seen_at' => now(),
                'last_sync_at' => now(),
                'last_error' => null,
            ]);
            $totals['pull_cursor'] = $pos;
        }

        $device->update([
            'last_seen_at' => now(),
            'last_sync_at' => now(),
            'last_error' => null,
        ]);

        return $totals;
    }

    /**
     * Consulta o estado ao vivo do terminal.
     *
     * @return array<string, mixed>
     */
    public function getLiveStatus(BiometricDevice $device): array
    {
        $client = DeliClient::forDevice($device);

        $time = $client->getTime();
        $usage = $client->usage();
        $uploader = $client->uploaderStatus();

        $device->update([
            'last_seen_at' => now(),
            'last_error' => null,
        ]);

        return [
            'device_time' => $time,
            'usage' => $usage,
            'uploader' => $uploader,
        ];
    }

    public function syncTime(BiometricDevice $device): string
    {
        $client = DeliClient::forDevice($device);
        $nowLocal = Carbon::now($device->timezone)->format('Y-m-d\TH:i:s');
        $client->setTime($nowLocal);

        $device->update([
            'last_seen_at' => now(),
            'last_error' => null,
        ]);

        return $nowLocal;
    }

    /**
     * Envia funcionários para o relógio (com LockDevice).
     *
     * @param  iterable<int, Employee>  $employees
     * @return array{synced: int, failed: int, errors: array<int, array<string, mixed>>}
     */
    public function pushEmployeesToDevice(BiometricDevice $device, iterable $employees): array
    {
        $client = DeliClient::forDevice($device);

        return $client->withLock(function (DeliClient $lockedClient) use ($device, $employees): array {
            $synced = 0;
            $failed = 0;
            $errors = [];

            foreach ($employees as $employee) {
                $userId = trim((string) ($employee->biometric_code ?: $employee->employee_code));
                if ($userId === '') {
                    $failed++;
                    $errors[] = [
                        'employee_id' => $employee->id,
                        'message' => 'Funcionário sem biometric_code ou employee_code.',
                    ];

                    continue;
                }

                $fields = [
                    'name' => mb_substr((string) $employee->full_name, 0, 64),
                    'privilege' => 'user',
                ];

                if ($employee->relationLoaded('department') && $employee->department?->name) {
                    $fields['depart'] = mb_substr((string) $employee->department->name, 0, 64);
                }

                try {
                    $lockedClient->setUser($userId, $fields);
                    $synced++;
                } catch (\Throwable $e) {
                    $failed++;
                    $errors[] = [
                        'employee_id' => $employee->id,
                        'user_id' => $userId,
                        'message' => $e->getMessage(),
                    ];
                }
            }

            $device->update([
                'last_seen_at' => now(),
                'last_error' => null,
            ]);

            return [
                'synced' => $synced,
                'failed' => $failed,
                'errors' => $errors,
            ];
        });
    }

    private function isUniqueConstraintViolation(QueryException $e): bool
    {
        $sqlState = $e->errorInfo[0] ?? null;
        $driverCode = $e->errorInfo[1] ?? null;

        return $sqlState === '23000' || $sqlState === '23505' || $driverCode === 1062 || $driverCode === 19;
    }
}
