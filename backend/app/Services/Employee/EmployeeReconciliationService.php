<?php

namespace App\Services\Employee;

use App\Models\Employee;
use App\Models\EmployeeContract;
use App\Models\Tenant;
use App\Services\Payroll\PayrollInssComparisonService;
use Carbon\Carbon;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;
use RuntimeException;
use Symfony\Component\Process\Process;

class EmployeeReconciliationService
{
    public const RECONCILABLE_FIELDS = [
        'first_name' => 'Primeiro Nome',
        'last_name' => 'Apelido',
        'id_document_type' => 'Tipo de Documento',
        'id_document_number' => 'Nº Documento (BI / Passaporte)',
        'id_document_expiry' => 'Validade do Documento',
        'tax_id' => 'NIF',
        'social_security_id' => 'Nº INSS / Seg. Social',
        'phone' => 'Telefone',
        'alternative_phone' => 'Telefone Alternativo',
        'email' => 'Email',
        'birth_date' => 'Data de Nascimento',
        'gender' => 'Género',
        'marital_status' => 'Estado Civil',
        'nationality' => 'Nacionalidade',
        'address' => 'Morada',
        'city' => 'Cidade / Município',
        'state' => 'Província / Estado',
        'hired_at' => 'Data de Admissão',
        'base_salary' => 'Salário Base',
        'status' => 'Estado',
    ];

    public function __construct(
        protected EmployeeDuplicateChecker $duplicateChecker
    ) {}

    /**
     * Analisa um ficheiro PDF ou Excel/CSV e compara com os funcionários existentes do cliente.
     *
     * @return array<string, mixed>
     */
    public function preview(Tenant $tenant, UploadedFile $file): array
    {
        return $this->previewFiles($tenant, [$file]);
    }

    /**
     * Analisa um ou mais ficheiros PDF ou Excel/CSV da mesma empresa e compara os dados combinados com o sistema.
     *
     * @param  array<int, UploadedFile>  $files
     * @return array<string, mixed>
     */
    public function previewFiles(Tenant $tenant, array $files): array
    {
        $parsedRows = [];
        foreach ($files as $file) {
            foreach ($this->parseFile($file) as $row) {
                $parsedRows[] = $row;
            }
        }

        if (count($files) > 1 && count($parsedRows) > 1) {
            $parsedRows = $this->mergeDuplicateParsedRowsAcrossFiles($parsedRows);
        }

        if (count($parsedRows) === 0) {
            throw new RuntimeException('Não foi possível extrair registos de funcionários dos ficheiros enviados. Verifique se os documentos contêm uma tabela legível.');
        }

        $systemEmployees = Employee::withoutGlobalScopes()
            ->where('tenant_id', $tenant->id)
            ->with(['activeContract', 'latestContract'])
            ->orderBy('first_name')
            ->orderBy('last_name')
            ->get();

        // Build candidate pairs (docIndex, empIndex, score, reasons)
        $candidates = [];
        foreach ($parsedRows as $docIdx => $docRow) {
            foreach ($systemEmployees as $empIdx => $employee) {
                [$score, $reasons] = $this->scoreMatch($docRow, $employee);
                if ($score >= 45) {
                    $candidates[] = [
                        'doc_idx' => $docIdx,
                        'emp_idx' => $empIdx,
                        'score' => $score,
                        'reasons' => $reasons,
                    ];
                }
            }
        }

        usort($candidates, static fn (array $a, array $b): int => $b['score'] <=> $a['score']);

        $matchedDocIndices = [];
        $matchedEmpIndices = [];
        $matchedPairs = [];

        foreach ($candidates as $candidate) {
            if (isset($matchedDocIndices[$candidate['doc_idx']]) || isset($matchedEmpIndices[$candidate['emp_idx']])) {
                continue;
            }
            $matchedDocIndices[$candidate['doc_idx']] = true;
            $matchedEmpIndices[$candidate['emp_idx']] = true;
            $matchedPairs[$candidate['doc_idx']] = $candidate;
        }

        $matchedItems = [];
        $unmatchedDocumentRows = [];

        foreach ($parsedRows as $docIdx => $docRow) {
            if (! isset($matchedPairs[$docIdx])) {
                $unmatchedDocumentRows[] = [
                    'row_index' => $docIdx + 1,
                    'full_name' => $this->composeFullName($docRow['first_name'] ?? '', $docRow['last_name'] ?? ''),
                    'parsed_fields' => $this->extractReconcilableValues($docRow),
                ];
                continue;
            }

            $pair = $matchedPairs[$docIdx];
            /** @var Employee $employee */
            $employee = $systemEmployees[$pair['emp_idx']];
            $before = $this->extractEmployeeSnapshot($employee);
            $docValues = $this->extractReconcilableValues($docRow);
            $after = $this->mergeAfterValues($before, $docValues);
            $plannedActions = $this->describePlannedContractAndStatusActions($employee, $after);

            $changes = [];
            $changedCount = 0;
            foreach (self::RECONCILABLE_FIELDS as $field => $label) {
                $oldVal = $before[$field] ?? '';
                $newVal = $after[$field] ?? '';
                $isChanged = $this->valuesDiffer($oldVal, $newVal);
                if ($isChanged) {
                    $changedCount++;
                }
                $changes[$field] = [
                    'field' => $field,
                    'label' => $label,
                    'before' => $oldVal,
                    'after' => $newVal,
                    'changed' => $isChanged,
                ];
            }

            $hasChanges = $changedCount > 0 || $plannedActions !== [];
            $score = (int) round($pair['score']);
            $confidence = match (true) {
                $score >= 90 => 'exact',
                $score >= 70 => 'high',
                default => 'partial',
            };

            $matchedItems[] = [
                'employee_id' => $employee->id,
                'employee_code' => $employee->employee_code,
                'system_full_name' => $this->composeFullName($employee->first_name, $employee->last_name),
                'document_full_name' => $this->composeFullName($docRow['first_name'] ?? '', $docRow['last_name'] ?? ''),
                'row_index' => $docIdx + 1,
                'match_score' => $score,
                'match_confidence' => $confidence,
                'match_reasons' => $pair['reasons'],
                'has_changes' => $hasChanges,
                'changed_fields_count' => $changedCount,
                'planned_actions' => $plannedActions,
                'before' => $before,
                'after' => $after,
                'changes' => array_values($changes),
            ];
        }

        // Sort matched items: those with changes first, then partial matches, then exact aligned
        usort($matchedItems, static function (array $a, array $b): int {
            if ($a['has_changes'] !== $b['has_changes']) {
                return $a['has_changes'] ? -1 : 1;
            }
            return $a['row_index'] <=> $b['row_index'];
        });

        $systemEmployeesList = $systemEmployees->map(fn (Employee $emp): array => [
            'id' => $emp->id,
            'employee_code' => $emp->employee_code,
            'full_name' => $this->composeFullName($emp->first_name, $emp->last_name),
            'id_document_number' => $emp->id_document_number,
            'tax_id' => $emp->tax_id,
            'social_security_id' => $emp->social_security_id,
            'before' => $this->extractEmployeeSnapshot($emp),
        ])->values()->all();

        $withChangesCount = count(array_filter($matchedItems, static fn (array $item): bool => $item['has_changes']));
        $partialCount = count(array_filter($matchedItems, static fn (array $item): bool => $item['match_confidence'] === 'partial'));

        return [
            'tenant' => [
                'id' => $tenant->id,
                'name' => $tenant->name,
            ],
            'summary' => [
                'total_document_rows' => count($parsedRows),
                'total_system_employees' => $systemEmployees->count(),
                'matched_total' => count($matchedItems),
                'matched_with_changes' => $withChangesCount,
                'matched_without_changes' => count($matchedItems) - $withChangesCount,
                'partial_matches' => $partialCount,
                'unmatched_document_rows' => count($unmatchedDocumentRows),
            ],
            'items' => $matchedItems,
            'unmatched_document_rows' => $unmatchedDocumentRows,
            'system_employees' => $systemEmployeesList,
            'field_labels' => self::RECONCILABLE_FIELDS,
        ];
    }

    /**
     * Persiste as atualizações confirmadas/editadas pelo utilizador.
     *
     * @param  array<int, array{employee_id: int, fields: array<string, mixed>}>  $updates
     * @return array<string, mixed>
     */
    public function apply(Tenant $tenant, array $updates): array
    {
        $updatedIds = [];
        $skippedCount = 0;
        $deactivatedCount = 0;
        $reactivatedCount = 0;
        $contractsCreatedCount = 0;
        $contractsUpdatedCount = 0;
        $contractsDeactivatedCount = 0;
        $changeLogs = [];
        $errors = [];

        DB::transaction(function () use (
            $tenant,
            $updates,
            &$updatedIds,
            &$skippedCount,
            &$deactivatedCount,
            &$reactivatedCount,
            &$contractsCreatedCount,
            &$contractsUpdatedCount,
            &$contractsDeactivatedCount,
            &$changeLogs,
            &$errors
        ): void {
            foreach ($updates as $item) {
                $employeeId = (int) ($item['employee_id'] ?? 0);
                $fields = is_array($item['fields'] ?? null) ? $item['fields'] : [];

                if ($employeeId <= 0) {
                    $skippedCount++;
                    continue;
                }

                /** @var Employee|null $employee */
                $employee = Employee::withoutGlobalScopes()
                    ->where('tenant_id', $tenant->id)
                    ->find($employeeId);

                if (! $employee) {
                    $errors[] = [
                        'employee_id' => $employeeId,
                        'message' => "Funcionário #{$employeeId} não encontrado nesta empresa.",
                    ];
                    continue;
                }

                $payload = $this->sanitizeUpdatePayload($fields);
                $hasSalaryInput = array_key_exists('base_salary', $fields) && trim((string) ($fields['base_salary'] ?? '')) !== '';
                $parsedSalary = $hasSalaryInput ? $this->parseSalaryValue($fields['base_salary']) : null;

                if ($payload === [] && $parsedSalary === null) {
                    $skippedCount++;
                    continue;
                }

                // Check for duplicate conflicts within this tenant before saving
                $mergedForCheck = [
                    'first_name' => $payload['first_name'] ?? $employee->first_name,
                    'last_name' => array_key_exists('last_name', $payload) ? $payload['last_name'] : $employee->last_name,
                    'id_document_number' => array_key_exists('id_document_number', $payload) ? $payload['id_document_number'] : $employee->id_document_number,
                    'tax_id' => array_key_exists('tax_id', $payload) ? $payload['tax_id'] : $employee->tax_id,
                    'social_security_id' => array_key_exists('social_security_id', $payload) ? $payload['social_security_id'] : $employee->social_security_id,
                    'email' => array_key_exists('email', $payload) ? $payload['email'] : $employee->email,
                ];

                $conflicts = $this->duplicateChecker->findConflictsForPayload((int) $tenant->id, $mergedForCheck, (int) $employee->id);
                if ($conflicts !== []) {
                    $errors[] = [
                        'employee_id' => $employee->id,
                        'name' => $this->composeFullName($employee->first_name, $employee->last_name),
                        'message' => $conflicts[0]['message'] ?? 'Conflito de duplicação com outro funcionário da empresa.',
                    ];
                    continue;
                }

                $actions = [];
                $dirty = false;
                $previousStatus = $employee->status;

                foreach ($payload as $key => $val) {
                    if ($key === 'status') {
                        continue;
                    }
                    $currentVal = $this->formatFieldValue($employee->{$key});
                    $nextVal = $val === null ? '' : (string) $val;
                    if ($this->valuesDiffer($currentVal, $nextVal)) {
                        $employee->{$key} = $val;
                        $dirty = true;
                        $label = self::RECONCILABLE_FIELDS[$key] ?? $key;
                        $actions[] = "{$label} atualizado";
                    }
                }

                // Handle salary, activation/deactivation and contract lifecycle
                if ($parsedSalary !== null) {
                    if ($parsedSalary <= 0.0) {
                        if ($employee->status !== 'inactive') {
                            $employee->status = 'inactive';
                            $dirty = true;
                            $deactivatedCount++;
                            $actions[] = 'Funcionário desativado (salário 0 no documento)';
                        }

                        $activeContracts = EmployeeContract::withoutGlobalScopes()
                            ->where('tenant_id', $tenant->id)
                            ->where('employee_id', $employee->id)
                            ->where('is_active', true)
                            ->get();

                        foreach ($activeContracts as $contract) {
                            $contract->is_active = false;
                            $contract->save();
                            $contractsDeactivatedCount++;
                            $dirty = true;
                        }
                        if ($activeContracts->isNotEmpty()) {
                            $actions[] = 'Contrato ativo desativado';
                        }
                    } else {
                        if ($previousStatus !== 'active') {
                            $employee->status = 'active';
                            $employee->termination_at = null;
                            $employee->termination_reason = null;
                            $dirty = true;
                            $reactivatedCount++;
                            $actions[] = 'Funcionário reativado (veio com salário no documento)';
                        }

                        /** @var EmployeeContract|null $activeContract */
                        $activeContract = EmployeeContract::withoutGlobalScopes()
                            ->where('tenant_id', $tenant->id)
                            ->where('employee_id', $employee->id)
                            ->where('is_active', true)
                            ->latest('id')
                            ->first();

                        $isExpired = $activeContract !== null
                            && $activeContract->end_date !== null
                            && $activeContract->end_date->isPast();

                        if ($activeContract === null || $isExpired) {
                            if ($activeContract !== null && $isExpired) {
                                $activeContract->is_active = false;
                                $activeContract->save();
                            }

                            /** @var EmployeeContract|null $latestContract */
                            $latestContract = EmployeeContract::withoutGlobalScopes()
                                ->where('tenant_id', $tenant->id)
                                ->where('employee_id', $employee->id)
                                ->latest('id')
                                ->first();

                            EmployeeContract::withoutGlobalScopes()->create([
                                'tenant_id' => $tenant->id,
                                'employee_id' => $employee->id,
                                'position_id' => $latestContract?->position_id ?? $employee->position_id,
                                'department_id' => $latestContract?->department_id ?? $employee->department_id,
                                'manager_id' => $latestContract?->manager_id ?? $employee->manager_id,
                                'contract_type' => $latestContract?->contract_type ?? 'permanent',
                                'base_salary' => $parsedSalary,
                                'salary_frequency' => $latestContract?->salary_frequency ?? 'monthly',
                                'work_hours_per_week' => $latestContract?->work_hours_per_week ?? 40,
                                'start_date' => now()->toDateString(),
                                'end_date' => null,
                                'is_active' => true,
                                'notes' => 'Contrato atribuído automaticamente via conciliação de dados.',
                            ]);

                            $contractsCreatedCount++;
                            $dirty = true;
                            $actions[] = 'Novo contrato criado com salário de '.$this->formatMoney($parsedSalary);
                        } elseif (abs((float) $activeContract->base_salary - $parsedSalary) >= 0.01) {
                            $oldSalary = (float) $activeContract->base_salary;
                            $activeContract->base_salary = $parsedSalary;
                            $activeContract->save();

                            $contractsUpdatedCount++;
                            $dirty = true;
                            $actions[] = 'Salário atualizado de '.$this->formatMoney($oldSalary).' para '.$this->formatMoney($parsedSalary);
                        }
                    }
                } elseif (isset($payload['status']) && $this->valuesDiffer((string) $employee->status, (string) $payload['status'])) {
                    $employee->status = $payload['status'];
                    $dirty = true;
                    $actions[] = 'Estado alterado para '.$payload['status'];
                }

                if (! $dirty) {
                    $skippedCount++;
                    continue;
                }

                $employee->save();
                $updatedIds[] = $employee->id;
                $changeLogs[] = [
                    'employee_id' => $employee->id,
                    'name' => $this->composeFullName($employee->first_name, $employee->last_name),
                    'actions' => $actions,
                ];
            }
        });

        return [
            'updated_count' => count($updatedIds),
            'skipped_count' => $skippedCount,
            'deactivated_count' => $deactivatedCount,
            'reactivated_count' => $reactivatedCount,
            'contracts_created_count' => $contractsCreatedCount,
            'contracts_updated_count' => $contractsUpdatedCount,
            'contracts_deactivated_count' => $contractsDeactivatedCount,
            'change_logs' => $changeLogs,
            'updated_ids' => $updatedIds,
            'errors' => $errors,
        ];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function parseFile(UploadedFile $file): array
    {
        $ext = strtolower($file->getClientOriginalExtension() ?: $file->guessExtension() ?: '');

        if ($ext === 'pdf') {
            $text = '';
            try {
                $text = $this->extractPdfText($file);
            } catch (RuntimeException $e) {
                if (! filled(config('services.groq.key'))) {
                    throw $e;
                }
            }

            $rows = $text !== '' ? $this->parsePdfText($text) : [];
            if ($rows === [] && filled(config('services.groq.key'))) {
                try {
                    $aiParsed = app(PayrollInssComparisonService::class)->parseInssPdfWithAi($file, $text !== '' ? $text : null);
                    foreach (($aiParsed['rows'] ?? []) as $row) {
                        $record = $this->finalizeParsedRecord([
                            'full_name' => (string) ($row['name'] ?? ''),
                            'social_security_id' => (string) ($row['social_security_id'] ?? ''),
                            'base_salary' => isset($row['base_salary']) ? number_format((float) $row['base_salary'], 2, '.', '') : '',
                        ]);
                        if ($this->isValidParsedRecord($record)) {
                            $rows[] = $record;
                        }
                    }
                } catch (\Throwable) {
                    // Fallback silencioso caso a IA falhe
                }
            }

            return $rows;
        }

        if (in_array($ext, ['xlsx', 'xls', 'csv'], true)) {
            return $this->parseSpreadsheet($file);
        }

        throw new RuntimeException("Formato de ficheiro não suportado: .{$ext}");
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    protected function parseSpreadsheet(UploadedFile $file): array
    {
        $realPath = $file->getRealPath();
        if (! $realPath || ! is_file($realPath)) {
            throw new RuntimeException('Ficheiro Excel/CSV inválido ou inacessível.');
        }

        $spreadsheet = IOFactory::load($realPath);
        $sheet = $spreadsheet->getActiveSheet();
        $highestRow = $sheet->getHighestDataRow();
        $highestColumn = $sheet->getHighestDataColumn();

        if ($highestRow < 2) {
            return [];
        }

        $rawRows = $sheet->rangeToArray("A1:{$highestColumn}{$highestRow}", null, true, false, false);

        // Locate header row in the first 25 rows (prefer rows with >= 2 recognized columns so metadata like "Nome: | Company" is skipped)
        $headerRowIndex = null;
        $columnMap = [];
        $fallbackHeaderIndex = null;
        $fallbackColumnMap = [];

        for ($r = 0; $r < min(25, count($rawRows)); $r++) {
            $candidateMap = [];
            $recognizedCount = 0;
            foreach ($rawRows[$r] as $colIdx => $cell) {
                $canonical = $this->mapHeaderToField((string) ($cell ?? ''));
                if ($canonical !== null) {
                    $candidateMap[$colIdx] = $canonical;
                    $recognizedCount++;
                }
            }
            if ($recognizedCount >= 2) {
                $headerRowIndex = $r;
                $columnMap = $candidateMap;
                break;
            }
            if ($fallbackHeaderIndex === null && $recognizedCount === 1 && in_array('full_name', $candidateMap, true)) {
                $fallbackHeaderIndex = $r;
                $fallbackColumnMap = $candidateMap;
            }
        }

        if ($headerRowIndex === null && $fallbackHeaderIndex !== null) {
            $headerRowIndex = $fallbackHeaderIndex;
            $columnMap = $fallbackColumnMap;
        }

        if ($headerRowIndex === null || $columnMap === []) {
            return [];
        }

        $rows = [];
        for ($r = $headerRowIndex + 1; $r < count($rawRows); $r++) {
            $rawRow = $rawRows[$r];
            $record = [];
            $hasAnyValue = false;

            foreach ($columnMap as $colIdx => $field) {
                $cellVal = $rawRow[$colIdx] ?? null;
                $normalized = $this->normalizeCellValue($field, $cellVal);
                if ($normalized !== '') {
                    $hasAnyValue = true;
                }
                if (! isset($record[$field]) || $record[$field] === '') {
                    $record[$field] = $normalized;
                }
            }

            if (! $hasAnyValue) {
                continue;
            }

            // Skip summary/footer rows such as "Total de Remunerações", "Total Parcela Segurado 3%", etc.
            $rawNameCheck = mb_strtolower(trim((string) ($record['full_name'] ?? $record['first_name'] ?? '')));
            $rawFirstCell = mb_strtolower(trim((string) ($rawRow[0] ?? '')));
            if (
                preg_match('/^(total|subtotal)\b/iu', $rawNameCheck)
                || preg_match('/^(total|subtotal)\b/iu', $rawFirstCell)
            ) {
                continue;
            }

            $normalizedRecord = $this->finalizeParsedRecord($record);
            if ($this->isValidParsedRecord($normalizedRecord)) {
                $rows[] = $normalizedRecord;
            }
        }

        return $rows;
    }

    protected function extractPdfText(UploadedFile $pdfFile): string
    {
        $realPath = $pdfFile->getRealPath();
        if (! $realPath || ! is_file($realPath)) {
            throw new RuntimeException('Ficheiro PDF inválido ou inacessível.');
        }

        $process = new Process(['pdftotext', '-layout', $realPath, '-']);
        $process->setTimeout(60);
        $process->run();

        if (! $process->isSuccessful()) {
            throw new RuntimeException('Não foi possível ler o PDF enviado: '.trim($process->getErrorOutput()));
        }

        return $process->getOutput();
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function parsePdfText(string $text): array
    {
        // Tier 0: Detect Angolan INSS Virtual "Folha de Remunerações" PDFs (prevents 8%/3% rate columns from leaking into NIF/INSS)
        $inssParsed = app(PayrollInssComparisonService::class)->parseInssVirtualPdf($text);
        if (! empty($inssParsed['rows'])) {
            $inssRows = [];
            foreach ($inssParsed['rows'] as $row) {
                $record = $this->finalizeParsedRecord([
                    'full_name' => (string) ($row['name'] ?? ''),
                    'social_security_id' => (string) ($row['social_security_id'] ?? ''),
                    'base_salary' => isset($row['base_salary']) ? number_format((float) $row['base_salary'], 2, '.', '') : '',
                ]);
                if ($this->isValidParsedRecord($record)) {
                    $inssRows[] = $record;
                }
            }
            if ($inssRows !== []) {
                return $inssRows;
            }
        }

        $text = str_replace("\f", "\n", $text);
        $lines = preg_split("/\r\n|\n|\r/", $text) ?: [];

        // Tier 1: Look for a tabular header line
        $headerLineIdx = null;
        $headerColumns = [];

        foreach ($lines as $idx => $line) {
            if (trim($line) === '') {
                continue;
            }
            $detected = $this->detectPdfHeaderColumns($line);
            if (count($detected) >= 2) {
                $headerLineIdx = $idx;
                $headerColumns = $detected;
                break;
            }
        }

        $rows = [];
        if ($headerLineIdx !== null) {
            for ($i = $headerLineIdx + 1; $i < count($lines); $i++) {
                $line = $lines[$i];
                $trimmed = trim($line);
                if ($trimmed === '' || $this->isPdfNoiseLine($trimmed)) {
                    continue;
                }
                // Skip repeated table headers on subsequent pages and refresh column offsets
                $repeatedHeader = $this->detectPdfHeaderColumns($line);
                if (count($repeatedHeader) >= 2) {
                    $headerColumns = $repeatedHeader;
                    continue;
                }

                $record = $this->slicePdfLineByColumns($line, $headerColumns);
                $normalized = $this->finalizeParsedRecord($record);
                if ($this->isValidParsedRecord($normalized)) {
                    $rows[] = $normalized;
                }
            }
        }

        // Tier 2: Heuristic fallback if no header-based rows were extracted
        if ($rows === []) {
            foreach ($lines as $line) {
                $trimmed = trim($line);
                if ($trimmed === '' || $this->isPdfNoiseLine($trimmed)) {
                    continue;
                }
                $record = $this->parsePdfLineHeuristically($trimmed);
                if ($record !== null) {
                    $normalized = $this->finalizeParsedRecord($record);
                    if ($this->isValidParsedRecord($normalized)) {
                        $rows[] = $normalized;
                    }
                }
            }
        }

        return $rows;
    }

    /**
     * @return array<int, array{field: string, start: int, end: int|null}>
     */
    private function detectPdfHeaderColumns(string $line): array
    {
        // Split header line by 2+ spaces, recording character offsets
        if (! preg_match_all('/\S+(?:\s\S+)*/u', $line, $matches, PREG_OFFSET_CAPTURE)) {
            return [];
        }

        $cols = [];
        foreach ($matches[0] as [$text, $byteOffset]) {
            $field = $this->mapHeaderToField($text);
            if ($field !== null) {
                $charOffset = mb_strlen(substr($line, 0, $byteOffset), 'UTF-8');
                $cols[] = [
                    'field' => $field,
                    'start' => $charOffset,
                    'end' => null,
                ];
            }
        }

        // Compute slice boundaries
        for ($i = 0; $i < count($cols); $i++) {
            $cols[$i]['start'] = $i === 0 ? 0 : max(0, $cols[$i]['start'] - 2);
            if (isset($cols[$i + 1])) {
                $cols[$i]['end'] = max($cols[$i]['start'], $cols[$i + 1]['start'] - 2);
            }
        }

        return $cols;
    }

    /**
     * @param  array<int, array{field: string, start: int, end: int|null}>  $columns
     * @return array<string, string>
     */
    private function slicePdfLineByColumns(string $line, array $columns): array
    {
        $record = [];
        $lineLen = mb_strlen($line, 'UTF-8');

        foreach ($columns as $col) {
            $start = $col['start'];
            if ($start >= $lineLen) {
                continue;
            }
            $length = $col['end'] !== null ? max(0, $col['end'] - $start) : null;
            $slice = $length !== null
                ? mb_substr($line, $start, $length, 'UTF-8')
                : mb_substr($line, $start, null, 'UTF-8');

            $val = trim($slice);
            if ($val !== '') {
                $record[$col['field']] = $this->normalizeCellValue($col['field'], $val);
            }
        }

        return $record;
    }

    /**
     * @return array<string, string>|null
     */
    private function parsePdfLineHeuristically(string $line): ?array
    {
        $parts = preg_split('/\s{2,}/u', $line) ?: [];
        if (count($parts) < 2) {
            return null;
        }

        $record = [];
        $nameCandidates = [];

        foreach ($parts as $part) {
            $part = trim($part);
            if ($part === '') {
                continue;
            }

            // Skip pure row index like "1", "01", "12."
            if (preg_match('/^\d{1,4}\.?$/', $part)) {
                continue;
            }

            if (! isset($record['email']) && filter_var($part, FILTER_VALIDATE_EMAIL)) {
                $record['email'] = strtolower($part);
                continue;
            }

            // Angolan BI pattern: 9 digits + 2 letters + 3 digits
            if (! isset($record['id_document_number']) && preg_match('/^\d{9}[A-Z]{2}\d{3}$/i', str_replace([' ', '-'], '', $part))) {
                $record['id_document_number'] = strtoupper(str_replace([' ', '-'], '', $part));
                $record['id_document_type'] = $record['id_document_type'] ?? 'BI';
                continue;
            }

            // Date pattern
            $parsedDate = $this->parseDateValue($part);
            if ($parsedDate !== '' && ! isset($record['birth_date'])) {
                $record['birth_date'] = $parsedDate;
                continue;
            }

            // Phone pattern (9 digits starting with 9 or +244)
            $digits = preg_replace('/\D+/', '', $part) ?? '';
            if (! isset($record['phone']) && preg_match('/^(?:244)?9\d{8}$/', $digits)) {
                $record['phone'] = $part;
                continue;
            }

            // INSS / NIF numeric 6-15 digits
            if (preg_match('/^\d{6,15}$/', $digits) && strlen($digits) === strlen(str_replace([' ', '-'], '', $part))) {
                if (! isset($record['social_security_id'])) {
                    $record['social_security_id'] = $digits;
                } elseif (! isset($record['tax_id'])) {
                    $record['tax_id'] = $digits;
                }
                continue;
            }

            if (preg_match('/[a-zA-ZÀ-ÿ]{2,}/u', $part)) {
                $nameCandidates[] = $part;
            }
        }

        if ($nameCandidates !== []) {
            $record['full_name'] = $nameCandidates[0];
        }

        return ($record['full_name'] ?? '') !== '' ? $record : null;
    }

    private function isPdfNoiseLine(string $trimmed): bool
    {
        if (preg_match('/^(total|subtotal|p[aá]gina|page|impresso|emitido|data:|empresa:|nif:|---+|===+)/iu', $trimmed)) {
            return true;
        }
        return mb_strlen($trimmed, 'UTF-8') < 4;
    }

    private function mapHeaderToField(string $header): ?string
    {
        $norm = $this->normalizeText($header);
        if ($norm === '') {
            return null;
        }

        $map = [
            'employee_code' => ['codigo', 'cod', 'code', 'n mec', 'no mec', 'matricula', 'employee code', 'id funcionario'],
            'full_name' => ['nome completo', 'nome do funcionario', 'nome funcionario', 'funcionario', 'trabalhador', 'colaborador', 'nome', 'full name', 'name', 'employee'],
            'first_name' => ['primeiro nome', 'first name', 'nome proprio'],
            'last_name' => ['apelido', 'sobrenome', 'ultimo nome', 'last name', 'surname'],
            'id_document_type' => ['tipo doc', 'tipo documento', 'tipo de documento', 'doc type', 'document type'],
            'id_document_number' => ['bi', 'n bi', 'no bi', 'numero bi', 'bilhete', 'bilhete de identidade', 'n documento', 'no documento', 'numero documento', 'documento', 'passaporte', 'id document', 'document number'],
            'id_document_expiry' => ['validade bi', 'validade doc', 'validade documento', 'data validade', 'document expiry'],
            'tax_id' => ['nif', 'n contribuinte', 'no contribuinte', 'numero contribuinte', 'tax id'],
            'social_security_id' => ['inss', 'niss', 'n inss', 'no inss', 'numero inss', 'inscricao inss', 'seguranca social', 'seg social', 'social security'],
            'phone' => ['telefone', 'telemovel', 'contacto', 'celular', 'phone', 'mobile'],
            'alternative_phone' => ['telefone alternativo', 'tel alt', 'contacto alternativo', 'alternative phone'],
            'email' => ['email', 'e mail', 'correio', 'correio eletronico'],
            'birth_date' => ['data nascimento', 'data de nascimento', 'nascimento', 'dt nasc', 'birth date', 'dob'],
            'gender' => ['genero', 'sexo', 'gender'],
            'marital_status' => ['estado civil', 'marital status'],
            'nationality' => ['nacionalidade', 'nationality', 'pais origem'],
            'address' => ['morada', 'endereco', 'residencia', 'address'],
            'city' => ['cidade', 'municipio', 'city'],
            'state' => ['provincia', 'estado', 'state', 'province'],
            'hired_at' => ['data admissao', 'data de admissao', 'admissao', 'data inicio', 'hired at', 'hire date'],
            'base_salary' => ['salario', 'salario base', 'vencimento', 'vencimento base', 'remuneracao', 'remuneracao base', 'ordenado', 'base salary', 'salary', 'wage'],
        ];

        foreach ($map as $field => $aliases) {
            foreach ($aliases as $alias) {
                if ($norm === $alias) {
                    return $field;
                }
            }
        }

        // Partial header matching for longer headers like "Nº do Bilhete de Identidade (BI)"
        foreach ($map as $field => $aliases) {
            foreach ($aliases as $alias) {
                if (strlen($alias) >= 4 && str_contains($norm, $alias)) {
                    return $field;
                }
            }
        }

        return null;
    }

    private function normalizeCellValue(string $field, mixed $raw): string
    {
        if ($raw === null) {
            return '';
        }

        if (in_array($field, ['birth_date', 'id_document_expiry', 'hired_at'], true)) {
            if (is_numeric($raw) && (float) $raw > 1000) {
                try {
                    return ExcelDate::excelToDateTimeObject((float) $raw)->format('Y-m-d');
                } catch (\Throwable) {
                    // fall through
                }
            }
            return $this->parseDateValue((string) $raw);
        }

        $str = trim((string) $raw);
        if ($str === '' || $str === '—' || $str === '-' || strtolower($str) === 'n/a') {
            return '';
        }

        return match ($field) {
            'gender' => $this->normalizeGender($str),
            'marital_status' => $this->normalizeMaritalStatus($str),
            'id_document_type' => $this->normalizeDocType($str),
            'email' => strtolower($str),
            'base_salary' => ($parsed = $this->parseSalaryValue($str)) !== null ? number_format($parsed, 2, '.', '') : '',
            'id_document_number', 'tax_id', 'social_security_id' => $this->normalizeDocIdentifier($str),
            default => preg_replace('/\s+/u', ' ', $str) ?? $str,
        };
    }

    /**
     * @param  array<string, string>  $record
     * @return array<string, string>
     */
    private function finalizeParsedRecord(array $record): array
    {
        $fullName = trim($record['full_name'] ?? '');
        $firstName = trim($record['first_name'] ?? '');
        $lastName = trim($record['last_name'] ?? '');

        if ($fullName !== '' && ($firstName === '' || $lastName === '')) {
            [$splitFirst, $splitLast] = $this->splitFullName($fullName);
            if ($firstName === '') {
                $firstName = $splitFirst;
            }
            if ($lastName === '') {
                $lastName = $splitLast;
            }
        }

        $record['first_name'] = $firstName;
        $record['last_name'] = $lastName;

        if (($record['id_document_number'] ?? '') !== '' && ($record['id_document_type'] ?? '') === '') {
            if (preg_match('/^\d{9}[A-Z]{2}\d{3}$/', $record['id_document_number'])) {
                $record['id_document_type'] = 'BI';
            }
        }

        return $record;
    }

    private function isValidParsedRecord(array $record): bool
    {
        return trim($record['first_name'] ?? '') !== ''
            || trim($record['id_document_number'] ?? '') !== ''
            || trim($record['tax_id'] ?? '') !== ''
            || trim($record['social_security_id'] ?? '') !== '';
    }

    /**
     * @return array{0: float, 1: array<int, string>}
     */
    private function scoreMatch(array $docRow, Employee $employee): array
    {
        $score = 0.0;
        $reasons = [];

        $docCode = $this->normalizeIdentifier($docRow['employee_code'] ?? '');
        $empCode = $this->normalizeIdentifier($employee->employee_code);
        if ($docCode !== '' && $empCode !== '' && $docCode === $empCode) {
            $score += 100;
            $reasons[] = 'Código';
        }

        $docBi = $this->normalizeIdentifier($docRow['id_document_number'] ?? '');
        $empBi = $this->normalizeIdentifier($employee->id_document_number);
        if ($docBi !== '' && $empBi !== '') {
            if ($docBi === $empBi) {
                $score += 95;
                $reasons[] = 'Nº Documento';
            } elseif (strlen($docBi) >= 5 && strlen($empBi) >= 5 && (str_contains($docBi, $empBi) || str_contains($empBi, $docBi))) {
                $score += 35;
                $reasons[] = 'Documento parcial';
            }
        }

        $docNif = $this->normalizeIdentifier($docRow['tax_id'] ?? '');
        $empNif = $this->normalizeIdentifier($employee->tax_id);
        if ($docNif !== '' && $empNif !== '' && $docNif === $empNif) {
            $score += 90;
            $reasons[] = 'NIF';
        }

        $docInss = $this->normalizeIdentifier($docRow['social_security_id'] ?? '');
        $empInss = $this->normalizeIdentifier($employee->social_security_id);
        if ($docInss !== '' && $empInss !== '' && $docInss === $empInss) {
            $score += 90;
            $reasons[] = 'INSS';
        }

        $docEmail = strtolower(trim($docRow['email'] ?? ''));
        $empEmail = strtolower(trim((string) ($employee->email ?? '')));
        if ($docEmail !== '' && $empEmail !== '' && $docEmail === $empEmail) {
            $score += 85;
            $reasons[] = 'Email';
        }

        // Name comparison (supports partial/single-name matches and typos)
        $docName = $this->normalizeText($this->composeFullName($docRow['first_name'] ?? '', $docRow['last_name'] ?? ''));
        $empName = $this->normalizeText($this->composeFullName($employee->first_name, $employee->last_name));

        if ($docName !== '' && $empName !== '') {
            if ($docName === $empName) {
                $score += 85;
                $reasons[] = 'Nome exato';
            } else {
                [$nameScore, $nameReason] = $this->computeNameSimilarity($empName, $docName);
                if ($nameScore >= 45) {
                    $score += $nameScore;
                    $reasons[] = $nameReason;
                }
            }
        }

        // Phone partial/exact bonus
        $docPhone = preg_replace('/\D+/', '', $docRow['phone'] ?? '') ?? '';
        $empPhone = preg_replace('/\D+/', '', (string) ($employee->phone ?? '')) ?? '';
        if (strlen($docPhone) >= 6 && strlen($empPhone) >= 6 && substr($docPhone, -9) === substr($empPhone, -9)) {
            $score += 20;
            $reasons[] = 'Telefone';
        }

        return [$score, array_values(array_unique($reasons))];
    }

    /**
     * @return array{0: float, 1: string}
     */
    private function computeNameSimilarity(string $sysName, string $docName): array
    {
        $particles = ['da', 'de', 'do', 'das', 'dos', 'e'];
        $tokenize = static fn (string $name): array => array_values(array_filter(
            explode(' ', $name),
            static fn (string $t): bool => strlen($t) >= 2 && ! in_array($t, $particles, true)
        ));

        $sysTokens = $tokenize($sysName);
        $docTokens = $tokenize($docName);

        if ($sysTokens === [] || $docTokens === []) {
            return [0.0, ''];
        }

        // 1-to-1 token matching (order-independent, tolerates 1-char typo for tokens >= 4 chars)
        $usedDocIndices = [];
        $matchedTokens = 0;
        foreach ($sysTokens as $st) {
            foreach ($docTokens as $idx => $dt) {
                if (isset($usedDocIndices[$idx])) {
                    continue;
                }
                if ($st === $dt || (strlen($st) >= 4 && strlen($dt) >= 4 && levenshtein($st, $dt) <= 1)) {
                    $usedDocIndices[$idx] = true;
                    $matchedTokens++;
                    break;
                }
            }
        }

        $sysCoverage = $matchedTokens / count($sysTokens);
        $docCoverage = $matchedTokens / count($docTokens);

        // Case 1: Exact same set of names in swapped/reordered order (e.g., "João Miguel" vs "Miguel João")
        if ($matchedTokens >= 2 && $matchedTokens === count($sysTokens) && $matchedTokens === count($docTokens)) {
            return [82.0, 'Nome (ordem trocada)'];
        }

        // Case 2: System has only 1 name (e.g., "João") and document has full name ("João Manuel da Silva")
        if (count($sysTokens) === 1 && $matchedTokens === 1) {
            return [$sysTokens[0] === $docTokens[0] ? 62.0 : 52.0, 'Nome parcial'];
        }

        // Case 3: All tokens of one side appear in the other (any order, e.g. "João Miguel" vs "Miguel da Silva João")
        if ($matchedTokens >= 2 && ($matchedTokens === count($sysTokens) || $matchedTokens === count($docTokens))) {
            return [78.0, 'Nome semelhante'];
        }

        similar_text($sysName, $docName, $percent);

        $tokenScore = (($sysCoverage * 0.65) + ($docCoverage * 0.35)) * 80.0;
        $charScore = $percent * 0.78;
        $best = max($tokenScore, $charScore);

        return [$best, $best >= 70 ? 'Nome semelhante' : 'Nome parcial'];
    }

    /**
     * @return array<string, string>
     */
    private function extractEmployeeSnapshot(Employee $employee): array
    {
        $snapshot = [];
        foreach (array_keys(self::RECONCILABLE_FIELDS) as $field) {
            if ($field === 'base_salary') {
                $contract = $employee->activeContract ?? $employee->latestContract;
                $snapshot[$field] = $contract ? number_format((float) $contract->base_salary, 2, '.', '') : '';
                continue;
            }
            $snapshot[$field] = $this->formatFieldValue($employee->{$field});
        }
        return $snapshot;
    }

    /**
     * @param  array<string, string>  $record
     * @return array<string, string>
     */
    private function extractReconcilableValues(array $record): array
    {
        $values = [];
        foreach (array_keys(self::RECONCILABLE_FIELDS) as $field) {
            $values[$field] = trim((string) ($record[$field] ?? ''));
        }
        return $values;
    }

    /**
     * @param  array<string, string>  $before
     * @param  array<string, string>  $docValues
     * @return array<string, string>
     */
    private function mergeAfterValues(array $before, array $docValues): array
    {
        $after = [];
        foreach (array_keys(self::RECONCILABLE_FIELDS) as $field) {
            $docVal = trim($docValues[$field] ?? '');
            $after[$field] = $docVal !== '' ? $docVal : ($before[$field] ?? '');
        }

        $docSalaryRaw = trim($docValues['base_salary'] ?? '');
        if ($docSalaryRaw !== '' && is_numeric($docSalaryRaw)) {
            $salary = (float) $docSalaryRaw;
            $after['base_salary'] = number_format($salary, 2, '.', '');
            $after['status'] = $salary <= 0.0 ? 'inactive' : 'active';
        }

        return $after;
    }

    /**
     * @param  array<string, string>  $after
     * @return array<int, string>
     */
    private function describePlannedContractAndStatusActions(Employee $employee, array $after): array
    {
        $salaryRaw = trim($after['base_salary'] ?? '');
        if ($salaryRaw === '' || ! is_numeric($salaryRaw)) {
            return [];
        }

        $salary = round((float) $salaryRaw, 2);
        $actions = [];
        $activeContract = $employee->activeContract;
        $isExpired = $activeContract !== null
            && $activeContract->end_date !== null
            && $activeContract->end_date->isPast();

        if ($salary <= 0.0) {
            if ($employee->status !== 'inactive') {
                $actions[] = 'Desativar funcionário (salário 0)';
            }
            if ($activeContract !== null) {
                $actions[] = 'Desativar contrato ativo';
            }
            return $actions;
        }

        if ($employee->status !== 'active') {
            $actions[] = 'Reativar funcionário';
        }

        if ($activeContract === null || $isExpired) {
            $actions[] = 'Criar novo contrato com salário '.$this->formatMoney($salary);
        } elseif (abs((float) $activeContract->base_salary - $salary) >= 0.01) {
            $actions[] = 'Atualizar salário do contrato de '.$this->formatMoney((float) $activeContract->base_salary).' para '.$this->formatMoney($salary);
        }

        return $actions;
    }

    /**
     * @param  array<string, mixed>  $fields
     * @return array<string, mixed>
     */
    private function sanitizeUpdatePayload(array $fields): array
    {
        $payload = [];
        $dateFields = ['birth_date', 'id_document_expiry', 'hired_at'];

        foreach (array_keys(self::RECONCILABLE_FIELDS) as $field) {
            if ($field === 'base_salary') {
                continue;
            }
            if (! array_key_exists($field, $fields)) {
                continue;
            }

            $raw = $fields[$field];
            $str = $raw === null ? '' : trim((string) $raw);

            if ($str === '') {
                // first_name cannot be null in DB
                if ($field !== 'first_name') {
                    $payload[$field] = null;
                }
                continue;
            }

            if (in_array($field, $dateFields, true)) {
                $parsed = $this->parseDateValue($str);
                if ($parsed !== '') {
                    $payload[$field] = $parsed;
                }
                continue;
            }

            if ($field === 'gender') {
                $norm = $this->normalizeGender($str);
                if (in_array($norm, ['male', 'female', 'other'], true)) {
                    $payload[$field] = $norm;
                }
                continue;
            }

            if ($field === 'marital_status') {
                $norm = $this->normalizeMaritalStatus($str);
                if (in_array($norm, ['single', 'married', 'divorced', 'widowed'], true)) {
                    $payload[$field] = $norm;
                }
                continue;
            }

            if ($field === 'email') {
                if (filter_var($str, FILTER_VALIDATE_EMAIL)) {
                    $payload[$field] = strtolower($str);
                }
                continue;
            }

            $payload[$field] = $str;
        }

        return $payload;
    }

    private function formatFieldValue(mixed $value): string
    {
        if ($value === null) {
            return '';
        }
        if ($value instanceof \DateTimeInterface) {
            return $value->format('Y-m-d');
        }
        return trim((string) $value);
    }

    private function valuesDiffer(string $a, string $b): bool
    {
        return trim($a) !== trim($b);
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function splitFullName(string $fullName): array
    {
        $parts = preg_split('/\s+/u', trim($fullName)) ?: [];
        if ($parts === []) {
            return ['', ''];
        }
        if (count($parts) === 1) {
            return [$parts[0], ''];
        }
        $first = array_shift($parts);
        return [$first, implode(' ', $parts)];
    }

    private function composeFullName(?string $firstName, ?string $lastName): string
    {
        return trim(trim((string) $firstName).' '.trim((string) $lastName));
    }

    private function normalizeText(?string $value): string
    {
        if ($value === null || trim($value) === '') {
            return '';
        }
        $ascii = Str::ascii($value);
        $clean = strtolower($ascii);
        $clean = preg_replace('/[^a-z0-9]+/', ' ', $clean) ?? '';
        return trim(preg_replace('/\s+/', ' ', $clean) ?? '');
    }

    private function normalizeIdentifier(?string $value): string
    {
        if ($value === null) {
            return '';
        }
        return preg_replace('/[^A-Z0-9]/', '', strtoupper(trim($value))) ?? '';
    }

    private function parseDateValue(string $raw): string
    {
        $raw = trim($raw);
        if ($raw === '') {
            return '';
        }

        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $raw)) {
            return $raw;
        }

        foreach (['d/m/Y', 'd-m-Y', 'Y/m/d', 'd.m.Y'] as $fmt) {
            try {
                $dt = Carbon::createFromFormat($fmt, $raw);
                if ($dt && $dt->format($fmt) === $raw) {
                    return $dt->format('Y-m-d');
                }
            } catch (\Throwable) {
                // continue
            }
        }

        return '';
    }

    private function normalizeGender(string $raw): string
    {
        $norm = $this->normalizeText($raw);
        return match (true) {
            in_array($norm, ['m', 'masc', 'masculino', 'homem', 'male'], true) => 'male',
            in_array($norm, ['f', 'fem', 'feminino', 'mulher', 'female'], true) => 'female',
            in_array($norm, ['outro', 'other', 'o'], true) => 'other',
            default => '',
        };
    }

    private function normalizeMaritalStatus(string $raw): string
    {
        $norm = $this->normalizeText($raw);
        return match (true) {
            str_starts_with($norm, 'solteir') || $norm === 'single' => 'single',
            str_starts_with($norm, 'casad') || $norm === 'married' => 'married',
            str_starts_with($norm, 'divorciad') || $norm === 'divorced' => 'divorced',
            str_starts_with($norm, 'viuv') || $norm === 'widowed' => 'widowed',
            default => '',
        };
    }

    private function normalizeDocType(string $raw): string
    {
        $norm = $this->normalizeText($raw);
        return match (true) {
            $norm === 'bi' || str_contains($norm, 'bilhete') => 'BI',
            str_contains($norm, 'passaport') || $norm === 'passport' => 'Passaporte',
            str_contains($norm, 'residente') || $norm === 'dire' => 'Cartão de Residente',
            default => trim($raw),
        };
    }

    private function parseSalaryValue(mixed $raw): ?float
    {
        if (is_int($raw) || is_float($raw)) {
            return round((float) $raw, 2);
        }

        $str = trim((string) $raw);
        if ($str === '' || $str === '—' || $str === '-' || strtolower($str) === 'n/a') {
            return null;
        }

        // Strip currency labels and spaces (e.g. "Kz 150.000,00", "AOA 0,00")
        $clean = preg_replace('/[^\d.,\-]/', '', $str) ?? '';
        if ($clean === '' || $clean === '-') {
            return null;
        }

        // Handle Portuguese/Angolan format (150.000,00 or 150000,50) vs English format (150,000.00 or 150000.50)
        $hasComma = str_contains($clean, ',');
        $hasDot = str_contains($clean, '.');

        if ($hasComma && $hasDot) {
            $lastComma = strrpos($clean, ',');
            $lastDot = strrpos($clean, '.');
            if ($lastComma > $lastDot) {
                // 150.000,00 -> remove dots, comma to dot
                $clean = str_replace('.', '', $clean);
                $clean = str_replace(',', '.', $clean);
            } else {
                // 150,000.00 -> remove commas
                $clean = str_replace(',', '', $clean);
            }
        } elseif ($hasComma) {
            // Check if comma is decimal separator (e.g. 150000,00 or 0,00) vs thousands (150,000)
            if (preg_match('/,\d{1,2}$/', $clean)) {
                $clean = str_replace(',', '.', $clean);
            } else {
                $clean = str_replace(',', '', $clean);
            }
        }

        if (! is_numeric($clean)) {
            return null;
        }

        return round(max(0.0, (float) $clean), 2);
    }

    private function normalizeDocIdentifier(string $raw): string
    {
        $cleaned = trim(preg_replace('/\s+\d+(?:[.,]\d+)?\s*%$/', '', $raw) ?? $raw);
        if ($cleaned === '' || str_contains($cleaned, '%')) {
            return '';
        }

        return preg_replace('/\s+/', '', strtoupper($cleaned)) ?? $cleaned;
    }

    /**
     * Combina registos do mesmo funcionário quando presentes em múltiplos ficheiros enviados para a mesma empresa.
     *
     * @param  array<int, array<string, mixed>>  $rows
     * @return array<int, array<string, mixed>>
     */
    private function mergeDuplicateParsedRowsAcrossFiles(array $rows): array
    {
        $merged = [];
        $keyToIndex = [];

        foreach ($rows as $row) {
            $keys = [];
            foreach (['employee_code', 'id_document_number', 'tax_id', 'social_security_id'] as $idField) {
                $norm = $this->normalizeIdentifier((string) ($row[$idField] ?? ''));
                if ($norm !== '') {
                    $keys[] = "{$idField}:{$norm}";
                }
            }
            $nameNorm = $this->normalizeText($this->composeFullName($row['first_name'] ?? '', $row['last_name'] ?? ''));
            if ($nameNorm !== '') {
                $keys[] = "name:{$nameNorm}";
            }

            $existingIdx = null;
            foreach ($keys as $k) {
                if (isset($keyToIndex[$k])) {
                    $existingIdx = $keyToIndex[$k];
                    break;
                }
            }

            if ($existingIdx === null) {
                $idx = count($merged);
                $merged[] = $row;
                foreach ($keys as $k) {
                    $keyToIndex[$k] = $idx;
                }
            } else {
                foreach ($row as $field => $val) {
                    $strVal = trim((string) ($val ?? ''));
                    if ($strVal !== '') {
                        $merged[$existingIdx][$field] = $val;
                    }
                }
                foreach ($keys as $k) {
                    $keyToIndex[$k] = $existingIdx;
                }
            }
        }

        return $merged;
    }

    private function formatMoney(float $amount): string
    {
        return number_format($amount, 2, ',', '.');
    }

    /**
     * Tenta identificar automaticamente a empresa (Tenant) a partir do conteúdo do PDF/Excel ou do nome do ficheiro.
     *
     * @param  Collection<int, Tenant>  $tenants
     */
    public function detectTenantForFile(UploadedFile $file, Collection $tenants): ?Tenant
    {
        if ($tenants->isEmpty()) {
            return null;
        }

        $ext = strtolower($file->getClientOriginalExtension() ?: $file->guessExtension() ?: '');
        $headerText = '';
        $parsedRows = [];

        if ($ext === 'pdf') {
            try {
                $headerText = $this->extractPdfText($file);
                $parsedRows = $this->parsePdfText($headerText);
            } catch (\Throwable) {
                $headerText = '';
            }
        } elseif (in_array($ext, ['xlsx', 'xls', 'csv'], true)) {
            try {
                $parsedRows = $this->parseSpreadsheet($file);
                $realPath = $file->getRealPath();
                if ($realPath && is_file($realPath)) {
                    $sheet = IOFactory::load($realPath)->getActiveSheet();
                    $maxR = min(15, $sheet->getHighestDataRow());
                    $maxC = $sheet->getHighestDataColumn();
                    $topRows = $sheet->rangeToArray("A1:{$maxC}{$maxR}", null, true, false, false);
                    $headerText = implode("\n", array_map(
                        static fn (array $r): string => implode(' ', array_map(static fn ($v): string => trim((string) ($v ?? '')), $r)),
                        $topRows,
                    ));
                }
            } catch (\Throwable) {
                $headerText = '';
            }
        }

        // 1. Tentar correspondência por NISS da empresa (ex.: "NISS: 6377227")
        if ($headerText !== '' && preg_match('/NISS\s*[:\-]?\s*(\d{5,15})/iu', $headerText, $m)) {
            $docNiss = ltrim($m[1], '0') ?: '0';
            foreach ($tenants as $tenant) {
                foreach ([$tenant->inss_number, $tenant->inss_portal_number] as $candidate) {
                    $digits = preg_replace('/\D+/', '', (string) ($candidate ?? '')) ?? '';
                    if ($digits !== '' && (ltrim($digits, '0') ?: '0') === $docNiss) {
                        return $tenant;
                    }
                }
            }
        }

        // 2. Tentar correspondência por NIF da empresa no cabeçalho
        if ($headerText !== '' && preg_match('/NIF\s*[:\-]?\s*([A-Z0-9]{8,15})/iu', $headerText, $m)) {
            $docNif = strtoupper(trim($m[1]));
            foreach ($tenants as $tenant) {
                $tenantNif = strtoupper(trim((string) ($tenant->tax_id ?? '')));
                if ($tenantNif !== '' && $tenantNif === $docNif) {
                    return $tenant;
                }
            }
        }

        // 3. Tentar correspondência pelo nome da empresa no cabeçalho ou no nome do ficheiro
        $haystack = $this->normalizeText($headerText.' '.pathinfo($file->getClientOriginalName(), PATHINFO_FILENAME));
        if ($haystack !== '') {
            $bestNameTenant = null;
            $bestNameLen = 0;
            foreach ($tenants as $tenant) {
                $normName = $this->normalizeText($tenant->name);
                if (strlen($normName) >= 4 && str_contains($haystack, $normName) && strlen($normName) > $bestNameLen) {
                    $bestNameTenant = $tenant;
                    $bestNameLen = strlen($normName);
                }
            }
            if ($bestNameTenant !== null) {
                return $bestNameTenant;
            }
        }

        // 4. Tentar correspondência pela sobreposição de funcionários (NISS / BI / NIF)
        if ($parsedRows !== []) {
            $docNisses = [];
            $docBis = [];
            foreach ($parsedRows as $row) {
                $n = $this->normalizeIdentifier($row['social_security_id'] ?? '');
                if ($n !== '') {
                    $docNisses[$n] = true;
                }
                $b = $this->normalizeIdentifier($row['id_document_number'] ?? '');
                if ($b !== '') {
                    $docBis[$b] = true;
                }
            }

            if ($docNisses !== [] || $docBis !== []) {
                $tenantIds = $tenants->pluck('id')->all();
                $employees = Employee::withoutGlobalScopes()
                    ->whereIn('tenant_id', $tenantIds)
                    ->get(['tenant_id', 'social_security_id', 'id_document_number']);

                $counts = [];
                foreach ($employees as $emp) {
                    $n = $this->normalizeIdentifier($emp->social_security_id);
                    $b = $this->normalizeIdentifier($emp->id_document_number);
                    if (($n !== '' && isset($docNisses[$n])) || ($b !== '' && isset($docBis[$b]))) {
                        $counts[$emp->tenant_id] = ($counts[$emp->tenant_id] ?? 0) + 1;
                    }
                }

                if ($counts !== []) {
                    arsort($counts);
                    $topTenantId = (int) array_key_first($counts);

                    return $tenants->firstWhere('id', $topTenantId);
                }
            }
        }

        return null;
    }
}
