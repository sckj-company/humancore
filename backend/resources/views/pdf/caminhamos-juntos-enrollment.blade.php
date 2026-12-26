<!DOCTYPE html>
<html lang="pt">
<head>
    <meta charset="UTF-8">
    <title>Termo de Adesão — Prémio Caminhamos Juntos</title>
    <style>
        @page { size: A4 portrait; margin: 14mm 15mm; }
        * { box-sizing: border-box; }
        body { font-family: 'DejaVu Sans', sans-serif; font-size: 9.5px; color: #1e293b; line-height: 1.5; margin: 0; }
        table { width: 100%; border-collapse: collapse; margin-bottom: 12px; }
        .section-title { font-size: 9px; font-weight: bold; text-transform: uppercase; color: #1e3a8a; background: #eff6ff; border-left: 3px solid #2563eb; padding: 4px 8px; margin: 12px 0 6px; }
        .info-table td { border: 1px solid #cbd5e1; padding: 6px 8px; font-size: 9px; vertical-align: top; }
        .info-label { font-weight: bold; color: #475569; background: #f8fafc; width: 28%; }
        .declaration-box { border: 1px solid #cbd5e1; background: #f8fafc; padding: 12px 14px; border-radius: 4px; margin: 12px 0 18px; text-align: justify; }
        .signatures { width: 100%; margin-top: 34px; }
        .signatures td { width: 33.33%; padding: 0 12px; text-align: center; vertical-align: bottom; }
        .sig-line { border-bottom: 1px solid #334155; height: 38px; margin-bottom: 5px; }
        .sig-name { font-weight: bold; font-size: 9px; color: #0f172a; }
        .sig-sub { font-size: 8px; color: #64748b; }
        .footer { margin-top: 26px; border-top: 1px solid #e2e8f0; padding-top: 6px; font-size: 8px; color: #94a3b8; text-align: center; }
    </style>
</head>
<body>
    @include('pdf.partials.company-header', [
        'docTitle' => 'Termo de Adesão — Prémio Caminhamos Juntos',
        'docMeta' => [
            'Exercício: '.$year,
            'Emitido em: '.now()->format('d/m/Y H:i'),
            'Operador: '.$operatorName,
        ],
        'rightWidth' => '45%',
    ])

    <div class="section-title">1. Identificação do Trabalhador</div>
    <table class="info-table">
        <tr>
            <td class="info-label">Nome Completo</td>
            <td><strong>{{ $employee->full_name }}</strong></td>
            <td class="info-label">Código</td>
            <td>{{ $employee->employee_code ?: '—' }}</td>
        </tr>
        <tr>
            <td class="info-label">Departamento</td>
            <td>{{ ($latestContract?->department?->name ?? $employee->department?->name) ?? '—' }}</td>
            <td class="info-label">Cargo</td>
            <td>{{ ($latestContract?->position?->title ?? $employee->position?->title) ?? '—' }}</td>
        </tr>
        <tr>
            <td class="info-label">Data de Entrada</td>
            <td>{{ ($latestContract?->start_date ?? $employee->hired_at) ? \Carbon\Carbon::parse($latestContract?->start_date ?? $employee->hired_at)->format('d/m/Y') : '—' }}</td>
            <td class="info-label">Data de Adesão</td>
            <td>{{ $employee->caminhamos_juntos_enrolled_at ? \Carbon\Carbon::parse($employee->caminhamos_juntos_enrolled_at)->format('d/m/Y') : now()->format('d/m/Y') }}</td>
        </tr>
    </table>

    <div class="section-title">2. Regulamento e Regras Aplicáveis ({{ $regulation->name }})</div>
    <table class="info-table">
        <tr>
            <td class="info-label">Fórmula de Cálculo</td>
            <td colspan="3">Base do Escalão de Antiguidade (desde {{ $regulation->seniority_start_date?->format('Y-m-d') ?? '2023-01-01' }}) × Fator de Cargo × (A1 × A2 × B) × 12</td>
        </tr>
        <tr>
            <td class="info-label">Pesos das Avaliações Mensais</td>
            <td colspan="3">
                Assiduidade: {{ $regulation->monthly_weights['attendance'] ?? 70 }}% ·
                Resultados: {{ $regulation->monthly_weights['results'] ?? 10 }}% ·
                Qualidade: {{ $regulation->monthly_weights['quality'] ?? 10 }}% ·
                Atitude: {{ $regulation->monthly_weights['attitude'] ?? 10 }}%
            </td>
        </tr>
        <tr>
            <td class="info-label">Elegibilidade e Pagamento</td>
            <td colspan="3">Antiguidade mínima de 1 ano completo. O prémio é pago em 24/12/{{ $year + 1 }}, condicionado ao cumprimento das regras disciplinares e de assiduidade vigentes.</td>
        </tr>
    </table>

    <div class="declaration-box">
        Eu, <strong>{{ $employee->full_name }}</strong>, colaborador(a) desta empresa, declaro para os devidos efeitos que tomei conhecimento
        e aceito a minha inclusão no programa anual de fidelização e desempenho <strong>Prémio Caminhamos Juntos</strong> referente ao exercício de
        <strong>{{ $year }}</strong>, bem como os respetivos critérios de avaliação mensal, assiduidade, eventuais descontos/vetos disciplinares
        e condições de pagamento estabelecidos no regulamento interno acima identificado.
    </div>

    <table class="signatures">
        <tr>
            <td>
                <div class="sig-line"></div>
                <div class="sig-name">{{ $employee->full_name }}</div>
                <div class="sig-sub">O Trabalhador · ____/____/______</div>
            </td>
            <td>
                <div class="sig-line"></div>
                <div class="sig-name">Recursos Humanos</div>
                <div class="sig-sub">RH · ____/____/______</div>
            </td>
            <td>
                <div class="sig-line"></div>
                <div class="sig-name">Direção Geral</div>
                <div class="sig-sub">Responsável da Empresa · ____/____/______</div>
            </td>
        </tr>
    </table>

    <div class="footer">
        Documento gerado automaticamente pelo sistema HumanCore — Prémio Caminhamos Juntos.
    </div>
</body>
</html>
