import { useEffect, useState } from 'react'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { useTranslation } from 'react-i18next'
import { Link, useNavigate, useSearchParams } from 'react-router-dom'
import { Plus, Search, Eye, EyeOff, Filter, X, CalendarCheck2, FileWarning, UserCheck, Loader2, GripVertical, AlertTriangle } from 'lucide-react'
import { toast } from 'sonner'
import { api, getApiErrorMessage } from '@/lib/api'
import { hasFieldPermission, hasPermission, useAuthStore } from '@/stores/auth-store'
import { useEmployeesFilterStore } from '@/stores/employees-filter-store'
import { Card, CardContent } from '@/components/ui/card'
import { Button } from '@/components/ui/button'
import { Input } from '@/components/ui/input'
import { Badge } from '@/components/ui/badge'
import { Avatar, AvatarFallback, AvatarImage } from '@/components/ui/avatar'
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog'
import { PageHeader, LoadingState, EmptyState, ErrorState } from '@/components/shared/page-header'
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select'
import { EmployeeImportModal } from '@/features/employees/components/employee-import-modal'
import { AttendanceReportDialog } from '@/features/employees/attendance-report-dialog'
import type { Department, Paginated, EmployeeSummary } from '@/types'

const statusColor: Record<string, string> = {
  pending: 'bg-amber-500/15 text-amber-600 dark:text-amber-400',
  active: 'bg-success/10 text-success',
  inactive: 'bg-muted text-muted-foreground',
  suspended: 'bg-warning/10 text-warning',
  terminated: 'bg-destructive/10 text-destructive',
  expired_contract: 'bg-warning/10 text-warning',
}

function getDisplayStatus(e: EmployeeSummary): string {
  if (e.approval_status === 'pending') {
    return 'pending'
  }

  const contractEnded =
    e.status === 'active' &&
    !!e.active_contract?.end_date &&
    e.active_contract.end_date < new Date().toISOString().slice(0, 10)

  if (e.is_contract_expired || contractEnded) {
    return 'expired_contract'
  }

  return e.status
}

function getContractDaysRemaining(e: EmployeeSummary): number | null {
  if (typeof e.contract_days_remaining === 'number') {
    return e.contract_days_remaining
  }

  const endDate = e.active_contract?.end_date
  if (!endDate) {
    return null
  }

  const [y, m, d] = endDate.slice(0, 10).split('-').map(Number)
  if (!y || !m || !d) {
    return null
  }

  const now = new Date()
  const todayUtc = Date.UTC(now.getFullYear(), now.getMonth(), now.getDate())
  const endUtc = Date.UTC(y, m - 1, d)

  return Math.round((endUtc - todayUtc) / 86_400_000)
}

export function EmployeesPage() {
  const { t, i18n } = useTranslation()
  const navigate = useNavigate()
  const [searchParams, setSearchParams] = useSearchParams()
  const user = useAuthStore((s) => s.user)
  const tenantKey = localStorage.getItem('hrms_selected_tenant') || String(user?.tenant?.id ?? '')
  const {
    search,
    status,
    departmentId,
    contractStatus,
    homologation,
    page,
    setSearch,
    setStatus,
    setDepartmentId,
    setContractStatus,
    setHomologation,
    setPage,
    syncTenant,
    resetFilters,
  } = useEmployeesFilterStore()
  const qc = useQueryClient()

  const departmentsQuery = useQuery({
    queryKey: ['departments-list'],
    queryFn: () => api.get<Paginated<Department>>('departments', { per_page: 100 }),
  })
  const departments = departmentsQuery.data?.data ?? []
  const [reportDialogOpen, setReportDialogOpen] = useState(false)
  const [reportEmployeeId, setReportEmployeeId] = useState<number | null>(null)
  const [visibility, setVisibility] = useState<'visible' | 'hidden' | 'all'>('visible')
  const [reactivateTarget, setReactivateTarget] = useState<EmployeeSummary | null>(null)
  const [draggedId, setDraggedId] = useState<number | null>(null)
  const [dragOverId, setDragOverId] = useState<number | null>(null)
  const [dropPosition, setDropPosition] = useState<'before' | 'after'>('before')
  const urlStatus = searchParams.get('status')
  const urlNationalityScope = searchParams.get('nationality_scope')
  const [nationalityScope, setNationalityScope] = useState<'all' | 'national' | 'foreign'>(
    urlNationalityScope === 'national' || urlNationalityScope === 'foreign' ? urlNationalityScope : 'all',
  )

  const toggleVisibilityMutation = useMutation({
    mutationFn: ({ employeeId, hide }: { employeeId: number; hide: boolean }) =>
      api.patch(`employees/${employeeId}/listing-visibility`, { hide_from_listing: hide }),
    onSuccess: (_res, vars) => {
      toast.success(
        vars.hide
          ? t('employeesPage.hiddenFromListing', { defaultValue: 'Funcionário ocultado da listagem.' })
          : t('employeesPage.restoredToListing', { defaultValue: 'Funcionário restaurado na listagem.' }),
      )
      qc.invalidateQueries({ queryKey: ['employees'] })
    },
    onError: (err) => toast.error(getApiErrorMessage(err, t('common.error'))),
  })

  const toggleRentMutation = useMutation({
    mutationFn: ({ employeeId, isInRent }: { employeeId: number; isInRent: boolean }) =>
      api.patch(`employees/${employeeId}/rent`, { is_in_rent: isInRent }),
    onSuccess: (_res, vars) => {
      toast.success(
        vars.isInRent
          ? t('employeesPage.markedInRent', { defaultValue: 'Marcado como incluído na lista RENT.' })
          : t('employeesPage.unmarkedInRent', { defaultValue: 'Marcado como não incluído na lista RENT.' }),
      )
      qc.invalidateQueries({ queryKey: ['employees'] })
    },
    onError: (err) => toast.error(getApiErrorMessage(err, t('common.error'))),
  })

  const reactivateMutation = useMutation({
    mutationFn: (employeeId: number) => api.patch(`employees/${employeeId}/reactivate`),
    onSuccess: (_res, employeeId) => {
      toast.success(t('employeeDetail.messages.employeeReactivated', { defaultValue: 'Funcionário reativado com sucesso.' }))
      setReactivateTarget(null)
      qc.invalidateQueries({ queryKey: ['employees'] })
      qc.invalidateQueries({ queryKey: ['employees', String(employeeId)] })
      qc.invalidateQueries({ queryKey: ['hr-dashboard'] })
    },
    onError: (err) => toast.error(getApiErrorMessage(err, t('employeeDetail.messages.reactivateError', { defaultValue: 'Não foi possível reativar o funcionário.' }))),
  })

  useEffect(() => {
    if (tenantKey) {
      syncTenant(tenantKey)
    }
  }, [tenantKey, syncTenant])

  useEffect(() => {
    if (urlStatus && ['all', 'pending', 'active', 'inactive', 'terminated', 'suspended', 'expired_contract'].includes(urlStatus)) {
      setStatus(urlStatus)
    }
  }, [urlStatus, setStatus])

  useEffect(() => {
    if (urlNationalityScope === 'national' || urlNationalityScope === 'foreign') {
      setNationalityScope(urlNationalityScope)
    } else if (urlNationalityScope === null) {
      setNationalityScope('all')
    }
  }, [urlNationalityScope])

  const handleStatusChange = (value: string) => {
    setStatus(value)
    if (searchParams.has('status')) {
      const next = new URLSearchParams(searchParams)
      next.delete('status')
      setSearchParams(next, { replace: true })
    }
  }

  const handleResetFilters = () => {
    resetFilters()
    setNationalityScope('all')
    setVisibility('visible')
    if (searchParams.has('status') || searchParams.has('nationality_scope')) {
      const next = new URLSearchParams(searchParams)
      next.delete('status')
      next.delete('nationality_scope')
      setSearchParams(next, { replace: true })
    }
  }

  const hasActiveFilters =
    search.trim() !== ''
    || status !== 'all'
    || departmentId !== 'all'
    || contractStatus !== 'all'
    || homologation !== 'all'
    || nationalityScope !== 'all'
    || visibility !== 'visible'
  const canViewSalary =
    hasFieldPermission(user, 'employee', 'salary', 'view')
    || hasFieldPermission(user, 'contract', 'base_salary', 'view')
  const canUpdateEmployee = hasPermission(user, 'update_employee')

  const params: Record<string, string | number> = { page, per_page: 12 }
  if (search) params.search = search
  if (status && status !== 'all') params.status = status
  if (departmentId && departmentId !== 'all') params.department_id = Number(departmentId)
  if (contractStatus && contractStatus !== 'all') params.contract_status = contractStatus
  if (homologation && homologation !== 'all') params.homologation = homologation
  if (nationalityScope !== 'all') params.nationality_scope = nationalityScope
  if (visibility !== 'visible') params.visibility = visibility

  const { data, isLoading, isError, refetch } = useQuery({
    queryKey: ['employees', tenantKey, params],
    queryFn: () => api.get<Paginated<EmployeeSummary>>('employees', params),
  })

  const reorderMutation = useMutation({
    mutationFn: (employeeIds: number[]) => api.post('employees/reorder', { employee_ids: employeeIds }),
    onMutate: async (employeeIds) => {
      const queryKey = ['employees', tenantKey, params] as const
      await qc.cancelQueries({ queryKey })
      const previous = qc.getQueryData<Paginated<EmployeeSummary>>(queryKey)
      if (previous) {
        const byId = new Map(previous.data.map((emp) => [emp.id, emp]))
        const reordered = employeeIds
          .map((empId) => byId.get(empId))
          .filter((emp): emp is EmployeeSummary => Boolean(emp))
        if (reordered.length === previous.data.length) {
          qc.setQueryData<Paginated<EmployeeSummary>>(queryKey, {
            ...previous,
            data: reordered,
          })
        }
      }
      return { previous, queryKey }
    },
    onError: (err, _vars, context) => {
      if (context?.previous) {
        qc.setQueryData(context.queryKey, context.previous)
      }
      toast.error(getApiErrorMessage(err, t('employeesPage.reorderError', { defaultValue: 'Não foi possível reordenar os funcionários.' })))
    },
    onSettled: () => {
      qc.invalidateQueries({ queryKey: ['employees'] })
    },
  })

  const clearDragState = () => {
    setDraggedId(null)
    setDragOverId(null)
  }

  const handleEmployeeDrop = (targetId: number) => {
    if (!data?.data || draggedId === null || draggedId === targetId) {
      clearDragState()
      return
    }
    const items = [...data.data]
    const fromIndex = items.findIndex((emp) => emp.id === draggedId)
    const toIndex = items.findIndex((emp) => emp.id === targetId)
    if (fromIndex === -1 || toIndex === -1) {
      clearDragState()
      return
    }
    const [moved] = items.splice(fromIndex, 1)
    let insertIndex = fromIndex < toIndex ? toIndex - 1 : toIndex
    if (dropPosition === 'after') {
      insertIndex += 1
    }
    items.splice(insertIndex, 0, moved)
    clearDragState()
    reorderMutation.mutate(items.map((emp) => emp.id))
  }

  return (
    <div className="space-y-6">
      <PageHeader
        title={t('employeesPage.title')}
        description={t('employeesPage.totalEmployees', { count: data?.meta?.total ?? 0 })}
        actions={
          <div className="flex flex-wrap items-center gap-2">
            <Button variant="outline" asChild>
              <Link to="/educations">
                <FileWarning className="mr-2 h-4 w-4 shrink-0" />
                {t('employeeEducation.generalPageTitle', { defaultValue: 'Educação Geral' })}
              </Link>
            </Button>
            <Button
              type="button"
              variant="outline"
              onClick={() => {
                setReportEmployeeId(null)
                setReportDialogOpen(true)
              }}
            >
              <CalendarCheck2 className="mr-2 h-4 w-4 shrink-0" />
              {t('attendanceReport.button', { defaultValue: 'Relatório de Presenças' })}
            </Button>
            <EmployeeImportModal onSuccess={() => refetch()} />
            <Button asChild className="h-auto min-h-9 max-w-full whitespace-normal text-center">
              <Link to="/employees/new">
                <Plus className="mr-2 h-4 w-4 shrink-0" /> {t('employees.add')}
              </Link>
            </Button>
          </div>
        }
      />

      {data?.summary && (
        <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-5">
          <Card
            role="button"
            tabIndex={0}
            onClick={() => setContractStatus(contractStatus === 'with_contract' ? 'all' : 'with_contract')}
            className={`cursor-pointer p-4 transition-all hover:bg-muted/40 ${
              contractStatus === 'with_contract' ? 'ring-2 ring-primary' : ''
            }`}
          >
            <p className="text-xs font-medium text-muted-foreground">
              {t('employeesPage.summary.withContract', { defaultValue: 'Com contrato ativo' })}
            </p>
            <p className="mt-1 text-2xl font-bold text-emerald-600 dark:text-emerald-400">
              {data.summary.with_contract}
            </p>
            <p className="mt-1 text-xs text-muted-foreground">
              {t('employeesPage.summary.nationalsLabel', { defaultValue: 'Nacionais' })}:{' '}
              <span className="font-semibold text-foreground">{data.summary.with_contract_nationals ?? 0}</span> ·{' '}
              {t('employeesPage.summary.foreignersLabel', { defaultValue: 'Estrangeiros' })}:{' '}
              <span className="font-semibold text-foreground">{data.summary.with_contract_foreigners ?? 0}</span>
            </p>
          </Card>
          <Card
            role="button"
            tabIndex={0}
            onClick={() => setContractStatus(contractStatus === 'without_contract' ? 'all' : 'without_contract')}
            className={`cursor-pointer p-4 transition-all hover:bg-muted/40 ${
              contractStatus === 'without_contract' ? 'ring-2 ring-primary' : ''
            }`}
          >
            <p className="text-xs font-medium text-muted-foreground">
              {t('employeesPage.summary.withoutContract', { defaultValue: 'Sem contrato ativo' })}
            </p>
            <p className="mt-1 text-2xl font-bold text-amber-600 dark:text-amber-400">
              {data.summary.without_contract}
            </p>
            <p className="mt-1 text-xs text-muted-foreground">
              {t('employeesPage.summary.nationalsLabel', { defaultValue: 'Nacionais' })}:{' '}
              <span className="font-semibold text-foreground">{data.summary.without_contract_nationals ?? 0}</span> ·{' '}
              {t('employeesPage.summary.foreignersLabel', { defaultValue: 'Estrangeiros' })}:{' '}
              <span className="font-semibold text-foreground">{data.summary.without_contract_foreigners ?? 0}</span>
            </p>
          </Card>
          <Card
            role="button"
            tabIndex={0}
            onClick={() => handleStatusChange(status === 'terminated' ? 'all' : 'terminated')}
            className={`cursor-pointer p-4 transition-all hover:bg-muted/40 ${
              status === 'terminated' ? 'ring-2 ring-primary' : ''
            }`}
          >
            <p className="text-xs font-medium text-muted-foreground">
              {t('employeesPage.summary.terminated', { defaultValue: 'Saíram (Desligados)' })}
            </p>
            <p className="mt-1 text-2xl font-bold text-destructive">
              {data.summary.terminated}
            </p>
            <p className="mt-1 text-xs text-muted-foreground">
              {t('employeesPage.summary.nationalsLabel', { defaultValue: 'Nacionais' })}:{' '}
              <span className="font-semibold text-foreground">{data.summary.terminated_nationals ?? 0}</span> ·{' '}
              {t('employeesPage.summary.foreignersLabel', { defaultValue: 'Estrangeiros' })}:{' '}
              <span className="font-semibold text-foreground">{data.summary.terminated_foreigners ?? 0}</span>
            </p>
          </Card>
          <Card className="p-4">
            <p className="text-xs font-medium text-muted-foreground">
              {t('employeesPage.summary.homologation', { defaultValue: 'Homologação de Contratos' })}
            </p>
            <div className="mt-1 flex flex-wrap items-baseline gap-1.5 text-sm">
              <button
                type="button"
                onClick={() => setHomologation(homologation === 'homologated' ? 'all' : 'homologated')}
                className={`inline-flex items-baseline gap-1 rounded px-1 py-0.5 transition-colors hover:bg-muted ${
                  homologation === 'homologated' ? 'bg-primary/10 ring-1 ring-primary/40' : ''
                }`}
              >
                <span className="text-xl font-bold text-emerald-600 dark:text-emerald-400">
                  {data.summary.homologated_contracts}
                </span>
                <span className="text-xs text-muted-foreground">
                  {t('employeesPage.summary.homologatedLabel', { defaultValue: 'homologados' })}
                </span>
              </button>
              <span className="text-muted-foreground">·</span>
              <button
                type="button"
                onClick={() => setHomologation(homologation === 'non_homologated' ? 'all' : 'non_homologated')}
                className={`inline-flex items-baseline gap-1 rounded px-1 py-0.5 transition-colors hover:bg-muted ${
                  homologation === 'non_homologated' ? 'bg-primary/10 ring-1 ring-primary/40' : ''
                }`}
              >
                <span className="text-xl font-bold text-foreground">
                  {data.summary.non_homologated_contracts}
                </span>
                <span className="text-xs text-muted-foreground">
                  {t('employeesPage.summary.nonHomologatedLabel', { defaultValue: 'não homologados' })}
                </span>
              </button>
            </div>
            <p className="mt-1 text-[11px] text-muted-foreground">
              {t('employeesPage.summary.homologatedShort', { defaultValue: 'Homol.' })}:{' '}
              <span className="font-medium text-foreground">
                {data.summary.homologated_nationals ?? 0} N / {data.summary.homologated_foreigners ?? 0} E
              </span>{' '}
              · {t('employeesPage.summary.nonHomologatedShort', { defaultValue: 'Não homol.' })}:{' '}
              <span className="font-medium text-foreground">
                {data.summary.non_homologated_nationals ?? 0} N / {data.summary.non_homologated_foreigners ?? 0} E
              </span>
            </p>
          </Card>
          <Card className="p-4">
            <p className="text-xs font-medium text-muted-foreground">
              {t('employeesPage.summary.nationalitySegmentation', { defaultValue: 'Nacionais vs Estrangeiros' })}
            </p>
            <div className="mt-1 flex flex-wrap items-baseline gap-2 text-sm">
              <button
                type="button"
                onClick={() => {
                  setPage(1)
                  setNationalityScope((prev) => (prev === 'national' ? 'all' : 'national'))
                }}
                className={`inline-flex items-baseline gap-1 rounded px-1 py-0.5 transition-colors hover:bg-muted ${
                  nationalityScope === 'national' ? 'bg-primary/10 ring-1 ring-primary/40' : ''
                }`}
              >
                <span className="text-xl font-bold text-sky-600 dark:text-sky-400">
                  {data.summary.nationals ?? 0}
                </span>
                <span className="text-xs text-muted-foreground">
                  {t('employeesPage.summary.nationalsLabel', { defaultValue: 'nacionais' })}
                </span>
              </button>
              <span className="text-muted-foreground">·</span>
              <button
                type="button"
                onClick={() => {
                  setPage(1)
                  setNationalityScope((prev) => (prev === 'foreign' ? 'all' : 'foreign'))
                }}
                className={`inline-flex items-baseline gap-1 rounded px-1 py-0.5 transition-colors hover:bg-muted ${
                  nationalityScope === 'foreign' ? 'bg-primary/10 ring-1 ring-primary/40' : ''
                }`}
              >
                <span className="text-xl font-bold text-amber-600 dark:text-amber-400">
                  {data.summary.foreigners ?? 0}
                </span>
                <span className="text-xs text-muted-foreground">
                  {t('employeesPage.summary.foreignersLabel', { defaultValue: 'estrangeiros' })}
                </span>
              </button>
            </div>
          </Card>
        </div>
      )}

      {data?.summary && ((data.summary.expired_contracts ?? 0) > 0 || data.summary.terminated > 0 || (data.summary.inactive ?? 0) > 0) && (
        <div className="flex flex-wrap items-center justify-between gap-3 rounded-lg border border-amber-500/40 bg-amber-500/10 px-4 py-3 text-sm">
          <div className="flex items-center gap-2.5 text-amber-800 dark:text-amber-300">
            <AlertTriangle className="h-4 w-4 shrink-0" />
            <span className="font-medium">
              {t('employeesPage.alertsBannerTitle', { defaultValue: 'Atenção na listagem:' })}
            </span>
          </div>
          <div className="flex flex-wrap items-center gap-2">
            {(data.summary.expired_contracts ?? 0) > 0 && (
              <button
                type="button"
                onClick={() => handleStatusChange(status === 'expired_contract' ? 'all' : 'expired_contract')}
                className={`inline-flex items-center gap-1.5 rounded-full border px-2.5 py-1 text-xs font-medium transition-colors ${
                  status === 'expired_contract'
                    ? 'border-amber-600 bg-amber-600 text-white'
                    : 'border-amber-500/40 bg-background text-amber-700 hover:bg-amber-500/20 dark:text-amber-300'
                }`}
              >
                <span>{t('employeesPage.alerts.expiredContracts', { defaultValue: 'Contratos caducados' })}:</span>
                <span className="font-bold">{data.summary.expired_contracts}</span>
              </button>
            )}
            {data.summary.terminated > 0 && (
              <button
                type="button"
                onClick={() => handleStatusChange(status === 'terminated' ? 'all' : 'terminated')}
                className={`inline-flex items-center gap-1.5 rounded-full border px-2.5 py-1 text-xs font-medium transition-colors ${
                  status === 'terminated'
                    ? 'border-destructive bg-destructive text-destructive-foreground'
                    : 'border-destructive/40 bg-background text-destructive hover:bg-destructive/15'
                }`}
              >
                <span>{t('employeesPage.alerts.terminated', { defaultValue: 'Desligados' })}:</span>
                <span className="font-bold">{data.summary.terminated}</span>
              </button>
            )}
            {(data.summary.inactive ?? 0) > 0 && (
              <button
                type="button"
                onClick={() => handleStatusChange(status === 'inactive' ? 'all' : 'inactive')}
                className={`inline-flex items-center gap-1.5 rounded-full border px-2.5 py-1 text-xs font-medium transition-colors ${
                  status === 'inactive'
                    ? 'border-foreground bg-foreground text-background'
                    : 'border-border bg-background text-muted-foreground hover:bg-muted'
                }`}
              >
                <span>{t('employeesPage.alerts.inactive', { defaultValue: 'Inativos' })}:</span>
                <span className="font-bold">{data.summary.inactive}</span>
              </button>
            )}
          </div>
        </div>
      )}

      <Card>
        <CardContent className="pt-6">
          <div className="flex flex-wrap items-center gap-3">
            <div className="relative flex-1 min-w-[200px]">
              <Search className="absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-muted-foreground" />
              <Input
                value={search}
                onChange={(e) => setSearch(e.target.value)}
                placeholder={t('common.search')}
                className="pl-9"
              />
            </div>
            <div className="w-full sm:w-44">
              <Select value={departmentId} onValueChange={setDepartmentId}>
                <SelectTrigger>
                  <SelectValue placeholder={t('employeesPage.department', { defaultValue: 'Departamento' })} />
                </SelectTrigger>
                <SelectContent>
                  <SelectItem value="all">{t('employeesPage.allDepartments', { defaultValue: 'Todos Departamentos' })}</SelectItem>
                  {departments.map((d) => (
                    <SelectItem key={d.id} value={String(d.id)}>{d.name}</SelectItem>
                  ))}
                </SelectContent>
              </Select>
            </div>
            <div className="w-full sm:w-44">
              <Select value={status} onValueChange={handleStatusChange}>
                <SelectTrigger>
                  <Filter className="mr-2 h-4 w-4" />
                  <SelectValue placeholder={t('common.status')} />
                </SelectTrigger>
                <SelectContent>
                  <SelectItem value="all">{t('common.all')}</SelectItem>
                  <SelectItem value="pending">{t('employeesPage.status.pending', { defaultValue: 'Pendente (Aguardando Aprovação)' })}</SelectItem>
                  <SelectItem value="active">{t('employeesPage.status.active')}</SelectItem>
                  <SelectItem value="expired_contract">{t('employeesPage.status.expired_contract', { defaultValue: 'Contrato Caducado' })}</SelectItem>
                  <SelectItem value="inactive">{t('employeesPage.status.inactive')}</SelectItem>
                  <SelectItem value="terminated">{t('employeesPage.status.terminated')}</SelectItem>
                  <SelectItem value="suspended">{t('employeesPage.status.suspended')}</SelectItem>
                </SelectContent>
              </Select>
            </div>
            <div className="w-full sm:w-44">
              <Select value={contractStatus} onValueChange={setContractStatus}>
                <SelectTrigger>
                  <SelectValue placeholder={t('employeesPage.contractCol', { defaultValue: 'Contrato' })} />
                </SelectTrigger>
                <SelectContent>
                  <SelectItem value="all">{t('employeesPage.allContracts', { defaultValue: 'Todos Contratos' })}</SelectItem>
                  <SelectItem value="with_contract">{t('employeesPage.summary.withContract', { defaultValue: 'Com contrato ativo' })}</SelectItem>
                  <SelectItem value="without_contract">{t('employeesPage.summary.withoutContract', { defaultValue: 'Sem contrato ativo' })}</SelectItem>
                  <SelectItem value="expired_contract">{t('employeesPage.status.expired_contract', { defaultValue: 'Contrato Caducado' })}</SelectItem>
                </SelectContent>
              </Select>
            </div>
            <div className="w-full sm:w-40">
              <Select value={homologation} onValueChange={setHomologation}>
                <SelectTrigger>
                  <SelectValue placeholder={t('employeesPage.homologationCol', { defaultValue: 'Homologação' })} />
                </SelectTrigger>
                <SelectContent>
                  <SelectItem value="all">{t('employeesPage.allHomologations', { defaultValue: 'Homol. (Todos)' })}</SelectItem>
                  <SelectItem value="homologated">{t('contractsPage.homologated', { defaultValue: 'Homologados' })}</SelectItem>
                  <SelectItem value="non_homologated">{t('contractsPage.nonHomologated', { defaultValue: 'Não homologados' })}</SelectItem>
                </SelectContent>
              </Select>
            </div>
            <div className="w-full sm:w-44">
              <Select
                value={visibility}
                onValueChange={(v) => {
                  setPage(1)
                  setVisibility(v as 'visible' | 'hidden' | 'all')
                }}
              >
                <SelectTrigger>
                  <EyeOff className="mr-2 h-4 w-4" />
                  <SelectValue />
                </SelectTrigger>
                <SelectContent>
                  <SelectItem value="visible">{t('employeesPage.visibility.visible', { defaultValue: 'Visíveis na lista' })}</SelectItem>
                  <SelectItem value="hidden">
                    {t('employeesPage.visibility.hidden', { defaultValue: 'Ocultos' })} ({data?.summary?.hidden ?? 0})
                  </SelectItem>
                  <SelectItem value="all">{t('employeesPage.visibility.all', { defaultValue: 'Todos (incl. ocultos)' })}</SelectItem>
                </SelectContent>
              </Select>
            </div>
            {hasActiveFilters && (
              <Button variant="outline" onClick={handleResetFilters} className="shrink-0">
                <X className="mr-1.5 h-4 w-4" />
                {t('employeesPage.clearFilters', { defaultValue: 'Limpar filtros' })}
              </Button>
            )}
          </div>
        </CardContent>
      </Card>

      {isLoading && <LoadingState />}

      {isError && <ErrorState message={t('employeesPage.loadError')} onRetry={refetch} />}

      {data && data.data.length === 0 && (
        <EmptyState
          title={t('employeesPage.emptyTitle')}
          description={t('employeesPage.emptyDescription')}
          action={
            <Button asChild className="h-auto min-h-9 max-w-full whitespace-normal text-center">
              <Link to="/employees/new">
                <Plus className="mr-2 h-4 w-4 shrink-0" /> {t('employees.add')}
              </Link>
            </Button>
          }
        />
      )}

      {data && data.data.length > 0 && (
        <Card>
          <CardContent className="p-0">
            <div className="overflow-x-auto">
              <table className="w-full">
                <thead className="border-b border-border bg-muted/30 text-left text-xs uppercase text-muted-foreground">
                  <tr>
                    {canUpdateEmployee && <th className="w-8 pl-3 pr-0 py-3" aria-label={t('common.reorder', { defaultValue: 'Reordenar' })} />}
                    <th className="px-6 py-3 font-medium">{t('employeesPage.employee')}</th>
                    <th className="px-6 py-3 font-medium">{t('employeesPage.position')}</th>
                    <th className="px-6 py-3 font-medium">{t('employeesPage.department')}</th>
                    <th className="px-6 py-3 font-medium">{t('common.status')}</th>
                    <th className="px-6 py-3 font-medium">{t('employeesPage.hireDate')}</th>
                    {canViewSalary && (
                      <th className="px-6 py-3 font-medium text-right">{t('employeesPage.salary')}</th>
                    )}
                    <th className="px-4 py-3 font-medium text-center">{t('employeesPage.homologationCol', { defaultValue: 'Homologação' })}</th>
                    <th className="px-4 py-3 font-medium text-center">{t('employeesPage.contractCol', { defaultValue: 'Contrato' })}</th>
                    <th className="px-4 py-3 font-medium text-center">{t('employeesPage.rentCol', { defaultValue: 'RENT' })}</th>
                    <th className="px-6 py-3 font-medium text-right">{t('common.actions')}</th>
                  </tr>
                </thead>
                <tbody className="divide-y divide-border text-sm">
                  {data.data.map((e) => {
                    const displayStatus = getDisplayStatus(e)
                    const isDragged = draggedId === e.id
                    const isDropTarget = dragOverId === e.id && draggedId !== e.id

                    return (
                    <tr
                      key={e.id}
                      draggable={canUpdateEmployee && !reorderMutation.isPending}
                      onDragStart={(ev) => {
                        if (!canUpdateEmployee) return
                        setDraggedId(e.id)
                        ev.dataTransfer.effectAllowed = 'move'
                        ev.dataTransfer.setData('text/plain', String(e.id))
                      }}
                      onDragOver={(ev) => {
                        if (!canUpdateEmployee || draggedId === null || draggedId === e.id) return
                        ev.preventDefault()
                        ev.dataTransfer.dropEffect = 'move'
                        const rect = ev.currentTarget.getBoundingClientRect()
                        const nextPos = ev.clientY < rect.top + rect.height / 2 ? 'before' : 'after'
                        if (dragOverId !== e.id || dropPosition !== nextPos) {
                          setDragOverId(e.id)
                          setDropPosition(nextPos)
                        }
                      }}
                      onDrop={(ev) => {
                        if (!canUpdateEmployee) return
                        ev.preventDefault()
                        handleEmployeeDrop(e.id)
                      }}
                      onDragEnd={clearDragState}
                      onClick={() => navigate(`/employees/${e.id}`)}
                      className={`cursor-pointer transition-colors hover:bg-muted/40 ${isDragged ? 'opacity-50' : ''} ${isDropTarget ? (dropPosition === 'before' ? 'border-t-2 border-t-primary' : 'border-b-2 border-b-primary') : ''}`}
                    >
                      {canUpdateEmployee && (
                        <td
                          className="w-8 pl-3 pr-0 py-3 cursor-grab active:cursor-grabbing text-muted-foreground/60 hover:text-foreground"
                          onClick={(ev) => ev.stopPropagation()}
                          title={t('common.dragToReorder', { defaultValue: 'Arrastar para reordenar' })}
                        >
                          <GripVertical className="h-4 w-4" />
                        </td>
                      )}
                      <td className="px-6 py-3">
                        <div className="flex items-center gap-3">
                          <Avatar className="h-8 w-8">
                            <AvatarImage src={e.photo_path ?? undefined} />
                            <AvatarFallback className="text-xs">
                              {e.full_name.split(' ').slice(0, 2).map((n) => n[0]).join('')}
                            </AvatarFallback>
                          </Avatar>
                          <div>
                            <Link
                              to={`/employees/${e.id}`}
                              onClick={(ev) => ev.stopPropagation()}
                              className="font-medium hover:text-primary hover:underline"
                            >
                              {e.full_name}
                            </Link>
                            <p className="text-xs text-muted-foreground">{e.employee_code}</p>
                          </div>
                        </div>
                      </td>
                      <td className="px-6 py-3 text-muted-foreground">{e.position ?? '—'}</td>
                      <td className="px-6 py-3 text-muted-foreground">
                        {e.departments && e.departments.length > 0 ? (
                          <div className="flex flex-wrap gap-1">
                            {e.departments.map((dept) => (
                              <Badge key={dept.id} variant="secondary" className="text-xs font-normal">
                                {dept.name}
                              </Badge>
                            ))}
                          </div>
                        ) : (
                          e.department ?? '—'
                        )}
                      </td>
                      <td className="px-6 py-3">
                        <Badge className={statusColor[displayStatus] ?? 'bg-muted text-foreground'} variant="secondary">
                          {t(`employeesPage.status.${displayStatus}`, { defaultValue: displayStatus })}
                        </Badge>
                      </td>
                      <td className="px-6 py-3 text-muted-foreground">
                        {e.hired_at ? new Intl.DateTimeFormat(i18n.language).format(new Date(e.hired_at)) : '—'}
                      </td>
                      {canViewSalary && (
                        <td className="px-6 py-3 text-right font-mono text-sm">
                          {e.active_contract && e.active_contract.base_salary != null
                            ? new Intl.NumberFormat(i18n.language).format(e.active_contract.base_salary)
                            : '—'}
                        </td>
                      )}
                      <td className="px-4 py-3 text-center">
                        {e.active_contract?.is_homologated ? (
                          <Badge className="bg-emerald-500/15 text-emerald-700 dark:text-emerald-300" variant="secondary">
                            {t('common.yes', { defaultValue: 'Sim' })}
                          </Badge>
                        ) : (
                          <Badge
                            className={
                              e.active_contract
                                ? 'bg-rose-500/10 text-rose-700 dark:text-rose-400'
                                : 'bg-muted text-muted-foreground'
                            }
                            variant="secondary"
                          >
                            {t('common.no', { defaultValue: 'Não' })}
                          </Badge>
                        )}
                      </td>
                      <td className="px-4 py-3 text-center">
                        {(() => {
                          if (!e.active_contract) {
                            return <span className="text-xs text-muted-foreground">—</span>
                          }
                          const endDate = e.active_contract.end_date
                          if (!endDate) {
                            return (
                              <Badge className="bg-emerald-500/10 text-emerald-700 dark:text-emerald-300 font-normal" variant="secondary">
                                {t('employeesPage.indefiniteContract', { defaultValue: 'Indeterminado' })}
                              </Badge>
                            )
                          }
                          const daysLeft = getContractDaysRemaining(e)
                          const formattedEnd = new Intl.DateTimeFormat(i18n.language).format(new Date(`${endDate.slice(0, 10)}T00:00:00`))
                          if (daysLeft !== null && daysLeft < 0) {
                            return (
                              <div className="inline-flex flex-col items-center gap-0.5">
                                <Badge className="bg-destructive/15 text-destructive inline-flex items-center gap-1" variant="secondary">
                                  <AlertTriangle className="h-3 w-3" />
                                  {t('employeesPage.contractExpiredBadge', { defaultValue: 'Expirado' })}
                                </Badge>
                                <span className="text-[11px] text-muted-foreground">{formattedEnd}</span>
                              </div>
                            )
                          }
                          if (daysLeft !== null && daysLeft <= 31) {
                            const warningLabel =
                              daysLeft === 0
                                ? t('employeesPage.expiresToday', { defaultValue: 'Expira hoje' })
                                : daysLeft >= 25
                                  ? t('employeesPage.expiresInOneMonth', { defaultValue: 'Falta 1 mês' })
                                  : t('employeesPage.expiresInDays', { count: daysLeft, defaultValue: `Faltam ${daysLeft}d` })
                            return (
                              <div className="inline-flex flex-col items-center gap-0.5">
                                <Badge className="bg-amber-500/15 text-amber-700 dark:text-amber-300 border border-amber-500/30 inline-flex items-center gap-1" variant="secondary">
                                  <AlertTriangle className="h-3 w-3 shrink-0" />
                                  {warningLabel}
                                </Badge>
                                <span className="text-[11px] text-muted-foreground">{formattedEnd}</span>
                              </div>
                            )
                          }
                          return <span className="text-xs text-muted-foreground whitespace-nowrap">{formattedEnd}</span>
                        })()}
                      </td>
                      <td className="px-4 py-3 text-center" onClick={(ev) => ev.stopPropagation()}>
                        {canUpdateEmployee ? (
                          <button
                            type="button"
                            disabled={toggleRentMutation.isPending}
                            title={t('employeesPage.toggleRentTooltip', { defaultValue: 'Clique para alterar estado RENT' })}
                            onClick={() =>
                              toggleRentMutation.mutate({
                                employeeId: e.id,
                                isInRent: !e.is_in_rent,
                              })
                            }
                            className="inline-flex cursor-pointer items-center justify-center rounded-md transition-opacity hover:opacity-80 disabled:opacity-50"
                          >
                            <Badge
                              className={
                                e.is_in_rent
                                  ? 'bg-emerald-500/15 text-emerald-700 dark:text-emerald-300'
                                  : 'bg-muted text-muted-foreground'
                              }
                              variant="secondary"
                            >
                              {e.is_in_rent ? t('common.yes', { defaultValue: 'Sim' }) : t('common.no', { defaultValue: 'Não' })}
                            </Badge>
                          </button>
                        ) : (
                          <Badge
                            className={
                              e.is_in_rent
                                ? 'bg-emerald-500/15 text-emerald-700 dark:text-emerald-300'
                                : 'bg-muted text-muted-foreground'
                            }
                            variant="secondary"
                          >
                            {e.is_in_rent ? t('common.yes', { defaultValue: 'Sim' }) : t('common.no', { defaultValue: 'Não' })}
                          </Badge>
                        )}
                      </td>
                      <td className="px-6 py-3 text-right" onClick={(ev) => ev.stopPropagation()}>
                        <div className="inline-flex items-center justify-end gap-1">
                          {canUpdateEmployee && e.status !== 'active' && (
                            <Button
                              variant="ghost"
                              size="icon-sm"
                              className="text-emerald-600 hover:text-emerald-700 hover:bg-emerald-500/10"
                              title={t('employeeDetail.text.reactivateEmployee', { defaultValue: 'Reativar Funcionário' })}
                              onClick={() => setReactivateTarget(e)}
                            >
                              <UserCheck className="h-4 w-4" />
                            </Button>
                          )}
                          <Button
                            variant="ghost"
                            size="icon-sm"
                            title={t('attendanceReport.employeeReport', { defaultValue: 'Relatório de presenças deste funcionário' })}
                            onClick={() => {
                              setReportEmployeeId(e.id)
                              setReportDialogOpen(true)
                            }}
                          >
                            <CalendarCheck2 className="h-4 w-4" />
                          </Button>
                          <Button variant="ghost" size="icon-sm" asChild>
                            <Link to={`/employees/${e.id}`} aria-label={t('employeesPage.viewEmployee', { name: e.full_name })}>
                              <Eye className="h-4 w-4" />
                            </Link>
                          </Button>
                          {canUpdateEmployee && (
                            <Button
                              variant="ghost"
                              size="icon-sm"
                              disabled={toggleVisibilityMutation.isPending}
                              title={
                                e.hide_from_listing
                                  ? t('employeesPage.showInListing', { defaultValue: 'Mostrar na listagem' })
                                  : t('employeesPage.hideFromListing', { defaultValue: 'Ocultar da listagem' })
                              }
                              onClick={() =>
                                toggleVisibilityMutation.mutate({
                                  employeeId: e.id,
                                  hide: !e.hide_from_listing,
                                })
                              }
                            >
                              <EyeOff className={`h-4 w-4 ${e.hide_from_listing ? 'text-amber-600' : 'text-muted-foreground'}`} />
                            </Button>
                          )}
                        </div>
                      </td>
                    </tr>
                    )
                  })}
                </tbody>
              </table>
            </div>

            {data.meta && data.meta.last_page > 1 && (
              <div className="flex items-center justify-between border-t border-border px-6 py-3 text-sm">
                <div className="text-muted-foreground">
                  {t('employeesPage.pagination', {
                    current: data.meta.current_page,
                    pages: data.meta.last_page,
                    total: data.meta.total,
                  })}
                </div>
                <div className="flex items-center gap-2">
                  <Button variant="outline" size="sm" disabled={page <= 1} onClick={() => setPage((p) => p - 1)}>
                    {t('common.previous')}
                  </Button>
                  <Button
                    variant="outline"
                    size="sm"
                    disabled={page >= data.meta.last_page}
                    onClick={() => setPage((p) => p + 1)}
                  >
                    {t('common.next')}
                  </Button>
                </div>
              </div>
            )}
          </CardContent>
        </Card>
      )}

      <AttendanceReportDialog
        open={reportDialogOpen}
        onOpenChange={setReportDialogOpen}
        initialEmployeeId={reportEmployeeId}
        initialSearch={search}
        initialEmployeeStatus={status}
      />

      <Dialog open={!!reactivateTarget} onOpenChange={(open) => { if (!open) setReactivateTarget(null) }}>
        <DialogContent className="sm:max-w-md">
          <DialogHeader>
            <DialogTitle>
              {reactivateTarget?.status === 'terminated'
                ? t('employeeDetail.text.reactivateEmployee', { defaultValue: 'Reativar Funcionário' })
                : t('employeeDetail.text.activateEmployee', { defaultValue: 'Ativar Funcionário' })}
            </DialogTitle>
            <DialogDescription>
              {t('employeeDetail.text.reactivateConfirmDescription', {
                name: reactivateTarget?.full_name ?? '',
                defaultValue: `Deseja alterar o estado de ${reactivateTarget?.full_name ?? ''} para Ativo? Os registos de desligamento serão limpos e, se tiver contrato ativo e estiver aprovado, voltará a ser elegível para processamento salarial.`,
              })}
            </DialogDescription>
          </DialogHeader>
          <DialogFooter className="gap-2">
            <Button type="button" variant="outline" onClick={() => setReactivateTarget(null)} disabled={reactivateMutation.isPending}>
              {t('common.cancel')}
            </Button>
            <Button
              type="button"
              className="bg-emerald-600 hover:bg-emerald-700 text-white"
              onClick={() => reactivateTarget && reactivateMutation.mutate(reactivateTarget.id)}
              disabled={reactivateMutation.isPending}
            >
              {reactivateMutation.isPending ? <Loader2 className="mr-1.5 h-4 w-4 animate-spin" /> : <UserCheck className="mr-1.5 h-4 w-4" />}
              {t('employeeDetail.text.confirmReactivate', { defaultValue: 'Confirmar Ativação' })}
            </Button>
          </DialogFooter>
        </DialogContent>
      </Dialog>
    </div>
  )
}
