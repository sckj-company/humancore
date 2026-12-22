import { useMemo, useState } from 'react'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { useTranslation } from 'react-i18next'
import { Link, useNavigate, useParams, useSearchParams } from 'react-router-dom'
import { z } from 'zod'
import {
  ArrowLeft,
  ArrowUpRight,
  Briefcase,
  Building2,
  Calendar,
  Check,
  ChevronRight,
  Clock,
  Copy,
  ExternalLink,
  Eye,
  EyeOff,
  FileSpreadsheet,
  Globe2,
  Hash,
  KeyRound,
  Layers,
  Loader2,
  Mail,
  MapPin,
  Pencil,
  Phone,
  Power,
  ShieldCheck,
  Users,
} from 'lucide-react'
import { toast } from 'sonner'
import { LogoUploadField } from '@/components/shared/logo-upload-field'
import { api, getApiErrorMessage } from '@/lib/api'
import { hasPermission, useAuthStore } from '@/stores/auth-store'
import { Badge } from '@/components/ui/badge'
import { Button } from '@/components/ui/button'
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card'
import {
  Dialog,
  DialogContent,
  DialogDescription,
  DialogHeader,
  DialogTitle,
} from '@/components/ui/dialog'
import { Input } from '@/components/ui/input'
import { Label } from '@/components/ui/label'
import { ErrorState, LoadingState } from '@/components/shared/page-header'
import { KpiCard } from '@/components/shared/kpi-card'
import { CompanyDossierModal } from '@/features/admin/company-payroll-reports-tab'
import type { Department, Tenant, User } from '@/types'

const ANGOLA_PROVINCES = [
  'Bengo', 'Benguela', 'Bié', 'Cabinda', 'Cuando Cubango',
  'Cuanza Norte', 'Cuanza Sul', 'Cunene', 'Huambo', 'Huíla',
  'Luanda', 'Lunda Norte', 'Lunda Sul', 'Malanje', 'Moxico',
  'Namibe', 'Uíge', 'Zaire',
]

const LEGAL_ENTITY_TYPE_VALUES = [
  'lda',
  'sa',
  'unipessoal',
  'em',
  'cooperativa',
  'epe',
  'ong',
  'outro',
] as const

const ECONOMIC_SECTORS = [
  { value: 'Agricultura e Pecuária', key: 'agriculture' },
  { value: 'Pesca', key: 'fishing' },
  { value: 'Mineração e Recursos Naturais', key: 'mining' },
  { value: 'Petróleo e Gás', key: 'oil_gas' },
  { value: 'Indústria Transformadora', key: 'manufacturing' },
  { value: 'Construção Civil', key: 'construction' },
  { value: 'Comércio e Distribuição', key: 'commerce' },
  { value: 'Transportes e Logística', key: 'transport' },
  { value: 'Tecnologia e Telecomunicações', key: 'tech' },
  { value: 'Serviços Financeiros e Banca', key: 'finance' },
  { value: 'Saúde', key: 'health' },
  { value: 'Educação', key: 'education' },
  { value: 'Hotelaria e Turismo', key: 'tourism' },
  { value: 'Serviços Gerais', key: 'services' },
  { value: 'Administração Pública', key: 'public_admin' },
  { value: 'Outro', key: 'other' },
] as const

const CURRENCY_CODES = ['AOA', 'USD', 'EUR', 'ZAR', 'CNY'] as const
const LOCALE_CODES = ['pt', 'en', 'zh'] as const
const TIMEZONE_IDS = [
  'Africa/Luanda',
  'Africa/Johannesburg',
  'Africa/Nairobi',
  'UTC',
  'Europe/Lisbon',
] as const

const STATUS_BADGE_CLASSES: Record<Tenant['status'], string> = {
  active: 'bg-emerald-500/10 text-emerald-600 border-emerald-500/20',
  inactive: 'bg-muted text-muted-foreground border-border',
  suspended: 'bg-amber-500/10 text-amber-600 border-amber-500/20',
}

interface TenantUserRow {
  id: number
  name: string
  email: string
  is_active: boolean
  roles: string[]
  created_at?: string
}

interface EditCompanyForm {
  name: string
  legal_entity_type: string
  tax_id: string
  inss_number: string
  inss_portal_number: string
  inss_portal_password: string
  economic_sector: string
  email: string
  billing_email: string
  phone: string
  website: string
  logo_path: string
  address: string
  city: string
  province: string
  country: string
  postal_code: string
  currency: string
  locale: string
  timezone: string
  work_start_date: string
  closure_date: string
  service_type: string
  status: Tenant['status']
}

const COMPANY_SERVICE_OPTIONS = [
  { value: 'inss_monthly', label: 'Ajuda a resolver INSS - Mensal' },
  { value: 'legal_consulting_monthly', label: 'Serviço de consultoria jurídica - Mensal' },
  { value: 'legal_consulting', label: 'Serviço de consultoria jurídica' },
  { value: 'hr_monthly', label: 'Serviço de Recursos humanos - Mensal' },
] as const

function formatDateOnly(iso?: string | null, lang = 'pt'): string {
  if (!iso) return '—'
  const dt = new Date(`${iso.slice(0, 10)}T00:00:00`)
  if (Number.isNaN(dt.getTime())) return '—'
  return dt.toLocaleDateString(lang)
}

function formatActivityDuration(
  workStartDate: string | null | undefined,
  referenceIso: string,
  lang: string,
): string {
  if (!workStartDate) return '—'
  const start = new Date(`${workStartDate.slice(0, 10)}T00:00:00`)
  const today = new Date(`${referenceIso}T00:00:00`)
  if (Number.isNaN(start.getTime()) || Number.isNaN(today.getTime())) return '—'

  if (start > today) {
    return lang.startsWith('zh') ? '尚未开始' : lang.startsWith('en') ? 'Not started yet' : 'Por iniciar'
  }

  if (start.getTime() === today.getTime()) {
    return lang.startsWith('zh') ? '今天 (0天)' : lang.startsWith('en') ? 'Today (0 days)' : 'Hoje (0 dias)'
  }

  let years = today.getFullYear() - start.getFullYear()
  let months = today.getMonth() - start.getMonth()
  let days = today.getDate() - start.getDate()

  if (days < 0) {
    months -= 1
    days += new Date(today.getFullYear(), today.getMonth(), 0).getDate()
  }
  if (months < 0) {
    years -= 1
    months += 12
  }

  if (lang.startsWith('zh')) {
    return `${years > 0 ? `${years}年` : ''}${months > 0 ? `${months}个月` : ''}${days > 0 ? `${days}天` : ''}` || '今天 (0天)'
  }

  if (lang.startsWith('en')) {
    const parts: string[] = []
    if (years > 0) parts.push(`${years} ${years === 1 ? 'year' : 'years'}`)
    if (months > 0) parts.push(`${months} ${months === 1 ? 'month' : 'months'}`)
    if (days > 0) parts.push(`${days} ${days === 1 ? 'day' : 'days'}`)
    return parts.join(', ') || 'Today (0 days)'
  }

  const parts: string[] = []
  if (years > 0) parts.push(`${years} ${years === 1 ? 'ano' : 'anos'}`)
  if (months > 0) parts.push(`${months} ${months === 1 ? 'mês' : 'meses'}`)
  if (days > 0) parts.push(`${days} ${days === 1 ? 'dia' : 'dias'}`)
  if (parts.length <= 1) return parts[0] ?? 'Hoje (0 dias)'
  const last = parts.pop()
  return `${parts.join(', ')} e ${last}`
}

export function CompanyDetailPage() {
  const { id } = useParams<{ id: string }>()
  const navigate = useNavigate()
  const qc = useQueryClient()
  const { t, i18n } = useTranslation()
  const [searchParams, setSearchParams] = useSearchParams()
  const activeTab = searchParams.get('tab') || 'overview'

  const currentUser = useAuthStore((state) => state.user)
  const canUpdateTenant = hasPermission(currentUser, 'update_tenant')
  const canViewTenantUsers = canUpdateTenant && hasPermission(currentUser, 'view_tenant')

  const [referenceIso] = useState(() => new Date().toISOString().slice(0, 10))
  const [showInssPassword, setShowInssPassword] = useState(false)
  const [copiedKey, setCopiedKey] = useState<string | null>(null)
  const [dossierOpen, setDossierOpen] = useState(false)

  const [editOpen, setEditOpen] = useState(false)
  const [editTab, setEditTab] = useState<'info' | 'address' | 'config'>('info')
  const [logoFile, setLogoFile] = useState<File | null>(null)
  const [logoRemoved, setLogoRemoved] = useState(false)
  const [showEditPassword, setShowEditPassword] = useState(false)
  const [editErrors, setEditErrors] = useState<Record<string, string>>({})
  const [form, setForm] = useState<EditCompanyForm>({
    name: '',
    legal_entity_type: '',
    tax_id: '',
    inss_number: '',
    inss_portal_number: '',
    inss_portal_password: '',
    economic_sector: '',
    email: '',
    billing_email: '',
    phone: '',
    website: '',
    logo_path: '',
    address: '',
    city: '',
    province: 'Luanda',
    country: 'Angola',
    postal_code: '',
    currency: 'AOA',
    locale: 'pt',
    timezone: 'Africa/Luanda',
    work_start_date: '',
    closure_date: '',
    service_type: '',
    status: 'active',
  })

  const tenantQuery = useQuery({
    queryKey: ['superadmin', 'tenants', id, 'detail'],
    queryFn: () => api.get<Tenant>(`superadmin/tenants/${id}`),
    enabled: !!id,
  })

  const departmentsQuery = useQuery({
    queryKey: ['superadmin', 'tenants', id, 'departments'],
    queryFn: () => api.get<Array<Pick<Department, 'id' | 'name' | 'tenant_id'>>>(`superadmin/tenants/${id}/departments`),
    enabled: !!id,
  })

  const usersQuery = useQuery({
    queryKey: ['superadmin', 'tenants', id, 'users'],
    queryFn: () => api.get<TenantUserRow[]>(`superadmin/tenants/${id}/users`),
    enabled: !!id && canViewTenantUsers,
  })

  const invalidateAll = () => {
    void qc.invalidateQueries({ queryKey: ['superadmin'], refetchType: 'all' })
    void qc.invalidateQueries({ queryKey: ['dashboard', 'super-admin'], refetchType: 'all' })
    void qc.invalidateQueries({ queryKey: ['companies', 'accessible'], refetchType: 'all' })
    void qc.invalidateQueries({ queryKey: ['portfolio'], refetchType: 'all' })
    void api
      .get<User>('auth/me')
      .then((freshUser) => useAuthStore.getState().setUser(freshUser))
      .catch(() => {})
  }

  const updateMutation = useMutation({
    mutationFn: async (payload: Record<string, unknown>) => {
      const updated = await api.put<Tenant>(`superadmin/tenants/${id}`, payload)
      if (logoFile) {
        const fd = new FormData()
        fd.append('logo', logoFile)
        return await api.upload<Tenant>(`superadmin/tenants/${id}/logo`, fd)
      }
      return updated
    },
    onSuccess: (updated) => {
      qc.setQueryData(['superadmin', 'tenants', id, 'detail'], updated)
      toast.success(t('superAdminPage.companyUpdated'))
      setLogoFile(null)
      setLogoRemoved(false)
      setEditOpen(false)
      invalidateAll()
    },
    onError: (err) => {
      toast.error(getApiErrorMessage(err, t('superAdminPage.companySaveError')))
    },
  })

  const toggleStatusMutation = useMutation({
    mutationFn: (status: Tenant['status']) =>
      api.put<Tenant>(`superadmin/tenants/${id}`, { status }),
    onSuccess: (updated) => {
      qc.setQueryData(['superadmin', 'tenants', id, 'detail'], updated)
      toast.success(t('superAdminPage.companyStatusUpdated'))
      invalidateAll()
    },
    onError: (err) => {
      toast.error(getApiErrorMessage(err, t('common.error')))
    },
  })

  const editSchema = useMemo(
    () =>
      z.object({
        name: z.string().min(2, t('superAdminPage.validation.nameRequired')),
        email: z.string().email(t('superAdminPage.validation.invalidEmail')).optional().or(z.literal('')),
        billing_email: z.string().email(t('superAdminPage.validation.invalidEmail')).optional().or(z.literal('')),
        website: z.string().url(t('superAdminPage.validation.invalidUrl')).optional().or(z.literal('')),
        logo_path: z.string().url(t('superAdminPage.validation.invalidUrl')).optional().or(z.literal('')),
        currency: z.string().length(3, t('superAdminPage.validation.currencyLength')).optional().or(z.literal('')),
      }),
    [t],
  )

  const openEditDialog = (tenant: Tenant) => {
    setForm({
      name: tenant.name,
      legal_entity_type: tenant.legal_entity_type ?? '',
      tax_id: tenant.tax_id ?? '',
      inss_number: tenant.inss_number ?? '',
      inss_portal_number: tenant.inss_portal_number ?? '',
      inss_portal_password: tenant.inss_portal_password ?? '',
      economic_sector: tenant.economic_sector ?? '',
      email: tenant.email ?? '',
      billing_email: tenant.billing_email ?? '',
      phone: tenant.phone ?? '',
      website: tenant.website ?? '',
      logo_path: tenant.logo_path ?? '',
      address: tenant.address ?? '',
      city: tenant.city ?? '',
      province: tenant.province ?? 'Luanda',
      country: tenant.country ?? 'Angola',
      postal_code: tenant.postal_code ?? '',
      currency: tenant.currency ?? 'AOA',
      locale: tenant.locale ?? 'pt',
      timezone: tenant.timezone ?? 'Africa/Luanda',
      work_start_date: tenant.work_start_date ? tenant.work_start_date.slice(0, 10) : '',
      closure_date: tenant.closure_date ? tenant.closure_date.slice(0, 10) : '',
      service_type: tenant.service_type ?? '',
      status: tenant.status,
    })
    setEditErrors({})
    setEditTab('info')
    setLogoFile(null)
    setLogoRemoved(false)
    setShowEditPassword(false)
    setEditOpen(true)
  }

  const handleSaveEdit = () => {
    const parsed = editSchema.safeParse(form)
    if (!parsed.success) {
      const errs: Record<string, string> = {}
      parsed.error.issues.forEach((issue) => {
        errs[String(issue.path[0] ?? 'form')] = issue.message
      })
      setEditErrors(errs)
      toast.error(parsed.error.issues[0]?.message ?? t('superAdminPage.companySaveError'))
      return
    }
    setEditErrors({})
    updateMutation.mutate({
      ...form,
      email: form.email.trim() || null,
      billing_email: form.billing_email.trim() || null,
      website: form.website.trim() || null,
      logo_path: logoRemoved && !logoFile ? null : (form.logo_path.trim() || null),
      work_start_date: form.work_start_date || null,
      closure_date: form.closure_date || null,
      service_type: form.service_type || null,
      inss_portal_number: form.inss_portal_number.trim() || null,
      inss_portal_password: form.inss_portal_password || null,
    })
  }

  const copyToClipboard = async (value: string, label: string, key: string) => {
    try {
      await navigator.clipboard.writeText(value)
      setCopiedKey(key)
      toast.success(
        t('superAdminPage.copiedValue', {
          label,
          defaultValue: '{{label}} copiado para a área de transferência.',
        }),
      )
      window.setTimeout(() => {
        setCopiedKey((curr) => (curr === key ? null : curr))
      }, 2000)
    } catch {
      toast.error(t('common.error', { defaultValue: 'Erro ao copiar.' }))
    }
  }

  if (tenantQuery.isLoading) {
    return <LoadingState />
  }

  if (tenantQuery.isError || !tenantQuery.data) {
    return (
      <div className="space-y-4">
        <Button variant="outline" size="sm" asChild>
          <Link to="/admin/tenants">
            <ArrowLeft className="mr-1.5 h-3.5 w-3.5" />
            {t('superAdminPage.backToCompanies', { defaultValue: 'Voltar às empresas' })}
          </Link>
        </Button>
        <ErrorState
          message={getApiErrorMessage(
            tenantQuery.error,
            t('superAdminPage.companyNotFound', { defaultValue: 'Não foi possível carregar os detalhes da empresa.' }),
          )}
          onRetry={() => void tenantQuery.refetch()}
        />
      </div>
    )
  }

  const tenant = tenantQuery.data
  const departments = departmentsQuery.data ?? []
  const users = usersQuery.data ?? []
  const activityDuration = formatActivityDuration(tenant.work_start_date, referenceIso, i18n.language)
  const workStartFormatted = formatDateOnly(tenant.work_start_date, i18n.language)

  const handleTabChange = (nextTab: string) => {
    setSearchParams({ tab: nextTab }, { replace: true })
  }

  return (
    <div className="space-y-6">
      {/* Breadcrumb — Padrão EmployeeDetailPage */}
      <div className="flex flex-wrap items-center justify-between gap-3">
        <div className="flex items-center gap-2 text-sm text-muted-foreground">
          <Button
            variant="ghost"
            size="icon-sm"
            aria-label={t('superAdminPage.backToCompanies', { defaultValue: 'Voltar às empresas' })}
            asChild
          >
            <Link to="/admin/tenants">
              <ArrowLeft className="h-4 w-4" />
            </Link>
          </Button>
          <Link to="/admin/tenants" className="hover:text-foreground transition-colors">
            {t('superAdminPage.pageTitle')}
          </Link>
          <ChevronRight className="h-3.5 w-3.5" />
          <span className="font-semibold text-foreground">{tenant.name}</span>
        </div>
        <Button variant="outline" size="sm" asChild>
          <Link to="/admin/tenants">
            <ArrowLeft className="mr-1.5 h-3.5 w-3.5" />
            {t('superAdminPage.backToCompanies', { defaultValue: 'Voltar às empresas' })}
          </Link>
        </Button>
      </div>

      {/* Hero Header — Padrão EmployeeDetailPage */}
      <Card className="border-border/80 shadow-xs bg-card">
        <CardContent className="p-6">
          <div className="flex flex-col lg:flex-row lg:items-center justify-between gap-6">
            <div className="flex flex-col sm:flex-row items-center sm:items-center gap-5 text-center sm:text-left">
              <div className="relative shrink-0">
                <div className="flex h-20 w-20 items-center justify-center overflow-hidden rounded-2xl bg-primary/10 text-primary ring-2 ring-border shadow-xs">
                  {tenant.logo_path ? (
                    <img src={tenant.logo_path} alt={tenant.name} className="h-full w-full object-contain p-1.5" />
                  ) : (
                    <Building2 className="h-9 w-9" />
                  )}
                </div>
                <span
                  className={`absolute bottom-0.5 right-0.5 h-3.5 w-3.5 rounded-full ring-2 ring-background ${
                    tenant.status === 'active'
                      ? 'bg-emerald-500'
                      : tenant.status === 'suspended'
                        ? 'bg-amber-500'
                        : 'bg-muted-foreground'
                  }`}
                  title={t(`superAdminPage.tenantStatuses.${tenant.status}`, { defaultValue: tenant.status })}
                />
              </div>

              <div className="min-w-0">
                <div className="flex flex-wrap items-center justify-center sm:justify-start gap-2">
                  <h1 className="text-2xl font-bold tracking-tight text-foreground">{tenant.name}</h1>
                  <Badge variant="outline" className="font-mono text-xs">
                    {tenant.slug}
                  </Badge>
                  <Badge variant="outline" className={`font-medium ${STATUS_BADGE_CLASSES[tenant.status] ?? ''}`}>
                    {t(`superAdminPage.tenantStatuses.${tenant.status}`, { defaultValue: tenant.status })}
                  </Badge>
                  {tenant.legal_entity_type && (
                    <Badge variant="secondary" className="text-xs uppercase">
                      {tenant.legal_entity_type}
                    </Badge>
                  )}
                </div>

                <p className="mt-1.5 text-sm text-muted-foreground">
                  <span className="font-medium text-foreground">
                    {t('superAdminPage.taxIdShort')}: {tenant.tax_id || '—'}
                  </span>
                  <span className="mx-1.5">·</span>
                  <span>
                    {t('superAdminPage.inssNumberLabel')}: {tenant.inss_number || '—'}
                  </span>
                  {tenant.economic_sector && (
                    <>
                      <span className="mx-1.5">·</span>
                      <span>{tenant.economic_sector}</span>
                    </>
                  )}
                </p>

                <div className="flex flex-wrap items-center justify-center sm:justify-start gap-2 mt-3">
                  {tenant.email && (
                    <a
                      href={`mailto:${tenant.email}`}
                      className="inline-flex items-center gap-1.5 rounded-full border border-border bg-muted/40 px-3 py-1 text-xs text-muted-foreground hover:text-foreground hover:bg-muted transition-colors"
                    >
                      <Mail className="h-3 w-3 text-primary" />
                      {tenant.email}
                    </a>
                  )}
                  {tenant.phone && (
                    <a
                      href={`tel:${tenant.phone}`}
                      className="inline-flex items-center gap-1.5 rounded-full border border-border bg-muted/40 px-3 py-1 text-xs text-muted-foreground hover:text-foreground hover:bg-muted transition-colors"
                    >
                      <Phone className="h-3 w-3 text-primary" />
                      {tenant.phone}
                    </a>
                  )}
                  {(tenant.province || tenant.city || tenant.country) && (
                    <span className="inline-flex items-center gap-1.5 rounded-full border border-border bg-muted/40 px-3 py-1 text-xs text-muted-foreground">
                      <MapPin className="h-3 w-3 text-primary" />
                      {[tenant.city || tenant.province, tenant.country].filter(Boolean).join(', ')}
                    </span>
                  )}
                  {tenant.website && (
                    <a
                      href={tenant.website}
                      target="_blank"
                      rel="noreferrer"
                      className="inline-flex items-center gap-1.5 rounded-full border border-border bg-muted/40 px-3 py-1 text-xs text-muted-foreground hover:text-foreground hover:bg-muted transition-colors"
                    >
                      <ExternalLink className="h-3 w-3 text-primary" />
                      {tenant.website}
                    </a>
                  )}
                </div>
              </div>
            </div>

            <div className="flex flex-wrap items-center justify-center lg:justify-end gap-2 shrink-0">
              {canUpdateTenant && (
                <>
                  <Button size="sm" variant="outline" className="gap-1.5" onClick={() => openEditDialog(tenant)}>
                    <Pencil className="h-3.5 w-3.5" />
                    {t('superAdminPage.editCompany')}
                  </Button>
                  <Button
                    size="sm"
                    variant="outline"
                    className="gap-1.5"
                    disabled={toggleStatusMutation.isPending}
                    onClick={() =>
                      toggleStatusMutation.mutate(tenant.status === 'active' ? 'inactive' : 'active')
                    }
                  >
                    <Power
                      className={`h-3.5 w-3.5 ${
                        tenant.status === 'active' ? 'text-amber-600' : 'text-emerald-600'
                      }`}
                    />
                    {tenant.status === 'active'
                      ? t('superAdminPage.deactivateCompany', { defaultValue: 'Desativar empresa' })
                      : t('superAdminPage.activateCompany', { defaultValue: 'Ativar empresa' })}
                  </Button>
                </>
              )}
              <Button size="sm" variant="outline" className="gap-1.5" onClick={() => setDossierOpen(true)}>
                <FileSpreadsheet className="h-3.5 w-3.5 text-primary" />
                {t('companyReports.dossierRowAction', { defaultValue: 'Gerar Dossiê Completo PDF' })}
              </Button>
              <Button
                size="sm"
                className="gap-1.5"
                onClick={() => {
                  localStorage.setItem('hrms_selected_tenant', String(tenant.id))
                  navigate('/')
                  window.location.reload()
                }}
              >
                <ArrowUpRight className="h-3.5 w-3.5" />
                {t('superAdminPage.openTenantPanel')}
              </Button>
            </div>
          </div>
        </CardContent>
      </Card>

      {/* KPI Strip */}
      <div className="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
        <KpiCard
          label={t('superAdminPage.employeesCol')}
          value={tenant.stats?.employees ?? 0}
          icon={Users}
          accent="primary"
        />
        <KpiCard
          label={t('superAdminPage.departmentsCol')}
          value={tenant.stats?.departments ?? departments.length}
          icon={Layers}
          accent="info"
        />
        <KpiCard
          label={t('superAdminPage.usersCol', { defaultValue: 'Utilizadores' })}
          value={tenant.stats?.users ?? users.length}
          icon={ShieldCheck}
          accent="success"
        />
        <KpiCard
          label={
            tenant.work_start_date
              ? `${t('superAdminPage.activityDurationLabel', { defaultValue: 'Tempo de actividade' })} (${workStartFormatted})`
              : t('superAdminPage.activityDurationLabel', { defaultValue: 'Tempo de actividade' })
          }
          value={activityDuration}
          icon={Clock}
          accent="neutral"
        />
      </div>

      {/* Navegação por Secções (sem Tabs) */}
      <div className="space-y-4">
        <div className="flex flex-wrap gap-2">
          <Button
            type="button"
            size="sm"
            variant={activeTab === 'overview' ? 'default' : 'outline'}
            className="gap-2"
            onClick={() => handleTabChange('overview')}
          >
            <Briefcase className="h-4 w-4" />
            {t('superAdminPage.tabOverview', { defaultValue: 'Visão Geral' })}
          </Button>
          <Button
            type="button"
            size="sm"
            variant={activeTab === 'inss' ? 'default' : 'outline'}
            className="gap-2"
            onClick={() => handleTabChange('inss')}
          >
            <KeyRound className="h-4 w-4" />
            {t('superAdminPage.tabInssPortal', { defaultValue: 'Portal INSS' })}
          </Button>
          <Button
            type="button"
            size="sm"
            variant={activeTab === 'structure' ? 'default' : 'outline'}
            className="gap-2"
            onClick={() => handleTabChange('structure')}
          >
            <Layers className="h-4 w-4" />
            {t('superAdminPage.tabStructure', { defaultValue: 'Estrutura' })}
          </Button>
          {canViewTenantUsers && (
            <Button
              type="button"
              size="sm"
              variant={activeTab === 'users' ? 'default' : 'outline'}
              className="gap-2"
              onClick={() => handleTabChange('users')}
            >
              <Users className="h-4 w-4" />
              {t('superAdminPage.tabUsers', { defaultValue: 'Utilizadores' })} ({users.length})
            </Button>
          )}
        </div>

        {activeTab === 'overview' && (
          <div className="space-y-4">
          <div className="grid gap-4 md:grid-cols-2">
            {/* Identificação & Fiscalidade */}
            <Card>
              <CardHeader className="pb-3">
                <CardTitle className="flex items-center gap-2 text-sm font-semibold uppercase tracking-wide text-primary">
                  <Briefcase className="h-4 w-4" />
                  {t('superAdminPage.profileIdentificationSection', { defaultValue: 'Identificação & Fiscalidade' })}
                </CardTitle>
              </CardHeader>
              <CardContent>
                <dl className="grid grid-cols-2 gap-x-4 gap-y-3 text-sm">
                  <div>
                    <dt className="text-xs text-muted-foreground">{t('superAdminPage.companyNameLabel')}</dt>
                    <dd className="font-medium break-words">{tenant.name}</dd>
                  </div>
                  <div>
                    <dt className="text-xs text-muted-foreground">{t('superAdminPage.slugLabel')}</dt>
                    <dd className="font-mono text-xs break-all">{tenant.slug}</dd>
                  </div>
                  <div>
                    <dt className="text-xs text-muted-foreground">{t('superAdminPage.legalEntityTypeLabel')}</dt>
                    <dd className="font-medium">
                      {tenant.legal_entity_type
                        ? t(`superAdminPage.legalEntityTypes.${tenant.legal_entity_type}`, {
                            defaultValue: tenant.legal_entity_type.toUpperCase(),
                          })
                        : '—'}
                    </dd>
                  </div>
                  <div>
                    <dt className="text-xs text-muted-foreground">{t('superAdminPage.economicSectorLabel')}</dt>
                    <dd className="font-medium">{tenant.economic_sector || '—'}</dd>
                  </div>
                  <div>
                    <dt className="text-xs text-muted-foreground">{t('superAdminPage.taxIdShort')}</dt>
                    <dd className="font-mono text-xs">{tenant.tax_id || '—'}</dd>
                  </div>
                  <div>
                    <dt className="text-xs text-muted-foreground">{t('superAdminPage.inssNumberLabel')}</dt>
                    <dd className="font-mono text-xs">{tenant.inss_number || '—'}</dd>
                  </div>
                  <div>
                    <dt className="text-xs text-muted-foreground">
                      {t('superAdminPage.workStartDateCol', { defaultValue: 'Início de trabalho' })}
                    </dt>
                    <dd className="font-medium">{workStartFormatted}</dd>
                  </div>
                  <div>
                    <dt className="text-xs text-muted-foreground">
                      {t('superAdminPage.activityDurationLabel', { defaultValue: 'Tempo de actividade' })}
                    </dt>
                    <dd className="font-medium">{activityDuration}</dd>
                  </div>
                </dl>
              </CardContent>
            </Card>

            {/* Credenciais Portal INSS */}
            <Card className="border-primary/25 bg-primary/5">
              <CardHeader className="flex flex-row items-center justify-between space-y-0 pb-3">
                <CardTitle className="flex items-center gap-2 text-sm font-semibold uppercase tracking-wide text-primary">
                  <KeyRound className="h-4 w-4" />
                  {t('superAdminPage.profileInssPortalSection', { defaultValue: 'Credenciais de Acesso ao Portal INSS' })}
                </CardTitle>
                {canUpdateTenant && (
                  <Button type="button" size="sm" variant="ghost" className="h-7 px-2 text-xs" onClick={() => openEditDialog(tenant)}>
                    <Pencil className="mr-1 h-3 w-3" />
                    {t('common.edit', { defaultValue: 'Editar' })}
                  </Button>
                )}
              </CardHeader>
              <CardContent className="space-y-3">
                {!tenant.inss_portal_number && !tenant.inss_portal_password ? (
                  <div className="rounded-md border border-dashed bg-background/80 p-4 text-xs text-muted-foreground">
                    {t('superAdminPage.inssPortalNotConfigured', {
                      defaultValue: 'Credenciais do Portal INSS ainda não configuradas.',
                    })}
                  </div>
                ) : (
                  <>
                    <div className="rounded-md border bg-background p-3">
                      <p className="text-xs text-muted-foreground">
                        {t('superAdminPage.inssPortalNumberLabel', { defaultValue: 'Nº de acesso ao Portal INSS' })}
                      </p>
                      <div className="mt-1 flex items-center justify-between gap-2">
                        <span className="font-mono text-sm font-semibold break-all">
                          {tenant.inss_portal_number || t('superAdminPage.notConfigured', { defaultValue: 'Não definido' })}
                        </span>
                        {tenant.inss_portal_number && (
                          <Button
                            type="button"
                            size="sm"
                            variant="ghost"
                            className="h-7 px-2 shrink-0"
                            title={t('superAdminPage.copyValue', { defaultValue: 'Copiar' })}
                            onClick={() =>
                              void copyToClipboard(
                                tenant.inss_portal_number!,
                                t('superAdminPage.inssPortalNumberLabel', { defaultValue: 'Nº de acesso ao Portal INSS' }),
                                'overview_number',
                              )
                            }
                          >
                            {copiedKey === 'overview_number' ? (
                              <Check className="h-3.5 w-3.5 text-emerald-600" />
                            ) : (
                              <Copy className="h-3.5 w-3.5" />
                            )}
                          </Button>
                        )}
                      </div>
                    </div>

                    <div className="rounded-md border bg-background p-3">
                      <p className="text-xs text-muted-foreground">
                        {t('superAdminPage.inssPortalPasswordLabel', { defaultValue: 'Senha do Portal INSS' })}
                      </p>
                      <div className="mt-1 flex items-center justify-between gap-2">
                        <span className="font-mono text-sm font-semibold break-all">
                          {tenant.inss_portal_password
                            ? showInssPassword
                              ? tenant.inss_portal_password
                              : '••••••••••••'
                            : t('superAdminPage.notConfigured', { defaultValue: 'Não definido' })}
                        </span>
                        {tenant.inss_portal_password && (
                          <div className="flex items-center gap-1 shrink-0">
                            <Button
                              type="button"
                              size="sm"
                              variant="ghost"
                              className="h-7 px-2"
                              aria-label={
                                showInssPassword
                                  ? t('superAdminPage.hidePassword', { defaultValue: 'Ocultar senha' })
                                  : t('superAdminPage.showPassword', { defaultValue: 'Mostrar senha' })
                              }
                              onClick={() => setShowInssPassword((prev) => !prev)}
                            >
                              {showInssPassword ? <EyeOff className="h-3.5 w-3.5" /> : <Eye className="h-3.5 w-3.5" />}
                            </Button>
                            <Button
                              type="button"
                              size="sm"
                              variant="ghost"
                              className="h-7 px-2"
                              title={t('superAdminPage.copyValue', { defaultValue: 'Copiar' })}
                              onClick={() =>
                                void copyToClipboard(
                                  tenant.inss_portal_password!,
                                  t('superAdminPage.inssPortalPasswordLabel', { defaultValue: 'Senha do Portal INSS' }),
                                  'overview_password',
                                )
                              }
                            >
                              {copiedKey === 'overview_password' ? (
                                <Check className="h-3.5 w-3.5 text-emerald-600" />
                              ) : (
                                <Copy className="h-3.5 w-3.5" />
                              )}
                            </Button>
                          </div>
                        )}
                      </div>
                    </div>
                  </>
                )}
              </CardContent>
            </Card>

            {/* Contactos & Localização */}
            <Card>
              <CardHeader className="pb-3">
                <CardTitle className="flex items-center gap-2 text-sm font-semibold uppercase tracking-wide text-primary">
                  <MapPin className="h-4 w-4" />
                  {t('superAdminPage.profileContactLocationSection', { defaultValue: 'Contactos & Localização' })}
                </CardTitle>
              </CardHeader>
              <CardContent>
                <dl className="grid grid-cols-2 gap-x-4 gap-y-3 text-sm">
                  <div>
                    <dt className="text-xs text-muted-foreground">{t('superAdminPage.email')}</dt>
                    <dd className="font-medium break-all">{tenant.email || '—'}</dd>
                  </div>
                  <div>
                    <dt className="text-xs text-muted-foreground">
                      {t('superAdminPage.billingEmailLabel', { defaultValue: 'Email de faturação' })}
                    </dt>
                    <dd className="font-medium break-all">{tenant.billing_email || '—'}</dd>
                  </div>
                  <div>
                    <dt className="text-xs text-muted-foreground">{t('superAdminPage.phoneLabel')}</dt>
                    <dd className="font-medium">{tenant.phone || '—'}</dd>
                  </div>
                  <div>
                    <dt className="text-xs text-muted-foreground">{t('superAdminPage.websiteLabel')}</dt>
                    <dd className="font-medium break-all">{tenant.website || '—'}</dd>
                  </div>
                  <div className="col-span-2">
                    <dt className="text-xs text-muted-foreground">{t('superAdminPage.addressLabel')}</dt>
                    <dd className="font-medium">{tenant.address || '—'}</dd>
                  </div>
                  <div>
                    <dt className="text-xs text-muted-foreground">{t('superAdminPage.cityLabel')}</dt>
                    <dd className="font-medium">{tenant.city || '—'}</dd>
                  </div>
                  <div>
                    <dt className="text-xs text-muted-foreground">{t('superAdminPage.provinceLabel')}</dt>
                    <dd className="font-medium">{tenant.province || '—'}</dd>
                  </div>
                  <div>
                    <dt className="text-xs text-muted-foreground">{t('superAdminPage.postalCodeLabel')}</dt>
                    <dd className="font-medium">{tenant.postal_code || '—'}</dd>
                  </div>
                  <div>
                    <dt className="text-xs text-muted-foreground">{t('superAdminPage.countryLabel')}</dt>
                    <dd className="font-medium">{tenant.country || '—'}</dd>
                  </div>
                </dl>
              </CardContent>
            </Card>

            {/* Configurações & Plataforma */}
            <Card>
              <CardHeader className="pb-3">
                <CardTitle className="flex items-center gap-2 text-sm font-semibold uppercase tracking-wide text-primary">
                  <Globe2 className="h-4 w-4" />
                  {t('superAdminPage.profileConfigPlatformSection', { defaultValue: 'Configurações & Plataforma' })}
                </CardTitle>
              </CardHeader>
              <CardContent>
                <dl className="grid grid-cols-2 gap-x-4 gap-y-3 text-sm">
                  <div>
                    <dt className="text-xs text-muted-foreground">{t('superAdminPage.currencyLabel')}</dt>
                    <dd className="font-medium">{tenant.currency || 'AOA'}</dd>
                  </div>
                  <div>
                    <dt className="text-xs text-muted-foreground">{t('superAdminPage.localeLabel')}</dt>
                    <dd className="font-medium uppercase">{tenant.locale || 'pt'}</dd>
                  </div>
                  <div className="col-span-2">
                    <dt className="text-xs text-muted-foreground">{t('superAdminPage.timezoneLabel')}</dt>
                    <dd className="font-medium">{tenant.timezone || 'Africa/Luanda'}</dd>
                  </div>
                  <div>
                    <dt className="text-xs text-muted-foreground">
                      {t('superAdminPage.subscriptionPlanLabel', { defaultValue: 'Plano / Subscrição' })}
                    </dt>
                    <dd className="font-medium">
                      {tenant.subscription?.plan_name
                        ? `${tenant.subscription.plan_name} (${tenant.subscription.status})`
                        : '—'}
                    </dd>
                  </div>
                  <div>
                    <dt className="text-xs text-muted-foreground">
                      {t('superAdminPage.managedByLabel', { defaultValue: 'Empresa gestora' })}
                    </dt>
                    <dd className="font-medium">{tenant.managed_by?.manager_tenant_name || '—'}</dd>
                  </div>
                  <div>
                    <dt className="text-xs text-muted-foreground">{t('superAdminPage.createdAtCol')}</dt>
                    <dd className="font-medium">{formatDateOnly(tenant.created_at, i18n.language)}</dd>
                  </div>
                  <div>
                    <dt className="text-xs text-muted-foreground">
                      {t('superAdminPage.updatedAtLabel', { defaultValue: 'Última atualização' })}
                    </dt>
                    <dd className="font-medium">{formatDateOnly(tenant.updated_at, i18n.language)}</dd>
                  </div>
                </dl>
              </CardContent>
            </Card>
          </div>
          </div>
        )}

        {activeTab === 'inss' && (
          <div className="space-y-4">
          <Card>
            <CardHeader className="flex flex-row items-center justify-between space-y-0">
              <div>
                <CardTitle className="text-base">
                  {t('superAdminPage.profileInssPortalSection', { defaultValue: 'Credenciais de Acesso ao Portal INSS' })}
                </CardTitle>
                <CardDescription>
                  {t('superAdminPage.inssPortalSectionHint', {
                    defaultValue: 'Credenciais da empresa no portal oficial do INSS para consulta rápida.',
                  })}
                </CardDescription>
              </div>
              {canUpdateTenant && (
                <Button size="sm" variant="outline" onClick={() => openEditDialog(tenant)}>
                  <Pencil className="mr-1.5 h-3.5 w-3.5" />
                  {t('superAdminPage.editCompany')}
                </Button>
              )}
            </CardHeader>
            <CardContent className="grid gap-4 md:grid-cols-3">
              <div className="rounded-lg border p-4">
                <p className="text-xs text-muted-foreground">{t('superAdminPage.inssNumberLabel')}</p>
                <div className="mt-1.5 flex items-center justify-between gap-2">
                  <span className="font-mono text-sm font-semibold">{tenant.inss_number || '—'}</span>
                  {tenant.inss_number && (
                    <Button
                      type="button"
                      size="sm"
                      variant="ghost"
                      className="h-7 px-2"
                      onClick={() =>
                        void copyToClipboard(tenant.inss_number!, t('superAdminPage.inssNumberLabel'), 'tab_inss_num')
                      }
                    >
                      {copiedKey === 'tab_inss_num' ? <Check className="h-3.5 w-3.5 text-emerald-600" /> : <Copy className="h-3.5 w-3.5" />}
                    </Button>
                  )}
                </div>
              </div>

              <div className="rounded-lg border border-primary/25 bg-primary/5 p-4">
                <p className="text-xs text-muted-foreground">
                  {t('superAdminPage.inssPortalNumberLabel', { defaultValue: 'Nº de acesso ao Portal INSS' })}
                </p>
                <div className="mt-1.5 flex items-center justify-between gap-2">
                  <span className="font-mono text-sm font-semibold break-all">
                    {tenant.inss_portal_number || t('superAdminPage.notConfigured', { defaultValue: 'Não definido' })}
                  </span>
                  {tenant.inss_portal_number && (
                    <Button
                      type="button"
                      size="sm"
                      variant="ghost"
                      className="h-7 px-2 shrink-0"
                      onClick={() =>
                        void copyToClipboard(
                          tenant.inss_portal_number!,
                          t('superAdminPage.inssPortalNumberLabel', { defaultValue: 'Nº de acesso ao Portal INSS' }),
                          'tab_portal_num',
                        )
                      }
                    >
                      {copiedKey === 'tab_portal_num' ? <Check className="h-3.5 w-3.5 text-emerald-600" /> : <Copy className="h-3.5 w-3.5" />}
                    </Button>
                  )}
                </div>
              </div>

              <div className="rounded-lg border border-primary/25 bg-primary/5 p-4">
                <p className="text-xs text-muted-foreground">
                  {t('superAdminPage.inssPortalPasswordLabel', { defaultValue: 'Senha do Portal INSS' })}
                </p>
                <div className="mt-1.5 flex items-center justify-between gap-2">
                  <span className="font-mono text-sm font-semibold break-all">
                    {tenant.inss_portal_password
                      ? showInssPassword
                        ? tenant.inss_portal_password
                        : '••••••••••••'
                      : t('superAdminPage.notConfigured', { defaultValue: 'Não definido' })}
                  </span>
                  {tenant.inss_portal_password && (
                    <div className="flex items-center gap-1 shrink-0">
                      <Button
                        type="button"
                        size="sm"
                        variant="ghost"
                        className="h-7 px-2"
                        onClick={() => setShowInssPassword((prev) => !prev)}
                      >
                        {showInssPassword ? <EyeOff className="h-3.5 w-3.5" /> : <Eye className="h-3.5 w-3.5" />}
                      </Button>
                      <Button
                        type="button"
                        size="sm"
                        variant="ghost"
                        className="h-7 px-2"
                        onClick={() =>
                          void copyToClipboard(
                            tenant.inss_portal_password!,
                            t('superAdminPage.inssPortalPasswordLabel', { defaultValue: 'Senha do Portal INSS' }),
                            'tab_portal_pwd',
                          )
                        }
                      >
                        {copiedKey === 'tab_portal_pwd' ? <Check className="h-3.5 w-3.5 text-emerald-600" /> : <Copy className="h-3.5 w-3.5" />}
                      </Button>
                    </div>
                  )}
                </div>
              </div>
            </CardContent>
          </Card>
          </div>
        )}

        {activeTab === 'structure' && (
          <div className="space-y-4">
          <Card>
            <CardHeader>
              <CardTitle className="text-base">{t('superAdminPage.departmentsCol')}</CardTitle>
              <CardDescription>
                {tenant.managed_by?.manager_tenant_name
                  ? `${t('superAdminPage.managedByLabel', { defaultValue: 'Empresa gestora' })}: ${tenant.managed_by.manager_tenant_name}`
                  : tenant.name}
              </CardDescription>
            </CardHeader>
            <CardContent>
              {departmentsQuery.isLoading ? (
                <div className="flex justify-center p-6">
                  <Loader2 className="h-5 w-5 animate-spin text-muted-foreground" />
                </div>
              ) : departments.length === 0 ? (
                <p className="text-sm text-muted-foreground">
                  {t('superAdminPage.noDepartmentsFound', { defaultValue: 'Nenhum departamento registado nesta empresa.' })}
                </p>
              ) : (
                <div className="grid gap-2 sm:grid-cols-2 lg:grid-cols-3">
                  {departments.map((dept) => (
                    <div key={dept.id} className="flex items-center gap-2.5 rounded-md border bg-muted/20 px-3 py-2.5 text-sm">
                      <Layers className="h-4 w-4 text-primary shrink-0" />
                      <span className="font-medium truncate">{dept.name}</span>
                    </div>
                  ))}
                </div>
              )}
            </CardContent>
          </Card>
          </div>
        )}

        {canViewTenantUsers && activeTab === 'users' && (
          <div className="space-y-4">
            <Card>
              <CardHeader>
                <CardTitle className="text-base">{t('superAdminPage.tabUsers', { defaultValue: 'Utilizadores' })}</CardTitle>
              </CardHeader>
              <CardContent>
                {usersQuery.isLoading ? (
                  <div className="flex justify-center p-6">
                    <Loader2 className="h-5 w-5 animate-spin text-muted-foreground" />
                  </div>
                ) : users.length === 0 ? (
                  <p className="text-sm text-muted-foreground">
                    {t('superAdminPage.noUsersFound', { defaultValue: 'Nenhum utilizador associado a esta empresa.' })}
                  </p>
                ) : (
                  <div className="overflow-x-auto rounded-md border">
                    <table className="w-full text-sm">
                      <thead className="bg-muted/50 text-left text-xs text-muted-foreground">
                        <tr>
                          <th className="px-3 py-2.5 font-medium">{t('superAdminPage.name')}</th>
                          <th className="px-3 py-2.5 font-medium">{t('superAdminPage.email')}</th>
                          <th className="px-3 py-2.5 font-medium">{t('superAdminPage.role')}</th>
                          <th className="px-3 py-2.5 font-medium">{t('superAdminPage.status')}</th>
                        </tr>
                      </thead>
                      <tbody className="divide-y divide-border">
                        {users.map((u) => (
                          <tr key={u.id} className="hover:bg-muted/30">
                            <td className="px-3 py-2.5 font-medium">{u.name}</td>
                            <td className="px-3 py-2.5 text-muted-foreground">{u.email}</td>
                            <td className="px-3 py-2.5">
                              <div className="flex flex-wrap gap-1">
                                {(u.roles ?? []).map((role) => (
                                  <Badge key={role} variant="secondary" className="text-xs">
                                    {role}
                                  </Badge>
                                ))}
                              </div>
                            </td>
                            <td className="px-3 py-2.5">
                              <Badge variant={u.is_active ? 'success' : 'secondary'}>
                                {u.is_active ? t('superAdminPage.active') : t('superAdminPage.inactive')}
                              </Badge>
                            </td>
                          </tr>
                        ))}
                      </tbody>
                    </table>
                  </div>
                )}
              </CardContent>
            </Card>
          </div>
        )}
      </div>

      {/* Dialog: Editar Empresa */}
      <Dialog open={editOpen} onOpenChange={setEditOpen}>
        <DialogContent className="sm:max-w-[820px] w-[95vw] h-[680px] max-h-[90vh] flex flex-col p-0 overflow-hidden gap-0">
          <div className="px-6 pt-6 pb-3 border-b bg-background shrink-0">
            <DialogHeader className="mb-3">
              <DialogTitle className="text-lg">{t('superAdminPage.editCompany')}</DialogTitle>
              <DialogDescription className="text-xs">{t('superAdminPage.editCompanyDescription')}</DialogDescription>
            </DialogHeader>
            <div className="flex gap-1 rounded-lg bg-muted p-1">
              {[
                { id: 'info' as const, label: t('superAdminPage.formTabs.info') },
                { id: 'address' as const, label: t('superAdminPage.formTabs.address') },
                { id: 'config' as const, label: t('superAdminPage.formTabs.config') },
              ].map((tab) => (
                <button
                  key={tab.id}
                  type="button"
                  onClick={() => setEditTab(tab.id)}
                  className={`flex-1 rounded-md px-3 py-1.5 text-xs font-medium transition-colors ${
                    editTab === tab.id ? 'bg-background shadow-sm text-foreground' : 'text-muted-foreground hover:text-foreground'
                  }`}
                >
                  {tab.label}
                </button>
              ))}
            </div>
          </div>

          <div className="flex-1 overflow-y-auto px-6 py-5">
            {editTab === 'info' && (
              <div className="space-y-4">
                <div className="grid gap-4 sm:grid-cols-2">
                  <div className="space-y-1.5">
                    <Label>{t('superAdminPage.companyNameLabel')} *</Label>
                    <Input value={form.name} onChange={(e) => setForm({ ...form, name: e.target.value })} />
                    {editErrors.name && <p className="text-xs text-destructive">{editErrors.name}</p>}
                  </div>
                  <div className="space-y-1.5">
                    <Label>{t('superAdminPage.slugLabel')}</Label>
                    <Input value={tenant.slug} disabled />
                  </div>
                </div>

                <div className="grid gap-4 sm:grid-cols-2">
                  <div className="space-y-1.5">
                    <Label>{t('superAdminPage.legalEntityTypeLabel')}</Label>
                    <select
                      className="h-9 w-full rounded-md border border-input bg-transparent px-3 text-sm"
                      value={form.legal_entity_type}
                      onChange={(e) => setForm({ ...form, legal_entity_type: e.target.value })}
                    >
                      <option value="">{t('superAdminPage.selectPlaceholder')}</option>
                      {LEGAL_ENTITY_TYPE_VALUES.map((val) => (
                        <option key={val} value={val}>
                          {t(`superAdminPage.legalEntityTypes.${val}`)}
                        </option>
                      ))}
                    </select>
                  </div>
                  <div className="space-y-1.5">
                    <Label>{t('superAdminPage.economicSectorLabel')}</Label>
                    <select
                      className="h-9 w-full rounded-md border border-input bg-transparent px-3 text-sm"
                      value={form.economic_sector}
                      onChange={(e) => setForm({ ...form, economic_sector: e.target.value })}
                    >
                      <option value="">{t('superAdminPage.selectPlaceholder')}</option>
                      {ECONOMIC_SECTORS.map((s) => (
                        <option key={s.value} value={s.value}>
                          {t(`superAdminPage.economicSectors.${s.key}`)}
                        </option>
                      ))}
                    </select>
                  </div>
                </div>

                <div className="grid gap-4 sm:grid-cols-2">
                  <div className="space-y-1.5">
                    <Label className="flex items-center gap-1.5">
                      <Hash className="h-3.5 w-3.5 text-muted-foreground" />
                      {t('superAdminPage.taxIdLabel')}
                    </Label>
                    <Input
                      value={form.tax_id}
                      onChange={(e) => setForm({ ...form, tax_id: e.target.value.replace(/\D/g, '').slice(0, 10) })}
                    />
                  </div>
                  <div className="space-y-1.5">
                    <Label className="flex items-center gap-1.5">
                      <Hash className="h-3.5 w-3.5 text-muted-foreground" />
                      {t('superAdminPage.inssNumberLabel')}
                    </Label>
                    <Input value={form.inss_number} onChange={(e) => setForm({ ...form, inss_number: e.target.value })} />
                  </div>
                </div>

                <div className="rounded-lg border border-primary/20 bg-primary/5 p-3.5 space-y-3">
                  <p className="flex items-center gap-1.5 text-xs font-semibold text-foreground">
                    <KeyRound className="h-3.5 w-3.5 text-primary" />
                    {t('superAdminPage.inssPortalSectionTitle', { defaultValue: 'Acesso ao Portal do INSS' })}
                  </p>
                  <div className="grid gap-3 sm:grid-cols-2">
                    <div className="space-y-1.5">
                      <Label className="text-xs">
                        {t('superAdminPage.inssPortalNumberLabel', { defaultValue: 'Nº de acesso ao Portal INSS' })}
                      </Label>
                      <Input
                        value={form.inss_portal_number}
                        onChange={(e) => setForm({ ...form, inss_portal_number: e.target.value })}
                      />
                    </div>
                    <div className="space-y-1.5">
                      <Label className="text-xs">
                        {t('superAdminPage.inssPortalPasswordLabel', { defaultValue: 'Senha do Portal INSS' })}
                      </Label>
                      <div className="relative">
                        <Input
                          type={showEditPassword ? 'text' : 'password'}
                          autoComplete="new-password"
                          className="pr-9"
                          value={form.inss_portal_password}
                          onChange={(e) => setForm({ ...form, inss_portal_password: e.target.value })}
                        />
                        <button
                          type="button"
                          className="absolute right-2.5 top-1/2 -translate-y-1/2 text-muted-foreground hover:text-foreground"
                          aria-label={
                            showEditPassword
                              ? t('superAdminPage.hidePassword', { defaultValue: 'Ocultar senha' })
                              : t('superAdminPage.showPassword', { defaultValue: 'Mostrar senha' })
                          }
                          onClick={() => setShowEditPassword((prev) => !prev)}
                        >
                          {showEditPassword ? <EyeOff className="h-4 w-4" /> : <Eye className="h-4 w-4" />}
                        </button>
                      </div>
                    </div>
                  </div>
                </div>

                <div className="grid gap-4 sm:grid-cols-2">
                  <div className="space-y-1.5">
                    <Label>{t('superAdminPage.email')}</Label>
                    <Input type="email" value={form.email} onChange={(e) => setForm({ ...form, email: e.target.value })} />
                    {editErrors.email && <p className="text-xs text-destructive">{editErrors.email}</p>}
                  </div>
                  <div className="space-y-1.5">
                    <Label>{t('superAdminPage.billingEmailLabel', { defaultValue: 'Email de faturação' })}</Label>
                    <Input type="email" value={form.billing_email} onChange={(e) => setForm({ ...form, billing_email: e.target.value })} />
                    {editErrors.billing_email && <p className="text-xs text-destructive">{editErrors.billing_email}</p>}
                  </div>
                </div>

                <div className="grid gap-4 sm:grid-cols-2">
                  <div className="space-y-1.5">
                    <Label>{t('superAdminPage.phoneLabel')}</Label>
                    <Input value={form.phone} onChange={(e) => setForm({ ...form, phone: e.target.value })} />
                  </div>
                  <div className="space-y-1.5">
                    <Label>{t('superAdminPage.websiteLabel')}</Label>
                    <Input value={form.website} onChange={(e) => setForm({ ...form, website: e.target.value })} />
                    {editErrors.website && <p className="text-xs text-destructive">{editErrors.website}</p>}
                  </div>
                </div>

                <LogoUploadField
                  label="Logo da Empresa"
                  currentUrl={form.logo_path || null}
                  file={logoFile}
                  removed={logoRemoved}
                  onFileChange={(f) => {
                    setLogoFile(f)
                    if (f) setLogoRemoved(false)
                  }}
                  onRemove={() => {
                    setLogoRemoved(true)
                    setForm({ ...form, logo_path: '' })
                  }}
                  disabled={updateMutation.isPending}
                />

                <div className="grid gap-4 sm:grid-cols-2">
                  <div className="space-y-1.5">
                    <Label>{t('superAdminPage.companyStatusLabel')}</Label>
                    <select
                      className="h-9 w-full rounded-md border border-input bg-transparent px-3 text-sm"
                      value={form.status}
                      onChange={(e) => setForm({ ...form, status: e.target.value as Tenant['status'] })}
                    >
                      <option value="active">{t('superAdminPage.tenantStatuses.active')}</option>
                      <option value="inactive">{t('superAdminPage.tenantStatuses.inactive')}</option>
                      <option value="suspended">{t('superAdminPage.tenantStatuses.suspended')}</option>
                    </select>
                  </div>
                  <div className="space-y-1.5">
                    <Label className="flex items-center gap-1.5">
                      <Calendar className="h-3.5 w-3.5 text-muted-foreground" />
                      {t('superAdminPage.workStartDateLabel', { defaultValue: 'Data de início de trabalho' })}
                    </Label>
                    <Input
                      type="date"
                      value={form.work_start_date}
                      onChange={(e) => setForm({ ...form, work_start_date: e.target.value })}
                    />
                  </div>
                  <div className="space-y-1.5">
                    <Label className="flex items-center gap-1.5">
                      <Calendar className="h-3.5 w-3.5 text-muted-foreground" />
                      {t('superAdminPage.closureDateLabel', { defaultValue: 'Data de encerramento' })}
                    </Label>
                    <Input
                      type="date"
                      value={form.closure_date}
                      onChange={(e) => setForm({ ...form, closure_date: e.target.value })}
                    />
                  </div>
                  <div className="space-y-1.5 sm:col-span-2">
                    <Label>{t('superAdminPage.serviceLabel', { defaultValue: 'Serviço contratado' })}</Label>
                    <select
                      className="h-9 w-full rounded-md border border-input bg-transparent px-3 text-sm"
                      value={form.service_type}
                      onChange={(e) => setForm({ ...form, service_type: e.target.value })}
                    >
                      <option value="">{t('superAdminPage.noServiceOption', { defaultValue: 'Sem serviço' })}</option>
                      {COMPANY_SERVICE_OPTIONS.map((option) => (
                        <option key={option.value} value={option.value}>
                          {option.label}
                        </option>
                      ))}
                    </select>
                  </div>
                </div>
              </div>
            )}

            {editTab === 'address' && (
              <div className="space-y-4">
                <div className="space-y-1.5">
                  <Label>{t('superAdminPage.addressLabel')}</Label>
                  <Input value={form.address} onChange={(e) => setForm({ ...form, address: e.target.value })} />
                </div>
                <div className="grid gap-4 sm:grid-cols-2">
                  <div className="space-y-1.5">
                    <Label>{t('superAdminPage.cityLabel')}</Label>
                    <Input value={form.city} onChange={(e) => setForm({ ...form, city: e.target.value })} />
                  </div>
                  <div className="space-y-1.5">
                    <Label>{t('superAdminPage.postalCodeLabel')}</Label>
                    <Input value={form.postal_code} onChange={(e) => setForm({ ...form, postal_code: e.target.value })} />
                  </div>
                </div>
                <div className="grid gap-4 sm:grid-cols-2">
                  <div className="space-y-1.5">
                    <Label>{t('superAdminPage.provinceLabel')}</Label>
                    <select
                      className="h-9 w-full rounded-md border border-input bg-transparent px-3 text-sm"
                      value={form.province}
                      onChange={(e) => setForm({ ...form, province: e.target.value })}
                    >
                      <option value="">{t('superAdminPage.selectProvincePlaceholder')}</option>
                      {ANGOLA_PROVINCES.map((p) => (
                        <option key={p} value={p}>
                          {p}
                        </option>
                      ))}
                    </select>
                  </div>
                  <div className="space-y-1.5">
                    <Label>{t('superAdminPage.countryLabel')}</Label>
                    <Input value={form.country} onChange={(e) => setForm({ ...form, country: e.target.value })} />
                  </div>
                </div>
              </div>
            )}

            {editTab === 'config' && (
              <div className="grid gap-4 sm:grid-cols-3">
                <div className="space-y-1.5">
                  <Label>{t('superAdminPage.currencyLabel')}</Label>
                  <select
                    className="h-9 w-full rounded-md border border-input bg-transparent px-3 text-sm"
                    value={form.currency}
                    onChange={(e) => setForm({ ...form, currency: e.target.value })}
                  >
                    {CURRENCY_CODES.map((code) => (
                      <option key={code} value={code}>
                        {t(`superAdminPage.currencies.${code}`)}
                      </option>
                    ))}
                  </select>
                </div>
                <div className="space-y-1.5">
                  <Label>{t('superAdminPage.localeLabel')}</Label>
                  <select
                    className="h-9 w-full rounded-md border border-input bg-transparent px-3 text-sm"
                    value={form.locale}
                    onChange={(e) => setForm({ ...form, locale: e.target.value })}
                  >
                    {LOCALE_CODES.map((code) => (
                      <option key={code} value={code}>
                        {t(`superAdminPage.languages.${code}`)}
                      </option>
                    ))}
                  </select>
                </div>
                <div className="space-y-1.5">
                  <Label>{t('superAdminPage.timezoneLabel')}</Label>
                  <select
                    className="h-9 w-full rounded-md border border-input bg-transparent px-3 text-sm"
                    value={form.timezone}
                    onChange={(e) => setForm({ ...form, timezone: e.target.value })}
                  >
                    {TIMEZONE_IDS.map((tz) => (
                      <option key={tz} value={tz}>
                        {t(`superAdminPage.timezones.${tz}`)}
                      </option>
                    ))}
                  </select>
                </div>
              </div>
            )}
          </div>

          <div className="flex items-center justify-end gap-2 border-t bg-muted/20 px-6 py-4 shrink-0">
            <Button type="button" variant="outline" onClick={() => setEditOpen(false)}>
              {t('common.cancel')}
            </Button>
            <Button type="button" disabled={updateMutation.isPending} onClick={handleSaveEdit}>
              {updateMutation.isPending && <Loader2 className="mr-1.5 h-4 w-4 animate-spin" />}
              {t('superAdminPage.saveChanges')}
            </Button>
          </div>
        </DialogContent>
      </Dialog>

      <CompanyDossierModal
        tenants={[tenant]}
        initialTenantId={dossierOpen ? tenant.id : null}
        open={dossierOpen}
        onOpenChange={setDossierOpen}
      />
    </div>
  )
}
