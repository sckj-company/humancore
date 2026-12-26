import { Link } from 'react-router-dom'
import { useTranslation } from 'react-i18next'
import { ChevronRight, Home } from 'lucide-react'

interface BreadcrumbProps {
  pathname: string
}

const segments: Record<string, string> = {
  dashboard: 'nav.dashboard',
  chat: 'nav.chat',
  employees: 'nav.employees',
  contracts: 'nav.contracts',
  assets: 'nav.assets',
  educations: 'nav.educations',
  organization: 'nav.organization',
  attendance: 'nav.attendance',
  lates: 'nav.attendance_lates',
  'days-off': 'nav.attendance_days_off',
  vacations: 'nav.attendance_vacations',
  'workday-swaps': 'nav.attendance_workday_swaps',
  'unjustified-absences': 'nav.attendance_unjustified',
  'employee-schedules': 'nav.employee_schedules',
  schedules: 'nav.schedules',
  leave: 'nav.leave',
  deductions: 'nav.group_deductions',
  advances: 'nav.deductions_advances',
  fines: 'nav.deductions_fines',
  debits: 'nav.deductions_debits',
  others: 'nav.deductions_others',
  bonuses: 'nav.group_bonuses',
  performance: 'nav.performance',
  monthly: 'nav.performance_monthly',
  annual: 'nav.performance_annual',
  'caminha-juntos': 'nav.bonuses_caminha_juntos',
  benefits: 'nav.benefits',
  payroll: 'nav.payroll',
  'employee-remuneration': 'nav.employee_remuneration',
  inss: 'nav.payroll_inss',
  irt: 'nav.tax_rules_irt',
  documents: 'nav.documents',
  recruitment: 'nav.recruitment',
  onboarding: 'nav.training',
  templates: 'nav.onboarding_templates',
  tasks: 'nav.onboarding_tasks',
  trainings: 'nav.trainings',
  reports: 'nav.reports',
  headcount: 'reports.tabs.headcount',
  turnover: 'reports.tabs.turnover',
  audits: 'nav.audits',
  settings: 'nav.settings',
  remuneration: 'nav.settings_remuneration',
  discounts: 'nav.settings_discounts',
  'leave-rules': 'nav.settings_leave_rules',
  'payroll-components': 'nav.salaryComponents',
  'payroll-tax-rules': 'nav.tax_rules_inss',
  'email-templates': 'nav.emailTemplates',
  team: 'nav.team',
  billing: 'nav.billing',
  profile: 'nav.profile',
  departments: 'nav.departments',
  positions: 'nav.positions',
  branches: 'nav.branches',
  'external-access': 'organizationPage.externalTeam.tabTitle',
  admin: 'nav.section_platform',
  tenants: 'nav.tenants',
  'monthly-report': 'companyReports.monthlyReportModeBtn',
  'monthly-form': 'companyReports.monthlyFormModeBtn',
  'inss-approval': 'companyReports.inssApprovalModeBtn',
  plans: 'nav.admin_plans',
  relationships: 'nav.admin_relationships',
  'permission-groups': 'nav.admin_permissions',
  'platform-users': 'nav.admin_users',
  new: 'employees.add',
}

const contextualSegments: Record<string, Record<string, string>> = {
  bonuses: {
    performance: 'nav.bonuses_performance',
    others: 'nav.bonuses_others',
  },
  settings: {
    documents: 'nav.settings_documents',
  },
  'payroll-tax-rules': {
    inss: 'nav.tax_rules_inss',
    irt: 'nav.tax_rules_irt',
  },
  reports: {
    payroll: 'reports.tabs.payroll',
    attendance: 'reports.tabs.attendance',
  },
}

export function PageBreadcrumb({ pathname }: BreadcrumbProps) {
  const { t } = useTranslation()
  const parts = pathname.split('/').filter(Boolean)
  if (parts.length === 0) return null

  const crumbs: { label: string; href: string }[] = []
  let acc = ''

  parts.forEach((seg, idx) => {
    acc += '/' + seg
    const isId = /^\d+$/.test(seg)
    if (isId && idx > 0) {
      crumbs.push({ label: `#${seg}`, href: acc })
      return
    }
    const prevSeg = idx > 0 ? parts[idx - 1] : ''
    const key = contextualSegments[prevSeg]?.[seg] ?? segments[seg]
    const label = key ? t(key, { defaultValue: seg }) : seg
    crumbs.push({ label, href: acc })
  })

  return (
    <nav aria-label="Breadcrumb" className="flex items-center gap-1 text-xs text-muted-foreground">
      <Link
        to="/dashboard"
        className="flex items-center gap-1 rounded-md px-1.5 py-1 transition-colors hover:bg-muted hover:text-foreground"
      >
        <Home className="h-3 w-3" />
        <span className="sr-only">{t('nav.dashboard')}</span>
      </Link>
      {crumbs.map((crumb, idx) => {
        const isLast = idx === crumbs.length - 1
        return (
          <span key={`${crumb.href}-${idx}`} className="flex items-center gap-1">
            <ChevronRight className="h-3 w-3 opacity-50" />
            {isLast ? (
              <span className="font-medium text-foreground">{crumb.label}</span>
            ) : (
              <Link
                to={crumb.href}
                className="rounded-md px-1.5 py-1 transition-colors hover:bg-muted hover:text-foreground"
              >
                {crumb.label}
              </Link>
            )}
          </span>
        )
      })}
    </nav>
  )
}