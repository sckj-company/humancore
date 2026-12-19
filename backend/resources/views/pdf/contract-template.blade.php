<!DOCTYPE html>
<html lang="pt">
<head>
    <meta charset="UTF-8">
    <title>{{ $contractType === 'fixed_term' ? 'Contrato de Trabalho por Tempo Determinado' : 'Contrato de Trabalho por Tempo Indeterminado' }}</title>
    <style>
        @font-face {
            font-family: 'Droid Sans Fallback';
            font-style: normal;
            font-weight: normal;
            src: url('{{ resource_path('fonts/DroidSansFallbackFull.ttf') }}') format('truetype');
        }
        @font-face {
            font-family: 'Droid Sans Fallback';
            font-style: normal;
            font-weight: bold;
            src: url('{{ resource_path('fonts/DroidSansFallbackFull.ttf') }}') format('truetype');
        }
        * { box-sizing: border-box; margin: 0; padding: 0; }
        body {
            font-family: 'DejaVu Sans', 'Droid Sans Fallback', sans-serif;
            font-size: 10px;
            color: #1e293b;
            line-height: 1.5;
            padding: 26px 32px;
        }
        .header {
            border-bottom: 2px solid #0f172a;
            padding-bottom: 10px;
            margin-bottom: 16px;
        }
        .company-name {
            font-size: 15px;
            font-weight: bold;
            color: #0f172a;
            text-transform: uppercase;
        }
        .company-meta {
            font-size: 8.5px;
            color: #475569;
            margin-top: 3px;
        }
        .doc-title {
            font-size: 13px;
            font-weight: bold;
            text-transform: uppercase;
            text-align: center;
            color: #0f172a;
            margin: 14px 0 4px 0;
        }
        .doc-subtitle {
            font-size: 9px;
            text-align: center;
            color: #475569;
            margin-bottom: 14px;
        }
        .party-box {
            border: 1px solid #cbd5e1;
            background: #f8fafc;
            padding: 9px 11px;
            margin-bottom: 10px;
            border-radius: 3px;
        }
        .party-title {
            font-size: 9.5px;
            font-weight: bold;
            text-transform: uppercase;
            color: #0f172a;
            margin-bottom: 4px;
        }
        .clause {
            margin-bottom: 10px;
            text-align: justify;
        }
        .clause-title {
            font-weight: bold;
            color: #0f172a;
            margin-bottom: 2px;
            text-transform: uppercase;
            font-size: 9.5px;
        }
        .blank {
            display: inline-block;
            border-bottom: 1px solid #475569;
            min-width: 140px;
            padding: 0 3px;
        }
        .blank-sm {
            display: inline-block;
            border-bottom: 1px solid #475569;
            min-width: 80px;
            padding: 0 3px;
        }
        .blank-lg {
            display: inline-block;
            border-bottom: 1px solid #475569;
            min-width: 240px;
            padding: 0 3px;
        }
        .signatures {
            width: 100%;
            border-collapse: collapse;
            margin-top: 24px;
            page-break-inside: avoid;
        }
        .signatures td {
            width: 50%;
            vertical-align: top;
            padding: 8px 14px;
            text-align: center;
        }
        .sig-line {
            border-top: 1px solid #334155;
            margin-top: 42px;
            padding-top: 5px;
            font-size: 9px;
        }
        .footer-note {
            margin-top: 14px;
            font-size: 8px;
            color: #64748b;
            text-align: center;
        }
    </style>
</head>
<body>
@php
    $isFixedTerm = $contractType === 'fixed_term';
    $companyName = $tenant?->name ?: '________________________________________';
    $legalType = $tenant?->legal_entity_type ? strtoupper((string) $tenant->legal_entity_type) : '';
    $companyTaxId = $tenant?->tax_id ?: '____________________';
    $companyInss = $tenant?->inss_number ?: '____________________';
    $companySector = $tenant?->economic_sector ?: '____________________';
    $companyAddressParts = array_filter([
        $tenant?->address,
        $tenant?->city,
        $tenant?->province,
        $tenant?->country ?: 'Angola',
    ]);
    $companyAddress = !empty($companyAddressParts) ? implode(', ', $companyAddressParts) : '________________________________________';
    $companyCity = $tenant?->city ?: ($tenant?->province ?: 'Luanda');
    $companyPhone = $tenant?->phone ?: '________________';
    $companyEmail = $tenant?->email ?: '________________';
    $currency = $tenant?->currency ?: 'AOA';

    $empName = $employee?->full_name;
    $empNationality = $employee?->nationality;
    $empDocType = $employee?->id_document_type ? strtoupper((string) $employee->id_document_type) : 'BI / Passaporte';
    $empDocNumber = $employee?->id_document_number;
    $empTaxId = $employee?->tax_id;
    $empInss = $employee?->social_security_id;
    $empAddress = $employee?->address;
    $empPhone = $employee?->phone;
    $empEmail = $employee?->email;

    $positionTitle = $contract?->position?->title ?: $employee?->position?->title;
    $departmentName = $contract?->department?->name ?: $employee?->department?->name;
    $startDate = $contract?->start_date?->format('d/m/Y');
    $endDate = $contract?->end_date?->format('d/m/Y');
    $signedDate = $contract?->signed_at?->format('d/m/Y');
    $workHours = $contract?->work_hours_per_week !== null ? number_format((float) $contract->work_hours_per_week, 0) : '40';
    $baseSalary = $contract?->base_salary !== null ? number_format((float) $contract->base_salary, 2, ',', '.') . ' ' . $currency : null;
    $annualBonusTarget = ($contract?->annual_bonus_target !== null && (float) $contract->annual_bonus_target > 0)
        ? number_format((float) $contract->annual_bonus_target, 2, ',', '.') . ' ' . $currency
        : null;
    $freqLabels = [
        'monthly' => 'mensal',
        'biweekly' => 'quinzenal',
        'weekly' => 'semanal',
        'hourly' => 'horário',
    ];
    $salaryFreqLabel = $freqLabels[$contract?->salary_frequency ?? 'monthly'] ?? 'mensal';
    $contractTypeLabels = [
        'permanent' => 'Contrato de Trabalho por Tempo Indeterminado',
        'fixed_term' => 'Contrato de Trabalho por Tempo Determinado',
        'temporary' => 'Contrato de Trabalho Temporário',
        'probation' => 'Contrato de Trabalho em Período Experimental',
        'internship' => 'Contrato de Estágio Profissional',
        'outsourced' => 'Contrato de Trabalho Terceirizado',
    ];
    $docHeading = $contract
        ? ($contractTypeLabels[$contract->contract_type] ?? ($isFixedTerm ? 'Contrato de Trabalho por Tempo Determinado' : 'Contrato de Trabalho por Tempo Indeterminado'))
        : ($isFixedTerm ? 'Contrato de Trabalho por Tempo Determinado' : 'Contrato de Trabalho por Tempo Indeterminado');
    $currentVersion = (int) ($contract?->current_version ?? 1);
    $latestVer = $latestVersion ?? $contract?->latestVersion ?? null;
@endphp

<div class="header">
    <div class="company-name">{{ $companyName }} @if($legalType) ({{ $legalType }}) @endif</div>
    <div class="company-meta">
        NIF: {{ $companyTaxId }} &nbsp;|&nbsp;
        INSS: {{ $companyInss }} &nbsp;|&nbsp;
        Sector: {{ $companySector }}
        <br>
        Sede: {{ $companyAddress }} &nbsp;|&nbsp;
        Tel.: {{ $companyPhone }} &nbsp;|&nbsp;
        Email: {{ $companyEmail }}
    </div>
</div>

<div class="doc-title">
    {{ $docHeading }}
</div>
<div class="doc-subtitle">
    Celebrado ao abrigo da Lei Geral do Trabalho da República de Angola (Lei n.º 12/23, de 27 de Dezembro)
    @if($contract)
        <br>Versão do Contrato: <strong>v{{ $currentVersion }}</strong>
        @if($currentVersion > 1 && $latestVer)
            &nbsp;|&nbsp; Última atualização: {{ $latestVer->created_at?->format('d/m/Y H:i') }}
            @if(!empty($latestVer->reason))
                <br>Motivo da última atualização: <em>{{ $latestVer->reason }}</em>
            @endif
        @endif
    @endif
</div>

<div class="party-box">
    <div class="party-title">1.º Outorgante (Entidade Empregadora)</div>
    <p>
        <strong>{{ $companyName }}</strong>{{ $legalType ? ', sociedade comercial (' . $legalType . ')' : '' }},
        pessoa coletiva titular do NIF n.º <strong>{{ $companyTaxId }}</strong>, registada na Segurança Social sob o n.º
        <strong>{{ $companyInss }}</strong>, com sede social em <strong>{{ $companyAddress }}</strong>,
        telefone <strong>{{ $companyPhone }}</strong> e endereço eletrónico <strong>{{ $companyEmail }}</strong>,
        neste ato devidamente representada por <span class="blank-lg"></span>, na qualidade de
        <span class="blank"></span>, doravante designada abreviadamente por <strong>EMPREGADOR</strong>.
    </p>
</div>

<div class="party-box">
    <div class="party-title">2.º Outorgante (Trabalhador)</div>
    <p>
        <strong>@if($empName){{ $empName }}@else<span class="blank-lg"></span>@endif</strong>,
        de nacionalidade <strong>@if($empNationality){{ $empNationality }}@else<span class="blank-sm"></span>@endif</strong>,
        portador(a) do documento de identificação ({{ $empDocType }}) n.º
        <strong>@if($empDocNumber){{ $empDocNumber }}@else<span class="blank"></span>@endif</strong>,
        NIF n.º <strong>@if($empTaxId){{ $empTaxId }}@else<span class="blank-sm"></span>@endif</strong>,
        INSS n.º <strong>@if($empInss){{ $empInss }}@else<span class="blank-sm"></span>@endif</strong>,
        residente em <strong>@if($empAddress){{ $empAddress }}@else<span class="blank-lg"></span>@endif</strong>,
        telefone <strong>@if($empPhone){{ $empPhone }}@else<span class="blank-sm"></span>@endif</strong>,
        email <strong>@if($empEmail){{ $empEmail }}@else<span class="blank"></span>@endif</strong>,
        doravante designado(a) abreviadamente por <strong>TRABALHADOR</strong>.
    </p>
</div>

<p style="margin-bottom: 10px; text-align: justify;">
    Entre os Outorgantes acima identificados é livremente e de boa-fé celebrado o presente
    <strong>{{ $isFixedTerm ? 'Contrato de Trabalho por Tempo Determinado' : 'Contrato de Trabalho por Tempo Indeterminado' }}</strong>,
    que se rege pelas cláusulas seguintes e, no que for omisso, pela Lei Geral do Trabalho vigente na República de Angola:
</p>

<div class="clause">
    <div class="clause-title">Cláusula 1.ª — Objeto e Categoria Profissional</div>
    <p>
        1. Pelo presente contrato, o <strong>EMPREGADOR</strong> admite ao seu serviço o <strong>TRABALHADOR</strong> para exercer
        as funções inerentes à categoria/cargo de
        <strong>@if($positionTitle){{ $positionTitle }}@else<span class="blank-lg"></span>@endif</strong>,
        integrado no departamento de
        <strong>@if($departmentName){{ $departmentName }}@else<span class="blank"></span>@endif</strong>.<br>
        2. O TRABALHADOR obriga-se a desempenhar com zelo, diligência e competência todas as tarefas compreendidas na sua função,
        bem como as que lhe sejam afins ou funcionalmente ligadas segundo as necessidades de serviço do EMPREGADOR.
    </p>
</div>

@if($isFixedTerm)
<div class="clause">
    <div class="clause-title">Cláusula 2.ª — Vigência, Duração e Fundamento do Termo</div>
    <p>
        1. O presente contrato é celebrado por <strong>tempo determinado</strong>, tendo início em
        <strong>@if($startDate){{ $startDate }}@else<span class="blank-sm"></span>@endif</strong> e termo previsto em
        <strong>@if($endDate){{ $endDate }}@else<span class="blank-sm"></span>@endif</strong>.<br>
        2. A contratação a termo fundamenta-se em necessidade temporária / projeto específico da empresa:
        <span class="blank-lg"></span><span class="blank"></span>.<br>
        3. O contrato pode ser renovado nos termos e limites máximos previstos na Lei Geral do Trabalho, mediante acordo escrito ou
        comunicação prévia, caducando no termo do prazo caso qualquer das partes comunique a não renovação nos prazos legais.
    </p>
</div>
@else
<div class="clause">
    <div class="clause-title">Cláusula 2.ª — Vigência e Duração</div>
    <p>
        1. O presente contrato é celebrado por <strong>tempo indeterminado</strong>, produzindo os seus efeitos a partir de
        <strong>@if($startDate){{ $startDate }}@else<span class="blank-sm"></span>@endif</strong>, sem limite temporal pré-fixado.<br>
        2. A antiguidade do TRABALHADOR conta-se desde a data de início efetivo de funções indicada no número anterior.
    </p>
</div>
@endif

<div class="clause">
    <div class="clause-title">Cláusula 3.ª — Período Experimental</div>
    <p>
        @if($isFixedTerm)
            Nos termos da Lei Geral do Trabalho, estabelece-se um período experimental de
            <strong><span class="blank-sm"></span> dias</strong> (até 30 dias para contratos a termo, salvo acordo ou regime legal aplicável),
            durante o qual qualquer das partes pode fazer cessar o contrato sem aviso prévio nem direito a indemnização.
        @else
            Nos termos da Lei Geral do Trabalho, os primeiros <strong>60 (sessenta) dias</strong> de execução do contrato constituem período experimental
            (podendo ser reduzido ou alargado até ao limite legal consoante a qualificação da função), durante o qual qualquer das partes pode
            denunciar o contrato sem necessidade de aviso prévio ou invocação de justa causa, nem lugar a indemnização.
        @endif
    </p>
</div>

<div class="clause">
    <div class="clause-title">Cláusula 4.ª — Local de Trabalho</div>
    <p>
        O TRABALHADOR prestará a sua atividade profissional nas instalações do EMPREGADOR sitas em
        <strong>{{ $companyAddress }}</strong>, podendo ser deslocado temporariamente para outros locais onde o EMPREGADOR desenvolva
        a sua atividade, nos termos previstos na lei e com cobertura das respetivas despesas de deslocação quando aplicável.
    </p>
</div>

<div class="clause">
    <div class="clause-title">Cláusula 5.ª — Período Normal de Trabalho e Horário</div>
    <p>
        1. O período normal de trabalho é de <strong>{{ $workHours }} horas semanais</strong>, distribuídas de acordo com o horário de funcionamento
        definido pelo EMPREGADOR, respeitando os limites diários e os intervalos de descanso previstos na Lei Geral do Trabalho.<br>
        2. O TRABALHADOR compromete-se a cumprir pontualmente o controlo de assiduidade e pontualidade adotado pela empresa.
    </p>
</div>

<div class="clause">
    <div class="clause-title">Cláusula 6.ª — Remuneração, Subsídios e Retenções Legais</div>
    <p>
        1. Como contrapartida do trabalho prestado, o EMPREGADOR pagará ao TRABALHADOR o salário-base ({{ $salaryFreqLabel }}) ilíquido de
        <strong>@if($baseSalary){{ $baseSalary }}@else<span class="blank"></span> {{ $currency }}@endif</strong>,
        pago até ao último dia útil do período a que respeita, por transferência bancária ou outro meio legalmente admitido.<br>
        @if($annualBonusTarget)
        2. O TRABALHADOR tem ainda como referência de bónus anual o valor de <strong>{{ $annualBonusTarget }}</strong>, sujeito às metas e políticas internas aplicáveis.<br>
        3. Ao salário-base acrescem os subsídios obrigatórios por lei (designadamente subsídio de férias e subsídio de Natal) e demais
        complementos que venham a ser atribuídos segundo a política interna da empresa.<br>
        4. Sobre a remuneração incidirão as retenções legais obrigatórias na fonte, nomeadamente a contribuição para a Segurança Social (INSS)
        e o Imposto sobre os Rendimentos do Trabalho (IRT).
        @else
        2. Ao salário-base acrescem os subsídios obrigatórios por lei (designadamente subsídio de férias e subsídio de Natal) e demais
        complementos que venham a ser atribuídos segundo a política interna da empresa.<br>
        3. Sobre a remuneração incidirão as retenções legais obrigatórias na fonte, nomeadamente a contribuição para a Segurança Social (INSS)
        e o Imposto sobre os Rendimentos do Trabalho (IRT).
        @endif
    </p>
</div>

<div class="clause">
    <div class="clause-title">Cláusula 7.ª — Férias Anuais e Descanso Semanal</div>
    <p>
        O TRABALHADOR tem direito ao descanso semanal obrigatório e a um período anual de férias remuneradas de
        <strong>22 (vinte e dois) dias úteis</strong>, vencido nos termos da Lei Geral do Trabalho e gozado conforme o mapa de férias aprovado pelo EMPREGADOR.
    </p>
</div>

<div class="clause">
    <div class="clause-title">Cláusula 8.ª — Deveres das Partes e Confidencialidade</div>
    <p>
        1. O EMPREGADOR obriga-se a respeitar a dignidade do TRABALHADOR, proporcionar boas condições de trabalho e pagar pontualmente a retribuição.<br>
        2. O TRABALHADOR obriga-se a guardar sigilo profissional absoluto sobre informações técnicas, comerciais, financeiras e dados pessoais a que tenha
        acesso no exercício das suas funções, mantendo-se esta obrigação mesmo após a cessação do contrato.
    </p>
</div>

<div class="clause">
    <div class="clause-title">Cláusula 9.ª — Segurança, Higiene e Saúde no Trabalho</div>
    <p>
        O TRABALHADOR obriga-se a cumprir rigorosamente as normas de segurança, higiene e saúde no trabalho em vigor na empresa e a utilizar
        corretamente os equipamentos de proteção e bens que lhe sejam confiados, respondendo pela sua guarda e conservação.
    </p>
</div>

<div class="clause">
    <div class="clause-title">Cláusula 10.ª — Cessação do Contrato</div>
    <p>
        @if($isFixedTerm)
            O presente contrato cessa por caducidade no termo do prazo estipulado (mediante comunicação nos prazos legais), por mútuo acordo das partes,
            por rescisão com justa causa ou por qualquer outra causa prevista na Lei Geral do Trabalho.
        @else
            O presente contrato pode cessar por mútuo acordo das partes, por despedimento individual com justa causa ou por causas objetivas,
            por rescisão ou demissão por iniciativa do trabalhador com respeito pelo aviso prévio legal, ou por outra forma prevista na Lei Geral do Trabalho.
        @endif
    </p>
</div>

<div class="clause">
    <div class="clause-title">Cláusula 11.ª — Legislação Aplicável e Foro</div>
    <p>
        Para todas as questões emergentes da interpretação, execução ou cessação do presente contrato aplica-se a Lei Geral do Trabalho da República
        de Angola, sendo competente o Tribunal da Comarca de <strong>{{ $companyCity }}</strong>, com renúncia expressa a qualquer outro.
    </p>
</div>

@if(!empty($contract?->notes))
<div class="party-box" style="margin-top: 10px;">
    <div class="party-title">Observações e Condições Específicas</div>
    <p>{{ $contract->notes }}</p>
</div>
@endif

<p style="margin-top: 14px;">
    Feito em duplicado, ficando um exemplar assinado na posse de cada um dos Outorgantes.
</p>
<p style="margin-top: 8px;">
    @if($signedDate)
        <strong>{{ $companyCity }}</strong>, aos <strong>{{ $signedDate }}</strong>.
    @else
        <strong>{{ $companyCity }}</strong>, aos _____ de ____________________ de __________.
    @endif
</p>

<table class="signatures">
    <tr>
        <td>
            <div class="sig-line">
                <strong>O EMPREGADOR (1.º Outorgante)</strong><br>
                {{ $companyName }}<br>
                NIF: {{ $companyTaxId }}
            </div>
        </td>
        <td>
            <div class="sig-line">
                <strong>O TRABALHADOR (2.º Outorgante)</strong><br>
                @if($empName) {{ $empName }} @else ________________________________________ @endif<br>
                Doc. Ident.: @if($empDocNumber) {{ $empDocNumber }} @else ____________________ @endif
            </div>
        </td>
    </tr>
</table>

<div class="footer-note">
    Documento gerado automaticamente por HumaCore HRMS · {{ $companyName }} · {{ now()->format('d/m/Y H:i') }}
</div>
</body>
</html>
