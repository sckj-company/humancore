<!DOCTYPE html>
<html lang="pt">
<head>
    <meta charset="UTF-8">
    <title>Lista de Avaliações de Desempenho</title>
    @php
        $totalCount = $evaluations->count();
        $approvedCount = $evaluations->where('status', 'approved')->count();
        $submittedCount = $evaluations->where('status', 'submitted')->count();
        $rejectedCount = $evaluations->where('status', 'rejected')->count();
        $avgPct = $totalCount > 0 ? $evaluations->avg(fn ($e) => (float) ($e->percentage ?? $e->score ?? 0)) : 0;
        $statusLabel = static fn (string $s): string => match ($s) {
            'draft' => 'Rascunho',
            'submitted' => 'Submetida',
            'approved' => 'Aprovada',
            'rejected' => 'Rejeitada',
            default => ucfirst($s),
        };
    @endphp
    <style>
        @page { size: A4 landscape; margin: 12mm 12mm; }
        * { box-sizing: border-box; }
        body { font-family: 'DejaVu Sans', sans-serif; font-size: 8.5px; color: #1e293b; line-height: 1.35; margin: 0; }
        table { width: 100%; border-collapse: collapse; margin-bottom: 10px; }
        .kpi-row td { border: 1px solid #cbd5e1; background: #f8fafc; padding: 5px 8px; text-align: center; }
        .kpi-label { display: block; font-size: 7px; text-transform: uppercase; color: #64748b; }
        .kpi-val { font-size: 11px; font-weight: bold; color: #0f172a; }
        .data-table th, .data-table td { border: 1px solid #cbd5e1; padding: 4px 6px; font-size: 8px; }
        .data-table th { background: #f1f5f9; text-align: left; font-weight: bold; color: #334155; }
        .center { text-align: center; }
        .right { text-align: right; }
        .footer { margin-top: 12px; border-top: 1px solid #e2e8f0; padding-top: 5px; font-size: 7.5px; color: #64748b; text-align: center; }
    </style>
</head>
<body>
    @include('pdf.partials.company-header', [
        'docTitle' => 'Relatório de Avaliações de Desempenho',
        'docMeta' => [
            'Emitido em: '.now()->format('d/m/Y H:i'),
            'Operador: '.$operatorName,
            $filterSummary ?: 'Todos os registos filtrados',
        ],
        'rightWidth' => '40%',
    ])

    <table class="kpi-row">
        <tr>
            <td><span class="kpi-label">Total Avaliações</span><span class="kpi-val">{{ $totalCount }}</span></td>
            <td><span class="kpi-label">Média (%)</span><span class="kpi-val" style="color:#1d4ed8;">{{ number_format((float) $avgPct, 2, ',', '.') }}%</span></td>
            <td><span class="kpi-label">Aprovadas</span><span class="kpi-val" style="color:#047857;">{{ $approvedCount }}</span></td>
            <td><span class="kpi-label">Submetidas</span><span class="kpi-val" style="color:#b45309;">{{ $submittedCount }}</span></td>
            <td><span class="kpi-label">Rejeitadas</span><span class="kpi-val" style="color:#b91c1c;">{{ $rejectedCount }}</span></td>
        </tr>
    </table>

    <table class="data-table">
        <thead>
            <tr>
                <th>Período</th>
                <th>Avaliado</th>
                <th>Tipo</th>
                <th class="right">Assiduidade</th>
                <th class="right">Supervisor</th>
                <th class="right">Gerente</th>
                <th class="right">Final (%)</th>
                <th class="center">Nível</th>
                <th class="center">Estado</th>
                <th>Avaliador</th>
                <th>Aprovador</th>
            </tr>
        </thead>
        <tbody>
            @forelse($evaluations as $ev)
                @php
                    $tt = $ev->target_type ?? 'employee';
                    $name = match ($tt) {
                        'department' => $ev->department?->name ?? '—',
                        'position' => $ev->position?->title ?? '—',
                        default => $ev->employee?->full_name ?? '—',
                    };
                    $typeText = match ($tt) {
                        'department' => 'Departamento',
                        'position' => 'Cargo',
                        default => 'Funcionário',
                    };
                @endphp
                <tr>
                    <td>{{ $ev->reference_month ?? $ev->period }}</td>
                    <td><strong>{{ $name }}</strong>@if($ev->has_disciplinary_veto) <span style="color:#b91c1c;">(Veto)</span>@endif</td>
                    <td>{{ $typeText }}</td>
                    <td class="right">{{ $ev->attendance_score !== null ? number_format((float) $ev->attendance_score, 1, ',', '.').'%' : '—' }}</td>
                    <td class="right">{{ $ev->supervisor_monthly_score !== null ? number_format((float) $ev->supervisor_monthly_score, 1, ',', '.').'%' : '—' }}</td>
                    <td class="right">{{ $ev->manager_monthly_score !== null ? number_format((float) $ev->manager_monthly_score, 1, ',', '.').'%' : '—' }}</td>
                    <td class="right"><strong>{{ number_format((float) ($ev->percentage ?? $ev->score ?? 0), 2, ',', '.') }}%</strong></td>
                    <td class="center">{{ $ev->grade ?: '—' }}</td>
                    <td class="center">{{ $statusLabel((string) $ev->status) }}</td>
                    <td>{{ $ev->evaluator?->name ?? '—' }}</td>
                    <td>{{ $ev->approver?->name ?? '—' }}</td>
                </tr>
            @empty
                <tr>
                    <td colspan="11" class="center">Nenhuma avaliação encontrada para os filtros selecionados.</td>
                </tr>
            @endforelse
        </tbody>
    </table>

    <div class="footer">
        Documento gerado automaticamente pelo sistema HumanCore — Gestão de Desempenho.
    </div>
</body>
</html>
