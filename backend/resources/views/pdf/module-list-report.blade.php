<!DOCTYPE html>
<html lang="pt">
<head>
    <meta charset="UTF-8">
    <title>{{ $title }}</title>
    <style>
        @page { margin: 12mm 12mm 14mm 12mm; }
        @font-face {
            font-family: 'Droid Sans Fallback';
            src: url('{{ resource_path('fonts/DroidSansFallbackFull.ttf') }}') format('truetype');
            font-weight: normal;
            font-style: normal;
        }
        * { box-sizing: border-box; }
        body {
            font-family: 'DejaVu Sans', 'Droid Sans Fallback', sans-serif;
            font-size: 8.5px;
            color: #1e293b;
            margin: 0;
            padding: 0;
        }
        .header {
            border-bottom: 2px solid #0f766e;
            padding-bottom: 8px;
            margin-bottom: 10px;
        }
        .header-table { width: 100%; border-collapse: collapse; }
        .company-name { font-size: 12.5px; font-weight: bold; color: #0f172a; }
        .company-meta { font-size: 7.8px; color: #475569; margin-top: 2px; }
        .report-title { font-size: 12px; font-weight: bold; color: #0f766e; text-align: right; }
        .report-sub { font-size: 8px; color: #475569; text-align: right; margin-top: 2px; }
        .meta-bar {
            background: #f8fafc;
            border: 1px solid #cbd5e1;
            border-radius: 3px;
            padding: 6px 8px;
            margin-bottom: 10px;
            font-size: 7.8px;
            color: #334155;
        }
        .meta-pill {
            display: inline-block;
            margin-right: 12px;
        }
        table.data-table {
            width: 100%;
            border-collapse: collapse;
        }
        table.data-table th {
            background: #ffffff;
            color: #0f172a;
            font-size: 7.6px;
            font-weight: bold;
            text-transform: uppercase;
            letter-spacing: 0.3px;
            padding: 5px 6px;
            text-align: left;
            border: 1px solid #cbd5e1;
            border-bottom: 1.5px solid #334155;
        }
        table.data-table td {
            padding: 4.5px 6px;
            border-bottom: 1px solid #e2e8f0;
            border-left: 1px solid #f1f5f9;
            border-right: 1px solid #f1f5f9;
            font-size: 8px;
            vertical-align: top;
        }
        table.data-table tbody tr:nth-child(even) {
            background: #f8fafc;
        }
        .text-right { text-align: right !important; }
        .text-center { text-align: center !important; }
        .totals-box {
            margin-top: 10px;
            border: 1px solid #cbd5e1;
            background: #f8fafc;
            padding: 6px 10px;
        }
        .totals-item {
            display: inline-block;
            margin-right: 18px;
            font-size: 8.5px;
        }
        .footer {
            margin-top: 12px;
            border-top: 1px solid #e2e8f0;
            padding-top: 5px;
            font-size: 7.3px;
            color: #64748b;
        }
    </style>
</head>
<body>
    <div class="header">
        <table class="header-table">
            <tr>
                <td>
                    <div class="company-name">{{ $tenant?->name ?? config('app.name', 'HumanCore') }}</div>
                    @if($tenant?->nif)
                        <div class="company-meta">NIF: {{ $tenant->nif }}</div>
                    @endif
                </td>
                <td>
                    <div class="report-title">{{ $title }}</div>
                    <div class="report-sub">{{ $subtitle }}</div>
                </td>
            </tr>
        </table>
    </div>

    <div class="meta-bar">
        <span class="meta-pill">
            <strong>Âmbito:</strong>
            {{ $isSelectedScope ? "Registos Selecionados ({$selectedCount})" : "Relatório Geral ({$selectedCount} registos)" }}
        </span>
        <span class="meta-pill"><strong>Emitido por:</strong> {{ $operatorName }}</span>
        <span class="meta-pill"><strong>Data:</strong> {{ now()->format('d/m/Y H:i') }}</span>
        @foreach($filtersSummary as $fLabel => $fVal)
            @if(filled($fVal))
                <span class="meta-pill"><strong>{{ $fLabel }}:</strong> {{ $fVal }}</span>
            @endif
        @endforeach
    </div>

    @if(count($rows) === 0)
        <div style="padding: 18px; text-align: center; border: 1px dashed #cbd5e1; color: #64748b;">
            Sem registos encontrados para os critérios selecionados.
        </div>
    @else
        <table class="data-table">
            <thead>
                <tr>
                    @foreach($columns as $col)
                        <th class="{{ ($col['align'] ?? 'left') === 'right' ? 'text-right' : (($col['align'] ?? 'left') === 'center' ? 'text-center' : '') }}">
                            {{ $col['label'] }}
                        </th>
                    @endforeach
                </tr>
            </thead>
            <tbody>
                @foreach($rows as $row)
                    <tr>
                        @foreach($row as $idx => $cell)
                            @php $align = $columns[$idx]['align'] ?? 'left'; @endphp
                            <td class="{{ $align === 'right' ? 'text-right' : ($align === 'center' ? 'text-center' : '') }}">
                                {{ $cell }}
                            </td>
                        @endforeach
                    </tr>
                @endforeach
            </tbody>
        </table>
    @endif

    @if(!empty($totals))
        <div class="totals-box">
            @foreach($totals as $total)
                <span class="totals-item">
                    <strong>{{ $total['label'] }}:</strong> {{ $total['value'] }}
                </span>
            @endforeach
        </div>
    @endif

    @include('pdf.partials.report-signatures', [
        'signatureSlots' => $signatureSlots ?? [],
        'hrFallback' => $operatorName ?? 'Recursos Humanos',
        'tenantName' => $tenant?->name ?? 'Entidade Empregadora',
    ])

    <div class="footer">
        {{ config('app.name', 'HumanCore') }} · Gerado em {{ now()->format('d/m/Y H:i') }}
    </div>
</body>
</html>
