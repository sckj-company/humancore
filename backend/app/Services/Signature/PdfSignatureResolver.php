<?php

namespace App\Services\Signature;

use App\Models\Deduction;
use App\Models\EmployeeContract;
use App\Models\EmployeeDocument;
use App\Models\EmployeeEducation;
use App\Models\LeaveRequest;
use App\Models\PayrollPeriod;
use App\Models\PayrollRecord;
use App\Models\SignatureRequest;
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
     * @param  array<string, mixed>  $data
     * @return array<int, array<string, mixed>>
     */
    public static function resolveFromViewData(array $data): array
    {
        if (isset($data['digitalSignatures']) && is_array($data['digitalSignatures'])) {
            return $data['digitalSignatures'];
        }

        $candidates = [
            $data['period'] ?? null,
            $data['leave'] ?? null,
            $data['deduction'] ?? null,
            $data['contract'] ?? null,
            $data['education'] ?? null,
            $data['document'] ?? null,
        ];

        foreach ($candidates as $candidate) {
            if ($candidate instanceof PayrollPeriod
                || $candidate instanceof LeaveRequest
                || $candidate instanceof Deduction
                || $candidate instanceof EmployeeContract
                || $candidate instanceof EmployeeEducation
                || $candidate instanceof EmployeeDocument
            ) {
                return self::forModel($candidate);
            }
        }

        $record = $data['record'] ?? null;
        if ($record instanceof PayrollRecord && $record->period) {
            return self::forModel($record->period);
        }

        $records = $data['records'] ?? null;
        if ($records instanceof Collection) {
            $first = $records->first();
            if ($first instanceof PayrollRecord && $first->period) {
                return self::forModel($first->period);
            }
        }

        return [];
    }

    /**
     * @param  array<int, array<string, mixed>>  $signatures
     * @return array{hr: ?array<string, mixed>, employer: ?array<string, mixed>, employee: ?array<string, mixed>, extra: array<int, array<string, mixed>>}
     */
    public static function splitTwoSlots(array $signatures): array
    {
        if ($signatures === []) {
            return ['hr' => null, 'employer' => null, 'employee' => null, 'extra' => []];
        }

        $isHrRole = static fn (?string $role): bool => $role !== null
            && preg_match('/\b(rh|hr|recursos\s+humanos|operador|processamento)\b/i', $role) === 1;

        $hr = null;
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
                } elseif ($employer === null) {
                    $employer = $sig;
                } else {
                    $extra[] = $sig;
                }
            } else {
                if ($employer === null) {
                    $employer = $sig;
                } elseif ($hr === null) {
                    $hr = $sig;
                } else {
                    $extra[] = $sig;
                }
            }
        }

        return ['hr' => $hr, 'employer' => $employer, 'employee' => $employee, 'extra' => $extra];
    }
}
