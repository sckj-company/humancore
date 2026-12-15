<!DOCTYPE html>
<html lang="pt">
<head>
    <meta charset="UTF-8">
    <title>Relatório de Comparação INSS — Sistema vs PDF</title>
    @php
        $fmt = static fn (?float $v): string => $v !== null ? number_format($v, 2, ',', '.') : '—';
        $period = $report['period'] ?? [];
        $summary = $report['summary'] ?? [];
        $pdfMeta = $report['pdf_meta'] ?? [];
        $pdfTotals = $pdfMeta['totals'] ?? [];
        $sysTotals = $report['system_totals'] ?? [];
        $totalsDiffs = $report['totals_differences'] ?? [];
        $rows = \App\Support\EmployeeNameSorter::sortArrayByName($report['rows'] ?? [], ['employee_name', 'full_name', 'name']);
        $aligned = (bool) ($report['aligned'] ?? false);
        $statusMap = [
            'aligned' => ['Alinhado', 'b-ok'],
            'mismatch' => ['Divergência', 'b-err'],
            'only_in_pdf' => ['Só no PDF INSS', 'b-warn'],
            'only_in_system' => ['Só no Sistema', 'b-warn'],
        ];
    @endphp
    <style>
        @page { size: A4 landscape; margin: 10mm 11mm; }
        * { box-sizing: border-box; }
        body { font-family: 'DejaVu Sans', sans-serif; font-size: 8px; color: #1e293b; margin: 0; line-height: 1.35; }
        table { width: 100%; border-collapse: collapse; }
        .header { border-bottom: 2.5px solid #1d4ed8; padding-bottom: 6px; margin-bottom: 9px; }
        .brand { font-size: 12px; font-weight: bold; color: #0f172a; }
        .meta { font-size: 7.5px; color: #64748b; }
        .title { font-size: 12px; font-weight: bold; color: #1d4ed8; text-align: right; text-transform: uppercase; }
        .kpi-row { margin-bottom: 9px; }
        .kpi-row td { width: 20%; border: 1px solid #cbd5e1; background: #f8fafc; padding: 5px 7px; text-align: center; }
        .kpi-label { display: block; font-size: 6.8px; color: #64748b; text-transform: uppercase; }
        .kpi-val { font-size: 10.5px; font-weight: bold; color: #0f172a; margin-top: 2px; }
        .section-title {
            font-size: 8px;
            font-weight: bold;
            text-transform: uppercase;
            color: #1e3a8a;
            background: #eff6ff;
            border-left: 3px solid #2563eb;
            padding: 3.5px 7px;
            margin: 8px 0 5px;
        }
        .data-table th { background: #ffffff; color: #0f172a; padding: 5px 6px; border: 1px solid #cbd5e1; border-bottom: 1.5px solid #334155; font-size: 7.2px; font-weight: bold; text-align: left; }
        .data-table td { padding: 4.5px 6px; border: 1px solid #cbd5e1; font-size: 7.4px; vertical-align: top; }
        .data-table tr:nth-child(odd) td { background: #f8fafc; }
        .center { text-align: center !important; }
        .right { text-align: right !important; }
        .badge { display: inline-block; padding: 1.5px 5px; border-radius: 3px; font-size: 6.8px; font-weight: bold; }
        .b-ok { background: #dcfce7; color: #166534; border: 1px solid #86efac; }
        .b-err { background: #fee2e2; color: #991b1b; border: 1px solid #fca5a5; }
        .b-warn { background: #fef3c7; color: #92400e; border: 1px solid #fcd34d; }
        .diff-item { color: #991b1b; font-size: 7px; margin-bottom: 2px; }
    </style>
</head>
<body>
    <table class="header">
        <tr>
            <td style="width: 55%;">
                <div class="brand">{{ $tenant?->name ?? 'Empresa' }} — Conferência de INSS</div>
                <div class="meta">Folha: <strong>{{ $period['name'] ?? ($comparison->month.'/'.$comparison->year) }}</strong></div>
                @if(!empty($comparison->pdf_filename))
                    <div class="meta">Ficheiro PDF INSS: {{ $comparison->pdf_filename }}</div>
                @endif
            </td>
            <td style="width: 45%; text-align: right;">
                <div class="title">Comparação Sistema vs PDF INSS</div>
                <div class="meta">Estado: <span class="badge {{ $aligned ? 'b-ok' : 'b-err' }}">{{ $aligned ? '100% Alinhado' : 'Com Divergências' }}</span></div>
                <div class="meta">Emitido em: {{ now()->format('d/m/Y H:i') }} · Operador: {{ $operatorName }}</div>
            </td>
        </tr>
    </table>

    <table class="kpi-row">
        <tr>
            <td>
                <span class="kpi-label">Total INSS Sistema</span>
                <div class="kpi-val">{{ $fmt((float) ($sysTotals['total_inss'] ?? 0)) }} AOA</div>
            </td>
            <td>
                <span class="kpi-label">Total INSS PDF</span>
                <div class="kpi-val">{{ $fmt((float) ($pdfTotals['total_inss'] ?? 0)) }} AOA</div>
            </td>
            <td>
                <span class="kpi-label">Alinhados</span>
                <div class="kpi-val" style="color:#166534;">{{ $summary['matched_aligned'] ?? 0 }}</div>
            </td>
            <td>
                <span class="kpi-label">Divergências</span>
                <div class="kpi-val" style="color:#991b1b;">{{ $summary['matched_with_differences'] ?? 0 }}</div>
            </td>
            <td>
                <span class="kpi-label">Ausentes (PDF / Sistema)</span>
                <div class="kpi-val" style="color:#92400e;">{{ ($summary['only_in_pdf'] ?? 0) }} / {{ ($summary['only_in_system'] ?? 0) }}</div>
            </td>
        </tr>
    </table>

    <div class="section-title">Comparação de Totais (Sistema vs PDF INSS)</div>
    <table class="data-table">
        <thead>
            <tr>
                <th>Indicador</th>
                <th class="right">Sistema (AOA)</th>
                <th class="right">PDF INSS (AOA)</th>
                <th class="right">Diferença (AOA)</th>
                <th class="center">Situação</th>
            </tr>
        </thead>
        <tbody>
            @php
                $totalFields = [
                    ['key' => 'total_base_salary', 'label' => 'Salário Base'],
                    ['key' => 'total_additional_remunerations', 'label' => 'Remunerações Adicionais'],
                    ['key' => 'total_inss_base', 'label' => 'Base Tributável INSS'],
                    ['key' => 'total_employee_inss', 'label' => 'INSS Trabalhador (3%)'],
                    ['key' => 'total_employer_inss', 'label' => 'INSS Empresa (8%)'],
                    ['key' => 'total_inss', 'label' => 'Total INSS (11%)'],
                ];
            @endphp
            @foreach($totalFields as $tf)
                @php
                    $sv = (float) ($sysTotals[$tf['key']] ?? 0);
                    $pv = (float) ($pdfTotals[$tf['key']] ?? 0);
                    $diff = round($sv - $pv, 2);
                    $isEq = abs($diff) < 0.01;
                @endphp
                <tr>
                    <td><strong>{{ $tf['label'] }}</strong></td>
                    <td class="right">{{ $fmt($sv) }}</td>
                    <td class="right">{{ $fmt($pv) }}</td>
                    <td class="right">{{ $fmt($diff) }}</td>
                    <td class="center">
                        <span class="badge {{ $isEq ? 'b-ok' : 'b-err' }}">{{ $isEq ? 'Igual' : 'Diferente' }}</span>
                    </td>
                </tr>
            @endforeach
        </tbody>
    </table>

    <div class="section-title">Detalhe por Funcionário ({{ count($rows) }} registos)</div>
    <table class="data-table">
        <thead>
            <tr>
                <th style="width: 22%;">Funcionário</th>
                <th style="width: 11%;">Nº INSS</th>
                <th class="center" style="width: 11%;">Estado</th>
                <th class="right" style="width: 11%;">Base Sistema</th>
                <th class="right" style="width: 11%;">Base PDF</th>
                <th class="right" style="width: 10%;">INSS Sist.</th>
                <th class="right" style="width: 10%;">INSS PDF</th>
                <th style="width: 14%;">Divergências / Erros</th>
            </tr>
        </thead>
        <tbody>
            @forelse($rows as $row)
                @php
                    [$stLabel, $stClass] = $statusMap[$row['status'] ?? ''] ?? ['—', 'b-warn'];
                    $sys = $row['system'] ?? null;
                    $pdf = $row['pdf'] ?? null;
                    $sysTotalRow = $sys ? (float) ($sys['total_inss'] ?? 0) : null;
                    $pdfTotalRow = $pdf ? round((float) ($pdf['employee_inss'] ?? 0) + (float) ($pdf['employer_inss'] ?? 0), 2) : null;
                    $diffs = $row['differences'] ?? [];
                @endphp
                <tr>
                    <td><strong>{{ $row['employee_name'] ?? '—' }}</strong></td>
                    <td>{{ $row['social_security_id'] ?: '—' }}</td>
                    <td class="center"><span class="badge {{ $stClass }}">{{ $stLabel }}</span></td>
                    <td class="right">{{ $sys ? $fmt((float) ($sys['inss_base'] ?? 0)) : '—' }}</td>
                    <td class="right">{{ $pdf ? $fmt((float) ($pdf['total'] ?? 0)) : '—' }}</td>
                    <td class="right">{{ $sysTotalRow !== null ? $fmt($sysTotalRow) : '—' }}</td>
                    <td class="right">{{ $pdfTotalRow !== null ? $fmt($pdfTotalRow) : '—' }}</td>
                    <td>
                        @if(empty($diffs))
                            <span style="color:#64748b;">Sem erros</span>
                        @else
                            @foreach($diffs as $d)
                                <div class="diff-item">• {{ $d['message'] ?? ($d['label'] ?? 'Divergência') }}</div>
                            @endforeach
                        @endif
                    </td>
                </tr>
            @empty
                <tr>
                    <td colspan="8" class="center">Sem registos para apresentar.</td>
                </tr>
            @endforelse
        </tbody>
    </table>

    @include('pdf.partials.report-signatures', [
        'signatureSlots' => $signatureSlots ?? [],
        'hrFallback' => $operatorName ?? 'Recursos Humanos',
        'tenantName' => $tenant?->name ?? 'Entidade Empregadora',
    ])
</body>
</html>
