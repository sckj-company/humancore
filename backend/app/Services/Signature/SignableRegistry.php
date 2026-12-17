<?php

namespace App\Services\Signature;

use App\Models\AnnualPerformanceBonus;
use App\Models\AttendanceRecord;
use App\Models\CompanyMonthlyReport;
use App\Models\Deduction;
use App\Models\EmployeeAsset;
use App\Models\EmployeeBonus;
use App\Models\EmployeeContract;
use App\Models\EmployeeDocument;
use App\Models\EmployeeEducation;
use App\Models\LeaveRequest;
use App\Models\PayrollPeriod;
use App\Models\PayrollPeriodReport;
use App\Models\PerformanceEvaluation;
use App\Models\Tenant;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;

class SignableRegistry
{
    /**
     * @var array<string, class-string<Model>>
     */
    public const TYPES = [
        'employee_document' => EmployeeDocument::class,
        'contract' => EmployeeContract::class,
        'leave_request' => LeaveRequest::class,
        'deduction' => Deduction::class,
        'payroll_period' => PayrollPeriod::class,
        'payroll_period_report' => PayrollPeriodReport::class,
        'company_monthly_report' => CompanyMonthlyReport::class,
        'employee_education' => EmployeeEducation::class,
        'employee_asset' => EmployeeAsset::class,
        'performance_evaluation' => PerformanceEvaluation::class,
        'employee_bonus' => EmployeeBonus::class,
        'annual_performance_bonus' => AnnualPerformanceBonus::class,
        'attendance_record' => AttendanceRecord::class,
        'tenant_report' => Tenant::class,
    ];

    public static function resolveClass(string $type): string
    {
        $normalized = strtolower(trim($type));
        if (! isset(self::TYPES[$normalized])) {
            throw new InvalidArgumentException("Tipo de documento não suportado para assinatura: {$type}");
        }

        return self::TYPES[$normalized];
    }

    public static function findSignable(string $type, int $id): Model
    {
        $class = self::resolveClass($type);
        $normalized = strtolower(trim($type));

        if ($normalized === 'tenant_report') {
            $activeTenantId = function_exists('tenant_id') ? tenant_id() : null;
            $user = auth()->user();
            $isSuperAdmin = $user && method_exists($user, 'hasRole') && $user->hasRole('super-admin');
            if ($activeTenantId !== null && (int) $activeTenantId !== $id && ! $isSuperAdmin) {
                throw new InvalidArgumentException('Empresa inválida para assinatura.');
            }
        }

        return $class::query()->findOrFail($id);
    }

    /**
     * @return array{title: string, summary: array<int, array{label: string, value: string}>, hash: string}
     */
    public static function describe(string $type, Model $model): array
    {
        $normalized = strtolower(trim($type));

        $summary = [];
        $title = 'Documento #' . $model->getKey();

        switch ($normalized) {
            case 'employee_document':
                /** @var EmployeeDocument $model */
                $model->loadMissing('employee');
                $title = $model->name ?: 'Documento do Colaborador / 员工文件';
                $summary = array_values(array_filter([
                    $model->employee ? ['label' => 'Colaborador / 员工', 'value' => $model->employee->full_name] : null,
                    $model->document_type ? ['label' => 'Tipo / 类型', 'value' => (string) $model->document_type] : null,
                    $model->original_name ? ['label' => 'Ficheiro / 文件', 'value' => (string) $model->original_name] : null,
                ]));
                break;

            case 'contract':
                /** @var EmployeeContract $model */
                $model->loadMissing('employee');
                $title = 'Contrato de Trabalho / 劳动合同' . ($model->contract_number ? " ({$model->contract_number})" : '');
                $summary = array_values(array_filter([
                    $model->employee ? ['label' => 'Colaborador / 员工', 'value' => $model->employee->full_name] : null,
                    $model->contract_type ? ['label' => 'Tipo de Contrato / 合同类型', 'value' => (string) $model->contract_type] : null,
                    $model->start_date ? ['label' => 'Início / 开始日期', 'value' => $model->start_date->format('d/m/Y')] : null,
                ]));
                break;

            case 'leave_request':
                /** @var LeaveRequest $model */
                $model->loadMissing(['employee', 'leaveType']);
                $title = 'Pedido de Férias / Ausência · 请假申请';
                $summary = array_values(array_filter([
                    $model->employee ? ['label' => 'Colaborador / 员工', 'value' => $model->employee->full_name] : null,
                    $model->leaveType ? ['label' => 'Tipo / 类型', 'value' => (string) $model->leaveType->name] : null,
                    $model->start_date && $model->end_date ? ['label' => 'Período / 期间', 'value' => $model->start_date->format('d/m/Y').' – '.$model->end_date->format('d/m/Y')] : null,
                    $model->status ? ['label' => 'Estado / 状态', 'value' => self::formatStatusBilingual($model->status)] : null,
                ]));
                break;

            case 'deduction':
                /** @var Deduction $model */
                $model->loadMissing('employee');
                $title = 'Dedução / Adiantamento · 扣款/预支' . ($model->description ? " — {$model->description}" : '');
                $summary = array_values(array_filter([
                    $model->employee ? ['label' => 'Colaborador / 员工', 'value' => $model->employee->full_name] : null,
                    isset($model->amount) ? ['label' => 'Montante / 金额', 'value' => number_format((float) $model->amount, 2, ',', '.')] : null,
                    $model->status ? ['label' => 'Estado / 状态', 'value' => self::formatStatusBilingual($model->status)] : null,
                ]));
                break;

            case 'employee_bonus':
                /** @var EmployeeBonus $model */
                $model->loadMissing('employee');
                $title = 'Bónus / 奖金 — ' . ($model->name ?: '#'.$model->getKey());
                $summary = array_values(array_filter([
                    $model->employee ? ['label' => 'Colaborador / 员工', 'value' => $model->employee->full_name] : null,
                    isset($model->amount) ? ['label' => 'Montante / 金额', 'value' => number_format((float) $model->amount, 2, ',', '.').' AOA'] : null,
                    $model->reference_month ? ['label' => 'Mês / 月份', 'value' => (string) $model->reference_month] : null,
                    $model->status ? ['label' => 'Estado / 状态', 'value' => self::formatStatusBilingual($model->status)] : null,
                ]));
                break;

            case 'payroll_period':
                /** @var PayrollPeriod $model */
                $periodRange = ($model->period_start && $model->period_end)
                    ? $model->period_start->format('d/m/Y').' – '.$model->period_end->format('d/m/Y')
                    : ($model->period_start
                        ? $model->period_start->format('m/Y')
                        : ($model->name ?: '#'.$model->getKey()));
                $title = 'Folha de Pagamento / 工资表 — ' . ($model->name ?: $periodRange);
                $totalNet = is_array($model->totals_snapshot) && isset($model->totals_snapshot['total_net'])
                    ? (float) $model->totals_snapshot['total_net']
                    : (float) $model->records()->sum('net_salary');
                $summary = array_values(array_filter([
                    ['label' => 'Período / 期间', 'value' => $periodRange],
                    $model->status ? ['label' => 'Estado / 状态', 'value' => self::formatStatusBilingual($model->status)] : null,
                    $totalNet > 0 ? ['label' => 'Total Líquido / 应付净额', 'value' => number_format($totalNet, 2, ',', '.').' AOA'] : null,
                ]));
                break;

            case 'attendance_record':
                /** @var AttendanceRecord $model */
                $model->loadMissing('employee');
                $isAbsent = strtolower((string) $model->status) === 'absent';
                $title = ($isAbsent ? 'Declaração de Falta Injustificada / 旷工声明' : 'Declaração de Atraso / 迟到声明')
                    .($model->date ? ' — '.$model->date->format('d/m/Y') : '');
                $summary = array_values(array_filter([
                    $model->employee ? ['label' => 'Colaborador / 员工', 'value' => $model->employee->full_name] : null,
                    $model->date ? ['label' => 'Data / 日期', 'value' => $model->date->format('d/m/Y')] : null,
                    $model->status ? ['label' => 'Estado / 状态', 'value' => $isAbsent ? 'Falta Injustificada / 旷工' : 'Atraso / 迟到'] : null,
                ]));
                break;

            case 'employee_education':
                /** @var EmployeeEducation $model */
                $model->loadMissing('employee');
                $title = 'Termo de Educação / 教育与警示 — '.($model->title ?: '#'.$model->getKey());
                $summary = array_values(array_filter([
                    ['label' => 'Colaborador / 适用对象', 'value' => $model->employee?->full_name ?? 'Educação Geral / 全体员工'],
                    $model->occurred_on ? ['label' => 'Data / 日期', 'value' => $model->occurred_on->format('d/m/Y')] : null,
                ]));
                break;

            case 'employee_asset':
                /** @var EmployeeAsset $model */
                $model->loadMissing('employee');
                $title = 'Termo de Recebimento de Activos / 资产领用确认书 — '.($model->name ?: '#'.$model->getKey());
                $summary = array_values(array_filter([
                    $model->employee ? ['label' => 'Colaborador / 员工', 'value' => $model->employee->full_name] : null,
                    $model->name ? ['label' => 'Artigo / 物品', 'value' => $model->name] : null,
                    $model->category ? ['label' => 'Categoria / 类别', 'value' => EmployeeAsset::CATEGORIES[$model->category] ?? $model->category] : null,
                    $model->receipt_batch_code ? ['label' => 'Lote / 批次', 'value' => $model->receipt_batch_code] : null,
                    $model->assigned_at ? ['label' => 'Data de Entrega / 交付日期', 'value' => $model->assigned_at->format('d/m/Y')] : null,
                ]));
                break;

            case 'tenant_report':
                /** @var Tenant $model */
                $title = 'Relatório da Empresa / 公司报告 — '.($model->name ?: 'Empresa #'.$model->getKey());
                $summary = array_values(array_filter([
                    $model->name ? ['label' => 'Empresa / 公司', 'value' => (string) $model->name] : null,
                    $model->tax_id ? ['label' => 'NIF / 税号', 'value' => (string) $model->tax_id] : null,
                ]));
                break;

            case 'annual_performance_bonus':
                /** @var AnnualPerformanceBonus $model */
                $model->loadMissing('employee');
                $title = sprintf('Prémio Caminhamos Juntos %d / 并肩前行奖', $model->reference_year);
                $summary = array_values(array_filter([
                    $model->employee ? ['label' => 'Colaborador / 员工', 'value' => $model->employee->full_name] : null,
                    ['label' => 'Exercício / 年度', 'value' => (string) $model->reference_year],
                    ['label' => 'Valor Anual / 年度奖金', 'value' => number_format((float) $model->calculated_amount, 2, ',', '.').' Kz'],
                ]));
                break;

            default:
                $title = class_basename($model) . ' #' . $model->getKey();
                $summary = [
                    ['label' => 'Referência / 参考号', 'value' => $title],
                ];
                break;
        }

        $hashPayload = json_encode([
            'type' => $normalized,
            'id' => $model->getKey(),
            'title' => $title,
            'attributes' => $model->getAttributes(),
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        return [
            'title' => mb_substr($title, 0, 255),
            'summary' => $summary,
            'hash' => hash('sha256', $hashPayload ?: (string) $model->getKey()),
        ];
    }

    private static function formatStatusBilingual(?string $status): string
    {
        $normalized = strtolower(trim((string) $status));

        return match ($normalized) {
            'open' => 'Aberto / 开启',
            'processing' => 'Em Processamento / 处理中',
            'completed' => 'Concluído / 已完成',
            'pending_validation' => 'Aguardando Validação / 待验证',
            'pending_approval' => 'Aguardando Aprovação / 待审批',
            'approved' => 'Aprovado / 已批准',
            'closed' => 'Fechado / 已关闭',
            'paid' => 'Pago / 已支付',
            'cancelled' => 'Cancelado / 已取消',
            'failed' => 'Falhou / 失败',
            'draft' => 'Rascunho / 草稿',
            'pending' => 'Pendente / 待处理',
            'rejected' => 'Rejeitado / 已拒绝',
            default => (string) $status,
        };
    }
}
