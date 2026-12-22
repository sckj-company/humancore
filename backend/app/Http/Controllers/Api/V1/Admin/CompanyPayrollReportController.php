<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Api\V1\BaseController;
use App\Models\CompanyMonthlyReport;
use App\Models\PayrollPeriod;
use App\Models\PayrollPeriodReport;
use App\Models\PayrollPeriodReportDocument;
use App\Models\Tenant;
use App\Models\User;
use App\Services\DocumentStorageService;
use App\Services\Payroll\CompanyPayrollDossierService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

class CompanyPayrollReportController extends BaseController
{
    public function __construct(private readonly CompanyPayrollDossierService $dossierService) {}

    public function overview(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'periodicity' => ['nullable', Rule::in(CompanyPayrollDossierService::PERIODICITIES)],
            'year' => ['nullable', 'integer', 'min:2000', 'max:2100'],
            'month' => ['nullable', 'integer', 'min:1', 'max:12'],
            'quarter' => ['nullable', 'integer', 'min:1', 'max:4'],
            'semester' => ['nullable', 'integer', 'min:1', 'max:2'],
            'tenant_ids' => ['nullable'],
        ]);

        $tenantIds = $this->parseTenantIds($request->input('tenant_ids'));
        $tenants = $this->accessibleTenants($request->user(), $tenantIds);

        $range = $this->dossierService->resolvePeriodRange(
            periodicity: (string) ($validated['periodicity'] ?? 'monthly'),
            year: (int) ($validated['year'] ?? now()->year),
            month: isset($validated['month']) ? (int) $validated['month'] : (int) now()->month,
            quarter: isset($validated['quarter']) ? (int) $validated['quarter'] : null,
            semester: isset($validated['semester']) ? (int) $validated['semester'] : null,
        );

        return $this->success($this->dossierService->buildOverview($tenants, $range));
    }

    public function inspectTenant(Request $request, Tenant $tenant): JsonResponse
    {
        $this->authorizeTenantAccess($request->user(), $tenant);

        $validated = $request->validate([
            'year' => ['nullable', 'integer', 'min:2000', 'max:2100'],
            'month' => ['nullable', 'integer', 'min:1', 'max:12'],
            'period_id' => ['nullable', 'integer'],
        ]);

        $year = (int) ($validated['year'] ?? now()->year);
        $month = (int) ($validated['month'] ?? now()->month);
        $periodId = isset($validated['period_id']) ? (int) $validated['period_id'] : null;

        return $this->success(
            $this->dossierService->inspectTenantMonth($tenant, $year, $month, $periodId)
        );
    }

    public function payrollSheet(Request $request, Tenant $tenant): JsonResponse
    {
        $this->authorizeTenantAccess($request->user(), $tenant);

        $validated = $request->validate([
            'year' => ['nullable', 'integer', 'min:2000', 'max:2100'],
            'month' => ['nullable', 'integer', 'min:1', 'max:12'],
        ]);

        $year = (int) ($validated['year'] ?? now()->year);
        $month = isset($validated['month']) ? (int) $validated['month'] : null;

        return $this->success(
            $this->dossierService->buildTenantPayrollSheet($tenant, $year, $month)
        );
    }

    public function payrollSheetByNif(Request $request): JsonResponse
    {
        $this->authorize('viewAny', Tenant::class);

        $validated = $request->validate([
            'nif' => ['nullable', 'string', 'max:40'],
            'name' => ['nullable', 'string', 'max:255'],
            'year' => ['nullable', 'integer', 'min:2000', 'max:2100'],
            'month' => ['nullable', 'integer', 'min:1', 'max:12'],
        ]);

        $tenant = $this->dossierService->findTenantByTaxIdOrName(
            $validated['nif'] ?? null,
            $validated['name'] ?? null,
        );

        if (! $tenant || ! $request->user()->canAccessTenant($tenant->id)) {
            return $this->error('Empresa não encontrada no HumanCore para o NIF/nome indicado.', 404);
        }

        $year = (int) ($validated['year'] ?? now()->year);
        $month = isset($validated['month']) ? (int) $validated['month'] : null;

        return $this->success(
            $this->dossierService->buildTenantPayrollSheet($tenant, $year, $month)
        );
    }

    public function downloadCompanyDossier(Request $request, Tenant $tenant): SymfonyResponse
    {
        $this->authorizeTenantAccess($request->user(), $tenant);

        $validated = $request->validate([
            'period_id' => ['nullable', 'integer'],
            'year' => ['nullable', 'integer', 'min:2000', 'max:2100'],
            'month' => ['nullable', 'integer', 'min:1', 'max:12'],
            'sections' => ['nullable', 'array'],
            'sections.*' => ['string', Rule::in(CompanyPayrollDossierService::DOSSIER_SECTIONS)],
            'lang' => ['nullable', 'string'],
            'disposition' => ['nullable', Rule::in(['inline', 'attachment'])],
        ]);

        $result = $this->dossierService->buildCompanyDossierPdf(
            tenant: $tenant,
            periodId: isset($validated['period_id']) ? (int) $validated['period_id'] : null,
            year: (int) ($validated['year'] ?? now()->year),
            month: (int) ($validated['month'] ?? now()->month),
            sections: $validated['sections'] ?? CompanyPayrollDossierService::DOSSIER_SECTIONS,
            lang: $validated['lang'] ?? null,
            actor: $request->user(),
        );

        $disposition = $validated['disposition'] ?? 'attachment';

        return response($result['binary'], 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => "{$disposition}; filename=\"{$result['filename']}\"",
            'X-Payroll-Period-Id' => (string) $result['period']->id,
            'X-INSS-Paid' => $result['inss_paid'] ? '1' : '0',
        ]);
    }

    public function downloadCompanyInssMap(Request $request, Tenant $tenant): SymfonyResponse
    {
        return $this->downloadCompanyTaxMap($request, $tenant, 'inss');
    }

    public function downloadCompanyIrtMap(Request $request, Tenant $tenant): SymfonyResponse
    {
        return $this->downloadCompanyTaxMap($request, $tenant, 'irt');
    }

    private function downloadCompanyTaxMap(Request $request, Tenant $tenant, string $mapType): SymfonyResponse
    {
        $this->authorizeTenantAccess($request->user(), $tenant);

        $validated = $request->validate([
            'period_id' => ['nullable', 'integer'],
            'year' => ['nullable', 'integer', 'min:2000', 'max:2100'],
            'month' => ['nullable', 'integer', 'min:1', 'max:12'],
            'lang' => ['nullable', 'string'],
            'disposition' => ['nullable', Rule::in(['inline', 'attachment'])],
        ]);

        $result = $this->dossierService->buildCompanyTaxMapPdf(
            tenant: $tenant,
            mapType: $mapType,
            periodId: isset($validated['period_id']) ? (int) $validated['period_id'] : null,
            year: (int) ($validated['year'] ?? now()->year),
            month: (int) ($validated['month'] ?? now()->month),
            lang: $validated['lang'] ?? null,
            actor: $request->user(),
        );

        if (($validated['disposition'] ?? 'attachment') === 'inline') {
            return $result['pdf']->stream($result['filename']);
        }

        return $result['pdf']->download($result['filename']);
    }

    public function downloadBulkSingular(Request $request): SymfonyResponse
    {
        $validated = $request->validate([
            'tenant_ids' => ['nullable', 'array'],
            'tenant_ids.*' => ['integer'],
            'year' => ['required', 'integer', 'min:2000', 'max:2100'],
            'month' => ['required', 'integer', 'min:1', 'max:12'],
            'sections' => ['nullable', 'array'],
            'sections.*' => ['string', Rule::in(CompanyPayrollDossierService::DOSSIER_SECTIONS)],
            'lang' => ['nullable', 'string'],
        ]);

        $tenantIds = ! empty($validated['tenant_ids']) ? array_map('intval', $validated['tenant_ids']) : null;
        $tenants = $this->accessibleTenants($request->user(), $tenantIds);

        if ($tenants->isEmpty()) {
            return $this->error('Nenhuma empresa disponível para exportar.', 422);
        }

        $zip = $this->dossierService->buildBulkSingularZip(
            tenants: $tenants,
            year: (int) $validated['year'],
            month: (int) $validated['month'],
            sections: $validated['sections'] ?? CompanyPayrollDossierService::DOSSIER_SECTIONS,
            lang: $validated['lang'] ?? null,
            actor: $request->user(),
        );

        return response()->download($zip['path'], $zip['filename'], [
            'Content-Type' => 'application/zip',
            'X-Included-Count' => (string) $zip['included_count'],
            'X-Skipped-Count' => (string) count($zip['skipped']),
        ])->deleteFileAfterSend(true);
    }

    public function downloadGeneralSummaryPdf(Request $request): SymfonyResponse
    {
        $validated = $request->validate([
            'periodicity' => ['nullable', Rule::in(CompanyPayrollDossierService::PERIODICITIES)],
            'year' => ['nullable', 'integer', 'min:2000', 'max:2100'],
            'month' => ['nullable', 'integer', 'min:1', 'max:12'],
            'quarter' => ['nullable', 'integer', 'min:1', 'max:4'],
            'semester' => ['nullable', 'integer', 'min:1', 'max:2'],
            'tenant_ids' => ['nullable', 'array'],
            'tenant_ids.*' => ['integer'],
            'lang' => ['nullable', 'string'],
            'disposition' => ['nullable', Rule::in(['inline', 'attachment'])],
        ]);

        $tenantIds = ! empty($validated['tenant_ids']) ? array_map('intval', $validated['tenant_ids']) : null;
        $tenants = $this->accessibleTenants($request->user(), $tenantIds);

        if ($tenants->isEmpty()) {
            return $this->error('Nenhuma empresa selecionada para gerar o resumo.', 422);
        }

        $range = $this->dossierService->resolvePeriodRange(
            periodicity: (string) ($validated['periodicity'] ?? 'monthly'),
            year: (int) ($validated['year'] ?? now()->year),
            month: isset($validated['month']) ? (int) $validated['month'] : (int) now()->month,
            quarter: isset($validated['quarter']) ? (int) $validated['quarter'] : null,
            semester: isset($validated['semester']) ? (int) $validated['semester'] : null,
        );

        $overview = $this->dossierService->buildOverview($tenants, $range);
        $scopeLabel = $this->resolveScopeLabel($tenants, $tenantIds);

        $pdf = $this->dossierService->renderGeneralSummaryPdf(
            overview: $overview,
            scopeLabel: $scopeLabel,
            lang: $validated['lang'] ?? null,
            actor: $request->user(),
        );

        $filename = "resumo-geral-empresas-{$range['code']}.pdf";
        if (($validated['disposition'] ?? 'attachment') === 'inline') {
            return $pdf->stream($filename);
        }

        return $pdf->download($filename);
    }

    public function inssApproval(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'year' => ['nullable', 'integer', 'min:2000', 'max:2100'],
            'month' => ['nullable', 'integer', 'min:1', 'max:12'],
            'tenant_ids' => ['nullable', 'array'],
            'tenant_ids.*' => ['integer'],
        ]);

        $tenantIds = ! empty($validated['tenant_ids']) ? array_map('intval', $validated['tenant_ids']) : null;
        $tenants = $this->accessibleTenants($request->user(), $tenantIds);
        $year = (int) ($validated['year'] ?? now()->year);
        $month = (int) ($validated['month'] ?? now()->month);

        return $this->success(
            $this->dossierService->buildInssApprovalReport($tenants, $year, $month)
        );
    }

    public function downloadInssApprovalPdf(Request $request): SymfonyResponse
    {
        $validated = $request->validate([
            'year' => ['nullable', 'integer', 'min:2000', 'max:2100'],
            'month' => ['nullable', 'integer', 'min:1', 'max:12'],
            'tenant_ids' => ['nullable', 'array'],
            'tenant_ids.*' => ['integer'],
            'lang' => ['nullable', 'string'],
            'disposition' => ['nullable', Rule::in(['inline', 'attachment'])],
        ]);

        $tenantIds = ! empty($validated['tenant_ids']) ? array_map('intval', $validated['tenant_ids']) : null;
        $tenants = $this->accessibleTenants($request->user(), $tenantIds);

        if ($tenants->isEmpty()) {
            return $this->error('Nenhuma empresa selecionada para gerar o relatório de aprovação do INSS.', 422);
        }

        $year = (int) ($validated['year'] ?? now()->year);
        $month = (int) ($validated['month'] ?? now()->month);
        $scopeLabel = $this->resolveScopeLabel($tenants, $tenantIds);

        $pdf = $this->dossierService->renderInssApprovalPdf(
            tenants: $tenants,
            year: $year,
            month: $month,
            scopeLabel: $scopeLabel,
            lang: $validated['lang'] ?? null,
            actor: $request->user(),
        );

        $filename = sprintf('relatorio-aprovacao-inss-%04d-%02d.pdf', $year, $month);
        if (($validated['disposition'] ?? 'attachment') === 'inline') {
            return $pdf->stream($filename);
        }

        return $pdf->download($filename);
    }

    public function saveMonthlyCompanies(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'year' => ['required', 'integer', 'min:2000', 'max:2100'],
            'month' => ['required', 'integer', 'min:1', 'max:12'],
            'entries' => ['required', 'array', 'min:1'],
            'entries.*.tenant_id' => ['required', 'integer', 'exists:tenants,id'],
            'entries.*.status' => ['required', 'string', Rule::in(CompanyMonthlyReport::STATUSES)],
            'entries.*.approval_status' => ['nullable', 'string', Rule::in(CompanyMonthlyReport::APPROVAL_STATUSES)],
            'entries.*.approval_status_manual' => ['nullable', 'boolean'],
            'entries.*.observation' => ['nullable', 'string', 'max:2000'],
            'entries.*.situation' => ['nullable', 'string', 'max:2000'],
        ]);

        $accessibleTenants = $this->accessibleTenants($request->user());
        $saved = $this->dossierService->upsertMonthlyCompanyReports(
            accessibleTenants: $accessibleTenants,
            year: (int) $validated['year'],
            month: (int) $validated['month'],
            entries: $validated['entries'],
            actor: $request->user(),
        );

        return $this->success(
            $saved->map(fn (CompanyMonthlyReport $item) => [
                'tenant_id' => $item->tenant_id,
                'year' => $item->year,
                'month' => $item->month,
                'status' => $item->status,
                'approval_status' => $item->approval_status,
                'approval_status_manual' => (bool) $item->approval_status_manual,
                'observation' => $item->observation ?? '',
                'situation' => $item->situation ?? '',
                'updated_at' => $item->updated_at?->toIso8601String(),
            ])->values()->all(),
            'Relatório mensal das empresas guardado com sucesso.'
        );
    }

    public function downloadMonthlyCompaniesPdf(Request $request): SymfonyResponse
    {
        $validated = $request->validate([
            'year' => ['required', 'integer', 'min:2000', 'max:2100'],
            'month' => ['required', 'integer', 'min:1', 'max:12'],
            'tenant_ids' => ['nullable', 'array'],
            'tenant_ids.*' => ['integer'],
            'entries' => ['nullable', 'array'],
            'entries.*.tenant_id' => ['required', 'integer', 'exists:tenants,id'],
            'entries.*.status' => ['required', 'string', Rule::in(CompanyMonthlyReport::STATUSES)],
            'entries.*.approval_status' => ['nullable', 'string', Rule::in(CompanyMonthlyReport::APPROVAL_STATUSES)],
            'entries.*.approval_status_manual' => ['nullable', 'boolean'],
            'entries.*.observation' => ['nullable', 'string', 'max:2000'],
            'entries.*.situation' => ['nullable', 'string', 'max:2000'],
            'lang' => ['nullable', 'string'],
            'disposition' => ['nullable', Rule::in(['inline', 'attachment'])],
        ]);

        $year = (int) $validated['year'];
        $month = (int) $validated['month'];
        $tenantIds = ! empty($validated['tenant_ids']) ? array_map('intval', $validated['tenant_ids']) : null;

        $accessibleAll = $this->accessibleTenants($request->user());
        if (! empty($validated['entries'])) {
            $this->dossierService->upsertMonthlyCompanyReports(
                accessibleTenants: $accessibleAll,
                year: $year,
                month: $month,
                entries: $validated['entries'],
                actor: $request->user(),
            );
        }

        $tenants = $tenantIds !== null
            ? $accessibleAll->whereIn('id', $tenantIds)->values()
            : $accessibleAll;

        if ($tenants->isEmpty()) {
            return $this->error('Nenhuma empresa selecionada para gerar o relatório mensal.', 422);
        }

        $scopeLabel = $this->resolveScopeLabel($tenants, $tenantIds);
        $pdf = $this->dossierService->renderMonthlyCompaniesPdf(
            tenants: $tenants,
            year: $year,
            month: $month,
            scopeLabel: $scopeLabel,
            lang: $validated['lang'] ?? null,
            actor: $request->user(),
        );

        $filename = sprintf('formulario-acompanhamento-empresas-%04d-%02d.pdf', $year, $month);
        if (($validated['disposition'] ?? 'attachment') === 'inline') {
            return $pdf->stream($filename);
        }

        return $pdf->download($filename);
    }

    /**
     * @param  Collection<int, Tenant>  $tenants
     * @param  array<int, int>|null  $tenantIds
     */
    private function resolveScopeLabel(Collection $tenants, ?array $tenantIds): string
    {
        if ($tenants->count() === 1) {
            return $tenants->first()->name;
        }

        return $tenantIds !== null
            ? "{$tenants->count()} empresa(s) selecionada(s)"
            : "Todas as empresas ({$tenants->count()})";
    }

    /**
     * @param  array<int, int>|null  $tenantIds
     * @return Collection<int, Tenant>
     */
    private function accessibleTenants(User $user, ?array $tenantIds = null): Collection
    {
        $this->authorize('viewAny', Tenant::class);

        return Tenant::query()
            ->when($tenantIds !== null && $tenantIds !== [], fn ($q) => $q->whereIn('id', $tenantIds))
            ->orderBy('name')
            ->get()
            ->filter(fn (Tenant $tenant) => $user->canAccessTenant($tenant->id))
            ->values();
    }

    private function authorizeTenantAccess(User $user, Tenant $tenant): void
    {
        $this->authorize('viewAny', Tenant::class);

        if (! $user->canAccessTenant($tenant->id)) {
            abort(403, 'Sem acesso a esta empresa.');
        }
    }

    /**
     * @return array<int, int>|null
     */
    private function parseTenantIds(mixed $raw): ?array
    {
        if (is_array($raw)) {
            $ids = array_values(array_unique(array_filter(array_map('intval', $raw), fn ($id) => $id > 0)));

            return $ids === [] ? null : $ids;
        }

        if (is_string($raw) && trim($raw) !== '') {
            $ids = array_values(array_unique(array_filter(array_map('intval', explode(',', $raw)), fn ($id) => $id > 0)));

            return $ids === [] ? null : $ids;
        }

        return null;
    }

    /**
     * Documentos que o RH carregou no relatório de período (folha, recibos, guia e
     * comprovativo do INSS...) de uma empresa num mês, para a contabilidade os juntar
     * ao relatório mensal do cliente.
     */
    public function periodDocumentsByNif(Request $request): JsonResponse
    {
        $this->authorize('viewAny', Tenant::class);

        $validated = $request->validate([
            'nif' => ['nullable', 'string', 'max:40'],
            'name' => ['nullable', 'string', 'max:255'],
            'year' => ['required', 'integer', 'min:2000', 'max:2100'],
            'month' => ['required', 'integer', 'min:1', 'max:12'],
        ]);

        $tenant = $this->dossierService->findTenantByTaxIdOrName(
            $validated['nif'] ?? null,
            $validated['name'] ?? null,
        );

        if (! $tenant || ! $request->user()->canAccessTenant($tenant->id)) {
            return $this->error('Empresa não encontrada no HumanCore para o NIF/nome indicado.', 404);
        }

        $periods = PayrollPeriod::withoutGlobalScopes()
            ->where('tenant_id', $tenant->id)
            ->whereYear('period_start', (int) $validated['year'])
            ->whereMonth('period_start', (int) $validated['month'])
            ->orderBy('period_start')
            ->orderBy('id')
            ->get();

        $reports = PayrollPeriodReport::withoutGlobalScopes()
            ->where('tenant_id', $tenant->id)
            ->whereIn('payroll_period_id', $periods->pluck('id'))
            ->get()
            ->keyBy('payroll_period_id');

        $documents = PayrollPeriodReportDocument::withoutGlobalScopes()
            ->where('tenant_id', $tenant->id)
            ->whereIn('payroll_period_report_id', $reports->pluck('id'))
            ->orderBy('id')
            ->get()
            ->groupBy('payroll_period_report_id');

        return $this->success([
            'tenant' => ['id' => $tenant->id, 'name' => $tenant->name, 'tax_id' => $tenant->tax_id],
            'periods' => $periods->map(function (PayrollPeriod $period) use ($reports, $documents) {
                $report = $reports->get($period->id);

                return [
                    'id' => $period->id,
                    'name' => $period->name,
                    'period_type' => $period->period_type,
                    'period_start' => $period->period_start?->format('Y-m-d'),
                    'period_end' => $period->period_end?->format('Y-m-d'),
                    'report' => $report ? [
                        'id' => $report->id,
                        'is_summary_complete' => (bool) $report->is_summary_complete,
                        'submitted_at' => $report->submitted_at?->toIso8601String(),
                    ] : null,
                    'documents' => $report ? $documents->get($report->id, collect())->map(fn (PayrollPeriodReportDocument $d) => [
                        'id' => $d->id,
                        'document_type' => $d->document_type,
                        'title' => $d->title,
                        'file_name' => $d->file_name,
                        'mime_type' => $d->mime_type,
                        'file_size' => $d->file_size,
                        'updated_at' => $d->updated_at?->toIso8601String(),
                    ])->values() : [],
                ];
            })->values(),
        ]);
    }

    public function downloadPeriodDocument(Request $request, DocumentStorageService $storage, int $document): SymfonyResponse
    {
        $this->authorize('viewAny', Tenant::class);

        $doc = PayrollPeriodReportDocument::withoutGlobalScopes()->find($document);
        if (! $doc) {
            abort(404, 'Documento não encontrado.');
        }

        $tenant = Tenant::find($doc->tenant_id);
        if (! $tenant) {
            abort(404, 'Documento não encontrado.');
        }
        $this->authorizeTenantAccess($request->user(), $tenant);

        return $storage->download($doc->file_path, $doc->file_name ?: 'documento', false);
    }

}
