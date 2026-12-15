<!DOCTYPE html>
<html lang="pt">
<head>
    <meta charset="UTF-8">
    <title>Termo de Recebimento de Activos - {{ $employee?->full_name ?? 'Funcionário' }}</title>
    @php
        $isBilingual = $isBilingual ?? (($lang ?? 'bilingual') !== 'pt');
        $bi = static fn (string $pt, string $zh): string => $isBilingual
            ? e($pt).' <span class="zh-inline">/ '.e($zh).'</span>'
            : e($pt);
        $biBlock = static fn (string $pt, string $zh): string => $isBilingual
            ? '<span class="pt">'.e($pt).'</span><span class="zh-sub">'.e($zh).'</span>'
            : '<span class="pt">'.e($pt).'</span>';

        $tenant = $tenant ?? $employee?->tenant;
        $currency = $tenant->currency ?? 'AOA';
        $assets = collect($assets ?? []);
        $firstAsset = $assets->first();
        $deliveryDate = $firstAsset?->assigned_at
            ? \Carbon\Carbon::parse($firstAsset->assigned_at)->format('d/m/Y')
            : now()->format('d/m/Y');
        $totalValue = (float) $assets->sum('estimated_value');
        $documentCode = $documentCode ?? sprintf('TRM-%05d', $firstAsset?->id ?? 0);

        $categoryZh = static fn (string $cat): string => match ($cat) {
            'computer' => '电脑/笔记本',
            'phone' => '手机/平板',
            'vehicle' => '车辆',
            'uniform' => '工装/劳保用品',
            'tool' => '工具/技术设备',
            'furniture' => '办公家具',
            'access_card' => '门禁卡/钥匙',
            default => '其他资产',
        };
        $conditionZh = static fn (string $cond): string => match ($cond) {
            'new' => '全新',
            'good' => '良好',
            'fair' => '正常使用',
            'damaged' => '损坏',
            'lost' => '遗失',
            default => $cond,
        };
        $notesList = $assets
            ->map(function ($a) {
                $note = trim((string) ($a->notes ?? ''));
                return $note !== '' ? ($a->name . ': ' . $note) : null;
            })
            ->filter()
            ->unique()
            ->values();
    @endphp
    <style>
        @page { size: A4 portrait; margin: 11mm 13mm; }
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
        * { box-sizing: border-box; }
        body {
            font-family: 'DejaVu Sans', 'Droid Sans Fallback', sans-serif;
            font-size: 9px;
            line-height: 1.32;
            color: #1e293b;
            margin: 0;
            padding: 0;
        }
        table { width: 100%; border-collapse: collapse; }
        .header-bar {
            border-bottom: 2px solid #1d4ed8;
            padding-bottom: 6px;
            margin-bottom: 8px;
        }
        .company-name { font-size: 12.5px; font-weight: bold; color: #0f172a; }
        .company-meta { font-size: 7.8px; color: #475569; margin-top: 2px; }
        .doc-title { font-size: 11px; font-weight: bold; color: #1d4ed8; text-align: right; }
        .doc-title-zh { font-size: 8.8px; color: #475569; text-align: right; margin-top: 1px; }
        .doc-code { font-size: 7.8px; color: #475569; text-align: right; margin-top: 2px; }
        .zh-inline { color: #64748b; font-size: 7.4px; font-weight: normal; }
        .pt { display: block; }
        .zh-sub { display: block; color: #64748b; font-size: 7px; font-weight: normal; margin-top: 1px; }

        .section-title {
            font-size: 8.2px;
            font-weight: bold;
            text-transform: uppercase;
            color: #1e3a8a;
            background: #eff6ff;
            border-left: 3px solid #2563eb;
            padding: 3.5px 7px;
            margin: 8px 0 4px;
        }
        .info-grid td {
            padding: 4px 6px;
            border: 1px solid #e2e8f0;
            font-size: 8.5px;
            vertical-align: top;
        }
        .info-label {
            display: block;
            font-size: 7px;
            text-transform: uppercase;
            color: #64748b;
            margin-bottom: 1px;
        }
        .info-value {
            font-weight: bold;
            color: #0f172a;
        }

        .summary-boxes {
            margin: 7px 0;
        }
        .summary-boxes td {
            border: 1px solid #cbd5e1;
            background: #f8fafc;
            padding: 4.5px 6px;
            width: 25%;
            vertical-align: top;
        }
        .summary-val {
            font-size: 9.5px;
            font-weight: bold;
            color: #0f172a;
        }

        .items-table {
            table-layout: fixed;
            width: 100%;
        }
        .items-table th {
            background: #f1f5f9;
            color: #334155;
            font-size: 7.3px;
            text-transform: uppercase;
            text-align: left;
            padding: 4px 5px;
            border: 1px solid #cbd5e1;
        }
        .items-table td {
            padding: 4px 5px;
            border: 1px solid #e2e8f0;
            font-size: 8.2px;
            vertical-align: top;
            word-wrap: break-word;
            overflow-wrap: break-word;
        }
        .items-table tr.totals-row td {
            background: #f8fafc;
            font-weight: bold;
            border-top: 1.5px solid #94a3b8;
            padding: 4.5px 6px;
        }
        .item-sub {
            font-size: 7.4px;
            color: #64748b;
            margin-top: 1px;
        }
        .num { text-align: right; }
        .center { text-align: center; }

        .notes-box {
            border: 1px solid #cbd5e1;
            background: #ffffff;
            padding: 5px 7px;
            font-size: 8px;
            color: #334155;
        }

        .declaration {
            margin-top: 8px;
            padding: 6px 8px;
            background: #f8fafc;
            border: 1px solid #cbd5e1;
            font-size: 8px;
            color: #334155;
            line-height: 1.36;
            page-break-inside: avoid;
        }
        .declaration-zh {
            margin-top: 4px;
            padding-top: 4px;
            border-top: 1px dashed #cbd5e1;
            color: #475569;
            font-size: 7.4px;
        }

        .signatures {
            margin-top: 16px;
            page-break-inside: avoid;
        }
        .signatures td {
            width: 25%;
            padding: 0 7px;
            text-align: center;
            vertical-align: bottom;
        }
        .sig-space {
            height: 36px;
            display: block;
            text-align: center;
            border-bottom: 1px solid #334155;
            margin-bottom: 3px;
        }
        .sig-img { max-height: 32px; max-width: 135px; margin: 2px auto 0; display: inline-block; }
        .sig-role {
            font-size: 8px;
            font-weight: bold;
            color: #0f172a;
        }
        .sig-sub {
            font-size: 6.9px;
            color: #64748b;
        }

        .footer-note {
            margin-top: 10px;
            border-top: 1px solid #e2e8f0;
            padding-top: 4px;
            font-size: 7px;
            color: #64748b;
        }
    </style>
</head>
<body>
    <div class="header-bar">
        <table>
            <tr>
                <td style="width: 45%; vertical-align: top;">
                    <div class="company-name">{{ $tenant?->name ?? 'Empresa' }}</div>
                    <div class="company-meta">
                        @if($tenant?->tax_id) NIF: {{ $tenant->tax_id }} · @endif
                        {{ $tenant?->address ?? 'Angola' }}
                    </div>
                </td>
                <td style="width: 55%; vertical-align: top;">
                    <div class="doc-title">TERMO DE RECEBIMENTO DE ACTIVOS</div>
                    @if($isBilingual)
                        <div class="doc-title-zh">资产领用确认书</div>
                    @endif
                    <div class="doc-code">Ref.: {{ $documentCode }} · {!! $bi('Emissão', '签发日期') !!}: {{ now()->format('d/m/Y H:i') }}</div>
                </td>
            </tr>
        </table>
    </div>

    <div class="section-title">{!! $bi('1. Identificação do Trabalhador', '1. 员工信息') !!}</div>
    <table class="info-grid">
        <tr>
            <td style="width: 46%;">
                <span class="info-label">{!! $bi('Nome Completo', '姓名') !!}</span>
                <span class="info-value">{{ $employee?->full_name ?? '—' }}</span>
            </td>
            <td style="width: 22%;">
                <span class="info-label">{!! $bi('Código', '工号') !!}</span>
                <span class="info-value">{{ $employee?->employee_code ?? '—' }}</span>
            </td>
            <td style="width: 32%;">
                <span class="info-label">{!! $bi('BI / Identificação', '身份证/证件号') !!}</span>
                <span class="info-value">{{ $employee?->id_document_number ?? $employee?->national_id ?? $employee?->tax_id ?? '—' }}</span>
            </td>
        </tr>
        <tr>
            <td>
                <span class="info-label">{!! $bi('Departamento', '部门') !!}</span>
                <span class="info-value">{{ $employee?->department?->name ?? '—' }}</span>
            </td>
            <td>
                <span class="info-label">{!! $bi('Cargo / Função', '职位') !!}</span>
                <span class="info-value">{{ $employee?->position?->title ?? '—' }}</span>
            </td>
            <td>
                <span class="info-label">{!! $bi('Data de Entrega', '交付日期') !!}</span>
                <span class="info-value">{{ $deliveryDate }}</span>
            </td>
        </tr>
    </table>

    <table class="summary-boxes">
        <tr>
            <td>
                <span class="info-label">{!! $bi('Total de Artigos', '物品总数') !!}</span>
                <div class="summary-val">{{ $assets->count() }}</div>
            </td>
            <td>
                <span class="info-label">{!! $bi('Valor Total Estimado', '总估值') !!}</span>
                <div class="summary-val">{{ number_format($totalValue, 2, ',', '.') }} {{ $currency }}</div>
            </td>
            <td>
                <span class="info-label">{!! $bi('Data de Entrega', '交付日期') !!}</span>
                <div class="summary-val">{{ $deliveryDate }}</div>
            </td>
            <td>
                <span class="info-label">{!! $bi('Referência', '参考编号') !!}</span>
                <div class="summary-val" style="font-size: 8.5px;">{{ $documentCode }}</div>
            </td>
        </tr>
    </table>

    <div class="section-title">{!! $bi('2. Relação de Artigos / Activos Entregues', '2. 交付物品 / 资产清单') !!}</div>
    <table class="items-table">
        <thead>
            <tr>
                <th style="width: 6%;" class="center">#</th>
                <th style="width: 34%;">{!! $bi('Artigo / Descrição', '物品名称/描述') !!}</th>
                <th style="width: 20%;">{!! $bi('Categoria', '类别') !!}</th>
                <th style="width: 20%;">{!! $bi('Ref. / Nº Série', '编号/序列号') !!}</th>
                <th style="width: 20%;" class="num">{!! $bi('Condição & Valor', '状态与估值') !!}</th>
            </tr>
        </thead>
        <tbody>
            @foreach($assets as $idx => $item)
                @php
                    $catLabel = \App\Models\EmployeeAsset::CATEGORIES[$item->category] ?? $item->category;
                    $condLabel = \App\Models\EmployeeAsset::CONDITIONS[$item->condition] ?? $item->condition;
                @endphp
                <tr>
                    <td class="center">{{ $idx + 1 }}</td>
                    <td>
                        <strong>{{ $item->name }}</strong>
                        @if($item->brand_model)
                            <div class="item-sub">{{ $item->brand_model }}</div>
                        @endif
                    </td>
                    <td>
                        {{ $catLabel }}
                        @if($isBilingual)
                            <div class="item-sub">{{ $categoryZh($item->category) }}</div>
                        @endif
                    </td>
                    <td style="font-size: 7.8px;">
                        <div>{{ $item->asset_code ?: '—' }}</div>
                        @if($item->serial_number)
                            <div class="item-sub">S/N: {{ $item->serial_number }}</div>
                        @endif
                    </td>
                    <td class="num">
                        <div>
                            {{ $condLabel }}
                            @if($isBilingual)
                                <span class="zh-inline">/ {{ $conditionZh($item->condition) }}</span>
                            @endif
                        </div>
                        <div style="font-weight: bold; margin-top: 1px;">
                            {{ number_format((float) $item->estimated_value, 2, ',', '.') }} {{ $currency }}
                        </div>
                    </td>
                </tr>
            @endforeach
            <tr class="totals-row">
                <td colspan="3">
                    {!! $bi('Total de Artigos Entregues', '交付物品总数') !!}: {{ $assets->count() }}
                </td>
                <td colspan="2" class="num">
                    {!! $bi('Total', '合计') !!}: {{ number_format($totalValue, 2, ',', '.') }} {{ $currency }}
                </td>
            </tr>
        </tbody>
    </table>

    @if($notesList->isNotEmpty())
        <div class="section-title">{!! $bi('3. Observações e Acessórios', '3. 备注及配件说明') !!}</div>
        <div class="notes-box">
            @foreach($notesList as $noteLine)
                <div>• {{ $noteLine }}</div>
            @endforeach
        </div>
    @endif

    <div class="declaration">
        <strong>{!! $bi('Declaração de Recebimento e Termo de Responsabilidade:', '领用声明与责任条款：') !!}</strong>
        Eu, <strong>{{ $employee?->full_name ?? '____________________' }}</strong>, declaro ter recebido da entidade empregadora <strong>{{ $tenant?->name ?? 'Empresa' }}</strong> os artigos/activos acima discriminados, nas condições físicas indicadas, comprometendo-me a zelar pela sua guarda, conservação e utilização exclusivamente profissional, bem como a devolvê-los integralmente quando solicitado ou aquando da cessação do contrato de trabalho. Reconheço que, em caso de extravio, dano por uso indevido ou não devolução injustificada, o respectivo valor poderá ser imputado ou descontado nos termos da legislação laboral vigente.
        @if($isBilingual)
            <div class="declaration-zh">
                本人 <strong>{{ $employee?->full_name ?? '____________________' }}</strong> 确认已从雇主 <strong>{{ $tenant?->name ?? '公司' }}</strong> 处领用上述所列全部物品/资产，并确认其交付状态与上表一致。本人承诺妥善保管、合理使用并仅用于工作用途，且在公司要求或劳动合同终止时完整归还。如因保管不善、不当使用导致损坏、遗失或无故未归还，本人同意依据现行劳动法规承担相应赔偿或扣款责任。
            </div>
        @endif
    </div>

    @php
        $hrSig = $signatureSlots['hr'] ?? null;
        $managerSig = $signatureSlots['manager'] ?? null;
        $empSig = $signatureSlots['employer'] ?? null;
        $workerSig = $signatureSlots['employee'] ?? null;
    @endphp
    <table class="signatures">
        <tr>
            <td>
                <div class="sig-space">
                    @if($workerSig)
                        <img class="sig-img" src="{{ $workerSig['signature_data_url'] }}" alt="Assinatura Trabalhador" />
                    @endif
                </div>
                <div class="sig-role">{!! $biBlock('O Trabalhador', '员工签名') !!}</div>
                <div class="sig-sub">
                    @if($workerSig)
                        {{ $workerSig['signer_name'] }} · {{ $workerSig['signed_date'] }}
                    @else
                        {{ $employee?->full_name ?? '' }} · ___/___/_____
                    @endif
                </div>
            </td>
            <td>
                <div class="sig-space">
                    @if($hrSig)
                        <img class="sig-img" src="{{ $hrSig['signature_data_url'] }}" alt="Assinatura RH" />
                    @endif
                </div>
                <div class="sig-role">RH</div>
                <div class="sig-sub">
                    @if($hrSig)
                        {{ $hrSig['signer_name'] }} · {{ $hrSig['signed_date'] }}
                    @else
                        {{ $operatorName }} · ___/___/_____
                    @endif
                </div>
            </td>
            <td>
                <div class="sig-space">
                    @if($managerSig)
                        <img class="sig-img" src="{{ $managerSig['signature_data_url'] }}" alt="Assinatura Gerente" />
                    @endif
                </div>
                <div class="sig-role">Gerente</div>
                <div class="sig-sub">
                    @if($managerSig)
                        {{ $managerSig['signer_name'] }} · {{ $managerSig['signed_date'] }}
                    @else
                        Gerência · ___/___/_____
                    @endif
                </div>
            </td>
            <td>
                <div class="sig-space">
                    @if($empSig)
                        <img class="sig-img" src="{{ $empSig['signature_data_url'] }}" alt="Assinatura Responsável" />
                    @endif
                </div>
                <div class="sig-role">Responsável da empresa</div>
                <div class="sig-sub">
                    @if($empSig)
                        {{ $empSig['signer_name'] }} · {{ $empSig['signed_date'] }}
                    @else
                        Responsável · ___/___/_____
                    @endif
                </div>
            </td>
        </tr>
    </table>

    <div class="footer-note">
        {!! $bi('Emitido por', '签发人') !!}: {{ $operatorName }} · {{ now()->format('d/m/Y H:i') }} · {{ config('app.name', 'SCKJ - RH') }} · {!! $bi('Documento válido após assinatura do trabalhador.', '本文件经员工签字确认后生效。') !!}
    </div>
</body>
</html>
