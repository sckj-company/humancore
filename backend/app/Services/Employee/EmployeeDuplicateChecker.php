<?php

namespace App\Services\Employee;

use App\Models\Employee;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

class EmployeeDuplicateChecker
{
    public const FIELD_LABELS = [
        'full_name' => 'Nome completo',
        'id_document_number' => 'Número de documento',
        'tax_id' => 'NIF',
        'social_security_id' => 'Nº de Segurança Social (INSS)',
        'email' => 'E-mail',
    ];

    public function normalizeName(?string $firstName, ?string $lastName = null): string
    {
        $combined = trim(preg_replace('/\s+/', ' ', trim((string) $firstName).' '.trim((string) $lastName)));
        if ($combined === '') {
            return '';
        }

        $ascii = trim(Str::ascii($combined));

        return $ascii !== '' ? mb_strtolower($ascii) : mb_strtolower($combined);
    }

    public function normalizeIdentifier(?string $value): string
    {
        $trimmed = trim((string) $value);
        if ($trimmed === '' || in_array($trimmed, ['-', '—', 'N/A', 'n/a'], true)) {
            return '';
        }

        $clean = preg_replace('/[\s.\-\/]+/', '', mb_strtoupper($trimmed));

        return $clean ?? '';
    }

    public function normalizeEmail(?string $value): string
    {
        return mb_strtolower(trim((string) $value));
    }

    /**
     * Verifica conflitos de duplicação para um payload de criação/edição dentro de um tenant.
     *
     * @param  array<string, mixed>  $data
     * @return array<int, array{field: string, error_field: string, label: string, message: string, existing_employee_id: int}>
     */
    public function findConflictsForPayload(int $tenantId, array $data, ?int $ignoreEmployeeId = null): array
    {
        if ($tenantId <= 0) {
            return [];
        }

        $targetFullName = $this->normalizeName($data['first_name'] ?? null, $data['last_name'] ?? null);
        $targetDoc = $this->normalizeIdentifier($data['id_document_number'] ?? null);
        $targetTaxId = $this->normalizeIdentifier($data['tax_id'] ?? null);
        $targetInss = $this->normalizeIdentifier($data['social_security_id'] ?? null);
        $targetEmail = $this->normalizeEmail($data['email'] ?? null);

        if ($targetFullName === '' && $targetDoc === '' && $targetTaxId === '' && $targetInss === '' && $targetEmail === '') {
            return [];
        }

        $existingEmployees = Employee::query()
            ->where('tenant_id', $tenantId)
            ->when($ignoreEmployeeId !== null, fn ($q) => $q->where('id', '!=', $ignoreEmployeeId))
            ->get(['id', 'employee_code', 'first_name', 'last_name', 'id_document_number', 'tax_id', 'social_security_id', 'email']);

        $conflicts = [];
        $addedFields = [];

        foreach ($existingEmployees as $existing) {
            $peerLabel = trim($existing->full_name.($existing->employee_code ? " ({$existing->employee_code})" : ''));

            if (! isset($addedFields['full_name']) && $targetFullName !== '') {
                $existingName = $this->normalizeName($existing->first_name, $existing->last_name);
                if ($existingName !== '' && $existingName === $targetFullName) {
                    $addedFields['full_name'] = true;
                    $conflicts[] = [
                        'field' => 'full_name',
                        'error_field' => 'first_name',
                        'label' => self::FIELD_LABELS['full_name'],
                        'message' => "Já existe um funcionário registado com este nome completo: {$peerLabel}.",
                        'existing_employee_id' => (int) $existing->id,
                    ];
                }
            }

            if (! isset($addedFields['id_document_number']) && $targetDoc !== '') {
                $existingDoc = $this->normalizeIdentifier($existing->id_document_number);
                if ($existingDoc !== '' && $existingDoc === $targetDoc) {
                    $addedFields['id_document_number'] = true;
                    $conflicts[] = [
                        'field' => 'id_document_number',
                        'error_field' => 'id_document_number',
                        'label' => self::FIELD_LABELS['id_document_number'],
                        'message' => "Já existe um funcionário registado com este número de documento ({$existing->id_document_number}): {$peerLabel}.",
                        'existing_employee_id' => (int) $existing->id,
                    ];
                }
            }

            if (! isset($addedFields['tax_id']) && $targetTaxId !== '') {
                $existingTaxId = $this->normalizeIdentifier($existing->tax_id);
                if ($existingTaxId !== '' && $existingTaxId === $targetTaxId) {
                    $addedFields['tax_id'] = true;
                    $conflicts[] = [
                        'field' => 'tax_id',
                        'error_field' => 'tax_id',
                        'label' => self::FIELD_LABELS['tax_id'],
                        'message' => "Já existe um funcionário registado com este NIF ({$existing->tax_id}): {$peerLabel}.",
                        'existing_employee_id' => (int) $existing->id,
                    ];
                }
            }

            if (! isset($addedFields['social_security_id']) && $targetInss !== '') {
                $existingInss = $this->normalizeIdentifier($existing->social_security_id);
                if ($existingInss !== '' && $existingInss === $targetInss) {
                    $addedFields['social_security_id'] = true;
                    $conflicts[] = [
                        'field' => 'social_security_id',
                        'error_field' => 'social_security_id',
                        'label' => self::FIELD_LABELS['social_security_id'],
                        'message' => "Já existe um funcionário registado com este nº de INSS ({$existing->social_security_id}): {$peerLabel}.",
                        'existing_employee_id' => (int) $existing->id,
                    ];
                }
            }

            if (! isset($addedFields['email']) && $targetEmail !== '') {
                $existingEmail = $this->normalizeEmail($existing->email);
                if ($existingEmail !== '' && $existingEmail === $targetEmail) {
                    $addedFields['email'] = true;
                    $conflicts[] = [
                        'field' => 'email',
                        'error_field' => 'email',
                        'label' => self::FIELD_LABELS['email'],
                        'message' => "Já existe um funcionário registado com este e-mail ({$existing->email}): {$peerLabel}.",
                        'existing_employee_id' => (int) $existing->id,
                    ];
                }
            }
        }

        return $conflicts;
    }

    /**
     * Deteta duplicações entre uma coleção de funcionários (ex.: na folha salarial).
     *
     * @param  Collection<int, Employee>  $employees
     * @return array{
     *     has_duplicates: bool,
     *     groups: array<int, array{
     *         field: string,
     *         label: string,
     *         value: string,
     *         employees: array<int, array{id: int, employee_code: string|null, full_name: string, id_document_number: string|null, tax_id: string|null}>
     *     }>,
     *     by_employee_id: array<int, array<int, array{
     *         field: string,
     *         label: string,
     *         value: string,
     *         peer_ids: array<int, int>,
     *         peer_names: array<int, string>
     *     }>>
     * }
     */
    public function detectDuplicatesInEmployees(Collection $employees): array
    {
        $buckets = [
            'full_name' => [],
            'id_document_number' => [],
            'tax_id' => [],
            'social_security_id' => [],
            'email' => [],
        ];

        $displayValues = [];

        foreach ($employees as $emp) {
            if (! $emp instanceof Employee) {
                continue;
            }

            $keys = [
                'full_name' => [$this->normalizeName($emp->first_name, $emp->last_name), $emp->full_name],
                'id_document_number' => [$this->normalizeIdentifier($emp->id_document_number), (string) $emp->id_document_number],
                'tax_id' => [$this->normalizeIdentifier($emp->tax_id), (string) $emp->tax_id],
                'social_security_id' => [$this->normalizeIdentifier($emp->social_security_id), (string) $emp->social_security_id],
                'email' => [$this->normalizeEmail($emp->email), (string) $emp->email],
            ];

            foreach ($keys as $field => [$norm, $raw]) {
                if ($norm === '') {
                    continue;
                }
                $buckets[$field][$norm][] = $emp;
                $displayValues[$field][$norm] ??= trim($raw);
            }
        }

        $groups = [];
        $byEmployeeId = [];

        foreach ($buckets as $field => $norms) {
            foreach ($norms as $norm => $matched) {
                if (count($matched) < 2) {
                    continue;
                }

                $label = self::FIELD_LABELS[$field] ?? $field;
                $value = $displayValues[$field][$norm] ?? $norm;

                $empEntries = array_map(fn (Employee $e) => [
                    'id' => (int) $e->id,
                    'employee_code' => $e->employee_code,
                    'full_name' => $e->full_name,
                    'id_document_number' => $e->id_document_number,
                    'tax_id' => $e->tax_id,
                ], $matched);

                $groups[] = [
                    'field' => $field,
                    'label' => $label,
                    'value' => $value,
                    'employees' => $empEntries,
                ];

                foreach ($matched as $emp) {
                    $peers = array_values(array_filter($matched, fn (Employee $other) => (int) $other->id !== (int) $emp->id));
                    $byEmployeeId[(int) $emp->id][] = [
                        'field' => $field,
                        'label' => $label,
                        'value' => $value,
                        'peer_ids' => array_map(fn (Employee $p) => (int) $p->id, $peers),
                        'peer_names' => array_map(
                            fn (Employee $p) => trim($p->full_name.($p->employee_code ? " ({$p->employee_code})" : '')),
                            $peers
                        ),
                    ];
                }
            }
        }

        return [
            'has_duplicates' => count($groups) > 0,
            'groups' => $groups,
            'by_employee_id' => $byEmployeeId,
        ];
    }

    /**
     * @param  array<int, array{field: string, label: string, value: string, employees: array<int, array{id: int, employee_code: string|null, full_name: string}>}>  $groups
     */
    public function formatBlockingMessage(array $groups): string
    {
        $parts = array_map(function (array $group): string {
            $names = array_map(
                fn (array $e) => trim($e['full_name'].($e['employee_code'] ? " [{$e['employee_code']}]" : '')),
                $group['employees']
            );

            return "{$group['label']} ({$group['value']}): ".implode(', ', $names);
        }, array_slice($groups, 0, 5));

        $suffix = count($groups) > 5 ? ' ...' : '';

        return 'Processamento bloqueado: existem funcionários duplicados — '.implode('; ', $parts).$suffix.'. Corrija ou remova os registos duplicados antes de processar a folha.';
    }
}
