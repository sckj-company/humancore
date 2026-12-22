<!DOCTYPE html>
<html lang="pt">
<head>
    <meta charset="UTF-8">
    <title>Relatório de Avaliação de Desempenho</title>
    @php
        $targetType = $evaluation->target_type ?? 'employee';
        $targetName = match ($targetType) {
            'department' => $evaluation->department?->name ?? '—',
            'position' => $evaluation->position?->title ?? '—',
            default => $evaluation->employee?->full_name ?? '—',
        };
        $targetLabel = match ($targetType) {
            'department' => 'Departamento',
            'position' => 'Cargo',
            default => 'Funcionário',
        };
        $statusLabel = match ($evaluation->status) {
            'draft' => 'Rascunho',
            'submitted' => 'Submetida',
            'approved' => 'Aprovada',
            'rejected' => 'Rejeitada',
            default => ucfirst((string) $evaluation->status),
        };
        $pct = number_format((float) ($evaluation->percentage ?? $evaluation->score ?? 0), 2, ',', '.');
        $supScores = is_array($evaluation->supervisor_scores) ? $evaluation->supervisor_scores : [];
        $mgrScores = is_array($evaluation->manager_scores) ? $evaluation->manager_scores : [];
        $breakdown = is_array($evaluation->attendance_breakdown) ? $evaluation->attendance_breakdown : [];
    @endphp
    <style>
        @page { size: A4 portrait; margin: 14mm 15mm; }
        * { box-sizing: border-box; }
        body { font-family: 'DejaVu Sans', sans-serif; font-size: 9.5px; color: #1e293b; line-height: 1.45; margin: 0; }
        table { width: 100%; border-collapse: collapse; margin-bottom: 12px; }
        .section-title { font-size: 9px; font-weight: bold; text-transform: uppercase; color: #1e3a8a; background: #eff6ff; border-left: 3px solid #2563eb; padding: 4px 8px; margin: 12px 0 6px; }
        .info-table td { border: 1px solid #cbd5e1; padding: 5px 8px; font-size: 9px; vertical-align: top; }
        .info-label { font-weight: bold; color: #475569; background: #f8fafc; width: 26%; }
        .kpi-row td { border: 1px solid #cbd5e1; background: #f8fafc; padding: 7px 8px; text-align: center; }
        .kpi-label { display: block; font-size: 7.5px; text-transform: uppercase; color: #64748b; }
        .kpi-val { font-size: 12px; font-weight: bold; color: #0f172a; }
        .data-table th, .data-table td { border: 1px solid #cbd5e1; padding: 4px 7px; font-size: 8.5px; }
        .data-table th { background: #f1f5f9; text-align: left; font-weight: bold; color: #334155; }
        .veto-box { border: 1.5px solid #dc2626; background: #fef2f2; color: #991b1b; padding: 8px 10px; border-radius: 3px; margin-bottom: 12px; }
        .text-box { border: 1px solid #cbd5e1; background: #ffffff; padding: 7px 9px; min-height: 36px; margin-bottom: 10px; font-size: 9px; }
        .footer { margin-top: 18px; border-top: 1px solid #e2e8f0; padding-top: 6px; font-size: 7.5px; color: #64748b; text-align: center; }
    </style>
</head>
<body>
    @include('pdf.partials.company-header', [
        'docTitle' => 'Ficha de Avaliação de Desempenho',
        'docMeta' => [
            'Período: '.($evaluation->reference_month ?? $evaluation->period),
            'Emitido em: '.now()->format('d/m/Y H:i'),
            'Operador: '.$operatorName,
        ],
        'rightWidth' => '42%',
    ])

    <div class="section-title">1. Identificação</div>
    <table class="info-table">
        <tr>
            <td class="info-label">{{ $targetLabel }}</td>
            <td><strong>{{ $targetName }}</strong>
                @if($targetType === 'employee' && $evaluation->employee?->employee_code)
                    ({{ $evaluation->employee->employee_code }})
                @endif
            </td>
            <td class="info-label">Estado</td>
            <td><strong>{{ $statusLabel }}</strong></td>
        </tr>
        <tr>
            <td class="info-label">Ciclo / Período</td>
            <td>{{ $evaluation->cycle === 'monthly' ? 'Mensal' : ucfirst((string) $evaluation->cycle) }} · {{ $evaluation->reference_month ?? $evaluation->period }}</td>
            <td class="info-label">Avaliador</td>
            <td>{{ $evaluation->evaluator?->name ?? '—' }}</td>
        </tr>
        <tr>
            <td class="info-label">Aprovado por</td>
            <td>{{ $evaluation->approver?->name ?? '—' }}</td>
            <td class="info-label">Data de Aprovação</td>
            <td>{{ $evaluation->approved_at ? \Carbon\Carbon::parse($evaluation->approved_at)->format('d/m/Y H:i') : '—' }}</td>
        </tr>
    </table>

    @if($evaluation->has_disciplinary_veto)
        <div class="veto-box">
            <strong>VETO DISCIPLINAR ATIVO:</strong> {{ $evaluation->veto_reason ?: 'Aplicado conforme regulamento interno.' }}
        </div>
    @endif

    <div class="section-title">2. Resultado Consolidado</div>
    <table class="kpi-row">
        <tr>
            <td>
                <span class="kpi-label">Pontuação Final</span>
                <span class="kpi-val" style="color: #1d4ed8;">{{ $pct }}%</span>
            </td>
            <td>
                <span class="kpi-label">Nível / Grade</span>
                <span class="kpi-val">{{ $evaluation->grade ? 'Nível '.$evaluation->grade : '—' }}</span>
            </td>
            <td>
                <span class="kpi-label">Assiduidade</span>
                <span class="kpi-val">{{ $evaluation->attendance_score !== null ? number_format((float) $evaluation->attendance_score, 1, ',', '.').'%' : '—' }}</span>
            </td>
            <td>
                <span class="kpi-label">Supervisor</span>
                <span class="kpi-val">{{ $evaluation->supervisor_monthly_score !== null ? number_format((float) $evaluation->supervisor_monthly_score, 1, ',', '.').'%' : '—' }}</span>
            </td>
            <td>
                <span class="kpi-label">Gerente</span>
                <span class="kpi-val">{{ $evaluation->manager_monthly_score !== null ? number_format((float) $evaluation->manager_monthly_score, 1, ',', '.').'%' : '—' }}</span>
            </td>
        </tr>
    </table>

    @if(! empty($supScores) || ! empty($mgrScores))
        <div class="section-title">3. Detalhe das Notas (Supervisor / Gerente)</div>
        <table class="data-table">
            <thead>
                <tr>
                    <th>Dimensão</th>
                    <th>Supervisor</th>
                    <th>Gerente</th>
                </tr>
            </thead>
            <tbody>
                <tr>
                    <td>Resultados</td>
                    <td>{{ $supScores['results'] ?? '—' }}</td>
                    <td>{{ $mgrScores['results'] ?? '—' }}</td>
                </tr>
                <tr>
                    <td>Qualidade</td>
                    <td>{{ $supScores['quality'] ?? '—' }}</td>
                    <td>{{ $mgrScores['quality'] ?? '—' }}</td>
                </tr>
                <tr>
                    <td>Atitude</td>
                    <td>{{ $supScores['attitude'] ?? '—' }}</td>
                    <td>{{ $mgrScores['attitude'] ?? '—' }}</td>
                </tr>
            </tbody>
        </table>
    @endif

    @if(! empty($breakdown))
        <div class="section-title">4. Ocorrências e Penalizações de Assiduidade</div>
        <table class="data-table">
            <thead>
                <tr>
                    <th style="width: 18%;">Data</th>
                    <th>Descrição</th>
                    <th style="width: 16%; text-align: right;">Impacto</th>
                </tr>
            </thead>
            <tbody>
                @foreach($breakdown as $item)
                    <tr>
                        <td>{{ $item['date'] ?? '—' }}</td>
                        <td>{{ $item['label'] ?? '—' }}</td>
                        <td style="text-align: right;">{{ isset($item['penalty']) ? $item['penalty'].'%' : '0%' }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    @endif

    <div class="section-title">Observações e Feedback</div>
    <div class="text-box"><strong>Pontos Fortes:</strong><br>{{ $evaluation->strengths ?: '—' }}</div>
    <div class="text-box"><strong>Pontos a Melhorar:</strong><br>{{ $evaluation->improvements ?: '—' }}</div>
    @if(! empty($evaluation->comments))
        <div class="text-box"><strong>Comentários:</strong><br>{{ $evaluation->comments }}</div>
    @endif

    <div class="footer">
        Documento gerado automaticamente pelo sistema HumanCore — Gestão de Desempenho.
    </div>
</body>
</html>
