<?php

namespace App\Http\Controllers\Api\V1\Performance;

use App\Http\Controllers\Api\V1\BaseController;
use App\Models\AnnualPerformanceBonus;
use App\Models\LoyaltyBonusRegulation;
use App\Models\PerformanceEvaluation;
use App\Services\Performance\CaminhamosJuntosBonusService;
use App\Services\Report\ModuleReportPdfService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;

class CaminhamosJuntosController extends BaseController
{
    public function overview(Request $request, CaminhamosJuntosBonusService $service): JsonResponse
    {
        $this->authorize('viewAny', PerformanceEvaluation::class);

        $year = $request->integer('year', (int) now()->format('Y'));
        $departmentId = $request->filled('department_id') ? $request->integer('department_id') : null;
        $search = $request->filled('search') ? (string) $request->string('search') : null;
        $allowedDepartmentIds = $request->user()?->allowedDepartmentIds();

        $result = $service->getAnnualOverview(
            tenant_id(),
            $year,
            $departmentId,
            $search,
            $allowedDepartmentIds
        );

        return $this->success([
            'regulation' => $result['regulation'],
            'employees' => $result['employees'],
        ]);
    }

    public function enroll(Request $request): JsonResponse
    {
        $this->authorize('create', PerformanceEvaluation::class);

        $validated = $request->validate([
            'employee_ids' => ['required', 'array', 'min:1'],
            'employee_ids.*' => ['integer', \Illuminate\Validation\Rule::exists('employees', 'id')->where('tenant_id', tenant_id())],
        ]);

        $employees = \App\Models\Employee::query()
            ->where('tenant_id', tenant_id())
            ->whereIn('id', $validated['employee_ids'])
            ->get();

        $count = 0;
        foreach ($employees as $employee) {
            $latestContract = \App\Models\EmployeeContract::query()
                ->where('employee_id', $employee->id)
                ->orderByDesc('is_active')
                ->orderByDesc('updated_at')
                ->orderByDesc('id')
                ->first();

            $updates = [
                'caminhamos_juntos_enrolled' => true,
                'caminhamos_juntos_enrolled_at' => now(),
            ];

            if ($latestContract) {
                if ($latestContract->department_id) {
                    $updates['department_id'] = $latestContract->department_id;
                }
                if ($latestContract->position_id) {
                    $updates['position_id'] = $latestContract->position_id;
                }
                if ($latestContract->start_date) {
                    $updates['hired_at'] = $latestContract->start_date->toDateString();
                }
            }

            $employee->update($updates);
            $count++;
        }

        return $this->success(
            ['enrolled_count' => $count],
            "{$count} funcionário(s) adicionado(s) ao Bónus Caminhamos Juntos com dados da última atualização contratual."
        );
    }

    public function updateEntryDate(Request $request, \App\Models\Employee $employee): JsonResponse
    {
        $this->authorize('create', PerformanceEvaluation::class);

        if ((int) $employee->tenant_id !== (int) tenant_id()) {
            abort(404);
        }

        $validated = $request->validate([
            'entry_date' => ['nullable', 'date'],
            'entry_year' => ['nullable', 'integer', 'min:1970', 'max:2100'],
        ]);

        $latestContract = \App\Models\EmployeeContract::query()
            ->where('employee_id', $employee->id)
            ->orderByDesc('is_active')
            ->orderByDesc('updated_at')
            ->orderByDesc('id')
            ->first();

        $targetDate = null;
        if (! empty($validated['entry_date'])) {
            $targetDate = \Carbon\Carbon::parse($validated['entry_date'])->toDateString();
        } elseif (! empty($validated['entry_year'])) {
            $base = $latestContract?->start_date ?? $employee->hired_at;
            $month = $base ? (int) \Carbon\Carbon::parse($base)->format('m') : 1;
            $day = $base ? min((int) \Carbon\Carbon::parse($base)->format('d'), 28) : 1;
            $targetDate = sprintf('%04d-%02d-%02d', (int) $validated['entry_year'], $month, $day);
        }

        if (! $targetDate) {
            return $this->error('Informe a data ou ano de entrada.', 422);
        }

        $employee->update(['hired_at' => $targetDate]);
        if ($latestContract) {
            $latestContract->update(['start_date' => $targetDate]);
        }

        return $this->success([
            'employee_id' => $employee->id,
            'entry_date' => $targetDate,
        ], 'Data de entrada atualizada com sucesso.');
    }

    public function unenroll(Request $request, \App\Models\Employee $employee): JsonResponse
    {
        $this->authorize('create', PerformanceEvaluation::class);

        if ((int) $employee->tenant_id !== (int) tenant_id()) {
            abort(404);
        }

        $employee->update([
            'caminhamos_juntos_enrolled' => false,
            'caminhamos_juntos_enrolled_at' => null,
        ]);

        $bonusQuery = AnnualPerformanceBonus::query()
            ->where('tenant_id', tenant_id())
            ->where('employee_id', $employee->id)
            ->where('calculation_mode', CaminhamosJuntosBonusService::MODE)
            ->whereNotIn('status', ['paid', 'paid_partial_50']);

        if ($request->filled('year')) {
            $bonusQuery->where('reference_year', $request->integer('year'));
        }

        $deletedBonuses = $bonusQuery->delete();

        return $this->success(
            ['deleted_bonuses_count' => $deletedBonuses],
            'Funcionário removido do Bónus Caminhamos Juntos.'
        );
    }

    public function bulkRemove(Request $request): JsonResponse
    {
        $this->authorize('create', PerformanceEvaluation::class);

        $validated = $request->validate([
            'employee_ids' => ['required', 'array', 'min:1'],
            'employee_ids.*' => ['integer', \Illuminate\Validation\Rule::exists('employees', 'id')->where('tenant_id', tenant_id())],
            'year' => ['nullable', 'integer', 'min:2020', 'max:2100'],
        ]);

        $ids = array_values(array_unique(array_map('intval', $validated['employee_ids'])));

        $removedCount = \App\Models\Employee::query()
            ->where('tenant_id', tenant_id())
            ->whereIn('id', $ids)
            ->update([
                'caminhamos_juntos_enrolled' => false,
                'caminhamos_juntos_enrolled_at' => null,
            ]);

        $bonusQuery = AnnualPerformanceBonus::query()
            ->where('tenant_id', tenant_id())
            ->whereIn('employee_id', $ids)
            ->where('calculation_mode', CaminhamosJuntosBonusService::MODE)
            ->whereNotIn('status', ['paid', 'paid_partial_50']);

        if (! empty($validated['year'])) {
            $bonusQuery->where('reference_year', (int) $validated['year']);
        }

        $deletedBonuses = $bonusQuery->delete();

        return $this->success(
            [
                'removed_count' => $removedCount,
                'deleted_bonuses_count' => $deletedBonuses,
            ],
            "{$removedCount} funcionário(s) removido(s) do Bónus Caminhamos Juntos."
        );
    }

    public function reportPdf(
        Request $request,
        CaminhamosJuntosBonusService $service,
        ModuleReportPdfService $pdfService
    ): \Symfony\Component\HttpFoundation\Response {
        $this->authorize('viewAny', PerformanceEvaluation::class);

        $year = $request->integer('year', (int) now()->format('Y'));
        $search = $request->filled('search') ? (string) $request->input('search') : null;
        $enrolledFilter = (string) $request->input('enrolled_filter', 'all');
        $allowedDepartmentIds = $request->user()?->allowedDepartmentIds();
        $ids = array_values(array_filter(array_map('intval', (array) $request->input('ids', [])), fn ($v) => $v > 0));

        $result = $service->getAnnualOverview(
            tenant_id(),
            $year,
            null,
            $search,
            $allowedDepartmentIds
        );

        $items = $result['employees'];
        if (count($ids) > 0) {
            $items = $items->whereIn('employee_id', $ids)->values();
        } elseif ($enrolledFilter === 'enrolled') {
            $items = $items->where('is_enrolled', true)->values();
        } elseif ($enrolledFilter === 'pending') {
            $items = $items->where('is_enrolled', false)->values();
        }

        $stageLabels = [
            'pre_evaluated' => '1. Pré-avaliado',
            'director_reviewed' => '2. Reavaliado (DG)',
            'observation' => '3-4. Observação',
            'revoked' => 'Revogado',
            'forfeited' => 'Perdido por Saída',
            'paid' => '5. Pago',
            'paid_partial_50' => 'Pago 50%',
        ];

        $totalAnnual = 0.0;
        $enrolledTotal = 0;

        $rows = $items->map(function (array $row) use ($stageLabels, &$totalAnnual, &$enrolledTotal): array {
            $b = $row['annual_bonus'] ?? null;
            $annualVal = (float) ($b ? $b['calculated_amount'] : $row['projected_annual_amount']);
            $a1 = (float) ($b ? $b['a1_score'] : $row['a1_score']);
            $a2 = (float) ($b ? $b['a2_score'] : $row['a2_score']);
            $bScore = (float) ($b ? $b['b_score'] : $row['b_score']);
            $entry = $row['entry_date'] ?? $row['hired_at'] ?? null;
            $entryFmt = $entry ? \Carbon\Carbon::parse($entry)->format('d/m/Y') : '—';
            $isEnrolled = (bool) ($row['is_enrolled'] ?? false);
            if ($isEnrolled) {
                $enrolledTotal++;
            }
            $totalAnnual += $annualVal;

            $statusLabel = ! $isEnrolled
                ? 'Não Adicionado'
                : ($b ? ($stageLabels[$b['status']] ?? $b['status']) : 'No Bónus (Projeção)');

            $deptPos = trim(implode(' · ', array_filter([$row['department'] ?? null, $row['position'] ?? null])));

            return [
                $row['employee_code'] ?: '—',
                $row['full_name'],
                $deptPos ?: '—',
                $entryFmt,
                number_format((float) $row['seniority_base_amount'], 2, ',', '.'),
                number_format((float) $row['position_factor'], 2, ',', '.'),
                sprintf('%.2f / %.2f / %.2f', $a1, $a2, $bScore),
                number_format($annualVal, 2, ',', '.').' Kz',
                $statusLabel,
            ];
        })->values()->all();

        return $pdfService->download(
            request: $request,
            title: "Relatório — Prémio Caminhamos Juntos ({$year})",
            subtitle: 'Avaliação anual de fidelização e desempenho por colaborador',
            filename: "relatorio-caminhamos-juntos-{$year}-".now()->format('Ymd-His').'.pdf',
            columns: [
                ['label' => 'Código'],
                ['label' => 'Colaborador'],
                ['label' => 'Depto / Cargo'],
                ['label' => 'Data Entrada'],
                ['label' => 'Base Mensal', 'align' => 'right'],
                ['label' => 'Fator', 'align' => 'right'],
                ['label' => 'A1 / A2 / B', 'align' => 'center'],
                ['label' => 'Prémio Anual', 'align' => 'right'],
                ['label' => 'Estado'],
            ],
            rows: $rows,
            isSelectedScope: count($ids) > 0,
            filtersSummary: [
                'Exercício' => (string) $year,
                'Filtro' => match ($enrolledFilter) {
                    'enrolled' => 'No Bónus',
                    'pending' => 'Por Adicionar',
                    default => 'Todos',
                },
            ],
            totals: [
                ['label' => 'Colaboradores', 'value' => (string) count($rows)],
                ['label' => 'No Bónus', 'value' => (string) $enrolledTotal],
                ['label' => 'Total Prémio Anual', 'value' => number_format($totalAnnual, 2, ',', '.').' Kz'],
            ],
        );
    }

    public function enrollmentPdf(Request $request, \App\Models\Employee $employee): \Symfony\Component\HttpFoundation\Response
    {
        $this->authorize('viewAny', PerformanceEvaluation::class);

        if ((int) $employee->tenant_id !== (int) tenant_id()) {
            abort(404);
        }

        $year = $request->integer('year', (int) now()->format('Y'));
        $regulation = LoyaltyBonusRegulation::defaultForTenant(tenant_id(), $year);
        $employee->load(['department:id,name', 'position:id,title']);
        $latestContract = \App\Models\EmployeeContract::query()
            ->where('employee_id', $employee->id)
            ->with(['department:id,name', 'position:id,title'])
            ->orderByDesc('is_active')
            ->orderByDesc('updated_at')
            ->orderByDesc('id')
            ->first();

        $pdf = \App\Support\PdfDocument::make(
            view: 'pdf.caminhamos-juntos-enrollment',
            data: [
                'employee' => $employee,
                'latestContract' => $latestContract,
                'regulation' => $regulation,
                'year' => $year,
                'tenant' => tenant(),
                'operatorName' => $request->user()?->name ?: 'Sistema',
            ],
            paper: 'a4',
            orientation: 'portrait',
            lang: $request->input('lang'),
        );

        $empCode = $employee->employee_code ?: $employee->id;
        $filename = "termo-caminhamos-juntos-{$empCode}-{$year}.pdf";

        if ($request->input('disposition') === 'inline') {
            return $pdf->stream($filename);
        }

        return $pdf->download($filename);
    }

    public function uploadEnrollmentDocument(
        Request $request,
        \App\Models\Employee $employee,
        \App\Services\DocumentStorageService $storage
    ): JsonResponse {
        $this->authorize('create', PerformanceEvaluation::class);

        if ((int) $employee->tenant_id !== (int) tenant_id()) {
            abort(404);
        }

        $tenantId = (int) $employee->tenant_id;
        $stored = $storage->storeFromRequest(
            $request,
            'file',
            "caminhamos-juntos/{$tenantId}",
            "humancore/caminhamos-juntos/{$tenantId}",
            "cj_{$employee->id}_",
            'pdf,jpg,jpeg,png,webp',
            10240
        );

        if (! $stored) {
            return $this->error('Selecione um ficheiro válido (PDF ou imagem).', 422);
        }

        $employee->update([
            'caminhamos_juntos_document_path' => $stored['path'],
            'caminhamos_juntos_document_name' => $stored['name'] ?? $request->file('file')?->getClientOriginalName() ?? 'termo-assinado.pdf',
            'caminhamos_juntos_document_uploaded_at' => now(),
        ]);

        return $this->success([
            'has_enrollment_document' => true,
            'enrollment_document_name' => $employee->caminhamos_juntos_document_name,
            'enrollment_document_url' => $employee->caminhamos_juntos_document_path,
        ], 'Termo de adesão assinado carregado com sucesso.');
    }

    public function downloadEnrollmentDocument(
        \App\Models\Employee $employee,
        \App\Services\DocumentStorageService $storage
    ): \Symfony\Component\HttpFoundation\Response {
        $this->authorize('viewAny', PerformanceEvaluation::class);

        if ((int) $employee->tenant_id !== (int) tenant_id() || empty($employee->caminhamos_juntos_document_path)) {
            abort(404);
        }

        $path = $employee->caminhamos_juntos_document_path;
        if (str_starts_with($path, 'http://') || str_starts_with($path, 'https://')) {
            return redirect()->away($path);
        }

        return $storage->download($path, $employee->caminhamos_juntos_document_name ?: "termo-assinado-{$employee->id}.pdf");
    }

    public function regulationsIndex(Request $request): JsonResponse
    {
        $this->authorize('viewAny', PerformanceEvaluation::class);

        $year = $request->integer('year', (int) now()->format('Y'));
        LoyaltyBonusRegulation::defaultForTenant(tenant_id(), $year);

        $regulations = LoyaltyBonusRegulation::query()
            ->where('tenant_id', tenant_id())
            ->orderByDesc('reference_year')
            ->orderByDesc('id')
            ->get();

        return $this->success($regulations);
    }

    public function regulationsStore(Request $request): JsonResponse
    {
        $this->authorize('create', PerformanceEvaluation::class);

        $data = $this->validateRegulation($request);
        $data['tenant_id'] = tenant_id();
        $data['created_by'] = $request->user()->id;

        if (! empty($data['is_active'])) {
            LoyaltyBonusRegulation::query()
                ->where('tenant_id', tenant_id())
                ->where('reference_year', $data['reference_year'])
                ->update(['is_active' => false]);
        }

        $regulation = LoyaltyBonusRegulation::query()->create($data);

        return $this->success($regulation, 'Regulamento criado com sucesso.', 201);
    }

    public function regulationsUpdate(Request $request, LoyaltyBonusRegulation $regulation): JsonResponse
    {
        $this->authorize('update', PerformanceEvaluation::class);

        $data = $this->validateRegulation($request, true);
        if (! empty($data['is_active'])) {
            LoyaltyBonusRegulation::query()
                ->where('tenant_id', tenant_id())
                ->where('reference_year', $data['reference_year'] ?? $regulation->reference_year)
                ->where('id', '!=', $regulation->id)
                ->update(['is_active' => false]);
        }

        $regulation->update($data);

        return $this->success($regulation->fresh(), 'Regulamento atualizado com sucesso.');
    }

    public function regulationsPublish(Request $request, LoyaltyBonusRegulation $regulation): JsonResponse
    {
        $this->authorize('update', PerformanceEvaluation::class);

        LoyaltyBonusRegulation::query()
            ->where('tenant_id', tenant_id())
            ->where('reference_year', $regulation->reference_year)
            ->where('id', '!=', $regulation->id)
            ->update(['is_active' => false]);

        $regulation->update([
            'is_active' => true,
            'published_at' => now(),
        ]);

        return $this->success($regulation->fresh(), 'Regulamento publicado com sucesso.');
    }

    public function preEvaluate(Request $request, CaminhamosJuntosBonusService $service): JsonResponse
    {
        $this->authorize('create', PerformanceEvaluation::class);

        $validated = $request->validate([
            'reference_year' => ['required', 'integer', 'min:2023', 'max:2100'],
            'employee_ids' => ['nullable', 'array'],
            'employee_ids.*' => ['integer'],
            'overrides' => ['nullable', 'array'],
        ]);

        try {
            $results = $service->preEvaluate(
                tenant_id(),
                (int) $validated['reference_year'],
                $request->user(),
                $validated['employee_ids'] ?? null,
                $validated['overrides'] ?? null
            );
        } catch (InvalidArgumentException $e) {
            return $this->error($e->getMessage(), 422);
        }

        return $this->success([
            'count' => $results->count(),
            'items' => $results->map(fn (AnnualPerformanceBonus $b) => $service->serializeBonus($b))->values(),
        ], 'Pré-avaliação concluída com sucesso.');
    }

    public function directorReview(
        Request $request,
        AnnualPerformanceBonus $annualBonus,
        CaminhamosJuntosBonusService $service
    ): JsonResponse {
        $this->authorize('create', PerformanceEvaluation::class);

        $validated = $request->validate([
            'company_efficiency_factor' => ['required', 'numeric', 'min:0', 'max:1'],
            'employee_annual_factor' => ['required', 'numeric', 'min:0', 'max:1'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);

        try {
            $updated = $service->directorReview(
                $annualBonus,
                (float) $validated['company_efficiency_factor'],
                (float) $validated['employee_annual_factor'],
                $request->user(),
                $validated['notes'] ?? null
            );
        } catch (InvalidArgumentException $e) {
            return $this->error($e->getMessage(), 422);
        }

        return $this->success($service->serializeBonus($updated), 'Reavaliação do Diretor-Geral registada.');
    }

    public function publish(
        Request $request,
        AnnualPerformanceBonus $annualBonus,
        CaminhamosJuntosBonusService $service
    ): JsonResponse {
        $this->authorize('create', PerformanceEvaluation::class);

        try {
            $updated = $service->publish($annualBonus, $request->user());
        } catch (InvalidArgumentException $e) {
            return $this->error($e->getMessage(), 422);
        }

        return $this->success($service->serializeBonus($updated), 'Prémio aprovado e colocado em período de observação.');
    }

    public function revoke(
        Request $request,
        AnnualPerformanceBonus $annualBonus,
        CaminhamosJuntosBonusService $service
    ): JsonResponse {
        $this->authorize('create', PerformanceEvaluation::class);

        $validated = $request->validate([
            'reason' => ['required', 'string', 'min:3', 'max:2000'],
        ]);

        try {
            $updated = $service->revoke($annualBonus, (string) $validated['reason'], $request->user());
        } catch (InvalidArgumentException $e) {
            return $this->error($e->getMessage(), 422);
        }

        return $this->success($service->serializeBonus($updated), 'Prémio revogado durante o período de observação.');
    }

    public function requestSignature(
        Request $request,
        AnnualPerformanceBonus $annualBonus,
        CaminhamosJuntosBonusService $service
    ): JsonResponse {
        $this->authorize('create', PerformanceEvaluation::class);

        try {
            $sigRequest = $service->requestConfirmationSignature($annualBonus, $request->user());
        } catch (InvalidArgumentException $e) {
            return $this->error($e->getMessage(), 422);
        }

        return $this->success([
            'signature_request_id' => $sigRequest->id,
            'uuid' => $sigRequest->uuid,
            'status' => $sigRequest->status,
        ], 'Pedido de assinatura de confirmação criado.', 201);
    }

    public function pay(
        Request $request,
        AnnualPerformanceBonus $annualBonus,
        CaminhamosJuntosBonusService $service
    ): JsonResponse {
        $this->authorize('create', PerformanceEvaluation::class);

        $validated = $request->validate([
            'payment_method' => ['required', 'in:bank_transfer,cash'],
            'paying_tenant_id' => ['nullable', 'integer', 'exists:tenants,id'],
            'payment_reference_month' => ['nullable', 'date_format:Y-m'],
            'skip_signature_check' => ['nullable', 'boolean'],
        ]);

        try {
            $updated = $service->pay(
                $annualBonus,
                (string) $validated['payment_method'],
                isset($validated['paying_tenant_id']) ? (int) $validated['paying_tenant_id'] : null,
                $validated['payment_reference_month'] ?? null,
                $request->user(),
                (bool) ($validated['skip_signature_check'] ?? false)
            );
        } catch (InvalidArgumentException $e) {
            return $this->error($e->getMessage(), 422);
        }

        return $this->success($service->serializeBonus($updated), 'Prémio pago e lançado em folha para retenção de IRT.');
    }

    /**
     * @return array<string, mixed>
     */
    private function validateRegulation(Request $request, bool $partial = false): array
    {
        $req = $partial ? 'sometimes' : 'required';

        return $request->validate([
            'reference_year' => [$req, 'integer', 'min:2023', 'max:2100'],
            'name' => [$req, 'string', 'max:150'],
            'seniority_start_date' => ['nullable', 'date'],
            'seniority_tiers' => [$req, 'array'],
            'position_factors' => [$req, 'array'],
            'monthly_weights' => [$req, 'array'],
            'evaluator_weights' => [$req, 'array'],
            'attendance_rules' => [$req, 'array'],
            'grade_thresholds' => [$req, 'array'],
            'mutual_agreement_cutoff_mmdd' => ['nullable', 'string', 'size:5'],
            'mutual_agreement_payout_rate' => ['nullable', 'numeric', 'min:0', 'max:1'],
            'payment_mmdd' => ['nullable', 'string', 'size:5'],
            'is_active' => ['nullable', 'boolean'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);
    }
}
