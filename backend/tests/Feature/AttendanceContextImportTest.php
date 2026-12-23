<?php

namespace Tests\Feature;

use App\Models\AttendanceRecord;
use App\Models\Employee;
use App\Models\LeaveRequest;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Tenant\TenantManager;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\SettingSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\TestCase;

class AttendanceContextImportTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    private User $admin;

    private Employee $adao;

    private Employee $vasco;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(PermissionSeeder::class);
        $this->seed(SettingSeeder::class);

        $this->tenant = Tenant::factory()->create();
        app(TenantManager::class)->set($this->tenant);

        $this->adao = Employee::factory()->create([
            'tenant_id' => $this->tenant->id,
            'first_name' => 'ADÃO CONGO',
            'last_name' => 'DE OLIVEIRA',
            'status' => 'active',
        ]);

        $this->vasco = Employee::factory()->create([
            'tenant_id' => $this->tenant->id,
            'first_name' => 'VASCO VIEIRA',
            'last_name' => 'SABONETE',
            'status' => 'active',
        ]);

        $this->admin = User::factory()->create([
            'tenant_id' => $this->tenant->id,
            'password' => Hash::make('password'),
            'email_verified_at' => now(),
            'is_active' => true,
        ]);
        $this->admin->assignRole('admin');
        $this->actingAs($this->admin, 'sanctum');
    }

    public function test_lates_importer_preview_process_and_idempotency(): void
    {
        // Pre-existing record with clock_out to ensure importer does not break existing clock_out data
        AttendanceRecord::create([
            'tenant_id' => $this->tenant->id,
            'employee_id' => $this->adao->id,
            'date' => '2026-08-08',
            'clock_in' => '2026-08-08 08:30:00',
            'clock_out' => '2026-08-08 17:00:00',
            'total_worked' => 510,
            'status' => 'present',
            'late_minutes' => 0,
        ]);

        $path = $this->createXlsx('迟到记录', [
            ['ID', '员工姓名 Funcionário', '部门 Departamento', '日期 Data', '正常上班时间 Horário Normal', '实际到达时间 Horário de Chegada', '迟到时长(分钟) Tempo Total(min)', '扣除奖金 Dedução Bónus', '处罚原因 Motivo Penalidade', '备注 Razão', '审批结果 Resultado Aprovação', '审批人 Aprovador', '审批日期 Data Aprovação', '附件文件名 Anexos'],
            ['387374007058445', 'ADÃO CONGO DE OLIVEIRA', 'D. Contabilidade会计部', '2026-08-08', '15:00:55', '15:36:05', 35.17, 2000, 'Punição necessária', '', 'pendente', '', '', ''],
            ['387374275493905', 'VASCO VIEIRA SABONETE', 'D.Administração行政部', '2026-08-10', '13:30:10', '13:49:20', 19.17, 0, 'sem_penalidade_mensal', '', 'Aprovado已批准', 'JOSE', '2026-08-11T00:00:00.000Z', 'doc.jpg'],
            ['387374053195780', '', '', '2026-08-10', '14:30:51', '14:45:04', 14.22, 2000, 'Punição necessária', '', 'pendente', '', '', ''],
            ['403706448117760', 'VASCO VIEIRA SABONETE', 'D.Administração行政部', '2026-08-17', '06:30:00', '07:50:00', 80, 2000, 'punicao_necessaria', '', 'rejeitado未批准', 'JOSE', '', ''],
            ['999999999999999', 'FUNCIONARIO INEXISTENTE', 'D.Administração', '2026-08-12', '08:00:00', '08:30:00', 30, 2000, 'punicao_necessaria', '', 'pendente', '', '', ''],
        ]);

        // Preview
        $this->post('/api/v1/imports/attendance/lates/preview', [
            'file' => $this->uploadedXlsx($path, '1_atraso.xlsx'),
        ], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJsonPath('data.total_rows', 5)
            ->assertJsonPath('data.ready_records', 2)
            ->assertJsonPath('data.unique_employees_matched', 2)
            ->assertJsonCount(1, 'data.anomalies.missing_employee_name')
            ->assertJsonCount(1, 'data.anomalies.rejected_skipped')
            ->assertJsonCount(1, 'data.anomalies.unmatched_employees');

        // Process
        $this->post('/api/v1/imports/attendance/lates/process', [
            'file' => $this->uploadedXlsx($path, '1_atraso.xlsx'),
        ], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJsonPath('data.imported.records_created', 1)
            ->assertJsonPath('data.imported.records_updated', 1)
            ->assertJsonPath('data.imported.records_skipped', 3);

        $adaoRec = AttendanceRecord::where('employee_id', $this->adao->id)->whereDate('date', '2026-08-08')->firstOrFail();
        $this->assertSame('late', $adaoRec->status);
        $this->assertSame(35, (int) $adaoRec->late_minutes);
        $this->assertTrue($adaoRec->deduct_from_salary);
        $this->assertNotNull($adaoRec->clock_out); // Existing clock_out preserved!

        $vascoRec = AttendanceRecord::where('employee_id', $this->vasco->id)->whereDate('date', '2026-08-10')->firstOrFail();
        $this->assertSame('late', $vascoRec->status);
        $this->assertSame(19, (int) $vascoRec->late_minutes);
        $this->assertFalse($vascoRec->deduct_from_salary);
        $this->assertSame('doc.jpg', $vascoRec->late_document_name);

        // Idempotent re-import
        $this->post('/api/v1/imports/attendance/lates/process', [
            'file' => $this->uploadedXlsx($path, '1_atraso.xlsx'),
        ], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJsonPath('data.imported.records_created', 0)
            ->assertJsonPath('data.imported.records_updated', 2);

        $this->assertSame(2, AttendanceRecord::count());
        @unlink($path);
    }

    public function test_days_off_importer_handles_decimals_inverted_dates_and_idempotency(): void
    {
        $path = $this->createXlsx('请假记录', [
            ['ID', '员工姓名 Funcionário', '部门 Departamento', '开始日期 Data Início', '结束日期 Data Fim', '请假天数 Dias Falta', '是否扣薪 Precisa Deduzir Salário', '假期类别 Categoria Licença', '原因 Razão', '审批结果 Resultado Aprovação', '审批人 Aprovador', '审批日期 Data Aprovação', '文件上传状态 Estado Envio Documentos', '附件文件名 Anexos'],
            ['387374000766985', 'ADÃO CONGO DE OLIVEIRA', 'D. Contabilidade', '2026-08-22', '2026-08-22', 0.5, 'Sim (Sem motivo válido无正当理由)', 'previa', 'Assunto pessoal', 'aprovado', 'JOSE', '2026-08-23T00:00:00.000Z', 'OK已上传', 'comprovativo.jpg'],
            ['387376024518674', 'VASCO VIEIRA SABONETE', 'D.Administração', '2026-01-26', '2025-12-31', 5.5, 'Nao', 'verbal', 'DOENTE', 'pendente', '', '', '', ''],
            ['387374281785366', 'ADÃO CONGO DE OLIVEIRA', 'D. Contabilidade', '', '', 0, 'Sim', '', '', 'pendente', '', '', '', ''],
        ]);

        $this->post('/api/v1/imports/attendance/days_off/process', [
            'file' => $this->uploadedXlsx($path, '2_folga.xlsx'),
        ], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJsonPath('data.imported.records_created', 2)
            ->assertJsonPath('data.imported.records_skipped', 1)
            ->assertJsonCount(1, 'data.anomalies.inverted_dates_swapped')
            ->assertJsonCount(1, 'data.anomalies.missing_date');

        $adaoLeave = LeaveRequest::where('employee_id', $this->adao->id)->firstOrFail();
        $this->assertSame('day_off', $adaoLeave->occurrence_type);
        $this->assertSame(0.5, (float) $adaoLeave->total_days);
        $this->assertSame('anticipated', $adaoLeave->notice_type);
        $this->assertTrue($adaoLeave->deduct_from_salary);
        $this->assertFalse($adaoLeave->is_justified);
        $this->assertSame('approved', $adaoLeave->status);

        $vascoLeave = LeaveRequest::where('employee_id', $this->vasco->id)->firstOrFail();
        $this->assertSame('2025-12-31', $vascoLeave->start_date->toDateString());
        $this->assertSame('2026-01-26', $vascoLeave->end_date->toDateString());
        $this->assertSame(5.5, (float) $vascoLeave->total_days);
        $this->assertSame('unanticipated', $vascoLeave->notice_type);
        $this->assertFalse($vascoLeave->deduct_from_salary);
        $this->assertTrue($vascoLeave->is_justified);

        // Re-import is idempotent
        $this->post('/api/v1/imports/attendance/days_off/process', [
            'file' => $this->uploadedXlsx($path, '2_folga.xlsx'),
        ], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJsonPath('data.imported.records_created', 0)
            ->assertJsonPath('data.imported.records_updated', 2);

        $this->assertSame(2, LeaveRequest::count());
        @unlink($path);
    }

    public function test_vacations_importer_uses_decimal_days_and_sets_vacation_context(): void
    {
        $path = $this->createXlsx('年假记录', [
            ['ID', '员工姓名 Funcionário', '部门 Departamento', '开始日期 Data Início', '结束日期 Data Fim', '年假天数(整数) Dias Férias', '年假天数(小数) Dias Férias Decimal', '备注 Obs', '审批结果 Resultado Aprovação', '审批人 Aprovador', '审批日期 Data Aprovação', '文件上传状态 Estado Envio Documentos', '附件文件名 Anexos'],
            ['387374002864130', 'ADÃO CONGO DE OLIVEIRA', 'D. Contabilidade', '2026-08-01', '2026-08-01', 0, 0.5, 'FERIAS', 'aprovado', 'JOSE', '2026-08-02T00:00:00.000Z', 'OK已上传', 'v.jpg'],
            ['387374397128713', 'VASCO VIEIRA SABONETE', 'D.Administração', '2026-08-25', '2026-07-25', 0, 2.5, 'Férias anuais', 'pendente', '', '', '', ''],
        ]);

        $this->post('/api/v1/imports/attendance/vacations/process', [
            'file' => $this->uploadedXlsx($path, '3_ferias.xlsx'),
        ], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJsonPath('data.imported.records_created', 2)
            ->assertJsonCount(1, 'data.anomalies.inverted_dates_swapped');

        $adaoVac = LeaveRequest::where('employee_id', $this->adao->id)->firstOrFail();
        $this->assertSame('vacation', $adaoVac->occurrence_type);
        $this->assertSame(0.5, (float) $adaoVac->total_days);
        $this->assertFalse($adaoVac->deduct_from_salary);
        $this->assertSame('approved', $adaoVac->status);

        $vascoVac = LeaveRequest::where('employee_id', $this->vasco->id)->firstOrFail();
        $this->assertSame('2026-07-25', $vascoVac->start_date->toDateString());
        $this->assertSame('2026-08-25', $vascoVac->end_date->toDateString());
        $this->assertSame(2.5, (float) $vascoVac->total_days);

        @unlink($path);
    }

    public function test_unjustified_absences_importer_expands_date_ranges_into_daily_records(): void
    {
        $path = $this->createXlsx('旷工记录', [
            ['ID', '员工姓名 Funcionário', '部门 Departamento', '开始日期 Data Início', '结束日期 Data Fim', '旷工天数 Dias Kuanggong', '原因 Razão', '审批结果 Resultado Aprovação', '审批人 Aprovador', '审批日期 Data Aprovação', '文件上传状态 Estado Envio Documentos', '附件文件名 Anexos'],
            ['393185432961024', 'ADÃO CONGO DE OLIVEIRA', 'D. Contabilidade', '2026-10-01', '2026-10-04', 4, 'Sem justificação formal', 'aprovado', 'JOSE', '2026-10-19T23:00:00.000Z', 'OK已上传', 'abs.jpg'],
            ['400001986527233', 'VASCO VIEIRA SABONETE', 'D.Administração', '2026-06-12', '2026-06-12', 1, 'A', 'pendente', '', '', 'Ainda未上传', ''],
        ]);

        $this->post('/api/v1/imports/attendance/unjustified_absences/process', [
            'file' => $this->uploadedXlsx($path, '4_kuanggong.xlsx'),
        ], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJsonPath('data.metrics.total_days_expanded', 5)
            ->assertJsonPath('data.imported.records_created', 5);

        $this->assertSame(4, AttendanceRecord::where('employee_id', $this->adao->id)->where('status', 'absent')->where('deduct_from_salary', true)->count());
        $this->assertSame(1, AttendanceRecord::where('employee_id', $this->vasco->id)->where('status', 'absent')->where('deduct_from_salary', true)->count());

        // Idempotency
        $this->post('/api/v1/imports/attendance/unjustified_absences/process', [
            'file' => $this->uploadedXlsx($path, '4_kuanggong.xlsx'),
        ], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJsonPath('data.imported.records_created', 0)
            ->assertJsonPath('data.imported.records_updated', 5);

        @unlink($path);
    }

    public function test_templates_download_for_all_four_contexts(): void
    {
        foreach (['lates', 'days_off', 'vacations', 'unjustified_absences'] as $context) {
            $this->get("/api/v1/imports/attendance/{$context}/template")
                ->assertOk()
                ->assertHeader('content-type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        }
    }

    public function test_artisan_command_imports_context_safely(): void
    {
        $path = $this->createXlsx('旷工记录', [
            ['ID', '员工姓名 Funcionário', '部门 Departamento', '开始日期 Data Início', '结束日期 Data Fim', '旷工天数 Dias Kuanggong', '原因 Razão', '审批结果 Resultado Aprovação'],
            ['9001', 'ADÃO CONGO DE OLIVEIRA', 'D. Contabilidade', '2026-11-24', '2026-11-24', 1, 'Sem aviso', 'aprovado'],
        ]);

        $this->artisan('humancore:import-attendance', [
            'context' => 'unjustified_absences',
            '--file' => $path,
            '--tenant' => (string) $this->tenant->id,
            '--dry-run' => true,
        ])->assertSuccessful();

        $this->assertSame(0, AttendanceRecord::count());

        $this->artisan('humancore:import-attendance', [
            'context' => 'unjustified_absences',
            '--file' => $path,
            '--tenant' => (string) $this->tenant->id,
        ])->assertSuccessful();

        $this->assertSame(1, AttendanceRecord::where('employee_id', $this->adao->id)->where('status', 'absent')->count());

        @unlink($path);
    }

    /**
     * @param  array<int, array<int, mixed>>  $rows
     */
    private function createXlsx(string $sheetTitle, array $rows): string
    {
        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle($sheetTitle);
        $sheet->fromArray($rows, null, 'A1');

        $path = tempnam(sys_get_temp_dir(), 'hc_import_').'.xlsx';
        $writer = new Xlsx($spreadsheet);
        $writer->save($path);
        $spreadsheet->disconnectWorksheets();

        return $path;
    }

    private function uploadedXlsx(string $path, string $filename): UploadedFile
    {
        return new UploadedFile(
            $path,
            $filename,
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            null,
            true
        );
    }
}
