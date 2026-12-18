import { lazy, Suspense } from 'react'
import { Link } from 'react-router-dom'
import { ExternalLink } from 'lucide-react'
import { Button } from '@/components/ui/button'
import { Sheet, SheetContent, SheetDescription, SheetHeader, SheetTitle } from '@/components/ui/sheet'
import { LoadingState } from '@/components/shared/page-header'
import { EmployeePayrollTab } from '@/features/employees/employee-payroll-tab'
import { EmployeeAssetsTab } from '@/features/employees/components/employee-assets-tab'
import { EmployeeEducationTab } from '@/features/employees/components/employee-education-tab'
import type { Employee } from '@/types'

const ContractsPage = lazy(() => import('@/features/contracts/contracts-page').then((m) => ({ default: m.ContractsPage })))
const DocumentsPage = lazy(() => import('@/features/documents/documents-page').then((m) => ({ default: m.DocumentsPage })))
const AttendancePage = lazy(() => import('@/features/attendance/attendance-page').then((m) => ({ default: m.AttendancePage })))
const AttendanceFilteredPage = lazy(() => import('@/features/attendance/attendance-filtered-page').then((m) => ({ default: m.AttendanceFilteredPage })))
const LeaveCategoryPage = lazy(() => import('@/features/leave/leave-category-page').then((m) => ({ default: m.LeaveCategoryPage })))
const EmployeeSchedulesPage = lazy(() => import('@/features/schedules/employee-schedules-page').then((m) => ({ default: m.EmployeeSchedulesPage })))
const DeductionsPage = lazy(() => import('@/features/deductions/deductions-page').then((m) => ({ default: m.DeductionsPage })))
const BonusesPage = lazy(() => import('@/features/bonuses/bonuses-page').then((m) => ({ default: m.BonusesPage })))
const BenefitsPage = lazy(() => import('@/features/benefits/benefits-page').then((m) => ({ default: m.BenefitsPage })))
const PerformancePage = lazy(() => import('@/features/performance/performance-page').then((m) => ({ default: m.PerformancePage })))
const PerformanceAnnualPage = lazy(() => import('@/features/performance/performance-annual-page').then((m) => ({ default: m.PerformanceAnnualPage })))

export interface EmployeeModuleTarget {
  label: string
  href: string
}

export function EmployeeModuleSheet({
  target,
  employee,
  currency = 'AOA',
  canManageAllowances = true,
  canManageDeductions = true,
  canViewDeductions = true,
  onClose,
}: {
  target: EmployeeModuleTarget | null
  employee: Employee
  currency?: string
  canManageAllowances?: boolean
  canManageDeductions?: boolean
  canViewDeductions?: boolean
  onClose: () => void
}) {
  const embeddedEmployee = { id: employee.id, full_name: employee.full_name }

  const renderPanel = (href: string) => {
    const path = href.split('?')[0]
    switch (path) {
      case '/contracts':
        return <ContractsPage embeddedEmployee={embeddedEmployee} />
      case '/payroll/employee-remuneration':
        return (
          <EmployeePayrollTab
            employee={employee}
            employeeId={employee.id}
            canManageAllowances={canManageAllowances}
            canManageDeductions={canManageDeductions}
            canViewDeductions={canViewDeductions}
          />
        )
      case '/assets':
        return (
          <EmployeeAssetsTab
            employeeId={employee.id}
            employeeName={employee.full_name}
            canManage={canManageAllowances}
            currency={currency}
            locale="pt-PT"
          />
        )
      case '/documents':
        return <DocumentsPage embeddedEmployee={embeddedEmployee} />
      case '/educations':
        return (
          <EmployeeEducationTab
            employeeId={employee.id}
            employeeName={employee.full_name}
            canManage={canManageAllowances}
          />
        )
      case '/attendance':
        return <AttendancePage embeddedEmployee={embeddedEmployee} />
      case '/attendance/lates':
        return <AttendanceFilteredPage statusFilter="late" embeddedEmployee={embeddedEmployee} />
      case '/attendance/unjustified-absences':
        return <AttendanceFilteredPage statusFilter="absent" embeddedEmployee={embeddedEmployee} />
      case '/attendance/days-off':
        return <LeaveCategoryPage category="day_off" embeddedEmployee={embeddedEmployee} />
      case '/attendance/vacations':
        return <LeaveCategoryPage category="vacation" embeddedEmployee={embeddedEmployee} />
      case '/employee-schedules':
        return <EmployeeSchedulesPage embeddedEmployee={embeddedEmployee} />
      case '/deductions/advances':
        return <DeductionsPage fixedType="advance" embeddedEmployee={embeddedEmployee} />
      case '/deductions/fines':
        return <DeductionsPage fixedType="fine" embeddedEmployee={embeddedEmployee} />
      case '/deductions/debits':
        return <DeductionsPage fixedType="debit" embeddedEmployee={embeddedEmployee} />
      case '/deductions/others':
        return <DeductionsPage fixedType="others" embeddedEmployee={embeddedEmployee} />
      case '/bonuses/performance':
        return <BonusesPage bonusType="performance" embeddedEmployee={embeddedEmployee} />
      case '/bonuses/caminha-juntos':
        return <BonusesPage bonusType="caminha_juntos" embeddedEmployee={embeddedEmployee} />
      case '/bonuses/others':
        return <BonusesPage bonusType="other" embeddedEmployee={embeddedEmployee} />
      case '/benefits':
        return <BenefitsPage embeddedEmployee={embeddedEmployee} />
      case '/performance/monthly':
        return <PerformancePage embeddedEmployee={embeddedEmployee} />
      case '/performance/annual':
        return <PerformanceAnnualPage embeddedEmployee={embeddedEmployee} />
      default:
        return null
    }
  }

  return (
    <Sheet open={target !== null} onOpenChange={(open) => { if (!open) onClose() }}>
      <SheetContent
        side="right"
        className="flex w-[80vw] max-w-[80vw] flex-col gap-0 p-0 sm:max-w-[80vw]"
      >
        {target && (
          <>
            <SheetHeader className="shrink-0 border-b border-border bg-muted/20 px-6 py-4">
              <div className="flex flex-wrap items-center justify-between gap-3 pr-8">
                <div className="space-y-0.5">
                  <SheetTitle className="text-lg">{target.label}</SheetTitle>
                  <SheetDescription>{employee.full_name}</SheetDescription>
                </div>
                <Button asChild variant="outline" size="sm" className="gap-1.5">
                  <Link to={target.href} onClick={onClose}>
                    <ExternalLink className="h-3.5 w-3.5" />
                    Abrir vista geral
                  </Link>
                </Button>
              </div>
            </SheetHeader>

            <div className="flex-1 overflow-y-auto p-6">
              <Suspense fallback={<LoadingState />}>
                {renderPanel(target.href)}
              </Suspense>
            </div>
          </>
        )}
      </SheetContent>
    </Sheet>
  )
}
