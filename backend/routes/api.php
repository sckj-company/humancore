<?php

use App\Http\Controllers\Api\V1\Admin\CompanyPayrollReportController;
use App\Http\Controllers\Api\V1\Admin\ExecutiveDashboardController;
use App\Http\Controllers\Api\V1\Admin\PlanController;
use App\Http\Controllers\Api\V1\Admin\PlatformBillingController;
use App\Http\Controllers\Api\V1\Admin\SuperAdminController;
use App\Http\Controllers\Api\V1\Admin\TenantEmployeeReconciliationController;
use App\Http\Controllers\Api\V1\Attendance\AttendanceController;
use App\Http\Controllers\Api\V1\Attendance\AttendanceQrController;
use App\Http\Controllers\Api\V1\Attendance\AttendanceReportController;
use App\Http\Controllers\Api\V1\Audit\AuditController;
use App\Http\Controllers\Api\V1\Auth\AuthController;
use App\Http\Controllers\Api\V1\Auth\PasswordResetController;
use App\Http\Controllers\Api\V1\Chat\ChatController;
use App\Http\Controllers\Api\V1\Compensation\BenefitController;
use App\Http\Controllers\Api\V1\Compensation\BonusController;
use App\Http\Controllers\Api\V1\Compensation\DeductionController;
use App\Http\Controllers\Api\V1\Contract\ContractController;
use App\Http\Controllers\Api\V1\Dashboard\DashboardController;
use App\Http\Controllers\Api\V1\Document\EmployeeDocumentController;
use App\Http\Controllers\Api\V1\Employee\AssetCatalogController;
use App\Http\Controllers\Api\V1\Employee\EmployeeAssetController;
use App\Http\Controllers\Api\V1\Employee\EmployeeController;
use App\Http\Controllers\Api\V1\Employee\EmployeeEducationController;
use App\Http\Controllers\Api\V1\Employee\EmployeeIdentityOcrController;
use App\Http\Controllers\Api\V1\Import\AttendanceContextImportController;
use App\Http\Controllers\Api\V1\Import\EmployeeImportController;
use App\Http\Controllers\Api\V1\Integration\BiometricDeviceController;
use App\Http\Controllers\Api\V1\Integration\BiometricIntegrationController;
use App\Http\Controllers\Api\V1\Integration\DeliUploadController;
use App\Http\Controllers\Api\V1\Leave\LeaveController;
use App\Http\Controllers\Api\V1\Notification\NotificationController;
use App\Http\Controllers\Api\V1\Onboarding\OnboardingTaskController;
use App\Http\Controllers\Api\V1\Onboarding\OnboardingTemplateController;
use App\Http\Controllers\Api\V1\Organization\BranchController;
use App\Http\Controllers\Api\V1\Organization\CompanyInternalRegulationController;
use App\Http\Controllers\Api\V1\Organization\DepartmentController;
use App\Http\Controllers\Api\V1\Organization\DepartmentPermissionController;
use App\Http\Controllers\Api\V1\Organization\ExternalTeamPermissionController;
use App\Http\Controllers\Api\V1\Organization\PositionController;
use App\Http\Controllers\Api\V1\Payroll\EmployeePayrollSettingsController;
use App\Http\Controllers\Api\V1\Payroll\EmployeeSalaryConfigurationController;
use App\Http\Controllers\Api\V1\Payroll\MyPayslipsController;
use App\Http\Controllers\Api\V1\Payroll\PayrollController;
use App\Http\Controllers\Api\V1\Payroll\PayrollInssRuleController;
use App\Http\Controllers\Api\V1\Payroll\PayrollIrtTableController;
use App\Http\Controllers\Api\V1\Payroll\PayrollPeriodReportController;
use App\Http\Controllers\Api\V1\Payroll\PayslipController;
use App\Http\Controllers\Api\V1\Payroll\SalaryComponentRegulationController;
use App\Http\Controllers\Api\V1\Performance\CaminhamosJuntosController;
use App\Http\Controllers\Api\V1\Performance\PerformanceEvaluationController;
use App\Http\Controllers\Api\V1\Recruitment\CandidateController;
use App\Http\Controllers\Api\V1\Recruitment\JobOpeningController;
use App\Http\Controllers\Api\V1\Report\ReportController;
use App\Http\Controllers\Api\V1\SaaS\CompanyBillingController;
use App\Http\Controllers\Api\V1\SaaS\PortfolioController;
use App\Http\Controllers\Api\V1\SaaS\TeamController;
use App\Http\Controllers\Api\V1\Schedule\EmployeeScheduleController;
use App\Http\Controllers\Api\V1\Schedule\HolidayController;
use App\Http\Controllers\Api\V1\Schedule\ShiftController;
use App\Http\Controllers\Api\V1\Schedule\WorkdaySwapRequestController;
use App\Http\Controllers\Api\V1\Search\GlobalSearchController;
use App\Http\Controllers\Api\V1\Setting\EmailTemplateController;
use App\Http\Controllers\Api\V1\Setting\SettingController;
use App\Http\Controllers\Api\V1\Signature\SignatureRequestController;
use App\Http\Controllers\Api\V1\Tenant\TenantController;
use App\Http\Controllers\Api\V1\Training\TrainingController;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->group(function () {
    // Rotas públicas
    Route::post('auth/login', [AuthController::class, 'login'])->middleware('throttle:login');
    Route::post('auth/password-reset/request', [PasswordResetController::class, 'requestCode'])->middleware('throttle:password-reset-request');
    Route::post('auth/password-reset/verify', [PasswordResetController::class, 'verifyCode'])->middleware('throttle:password-reset');
    Route::post('auth/password-reset/reset', [PasswordResetController::class, 'resetPassword'])->middleware('throttle:password-reset');
    Route::get('invitations/{token}', [TeamController::class, 'showPublicInvitation']);
    Route::post('invitations/{token}/accept', [TeamController::class, 'acceptPublicInvitation']);
    Route::post('integrations/deli/upload/{token}', [DeliUploadController::class, 'upload']);
    Route::get('public/sign/{token}', [SignatureRequestController::class, 'showPublic'])->middleware('throttle:60,1');
    Route::post('public/sign/{token}', [SignatureRequestController::class, 'submitPublic'])->middleware('throttle:30,1');

    // Rotas autenticadas (acessíveis mesmo se subscrição estiver suspensa para permitir pagamento/consulta)
    Route::middleware(['auth:sanctum', 'tenant'])->group(function () {
        Route::post('auth/logout', [AuthController::class, 'logout']);
        Route::get('auth/me', [AuthController::class, 'me']);
        Route::get('auth/switchable-users', [AuthController::class, 'switchableUsers']);
        Route::post('auth/impersonate/{user}', [AuthController::class, 'impersonate']);
        Route::put('auth/profile', [AuthController::class, 'updateProfile']);
        Route::put('auth/password', [AuthController::class, 'updatePassword']);
        Route::post('auth/avatar', [AuthController::class, 'uploadAvatar']);

        // Empresa / subscrição / faturação própria
        Route::get('company', [TenantController::class, 'current']);
        Route::put('company', [TenantController::class, 'updateCurrent']);
        Route::post('company/logo', [TenantController::class, 'uploadCurrentLogo']);
        Route::get('companies/accessible', [TenantController::class, 'accessible']);
        Route::get('company/subscription', [CompanyBillingController::class, 'subscription']);
        Route::get('company/billing/invoices', [CompanyBillingController::class, 'invoices']);
        Route::post('company/billing/invoices/{invoice}/payments', [CompanyBillingController::class, 'submitPayment']);
        Route::get('company/billing/payments/{payment}/proof', [CompanyBillingController::class, 'downloadProof']);

        // Notificações
        Route::get('notifications', [NotificationController::class, 'index']);
        Route::get('notifications/unread-count', [NotificationController::class, 'unreadCount']);
        Route::post('notifications/read-all', [NotificationController::class, 'markAllRead']);
        Route::post('notifications/{notification}/read', [NotificationController::class, 'markRead']);

        // Assinatura digital via QR Code / Telemóvel
        Route::get('signatures', [SignatureRequestController::class, 'index']);
        Route::get('signatures/saved', [SignatureRequestController::class, 'saved']);
        Route::post('signatures/reuse', [SignatureRequestController::class, 'reuse']);
        Route::post('signatures', [SignatureRequestController::class, 'store']);
        Route::get('signatures/{uuid}', [SignatureRequestController::class, 'show']);
        Route::delete('signatures/{uuid}', [SignatureRequestController::class, 'destroy']);

        // Chat em tempo real
        Route::prefix('chat')->group(function () {
            Route::get('colleagues', [ChatController::class, 'colleagues']);
            Route::get('unread-count', [ChatController::class, 'unreadCount']);
            Route::get('sync', [ChatController::class, 'sync']);
            Route::get('conversations', [ChatController::class, 'index']);
            Route::post('conversations', [ChatController::class, 'store']);
            Route::post('conversations/contextual', [ChatController::class, 'openContextual']);
            Route::get('conversations/{conversation}', [ChatController::class, 'show']);
            Route::patch('conversations/{conversation}', [ChatController::class, 'update']);
            Route::get('conversations/{conversation}/messages', [ChatController::class, 'messages']);
            Route::post('conversations/{conversation}/messages', [ChatController::class, 'sendMessage']);
            Route::post('conversations/{conversation}/read', [ChatController::class, 'markAsRead']);
            Route::post('conversations/{conversation}/participants', [ChatController::class, 'addParticipants']);
            Route::delete('conversations/{conversation}/participants/{user}', [ChatController::class, 'removeParticipant']);
            Route::get('attachments/{attachment}/download', [ChatController::class, 'downloadAttachment']);
            Route::get('attachments/{attachment}/preview', [ChatController::class, 'previewAttachment']);
        });

        // Super Admin — gestão global da plataforma
        Route::prefix('superadmin')->group(function () {
            Route::get('dashboard', [SuperAdminController::class, 'dashboard']);
            Route::get('executive-dashboard', [ExecutiveDashboardController::class, 'index']);
            Route::get('executive-dashboard/companies/{tenant}', [ExecutiveDashboardController::class, 'company']);
            Route::get('tenants', [SuperAdminController::class, 'tenants']);
            Route::post('tenants', [SuperAdminController::class, 'storeTenant']);
            Route::post('tenants/export.pdf', [SuperAdminController::class, 'exportTenantsPdf']);
            Route::get('tenants/{tenant}', [SuperAdminController::class, 'showTenant']);
            Route::put('tenants/{tenant}', [SuperAdminController::class, 'updateTenant']);
            Route::post('tenants/{tenant}/logo', [SuperAdminController::class, 'uploadTenantLogo']);
            Route::delete('tenants/{tenant}', [SuperAdminController::class, 'destroyTenant']);
            Route::get('tenants/{tenant}/subscription', [PlanController::class, 'tenantSubscription']);
            Route::put('tenants/{tenant}/subscription', [PlanController::class, 'updateTenantSubscription']);
            Route::post('tenants/{tenant}/invoices', [PlatformBillingController::class, 'generateInvoice']);
            Route::post('tenants/{tenant}/employees/reconciliation/preview', [TenantEmployeeReconciliationController::class, 'preview']);
            Route::post('tenants/{tenant}/employees/reconciliation/apply', [TenantEmployeeReconciliationController::class, 'apply']);
            Route::post('employees/reconciliation/batch-preview', [TenantEmployeeReconciliationController::class, 'batchPreview']);
            Route::post('employees/reconciliation/batch-apply', [TenantEmployeeReconciliationController::class, 'batchApply']);

            // Planos customizados
            Route::get('plans/catalog', [PlanController::class, 'catalog']);
            Route::get('plans', [PlanController::class, 'index']);
            Route::post('plans', [PlanController::class, 'store']);
            Route::get('plans/{plan}', [PlanController::class, 'show']);
            Route::put('plans/{plan}', [PlanController::class, 'update']);
            Route::post('plans/{plan}/duplicate', [PlanController::class, 'duplicate']);
            Route::delete('plans/{plan}', [PlanController::class, 'destroy']);
            Route::post('plans/{plan}/assign-tenants', [PlanController::class, 'assignToTenants']);

            // Relações entre empresas (Gestoras <-> Geridas)
            Route::get('relationships', [SuperAdminController::class, 'relationships']);
            Route::post('relationships', [SuperAdminController::class, 'attachRelationship']);
            Route::delete('relationships/{relationship}', [SuperAdminController::class, 'revokeRelationship']);

            // Faturação & Pagamentos da Plataforma
            Route::get('billing/invoices', [PlatformBillingController::class, 'invoices']);
            Route::get('billing/payments', [PlatformBillingController::class, 'payments']);
            Route::post('billing/payments/{payment}/approve', [PlatformBillingController::class, 'approvePayment']);
            Route::post('billing/payments/{payment}/reject', [PlatformBillingController::class, 'rejectPayment']);
            Route::get('billing/payments/{payment}/proof', [PlatformBillingController::class, 'downloadProof']);
            Route::post('billing/process-lifecycle', [PlatformBillingController::class, 'runLifecycle']);

            // Permissões, utilizadores e super-admins
            Route::get('tenant-permissions', [SuperAdminController::class, 'tenantPermissions']);
            Route::get('permission-groups', [SuperAdminController::class, 'permissionGroups']);
            Route::post('permission-groups', [SuperAdminController::class, 'storePermissionGroup']);
            Route::put('permission-groups/{group}', [SuperAdminController::class, 'updatePermissionGroup']);
            Route::delete('permission-groups/{group}', [SuperAdminController::class, 'destroyPermissionGroup']);
            Route::get('tenants/{tenant}/departments', [SuperAdminController::class, 'tenantDepartments']);
            Route::get('tenants/{tenant}/users', [SuperAdminController::class, 'listTenantUsers']);
            Route::post('tenants/{tenant}/users', [SuperAdminController::class, 'storeUser']);
            Route::put('tenants/{tenant}/users/{user}', [SuperAdminController::class, 'updateUser']);
            Route::delete('tenants/{tenant}/users/{user}', [SuperAdminController::class, 'destroyUser']);
            Route::put('users/{user}/password', [SuperAdminController::class, 'updateUserPassword']);
            Route::get('platform-users', [SuperAdminController::class, 'platformUsers']);
            Route::post('platform-users', [SuperAdminController::class, 'storePlatformUser']);
            Route::put('platform-users/{user}', [SuperAdminController::class, 'updatePlatformUser']);
            Route::delete('platform-users/{user}', [SuperAdminController::class, 'destroyPlatformUser']);

            // Relatórios, Dossiês Completos & Resumos Salariais Multi-empresa
            Route::get('payroll-reports/overview', [CompanyPayrollReportController::class, 'overview']);
            Route::get('payroll-reports/payroll-sheet-by-nif', [CompanyPayrollReportController::class, 'payrollSheetByNif']);
            Route::get('payroll-reports/period-documents-by-nif', [CompanyPayrollReportController::class, 'periodDocumentsByNif']);
            Route::get('payroll-reports/period-documents/{document}/download', [CompanyPayrollReportController::class, 'downloadPeriodDocument'])->whereNumber('document');
            Route::get('payroll-reports/tenants/{tenant}/payroll-sheet', [CompanyPayrollReportController::class, 'payrollSheet']);
            Route::get('payroll-reports/tenants/{tenant}/inspect', [CompanyPayrollReportController::class, 'inspectTenant']);
            Route::post('payroll-reports/tenants/{tenant}/dossier.pdf', [CompanyPayrollReportController::class, 'downloadCompanyDossier']);
            Route::get('payroll-reports/tenants/{tenant}/inss-map.pdf', [CompanyPayrollReportController::class, 'downloadCompanyInssMap']);
            Route::get('payroll-reports/tenants/{tenant}/irt-map.pdf', [CompanyPayrollReportController::class, 'downloadCompanyIrtMap']);
            Route::post('payroll-reports/bulk-singular.zip', [CompanyPayrollReportController::class, 'downloadBulkSingular']);
            Route::post('payroll-reports/general-summary.pdf', [CompanyPayrollReportController::class, 'downloadGeneralSummaryPdf']);
            Route::get('payroll-reports/inss-approval', [CompanyPayrollReportController::class, 'inssApproval']);
            Route::post('payroll-reports/inss-approval.pdf', [CompanyPayrollReportController::class, 'downloadInssApprovalPdf']);
            Route::put('payroll-reports/monthly-companies', [CompanyPayrollReportController::class, 'saveMonthlyCompanies']);
            Route::post('payroll-reports/monthly-companies.pdf', [CompanyPayrollReportController::class, 'downloadMonthlyCompaniesPdf']);
        });

        // Rotas operacionais protegidas pela subscrição ativa do tenant
        Route::middleware('subscription.active')->group(function () {
            // Dashboard
            Route::get('dashboard/hr', [DashboardController::class, 'hr']);
            Route::get('dashboard/manager', [DashboardController::class, 'manager']);
            Route::get('dashboard/employee', [DashboardController::class, 'employee']);

            // Pesquisa global
            Route::get('search', [GlobalSearchController::class, 'search']);

            // Gestão de equipa da empresa (Admin do tenant / Gestora)
            Route::prefix('team')->group(function () {
                Route::get('/', [TeamController::class, 'index']);
                Route::post('users', [TeamController::class, 'storeUser'])->middleware('plan.quota:max_users');
                Route::put('users/{user}', [TeamController::class, 'updateUser']);
                Route::post('invitations', [TeamController::class, 'invite'])->middleware('plan.quota:max_users');
                Route::delete('invitations/{invitation}', [TeamController::class, 'cancelInvitation']);
                Route::post('permission-groups', [TeamController::class, 'storePermissionGroup']);
                Route::delete('permission-groups/{group}', [TeamController::class, 'destroyPermissionGroup']);
            });

            // Carteira de Empresas Geridas (para Empresas Gestoras habilitadas pelo plano)
            Route::prefix('portfolio')->middleware('plan.feature:can_manage_other_tenants')->group(function () {
                Route::get('dashboard', [PortfolioController::class, 'dashboard']);
                Route::get('tenants', [PortfolioController::class, 'index']);
                Route::post('tenants', [PortfolioController::class, 'store']);
                Route::put('tenants/{managedTenant}', [PortfolioController::class, 'update']);
                Route::post('tenants/{managedTenant}/logo', [PortfolioController::class, 'uploadLogo']);
                Route::delete('tenants/{managedTenant}', [PortfolioController::class, 'revoke']);
                Route::get('tenants/{managedTenant}/team-access', [PortfolioController::class, 'teamAccesses']);
                Route::post('tenants/{managedTenant}/team-access', [PortfolioController::class, 'syncTeamAccess']);
            });

            // Estrutura organizacional
            Route::middleware('plan.feature:departments_positions')->group(function () {
                Route::get('departments/permissions-catalog', [DepartmentPermissionController::class, 'catalog']);
                Route::apiResource('departments', DepartmentController::class)->middleware('plan.quota:max_departments');
                Route::get('departments/{department}/employees', [DepartmentPermissionController::class, 'employees']);
                Route::post('departments/{department}/employees', [DepartmentPermissionController::class, 'addEmployees']);
                Route::delete('departments/{department}/employees/{employee}', [DepartmentPermissionController::class, 'removeEmployee']);
                Route::put('departments/{department}/permissions', [DepartmentPermissionController::class, 'updateDepartmentPermissions']);
                Route::post('departments/{department}/employees/permissions', [DepartmentPermissionController::class, 'assignEmployeePermissions']);
                Route::apiResource('positions', PositionController::class);
                Route::get('positions/{position}/employees', [PositionController::class, 'employees']);
                Route::post('positions/{position}/employees', [PositionController::class, 'addEmployees']);
                Route::delete('positions/{position}/employees/{employee}', [PositionController::class, 'removeEmployee']);
                Route::put('positions/{position}/permissions', [PositionController::class, 'updatePositionPermissions']);
                Route::post('positions/{position}/employees/permissions', [PositionController::class, 'assignEmployeePermissions']);
            });
            Route::get('organization/external-team', [ExternalTeamPermissionController::class, 'index']);
            Route::post('organization/external-team/permissions', [ExternalTeamPermissionController::class, 'updatePermissions']);
            Route::post('organization/external-team/platform-users', [ExternalTeamPermissionController::class, 'storePlatformUser']);
            Route::apiResource('branches', BranchController::class)
                ->middleware(['plan.feature:branches', 'plan.quota:max_branches']);
            Route::post('branches/{branch}/logo', [BranchController::class, 'uploadLogo'])
                ->middleware(['plan.feature:branches']);

            // Regulamento Interno da Empresa
            Route::get('company/internal-regulation', [CompanyInternalRegulationController::class, 'show']);
            Route::post('company/internal-regulation', [CompanyInternalRegulationController::class, 'store']);
            Route::get('company/internal-regulation/download', [CompanyInternalRegulationController::class, 'download']);
            Route::delete('company/internal-regulation', [CompanyInternalRegulationController::class, 'destroy']);

            // Funcionários
            Route::post('employees/ocr-id', EmployeeIdentityOcrController::class)
                ->middleware(['throttle:10,1', 'plan.feature:ocr_identity', 'plan.quota:max_ocr_requests_per_month']);
            Route::middleware('plan.feature:employees')->group(function () {
                Route::post('employees/reorder', [EmployeeController::class, 'reorder']);
                Route::apiResource('employees', EmployeeController::class)->middleware('plan.quota:max_employees');
                Route::patch('employees/{employee}/approval', [EmployeeController::class, 'updateApproval'])
                    ->middleware('plan.feature:employee_approvals');
                Route::patch('employees/{employee}/reactivate', [EmployeeController::class, 'reactivate']);
                Route::patch('employees/{employee}/listing-visibility', [EmployeeController::class, 'toggleListingVisibility']);
                Route::patch('employees/{employee}/rent', [EmployeeController::class, 'toggleRent']);
                Route::get('employees/{employee}/contracts', [EmployeeController::class, 'contracts']);
                Route::get('employees/{employee}/timeline', [EmployeeController::class, 'timeline']);
                Route::post('employees/{employee}/contracts', [EmployeeController::class, 'storeContract']);

                // Catálogo de Artigos / Bens & Activos atribuídos aos funcionários
                Route::get('asset-catalog', [AssetCatalogController::class, 'index']);
                Route::get('asset-catalog/vehicle-regulation-template.pdf', [AssetCatalogController::class, 'vehicleRegulationTemplatePdf']);
                Route::post('asset-catalog/ocr-vehicle-title', [AssetCatalogController::class, 'ocrVehicleTitle'])
                    ->middleware(['throttle:15,1']);
                Route::post('asset-catalog', [AssetCatalogController::class, 'store']);
                Route::get('asset-catalog/{catalogItem}/vehicle-regulation.pdf', [AssetCatalogController::class, 'vehicleRegulationPdf']);
                Route::get('asset-catalog/{catalogItem}/title-document', [AssetCatalogController::class, 'downloadTitleDocument']);
                Route::post('asset-catalog/{catalogItem}', [AssetCatalogController::class, 'update']);
                Route::put('asset-catalog/{catalogItem}', [AssetCatalogController::class, 'update']);
                Route::delete('asset-catalog/{catalogItem}', [AssetCatalogController::class, 'destroy']);

                Route::get('assets', [EmployeeAssetController::class, 'indexGeneral']);
                Route::post('assets', [EmployeeAssetController::class, 'storeGeneral']);
                Route::post('assets/report.pdf', [EmployeeAssetController::class, 'reportPdf']);
                Route::post('assets/receipt.pdf', [EmployeeAssetController::class, 'receiptPdfBatch']);
                Route::get('assets/{asset}/receipt.pdf', [EmployeeAssetController::class, 'receiptPdfGeneral']);
                Route::post('assets/{asset}/signed-document', [EmployeeAssetController::class, 'uploadSignedDocumentGeneral']);
                Route::get('assets/{asset}/signed-document', [EmployeeAssetController::class, 'downloadSignedDocumentGeneral']);
                Route::put('assets/{asset}', [EmployeeAssetController::class, 'updateGeneral']);
                Route::delete('assets/{asset}', [EmployeeAssetController::class, 'destroyGeneral']);
                Route::get('employees/{employee}/assets', [EmployeeAssetController::class, 'index']);
                Route::post('employees/{employee}/assets', [EmployeeAssetController::class, 'store']);
                Route::post('employees/{employee}/assets/receipt.pdf', [EmployeeAssetController::class, 'receiptPdfForEmployee']);
                Route::get('employees/{employee}/assets/{asset}/receipt.pdf', [EmployeeAssetController::class, 'receiptPdf']);
                Route::post('employees/{employee}/assets/{asset}/signed-document', [EmployeeAssetController::class, 'uploadSignedDocument']);
                Route::get('employees/{employee}/assets/{asset}/signed-document', [EmployeeAssetController::class, 'downloadSignedDocument']);
                Route::put('employees/{employee}/assets/{asset}', [EmployeeAssetController::class, 'update']);
                Route::delete('employees/{employee}/assets/{asset}', [EmployeeAssetController::class, 'destroy']);

                // Contratos & Rescisão Contratual
                Route::get('contracts/template.pdf', [ContractController::class, 'templatePdf']);
                Route::apiResource('contracts', ContractController::class);
                Route::get('contracts/{contract}/versions', [ContractController::class, 'versions']);
                Route::post('contracts/{contract}/versions/{version}/restore', [ContractController::class, 'restoreVersion']);
                Route::get('contracts/{contract}/contract.pdf', [ContractController::class, 'contractPdf']);
                Route::post('contracts/report.pdf', [ContractController::class, 'reportPdf']);
                Route::post('contracts/{contract}/homologate', [ContractController::class, 'homologate']);
                Route::post('contracts/{contract}/deactivate', [ContractController::class, 'deactivate']);
                Route::post('contracts/{contract}/termination-preview', [ContractController::class, 'terminationPreview']);
                Route::post('contracts/{contract}/terminate', [ContractController::class, 'terminate']);
                Route::get('contracts/{contract}/termination.pdf', [ContractController::class, 'terminationPdf']);
                Route::post('contracts/{contract}/termination-document', [ContractController::class, 'uploadTerminationDocument']);
                Route::get('contracts/{contract}/termination-document', [ContractController::class, 'downloadTerminationDocument']);
            });

            // Educação / Advertências
            Route::middleware('plan.feature:employee_educations')->group(function () {
                Route::get('employees/{employee}/educations', [EmployeeEducationController::class, 'index']);
                Route::post('employees/{employee}/educations', [EmployeeEducationController::class, 'store']);
                Route::put('employees/{employee}/educations/{education}', [EmployeeEducationController::class, 'update']);
                Route::delete('employees/{employee}/educations/{education}', [EmployeeEducationController::class, 'destroy']);
                Route::get('employees/{employee}/educations/{education}/receipt.pdf', [EmployeeEducationController::class, 'receiptPdf']);
                Route::post('employees/{employee}/educations/{education}/document', [EmployeeEducationController::class, 'uploadDocument']);
                Route::post('employees/{employee}/educations/{education}/signed-document', [EmployeeEducationController::class, 'uploadSignedDocument']);
                Route::get('employees/{employee}/educations/{education}/documents/{kind}', [EmployeeEducationController::class, 'downloadDocument'])->whereIn('kind', ['attachment', 'signed']);

                Route::get('educations', [EmployeeEducationController::class, 'indexGeneral']);
                Route::post('educations', [EmployeeEducationController::class, 'storeGeneral']);
                Route::post('educations/report.pdf', [EmployeeEducationController::class, 'reportPdfGeneral']);
                Route::put('educations/{education}', [EmployeeEducationController::class, 'updateGeneral']);
                Route::delete('educations/{education}', [EmployeeEducationController::class, 'destroyGeneral']);
                Route::get('educations/{education}/receipt.pdf', [EmployeeEducationController::class, 'receiptPdfGeneral']);
                Route::post('educations/{education}/document', [EmployeeEducationController::class, 'uploadDocumentGeneral']);
                Route::post('educations/{education}/signed-document', [EmployeeEducationController::class, 'uploadSignedDocumentGeneral']);
                Route::get('educations/{education}/documents/{kind}', [EmployeeEducationController::class, 'downloadDocumentGeneral'])->whereIn('kind', ['attachment', 'signed']);
            });

            // Importação Excel
            Route::middleware('plan.feature:excel_import')->group(function () {
                Route::post('imports/employees/preview', [EmployeeImportController::class, 'preview']);
                Route::post('imports/employees/process', [EmployeeImportController::class, 'process']);
                Route::get('imports/employees/template', [EmployeeImportController::class, 'downloadTemplate']);
            });

            // Payroll
            Route::middleware('plan.feature:payroll')->group(function () {
                Route::get('payroll/periods', [PayrollController::class, 'index']);
                Route::get('payroll/inss-overview', [PayrollController::class, 'inssOverview']);
                Route::post('payroll/inss-compare', [PayrollController::class, 'inssCompare']);
                Route::get('payroll/inss-compare.pdf', [PayrollController::class, 'inssComparisonPdf']);
                Route::post('payroll/periods', [PayrollController::class, 'store']);
                Route::post('payroll/periods/{period}/duplicate', [PayrollController::class, 'duplicate']);
                Route::get('payroll/periods/{period}', [PayrollController::class, 'show']);
                Route::delete('payroll/periods/{period}', [PayrollController::class, 'destroy']);
                Route::post('payroll/periods/{period}/process', [PayrollController::class, 'process']);
                Route::post('payroll/periods/{period}/recalculate', [PayrollController::class, 'recalculate']);
                Route::delete('payroll/periods/{period}/records/{record}', [PayrollController::class, 'destroyRecord']);
                Route::post('payroll/periods/{period}/records/bulk-delete', [PayrollController::class, 'bulkDestroyRecords']);
                Route::post('payroll/periods/{period}/records/reorder', [PayrollController::class, 'reorderRecords']);
                Route::get('payroll/periods/{period}/progress', [PayrollController::class, 'progress']);
                Route::get('payroll/periods/{period}/processable-employees', [PayrollController::class, 'processableEmployees']);
                Route::get('payroll/periods/{period}/validations', [PayrollController::class, 'validations']);
                Route::post('payroll/periods/{period}/submit', [PayrollController::class, 'submit']);
                Route::post('payroll/periods/{period}/approve', [PayrollController::class, 'approve']);
                Route::post('payroll/periods/{period}/reject', [PayrollController::class, 'reject']);
                Route::post('payroll/periods/{period}/close', [PayrollController::class, 'close']);
                Route::post('payroll/periods/{period}/reopen', [PayrollController::class, 'reopen']);
                Route::post('payroll/periods/{period}/pay', [PayrollController::class, 'pay']);
                Route::post('payroll/periods/{period}/mark-historical', [PayrollController::class, 'markHistorical']);
                Route::post('payroll/periods/{period}/attachment', [PayrollController::class, 'uploadAttachment']);
                Route::get('payroll/periods/{period}/attachment/download', [PayrollController::class, 'downloadAttachment']);
                Route::delete('payroll/periods/{period}/attachment', [PayrollController::class, 'deleteAttachment']);
                Route::get('payroll/periods/{period}/records', [PayrollController::class, 'records']);
                Route::get('payroll/periods/{period}/events', [PayrollController::class, 'events']);
                Route::get('payroll/periods/{period}/report', [PayrollPeriodReportController::class, 'show']);
                Route::put('payroll/periods/{period}/report', [PayrollPeriodReportController::class, 'upsert']);
                Route::post('payroll/periods/{period}/report/documents', [PayrollPeriodReportController::class, 'storeDocument']);
                Route::post('payroll/periods/{period}/report/documents/attach-system', [PayrollPeriodReportController::class, 'attachSystemDocument']);
                Route::patch('payroll/periods/{period}/report/documents/{document}', [PayrollPeriodReportController::class, 'updateDocument']);
                Route::get('payroll/periods/{period}/report/documents/{document}/download', [PayrollPeriodReportController::class, 'downloadDocument']);
                Route::delete('payroll/periods/{period}/report/documents/{document}', [PayrollPeriodReportController::class, 'destroyDocument']);
                Route::get('employees/{employee}/payroll-settings', [EmployeePayrollSettingsController::class, 'show']);
                Route::put('employees/{employee}/payroll-settings', [EmployeePayrollSettingsController::class, 'update']);
                Route::get('employees/{employee}/payroll-history', [EmployeePayrollSettingsController::class, 'history']);
                Route::get('employees/{employee}/salary-configurations', [EmployeeSalaryConfigurationController::class, 'index']);
                Route::post('employees/{employee}/salary-configurations', [EmployeeSalaryConfigurationController::class, 'store']);

                Route::middleware('plan.feature:salary_regulations')->group(function () {
                    Route::get('payroll/salary-components', [SalaryComponentRegulationController::class, 'components']);
                    Route::post('payroll/salary-components', [SalaryComponentRegulationController::class, 'storeComponent']);
                    Route::post('payroll/salary-component-regulations/initialize-angola', [SalaryComponentRegulationController::class, 'initializeAngolaDefaults']);
                    Route::get('payroll/salary-component-regulations', [SalaryComponentRegulationController::class, 'index']);
                    Route::post('payroll/salary-component-regulations', [SalaryComponentRegulationController::class, 'store']);
                    Route::put('payroll/salary-component-regulations/{regulation}', [SalaryComponentRegulationController::class, 'update']);
                    Route::post('payroll/salary-component-regulations/{regulation}/validate', [SalaryComponentRegulationController::class, 'validateRegulation']);
                    Route::post('payroll/salary-component-regulations/{regulation}/activate', [SalaryComponentRegulationController::class, 'activate']);
                    Route::delete('payroll/salary-component-regulations/{regulation}', [SalaryComponentRegulationController::class, 'destroy']);
                    Route::post('payroll/salary-component-regulations/{regulation}/revoke', [SalaryComponentRegulationController::class, 'revoke']);
                    Route::get('payroll/salary-component-regulations/{regulation}/document', [SalaryComponentRegulationController::class, 'downloadDocument']);
                });

                Route::middleware('plan.feature:payroll_inss_irt_custom')->group(function () {
                    Route::get('payroll/inss-rules', [PayrollInssRuleController::class, 'index']);
                    Route::post('payroll/inss-rules', [PayrollInssRuleController::class, 'store']);
                    Route::get('payroll/inss-rules/{rule}', [PayrollInssRuleController::class, 'show']);
                    Route::get('payroll/inss-rules/{rule}/document', [PayrollInssRuleController::class, 'downloadDocument']);
                    Route::put('payroll/inss-rules/{rule}', [PayrollInssRuleController::class, 'update']);
                    Route::post('payroll/inss-rules/{rule}/validate', [PayrollInssRuleController::class, 'validateRule']);
                    Route::post('payroll/inss-rules/{rule}/activate', [PayrollInssRuleController::class, 'activate']);
                    Route::post('payroll/inss-rules/{rule}/revoke', [PayrollInssRuleController::class, 'revoke']);
                    Route::post('payroll/inss-rules/{rule}/assign-tenants', [PayrollInssRuleController::class, 'assignToTenants']);
                    Route::delete('payroll/inss-rules/{rule}', [PayrollInssRuleController::class, 'destroy']);

                    Route::get('payroll/irt-tables', [PayrollIrtTableController::class, 'index']);
                    Route::post('payroll/irt-tables', [PayrollIrtTableController::class, 'store']);
                    Route::get('payroll/irt-tables/{irtTable}', [PayrollIrtTableController::class, 'show']);
                    Route::get('payroll/irt-tables/{irtTable}/document', [PayrollIrtTableController::class, 'downloadDocument']);
                    Route::put('payroll/irt-tables/{irtTable}', [PayrollIrtTableController::class, 'update']);
                    Route::post('payroll/irt-tables/{irtTable}/validate', [PayrollIrtTableController::class, 'validateTable']);
                    Route::post('payroll/irt-tables/{irtTable}/activate', [PayrollIrtTableController::class, 'activate']);
                    Route::post('payroll/irt-tables/{irtTable}/revoke', [PayrollIrtTableController::class, 'revoke']);
                    Route::post('payroll/irt-tables/{irtTable}/assign-tenants', [PayrollIrtTableController::class, 'assignToTenants']);
                    Route::delete('payroll/irt-tables/{irtTable}', [PayrollIrtTableController::class, 'destroy']);
                });

                Route::middleware('plan.feature:payslips_pdf')->group(function () {
                    Route::get('payroll/records/{record}/payslip', [PayslipController::class, 'show']);
                    Route::get('payroll/records/{record}/payslip.pdf', [PayslipController::class, 'download']);
                    Route::get('payroll/periods/{period}/payslip.pdf', [PayslipController::class, 'downloadPeriod']);
                    Route::get('payroll/periods/{period}/inss-map.pdf', [PayslipController::class, 'downloadInssMap']);
                    Route::get('payroll/periods/{period}/irt-map.pdf', [PayslipController::class, 'downloadIrtMap']);
                    Route::post('payroll/periods/{period}/payslips/bulk.pdf', [PayslipController::class, 'downloadBulk']);
                    Route::get('payroll/my-payslips', [MyPayslipsController::class, 'index']);
                });
            });

            // Presenças
            Route::middleware('plan.feature:attendance_manual')->group(function () {
                Route::post('attendance/toggle', [AttendanceController::class, 'toggle']);
                Route::post('attendance/manual', [AttendanceController::class, 'storeManual']);
                Route::get('attendance/today', [AttendanceController::class, 'today']);
                Route::get('attendance/my-history', [AttendanceController::class, 'myHistory']);
                Route::get('attendance/report', [AttendanceReportController::class, 'index']);
                Route::get('attendance/report.pdf', [AttendanceReportController::class, 'pdf']);
                Route::post('attendance/list-report.pdf', [AttendanceController::class, 'listReportPdf']);
                Route::get('attendance', [AttendanceController::class, 'index']);
                Route::put('attendance/{record}', [AttendanceController::class, 'update']);
                Route::delete('attendance/{record}', [AttendanceController::class, 'destroy']);
                Route::post('attendance/bulk-delete', [AttendanceController::class, 'bulkDestroy']);
                Route::post('attendance/{record}/justify', [AttendanceController::class, 'justify']);
                Route::get('attendance/{record}/late-declaration.pdf', [AttendanceController::class, 'downloadLateDeclarationPdf']);
                Route::post('attendance/{record}/late-declaration', [AttendanceController::class, 'uploadLateDeclaration']);

                // Importação contextual Excel — Atrasos e Faltas Injustificadas
                foreach (['lates', 'unjustified_absences'] as $importContext) {
                    Route::post("imports/attendance/{$importContext}/preview", [AttendanceContextImportController::class, 'preview'])
                        ->defaults('context', $importContext);
                    Route::post("imports/attendance/{$importContext}/process", [AttendanceContextImportController::class, 'process'])
                        ->defaults('context', $importContext);
                    Route::get("imports/attendance/{$importContext}/template", [AttendanceContextImportController::class, 'downloadTemplate'])
                        ->defaults('context', $importContext);
                }
            });

            // Presenças — QR Code
            Route::middleware('plan.feature:attendance_qr')->group(function () {
                Route::post('attendance/qr/issue', [AttendanceQrController::class, 'issue']);
                Route::post('attendance/qr/scan', [AttendanceQrController::class, 'scan']);
            });

            // Integração Biométrica
            Route::prefix('integrations/biometric')->middleware('plan.feature:biometric_integration')->group(function () {
                Route::get('employees', [BiometricIntegrationController::class, 'employees']);
                Route::post('employees/sync', [BiometricIntegrationController::class, 'syncEmployees']);
                Route::post('attendance', [BiometricIntegrationController::class, 'attendance']);
                Route::post('attendance/close-day', [BiometricIntegrationController::class, 'closeDay']);

                Route::get('devices', [BiometricDeviceController::class, 'index']);
                Route::post('devices', [BiometricDeviceController::class, 'store']);
                Route::get('devices/{device}', [BiometricDeviceController::class, 'show']);
                Route::put('devices/{device}', [BiometricDeviceController::class, 'update']);
                Route::delete('devices/{device}', [BiometricDeviceController::class, 'destroy']);
                Route::post('devices/{device}/provision', [BiometricDeviceController::class, 'provision']);
                Route::get('devices/{device}/status', [BiometricDeviceController::class, 'status']);
                Route::post('devices/{device}/pull', [BiometricDeviceController::class, 'pull']);
                Route::post('devices/{device}/sync-time', [BiometricDeviceController::class, 'syncTime']);
                Route::post('devices/{device}/sync-employees', [BiometricDeviceController::class, 'syncEmployees']);
                Route::get('devices/{device}/logs', [BiometricDeviceController::class, 'logs']);
            });

            // Recrutamento
            Route::middleware('plan.feature:recruitment')->group(function () {
                Route::apiResource('recruitment/jobs', JobOpeningController::class);
                Route::post('recruitment/jobs/{job}/publish', [JobOpeningController::class, 'publish']);
                Route::post('recruitment/jobs/{job}/close', [JobOpeningController::class, 'close']);
                Route::get('recruitment/jobs/{job}/candidates', [CandidateController::class, 'byJobOpening']);

                Route::apiResource('recruitment/candidates', CandidateController::class);
                Route::post('recruitment/candidates/{candidate}/move', [CandidateController::class, 'move']);
                Route::post('recruitment/candidates/{candidate}/hire', [CandidateController::class, 'hire']);
            });

            // Férias / Ausências
            Route::middleware('plan.feature:leave_management')->group(function () {
                Route::get('leave/types', [LeaveController::class, 'types']);
                Route::post('leave/types', [LeaveController::class, 'storeType']);
                Route::get('leave/policies', [LeaveController::class, 'policies']);
                Route::get('leave/balance', [LeaveController::class, 'balance']);
                Route::get('leave/my-requests', [LeaveController::class, 'myRequests']);
                Route::get('leave', [LeaveController::class, 'index']);
                Route::post('leave', [LeaveController::class, 'store']);
                Route::put('leave/{leave}', [LeaveController::class, 'update']);
                Route::delete('leave/{leave}', [LeaveController::class, 'destroy']);
                Route::post('leave/bulk-delete', [LeaveController::class, 'bulkDestroy']);
                Route::get('leave/{leave}/receipt.pdf', [LeaveController::class, 'receiptPdf']);
                Route::post('leave/receipt-preview.pdf', [LeaveController::class, 'receiptPreviewPdf']);
                Route::post('leave/report.pdf', [LeaveController::class, 'reportPdf']);
                Route::get('leave/{leave}/documents/{kind}', [LeaveController::class, 'downloadDocument'])->whereIn('kind', ['justification', 'signed']);
                Route::post('leave/{leave}/documents/{kind}', [LeaveController::class, 'uploadDocument'])->whereIn('kind', ['justification', 'signed']);
                Route::post('leave/{leave}/approve', [LeaveController::class, 'approve']);
                Route::post('leave/{leave}/reject', [LeaveController::class, 'reject']);
                Route::post('leave/{leave}/cancel', [LeaveController::class, 'cancel']);

                // Importação contextual Excel — Folgas e Férias
                foreach (['days_off', 'vacations'] as $importContext) {
                    Route::post("imports/attendance/{$importContext}/preview", [AttendanceContextImportController::class, 'preview'])
                        ->defaults('context', $importContext);
                    Route::post("imports/attendance/{$importContext}/process", [AttendanceContextImportController::class, 'process'])
                        ->defaults('context', $importContext);
                    Route::get("imports/attendance/{$importContext}/template", [AttendanceContextImportController::class, 'downloadTemplate'])
                        ->defaults('context', $importContext);
                }

                Route::get('leaves/types', [LeaveController::class, 'types']);
                Route::get('leaves/balance', [LeaveController::class, 'balance']);
                Route::get('leaves', [LeaveController::class, 'index']);
                Route::post('leaves', [LeaveController::class, 'store']);
                Route::put('leaves/{leave}', [LeaveController::class, 'update']);
                Route::get('leaves/{leave}/receipt.pdf', [LeaveController::class, 'receiptPdf']);
                Route::post('leaves/receipt-preview.pdf', [LeaveController::class, 'receiptPreviewPdf']);
                Route::post('leaves/report.pdf', [LeaveController::class, 'reportPdf']);
            });

            // Settings
            Route::get('settings', [SettingController::class, 'index']);
            Route::put('settings', [SettingController::class, 'update']);
            Route::put('settings/bulk', [SettingController::class, 'bulkUpdate']);

            // Documentos
            Route::middleware('plan.feature:documents_storage')->group(function () {
                Route::get('documents', [EmployeeDocumentController::class, 'index']);
                Route::post('documents', [EmployeeDocumentController::class, 'store'])->middleware('plan.quota:max_storage_mb');
                Route::post('documents/report.pdf', [EmployeeDocumentController::class, 'reportPdf']);
                Route::patch('documents/{document}/verify', [EmployeeDocumentController::class, 'toggleVerify']);
                Route::get('documents/{document}/preview', [EmployeeDocumentController::class, 'preview']);
                Route::get('documents/{document}/download', [EmployeeDocumentController::class, 'download']);
                Route::delete('documents/{document}', [EmployeeDocumentController::class, 'destroy']);
            });

            // Auditoria
            Route::middleware('plan.feature:audits')->group(function () {
                Route::get('audits', [AuditController::class, 'index']);
                Route::get('audits/{audit}', [AuditController::class, 'show']);
            });

            // Relatórios
            Route::middleware('plan.feature:reports_basic')->group(function () {
                Route::get('reports/headcount', [ReportController::class, 'headcount']);
                Route::get('reports/turnover', [ReportController::class, 'turnover']);
                Route::get('reports/payroll-summary', [ReportController::class, 'payrollSummary']);
                Route::get('reports/payroll-period-summary', [ReportController::class, 'payrollPeriodSummary']);
                Route::post('reports/payroll-period-summary.pdf', [ReportController::class, 'payrollPeriodSummaryPdf']);
                Route::get('reports/attendance-summary', [ReportController::class, 'attendanceSummary']);
                Route::get('reports/absenteeism', [ReportController::class, 'absenteeism']);
                Route::get('reports/cost', [ReportController::class, 'cost']);
                Route::get('reports/{type}/export', [ReportController::class, 'export'])
                    ->middleware('plan.feature:reports_advanced_export');
            });

            // Horários e Turnos
            Route::middleware('plan.feature:schedules_shifts')->group(function () {
                Route::apiResource('shifts', ShiftController::class);
                Route::post('employee-schedules/bulk-department', [EmployeeScheduleController::class, 'bulkByDepartment']);
                Route::post('employee-schedules/bulk-delete', [EmployeeScheduleController::class, 'bulkDestroy']);
                Route::apiResource('employee-schedules', EmployeeScheduleController::class);
                Route::post('employee-schedules/report.pdf', [EmployeeScheduleController::class, 'reportPdf']);
                Route::get('my-schedule', [EmployeeScheduleController::class, 'mySchedule']);
            });
            Route::middleware('plan.feature:leave_management')->group(function () {
                Route::get('workday-swaps', [WorkdaySwapRequestController::class, 'index']);
                Route::post('workday-swaps', [WorkdaySwapRequestController::class, 'store']);
                Route::post('workday-swaps/{swap}/approve', [WorkdaySwapRequestController::class, 'approve']);
                Route::post('workday-swaps/{swap}/reject', [WorkdaySwapRequestController::class, 'reject']);
                Route::delete('workday-swaps/{swap}', [WorkdaySwapRequestController::class, 'destroy']);
                Route::get('workday-swaps/{swap}/document.pdf', [WorkdaySwapRequestController::class, 'documentPdf']);
                Route::post('workday-swaps/{swap}/signed-document', [WorkdaySwapRequestController::class, 'uploadSignedDocument']);
                Route::get('workday-swaps/{swap}/signed-document', [WorkdaySwapRequestController::class, 'downloadSignedDocument']);
            });
            Route::apiResource('holidays', HolidayController::class)
                ->except(['show'])
                ->middleware('plan.feature:holidays');

            // Avaliação de Desempenho
            Route::middleware('plan.feature:performance')->group(function () {
                Route::get('performance/annual-summary', [PerformanceEvaluationController::class, 'annualSummary']);
                Route::get('performance/monthly-attendance-score', [PerformanceEvaluationController::class, 'monthlyAttendanceScore']);
                Route::post('performance/monthly-bulk', [PerformanceEvaluationController::class, 'monthlyBulk']);
                Route::post('performance/monthly-auto-generate', [PerformanceEvaluationController::class, 'autoGenerateMonthly']);
                Route::post('performance/bulk-update', [PerformanceEvaluationController::class, 'bulkUpdate']);
                Route::post('performance/bulk-submit', [PerformanceEvaluationController::class, 'bulkSubmit']);
                Route::post('performance/bulk-approve', [PerformanceEvaluationController::class, 'bulkApprove']);
                Route::post('performance/bulk-reject', [PerformanceEvaluationController::class, 'bulkReject']);
                Route::post('performance/bulk-delete', [PerformanceEvaluationController::class, 'bulkDelete']);
                Route::get('performance/report.pdf', [PerformanceEvaluationController::class, 'listPdf']);
                Route::post('performance/annual-bonus/calculate', [PerformanceEvaluationController::class, 'calculateAnnualBonus']);
                Route::post('performance/annual-bonus/{annualBonus}/approve', [PerformanceEvaluationController::class, 'approveAnnualBonus']);

                // Prémio Caminhamos Juntos
                Route::get('performance/caminhamos-juntos/overview', [CaminhamosJuntosController::class, 'overview']);
                Route::post('performance/caminhamos-juntos/enroll', [CaminhamosJuntosController::class, 'enroll']);
                Route::delete('performance/caminhamos-juntos/enroll/{employee}', [CaminhamosJuntosController::class, 'unenroll']);
                Route::post('performance/caminhamos-juntos/bulk-remove', [CaminhamosJuntosController::class, 'bulkRemove']);
                Route::post('performance/caminhamos-juntos/report.pdf', [CaminhamosJuntosController::class, 'reportPdf']);
                Route::patch('performance/caminhamos-juntos/employees/{employee}/entry-date', [CaminhamosJuntosController::class, 'updateEntryDate']);
                Route::get('performance/caminhamos-juntos/enroll/{employee}/pdf', [CaminhamosJuntosController::class, 'enrollmentPdf']);
                Route::post('performance/caminhamos-juntos/enroll/{employee}/signed-document', [CaminhamosJuntosController::class, 'uploadEnrollmentDocument']);
                Route::get('performance/caminhamos-juntos/enroll/{employee}/signed-document', [CaminhamosJuntosController::class, 'downloadEnrollmentDocument']);
                Route::post('performance/caminhamos-juntos/pre-evaluate', [CaminhamosJuntosController::class, 'preEvaluate']);
                Route::post('performance/caminhamos-juntos/{annualBonus}/director-review', [CaminhamosJuntosController::class, 'directorReview']);
                Route::post('performance/caminhamos-juntos/{annualBonus}/publish', [CaminhamosJuntosController::class, 'publish']);
                Route::post('performance/caminhamos-juntos/{annualBonus}/revoke', [CaminhamosJuntosController::class, 'revoke']);
                Route::post('performance/caminhamos-juntos/{annualBonus}/request-signature', [CaminhamosJuntosController::class, 'requestSignature']);
                Route::post('performance/caminhamos-juntos/{annualBonus}/pay', [CaminhamosJuntosController::class, 'pay']);
                Route::get('performance/loyalty-regulations', [CaminhamosJuntosController::class, 'regulationsIndex']);
                Route::post('performance/loyalty-regulations', [CaminhamosJuntosController::class, 'regulationsStore']);
                Route::put('performance/loyalty-regulations/{regulation}', [CaminhamosJuntosController::class, 'regulationsUpdate']);
                Route::post('performance/loyalty-regulations/{regulation}/publish', [CaminhamosJuntosController::class, 'regulationsPublish']);

                Route::apiResource('performance', PerformanceEvaluationController::class)
                    ->parameters(['performance' => 'evaluation']);
                Route::get('performance/{evaluation}/pdf', [PerformanceEvaluationController::class, 'pdf']);
                Route::post('performance/{evaluation}/approve', [PerformanceEvaluationController::class, 'approve']);
                Route::post('performance/{evaluation}/reject', [PerformanceEvaluationController::class, 'reject']);
            });

            // Onboarding
            Route::middleware('plan.feature:onboarding')->group(function () {
                Route::apiResource('onboarding/templates', OnboardingTemplateController::class);
                Route::post('onboarding/templates/{template}/assign', [OnboardingTemplateController::class, 'assign']);
                Route::apiResource('onboarding/tasks', OnboardingTaskController::class);
                Route::post('onboarding/tasks/{task}/complete', [OnboardingTaskController::class, 'complete']);
            });

            // Formação
            Route::middleware('plan.feature:trainings')->group(function () {
                Route::apiResource('trainings', TrainingController::class);
                Route::post('trainings/{training}/enroll', [TrainingController::class, 'enroll']);
                Route::post('trainings/assignments/{assignment}/complete', [TrainingController::class, 'complete']);
            });

            // Benefícios, Bónus e Descontos
            Route::apiResource('benefits', BenefitController::class)->middleware('plan.feature:benefits');
            Route::post('benefits/report.pdf', [BenefitController::class, 'reportPdf'])->middleware('plan.feature:benefits');
            Route::post('bonuses/department', [BonusController::class, 'storeDepartment']);
            Route::apiResource('bonuses', BonusController::class);
            Route::post('bonuses/report.pdf', [BonusController::class, 'reportPdf']);
            Route::get('bonuses/{bonus}/receipt.pdf', [BonusController::class, 'receiptPdf']);
            Route::middleware('plan.feature:deductions_installments')->group(function () {
                Route::post('deductions/department', [DeductionController::class, 'storeDepartment']);
                Route::apiResource('deductions', DeductionController::class);
                Route::post('deductions/report.pdf', [DeductionController::class, 'reportPdf']);
                Route::post('deductions/{deduction}/approve', [DeductionController::class, 'approve']);
                Route::post('deductions/{deduction}/cancel', [DeductionController::class, 'cancel']);
                Route::get('deductions/{deduction}/receipt.pdf', [DeductionController::class, 'receiptPdf']);
                Route::post('deductions/{deduction}/signed-document', [DeductionController::class, 'uploadSignedDocument']);
                Route::get('deductions/{deduction}/signed-document', [DeductionController::class, 'downloadSignedDocument']);
            });

            // Templates de Email
            Route::middleware('plan.feature:email_templates')->group(function () {
                Route::apiResource('email-templates', EmailTemplateController::class);
                Route::post('email-templates/{email_template}/preview', [EmailTemplateController::class, 'preview']);
            });
        });
    });
});
