<!DOCTYPE html>
<html lang="pt">
<head>
    <meta charset="UTF-8">
    <title>Comprovativo de Ausência / Férias</title>
    @php
        $isBilingual = $isBilingual ?? (($lang ?? 'bilingual') !== 'pt');
        $bi = static fn (string $pt, string $zh): string => $isBilingual
            ? e($pt).' <span class="zh-inline">/ '.e($zh).'</span>'
            : e($pt);
        $biBlock = static fn (string $pt, string $zh): string => $isBilingual
            ? '<span class="pt">'.e($pt).'</span><span class="zh-sub">'.e($zh).'</span>'
            : '<span class="pt">'.e($pt).'</span>';
        $tenant = $tenant ?? ($leave->tenant ?? $employee?->tenant);
        $employee = $employee ?? $leave->employee;
        $leaveType = $leaveType ?? $leave->leaveType;
        $occurrence = (string) ($leave->occurrence_type ?? 'absence');
        $isVacation = $occurrence === 'vacation' || ($leaveType?->code === 'vacation');
        [$titlePt, $titleZh] = match ($occurrence) {
            'vacation' => ['COMPROVATIVO DE FÉRIAS', '休假审批凭证'],
            'day_off' => ['COMPROVATIVO DE FOLGA', '调休 / 休假凭证'],
            'medical' => ['COMPROVATIVO DE AUSÊNCIA MÉDICA', '病假 / 就医缺勤凭证'],
            'maternity', 'paternity' => ['COMPROVATIVO DE LICENÇA PARENTAL', '产假 / 陪产假凭证'],
            default => $isVacation
                ? ['COMPROVATIVO DE FÉRIAS', '休假审批凭证']
                : ['COMPROVATIVO DE AUSÊNCIA / FALTA', '缺勤 / 请假凭证'],
        };
        [$occPt, $occZh] = match ($occurrence) {
            'vacation' => ['Férias', '年假 / 休假'],
            'day_off' => ['Folga', '调休'],
            'medical' => ['Consulta / Tratamento Médico', '就医 / 病假'],
            'family' => ['Assistência Familiar', '家庭事务'],
            'maternity' => ['Licença de Maternidade', '产假'],
            'paternity' => ['Licença de Paternidade', '陪产假'],
            'bereavement' => ['Luto', '丧假'],
            'unpaid' => ['Licença sem Vencimento', '无薪假'],
            'personal' => ['Assunto Pessoal', '私事假'],
            'training' => ['Formação', '培训'],
            'public_duty' => ['Dever Público', '公务'],
            'other' => ['Outro', '其他'],
            default => ['Ausência / Falta', '缺勤 / 请假'],
        };
        [$noticePt, $noticeZh] = match ($leave->notice_type) {
            'unanticipated' => ['Não antecipado', '未提前通知'],
            'anticipated' => ['Antecipado', '提前通知'],
            default => ['Não especificado', '未指定'],
        };
        [$statusPt, $statusZh] = match ($leave->status) {
            'approved' => ['Aprovado', '已批准'],
            'rejected' => ['Rejeitado', '已拒绝'],
            'cancelled' => ['Cancelado', '已取消'],
            default => ['Pendente / Em Registo', '待审批 / 登记中'],
        };
        $startFmt = $leave->start_date ? \Carbon\Carbon::parse($leave->start_date)->format('d/m/Y') : '—';
        $endFmt = $leave->end_date ? \Carbon\Carbon::parse($leave->end_date)->format('d/m/Y') : '—';
        $totalDaysFloat = (float) ($leave->total_days ?? 1);
        $totalDaysFormatted = rtrim(rtrim(number_format($totalDaysFloat, 2, ',', '.'), '0'), ',');
        $isHourly = (bool) ($leave->is_hourly ?? false);
        $totalHoursFormatted = $leave->total_hours !== null
            ? rtrim(rtrim(number_format((float) $leave->total_hours, 2, ',', '.'), '0'), ',')
            : null;
        $hourlyWindow = ($leave->start_time && $leave->end_time) ? "{$leave->start_time} – {$leave->end_time}" : null;
        $documentCode = $leave->id ? sprintf('AUS-%05d', $leave->id) : 'AUS-PREV';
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
            font-size: 9.2px;
            line-height: 1.32;
            color: #1e293b;
            margin: 0;
            padding: 0;
        }
        .sheet { page-break-inside: avoid; }
        table { width: 100%; border-collapse: collapse; }
        .header-bar {
            border-bottom: 2px solid #0f766e;
            padding-bottom: 7px;
            margin-bottom: 9px;
        }
        .company-name { font-size: 13px; font-weight: bold; color: #0f172a; }
        .company-meta { font-size: 8px; color: #475569; margin-top: 2px; }
        .doc-title { font-size: 11.5px; font-weight: bold; color: #0f766e; text-align: right; }
        .doc-title-zh { font-size: 9.5px; color: #475569; text-align: right; margin-top: 1px; }
        .doc-code { font-size: 8px; color: #475569; text-align: right; margin-top: 2px; }
        .zh-inline { color: #64748b; font-size: 8px; font-weight: normal; }
        .pt { display: block; }
        .zh-sub { display: block; color: #64748b; font-size: 7.2px; font-weight: normal; margin-top: 1px; }

        .section-title {
            font-size: 8.5px;
            font-weight: bold;
            text-transform: uppercase;
            color: #115e59;
            background: #f0fdfa;
            border-left: 3px solid #0d9488;
            padding: 3.5px 7px;
            margin: 8px 0 5px;
        }
        .info-grid td {
            padding: 4px 6px;
            border: 1px solid #e2e8f0;
            font-size: 9px;
            vertical-align: top;
        }
        .info-label {
            display: block;
            font-size: 7.4px;
            text-transform: uppercase;
            color: #64748b;
            margin-bottom: 1px;
        }
        .info-value {
            font-weight: bold;
            color: #0f172a;
        }
        .summary-boxes { margin: 8px 0; }
        .summary-boxes td {
            border: 1px solid #cbd5e1;
            background: #f8fafc;
            padding: 5px 7px;
            width: 25%;
        }
        .summary-val {
            font-size: 10px;
            font-weight: bold;
            color: #0f172a;
        }
        .reason-box {
            border: 1px solid #cbd5e1;
            background: #ffffff;
            padding: 7px 9px;
            min-height: 48px;
            font-size: 9px;
            color: #0f172a;
        }
        .declaration {
            margin-top: 9px;
            padding: 7px 9px;
            background: #f8fafc;
            border: 1px solid #cbd5e1;
            font-size: 8.5px;
            color: #334155;
            line-height: 1.38;
        }
        .declaration-zh {
            margin-top: 4px;
            padding-top: 4px;
            border-top: 1px dashed #cbd5e1;
            color: #475569;
            font-size: 8px;
        }
        .signatures {
            margin-top: 22px;
            page-break-inside: avoid;
        }
        .signatures td {
            width: 33.33%;
            padding: 0 8px;
            text-align: center;
            vertical-align: bottom;
        }
        .sig-space {
            height: 36px;
            display: block;
            text-align: center;
            border-bottom: 1px solid #334155;
            margin-bottom: 4px;
        }
        .sig-img { max-height: 32px; max-width: 145px; margin: 2px auto 0; display: inline-block; }
        .sig-role {
            font-size: 8.5px;
            font-weight: bold;
            color: #0f172a;
        }
        .sig-sub {
            font-size: 7.3px;
            color: #64748b;
        }
        .footer-note {
            margin-top: 12px;
            border-top: 1px solid #e2e8f0;
            padding-top: 4px;
            font-size: 7.3px;
            color: #64748b;
        }
    </style>
</head>
<body>
    <div class="sheet">
        @include('pdf.partials.company-header', [
            'docTitle' => $titlePt,
            'docTitleZh' => $isBilingual ? $titleZh : null,
            'docMeta' => ['Ref.: '.$documentCode, ($isBilingual ? 'Emissão / 签发日期: ' : 'Emissão: ').now()->format('d/m/Y H:i')],
            'rightWidth' => '45%',
        ])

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
                    <span class="info-value">{{ $employee?->id_document_number ?? $employee?->tax_id ?? '—' }}</span>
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
                    <span class="info-label">{!! $bi('Estado do Registo', '记录状态') !!}</span>
                    <span class="info-value">{!! $bi($statusPt, $statusZh) !!}</span>
                </td>
            </tr>
        </table>

        <div class="section-title">{!! $bi('2. Detalhes da Ocorrência / Período', '2. 请假 / 缺勤详情') !!}</div>
        <table class="info-grid">
            <tr>
                <td style="width: 36%;">
                    <span class="info-label">{!! $bi('Tipo de Ausência / Licença', '假期 / 缺勤类型') !!}</span>
                    <span class="info-value">{{ $leaveType?->name ?? '—' }}</span>
                </td>
                <td style="width: 34%;">
                    <span class="info-label">{!! $bi('Natureza', '性质') !!}</span>
                    <span class="info-value">{!! $bi($occPt, $occZh) !!}</span>
                </td>
                <td style="width: 30%;">
                    <span class="info-label">{!! $bi('Aviso Prévio', '通知方式') !!}</span>
                    <span class="info-value">{!! $bi($noticePt, $noticeZh) !!}</span>
                </td>
            </tr>
        </table>

        <table class="summary-boxes">
            <tr>
                <td>
                    <span class="info-label">{!! $bi('Data de Início', '开始日期') !!}</span>
                    <div class="summary-val">{{ $startFmt }}</div>
                </td>
                <td>
                    <span class="info-label">{!! $bi('Data de Fim', '结束日期') !!}</span>
                    <div class="summary-val">{{ $endFmt }}</div>
                </td>
                <td>
                    <span class="info-label">{!! $bi('Duração Total', '总天数') !!}</span>
                    @if($isHourly)
                        <div class="summary-val">
                            {{ $totalHoursFormatted ? $totalHoursFormatted.'h' : '' }} ({{ $totalDaysFormatted }} {!! $bi('dia', '天') !!})
                        </div>
                        @if($hourlyWindow)
                            <div style="font-size: 7.5px; color: #475569; margin-top: 2px;">{{ $hourlyWindow }}</div>
                        @endif
                    @else
                        <div class="summary-val">{{ $totalDaysFormatted }} {!! $bi('dia(s)', '天') !!}</div>
                    @endif
                </td>
                <td>
                    <span class="info-label">{!! $bi('Enquadramento', '处理方式') !!}</span>
                    <div class="summary-val" style="font-size: 8.5px;">
                        @if($leave->is_justified)
                            {!! $bi('Justificada', '已说明理由') !!}
                        @else
                            {!! $bi('Não justificada', '无理由') !!}
                        @endif
                        ·
                        @if($leave->deduct_from_salary)
                            {!! $bi('Com desconto', '扣薪') !!}
                        @else
                            {!! $bi('Sem desconto', '不扣薪') !!}
                        @endif
                    </div>
                </td>
            </tr>
        </table>

        <div class="section-title">{!! $bi('3. Enquadramento Salarial e Impacto em Avaliações', '3. 薪资处理及绩效考核影响') !!}</div>
        @if($leave->deduct_from_salary)
            <div style="border: 1.5px solid #dc2626; background: #fef2f2; padding: 8px 10px; border-radius: 3px; margin-bottom: 8px;">
                <div style="font-size: 9px; font-weight: bold; color: #991b1b; text-transform: uppercase; margin-bottom: 3px;">
                    {!! $bi('OCORRÊNCIA COM DESCONTO — IMPACTO SALARIAL E EM AVALIAÇÕES', '扣薪记录 — 薪资及绩效影响') !!}
                </div>
                <div style="font-size: 8.4px; color: #7f1d1d; line-height: 1.4;">
                    {!! $bi(
                        'Esta ocorrência está marcada para DESCONTO. Os efeitos aplicam-se nos seguintes componentes:',
                        '本记录已标记为扣薪，将在以下项目中体现相应影响：'
                    ) !!}
                </div>
                <ul style="margin: 4px 0 2px 16px; padding: 0; font-size: 8.3px; color: #7f1d1d; line-height: 1.45;">
                    <li><strong>{!! $bi('Folha de Salário:', '工资单：') !!}</strong> {!! $bi('O valor proporcional ao período de ausência/ocorrência será descontado no processamento salarial.', '相应缺勤/记录期间的金额将在工资核算中扣除。') !!}</li>
                    <li><strong>{!! $bi('Avaliação Mensal:', '月度考核：') !!}</strong> {!! $bi('Esta ocorrência será espelhada e penalizada na pontuação mensal de assiduidade/desempenho do colaborador.', '该记录将计入月度考勤/绩效评分并产生相应扣分。') !!}</li>
                    <li><strong>{!! $bi('Bónus Anual:', '年度奖金：') !!}</strong> {!! $bi('O impacto negativo na avaliação mensal refletir-se-á diretamente no cálculo e elegibilidade do bónus anual (ex.: Caminhamos Juntos).', '月度评分影响将直接反映在年度奖金（如 Caminhamos Juntos）的计算与资格评定中。') !!}</li>
                </ul>
            </div>
        @else
            <div style="border: 1.5px solid #059669; background: #ecfdf5; padding: 8px 10px; border-radius: 3px; margin-bottom: 8px;">
                <div style="font-size: 9px; font-weight: bold; color: #065f46; text-transform: uppercase; margin-bottom: 3px;">
                    {!! $bi('OCORRÊNCIA SEM DESCONTO — NÃO SERÁ DESCONTADA', '不扣薪记录 — 不进行工资扣除') !!}
                </div>
                <div style="font-size: 8.4px; color: #064e3b; line-height: 1.4;">
                    {!! $bi(
                        'Esta ocorrência NÃO SERÁ DESCONTADA da remuneração do trabalhador. Não haverá redução na folha de salário, nem penalização de desconto na avaliação mensal ou no bónus anual a título de desconto por esta ocorrência.',
                        '本记录不从员工薪酬中扣除，不会在工资单中产生扣款，也不因本记录在月度考核或年度奖金中计入扣薪处罚。'
                    ) !!}
                </div>
            </div>
        @endif

        <div class="section-title">{!! $bi('4. Motivo / Observações', '4. 事由及备注') !!}</div>
        <div class="reason-box">
            @if(filled($leave->reason))
                {!! nl2br(e($leave->reason)) !!}
            @else
                <span style="color: #64748b;">{!! $bi('Sem observações adicionais registadas.', '暂无其他备注说明。') !!}</span>
            @endif
        </div>

        <div class="declaration">
            <strong>{!! $bi('Declaração de Conhecimento e Aceitação:', '知悉与确认声明：') !!}</strong>
            @if($isVacation)
                Eu, <strong>{{ $employee?->full_name ?? '____________________' }}</strong>, declaro ter solicitado e tomado conhecimento do período de férias acima discriminado, comprometendo-me a retomar as minhas funções na data prevista após o término do gozo de férias.
            @else
                Eu, <strong>{{ $employee?->full_name ?? '____________________' }}</strong>, declaro ter tomado conhecimento do registo de ausência / falta acima descrito e das respetivas condições laborais e salariais aplicáveis nos termos da legislação vigente.
            @endif
            @if($isBilingual)
                <div class="declaration-zh">
                    @if($isVacation)
                        本人 <strong>{{ $employee?->full_name ?? '____________________' }}</strong> 确认已申请并知悉上述休假期间安排，并承诺在假期结束后按期返回工作岗位。
                    @else
                        本人 <strong>{{ $employee?->full_name ?? '____________________' }}</strong> 确认已知悉上述缺勤 / 请假记录及其依据现行劳动法规与公司制度适用的相关薪资处理方式。
                    @endif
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
                <td style="width: 25%;">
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
                <td style="width: 25%;">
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
                <td style="width: 25%;">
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
                <td style="width: 25%;">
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
                            {{ $leave->approvedBy?->name ?? 'Responsável' }} · ___/___/_____
                        @endif
                    </div>
                </td>
            </tr>
        </table>

        <div class="footer-note">
            {!! $bi('Emitido por', '签发人') !!}: {{ $operatorName }} · {{ now()->format('d/m/Y H:i') }} · {{ config('app.name', 'SCKJ - RH') }} · {!! $bi('Documento válido após assinatura e carregamento no sistema.', '本文件经签字并上传系统后生效。') !!}
        </div>
    </div>
</body>
</html>
