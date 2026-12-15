<!DOCTYPE html>
<html lang="pt">
<head>
    <meta charset="UTF-8">
    <title>Relatório de Aprovação do INSS</title>
    @php
        $range = $report['range'];
        $rows = $report['rows'] ?? [];
        $totals = $report['totals'] ?? [];
        $fmt = static fn (float|int|null $v): string => number_format((float) ($v ?? 0), 2, ',', '.');
    @endphp
    <style>
        @page { size: A4 landscape; margin: 9mm 10mm; }
        * { box-sizing: border-box; }
        body { font-family: 'DejaVu Sans', sans-serif; font-size: 7.5px; color: #1e293b; margin: 0; line-height: 1.3; }
        table { width: 100%; border-collapse: collapse; }
        .header { border-bottom: 2.5px solid #1d4ed8; padding-bottom: 6px; margin-bottom: 8px; }
        .brand { font-size: 12px; font-weight: bold; color: #0f172a; }
        .meta { font-size: 7.4px; color: #64748b; }
        .title { font-size: 12.5px; font-weight: bold; color: #1d4ed8; text-align: right; }
        .kpi-row { margin-bottom: 8px; }
        .kpi-row td { width: 16.66%; border: 1px solid #cbd5e1; background: #f8fafc; padding: 5px 6px; text-align: center; }
        .kpi-label { display: block; font-size: 6.5px; color: #64748b; text-transform: uppercase; }
        .kpi-val { font-size: 9.8px; font-weight: bold; color: #0f172a; margin-top: 1.5px; }
        .grid th, .grid td { border: 1px solid #cbd5e1; padding: 3.5px 5px; }
        .grid thead th { background: #ffffff; color: #0f172a; border: 1px solid #cbd5e1; border-bottom: 1.5px solid #334155; font-size: 6.9px; font-weight: bold; text-transform: uppercase; text-align: left; }
        .grid thead th.num { text-align: right; }
        .grid thead th.center { text-align: center; }
        .grid tbody tr:nth-child(even) { background: #f8fafc; }
        .grid tfoot td { background: #e2e8f0; font-weight: bold; border-top: 2px solid #64748b; }
        .num { text-align: right; font-variant-numeric: tabular-nums; white-space: nowrap; }
        .center { text-align: center; }
        .badge { display: inline-block; padding: 1.5px 5px; border-radius: 3px; font-size: 6.6px; font-weight: bold; }
        .badge-ok { background: #dcfce7; color: #166534; border: 1px solid #86efac; }
        .badge-warn { background: #fee2e2; color: #991b1b; border: 1px solid #fca5a5; }
        .badge-pending { background: #fef3c7; color: #92400e; border: 1px solid #fcd34d; }
        .badge-muted { background: #f1f5f9; color: #475569; border: 1px solid #cbd5e1; }
        .sub { font-size: 6.4px; color: #64748b; margin-top: 1px; }
        .footer { margin-top: 8px; font-size: 6.8px; color: #64748b; text-align: right; }
    </style>
</head>
<body>
    <table class="header">
        <tr>
            <td style="width: 60%;">
                <div class="brand">HumanCore — Relatório de Aprovação do INSS</div>
                <div class="meta">
                    Âmbito: {{ $scopeLabel }} · Referência: {{ $range['label'] }} ({{ $range['start_date'] }} a {{ $range['end_date'] }})
                </div>
            </td>
            <td style="width: 40%;">
                <div class="title">APROVAÇÃO DO INSS — {{ strtoupper($range['label']) }}</div>
                <div class="meta" style="text-align: right;">
                    Emitido em {{ now()->format('d/m/Y H:i') }} por {{ $operatorName }}
                </div>
            </td>
        </tr>
    </table>

    <table class="kpi-row">
        <tr>
            <td>
                <span class="kpi-label">Empresas c/ INSS</span>
                <span class="kpi-val">{{ $totals['companies_count'] ?? 0 }}</span>
            </td>
            <td>
                <span class="kpi-label">Comparadas / Alinhadas</span>
                <span class="kpi-val">{{ $totals['compared_count'] ?? 0 }} / {{ $totals['aligned_count'] ?? 0 }}</span>
            </td>
            <td>
                <span class="kpi-label">Com Divergências / Pendentes</span>
                <span class="kpi-val">{{ $totals['divergent_count'] ?? 0 }} / {{ $totals['not_compared_count'] ?? 0 }}</span>
            </td>
            <td>
                <span class="kpi-label">Func. Pagam / Não Pagam INSS</span>
                <span class="kpi-val">{{ $totals['paying_employees'] ?? 0 }} / {{ $totals['non_paying_employees'] ?? 0 }}</span>
            </td>
            <td>
                <span class="kpi-label">Total Sistema (11%)</span>
                <span class="kpi-val">{{ $fmt($totals['system_inss_11'] ?? 0) }}</span>
            </td>
            <td>
                <span class="kpi-label">Total Arquivo Comparação (11%)</span>
                <span class="kpi-val">{{ $fmt($totals['file_inss_11'] ?? 0) }}</span>
            </td>
        </tr>
    </table>

    @if(count($rows) === 0)
        <p style="padding: 16px; text-align: center; border: 1px solid #cbd5e1; background: #f8fafc;">
            Nenhuma empresa selecionada possui funcionários a pagar INSS no período {{ $range['label'] }}.
        </p>
    @else
        <table class="grid">
            <thead>
                <tr>
                    <th style="width: 22%;">Empresa</th>
                    <th style="width: 17%;">Estado Comparação ({{ $range['label'] }})</th>
                    <th class="center" style="width: 7%;">Pagam INSS</th>
                    <th class="center" style="width: 7%;">Não Pagam</th>
                    <th class="num" style="width: 10%;">Sistema 3%</th>
                    <th class="num" style="width: 10%;">Sistema 8%</th>
                    <th class="num" style="width: 10%;">Sistema Total (11%)</th>
                    <th class="num" style="width: 10%;">Arquivo Comparação</th>
                    <th class="num" style="width: 7%;">Diferença</th>
                </tr>
            </thead>
            <tbody>
                @foreach($rows as $row)
                    <tr>
                        <td>
                            <strong>{{ $row['name'] }}</strong>
                            <div class="sub">
                                {{ $row['tax_id'] ? 'NIF: '.$row['tax_id'] : '' }}
                                {{ ($row['tax_id'] && $row['inss_number']) ? ' · ' : '' }}
                                {{ $row['inss_number'] ? 'NISS: '.$row['inss_number'] : '' }}
                            </div>
                        </td>
                        <td>
                            @if($row['comparison_state'] === 'not_needed')
                                <span class="badge badge-muted">Não precisa</span>
                            @elseif($row['comparison_state'] === 'aligned')
                                <span class="badge badge-ok">Alinhado / Aprovado</span>
                            @elseif($row['comparison_state'] === 'divergent')
                                <span class="badge badge-warn">Divergências ({{ $row['total_issues'] }})</span>
                            @else
                                <span class="badge badge-pending">Não comparado</span>
                            @endif
                            @if($row['has_comparison'])
                                <div class="sub">{{ $row['pdf_filename'] ?? 'Ficheiro INSS' }} ({{ $row['compared_at'] }})</div>
                            @endif
                        </td>
                        <td class="center"><strong>{{ $row['paying_employees'] }}</strong></td>
                        <td class="center">{{ $row['non_paying_employees'] }}</td>
                        <td class="num">{{ $fmt($row['system_inss_3']) }}</td>
                        <td class="num">{{ $fmt($row['system_inss_8']) }}</td>
                        <td class="num"><strong>{{ $fmt($row['system_inss_11']) }}</strong></td>
                        <td class="num">
                            @if($row['file_inss_11'] !== null)
                                <strong>{{ $fmt($row['file_inss_11']) }}</strong>
                            @else
                                —
                            @endif
                        </td>
                        <td class="num">
                            @if($row['difference_11'] !== null)
                                @if(abs($row['difference_11']) < 0.01)
                                    0,00
                                @else
                                    <span style="color: #b91c1c; font-weight: bold;">{{ $fmt($row['difference_11']) }}</span>
                                @endif
                            @else
                                —
                            @endif
                        </td>
                    </tr>
                @endforeach
            </tbody>
            <tfoot>
                <tr>
                    <td colspan="2">TOTAIS ({{ $totals['companies_count'] ?? 0 }} empresas)</td>
                    <td class="center">{{ $totals['paying_employees'] ?? 0 }}</td>
                    <td class="center">{{ $totals['non_paying_employees'] ?? 0 }}</td>
                    <td class="num">{{ $fmt($totals['system_inss_3'] ?? 0) }}</td>
                    <td class="num">{{ $fmt($totals['system_inss_8'] ?? 0) }}</td>
                    <td class="num">{{ $fmt($totals['system_inss_11'] ?? 0) }}</td>
                    <td class="num">{{ $fmt($totals['file_inss_11'] ?? 0) }}</td>
                    <td class="num">{{ $fmt(round(($totals['system_inss_11'] ?? 0) - ($totals['file_inss_11'] ?? 0), 2)) }}</td>
                </tr>
            </tfoot>
        </table>
    @endif

    @include('pdf.partials.report-signatures', [
        'signatureSlots' => $signatureSlots ?? [],
        'hrFallback' => $operatorName ?? 'Recursos Humanos',
        'employerFallback' => $scopeLabel ?? 'Entidade Empregadora',
    ])

    <div class="footer">
        HumanCore · Relatório de Aprovação do INSS · {{ $range['label'] }}
    </div>
</body>
</html>
