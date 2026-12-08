import { Link, useLocation, useNavigate } from 'react-router-dom'
import { useTranslation } from 'react-i18next'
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
  defaultTitle?: string
  href: string
  icon: typeof LayoutDashboard
  roles?: string[]
  permission?: string
  planFeature?: string
  requiresAgency?: boolean
  exact?: boolean
}

interface NavSection {
  titleKey?: string
  items: NavItem[]
}

const platformDashboardSection: NavSection = {
  items: [
    { titleKey: 'nav.dashboard', href: '/dashboard', icon: LayoutDashboard, permission: 'view_any_tenant' },
    { titleKey: 'nav.chat', defaultTitle: 'Chat', href: '/chat', icon: MessageSquare },
  ],
}

const platformSection: NavSection = {
  titleKey: 'nav.section_platform',
  items: [
    { titleKey: 'nav.tenants', href: '/admin/tenants', icon: Globe2, permission: 'view_any_tenant' },
  ],
}

const platformGlobalSection: NavSection = {
  titleKey: 'nav.section_platform',
  items: [
    { titleKey: 'nav.tenants', href: '/admin/tenants', icon: Globe2, permission: 'view_any_tenant' },
    { titleKey: 'nav.audits', href: '/audits', icon: Activity, permission: 'view_any_audit' },
  ],
}

const sections: NavSection[] = [
  {
    items: [
      { titleKey: 'nav.dashboard', href: '/dashboard', icon: LayoutDashboard, permission: 'view_any_employee' },
      { titleKey: 'nav.chat', defaultTitle: 'Chat', href: '/chat', icon: MessageSquare },
    ],
  },
  {
    titleKey: 'nav.section_people',
    items: [
      { titleKey: 'nav.portfolio', defaultTitle: 'Empresas Geridas', href: '/portfolio', icon: Layers, roles: ['admin'], requiresAgency: true },
      { titleKey: 'nav.employees', href: '/employees', icon: Users, permission: 'view_any_employee', planFeature: 'employees' },
      { titleKey: 'nav.educations', href: '/educations', icon: FileWarning, permission: 'view_any_employee', planFeature: 'employee_educations' },
      { titleKey: 'nav.organization', href: '/organization', icon: Building2, roles: ['admin', 'hr-manager', 'manager'], permission: 'view_any_department', planFeature: 'departments_positions' },
      { titleKey: 'nav.recruitment', href: '/recruitment', icon: UserPlus, roles: ['admin', 'hr-manager', 'manager'], permission: 'view_any_recruitment', planFeature: 'recruitment' },
    ],
  },
  {
    titleKey: 'nav.section_time',
    items: [
      { titleKey: 'nav.attendance', href: '/attendance', icon: CalendarCheck, roles: ['admin', 'hr-manager', 'manager'], permission: 'view_any_attendance', planFeature: 'attendance_manual' },
      { titleKey: 'nav.schedules', href: '/schedules', icon: Clock, roles: ['admin', 'hr-manager', 'manager'], permission: 'view_any_attendance', planFeature: 'schedules_shifts' },
    ],
  },
  {
    titleKey: 'nav.section_management',
    items: [
      { titleKey: 'nav.payroll', href: '/payroll', icon: Wallet, roles: ['admin', 'hr-manager'], permission: 'view_any_payroll', planFeature: 'payroll' },
      { titleKey: 'nav.salaryComponents', href: '/settings/payroll-components', icon: CircleDollarSign, roles: ['admin', 'hr-manager'], permission: 'view_any_salary-component', planFeature: 'salary_regulations' },
      { titleKey: 'nav.documents', href: '/documents', icon: FileText, permission: 'view_any_document', planFeature: 'documents_storage' },
      { titleKey: 'nav.performance', href: '/performance', icon: TrendingUp, roles: ['admin', 'hr-manager', 'manager'], permission: 'view_any_performance', planFeature: 'performance' },
      { titleKey: 'nav.training', href: '/training', icon: ClipboardCheck, roles: ['admin', 'hr-manager', 'manager'], permission: 'view_any_training', planFeature: 'onboarding' },
      { titleKey: 'nav.trainings', href: '/trainings', icon: GraduationCap, roles: ['admin', 'hr-manager'], permission: 'view_any_training', planFeature: 'trainings' },
      { titleKey: 'nav.benefits', href: '/benefits', icon: Gift, roles: ['admin', 'hr-manager'], permission: 'view_any_benefit', planFeature: 'benefits' },
      { titleKey: 'nav.deductions', href: '/deductions', icon: Receipt, roles: ['admin', 'hr-manager'], permission: 'view_any_deduction', planFeature: 'deductions_installments' },
    ],
  },
  {
    titleKey: 'nav.section_analytics',
    items: [
      { titleKey: 'nav.reports', href: '/reports', icon: BarChart3, roles: ['admin', 'hr-manager', 'manager'], permission: 'view_any_report', planFeature: 'reports_basic' },
      { titleKey: 'nav.audits', href: '/audits', icon: Activity, roles: ['admin', 'hr-manager'], permission: 'view_any_audit', planFeature: 'audits' },
      { titleKey: 'nav.emailTemplates', href: '/email-templates', icon: Mail, roles: ['admin'], permission: 'view_any_email-template', planFeature: 'email_templates' },
    ],
  },
]

const footerItems: NavItem[] = [
  { titleKey: 'nav.team', defaultTitle: 'Equipa & Acessos', href: '/settings/team', icon: UserCog, roles: ['admin'], permission: 'view_any_user' },
  { titleKey: 'nav.billing', defaultTitle: 'Plano & Faturação', href: '/settings/billing', icon: CreditCard, roles: ['admin'], permission: 'configure_setting' },
  { titleKey: 'nav.settings', href: '/settings', icon: Settings, roles: ['admin'], permission: 'view_any_setting', exact: true },
]

const allNavHrefs: string[] = [
  ...platformDashboardSection.items,
  ...platformSection.items,
  ...platformGlobalSection.items,
  ...sections.flatMap((section) => section.items),
  ...footerItems,
].map((item) => item.href)

function NavLink({ item, collapsed }: { item: NavItem; collapsed: boolean }) {
  const { t } = useTranslation()
  const location = useLocation()
  const hasMoreSpecificMatch = allNavHrefs.some(
    (otherHref) =>
      otherHref !== item.href &&
      otherHref.startsWith(item.href + '/') &&
      (location.pathname === otherHref || location.pathname.startsWith(otherHref + '/')),
  )
  const active =
    location.pathname === item.href ||
    (!item.exact && !hasMoreSpecificMatch && location.pathname.startsWith(item.href + '/'))
  const Icon = item.icon

  const link = (
    <Link
      to={item.href}
      className={cn(
        'flex items-center gap-2.5 rounded-md px-2.5 py-2 text-[13px] font-medium transition-colors',
        active
          ? 'bg-sidebar-primary text-sidebar-primary-foreground'
          : 'text-sidebar-foreground/75 hover:bg-sidebar-accent hover:text-sidebar-accent-foreground',
        collapsed && 'justify-center px-2',
      )}
      aria-current={active ? 'page' : undefined}
    >
      <Icon className="h-4 w-4 shrink-0" />
      {!collapsed && <span className="truncate">{item.defaultTitle ? t(item.titleKey, { defaultValue: item.defaultTitle }) : t(item.titleKey)}</span>}
    </Link>
  )

  if (collapsed) {
    return (
      <Tooltip delayDuration={200}>
        <TooltipTrigger asChild>{link}</TooltipTrigger>
        <TooltipContent side="right" className="font-medium">
          {item.defaultTitle ? t(item.titleKey, { defaultValue: item.defaultTitle }) : t(item.titleKey)}
        </TooltipContent>
      </Tooltip>
    )
  }
  return link
}

export function Sidebar() {
  const { t } = useTranslation()
  const sidebarOpen = useUiStore((s) => s.sidebarOpen)
  const toggleSidebar = useUiStore((s) => s.toggleSidebar)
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

  const logout = async () => {
    try {
      await api.post('auth/logout')
    } catch {}
    clear()
    toast.success(t('auth.logged_out'))
    navigate('/login')
  }

  const activeSections = hasPlatformRole
    ? (hasSelectedTenant
        ? [platformDashboardSection, ...sections.slice(1), platformSection]
        : [platformDashboardSection, platformGlobalSection])
    : sections

  return (
    <TooltipProvider delayDuration={200}>
      <aside
        className={cn(
          'relative flex h-screen flex-col border-r border-sidebar-border bg-sidebar-background text-sidebar-foreground transition-all duration-200',
          sidebarOpen ? 'w-60' : 'w-16',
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

        {/* Navegação */}
        <div className="flex-1 min-h-0 overflow-y-auto overflow-x-hidden px-3 py-4 scrollbar-thin">
          <nav className="space-y-4">
            {activeSections.map((section, idx) => {
              const visibleItems = section.items.filter(isItemVisible)
              if (visibleItems.length === 0) return null

              return (
                <div key={idx} className="space-y-0.5">
                  {section.titleKey && sidebarOpen && (
                    <h3 className="mb-1.5 px-2.5 text-[11px] font-semibold uppercase tracking-wider text-sidebar-foreground/45">
                      {t(section.titleKey)}
                    </h3>
                  )}
                  {visibleItems.map((item) => (
                    <NavLink key={item.href} item={item} collapsed={!sidebarOpen} />
                  ))}
                </div>
              )
            })}
          </nav>

          <div className="mt-4 border-t border-sidebar-border/60 pt-3 space-y-0.5">
            {footerItems
              .filter(isItemVisible)
              .map((item) => (
                <NavLink key={item.href} item={item} collapsed={!sidebarOpen} />
              ))}
          </div>
        </div>

        <div className="shrink-0 border-t border-sidebar-border p-3">
          <DropdownMenu>
            <DropdownMenuTrigger asChild>
              <button
                type="button"
                aria-label="Menu do utilizador"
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
          aria-label="Toggle sidebar"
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