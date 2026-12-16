<?php

namespace App\Http\Resources\V1;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class EmployeeListResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $user = $request->user();
        $isSelf = $user && (int) $user->employee_id === (int) $this->id;
        $canSalary = ! $user || $isSelf || $user->hasFieldPermission('employee', 'salary', 'view') || $user->hasFieldPermission('contract', 'base_salary', 'view');
        $canContact = ! $user || $isSelf || $user->hasFieldPermission('employee', 'contact_address', 'view');
        $canOrg = ! $user || $isSelf || $user->hasFieldPermission('employee', 'organization', 'view');

        $departments = $canOrg ? $this->resolvedDepartmentsPayload() : [];

        return [
            'id' => $this->id,
            'employee_code' => $this->employee_code,
            'sort_order' => $this->sort_order,
            'full_name' => $this->full_name,
            'email' => $canContact ? $this->email : null,
            'phone' => $canContact ? $this->phone : null,
            'photo_path' => $this->photo_path,
            'status' => $this->status,
            'hide_from_listing' => (bool) $this->hide_from_listing,
            'is_in_rent' => (bool) $this->is_in_rent,
            'foreign_residency_type' => $this->foreign_residency_type,
            'is_foreign' => $this->isForeign(),
            'approval_status' => $this->approval_status ?? 'approved',
            'approved_at' => $this->approved_at?->toIso8601String(),
            'hired_at' => $canOrg ? $this->hired_at?->format('Y-m-d') : null,
            'department_id' => $canOrg ? $this->department_id : null,
            'department' => $canOrg ? $this->whenLoaded('department', fn () => $this->department?->name) : null,
            'department_ids' => $canOrg ? array_column($departments, 'id') : [],
            'departments' => $departments,
            'position_id' => $canOrg ? $this->position_id : null,
            'position' => $canOrg ? $this->whenLoaded('position', fn () => $this->position?->title) : null,
            'active_contract' => $this->whenLoaded('activeContract', fn () => $this->activeContract ? [
                'base_salary' => $canSalary ? $this->activeContract->base_salary : null,
                'contract_type' => $this->activeContract->contract_type,
                'end_date' => $this->activeContract->end_date?->format('Y-m-d'),
                'is_active' => $this->activeContract->is_active,
                'is_homologated' => (bool) $this->activeContract->is_homologated,
            ] : null),
            'contract_days_remaining' => $this->whenLoaded(
                'activeContract',
                fn () => $this->activeContract?->end_date
                    ? (int) today()->diffInDays($this->activeContract->end_date->copy()->startOfDay(), false)
                    : null,
            ),
            'is_contract_expired' => $this->when(
                $this->relationLoaded('activeContract') || $this->relationLoaded('latestContract'),
                fn () => $this->isContractExpired(),
            ),
            'main_documents' => $this->whenLoaded('documents', fn () => $this->resolveMainDocuments()),
        ];
    }

    protected function resolveMainDocuments(): array
    {
        $docs = $this->documents;
        $findDoc = function (array $types, string $namePattern) use ($docs): ?array {
            $match = $docs->first(function ($doc) use ($types, $namePattern): bool {
                $type = strtolower((string) $doc->document_type);
                $name = (string) ($doc->name ?? '');

                return in_array($type, $types, true) || preg_match($namePattern, $name) === 1;
            });

            if (! $match || empty($match->file_path)) {
                return null;
            }

            $url = str_starts_with($match->file_path, 'http://') || str_starts_with($match->file_path, 'https://')
                ? $match->file_path
                : url($match->file_path);

            return [
                'id' => $match->id,
                'name' => $match->name,
                'document_type' => $match->document_type,
                'url' => $url,
            ];
        };

        return [
            'id_card' => $findDoc(['id_card', 'id_card_front', 'id_card_back', 'id', 'bi'], '/bilhete|identidade|\bbi\b/i'),
            'criminal_record' => $findDoc(['criminal_record', 'registo_criminal'], '/criminal/i'),
            'residence_proof' => $findDoc(['residence_proof', 'residence_certificate', 'atestado_residencia'], '/resid[eê]ncia|atestado/i'),
        ];
    }

    protected function isContractExpired(): bool
    {
        if ($this->status !== 'active') {
            return false;
        }

        $contract = $this->activeContract ?? $this->latestContract;

        return $contract !== null
            && $contract->end_date !== null
            && $contract->end_date->lt(today());
    }
}
