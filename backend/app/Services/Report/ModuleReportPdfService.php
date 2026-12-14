<?php

namespace App\Services\Report;

use App\Support\PdfDocument;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

class ModuleReportPdfService
{
    /**
     * @param array<int, array{label: string, align?: 'left'|'right'|'center'}> $columns
     * @param array<int, array<int, string>> $rows
     * @param array<string, string> $filtersSummary
     * @param array<int, array{label: string, value: string}> $totals
     */
    public function download(
        Request $request,
        string $title,
        string $subtitle,
        string $filename,
        array $columns,
        array $rows,
        bool $isSelectedScope = false,
        array $filtersSummary = [],
        array $totals = [],
    ): SymfonyResponse {
        $orientation = count($columns) >= 6 ? 'landscape' : 'portrait';
        $tenant = function_exists('tenant') ? tenant() : null;

        $pdf = PdfDocument::make(
            view: 'pdf.module-list-report',
            data: [
                'title' => $title,
                'subtitle' => $subtitle,
                'tenant' => $tenant,
                'operatorName' => $request->user()?->name ?? 'Sistema',
                'isSelectedScope' => $isSelectedScope,
                'selectedCount' => count($rows),
                'filtersSummary' => $filtersSummary,
                'columns' => $columns,
                'rows' => $rows,
                'totals' => $totals,
            ],
            paper: 'a4',
            orientation: $orientation,
            lang: $request->input('lang') ?? $request->query('lang'),
        );

        return $pdf->download($filename);
    }
}
