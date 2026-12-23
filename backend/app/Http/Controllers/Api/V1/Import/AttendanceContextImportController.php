<?php

namespace App\Http\Controllers\Api\V1\Import;

use App\Http\Controllers\Api\V1\BaseController;
use App\Models\AttendanceRecord;
use App\Models\LeaveRequest;
use App\Services\Import\Attendance\ContextualAttendanceImporterInterface;
use App\Services\Import\Attendance\DaysOffImportService;
use App\Services\Import\Attendance\LatenessImportService;
use App\Services\Import\Attendance\UnjustifiedAbsencesImportService;
use App\Services\Import\Attendance\VacationsImportService;
use App\Services\Tenant\TenantManager;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Symfony\Component\HttpFoundation\StreamedResponse;

class AttendanceContextImportController extends BaseController
{
    public function __construct(
        protected LatenessImportService $latenessImporter,
        protected DaysOffImportService $daysOffImporter,
        protected VacationsImportService $vacationsImporter,
        protected UnjustifiedAbsencesImportService $unjustifiedAbsencesImporter,
        protected TenantManager $tenantManager
    ) {}

    public function preview(Request $request, string $context): JsonResponse
    {
        $importer = $this->resolveImporter($context);
        $this->authorizeContext($context, 'create');

        $request->validate([
            'file' => ['required', 'file', 'mimes:xlsx,xls,csv', 'max:51200'],
            'include_rejected' => ['nullable', 'boolean'],
        ]);

        $tenant = $this->tenantManager->get();
        if (! $tenant) {
            return $this->error('Nenhuma empresa ativa selecionada.', 422);
        }

        try {
            $result = $importer->execute(
                filePath: $request->file('file')->getRealPath(),
                tenant: $tenant,
                dryRun: true,
                options: [
                    'include_rejected' => $request->boolean('include_rejected', false),
                ]
            );

            if (($result['total_rows'] ?? 0) === 0) {
                return $this->error('Nenhuma linha de dados encontrada no ficheiro Excel.', 422);
            }

            return $this->success($result, 'Ficheiro analisado com sucesso.');
        } catch (\Throwable $e) {
            return $this->error('Erro ao analisar o ficheiro Excel: '.$e->getMessage(), 422);
        }
    }

    public function process(Request $request, string $context): JsonResponse
    {
        $importer = $this->resolveImporter($context);
        $this->authorizeContext($context, 'create');

        $request->validate([
            'file' => ['required', 'file', 'mimes:xlsx,xls,csv', 'max:51200'],
            'include_rejected' => ['nullable', 'boolean'],
        ]);

        $tenant = $this->tenantManager->get();
        if (! $tenant) {
            return $this->error('Nenhuma empresa ativa selecionada.', 422);
        }

        try {
            $result = $importer->execute(
                filePath: $request->file('file')->getRealPath(),
                tenant: $tenant,
                dryRun: false,
                options: [
                    'include_rejected' => $request->boolean('include_rejected', false),
                ]
            );

            if (($result['total_rows'] ?? 0) === 0) {
                return $this->error('Nenhuma linha de dados encontrada no ficheiro Excel.', 422);
            }

            return $this->success($result, 'Importação concluída com sucesso.');
        } catch (\Throwable $e) {
            return $this->error('Erro durante a importação: '.$e->getMessage(), 500);
        }
    }

    public function downloadTemplate(string $context): StreamedResponse
    {
        $this->resolveImporter($context);
        $this->authorizeContext($context, 'viewAny');

        $spec = $this->templateSpec($context);
        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle($spec['title']);

        $colLetters = [];
        foreach ($spec['headers'] as $index => $header) {
            $col = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($index + 1);
            $colLetters[] = $col;
            $sheet->setCellValue($col.'1', $header);
        }

        $lastCol = end($colLetters);
        $headerRange = "A1:{$lastCol}1";
        $sheet->getStyle($headerRange)->getFont()->setBold(true)->getColor()->setRGB('FFFFFF');
        $sheet->getStyle($headerRange)->getFill()
            ->setFillType(Fill::FILL_SOLID)
            ->getStartColor()->setRGB('305496');
        $sheet->getStyle($headerRange)->getAlignment()
            ->setHorizontal(Alignment::HORIZONTAL_CENTER)
            ->setVertical(Alignment::VERTICAL_CENTER);

        foreach ($spec['sample'] as $index => $value) {
            $col = $colLetters[$index];
            $sheet->setCellValue($col.'2', $value);
        }

        foreach ($colLetters as $col) {
            $sheet->getColumnDimension($col)->setAutoSize(true);
        }

        $writer = new Xlsx($spreadsheet);

        return response()->streamDownload(function () use ($writer) {
            $writer->save('php://output');
        }, $spec['filename'], [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ]);
    }

    private function resolveImporter(string $context): ContextualAttendanceImporterInterface
    {
        return match ($context) {
            'lates' => $this->latenessImporter,
            'days_off' => $this->daysOffImporter,
            'vacations' => $this->vacationsImporter,
            'unjustified_absences' => $this->unjustifiedAbsencesImporter,
            default => abort(404, 'Contexto de importação inválido.'),
        };
    }

    private function authorizeContext(string $context, string $ability): void
    {
        $modelClass = in_array($context, ['lates', 'unjustified_absences'], true)
            ? AttendanceRecord::class
            : LeaveRequest::class;

        $this->authorize($ability, $modelClass);
    }

    /**
     * @return array{title: string, filename: string, headers: array<int, string>, sample: array<int, string|int|float>}
     */
    private function templateSpec(string $context): array
    {
        return match ($context) {
            'lates' => [
                'title' => 'Atrasos',
                'filename' => 'Modelo_Importacao_Atrasos_HumanCore.xlsx',
                'headers' => [
                    'ID',
                    '员工姓名 Funcionário',
                    '部门 Departamento',
                    '日期 Data',
                    '正常上班时间 Horário Normal',
                    '实际到达时间 Horário de Chegada',
                    '迟到时长(分钟) Tempo Total(min)',
                    '扣除奖金 Dedução Bónus',
                    '处罚原因 Motivo Penalidade',
                    '备注 Razão',
                    '审批结果 Resultado Aprovação',
                    '审批人 Aprovador',
                    '审批日期 Data Aprovação',
                    '附件文件名 Anexos',
                ],
                'sample' => [
                    '100001',
                    'ADÃO CONGO DE OLIVEIRA',
                    'D. Contabilidade',
                    '2026-08-08',
                    '08:00:00',
                    '08:25:00',
                    25,
                    2000,
                    'punicao_necessaria',
                    'Trânsito intenso',
                    'aprovado',
                    'JOSE',
                    '2026-08-09',
                    '',
                ],
            ],
            'days_off' => [
                'title' => 'Folgas',
                'filename' => 'Modelo_Importacao_Folgas_HumanCore.xlsx',
                'headers' => [
                    'ID',
                    '员工姓名 Funcionário',
                    '部门 Departamento',
                    '开始日期 Data Início',
                    '结束日期 Data Fim',
                    '请假天数 Dias Falta',
                    '是否扣薪 Precisa Deduzir Salário',
                    '假期类别 Categoria Licença',
                    '原因 Razão',
                    '审批结果 Resultado Aprovação',
                    '审批人 Aprovador',
                    '审批日期 Data Aprovação',
                    '文件上传状态 Estado Envio Documentos',
                    '附件文件名 Anexos',
                ],
                'sample' => [
                    '200001',
                    'ADÃO CONGO DE OLIVEIRA',
                    'D. Contabilidade',
                    '2026-08-22',
                    '2026-08-22',
                    0.5,
                    'Sim',
                    'previa',
                    'Assunto pessoal',
                    'aprovado',
                    'JOSE',
                    '2026-08-22',
                    'OK已上传',
                    '',
                ],
            ],
            'vacations' => [
                'title' => 'Férias',
                'filename' => 'Modelo_Importacao_Ferias_HumanCore.xlsx',
                'headers' => [
                    'ID',
                    '员工姓名 Funcionário',
                    '部门 Departamento',
                    '开始日期 Data Início',
                    '结束日期 Data Fim',
                    '年假天数(整数) Dias Férias',
                    '年假天数(小数) Dias Férias Decimal',
                    '备注 Obs',
                    '审批结果 Resultado Aprovação',
                    '审批人 Aprovador',
                    '审批日期 Data Aprovação',
                    '文件上传状态 Estado Envio Documentos',
                    '附件文件名 Anexos',
                ],
                'sample' => [
                    '300001',
                    'ADÃO CONGO DE OLIVEIRA',
                    'D. Contabilidade',
                    '2026-08-01',
                    '2026-08-05',
                    5,
                    5,
                    'Férias anuais',
                    'aprovado',
                    'JOSE',
                    '2026-08-01',
                    'OK已上传',
                    '',
                ],
            ],
            'unjustified_absences' => [
                'title' => 'Faltas Injustificadas',
                'filename' => 'Modelo_Importacao_Faltas_Injustificadas_HumanCore.xlsx',
                'headers' => [
                    'ID',
                    '员工姓名 Funcionário',
                    '部门 Departamento',
                    '开始日期 Data Início',
                    '结束日期 Data Fim',
                    '旷工天数 Dias Kuanggong',
                    '原因 Razão',
                    '审批结果 Resultado Aprovação',
                    '审批人 Aprovador',
                    '审批日期 Data Aprovação',
                    '文件上传状态 Estado Envio Documentos',
                    '附件文件名 Anexos',
                ],
                'sample' => [
                    '400001',
                    'ADÃO CONGO DE OLIVEIRA',
                    'D. Contabilidade',
                    '2026-11-24',
                    '2026-11-24',
                    1,
                    'Ausência sem aviso prévio',
                    'aprovado',
                    'JOSE',
                    '2026-11-25',
                    'OK已上传',
                    '',
                ],
            ],
            default => abort(404),
        };
    }
}
