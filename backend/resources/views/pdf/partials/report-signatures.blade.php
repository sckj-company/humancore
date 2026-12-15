@php
    $hrSig = $signatureSlots['hr'] ?? null;
    $managerSig = $signatureSlots['manager'] ?? null;
    $employerSig = $signatureSlots['employer'] ?? null;
    $extraSigs = $signatureSlots['extra'] ?? [];
    $hrSubDefault = $hrFallback ?? 'Recursos Humanos';
    $managerSubDefault = $managerFallback ?? 'Gerência';
    $employerSubDefault = $employerFallback ?? ($tenantName ?? 'Entidade Empregadora');
@endphp

<table class="signatures" style="width: 100%; margin-top: 14px; page-break-inside: avoid; border-collapse: collapse;">
    <tr>
        <td style="width: 33.33%; padding: 0 14px; text-align: center; vertical-align: bottom;">
            <div style="height: 36px; display: block; text-align: center; border-bottom: 1px solid #475569; margin-bottom: 3px;">
                @if($hrSig)
                    <img src="{{ $hrSig['signature_data_url'] }}" alt="Assinatura RH" style="max-height: 32px; max-width: 145px; margin: 2px auto 0; display: inline-block;" />
                @endif
            </div>
            <div style="font-size: 7.5px; font-weight: bold; color: #0f172a;">RH</div>
            <div style="font-size: 6.5px; color: #64748b; margin-top: 1.5px;">
                @if($hrSig)
                    {{ $hrSig['signer_name'] }}@if($hrSig['signer_role']) ({{ $hrSig['signer_role'] }})@endif · {{ $hrSig['signed_date'] }}
                @else
                    {{ $hrSubDefault }} · ___/___/_____
                @endif
            </div>
        </td>
        <td style="width: 33.33%; padding: 0 14px; text-align: center; vertical-align: bottom;">
            <div style="height: 36px; display: block; text-align: center; border-bottom: 1px solid #475569; margin-bottom: 3px;">
                @if($managerSig)
                    <img src="{{ $managerSig['signature_data_url'] }}" alt="Assinatura Gerente" style="max-height: 32px; max-width: 145px; margin: 2px auto 0; display: inline-block;" />
                @endif
            </div>
            <div style="font-size: 7.5px; font-weight: bold; color: #0f172a;">Gerente</div>
            <div style="font-size: 6.5px; color: #64748b; margin-top: 1.5px;">
                @if($managerSig)
                    {{ $managerSig['signer_name'] }}@if($managerSig['signer_role']) ({{ $managerSig['signer_role'] }})@endif · {{ $managerSig['signed_date'] }}
                @else
                    {{ $managerSubDefault }} · ___/___/_____
                @endif
            </div>
        </td>
        <td style="width: 33.33%; padding: 0 14px; text-align: center; vertical-align: bottom;">
            <div style="height: 36px; display: block; text-align: center; border-bottom: 1px solid #475569; margin-bottom: 3px;">
                @if($employerSig)
                    <img src="{{ $employerSig['signature_data_url'] }}" alt="Assinatura Responsável da empresa" style="max-height: 32px; max-width: 145px; margin: 2px auto 0; display: inline-block;" />
                @endif
            </div>
            <div style="font-size: 7.5px; font-weight: bold; color: #0f172a;">Responsável da empresa</div>
            <div style="font-size: 6.5px; color: #64748b; margin-top: 1.5px;">
                @if($employerSig)
                    {{ $employerSig['signer_name'] }}@if($employerSig['signer_role']) ({{ $employerSig['signer_role'] }})@endif · {{ $employerSig['signed_date'] }}
                @else
                    {{ $employerSubDefault }} · ___/___/_____
                @endif
            </div>
        </td>
    </tr>
    @if(!empty($extraSigs))
        @foreach(array_chunk($extraSigs, 3) as $sigRow)
            <tr>
                @foreach($sigRow as $extraSig)
                    <td style="width: 33.33%; padding: 8px 14px 0; text-align: center; vertical-align: bottom;">
                        <div style="height: 36px; display: block; text-align: center; border-bottom: 1px solid #475569; margin-bottom: 3px;">
                            <img src="{{ $extraSig['signature_data_url'] }}" alt="Assinatura" style="max-height: 32px; max-width: 145px; margin: 2px auto 0; display: inline-block;" />
                        </div>
                        <div style="font-size: 7.5px; font-weight: bold; color: #0f172a;">{{ $extraSig['signer_role'] ?: 'Responsável' }}</div>
                        <div style="font-size: 6.5px; color: #64748b; margin-top: 1.5px;">{{ $extraSig['signer_name'] }} · {{ $extraSig['signed_date'] }}</div>
                    </td>
                @endforeach
                @for($pad = count($sigRow); $pad < 3; $pad++)
                    <td></td>
                @endfor
            </tr>
        @endforeach
    @endif
</table>
