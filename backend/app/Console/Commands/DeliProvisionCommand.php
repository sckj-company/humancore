<?php

namespace App\Console\Commands;

use App\Models\BiometricDevice;
use App\Scopes\TenantScope;
use App\Services\Biometric\DeliSyncService;
use Illuminate\Console\Command;

class DeliProvisionCommand extends Command
{
    protected $signature = 'deli:provision
                            {device_id : ID do terminal biométrico}
                            {--base-url= : URL base pública pela qual o relógio alcança o servidor}';

    protected $description = 'Provisiona um terminal Deli ES172 (valida capacidades, acerta hora e activa PUSH).';

    public function handle(DeliSyncService $syncService): int
    {
        /** @var BiometricDevice|null $device */
        $device = BiometricDevice::query()
            ->withoutGlobalScope(TenantScope::class)
            ->with('tenant')
            ->find((int) $this->argument('device_id'));

        if (! $device) {
            $this->error('Terminal biométrico não encontrado.');

            return self::FAILURE;
        }

        if ($device->tenant) {
            app()->instance('currentTenant', $device->tenant);
        }

        $info = $syncService->provision($device, $this->option('base-url') ?: null);
        $this->line((string) json_encode($info, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));

        return self::SUCCESS;
    }
}
