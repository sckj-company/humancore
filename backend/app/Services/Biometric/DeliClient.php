<?php

namespace App\Services\Biometric;

use App\Models\BiometricDevice;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

class DeliClient
{
    public function __construct(
        private readonly string $baseUrl,
        private readonly string $apiKey,
        private readonly bool $verifyTls = true,
        private readonly int $timeoutSeconds = 10,
        private readonly ?int $deviceId = null,
    ) {}

    public static function forDevice(BiometricDevice $device, int $timeoutSeconds = 10): self
    {
        return new self(
            baseUrl: $device->controlBaseUrl(),
            apiKey: (string) $device->api_key,
            verifyTls: $device->use_https ? (bool) $device->verify_tls : true,
            timeoutSeconds: $timeoutSeconds,
            deviceId: $device->id,
        );
    }

    /**
     * Executa um comando oficial no canal /control?api_key=...
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function call(string $cmd, array $payload = [], ?string $expect = null): array
    {
        $execute = function () use ($cmd, $payload, $expect): array {
            $mid = bin2hex(random_bytes(16)); // 32 chars (limite oficial)

            $request = Http::timeout($this->timeoutSeconds)
                ->acceptJson()
                ->asJson();

            if (! $this->verifyTls) {
                $request = $request->withoutVerifying();
            }

            $response = $request
                ->withQueryParameters(['api_key' => $this->apiKey])
                ->post($this->baseUrl, [
                    'mid' => $mid,
                    'cmd' => $cmd,
                    'payload' => $payload === [] ? (object) [] : $payload,
                ]);

            $response->throw();

            $data = $response->json();
            if (! is_array($data)) {
                throw new DeliException('invalid_response');
            }

            if (($data['mid'] ?? null) !== $mid) {
                throw new DeliException('mid_mismatch', [$data['mid'] ?? null]);
            }

            $result = $data['result'] ?? null;
            if ($result === 'Error') {
                $errPayload = is_array($data['payload'] ?? null) ? $data['payload'] : [];

                throw new DeliException(
                    (string) ($errPayload['code'] ?? 'unknown'),
                    is_array($errPayload['arguments'] ?? null) ? $errPayload['arguments'] : [],
                );
            }

            if ($expect !== null && $result !== $expect) {
                throw new DeliException('unexpected_result', [$result]);
            }

            return is_array($data['payload'] ?? null) ? $data['payload'] : [];
        };

        // Serializa pedidos por relógio (regra §12.10 do guia oficial)
        if ($this->deviceId !== null) {
            return Cache::lock("deli:control:{$this->deviceId}", 15)->block(10, $execute);
        }

        return $execute();
    }

    /** @return array<string, mixed> */
    public function versionInfo(): array
    {
        return $this->call('GetVersionInfo', expect: 'VersionInfo');
    }

    /** @return array<string, mixed> */
    public function capabilities(): array
    {
        return $this->call('GetDeviceCapabilities', expect: 'DeviceCapabilities');
    }

    public function deviceUid(): string
    {
        $payload = $this->call('GetDeviceUid', expect: 'DeviceUid');

        return (string) ($payload['device_uid'] ?? '');
    }

    /** @return array<string, mixed> */
    public function capacity(): array
    {
        return $this->call('GetCapacityLimit', expect: 'CapacityLimit');
    }

    /** @return array<string, mixed> */
    public function usage(): array
    {
        return $this->call('GetCurrentUsage', expect: 'CurrentUsage');
    }

    /** @return array<string, mixed> */
    public function networkConfig(): array
    {
        return $this->call('GetNetworkConfig', expect: 'NetworkConfig');
    }

    public function getTime(): string
    {
        $payload = $this->call('GetDeviceTime', expect: 'DeviceTime');

        return (string) ($payload['time'] ?? '');
    }

    /** @return array<string, mixed> */
    public function setTime(string $isoLocal): array
    {
        return $this->call('SetDeviceTime', ['time' => $isoLocal], expect: 'Success');
    }

    /** @return array<string, mixed> */
    public function getAttendLog(?int $startPos = null): array
    {
        $payload = $startPos === null ? [] : ['start_pos' => $startPos];

        return $this->call('GetAttendLog', $payload, expect: 'AttendLog');
    }

    /** @return array<string, mixed> */
    public function eraseAttendLog(int $endPos): array
    {
        return $this->call('EraseAttendLog', ['end_pos' => $endPos], expect: 'Success');
    }

    /** @return array<string, mixed> */
    public function configUploader(string $targetUri, int $interval): array
    {
        if ($interval < 5 || $interval > 3600) {
            throw new \InvalidArgumentException('O intervalo de envio deve estar entre 5 e 3600 segundos.');
        }

        return $this->call('ConfigAttendLogUploader', [
            'target_uri' => $targetUri,
            'interval' => $interval,
        ], expect: 'Success');
    }

    /** @return array<string, mixed> */
    public function uploaderStatus(): array
    {
        return $this->call('GetAttendLogUploaderStatus', expect: 'AttendLogUploaderStatus');
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function setSecurityConfig(array $payload): array
    {
        return $this->call('SetSecurityConfig', $payload, expect: 'Success');
    }

    /** @return array<int, string> */
    public function listAllUserIds(int $maxPages = 1000): array
    {
        $ids = [];
        $pos = null;

        for ($page = 0; $page < $maxPages; $page++) {
            $payload = $pos === null ? [] : ['start_pos' => $pos];
            $res = $this->call('GetUserIdList', $payload, expect: 'UserIdList');

            foreach ($res['user_id'] ?? [] as $id) {
                $ids[] = (string) $id;
            }

            $nextPos = $res['next_page_pos'] ?? null;
            if ($nextPos === null) {
                break;
            }
            $pos = (int) $nextPos;
        }

        return $ids;
    }

    /** @return array<string, mixed> */
    public function getUser(string $userId, bool $withTemplates = false): array
    {
        $info = $this->call('GetUserInfo', ['id' => $userId], expect: 'UserInfo');

        if (! $withTemplates) {
            unset($info['fp'], $info['face'], $info['palm'], $info['password']);
        }

        return $info;
    }

    /**
     * @param  array<string, mixed>  $fields
     * @return array<string, mixed>
     */
    public function setUser(string $userId, array $fields): array
    {
        return $this->call('SetUserInfo', array_merge(['id' => $userId], $fields), expect: 'Success');
    }

    /** @return array<string, mixed> */
    public function deleteUser(string $userId): array
    {
        return $this->call('DeleteUserInfo', ['id' => $userId], expect: 'Success');
    }

    /** @return array<string, mixed> */
    public function lock(bool $locked): array
    {
        return $this->call('LockDevice', ['is_locked' => $locked ? 'yes' : 'no'], expect: 'Success');
    }

    /**
     * @template TReturn
     *
     * @param  callable(self): TReturn  $callback
     * @return TReturn
     */
    public function withLock(callable $callback): mixed
    {
        $this->lock(true);

        try {
            return $callback($this);
        } finally {
            try {
                $this->lock(false);
            } catch (\Throwable) {
                // Evita mascarar a exceção original se o desbloqueio falhar
            }
        }
    }
}
