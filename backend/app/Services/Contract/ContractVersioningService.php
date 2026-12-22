<?php

namespace App\Services\Contract;

use App\Models\EmployeeContract;
use App\Models\EmployeeContractVersion;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

class ContractVersioningService
{
    public const SNAPSHOT_FIELDS = [
        'contract_type',
        'position_id',
        'department_id',
        'manager_id',
        'base_salary',
        'annual_bonus_target',
        'salary_frequency',
        'work_hours_per_week',
        'start_date',
        'end_date',
        'signed_at',
        'notes',
        'is_active',
        'is_homologated',
        'homologated_at',
        'homologation_document_path',
        'document_path',
    ];

    public const RESTORABLE_FIELDS = [
        'contract_type',
        'position_id',
        'department_id',
        'manager_id',
        'base_salary',
        'annual_bonus_target',
        'salary_frequency',
        'work_hours_per_week',
        'start_date',
        'end_date',
        'signed_at',
        'notes',
        'is_homologated',
        'homologated_at',
        'homologation_document_path',
        'document_path',
    ];

    public function buildSnapshot(EmployeeContract $contract): array
    {
        $contract->loadMissing(['position:id,title', 'department:id,name', 'manager:id,first_name,last_name']);

        return [
            'contract_type' => $contract->contract_type,
            'position_id' => $contract->position_id,
            'position_title' => $contract->position?->title,
            'department_id' => $contract->department_id,
            'department_name' => $contract->department?->name,
            'manager_id' => $contract->manager_id,
            'manager_name' => $contract->manager?->full_name,
            'base_salary' => $contract->base_salary !== null ? (float) $contract->base_salary : null,
            'annual_bonus_target' => $contract->annual_bonus_target !== null ? (float) $contract->annual_bonus_target : null,
            'salary_frequency' => $contract->salary_frequency,
            'work_hours_per_week' => $contract->work_hours_per_week !== null ? (float) $contract->work_hours_per_week : null,
            'start_date' => $contract->start_date?->format('Y-m-d'),
            'end_date' => $contract->end_date?->format('Y-m-d'),
            'signed_at' => $contract->signed_at?->format('Y-m-d'),
            'notes' => $contract->notes,
            'is_active' => (bool) $contract->is_active,
            'is_homologated' => (bool) $contract->is_homologated,
            'homologated_at' => $contract->homologated_at?->format('Y-m-d'),
            'homologation_document_path' => $contract->homologation_document_path,
            'document_path' => $contract->document_path,
        ];
    }

    public function computeChanges(array $before, array $after): array
    {
        $changes = [];

        foreach (self::SNAPSHOT_FIELDS as $field) {
            $oldVal = $before[$field] ?? null;
            $newVal = $after[$field] ?? null;

            if ($oldVal === $newVal) {
                continue;
            }

            if (is_numeric($oldVal) && is_numeric($newVal) && (float) $oldVal === (float) $newVal) {
                continue;
            }

            $changes[$field] = [
                'from' => $oldVal,
                'to' => $newVal,
            ];
        }

        return $changes;
    }

    public function recordInitialVersionIfMissing(EmployeeContract $contract, ?int $userId = null): EmployeeContractVersion
    {
        $existing = EmployeeContractVersion::query()
            ->where('contract_id', $contract->id)
            ->orderBy('version_number')
            ->first();

        if ($existing) {
            return $existing;
        }

        $version = EmployeeContractVersion::query()->create([
            'tenant_id' => $contract->tenant_id,
            'contract_id' => $contract->id,
            'employee_id' => $contract->employee_id,
            'version_number' => 1,
            'action' => 'created',
            'reason' => 'Versão inicial do contrato',
            'snapshot' => $this->buildSnapshot($contract),
            'changes' => null,
            'changed_by' => $userId,
        ]);

        if ((int) $contract->current_version !== 1) {
            $contract->forceFill(['current_version' => 1])->saveQuietly();
        }

        return $version;
    }

    public function recordUpdateVersion(
        EmployeeContract $contract,
        array $beforeSnapshot,
        string $reason,
        ?int $userId = null,
        string $action = 'updated',
        ?int $restoredFromVersionId = null,
    ): EmployeeContractVersion {
        $fresh = $contract->fresh(['position', 'department', 'manager']);
        $afterSnapshot = $this->buildSnapshot($fresh);
        $changes = $this->computeChanges($beforeSnapshot, $afterSnapshot);

        $nextVersion = ((int) EmployeeContractVersion::query()
            ->where('contract_id', $contract->id)
            ->max('version_number')) + 1;

        $version = EmployeeContractVersion::query()->create([
            'tenant_id' => $contract->tenant_id,
            'contract_id' => $contract->id,
            'employee_id' => $contract->employee_id,
            'version_number' => $nextVersion,
            'action' => $action,
            'reason' => trim($reason),
            'snapshot' => $afterSnapshot,
            'changes' => $changes,
            'changed_by' => $userId,
            'restored_from_version_id' => $restoredFromVersionId,
        ]);

        $contract->forceFill(['current_version' => $nextVersion])->saveQuietly();

        return $version;
    }

    public function restoreVersion(
        EmployeeContract $contract,
        EmployeeContractVersion $targetVersion,
        ?string $reason = null,
        ?int $userId = null,
    ): EmployeeContract {
        return DB::transaction(function () use ($contract, $targetVersion, $reason, $userId): EmployeeContract {
            $this->recordInitialVersionIfMissing($contract, $userId);
            $beforeSnapshot = $this->buildSnapshot($contract);

            $snapshot = $targetVersion->snapshot ?? [];
            $restoreData = [];
            foreach (self::RESTORABLE_FIELDS as $field) {
                if (array_key_exists($field, $snapshot)) {
                    $restoreData[$field] = $snapshot[$field];
                }
            }

            if ($contract->terminated_at === null && $contract->termination_type === null) {
                $effectiveEndDate = $restoreData['end_date'] ?? null;
                if ($effectiveEndDate !== null && Carbon::parse($effectiveEndDate)->lt(today())) {
                    $restoreData['is_active'] = false;
                } elseif (array_key_exists('is_active', $snapshot) && $snapshot['is_active']) {
                    $hasOtherActive = EmployeeContract::query()
                        ->where('employee_id', $contract->employee_id)
                        ->where('id', '!=', $contract->id)
                        ->where('is_active', true)
                        ->exists();
                    if (! $hasOtherActive) {
                        $restoreData['is_active'] = true;
                    }
                }
            }

            $contract->update($restoreData);

            if ($contract->is_active && $contract->employee) {
                $contract->employee->update([
                    'position_id' => $contract->position_id,
                    'department_id' => $contract->department_id,
                    'manager_id' => $contract->manager_id,
                ]);
            }

            $effectiveReason = trim((string) $reason);
            if ($effectiveReason === '') {
                $effectiveReason = "Restaurado para a versão v{$targetVersion->version_number}";
            }

            $this->recordUpdateVersion(
                contract: $contract,
                beforeSnapshot: $beforeSnapshot,
                reason: $effectiveReason,
                userId: $userId,
                action: 'restored',
                restoredFromVersionId: $targetVersion->id,
            );

            return $contract->fresh(['employee', 'position', 'department', 'manager', 'latestVersion.changedBy']);
        });
    }
}
