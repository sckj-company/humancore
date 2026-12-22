@php
    $identity = $identity ?? $companyIdentity ?? [];
    $logoSrc = $identity['logo_src'] ?? null;
    $companyName = $identity['name'] ?? config('app.name', 'HumanCore');
    $branchName = $identity['branch_name'] ?? null;
    $branchCode = $identity['branch_code'] ?? null;
    $isHeadquarter = (bool) ($identity['is_headquarter'] ?? false);
    $fiscalLine = $identity['fiscal_line'] ?? null;
    $addressLine = $identity['address_line'] ?? null;
    $contactsLine = $identity['contacts_line'] ?? null;
    $compact = (bool) ($compact ?? false);
    $accentColor = $accentColor ?? '#0f766e';
@endphp

<div style="border-bottom: {{ $compact ? '1.5px' : '2px' }} solid {{ $accentColor }}; padding-bottom: {{ $compact ? '5px' : '8px' }}; margin-bottom: {{ $compact ? '6px' : '10px' }};">
    <table style="width: 100%; border-collapse: collapse;">
        <tr>
            @if($logoSrc)
                <td style="width: {{ $compact ? '46px' : '58px' }}; vertical-align: middle; padding-right: {{ $compact ? '7px' : '10px' }}; border: none;">
                    <img src="{{ $logoSrc }}" alt="{{ $companyName }}" style="max-width: {{ $compact ? '42px' : '54px' }}; max-height: {{ $compact ? '34px' : '44px' }}; object-fit: contain; display: block;">
                </td>
            @endif
            <td style="vertical-align: middle; text-align: left; border: none; padding: 0;">
                <div style="font-size: {{ $compact ? '9.5px' : '12px' }}; font-weight: bold; color: #0f172a; line-height: 1.2;">
                    {{ $companyName }}
                    @if($branchName)
                        <span style="font-size: {{ $compact ? '7px' : '8px' }}; font-weight: normal; color: {{ $accentColor }}; background: #f0fdfa; border: 1px solid #99f6e4; padding: 1px 4px; border-radius: 2px; margin-left: 4px;">
                            {{ $isHeadquarter ? 'Sede: ' : 'Filial: ' }}{{ $branchName }}{{ $branchCode ? ' ('.$branchCode.')' : '' }}
                        </span>
                    @endif
                </div>
                @if($fiscalLine)
                    <div style="font-size: {{ $compact ? '6.6px' : '7.6px' }}; color: #334155; margin-top: 1.5px;">{{ $fiscalLine }}</div>
                @endif
                @if($addressLine)
                    <div style="font-size: {{ $compact ? '6.5px' : '7.5px' }}; color: #475569; margin-top: 1px;">{{ $addressLine }}</div>
                @endif
                @if($contactsLine)
                    <div style="font-size: {{ $compact ? '6.5px' : '7.5px' }}; color: #475569; margin-top: 1px;">{{ $contactsLine }}</div>
                @endif
            </td>
            @if(! empty($docTitle) || ! empty($docSubtitle) || ! empty($docMeta))
                <td style="width: {{ $rightWidth ?? '38%' }}; vertical-align: middle; text-align: right; border: none; padding: 0 0 0 8px;">
                    @if(! empty($docTitle))
                        <div style="font-size: {{ $compact ? '9px' : '11.5px' }}; font-weight: bold; color: {{ $accentColor }}; line-height: 1.2;">{{ $docTitle }}</div>
                    @endif
                    @if(! empty($docTitleZh))
                        <div style="font-size: {{ $compact ? '7.5px' : '8.5px' }}; font-weight: bold; color: #334155; margin-top: 1px;">{{ $docTitleZh }}</div>
                    @endif
                    @if(! empty($docSubtitle))
                        <div style="font-size: {{ $compact ? '6.6px' : '7.8px' }}; color: #475569; margin-top: 1.5px;">{{ $docSubtitle }}</div>
                    @endif
                    @if(! empty($docMeta) && is_array($docMeta))
                        @foreach($docMeta as $metaLine)
                            @if($metaLine)
                                <div style="font-size: {{ $compact ? '6.3px' : '7.3px' }}; color: #64748b; margin-top: 1px;">{{ $metaLine }}</div>
                            @endif
                        @endforeach
                    @endif
                </td>
            @endif
        </tr>
    </table>
</div>
