import { useEffect } from 'react'
import { Link, useLocation, useNavigate } from 'react-router-dom'
import { useTranslation } from 'react-i18next'
import * as Collapsible from '@radix-ui/react-collapsible'
import { cn } from '@/lib/utils'
import {
  LayoutDashboard,
  Users,
  Building2,
  Wallet,
  FileText,
  UserPlus,
  TrendingUp,
  GraduationCap,
  BarChart3,
  Settings,
  ChevronsLeft,
  ChevronsRight,
  ChevronDown,
  Briefcase,
  Clock,
  Activity,
  Mail,
  Globe2,
  CalendarCheck,
  Gift,
  CircleDollarSign,
  LogOut,
  UserRound,
  Receipt,
  ClipboardCheck,
  FileWarning,
  CreditCard,
  Layers,
  UserCog,
  MessageSquare,
  Package,
  FileSignature,
  AlertTriangle,
  Coffee,
  Palmtree,
  UserX,
  Award,
  Sparkles,
  Scale,
  ShieldCheck,
  MapPin,
  CalendarDays,
  ListChecks,
  Landmark,
  SlidersHorizontal,
  FileSpreadsheet,
  ClipboardList,
} from 'lucide-react'
import { useUiStore } from '@/stores/ui-store'
import {
  canManageOtherTenants,
  hasAnyRole,
  hasPermission,
  hasPlanFeature,
  isPlatformAdmin,
  useAuthStore,
} from '@/stores/auth-store'
import { api } from '@/lib/api'
import { toast } from 'sonner'
import { Button } from '@/components/ui/button'
import { Avatar, AvatarFallback, AvatarImage } from '@/components/ui/avatar'
import {
  DropdownMenu,
  DropdownMenuContent,
  DropdownMenuItem,
  DropdownMenuLabel,
  DropdownMenuSeparator,
  DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu'
import { Tooltip, TooltipContent, TooltipProvider, TooltipTrigger } from '@/components/ui/tooltip'

interface NavItem {
  titleKey: string
  defaultTitle: string
  href: string
  icon: typeof LayoutDashboard
  roles?: string[]
  permission?: string
  planFeature?: string
  requiresAgency?: boolean
  exact?: boolean
}

interface NavGroup {
  id: string
  titleKey: string
  defaultTitle: string
  icon: typeof LayoutDashboard
  items: NavItem[]
}

const directTopItems: NavItem[] = [
  { titleKey: 'nav.dashboard', defaultTitle: 'Painel', href: '/dashboard', icon: LayoutDashboard, permission: 'view_any_employee' },
  { titleKey: 'nav.chat', defaultTitle: 'Chat', href: '/chat', icon: MessageSquare },
]

const platformDirectTopItems: NavItem[] = [
  { titleKey: 'nav.dashboard', defaultTitle: 'Painel', href: '/dashboard', icon: LayoutDashboard, permission: 'view_any_tenant' },
  { titleKey: 'nav.chat', defaultTitle: 'Chat', href: '/chat', icon: MessageSquare },
]

const tenantGroups: NavGroup[] = [
  {
    id: 'people',
    titleKey: 'nav.group_people',
    defaultTitle: 'Pessoas',
    icon: Users,
    items: [
      { titleKey: 'nav.portfolio', defaultTitle: 'Empresas Geridas', href: '/portfolio', icon: Layers, roles: ['admin'], requiresAgency: true },
      { titleKey: 'nav.employees', defaultTitle: 'Funcionários', href: '/employees', icon: Users, permission: 'view_any_employee', planFeature: 'employees' },
      { titleKey: 'nav.contracts', defaultTitle: 'Contratos e Homologação', href: '/contracts', icon: FileSignature, permission: 'view_any_employee', planFeature: 'employees' },
      { titleKey: 'nav.assets', defaultTitle: 'Activos & Bens', href: '/assets', icon: Package, permission: 'view_any_employee', planFeature: 'employees' },
      { titleKey: 'nav.documents', defaultTitle: 'Documentos', href: '/documents', icon: FileText, permission: 'view_any_document', planFeature: 'documents_storage' },
      { titleKey: 'nav.educations', defaultTitle: 'Educação & Advertências', href: '/educations', icon: FileWarning, permission: 'view_any_employee', planFeature: 'employee_educations' },
      { titleKey: 'nav.recruitment', defaultTitle: 'Recrutamento', href: '/recruitment', icon: UserPlus, roles: ['admin', 'hr-manager', 'manager'], permission: 'view_any_recruitment', planFeature: 'recruitment' },
    ],
  },
  {
    id: 'presence',
    titleKey: 'nav.group_presence',
    defaultTitle: 'Presença',
    icon: CalendarCheck,
    items: [
      { titleKey: 'nav.attendance', defaultTitle: 'Ponto & Presenças', href: '/attendance', icon: CalendarCheck, roles: ['admin', 'hr-manager', 'manager'], permission: 'view_any_attendance', planFeature: 'attendance_manual', exact: true },
      { titleKey: 'nav.attendance_lates', defaultTitle: 'Atrasos', href: '/attendance/lates', icon: AlertTriangle, roles: ['admin', 'hr-manager', 'manager'], permission: 'view_any_attendance', planFeature: 'attendance_manual' },
      { titleKey: 'nav.attendance_days_off', defaultTitle: 'Folgas', href: '/attendance/days-off', icon: Coffee, roles: ['admin', 'hr-manager', 'manager'], permission: 'view_any_leave', planFeature: 'leave_management' },
      { titleKey: 'nav.attendance_vacations', defaultTitle: 'Férias', href: '/attendance/vacations', icon: Palmtree, permission: 'view_any_leave', planFeature: 'leave_management' },
      { titleKey: 'nav.attendance_unjustified', defaultTitle: 'Faltas Injustificadas', href: '/attendance/unjustified-absences', icon: UserX, roles: ['admin', 'hr-manager', 'manager'], permission: 'view_any_attendance', planFeature: 'attendance_manual' },
      { titleKey: 'nav.schedules', defaultTitle: 'Turnos & Horários', href: '/schedules', icon: Clock, roles: ['admin', 'hr-manager', 'manager'], permission: 'view_any_attendance', planFeature: 'schedules_shifts' },
      { titleKey: 'nav.employee_schedules', defaultTitle: 'Escalas dos Funcionários', href: '/employee-schedules', icon: CalendarDays, roles: ['admin', 'hr-manager', 'manager'], permission: 'view_any_attendance', planFeature: 'schedules_shifts' },
    ],
  },
  {
    id: 'deductions',
    titleKey: 'nav.group_deductions',
    defaultTitle: 'Descontos',
    icon: Receipt,
    items: [
      { titleKey: 'nav.deductions_advances', defaultTitle: 'Vales', href: '/deductions/advances', icon: Wallet, roles: ['admin', 'hr-manager'], permission: 'view_any_deduction', planFeature: 'deductions_installments' },
      { titleKey: 'nav.deductions_fines', defaultTitle: 'Multas', href: '/deductions/fines', icon: Scale, roles: ['admin', 'hr-manager'], permission: 'view_any_deduction', planFeature: 'deductions_installments' },
      { titleKey: 'nav.deductions_debits', defaultTitle: 'Débitos', href: '/deductions/debits', icon: Receipt, roles: ['admin', 'hr-manager'], permission: 'view_any_deduction', planFeature: 'deductions_installments' },
      { titleKey: 'nav.deductions_others', defaultTitle: 'Outros Descontos', href: '/deductions/others', icon: CircleDollarSign, roles: ['admin', 'hr-manager'], permission: 'view_any_deduction', planFeature: 'deductions_installments' },
    ],
  },
  {
    id: 'bonuses',
    titleKey: 'nav.group_bonuses',
    defaultTitle: 'Bónus',
    icon: Award,
    items: [
      { titleKey: 'nav.bonuses_performance', defaultTitle: 'Bónus de Desempenho', href: '/bonuses/performance', icon: Award, roles: ['admin', 'hr-manager'], permission: 'view_any_payroll' },
      { titleKey: 'nav.bonuses_caminha_juntos', defaultTitle: 'Bónus Caminha Juntos', href: '/bonuses/caminha-juntos', icon: Sparkles, roles: ['admin', 'hr-manager'], permission: 'view_any_payroll' },
      { titleKey: 'nav.bonuses_others', defaultTitle: 'Outros Bónus', href: '/bonuses/others', icon: Gift, roles: ['admin', 'hr-manager'], permission: 'view_any_payroll' },
      { titleKey: 'nav.benefits', defaultTitle: 'Benefícios', href: '/benefits', icon: Gift, roles: ['admin', 'hr-manager'], permission: 'view_any_benefit', planFeature: 'benefits' },
    ],
  },
  {
    id: 'payroll',
    titleKey: 'nav.group_payroll',
    defaultTitle: 'Folha Salarial',
    icon: Wallet,
    items: [
      { titleKey: 'nav.payroll_periods', defaultTitle: 'Períodos Salariais', href: '/payroll', icon: Wallet, roles: ['admin', 'hr-manager'], permission: 'view_any_payroll', planFeature: 'payroll', exact: true },
      { titleKey: 'nav.employee_remuneration', defaultTitle: 'Subsídios & Histórico', href: '/payroll/employee-remuneration', icon: CircleDollarSign, roles: ['admin', 'hr-manager'], permission: 'view_any_payroll', planFeature: 'payroll' },
      { titleKey: 'nav.payroll_inss', defaultTitle: 'Comparação INSS', href: '/payroll/inss', icon: Landmark, roles: ['admin', 'hr-manager'], permission: 'view_any_payroll', planFeature: 'payroll' },
      { titleKey: 'nav.salaryComponents', defaultTitle: 'Componentes Salariais', href: '/settings/payroll-components', icon: CircleDollarSign, roles: ['admin', 'hr-manager'], permission: 'view_any_salary-component', planFeature: 'salary_regulations' },
      { titleKey: 'nav.tax_rules_inss', defaultTitle: 'Regras INSS', href: '/settings/payroll-tax-rules/inss', icon: ShieldCheck, roles: ['admin', 'hr-manager'], permission: 'view_any_payroll', planFeature: 'payroll_inss_irt_custom' },
      { titleKey: 'nav.tax_rules_irt', defaultTitle: 'Tabelas IRT', href: '/settings/payroll-tax-rules/irt', icon: Scale, roles: ['admin', 'hr-manager'], permission: 'view_any_payroll', planFeature: 'payroll_inss_irt_custom' },
    ],
  },
  {
    id: 'organization',
    titleKey: 'nav.group_organization',
    defaultTitle: 'Organização',
    icon: Building2,
    items: [
      { titleKey: 'organizationPage.departments.title', defaultTitle: 'Departamentos', href: '/organization/departments', icon: Building2, roles: ['admin', 'hr-manager', 'manager'], permission: 'view_any_department', planFeature: 'departments_positions' },
      { titleKey: 'organizationPage.positions.title', defaultTitle: 'Cargos', href: '/organization/positions', icon: Briefcase, roles: ['admin', 'hr-manager', 'manager'], permission: 'view_any_department', planFeature: 'departments_positions' },
      { titleKey: 'organizationPage.branches.title', defaultTitle: 'Filiais', href: '/organization/branches', icon: MapPin, roles: ['admin', 'hr-manager', 'manager'], permission: 'view_any_department', planFeature: 'departments_positions' },
      { titleKey: 'organizationPage.externalTeam.tabTitle', defaultTitle: 'Equipa Externa', href: '/organization/external-access', icon: ShieldCheck, roles: ['admin'], permission: 'update_user' },
    ],
  },
  {
    id: 'development',
    titleKey: 'nav.group_development',
    defaultTitle: 'Desenvolvimento',
    icon: GraduationCap,
    items: [
      { titleKey: 'nav.performance_monthly', defaultTitle: 'Avaliação Mensal', href: '/performance/monthly', icon: TrendingUp, roles: ['admin', 'hr-manager', 'manager'], permission: 'view_any_performance', planFeature: 'performance' },
      { titleKey: 'nav.performance_annual', defaultTitle: 'Avaliação Anual & Bónus', href: '/performance/annual', icon: Award, roles: ['admin', 'hr-manager', 'manager'], permission: 'view_any_performance', planFeature: 'performance' },
      { titleKey: 'nav.onboarding_templates', defaultTitle: 'Modelos Onboarding', href: '/onboarding/templates', icon: ClipboardCheck, roles: ['admin', 'hr-manager', 'manager'], permission: 'view_any_training', planFeature: 'onboarding' },
      { titleKey: 'nav.onboarding_tasks', defaultTitle: 'Tarefas Onboarding', href: '/onboarding/tasks', icon: ListChecks, roles: ['admin', 'hr-manager', 'manager'], permission: 'view_any_training', planFeature: 'onboarding' },
      { titleKey: 'nav.trainings', defaultTitle: 'Formações', href: '/trainings', icon: GraduationCap, roles: ['admin', 'hr-manager'], permission: 'view_any_training', planFeature: 'trainings' },
    ],
  },
  {
    id: 'reports',
    titleKey: 'nav.group_reports',
    defaultTitle: 'Relatórios & Auditoria',
    icon: BarChart3,
    items: [
      { titleKey: 'reports.tabs.headcount', defaultTitle: 'Efetivo', href: '/reports/headcount', icon: Users, roles: ['admin', 'hr-manager', 'manager'], permission: 'view_any_report', planFeature: 'reports_basic' },
      { titleKey: 'reports.tabs.turnover', defaultTitle: 'Rotatividade', href: '/reports/turnover', icon: TrendingUp, roles: ['admin', 'hr-manager', 'manager'], permission: 'view_any_report', planFeature: 'reports_basic' },
      { titleKey: 'reports.tabs.payroll', defaultTitle: 'Resumo Salarial', href: '/reports/payroll', icon: Wallet, roles: ['admin', 'hr-manager', 'manager'], permission: 'view_any_report', planFeature: 'reports_basic' },
      { titleKey: 'reports.tabs.attendance', defaultTitle: 'Resumo Presenças', href: '/reports/attendance', icon: CalendarCheck, roles: ['admin', 'hr-manager', 'manager'], permission: 'view_any_report', planFeature: 'reports_basic' },
      { titleKey: 'nav.audits', defaultTitle: 'Auditoria', href: '/audits', icon: Activity, roles: ['admin', 'hr-manager'], permission: 'view_any_audit', planFeature: 'audits' },
    ],
  },
  {
    id: 'settings',
    titleKey: 'nav.group_settings',
    defaultTitle: 'Configurações',
    icon: Settings,
    items: [
      { titleKey: 'nav.settings_remuneration', defaultTitle: 'Remuneração & Subsídios', href: '/settings/remuneration', icon: SlidersHorizontal, roles: ['admin'], permission: 'view_any_setting' },
      { titleKey: 'nav.settings_discounts', defaultTitle: 'Regras de Descontos', href: '/settings/discounts', icon: Receipt, roles: ['admin'], permission: 'view_any_setting' },
      { titleKey: 'nav.settings_documents', defaultTitle: 'Modelos de Documentos', href: '/settings/documents', icon: FileText, roles: ['admin'], permission: 'view_any_setting' },
      { titleKey: 'nav.emailTemplates', defaultTitle: 'Templates de Email', href: '/email-templates', icon: Mail, roles: ['admin'], permission: 'view_any_email-template', planFeature: 'email_templates' },
      { titleKey: 'nav.team', defaultTitle: 'Equipa & Acessos', href: '/settings/team', icon: UserCog, roles: ['admin'], permission: 'view_any_user' },
      { titleKey: 'nav.billing', defaultTitle: 'Plano & Faturação', href: '/settings/billing', icon: CreditCard, roles: ['admin'], permission: 'configure_setting' },
    ],
  },
]

const companySummaryGroup: NavGroup = {
  id: 'company-summary',
  titleKey: 'nav.group_company_summary',
  defaultTitle: 'Resumo Empresa',
  icon: Building2,
  items: [
    { titleKey: 'superAdminPage.registeredTenantsTab', defaultTitle: 'Lista de Empresas', href: '/admin/tenants', icon: Building2, permission: 'view_any_tenant', exact: true },
    { titleKey: 'companyReports.monthlyReportModeBtn', defaultTitle: 'Relatório Mensal', href: '/admin/tenants/monthly-report', icon: FileSpreadsheet, permission: 'view_any_tenant' },
    { titleKey: 'companyReports.monthlyFormModeBtn', defaultTitle: 'Formulário Mensal', href: '/admin/tenants/monthly-form', icon: ClipboardList, permission: 'view_any_tenant' },
    { titleKey: 'companyReports.inssApprovalModeBtn', defaultTitle: 'Relatório Aprovação INSS', href: '/admin/tenants/inss-approval', icon: ShieldCheck, permission: 'view_any_tenant' },
  ],
}

const platformGroup: NavGroup = {
  id: 'platform',
  titleKey: 'nav.section_platform',
  defaultTitle: 'Plataforma',
  icon: Globe2,
  items: [
    { titleKey: 'nav.admin_plans', defaultTitle: 'Planos', href: '/admin/plans', icon: Layers, permission: 'view_any_tenant' },
    { titleKey: 'nav.admin_relationships', defaultTitle: 'Relações', href: '/admin/relationships', icon: Building2, permission: 'view_any_tenant' },
    { titleKey: 'nav.admin_billing', defaultTitle: 'Faturação', href: '/admin/billing', icon: CreditCard, permission: 'view_any_tenant' },
    { titleKey: 'nav.admin_permissions', defaultTitle: 'Grupos de Permissões', href: '/admin/permission-groups', icon: ShieldCheck, permission: 'view_any_tenant' },
    { titleKey: 'nav.admin_users', defaultTitle: 'Utilizadores Plataforma', href: '/admin/platform-users', icon: UserCog, permission: 'view_any_tenant' },
    { titleKey: 'nav.audits', defaultTitle: 'Auditoria Global', href: '/audits', icon: Activity, permission: 'view_any_audit' },
  ],
}

const allNavHrefs: string[] = [
  ...directTopItems,
  ...platformDirectTopItems,
  ...tenantGroups.flatMap((g) => g.items),
  ...companySummaryGroup.items,
  ...platformGroup.items,
].map((i) => i.href)

function isHrefActive(pathname: string, item: NavItem): boolean {
  const hasMoreSpecificMatch = allNavHrefs.some(
    (otherHref) =>
      otherHref !== item.href &&
      otherHref.startsWith(item.href + '/') &&
      (pathname === otherHref || pathname.startsWith(otherHref + '/')),
  )
  return (
    pathname === item.href ||
    (!item.exact && !hasMoreSpecificMatch && pathname.startsWith(item.href + '/'))
  )
}

function NavLink({ item, collapsed, nested = false }: { item: NavItem; collapsed: boolean; nested?: boolean }) {
  const { t } = useTranslation()
  const location = useLocation()
  const active = isHrefActive(location.pathname, item)
  const Icon = item.icon
  const label = t(item.titleKey, { defaultValue: item.defaultTitle })

  const link = (
    <Link
      to={item.href}
      className={cn(
        'flex items-center gap-2.5 rounded-md px-2.5 py-1.5 text-[13px] font-medium transition-colors',
        nested && !collapsed && 'pl-3 text-[12.5px]',
        active
          ? 'bg-sidebar-primary text-sidebar-primary-foreground'
          : 'text-sidebar-foreground/75 hover:bg-sidebar-accent hover:text-sidebar-accent-foreground',
        collapsed && 'justify-center px-2 py-2',
      )}
      aria-current={active ? 'page' : undefined}
    >
      <Icon className={cn('shrink-0', nested ? 'h-3.5 w-3.5' : 'h-4 w-4')} />
      {!collapsed && <span className="truncate">{label}</span>}
    </Link>
  )

  if (collapsed) {
    return (
      <Tooltip delayDuration={200}>
        <TooltipTrigger asChild>{link}</TooltipTrigger>
        <TooltipContent side="right" className="font-medium">
          {label}
        </TooltipContent>
      </Tooltip>
    )
  }

  return link
}

export function Sidebar() {
  const { t } = useTranslation()
  const location = useLocation()
  const sidebarOpen = useUiStore((s) => s.sidebarOpen)
  const toggleSidebar = useUiStore((s) => s.toggleSidebar)
  const openMenuGroups = useUiStore((s) => s.openMenuGroups)
  const toggleMenuGroup = useUiStore((s) => s.toggleMenuGroup)
  const setMenuGroupOpen = useUiStore((s) => s.setMenuGroupOpen)
  const user = useAuthStore((s) => s.user)
  const clear = useAuthStore((s) => s.clear)
  const navigate = useNavigate()

  const isSuperAdmin = user?.roles?.includes('super-admin') ?? false
  const hasPlatformRole = isPlatformAdmin(user)
  const enforceAssignedPermissions = hasPlatformRole && !isSuperAdmin
  const hasPermissionScope = enforceAssignedPermissions || Boolean(user?.active_permission_group_id) || Boolean(user?.has_explicit_permissions)
  const hasSelectedTenant = Boolean(localStorage.getItem('hrms_selected_tenant') || user?.tenant?.id)

  const isItemVisible = (item: NavItem) => {
    if (item.requiresAgency && !canManageOtherTenants(user)) return false
    if (!hasPlanFeature(user, item.planFeature)) return false
    if (isSuperAdmin) return true

    if (hasPermissionScope) {
      if (item.href === '/settings/team') {
        return hasPermission(user, 'view_any_user')
          || hasPermission(user, 'create_user')
          || hasPermission(user, 'update_user')
      }
      if (item.permission) return hasPermission(user, item.permission)
      return !item.roles || hasAnyRole(user, item.roles)
    }

    if (!item.roles || hasAnyRole(user, item.roles)) return true
    if (item.href === '/settings/team') {
      return hasPermission(user, 'create_user') || hasPermission(user, 'update_user')
    }
    return Boolean(item.permission && hasPermission(user, item.permission))
  }

  const activeDirectItems = hasPlatformRole ? platformDirectTopItems : directTopItems
  const activeGroups: NavGroup[] = hasPlatformRole
    ? (hasSelectedTenant
        ? [...tenantGroups, companySummaryGroup, platformGroup]
        : [companySummaryGroup, platformGroup])
    : tenantGroups

  useEffect(() => {
    for (const group of activeGroups) {
      if (group.items.some((item) => isHrefActive(location.pathname, item))) {
        setMenuGroupOpen(group.id, true)
      }
    }
  }, [location.pathname])

  const logout = async () => {
    try {
      await api.post('auth/logout')
    } catch {}
    clear()
    toast.success(t('auth.logged_out'))
    navigate('/login')
  }

  return (
    <TooltipProvider delayDuration={200}>
      <aside
        className={cn(
          'relative flex h-screen flex-col border-r border-sidebar-border bg-sidebar-background text-sidebar-foreground transition-all duration-200',
          sidebarOpen ? 'w-64' : 'w-16',
        )}
      >
        {/* Marca */}
        <div className="flex h-16 shrink-0 items-center gap-2.5 border-b border-sidebar-border px-4">
          <div className="flex h-8 w-8 shrink-0 items-center justify-center rounded-lg bg-primary text-primary-foreground">
            <Briefcase className="h-4 w-4" />
          </div>
          {sidebarOpen && (
            <div className="flex min-w-0 flex-1 flex-col">
              <span className="truncate text-sm font-semibold tracking-tight">{t('app.name')}</span>
              <span className="truncate text-[11px] text-sidebar-foreground/55">
                {t('app.tagline_short', { defaultValue: 'Gestão de RH' })}
              </span>
            </div>
          )}
        </div>

        {/* Navegação com Accordions */}
        <div className="flex-1 min-h-0 overflow-y-auto overflow-x-hidden px-2.5 py-3 scrollbar-thin">
          <nav className="space-y-1.5">
            {/* Itens diretos do topo */}
            <div className="space-y-0.5 pb-2 border-b border-sidebar-border/60">
              {activeDirectItems.filter(isItemVisible).map((item) => (
                <NavLink key={item.href} item={item} collapsed={!sidebarOpen} />
              ))}
            </div>

            {/* Grupos em Accordion */}
            <div className="space-y-1 pt-1">
              {activeGroups.map((group) => {
                const visibleItems = group.items.filter(isItemVisible)
                if (visibleItems.length === 0) return null

                const GroupIcon = group.icon
                const groupLabel = t(group.titleKey, { defaultValue: group.defaultTitle })
                const hasActiveChild = visibleItems.some((item) => isHrefActive(location.pathname, item))
                const isOpen = openMenuGroups[group.id] ?? true

                if (!sidebarOpen) {
                  return (
                    <DropdownMenu key={group.id}>
                      <Tooltip delayDuration={200}>
                        <TooltipTrigger asChild>
                          <DropdownMenuTrigger asChild>
                            <button
                              type="button"
                              aria-label={groupLabel}
                              className={cn(
                                'flex w-full items-center justify-center rounded-md px-2 py-2 transition-colors',
                                hasActiveChild
                                  ? 'bg-sidebar-primary/15 text-sidebar-primary'
                                  : 'text-sidebar-foreground/75 hover:bg-sidebar-accent hover:text-sidebar-accent-foreground',
                              )}
                            >
                              <GroupIcon className="h-4 w-4 shrink-0" />
                            </button>
                          </DropdownMenuTrigger>
                        </TooltipTrigger>
                        <TooltipContent side="right" className="font-medium">
                          {groupLabel}
                        </TooltipContent>
                      </Tooltip>
                      <DropdownMenuContent side="right" align="start" className="w-56">
                        <DropdownMenuLabel className="text-xs uppercase tracking-wider text-muted-foreground">
                          {groupLabel}
                        </DropdownMenuLabel>
                        <DropdownMenuSeparator />
                        {visibleItems.map((item) => {
                          const ItemIcon = item.icon
                          const active = isHrefActive(location.pathname, item)
                          return (
                            <DropdownMenuItem
                              key={item.href}
                              onClick={() => navigate(item.href)}
                              className={cn(active && 'bg-accent font-medium')}
                            >
                              <ItemIcon className="mr-2 h-4 w-4" />
                              <span>{t(item.titleKey, { defaultValue: item.defaultTitle })}</span>
                            </DropdownMenuItem>
                          )
                        })}
                      </DropdownMenuContent>
                    </DropdownMenu>
                  )
                }

                return (
                  <Collapsible.Root
                    key={group.id}
                    open={isOpen}
                    onOpenChange={() => toggleMenuGroup(group.id)}
                    className="rounded-md"
                  >
                    <Collapsible.Trigger asChild>
                      <button
                        type="button"
                        className={cn(
                          'flex w-full items-center justify-between rounded-md px-2.5 py-2 text-[13px] font-semibold transition-colors',
                          hasActiveChild
                            ? 'text-sidebar-foreground bg-sidebar-accent/70'
                            : 'text-sidebar-foreground/80 hover:bg-sidebar-accent/50 hover:text-sidebar-foreground',
                        )}
                      >
                        <span className="flex min-w-0 items-center gap-2.5">
                          <GroupIcon className={cn('h-4 w-4 shrink-0', hasActiveChild && 'text-primary')} />
                          <span className="truncate">{groupLabel}</span>
                        </span>
                        <ChevronDown
                          className={cn(
                            'h-3.5 w-3.5 shrink-0 text-sidebar-foreground/50 transition-transform duration-200',
                            isOpen && 'rotate-180',
                          )}
                        />
                      </button>
                    </Collapsible.Trigger>
                    <Collapsible.Content className="mt-0.5 ml-3 border-l border-sidebar-border/70 pl-1.5 space-y-0.5">
                      {visibleItems.map((item) => (
                        <NavLink key={item.href} item={item} collapsed={false} nested />
                      ))}
                    </Collapsible.Content>
                  </Collapsible.Root>
                )
              })}
            </div>
          </nav>
        </div>

        <div className="shrink-0 border-t border-sidebar-border p-3">
          <DropdownMenu>
            <DropdownMenuTrigger asChild>
              <button
                type="button"
                aria-label={t('nav.user_menu', { defaultValue: 'Menu do utilizador' })}
                className={cn(
                  'flex w-full items-center gap-2.5 rounded-lg p-2 text-left hover:bg-sidebar-accent',
                  !sidebarOpen && 'justify-center',
                )}
              >
                <Avatar className="h-8 w-8 shrink-0">
                  <AvatarImage src={user?.employee?.photo_path ?? undefined} alt={user?.name} />
                  <AvatarFallback className="bg-sidebar-primary text-xs text-sidebar-primary-foreground">
                    {user?.name?.split(' ').slice(0, 2).map((part) => part[0]?.toUpperCase()).join('') ?? '?'}
                  </AvatarFallback>
                </Avatar>
                {sidebarOpen && (
                  <span className="min-w-0 flex-1">
                    <span className="block truncate text-sm font-medium">{user?.name}</span>
                    <span className="block truncate text-xs text-sidebar-foreground/60">{user?.email}</span>
                  </span>
                )}
              </button>
            </DropdownMenuTrigger>
            <DropdownMenuContent side="top" align={sidebarOpen ? 'start' : 'end'} className="w-56">
              <DropdownMenuLabel>{user?.email}</DropdownMenuLabel>
              <DropdownMenuSeparator />
              <DropdownMenuItem onClick={() => navigate('/profile')}>
                <UserRound className="mr-2 h-4 w-4" />{t('nav.profile')}
              </DropdownMenuItem>
              <DropdownMenuItem onClick={logout}>
                <LogOut className="mr-2 h-4 w-4" />{t('auth.logout')}
              </DropdownMenuItem>
            </DropdownMenuContent>
          </DropdownMenu>
        </div>

        {/* Collapse Toggle */}
        <Button
          variant="ghost"
          size="icon-sm"
          onClick={toggleSidebar}
          className={cn(
            'absolute -right-3 top-20 z-50 h-6 w-6 rounded-full border border-sidebar-border bg-sidebar-background text-sidebar-foreground/70 shadow-md',
            'hover:bg-sidebar-accent hover:text-sidebar-accent-foreground',
          )}
          aria-label={t('nav.toggle_sidebar', { defaultValue: 'Alternar barra lateral' })}
        >
          {sidebarOpen ? (
            <ChevronsLeft className="h-3.5 w-3.5" />
          ) : (
            <ChevronsRight className="h-3.5 w-3.5" />
          )}
        </Button>
      </aside>
    </TooltipProvider>
  )
}
