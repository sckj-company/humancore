<?php

namespace App\Console\Commands;

use App\Models\Tenant;
use App\Services\Import\Attendance\ContextualAttendanceImporterInterface;
use App\Services\Import\Attendance\DaysOffImportService;
use App\Services\Import\Attendance\LatenessImportService;
use App\Services\Import\Attendance\UnjustifiedAbsencesImportService;
use App\Services\Import\Attendance\VacationsImportService;
use Illuminate\Console\Command;

class ImportAttendanceContextCommand extends Command
{
    protected $signature = 'humancore:import-attendance
                            {context : Contexto: lates, days_off, vacations ou unjustified_absences}
                            {--file= : Caminho absoluto ou relativo do ficheiro Excel}
                            {--tenant= : ID ou slug da empresa (tenant)}
                            {--dry-run : Executar em modo de simulação sem gravar na base de dados}
                            {--include-rejected : Incluir registos com estado rejeitado (aplicável a atrasos e faltas injustificadas)}';

    protected $description = 'Importa registos de atrasos, folgas, férias ou faltas injustificadas a partir de Excel para um tenant';

    public function handle(
        LatenessImportService $latenessImporter,
        DaysOffImportService $daysOffImporter,
        VacationsImportService $vacationsImporter,
        UnjustifiedAbsencesImportService $unjustifiedAbsencesImporter
    ): int {
        $context = (string) $this->argument('context');
        $file = (string) $this->option('file');
        $tenantOpt = (string) $this->option('tenant');
        $dryRun = (bool) $this->option('dry-run');
        $includeRejected = (bool) $this->option('include-rejected');

        /** @var ContextualAttendanceImporterInterface|null $importer */
        $importer = match ($context) {
            'lates' => $latenessImporter,
            'days_off' => $daysOffImporter,
            'vacations' => $vacationsImporter,
            'unjustified_absences' => $unjustifiedAbsencesImporter,
            default => null,
        };

        if (! $importer) {
            $this->error("Contexto inválido: {$context}. Use: lates, days_off, vacations ou unjustified_absences.");

            return self::FAILURE;
        }

        if ($file === '' || ! file_exists($file)) {
            $this->error("Ficheiro não encontrado: {$file}");

            return self::FAILURE;
        }

        $tenant = is_numeric($tenantOpt)
            ? Tenant::query()->find((int) $tenantOpt)
            : Tenant::query()->where('slug', $tenantOpt)->orWhere('name', $tenantOpt)->first();

        if (! $tenant) {
            $this->error("Empresa (tenant) não encontrada: {$tenantOpt}");

            return self::FAILURE;
        }

        $this->info("Contexto: {$context} | Empresa: {$tenant->name} (#{$tenant->id})");
        $this->line('Modo: '.($dryRun ? 'DRY-RUN (Simulação)' : 'EXECUÇÃO REAL'));

        $result = $importer->execute(
            filePath: $file,
            tenant: $tenant,
            dryRun: $dryRun,
            options: ['include_rejected' => $includeRejected]
        );

        $this->table(
            ['Métrica', 'Valor'],
            [
                ['Linhas no Excel', $result['total_rows']],
                ['Registos prontos', $result['ready_records']],
                ['Funcionários encontrados', $result['unique_employees_matched']],
                ['Criados', $result['imported']['records_created']],
                ['Atualizados', $result['imported']['records_updated']],
                ['Ignorados', $result['imported']['records_skipped']],
                ['Folhas marcadas p/ recálculo', $result['imported']['payroll_records_marked_outdated']],
                ['Duração (s)', $result['duration_seconds']],
            ]
        );

        $unmatched = $result['anomalies']['unmatched_employees'] ?? [];
        if (! empty($unmatched)) {
            $this->warn('Funcionários não encontrados na empresa ('.count($unmatched).'):');
            $this->table(
                ['Nome no Excel', 'Linhas'],
                array_map(static fn (array $u) => [$u['name'], $u['rows_count']], $unmatched)
            );
        }

        return self::SUCCESS;
    }
}
