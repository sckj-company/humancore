<!DOCTYPE html>
<html lang="pt">
<head>
    <meta charset="UTF-8">
    <title>Lista de Empresas</title>
    @php
        $isBilingual = $isBilingual ?? (($lang ?? 'bilingual') !== 'pt');
        $bi = static fn (string $pt, string $zh): string => $isBilingual
            ? e($pt).' <span class="zh-inline">/ '.e($zh).'</span>'
            : e($pt);
        $statusBadge = static function (string $status): array {
            return match ($status) {
                'active' => ['Ativa', '启用', 'b-active'],
                'suspended' => ['Suspensa', '已暂停', 'b-suspended'],
                default => ['Inativa', '停用', 'b-inactive'],
            };
        };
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
        body { font-family: 'DejaVu Sans', 'Droid Sans Fallback', sans-serif; font-size: 7.8px; color: #1e293b; margin: 0; line-height: 1.35; }
        table { width: 100%; border-collapse: collapse; }
        .header { border-bottom: 2.5px solid #1d4ed8; padding-bottom: 6px; margin-bottom: 9px; }
        .brand { font-size: 12px; font-weight: bold; color: #0f172a; }
        .meta { font-size: 7.4px; color: #64748b; }
        .title { font-size: 12px; font-weight: bold; color: #1d4ed8; text-align: right; text-transform: uppercase; }
        .zh-inline { color: #64748b; font-size: 6.9px; font-weight: normal; }
        .kpi-row { margin-bottom: 9px; }
        .kpi-row td { width: 25%; border: 1px solid #cbd5e1; background: #f8fafc; padding: 5.5px 7px; text-align: center; }
        .kpi-label { display: block; font-size: 6.7px; color: #64748b; text-transform: uppercase; }
        .kpi-val { font-size: 10.5px; font-weight: bold; color: #0f172a; margin-top: 2px; }
        .kpi-active { color: #166534; }
        .kpi-inactive { color: #92400e; }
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
        .data-table th { background: #ffffff; color: #0f172a; padding: 4.5px 5.5px; border: 1px solid #cbd5e1; border-bottom: 1.5px solid #334155; font-size: 7px; font-weight: bold; text-align: left; }
        .data-table td { padding: 4.5px 5.5px; border: 1px solid #cbd5e1; font-size: 7.4px; vertical-align: middle; }
        .data-table tr:nth-child(odd) td { background: #f8fafc; }
        .center { text-align: center !important; }
        .badge { display: inline-block; padding: 1.5px 5.5px; border-radius: 3px; font-size: 6.7px; font-weight: bold; }
        .b-active { background: #dcfce7; color: #166534; border: 1px solid #86efac; }
        .b-inactive { background: #f1f5f9; color: #475569; border: 1px solid #cbd5e1; }
        .b-suspended { background: #fef3c7; color: #92400e; border: 1px solid #fcd34d; }
        .muted { color: #64748b; font-size: 6.6px; }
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
            <td style="width: 54%;">
                <div class="brand">SCKJ - RH — {!! $bi('Gestão de Empresas', '企业管理') !!}</div>
                <div class="meta">{!! $bi('Filtro de Estado', '状态筛选') !!}: <strong>{{ $statusLabelPt }}@if($isBilingual) / {{ $statusLabelZh }}@endif</strong></div>
                <div class="meta">{!! $bi('Período', '时间范围') !!}: {{ $periodLabelPt }}@if($isBilingual) / {{ $periodLabelZh }}@endif</div>
                <div class="meta">{!! $bi('Âmbito', '范围') !!}: {{ $scopeLabelPt }}@if($isBilingual) / {{ $scopeLabelZh }}@endif</div>
            </td>
            <td style="width: 46%; text-align: right;">
                <div class="title">{!! $bi('LISTA DE EMPRESAS', '企业列表') !!}</div>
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
                <span class="kpi-label">{!! $bi('Ativas', '启用企业') !!}</span>
                <div class="kpi-val kpi-active">{{ $counts['active'] }}</div>
            </td>
            <td>
                <span class="kpi-label">{!! $bi('Inativas / Suspensas', '停用 / 暂停') !!}</span>
                <div class="kpi-val kpi-inactive">{{ $counts['inactive_or_suspended'] }}</div>
            </td>
            <td>
                <span class="kpi-label">{!! $bi('Total de Funcionários', '员工总数') !!}</span>
                <div class="kpi-val">{{ $counts['total_employees'] }}</div>
            </td>
        </tr>
    </table>

    <div class="section-title">{!! $bi('LISTA DE EMPRESAS — INÍCIO DE TRABALHO E TEMPO DE ACTIVIDADE', '企业列表 — 开始合作日期与服务时长') !!}</div>
    <table class="data-table">
        <tbody>
            <tr>
                <th class="center" style="width: 4%;">{!! $bi('Nº', '序号') !!}</th>
                <th style="width: 24%;">{!! $bi('Empresa / NIF', '公司 / 税号') !!}</th>
                <th style="width: 11%;">{!! $bi('Localização', '地区') !!}</th>
                <th class="center" style="width: 9%;">{!! $bi('Estado', '状态') !!}</th>
                <th class="center" style="width: 6%;">{!! $bi('Func.', '人数') !!}</th>
                <th class="center" style="width: 6%;">{!! $bi('Dept.', '部门') !!}</th>
                <th class="center" style="width: 6%;">{!! $bi('Utiliz.', '用户') !!}</th>
                <th class="center" style="width: 13%;">{!! $bi('Início de Trabalho', '开始合作日期') !!}</th>
                <th style="width: 21%;">{!! $bi('Tempo de Actividade', '服务时长') !!}</th>
            </tr>
            @forelse($rows as $idx => $row)
                @php([$stPt, $stZh, $stClass] = $statusBadge($row['status']))
                <tr>
                    <td class="center">{{ $idx + 1 }}</td>
                    <td>
                        <strong>{{ $row['name'] }}</strong>
                        <div class="muted">
                            {{ $row['slug'] }}
                            @if($row['legal_entity_type']) · {{ strtoupper($row['legal_entity_type']) }}@endif
                            @if($row['tax_id']) · NIF: {{ $row['tax_id'] }}@endif
                        </div>
                    </td>
                    <td>{{ $row['location'] ?: '—' }}</td>
                    <td class="center">
                        <span class="badge {{ $stClass }}">
                            {{ $stPt }}@if($isBilingual) / {{ $stZh }}@endif
                        </span>
                    </td>
                    <td class="center">{{ $row['employees_count'] }}</td>
                    <td class="center">{{ $row['departments_count'] }}</td>
                    <td class="center">{{ $row['users_count'] }}</td>
                    <td class="center">{{ $row['work_start_date'] ?: '—' }}</td>
                    <td>
                        {{ $row['activity_duration_pt'] }}
                        @if($isBilingual && $row['activity_duration_zh'] && $row['activity_duration_zh'] !== '—')
                            <span class="zh-inline">/ {{ $row['activity_duration_zh'] }}</span>
                        @endif
                    </td>
                </tr>
            @empty
                <tr>
                    <td colspan="9" class="center muted" style="padding: 14px;">
                        {!! $bi('Nenhuma empresa encontrada para os critérios selecionados.', '未找到符合筛选条件的企业。') !!}
                    </td>
                </tr>
            @endforelse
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
                <div class="sig-role">{!! $bi('Administração / Direção', '管理层 / 行政') !!}</div>
                <div class="sig-sub">SCKJ - RH</div>
            </td>
        </tr>
    </table>
</body>
</html>
