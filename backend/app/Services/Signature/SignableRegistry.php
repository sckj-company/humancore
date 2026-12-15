<?php

namespace App\Services\Signature;

use App\Models\CompanyMonthlyReport;
use App\Models\Deduction;
use App\Models\EmployeeAsset;
use App\Models\EmployeeContract;
use App\Models\EmployeeDocument;
use App\Models\EmployeeEducation;
use App\Models\LeaveRequest;
use App\Models\PayrollPeriod;
use App\Models\PayrollPeriodReport;
use App\Models\PerformanceEvaluation;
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
                $title = $model->name ?: 'Documento do Colaborador';
                $summary = array_values(array_filter([
                    $model->employee ? ['label' => 'Colaborador', 'value' => $model->employee->full_name] : null,
                    $model->document_type ? ['label' => 'Tipo', 'value' => (string) $model->document_type] : null,
                    $model->original_name ? ['label' => 'Ficheiro', 'value' => (string) $model->original_name] : null,
                ]));
                break;

            case 'contract':
                /** @var EmployeeContract $model */
                $model->loadMissing('employee');
                $title = 'Contrato de Trabalho' . ($model->contract_number ? " ({$model->contract_number})" : '');
                $summary = array_values(array_filter([
                    $model->employee ? ['label' => 'Colaborador', 'value' => $model->employee->full_name] : null,
                    $model->contract_type ? ['label' => 'Tipo de Contrato', 'value' => (string) $model->contract_type] : null,
                    $model->start_date ? ['label' => 'Início', 'value' => $model->start_date->format('Y-m-d')] : null,
                ]));
                break;

            case 'leave_request':
                /** @var LeaveRequest $model */
                $model->loadMissing(['employee', 'leaveType']);
                $title = 'Pedido de Férias / Ausência';
                $summary = array_values(array_filter([
                    $model->employee ? ['label' => 'Colaborador', 'value' => $model->employee->full_name] : null,
                    $model->leaveType ? ['label' => 'Tipo', 'value' => (string) $model->leaveType->name] : null,
                    $model->start_date && $model->end_date ? ['label' => 'Período', 'value' => $model->start_date->format('Y-m-d').' a '.$model->end_date->format('Y-m-d')] : null,
                ]));
                break;

            case 'deduction':
                /** @var Deduction $model */
                $model->loadMissing('employee');
                $title = 'Dedução / Adiantamento' . ($model->description ? " — {$model->description}" : '');
                $summary = array_values(array_filter([
                    $model->employee ? ['label' => 'Colaborador', 'value' => $model->employee->full_name] : null,
                    isset($model->amount) ? ['label' => 'Montante', 'value' => number_format((float) $model->amount, 2, ',', '.')] : null,
                ]));
                break;

            case 'payroll_period':
                /** @var PayrollPeriod $model */
                $title = 'Folha de Pagamento — ' . ($model->name ?: ($model->year.'-'.str_pad((string) $model->month, 2, '0', STR_PAD_LEFT)));
                $summary = array_values(array_filter([
                    ['label' => 'Período', 'value' => ($model->year ?? '').'-'.str_pad((string) ($model->month ?? ''), 2, '0', STR_PAD_LEFT)],
                    $model->status ? ['label' => 'Estado', 'value' => (string) $model->status] : null,
                    isset($model->total_net) ? ['label' => 'Total Líquido', 'value' => number_format((float) $model->total_net, 2, ',', '.')] : null,
                ]));
                break;

            default:
                $title = class_basename($model) . ' #' . $model->getKey();
                $summary = [
                    ['label' => 'Referência', 'value' => $title],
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
}
