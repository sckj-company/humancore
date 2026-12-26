<!DOCTYPE html>
<html lang="pt">
<head>
    <meta charset="UTF-8">
    <title>Acordo de Mudança de Dia de Trabalho</title>
    @php
        $isBilingual = $isBilingual ?? (($lang ?? 'bilingual') !== 'pt');
        $bi = static fn (string $pt, string $zh): string => $isBilingual
            ? e($pt).' <span class="zh-inline">/ '.e($zh).'</span>'
            : e($pt);
        $origDate = $swap->original_work_date ? \Carbon\Carbon::parse($swap->original_work_date) : null;
        $compDate = $swap->compensation_date ? \Carbon\Carbon::parse($swap->compensation_date) : null;
        $weekdays = [
            0 => 'Domingo',
            1 => 'Segunda-feira',
            2 => 'Terça-feira',
            3 => 'Quarta-feira',
            4 => 'Quinta-feira',
            5 => 'Sexta-feira',
            6 => 'Sábado',
        ];
        $origLabel = $origDate ? $origDate->format('d/m/Y').' ('.$weekdays[$origDate->dayOfWeek].')' : '—';
        $compLabel = $compDate ? $compDate->format('d/m/Y').' ('.$weekdays[$compDate->dayOfWeek].')' : '—';
        $statusLabel = match ($swap->status) {
            'approved' => 'Aprovado',
            'rejected' => 'Rejeitado',
            'cancelled' => 'Cancelado',
            default => 'Pendente de Aprovação',
        };
        $docCode = sprintf('MUD-%05d', $swap->id);
    @endphp
    <style>
        @page { size: A4 portrait; margin: 14mm 15mm; }
        @font-face {
            font-family: 'Droid Sans Fallback';
            src: url('{{ resource_path('fonts/DroidSansFallbackFull.ttf') }}') format('truetype');
            font-weight: normal;
            font-style: normal;
        }
        * { box-sizing: border-box; }
        body {
            font-family: 'DejaVu Sans', 'Droid Sans Fallback', sans-serif;
            font-size: 9.5px;
            line-height: 1.4;
            color: #1e293b;
            margin: 0;
            padding: 0;
        }
        table { width: 100%; border-collapse: collapse; }
        .header-bar {
            border-bottom: 2px solid #0f766e;
            padding-bottom: 8px;
            margin-bottom: 12px;
        }
        .company-name { font-size: 13px; font-weight: bold; color: #0f172a; }
        .company-meta { font-size: 8px; color: #475569; margin-top: 2px; }
        .doc-title { font-size: 11.5px; font-weight: bold; color: #0f766e; text-align: right; }
        .doc-code { font-size: 8px; color: #475569; text-align: right; margin-top: 2px; }
        .zh-inline { color: #64748b; font-size: 8px; font-weight: normal; }
        .section-title {
            font-size: 8.5px;
            font-weight: bold;
            text-transform: uppercase;
            color: #115e59;
            background: #f0fdfa;
            border-left: 3px solid #0d9488;
            padding: 4px 8px;
            margin: 12px 0 6px;
        }
        .info-grid td {
            padding: 5px 7px;
            border: 1px solid #e2e8f0;
            font-size: 9px;
            vertical-align: top;
        }
        .info-label { font-weight: bold; color: #475569; width: 26%; background: #f8fafc; }
        .declaration-box {
            border: 1px solid #cbd5e1;
            background: #f8fafc;
            padding: 10px 12px;
            margin-top: 10px;
            font-size: 9px;
            line-height: 1.5;
        }
        .signatures { margin-top: 26px; }
        .signatures td {
            width: 33.33%;
            text-align: center;
            vertical-align: bottom;
            padding: 0 10px;
        }
        .sig-line {
            border-top: 1px solid #334155;
            margin-top: 38px;
            padding-top: 5px;
            font-size: 8.5px;
            font-weight: bold;
            color: #0f172a;
        }
        .sig-sub { font-size: 7.8px; color: #64748b; margin-top: 2px; }
        .footer {
            margin-top: 24px;
            border-top: 1px solid #e2e8f0;
            padding-top: 6px;
            font-size: 7.5px;
            color: #64748b;
        }
    </style>
</head>
<body>
    <div class="header-bar">
        <table>
            <tr>
                <td style="width: 55%;">
                    <div class="company-name">{{ $tenant?->name ?? 'Empresa' }}</div>
                    <div class="company-meta">
                        @if($tenant?->tax_id) NIF: {{ $tenant->tax_id }} @endif
                        @if($tenant?->address) · {{ $tenant->address }} @endif
                    </div>
                </td>
                <td style="width: 45%;">
                    <div class="doc-title">{!! $bi('ACORDO DE MUDANÇA DE DIA DE TRABALHO', '调班 / 补班协议') !!}</div>
                    <div class="doc-code">Ref.: {{ $docCode }} · Emissão: {{ now()->format('d/m/Y H:i') }}</div>
                </td>
            </tr>
        </table>
    </div>

    <div class="section-title">{!! $bi('1. Dados do Funcionário', '员工信息') !!}</div>
    <table class="info-grid">
        <tr>
            <td class="info-label">Nome Completo</td>
            <td>{{ $employee?->full_name ?? '—' }}</td>
            <td class="info-label">Código</td>
            <td>{{ $employee?->employee_code ?? '—' }}</td>
        </tr>
        <tr>
            <td class="info-label">Departamento</td>
            <td>{{ $employee?->department?->name ?? '—' }}</td>
            <td class="info-label">Cargo / Função</td>
            <td>{{ $employee?->position?->title ?? '—' }}</td>
        </tr>
    </table>

    <div class="section-title">{!! $bi('2. Detalhes da Mudança e Compensação', '调班与补班详情') !!}</div>
    <table class="info-grid">
        <tr>
            <td class="info-label">Dia de Trabalho Original (Dispensa)</td>
            <td><strong>{{ $origLabel }}</strong></td>
            <td class="info-label">Dia de Compensação (Trabalho)</td>
            <td><strong>{{ $compLabel }}</strong></td>
        </tr>
        <tr>
            <td class="info-label">Estado do Pedido</td>
            <td>{{ $statusLabel }}</td>
            <td class="info-label">Aprovado por</td>
            <td>{{ $swap->approvedBy?->name ?? '—' }}</td>
        </tr>
        <tr>
            <td class="info-label">Motivo / Observações</td>
            <td colspan="3">{{ $swap->reason ?: 'Sem observações adicionais.' }}</td>
        </tr>
    </table>

    <div class="section-title">{!! $bi('3. Termos do Acordo', '协议条款') !!}</div>
    <div class="declaration-box">
        Pelo presente documento, as partes acordam a alteração pontual da escala de trabalho do funcionário acima identificado,
        ficando dispensado de comparecer no dia <strong>{{ $origLabel }}</strong> (sem marcação de falta e sem desconto salarial)
        e comprometendo-se a compensar integralmente a jornada de trabalho no dia <strong>{{ $compLabel }}</strong>,
        o qual será contabilizado para todos os efeitos como dia normal de trabalho semanal na folha de salários.
        <br><br>
        Este documento deve ser assinado pelo funcionário e pelos responsáveis da empresa e posteriormente carregado no sistema.
    </div>

    <table class="signatures">
        <tr>
            <td>
                <div class="sig-line">O Funcionário</div>
                <div class="sig-sub">{{ $employee?->full_name ?? '' }}</div>
                <div class="sig-sub">Data: ____ / ____ / ________</div>
            </td>
            <td>
                <div class="sig-line">O Responsável / Chefia</div>
                <div class="sig-sub">Assinatura e Carimbo</div>
                <div class="sig-sub">Data: ____ / ____ / ________</div>
            </td>
            <td>
                <div class="sig-line">A Empresa / Recursos Humanos</div>
                <div class="sig-sub">{{ $tenant?->name ?? '' }}</div>
                <div class="sig-sub">Data: ____ / ____ / ________</div>
            </td>
        </tr>
    </table>

    <div class="footer">
        Documento gerado eletronicamente por {{ $operatorName }} · {{ $docCode }}
    </div>
</body>
</html>
