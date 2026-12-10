<?php

namespace App\Console\Commands;

use App\Models\BiometricDevice;
use App\Scopes\TenantScope;
use App\Services\Biometric\DeliSyncService;
use Illuminate\Console\Command;

class DeliPullCommand extends Command
{
    protected $signature = 'deli:pull
                            {--device-id= : ID específico do terminal biométrico}
                            {--all : Sincronizar todos os terminais ativos}';

    protected $description = 'Executa PULL incremental de marcações dos terminais Deli ES172 ativos.';

    public function handle(DeliSyncService $syncService): int
    {
        $deviceId = $this->option('device-id');

        $devices = BiometricDevice::query()
            ->withoutGlobalScope(TenantScope::class)
            ->with('tenant')
            ->where('is_active', true)
            ->when($deviceId, fn ($q) => $q->where('id', (int) $deviceId))
            ->get();

        if ($devices->isEmpty()) {
            $this->info('Nenhum terminal biométrico ativo encontrado.');

            return self::SUCCESS;
        }

        $hasError = false;

        foreach ($devices as $device) {
            if ($device->tenant) {
                app()->instance('currentTenant', $device->tenant);
            }

            try {
                $res = $syncService->pullLogs($device);
                $this->info("[{$device->id}] {$device->name}: recebidas={$res['received']}, novas={$res['inserted_raw']}, processadas={$res['processed']}, duplicadas={$res['duplicates']}");
            } catch (\Throwable $e) {
                $hasError = true;
                $device->update(['last_error' => $e->getMessage()]);
                $this->error("[{$device->id}] {$device->name}: erro - {$e->getMessage()}");
            }
        }

        return $hasError ? self::FAILURE : self::SUCCESS;
    }
}
