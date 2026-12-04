<!DOCTYPE html>
<html lang="pt">
<head>
    <meta charset="UTF-8">
    <title>Formulário de Acompanhamento das Empresas</title>
    @php
        $isBilingual = $isBilingual ?? (($lang ?? 'bilingual') !== 'pt');
        $bi = static fn (string $pt, string $zh): string => $isBilingual
            ? e($pt).' <span class="zh-inline">/ '.e($zh).'</span>'
            : e($pt);
        $statusLabel = static function (string $status) use ($isBilingual): array {
            return match ($status) {
                'ok' => ['Ok', '完成', 'b-ok'],
                'cancelado' => ['Cancelado', '已取消', 'b-cancel'],
                default => ['Andamento', '进行中', 'b-progress'],
            };
        };
        $approvalLabel = static function (string $approval): array {
            return match ($approval) {
                'autorizado' => ['Autorizado', '已批准', 'b-ok'],
                'pendente' => ['Pendente', '待处理', 'b-progress'],
                default => ['Não', '未提交', 'b-cancel'],
            };
        };
        $fmtMoney = static fn (?float $v): string => $v !== null ? number_format($v, 2, ',', '.') : '—';
    @endphp
    <style>
        @page { size: A4 landscape; margin: 10mm 11mm; }
        @if($isBilingual)
        @font-face {
            font-family: 'Droid Sans Fallback';
            src: url('{{ resource_path('fonts/DroidSansFallbackFull.ttf') }}') format('truetype');
            font-weight: normal;
            font-style: normal;
        }
        @font-face {
            font-family: 'Droid Sans Fallback';
            src: url('{{ resource_path('fonts/DroidSansFallbackFull.ttf') }}') format('truetype');
            font-weight: bold;
            font-style: normal;
        }
        @endif
        * { box-sizing: border-box; }
        body { font-family: 'DejaVu Sans', 'Droid Sans Fallback', sans-serif; font-size: 8px; color: #1e293b; margin: 0; line-height: 1.35; }
        table { width: 100%; border-collapse: collapse; }
        .header { border-bottom: 2.5px solid #1d4ed8; padding-bottom: 6px; margin-bottom: 9px; }
        .brand { font-size: 12px; font-weight: bold; color: #0f172a; }
        .meta { font-size: 7.5px; color: #64748b; }
        .title { font-size: 12px; font-weight: bold; color: #1d4ed8; text-align: right; text-transform: uppercase; }
        .zh-inline { color: #64748b; font-size: 7px; font-weight: normal; }
        .kpi-row { margin-bottom: 9px; }
        .kpi-row td { width: 25%; border: 1px solid #cbd5e1; background: #f8fafc; padding: 5.5px 7px; text-align: center; }
        .kpi-label { display: block; font-size: 6.8px; color: #64748b; text-transform: uppercase; }
        .kpi-val { font-size: 10.5px; font-weight: bold; color: #0f172a; margin-top: 2px; }
        .kpi-ok { color: #166534; }
        .kpi-progress { color: #b45309; }
        .kpi-cancel { color: #991b1b; }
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
        .data-table th { background: #1e293b; color: #ffffff; padding: 5px 6px; border: 1px solid #334155; font-size: 7.2px; text-align: left; }
        .data-table td { padding: 4.8px 6px; border: 1px solid #cbd5e1; font-size: 7.6px; vertical-align: top; }
        .data-table tr:nth-child(odd) td { background: #f8fafc; }
        .right { text-align: right !important; }
        .center { text-align: center !important; }
        .badge { display: inline-block; padding: 1.5px 6px; border-radius: 3px; font-size: 6.9px; font-weight: bold; }
        .b-ok { background: #dcfce7; color: #166534; border: 1px solid #86efac; }
        .b-progress { background: #fef3c7; color: #92400e; border: 1px solid #fcd34d; }
        .b-cancel { background: #fee2e2; color: #991b1b; border: 1px solid #fca5a5; }
        .empty-text { color: #94a3b8; font-style: italic; }
        .signatures { width: 100%; margin-top: 16px; page-break-inside: avoid; }
        .signatures td { width: 50%; padding: 0 36px; text-align: center; vertical-align: bottom; }
        .sig-space { height: 22px; border-bottom: 1px solid #475569; margin-bottom: 3px; }
        .sig-role { font-size: 7.5px; font-weight: bold; }
        .sig-sub { font-size: 6.7px; color: #64748b; }
    </style>
</head>
<body>
    <table class="header">
        <tr>
            <td style="width: 55%;">
                <div class="brand">SCKJ - RH — {!! $bi('Gestão de Empresas', '企业管理') !!}</div>
                <div class="meta">{!! $bi('Âmbito', '范围') !!}: <strong>{{ $scopeLabel }}</strong></div>
                <div class="meta">{!! $bi('Mês de Referência', '参考月份') !!}: {{ $range['label'] }}@if($isBilingual) / {{ $range['label_zh'] }}@endif</div>
            </td>
            <td style="width: 48%; text-align: right;">
                <div class="title">{!! $bi('Formulário de Acompanhamento das Empresas', '企业跟踪表') !!}</div>
                <div class="meta">{!! $bi('Emitido em', '签发日期') !!}: {{ now()->format('d/m/Y H:i') }}</div>
                <div class="meta">{!! $bi('Operador', '操作员') !!}: {{ $operatorName }}</div>
            </td>
        </tr>
    </table>

    <table class="kpi-row">
        <tr>
            <td>
                <span class="kpi-label">{!! $bi('Total de Empresas', '企业总数') !!}</span>
                <div class="kpi-val">{{ $counts['total'] }}</div>
            </td>
            <td>
                <span class="kpi-label">{!! $bi('Ok (Concluídas)', '完成 (Ok)') !!}</span>
                <div class="kpi-val kpi-ok">{{ $counts['ok'] }}</div>
            </td>
            <td>
                <span class="kpi-label">{!! $bi('Em Andamento', '进行中') !!}</span>
                <div class="kpi-val kpi-progress">{{ $counts['andamento'] }}</div>
            </td>
            <td>
                <span class="kpi-label">{!! $bi('Cancelado', '已取消') !!}</span>
                <div class="kpi-val kpi-cancel">{{ $counts['cancelado'] }}</div>
            </td>
        </tr>
    </table>

    <div class="section-title">{!! $bi('LISTAGEM MENSAL DE EMPRESAS — DATA, EMPRESA, SERVIÇO PRESTADO, ESTADO, SITUAÇÃO DE APROVAÇÃO, INSS E OBSERVAÇÕES', '企业月度明细 — 日期、公司、提供服务、状态、审批状态、社保对比与备注') !!}</div>
    <table class="data-table">
        <tbody>
            <tr>
                <th class="center" style="width: 3%;">{!! $bi('Nº', '序号') !!}</th>
                <th class="center" style="width: 7%;">{!! $bi('Data', '日期') !!}</th>
                <th style="width: 15%;">{!! $bi('Empresa / NIF', '公司 / 税号') !!}</th>
                <th style="width: 12%;">{!! $bi('Serviço Prestado', '提供服务') !!}</th>
                <th class="center" style="width: 8%;">{!! $bi('Estado', '状态') !!}</th>
                <th class="center" style="width: 9%;">{!! $bi('Situação de Aprovação', '审批状态') !!}</th>
                <th class="right" style="width: 9%;">{!! $bi('INSS Sistema', '系统社保') !!}</th>
                <th class="right" style="width: 9%;">{!! $bi('INSS PDF', 'PDF社保') !!}</th>
                <th class="center" style="width: 7%;">{!! $bi('INSS Comp.', '社保对比') !!}</th>
                <th style="width: 11%;">{!! $bi('Observação', '备注') !!}</th>
                <th style="width: 10%;">{!! $bi('Situação', '情况') !!}</th>
            </tr>
            @forelse($rows as $idx => $row)
                @php([$stPt, $stZh, $stClass] = $statusLabel($row['status']))
                @php([$apPt, $apZh, $apClass] = $approvalLabel($row['approval_status'] ?? 'nao'))
                @php($sysInss = (float) ($row['system_total_inss'] ?? 0))
                @php($pdfInss = $row['pdf_total_inss'] ?? null)
                @php($inssEqual = $row['inss_is_equal'] ?? null)
                <tr>
                    <td class="center">{{ $idx + 1 }}</td>
                    <td class="center" style="white-space: nowrap;">{{ $row['report_date'] ?? ($reportDate ?? now()->format('d/m/Y')) }}</td>
                    <td>
                        <strong>{{ $row['name'] }}</strong>
                        @if(! empty($row['tax_id']))
                            <div style="font-size:6.5px;color:#64748b;">NIF: {{ $row['tax_id'] }}</div>
                        @endif
                    </td>
                    <td>{!! $bi($row['service_provided'] ?? 'Serviço de Recursos Humanos - Mensal', '人力资源服务 - 月度') !!}</td>
                    <td class="center">
                        <span class="badge {{ $stClass }}">{{ $stPt }}@if($isBilingual) / {{ $stZh }}@endif</span>
                    </td>
                    <td class="center">
                        <span class="badge {{ $apClass }}">{{ $apPt }}@if($isBilingual) / {{ $apZh }}@endif</span>
                    </td>
                    <td class="right" style="white-space: nowrap;">{{ $fmtMoney($sysInss) }}</td>
                    <td class="right" style="white-space: nowrap;">{{ $pdfInss !== null ? $fmtMoney((float) $pdfInss) : '—' }}</td>
                    <td class="center">
                        @if($pdfInss === null)
                            <span class="empty-text">—</span>
                        @elseif($inssEqual)
                            <span class="badge b-ok">{!! $bi('Igual', '一致') !!}</span>
                        @else
                            <span class="badge b-cancel">{!! $bi('Diferente', '差异') !!}</span>
                        @endif
                    </td>
                    <td>
                        @if(trim((string) ($row['observation'] ?? '')) !== '')
                            {!! nl2br(e($row['observation'])) !!}
                        @else
                            <span class="empty-text">—</span>
                        @endif
                    </td>
                    <td>
                        @if(trim((string) ($row['situation'] ?? '')) !== '')
                            {!! nl2br(e($row['situation'])) !!}
                        @else
                            <span class="empty-text">—</span>
                        @endif
                    </td>
                </tr>
            @empty
                <tr>
                    <td colspan="11" class="center empty-text">{!! $bi('Nenhuma empresa incluída.', '暂无企业数据。') !!}</td>
                </tr>
            @endforelse
            @if(!empty($inssSummary))
                <tr style="background:#eff6ff;font-weight:bold;">
                    <td colspan="6" class="right">{!! $bi('TOTAIS INSS', '社保总计') !!}:</td>
                    <td class="right" style="white-space: nowrap;">{{ $fmtMoney((float) ($inssSummary['total_system_inss'] ?? 0)) }}</td>
                    <td class="right" style="white-space: nowrap;">{{ ($inssSummary['companies_with_pdf'] ?? 0) > 0 ? $fmtMoney((float) ($inssSummary['total_pdf_inss'] ?? 0)) : '—' }}</td>
                    <td class="center">
                        @if(($inssSummary['companies_with_pdf'] ?? 0) > 0)
                            @php($allEq = abs((float) ($inssSummary['total_system_inss'] ?? 0) - (float) ($inssSummary['total_pdf_inss'] ?? 0)) < 0.01)
                            <span class="badge {{ $allEq ? 'b-ok' : 'b-cancel' }}">{{ $allEq ? 'Igual' : 'Diferente' }}</span>
                        @else
                            —
                        @endif
                    </td>
                    <td colspan="2"></td>
                </tr>
            @endif
        </tbody>
    </table>

    <table class="signatures">
        <tr>
            <td>
                <div class="sig-space"></div>
                <div class="sig-role">{!! $bi('Recursos Humanos (RH)', '人力资源部') !!}</div>
                <div class="sig-sub">{{ $operatorName }}</div>
            </td>
            <td>
                <div class="sig-space"></div>
                <div class="sig-role">{!! $bi('Administração / Direção', '管理层 / 领导') !!}</div>
                <div class="sig-sub">{{ $scopeLabel }}</div>
            </td>
        </tr>
    </table>
</body>
</html>
