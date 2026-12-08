import { lazy, Suspense } from 'react'
import { Routes, Route, Navigate } from 'react-router-dom'
import { AppLayout } from '@/components/layout/app-layout'
import { ProtectedRoute } from '@/components/layout/protected-route'
import { isPlatformAdmin, useAuthStore } from '@/stores/auth-store'
import { Loader2 } from 'lucide-react'

const LoginPage = lazy(() => import('@/features/auth/login-page').then((m) => ({ default: m.LoginPage })))
const PasswordResetPage = lazy(() => import('@/features/auth/password-reset-page').then((m) => ({ default: m.PasswordResetPage })))
const HrDashboardPage = lazy(() => import('@/features/dashboard/hr-dashboard-page').then((m) => ({ default: m.HrDashboardPage })))
const ManagerDashboardPage = lazy(() => import('@/features/dashboard/manager-dashboard-page').then((m) => ({ default: m.ManagerDashboardPage })))
const EmployeeDashboardPage = lazy(() => import('@/features/dashboard/employee-dashboard-page').then((m) => ({ default: m.EmployeeDashboardPage })))
const SuperAdminDashboardPage = lazy(() => import('@/features/dashboard/super-admin-dashboard-page').then((m) => ({ default: m.SuperAdminDashboardPage })))
const EmployeesPage = lazy(() => import('@/features/employees/employees-page').then((m) => ({ default: m.EmployeesPage })))
const EmployeeDetailPage = lazy(() => import('@/features/employees/employee-detail-page').then((m) => ({ default: m.EmployeeDetailPage })))
const EmployeeCreatePage = lazy(() => import('@/features/employees/employee-create-page').then((m) => ({ default: m.EmployeeCreatePage })))
const GeneralEducationsPage = lazy(() => import('@/features/employees/general-educations-page').then((m) => ({ default: m.GeneralEducationsPage })))
const OrganizationLayout = lazy(() => import('@/features/organization/organization-layout').then((m) => ({ default: m.OrganizationLayout })))
const DepartmentsPage = lazy(() => import('@/features/organization/departments-page').then((m) => ({ default: m.DepartmentsPage })))
const PositionsPage = lazy(() => import('@/features/organization/positions-page').then((m) => ({ default: m.PositionsPage })))
const BranchesPage = lazy(() => import('@/features/organization/branches-page').then((m) => ({ default: m.BranchesPage })))
const ExternalTeamPage = lazy(() => import('@/features/organization/external-team-page').then((m) => ({ default: m.ExternalTeamPage })))
const PayrollPeriodsPage = lazy(() => import('@/features/payroll/payroll-periods-page').then((m) => ({ default: m.PayrollPeriodsPage })))
const PayrollPeriodDetailPage = lazy(() => import('@/features/payroll/payroll-period-detail-page').then((m) => ({ default: m.PayrollPeriodDetailPage })))
const PayslipsPage = lazy(() => import('@/features/payslips/payslips-page').then((m) => ({ default: m.PayslipsPage })))
const AttendancePage = lazy(() => import('@/features/attendance/attendance-page').then((m) => ({ default: m.AttendancePage })))
const LeavePage = lazy(() => import('@/features/leave/leave-page').then((m) => ({ default: m.LeavePage })))
const SchedulesPage = lazy(() => import('@/features/schedules/schedules-page').then((m) => ({ default: m.SchedulesPage })))
const SettingsPage = lazy(() => import('@/features/settings/settings-page').then((m) => ({ default: m.SettingsPage })))
const SalaryComponentRegulationsPage = lazy(() => import('@/features/settings/salary-component-regulations-page').then((m) => ({ default: m.SalaryComponentRegulationsPage })))
const PayrollTaxRulesPage = lazy(() => import('@/features/settings/payroll-tax-rules-page').then((m) => ({ default: m.PayrollTaxRulesPage })))
const EmailTemplatesPage = lazy(() => import('@/features/settings/email-templates-page').then((m) => ({ default: m.EmailTemplatesPage })))
const DocumentsPage = lazy(() => import('@/features/documents/documents-page').then((m) => ({ default: m.DocumentsPage })))
const NotificationsPage = lazy(() => import('@/features/notifications/notifications-page').then((m) => ({ default: m.NotificationsPage })))
const AuditPage = lazy(() => import('@/features/audit/audit-page').then((m) => ({ default: m.AuditPage })))
const ProfilePage = lazy(() => import('@/features/profile/profile-page').then((m) => ({ default: m.ProfilePage })))
const ReportsPage = lazy(() => import('@/features/reports/reports-page').then((m) => ({ default: m.ReportsPage })))
const RecruitmentPage = lazy(() => import('@/features/recruitment/recruitment-page').then((m) => ({ default: m.RecruitmentPage })))
const RecruitmentDetailPage = lazy(() => import('@/features/recruitment/recruitment-detail-page').then((m) => ({ default: m.RecruitmentDetailPage })))
const PerformancePage = lazy(() => import('@/features/performance/performance-page').then((m) => ({ default: m.PerformancePage })))
const OnboardingPage = lazy(() => import('@/features/onboarding/onboarding-page').then((m) => ({ default: m.OnboardingPage })))
const TrainingCatalogPage = lazy(() => import('@/features/training/training-catalog-page').then((m) => ({ default: m.TrainingCatalogPage })))
const BenefitsPage = lazy(() => import('@/features/benefits/benefits-page').then((m) => ({ default: m.BenefitsPage })))
const DeductionsPage = lazy(() => import('@/features/deductions/deductions-page').then((m) => ({ default: m.DeductionsPage })))
const PlaceholderPage = lazy(() => import('@/features/shared/placeholder-page').then((m) => ({ default: m.PlaceholderPage })))
const SuperAdminPage = lazy(() => import('@/features/admin/super-admin-page').then((m) => ({ default: m.SuperAdminPage })))
const CompanyDetailPage = lazy(() => import('@/features/admin/company-detail-page').then((m) => ({ default: m.CompanyDetailPage })))
const PortfolioPage = lazy(() => import('@/features/saas/portfolio-page').then((m) => ({ default: m.PortfolioPage })))
const BillingPage = lazy(() => import('@/features/saas/billing-page').then((m) => ({ default: m.BillingPage })))
const TeamPage = lazy(() => import('@/features/saas/team-page').then((m) => ({ default: m.TeamPage })))
const AcceptInvitationPage = lazy(() => import('@/features/saas/accept-invitation-page').then((m) => ({ default: m.AcceptInvitationPage })))
const ChatPage = lazy(() => import('@/features/chat/chat-page').then((m) => ({ default: m.ChatPage })))

function PageLoader() {
  return (
    <div className="flex h-full items-center justify-center p-20">
      <Loader2 className="h-6 w-6 animate-spin text-muted-foreground" />
    </div>
  )
}

function DashboardRouter() {
  const user = useAuthStore((s) => s.user)
  const isSuperAdmin = isPlatformAdmin(user)
  const selectedTenantId = localStorage.getItem('hrms_selected_tenant') ?? (user?.tenant?.id ? String(user.tenant.id) : '')
  const showPlatformDashboard = isSuperAdmin && !selectedTenantId
  return (
    <Routes>
      <Route path="superadmin" element={<SuperAdminDashboardPage />} />
      <Route path="hr" element={<HrDashboardPage />} />
      <Route path="manager" element={<ManagerDashboardPage />} />
      <Route path="employee" element={<EmployeeDashboardPage />} />
      <Route index element={showPlatformDashboard ? <SuperAdminDashboardPage /> : <HrDashboardPage />} />
    </Routes>
  )
}

function TenantRoute({ children }: { children: React.ReactNode }) {
  const user = useAuthStore((s) => s.user)
  const isSuperAdmin = isPlatformAdmin(user)
  const hasTenantContext = localStorage.getItem('hrms_selected_tenant') || user?.tenant?.id
  if (isSuperAdmin && !hasTenantContext) {
    return <Navigate to="/admin/tenants" replace />
  }
  return <>{children}</>
}

function SuperAdminRoute({ children }: { children: React.ReactNode }) {
  const user = useAuthStore((s) => s.user)
  const isSuperAdmin = isPlatformAdmin(user)
  if (!isSuperAdmin) {
    return <Navigate to="/dashboard" replace />
  }
  return <>{children}</>
}

export function AppRouter() {
  return (
    <Suspense fallback={<PageLoader />}>
      <Routes>
        <Route path="/login" element={<LoginPage />} />
        <Route path="/forgot-password" element={<PasswordResetPage />} />
        <Route path="/accept-invitation" element={<AcceptInvitationPage />} />
        <Route
          element={
            <ProtectedRoute>
              <AppLayout />
            </ProtectedRoute>
          }
        >
          <Route path="/" element={<Navigate to="/dashboard" replace />} />
          <Route path="/dashboard/*" element={<DashboardRouter />} />

          {/* Rotas restritas para contexto de Tenant (Super Admin não pode aceder) */}
          <Route path="/employees" element={<TenantRoute><EmployeesPage /></TenantRoute>} />
          <Route path="/employees/new" element={<TenantRoute><EmployeeCreatePage /></TenantRoute>} />
          <Route path="/employees/:id" element={<TenantRoute><EmployeeDetailPage /></TenantRoute>} />
          <Route path="/educations" element={<TenantRoute><GeneralEducationsPage /></TenantRoute>} />

          <Route path="/organization" element={<TenantRoute><OrganizationLayout /></TenantRoute>}>
            <Route index element={<DepartmentsPage />} />
            <Route path="positions" element={<PositionsPage />} />
            <Route path="branches" element={<BranchesPage />} />
            <Route path="external-access" element={<ExternalTeamPage />} />
          </Route>

          <Route path="/attendance" element={<TenantRoute><AttendancePage /></TenantRoute>} />
          <Route path="/leave" element={<TenantRoute><LeavePage /></TenantRoute>} />
          <Route path="/schedules" element={<TenantRoute><SchedulesPage /></TenantRoute>} />
          <Route path="/payroll" element={<TenantRoute><PayrollPeriodsPage /></TenantRoute>} />
          <Route path="/payroll/:id" element={<TenantRoute><PayrollPeriodDetailPage /></TenantRoute>} />
          <Route path="/my-payslips" element={<TenantRoute><PayslipsPage /></TenantRoute>} />
          <Route path="/documents" element={<TenantRoute><DocumentsPage /></TenantRoute>} />
          <Route path="/recruitment" element={<TenantRoute><RecruitmentPage /></TenantRoute>} />
          <Route path="/recruitment/:id" element={<TenantRoute><RecruitmentDetailPage /></TenantRoute>} />
          <Route path="/performance" element={<TenantRoute><PerformancePage /></TenantRoute>} />
          <Route path="/training" element={<TenantRoute><OnboardingPage /></TenantRoute>} />
          <Route path="/trainings" element={<TenantRoute><TrainingCatalogPage /></TenantRoute>} />
          <Route path="/benefits" element={<TenantRoute><BenefitsPage /></TenantRoute>} />
          <Route path="/deductions" element={<TenantRoute><DeductionsPage /></TenantRoute>} />
          <Route path="/reports" element={<TenantRoute><ReportsPage /></TenantRoute>} />
          <Route path="/settings" element={<SettingsPage />} />
          <Route path="/settings/billing" element={<TenantRoute><BillingPage /></TenantRoute>} />
          <Route path="/settings/team" element={<TenantRoute><TeamPage /></TenantRoute>} />
          <Route path="/portfolio" element={<TenantRoute><PortfolioPage /></TenantRoute>} />
          <Route path="/settings/payroll-components" element={<SalaryComponentRegulationsPage />} />
          <Route path="/settings/payroll-tax-rules" element={<PayrollTaxRulesPage />} />
          <Route path="/email-templates" element={<TenantRoute><EmailTemplatesPage /></TenantRoute>} />

          {/* Rotas partilhadas */}
          <Route path="/chat" element={<TenantRoute><ChatPage /></TenantRoute>} />
          <Route path="/notifications" element={<NotificationsPage />} />
          <Route path="/audits" element={<AuditPage />} />
          <Route path="/profile" element={<ProfilePage />} />

          {/* Rota exclusiva do Super Admin */}
          <Route path="/admin/tenants" element={<SuperAdminRoute><SuperAdminPage /></SuperAdminRoute>} />
          <Route path="/admin/tenants/:id" element={<SuperAdminRoute><CompanyDetailPage /></SuperAdminRoute>} />
        </Route>
        <Route path="*" element={<Navigate to="/dashboard" replace />} />
      </Routes>
    </Suspense>
  )
}
