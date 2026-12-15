<!DOCTYPE html>
<html lang="pt">
<head>
    <meta charset="UTF-8">
    <title>Comprovativo de Bónus</title>
    <style>
        @page { margin: 28px 30px; }
        body { font-family: "DejaVu Sans", sans-serif; color: #0f172a; font-size: 9.5px; line-height: 1.45; }
        .header { border-bottom: 2px solid #0f172a; padding-bottom: 10px; margin-bottom: 14px; }
        .header-table { width: 100%; border-collapse: collapse; }
        .company-name { font-size: 14px; font-weight: bold; }
        .company-meta { font-size: 8px; color: #475569; margin-top: 2px; }
        .doc-title { font-size: 13px; font-weight: bold; text-align: right; text-transform: uppercase; }
        .doc-sub { font-size: 8px; color: #475569; text-align: right; }
        .info-table { width: 100%; border-collapse: collapse; margin-bottom: 14px; }
        .info-table th, .info-table td { border: 1px solid #cbd5e1; padding: 6px 8px; text-align: left; }
        .info-table th { background: #ffffff; color: #0f172a; font-weight: bold; width: 28%; }
        .amount-box { border: 1.5px solid #0f172a; background: #f8fafc; padding: 10px 12px; margin-bottom: 14px; text-align: right; }
        .amount-label { font-size: 8.5px; color: #475569; text-transform: uppercase; }
        .amount-value { font-size: 15px; font-weight: bold; color: #0f172a; margin-top: 2px; }
        .signatures { width: 100%; margin-top: 24px; border-collapse: collapse; page-break-inside: avoid; }
        .signatures td { width: 25%; padding: 0 8px; text-align: center; vertical-align: bottom; }
        .sig-space { height: 36px; display: block; text-align: center; border-bottom: 1px solid #334155; margin-bottom: 4px; }
        .sig-img { max-height: 32px; max-width: 115px; margin: 2px auto 0; display: inline-block; }
        .sig-role { font-size: 7.5px; font-weight: bold; color: #0f172a; }
        .sig-sub { font-size: 6.5px; color: #64748b; margin-top: 1.5px; }
        .footer { margin-top: 18px; border-top: 1px solid #e2e8f0; padding-top: 6px; font-size: 7.5px; color: #64748b; text-align: center; }
    </style>
</head>
<body>
    @php
        $bi = static fn (string $pt, string $zh): string => ($isBilingual ?? false) ? "{$pt} / {$zh}" : $pt;
        $workerSig = $signatureSlots['employee'] ?? null;
        $hrSig = $signatureSlots['hr'] ?? null;
        $managerSig = $signatureSlots['manager'] ?? null;
        $employerSig = $signatureSlots['employer'] ?? null;
    @endphp

    <div class="header">
        <table class="header-table">
            <tr>
                <td>
                    <div class="company-name">{{ $tenant?->name ?? config('app.name', 'HumanCore') }}</div>
                    @if($tenant?->tax_id)
                        <div class="company-meta">NIF: {{ $tenant->tax_id }}</div>
                    @endif
                </td>
                <td>
                    <div class="doc-title">{!! $bi('Comprovativo de Bónus', '奖金发放凭证') !!}</div>
                    <div class="doc-sub">Ref.: #BON-{{ str_pad((string) $bonus->id, 5, '0', STR_PAD_LEFT) }}</div>
                </td>
            </tr>
        </table>
    </div>

    <table class="info-table">
        <tr>
            <th>{!! $bi('Funcionário', '员工姓名') !!}</th>
            <td>{{ $employee?->full_name ?? '—' }} ({{ $employee?->employee_code ?? '' }})</td>
        </tr>
        <tr>
            <th>{!! $bi('Departamento / Cargo', '部门 / 职位') !!}</th>
            <td>{{ $employee?->department?->name ?? '—' }} / {{ $employee?->position?->title ?? '—' }}</td>
        </tr>
        <tr>
            <th>{!! $bi('Descrição do Bónus', '奖金说明') !!}</th>
            <td>{{ $bonus->name }}</td>
        </tr>
        <tr>
            <th>{!! $bi('Tipo / Mês Referência', '类型 / 参考月份') !!}</th>
            <td>{{ \App\Models\EmployeeBonus::TYPES[$bonus->bonus_type] ?? $bonus->bonus_type }} · {{ $bonus->is_recurring ? 'Recorrente' : ($bonus->reference_month ?? '—') }}</td>
        </tr>
        <tr>
            <th>{!! $bi('Estado', '状态') !!}</th>
            <td>{{ \App\Models\EmployeeBonus::STATUSES[$bonus->status] ?? $bonus->status }}</td>
        </tr>
        @if($bonus->notes)
            <tr>
                <th>{!! $bi('Observações', '备注') !!}</th>
                <td>{{ $bonus->notes }}</td>
            </tr>
        @endif
    </table>

    <div class="amount-box">
        <div class="amount-label">{!! $bi('Valor do Bónus', '奖金金额') !!}</div>
        <div class="amount-value">{{ number_format((float) $bonus->amount, 2, ',', '.') }} {{ $tenant?->currency ?? 'AOA' }}</div>
    </div>

    <table class="signatures">
        <tr>
            <td>
                <div class="sig-space">
                    @if($workerSig)
                        <img class="sig-img" src="{{ $workerSig['signature_data_url'] }}" alt="Assinatura Trabalhador" />
                    @endif
                </div>
                <div class="sig-role">{!! $bi('O Trabalhador', '员工签名') !!}</div>
                <div class="sig-sub">{{ $workerSig ? ($workerSig['signer_name'].' · '.$workerSig['signed_date']) : ($employee?->full_name ?? '') }}</div>
            </td>
            <td>
                <div class="sig-space">
                    @if($hrSig)
                        <img class="sig-img" src="{{ $hrSig['signature_data_url'] }}" alt="Assinatura RH" />
                    @endif
                </div>
                <div class="sig-role">RH</div>
                <div class="sig-sub">{{ $hrSig ? ($hrSig['signer_name'].' · '.$hrSig['signed_date']) : ($operatorName ?? 'Recursos Humanos') }}</div>
            </td>
            <td>
                <div class="sig-space">
                    @if($managerSig)
                        <img class="sig-img" src="{{ $managerSig['signature_data_url'] }}" alt="Assinatura Gerente" />
                    @endif
                </div>
                <div class="sig-role">Gerente</div>
                <div class="sig-sub">{{ $managerSig ? ($managerSig['signer_name'].' · '.$managerSig['signed_date']) : 'Gerência' }}</div>
            </td>
            <td>
                <div class="sig-space">
                    @if($employerSig)
                        <img class="sig-img" src="{{ $employerSig['signature_data_url'] }}" alt="Assinatura Responsável" />
                    @endif
                </div>
                <div class="sig-role">Responsável da empresa</div>
                <div class="sig-sub">{{ $employerSig ? ($employerSig['signer_name'].' · '.$employerSig['signed_date']) : ($tenant?->name ?? 'Empresa') }}</div>
            </td>
        </tr>
    </table>

    <div class="footer">
        {!! $bi('Emitido por', '签发人') !!}: {{ $operatorName ?? 'Sistema' }} · {{ now()->format('d/m/Y H:i') }} · {{ config('app.name', 'HumanCore') }}
    </div>
</body>
</html>
