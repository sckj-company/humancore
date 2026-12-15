<?php

namespace App\Services\Signature;

use App\Models\AttendanceRecord;
use App\Models\Deduction;
use App\Models\EmployeeAsset;
use App\Models\EmployeeBonus;
use App\Models\EmployeeContract;
use App\Models\EmployeeDocument;
use App\Models\EmployeeEducation;
use App\Models\LeaveRequest;
use App\Models\PayrollPeriod;
use App\Models\PayrollRecord;
use App\Models\SignatureRequest;
use App\Models\Tenant;
use App\Scopes\TenantScope;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;

class PdfSignatureResolver
{
    /**
     * @return array<int, array<string, mixed>>
     */
    public static function forModel(?Model $model): array
    {
        if ($model === null || ! $model->getKey()) {
            return [];
        }

        $items = SignatureRequest::withoutGlobalScope(TenantScope::class)
            ->where('signable_type', $model::class)
            ->where('signable_id', $model->getKey())
            ->where('status', SignatureRequest::STATUS_SIGNED)
            ->orderBy('signed_at')
            ->orderBy('id')
            ->get();

        $resolved = [];
        foreach ($items as $sig) {
            if (empty($sig->signature_image_path) || ! Storage::disk('local')->exists($sig->signature_image_path)) {
                continue;
            }

            $bytes = Storage::disk('local')->get($sig->signature_image_path);
            if ($bytes === null || $bytes === '') {
                continue;
            }

            $resolved[] = [
                'uuid' => $sig->uuid,
                'signer_name' => $sig->signer_name,
                'signer_role' => $sig->signer_role,
                'signature_slot' => $sig->signature_slot,
                'signature_data_url' => 'data:image/png;base64,'.base64_encode($bytes),
                'signed_at' => $sig->signed_at?->format('d/m/Y H:i'),
                'signed_date' => $sig->signed_at?->format('d/m/Y'),
                'signed_ip' => $sig->signed_ip,
                'document_hash_short' => substr((string) $sig->document_hash, 0, 12),
            ];
        }

        return $resolved;
    }

    /**
     * @param  Collection<int, Model>  $models
     * @return array<int, array<string, mixed>>
     */
    public static function forModels(Collection $models): array
    {
        $first = $models->first();
        if (! $first instanceof Model) {
            return [];
        }

        $ids = $models->map(fn (Model $m) => $m->getKey())->filter()->unique()->values()->all();
        if ($ids === []) {
            return [];
        }

        $items = SignatureRequest::withoutGlobalScope(TenantScope::class)
            ->where('signable_type', $first::class)
            ->whereIn('signable_id', $ids)
            ->where('status', SignatureRequest::STATUS_SIGNED)
            ->orderBy('signed_at')
            ->orderBy('id')
            ->get();

        $resolved = [];
        foreach ($items as $sig) {
            if (empty($sig->signature_image_path) || ! Storage::disk('local')->exists($sig->signature_image_path)) {
                continue;
            }

            $bytes = Storage::disk('local')->get($sig->signature_image_path);
            if ($bytes === null || $bytes === '') {
                continue;
            }

            $resolved[] = [
                'uuid' => $sig->uuid,
                'signer_name' => $sig->signer_name,
                'signer_role' => $sig->signer_role,
                'signature_slot' => $sig->signature_slot,
                'signature_data_url' => 'data:image/png;base64,'.base64_encode($bytes),
                'signed_at' => $sig->signed_at?->format('d/m/Y H:i'),
                'signed_date' => $sig->signed_at?->format('d/m/Y'),
                'signed_ip' => $sig->signed_ip,
                'document_hash_short' => substr((string) $sig->document_hash, 0, 12),
            ];
        }

        return $resolved;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<int, array<string, mixed>>
     */
    public static function resolveFromViewData(array $data): array
    {
        if (isset($data['digitalSignatures']) && is_array($data['digitalSignatures'])) {
            return $data['digitalSignatures'];
        }

        $assets = $data['assets'] ?? null;
        if ($assets instanceof Collection && $assets->first() instanceof EmployeeAsset) {
            $sigs = self::forModels($assets);
            if ($sigs !== []) {
                return $sigs;
            }
        }

        $candidates = [
            $data['period'] ?? null,
            $data['leave'] ?? null,
            $data['deduction'] ?? null,
            $data['bonus'] ?? null,
            $data['contract'] ?? null,
            $data['education'] ?? null,
            $data['document'] ?? null,
            $data['asset'] ?? null,
        ];

        foreach ($candidates as $candidate) {
            if ($candidate instanceof PayrollPeriod
                || $candidate instanceof LeaveRequest
                || $candidate instanceof Deduction
                || $candidate instanceof EmployeeBonus
                || $candidate instanceof EmployeeContract
                || $candidate instanceof EmployeeEducation
                || $candidate instanceof EmployeeDocument
                || $candidate instanceof EmployeeAsset
            ) {
                $sigs = self::forModel($candidate);
                if ($sigs !== []) {
                    return $sigs;
                }
                break;
            }
        }

        $record = $data['record'] ?? null;
        if ($record instanceof AttendanceRecord) {
            $sigs = self::forModel($record);
            if ($sigs !== []) {
                return $sigs;
            }
        }
        if ($record instanceof PayrollRecord && $record->period) {
            $sigs = self::forModel($record->period);
            if ($sigs !== []) {
                return $sigs;
            }
        }

        $records = $data['records'] ?? null;
        if ($records instanceof Collection) {
            $first = $records->first();
            if ($first instanceof PayrollRecord && $first->period) {
                $sigs = self::forModel($first->period);
                if ($sigs !== []) {
                    return $sigs;
                }
            }
        }

        $tenant = $data['tenant'] ?? null;
        if (! $tenant instanceof Tenant) {
            $period = $data['period'] ?? null;
            if ($period instanceof PayrollPeriod && $period->relationLoaded('tenant') && $period->tenant instanceof Tenant) {
                $tenant = $period->tenant;
            } elseif (function_exists('current_tenant')) {
                $current = current_tenant();
                if ($current instanceof Tenant) {
                    $tenant = $current;
                }
            }
        }

        if (! $tenant instanceof Tenant) {
            $userTenant = auth()->user()?->tenant;
            if ($userTenant instanceof Tenant) {
                $tenant = $userTenant;
            } else {
                $tenant = Tenant::query()->orderBy('id')->first();
            }
        }

        if ($tenant instanceof Tenant) {
            return self::forModel($tenant);
        }

        return [];
    }

    /**
     * @param  array<int, array<string, mixed>>  $signatures
     * @return array{hr: ?array<string, mixed>, manager: ?array<string, mixed>, employer: ?array<string, mixed>, employee: ?array<string, mixed>, extra: array<int, array<string, mixed>>}
     */
    public static function splitTwoSlots(array $signatures): array
    {
        if ($signatures === []) {
            return ['hr' => null, 'manager' => null, 'employer' => null, 'employee' => null, 'extra' => []];
        }

        $isHrRole = static fn (?string $role): bool => $role !== null
            && preg_match('/\b(rh|hr|recursos\s+humanos|operador|processamento)\b/i', $role) === 1;
        $isManagerRole = static fn (?string $role): bool => $role !== null
            && preg_match('/\b(gerente|manager|gestor)\b/i', $role) === 1;

        $hr = null;
        $manager = null;
        $employer = null;
        $employee = null;
        $extra = [];
        $legacy = [];

        // First pass: place signatures with an explicit signature_slot
        foreach ($signatures as $sig) {
            $slot = $sig['signature_slot'] ?? null;
            if ($slot === SignatureRequest::SLOT_HR) {
                if ($hr === null) {
                    $hr = $sig;
                } else {
                    $extra[] = $sig;
                }
            } elseif ($slot === SignatureRequest::SLOT_MANAGER) {
                if ($manager === null) {
                    $manager = $sig;
                } else {
                    $extra[] = $sig;
                }
            } elseif ($slot === SignatureRequest::SLOT_EMPLOYER) {
                if ($employer === null) {
                    $employer = $sig;
                } else {
                    $extra[] = $sig;
                }
            } elseif ($slot === SignatureRequest::SLOT_EMPLOYEE) {
                if ($employee === null) {
                    $employee = $sig;
                } else {
                    $extra[] = $sig;
                }
            } elseif ($slot === SignatureRequest::SLOT_OTHER) {
                $extra[] = $sig;
            } else {
                $legacy[] = $sig;
            }
        }

        // Second pass: legacy signatures without explicit signature_slot
        foreach ($legacy as $sig) {
            if ($isHrRole($sig['signer_role'] ?? null)) {
                if ($hr === null) {
                    $hr = $sig;
                } elseif ($manager === null) {
                    $manager = $sig;
                } elseif ($employer === null) {
                    $employer = $sig;
                } else {
                    $extra[] = $sig;
                }
            } elseif ($isManagerRole($sig['signer_role'] ?? null)) {
                if ($manager === null) {
                    $manager = $sig;
                } elseif ($employer === null) {
                    $employer = $sig;
                } else {
                    $extra[] = $sig;
                }
            } else {
                if ($employer === null) {
                    $employer = $sig;
                } elseif ($manager === null) {
                    $manager = $sig;
                } elseif ($hr === null) {
                    $hr = $sig;
                } else {
                    $extra[] = $sig;
                }
            }
        }

        return ['hr' => $hr, 'manager' => $manager, 'employer' => $employer, 'employee' => $employee, 'extra' => $extra];
    }
}
