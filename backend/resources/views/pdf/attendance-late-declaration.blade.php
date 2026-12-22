<!DOCTYPE html>
<html lang="pt">
<head>
    <meta charset="UTF-8">
    @php
        $isAbsence = ($record->status === 'absent');
        $lateMin = (int) ($record->late_minutes ?? 0);
        $hours = intdiv($lateMin, 60);
        $mins = $lateMin % 60;
        $lateFormatted = $hours > 0 ? "{$hours}h {$mins}min" : "{$mins} min";
        $dateFormatted = $record->date?->format('d/m/Y') ?? '—';
        $clockInFormatted = $record->clock_in?->format('H:i') ?? '—';
        $shiftStart = $shift?->start_time ? substr((string) $shift->start_time, 0, 5) : '—';
        $positionName = $employee?->activeContract?->position?->name ?? '—';
        $departmentName = $employee?->department?->name ?? '—';
        $docTitle = $isAbsence ? 'Declaração de Confirmação de Ausência' : 'Declaração de Confirmação de Atraso';
    @endphp
    <title>{{ $docTitle }}</title>
    <style>
        @page { size: A4 portrait; margin: 15mm 16mm; }
        * { box-sizing: border-box; }
        body { font-family: 'DejaVu Sans', sans-serif; font-size: 10px; color: #1e293b; line-height: 1.5; margin: 0; }
        .header { border-bottom: 2px solid #1d4ed8; padding-bottom: 8px; margin-bottom: 14px; }
        .company { font-size: 13px; font-weight: bold; color: #0f172a; }
        .company-meta { font-size: 8.5px; color: #64748b; }
        .doc-title { font-size: 13px; font-weight: bold; color: #1d4ed8; text-align: center; text-transform: uppercase; margin: 14px 0 12px; letter-spacing: 0.4px; }
        .info-table { width: 100%; border-collapse: collapse; margin-bottom: 14px; }
        .info-table td { border: 1px solid #cbd5e1; padding: 6px 9px; font-size: 9.5px; }
        .info-label { font-weight: bold; color: #475569; background: #f8fafc; width: 30%; }
        .declaration-box { border: 1px solid #cbd5e1; background: #f8fafc; padding: 11px 14px; border-radius: 4px; margin-bottom: 14px; text-align: justify; }
        .notes-box { border: 1px dashed #cbd5e1; padding: 8px 12px; min-height: 44px; margin-bottom: 16px; font-size: 9px; color: #475569; }
        .signatures { width: 100%; margin-top: 24px; }
        .signatures td { width: 50%; padding: 0 20px; text-align: center; vertical-align: bottom; }
        .sig-line { border-bottom: 1px solid #334155; height: 34px; margin-bottom: 5px; }
        .sig-name { font-weight: bold; font-size: 9.5px; color: #0f172a; }
        .sig-sub { font-size: 8px; color: #64748b; }
        .ressalva-box {
            margin-top: 20px;
            border: 1px solid #f59e0b;
            background: #fffbeb;
            padding: 10px 13px;
            border-radius: 4px;
            page-break-inside: avoid;
        }
        .ressalva-title { font-size: 9.5px; font-weight: bold; color: #92400e; text-transform: uppercase; margin-bottom: 4px; }
        .ressalva-text { font-size: 8.8px; color: #78350f; text-align: justify; margin-bottom: 10px; }
        .witness-table { width: 100%; margin-top: 8px; }
        .witness-table td { width: 50%; padding: 0 14px; vertical-align: bottom; }
        .witness-field { border-bottom: 1px solid #78350f; height: 22px; margin-bottom: 3px; }
        .witness-label { font-size: 8px; color: #78350f; }
        .footer { margin-top: 22px; border-top: 1px solid #e2e8f0; padding-top: 6px; font-size: 8px; color: #94a3b8; text-align: center; }
    </style>
</head>
<body>
    @include('pdf.partials.company-header', [
        'docTitle' => $docTitle,
        'docMeta' => ['Emitido em: '.now()->format('d/m/Y H:i'), 'Operador: '.$operatorName],
        'rightWidth' => '40%',
    ])

    <table class="info-table">
        <tr>
            <td class="info-label">Funcionário</td>
            <td><strong>{{ $employee?->full_name ?? '—' }}</strong> ({{ $employee?->employee_code ?? '—' }})</td>
        </tr>
        <tr>
            <td class="info-label">Departamento / Cargo</td>
            <td>{{ $departmentName }} / {{ $positionName }}</td>
        </tr>
        <tr>
            <td class="info-label">Data da Ocorrência</td>
            <td><strong>{{ $dateFormatted }}</strong></td>
        </tr>
        <tr>
            <td class="info-label">Turno / Horário Previsto</td>
            <td>{{ $shift?->name ?? '—' }} (Entrada prevista: {{ $shiftStart }})</td>
        </tr>
        @if($isAbsence)
            <tr>
                <td class="info-label">Tipo de Ocorrência</td>
                <td><strong style="color: #b91c1c;">Ausência / Falta Registada</strong></td>
            </tr>
        @else
            <tr>
                <td class="info-label">Hora de Entrada Registada</td>
                <td><strong>{{ $clockInFormatted }}</strong></td>
            </tr>
            <tr>
                <td class="info-label">Tempo de Atraso</td>
                <td><strong style="color: #b91c1c;">{{ $lateFormatted }} ({{ $lateMin }} minutos)</strong></td>
            </tr>
        @endif
        <tr>
            <td class="info-label">Situação de Desconto</td>
            <td>
                @if($record->deduct_from_salary)
                    <strong style="color: #b91c1c;">COM DESCONTO (Sujeito a desconto salarial, avaliação mensal e bónus anual)</strong>
                @else
                    <strong style="color: #047857;">SEM DESCONTO (Esta ocorrência NÃO será descontada)</strong>
                @endif
            </td>
        </tr>
    </table>

    @if($record->deduct_from_salary)
        <div style="border: 1.5px solid #dc2626; background: #fef2f2; padding: 9px 12px; border-radius: 4px; margin-bottom: 14px; page-break-inside: avoid;">
            <div style="font-size: 9.2px; font-weight: bold; color: #991b1b; text-transform: uppercase; margin-bottom: 4px;">
                Ressalva de {{ $isAbsence ? 'Ausência' : 'Atraso' }} — Ocorrência com Desconto
            </div>
            <div style="font-size: 8.8px; color: #7f1d1d; line-height: 1.45; margin-bottom: 4px;">
                Fica expressamente registado que esta ocorrência de <strong>{{ $isAbsence ? 'ausência' : 'atraso' }}</strong>
                está marcada <strong>COM DESCONTO</strong>, com reflexo direto nos seguintes pontos:
            </div>
            <ul style="margin: 2px 0 0 16px; padding: 0; font-size: 8.6px; color: #7f1d1d; line-height: 1.5;">
                <li><strong>Comprovativo de Presença (Ressalva):</strong> O registo de presença do dia {{ $dateFormatted }} fica assinalado com ressalva de {{ $isAbsence ? 'ausência' : 'atraso de '.$lateFormatted }}.</li>
                <li><strong>Folha de Salário:</strong> Sujeito ao desconto salarial correspondente ao {{ $isAbsence ? 'dia de ausência' : 'tempo de atraso ('.$lateMin.' min)' }}.</li>
                <li><strong>Avaliação Mensal:</strong> Esta ocorrência reflete-se como penalização na pontuação mensal de assiduidade e desempenho do trabalhador.</li>
                <li><strong>Bónus Anual:</strong> O impacto na avaliação mensal será espelhado no cálculo do bónus anual (ex.: Caminhamos Juntos).</li>
            </ul>
        </div>
    @else
        <div style="border: 1.5px solid #059669; background: #ecfdf5; padding: 9px 12px; border-radius: 4px; margin-bottom: 14px; page-break-inside: avoid;">
            <div style="font-size: 9.2px; font-weight: bold; color: #065f46; text-transform: uppercase; margin-bottom: 4px;">
                Enquadramento — Ocorrência SEM Desconto
            </div>
            <div style="font-size: 8.8px; color: #064e3b; line-height: 1.45;">
                Fica expressamente claro que esta ocorrência de <strong>{{ $isAbsence ? 'ausência' : 'atraso' }}</strong>
                no dia {{ $dateFormatted }} <strong>NÃO SERÁ DESCONTADA</strong> da remuneração do trabalhador,
                nem gerará desconto na avaliação mensal ou no bónus anual a título de desconto por esta ocorrência.
            </div>
        </div>
    @endif

    <div class="declaration-box">
        @if($isAbsence)
            Eu, <strong>{{ $employee?->full_name ?? '_________________________' }}</strong>, colaborador(a) desta empresa,
            declaro para os devidos efeitos que tomei conhecimento do registo da minha ausência ao serviço no dia
            <strong>{{ $dateFormatted }}</strong>, referente ao turno <strong>{{ $shift?->name ?? '—' }}</strong> (início às {{ $shiftStart }}).
        @else
            Eu, <strong>{{ $employee?->full_name ?? '_________________________' }}</strong>, colaborador(a) desta empresa,
            declaro para os devidos efeitos que tomei conhecimento e confirmo que me apresentei ao serviço com atraso no dia
            <strong>{{ $dateFormatted }}</strong>, tendo registado a minha entrada às <strong>{{ $clockInFormatted }}</strong>
            (atraso de <strong>{{ $lateFormatted }}</strong> em relação ao início do meu turno às {{ $shiftStart }}).
        @endif
    </div>

    <div class="notes-box">
        <strong>Justificação / Observações do Funcionário:</strong><br>
        @if(!empty($record->notes))
            {{ $record->notes }}
        @else
            <br>
        @endif
    </div>

    @php
        $workerSig = $signatureSlots['employee'] ?? null;
        $hrSig = $signatureSlots['hr'] ?? null;
        $managerSig = $signatureSlots['manager'] ?? null;
        $employerSig = $signatureSlots['employer'] ?? null;
    @endphp
    <table class="signatures">
        <tr>
            <td style="width: 25%; padding: 0 8px;">
                <div class="sig-line" style="height: 36px; text-align: center;">
                    @if($workerSig)
                        <img src="{{ $workerSig['signature_data_url'] }}" alt="Assinatura Trabalhador" style="max-height: 32px; max-width: 115px; display: inline-block;" />
                    @endif
                </div>
                <div class="sig-name">{{ $workerSig ? $workerSig['signer_name'] : ($employee?->full_name ?? 'Funcionário') }}</div>
                <div class="sig-sub">O Trabalhador · {{ $workerSig ? $workerSig['signed_date'] : '____/____/______' }}</div>
            </td>
            <td style="width: 25%; padding: 0 8px;">
                <div class="sig-line" style="height: 36px; text-align: center;">
                    @if($hrSig)
                        <img src="{{ $hrSig['signature_data_url'] }}" alt="Assinatura RH" style="max-height: 32px; max-width: 115px; display: inline-block;" />
                    @endif
                </div>
                <div class="sig-name">{{ $hrSig ? $hrSig['signer_name'] : 'RH' }}</div>
                <div class="sig-sub">RH · {{ $hrSig ? $hrSig['signed_date'] : '____/____/______' }}</div>
            </td>
            <td style="width: 25%; padding: 0 8px;">
                <div class="sig-line" style="height: 36px; text-align: center;">
                    @if($managerSig)
                        <img src="{{ $managerSig['signature_data_url'] }}" alt="Assinatura Gerente" style="max-height: 32px; max-width: 115px; display: inline-block;" />
                    @endif
                </div>
                <div class="sig-name">{{ $managerSig ? $managerSig['signer_name'] : 'Gerente' }}</div>
                <div class="sig-sub">Gerente · {{ $managerSig ? $managerSig['signed_date'] : '____/____/______' }}</div>
            </td>
            <td style="width: 25%; padding: 0 8px;">
                <div class="sig-line" style="height: 36px; text-align: center;">
                    @if($employerSig)
                        <img src="{{ $employerSig['signature_data_url'] }}" alt="Assinatura Responsável" style="max-height: 32px; max-width: 115px; display: inline-block;" />
                    @endif
                </div>
                <div class="sig-name">{{ $employerSig ? $employerSig['signer_name'] : 'Responsável da empresa' }}</div>
                <div class="sig-sub">Responsável da empresa · {{ $employerSig ? $employerSig['signed_date'] : '____/____/______' }}</div>
            </td>
        </tr>
    </table>

    <div class="ressalva-box">
        <div class="ressalva-title">Observação de Ressalva — Recusa de Assinatura</div>
        <div class="ressalva-text">
            Caso o funcionário se recuse a assinar o presente comprovativo, as testemunhas abaixo identificadas e assinadas
            declaram e comprovam que o funcionário esteve efetivamente {{ $isAbsence ? 'ausente' : 'em atraso' }} na data indicada
            ({{ $dateFormatted }}), validando a respetiva marcação de {{ $isAbsence ? 'ausência' : 'atraso' }}.
        </div>
        <table class="witness-table">
            <tr>
                <td>
                    <div class="witness-field"></div>
                    <div class="witness-label">Nome da Testemunha 1</div>
                    <div class="witness-field"></div>
                    <div class="witness-label">Assinatura Livre (Testemunha 1) · BI/Doc: _________________</div>
                </td>
                <td>
                    <div class="witness-field"></div>
                    <div class="witness-label">Nome da Testemunha 2</div>
                    <div class="witness-field"></div>
                    <div class="witness-label">Assinatura Livre (Testemunha 2) · BI/Doc: _________________</div>
                </td>
            </tr>
        </table>
    </div>

    <div class="footer">
        Documento gerado automaticamente pelo sistema HumanCore — Controlo de Assiduidade.
    </div>
</body>
</html>
