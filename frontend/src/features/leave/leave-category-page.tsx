import { useEffect, useMemo, useState } from 'react'
import { useSearchParams } from 'react-router-dom'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { useTranslation } from 'react-i18next'
import { AlertTriangle, CalendarDays, Check, CheckCircle2, Clock, FileDown, Loader2, Palmtree, Plus, Receipt, Trash2, Users, X } from 'lucide-react'
import { toast } from 'sonner'
import { api, getApiErrorMessage } from '@/lib/api'
import { useAuthStore, hasAnyRole, hasPermission } from '@/stores/auth-store'
import { Card, CardContent } from '@/components/ui/card'
import { Button } from '@/components/ui/button'
import { Badge } from '@/components/ui/badge'
import { Checkbox } from '@/components/ui/checkbox'
import { Input } from '@/components/ui/input'
import { Label } from '@/components/ui/label'
import { Textarea } from '@/components/ui/textarea'
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select'
import {
  Dialog,
  DialogContent,
  DialogDescription,
  DialogFooter,
  DialogHeader,
  DialogTitle,
} from '@/components/ui/dialog'
import { PageHeader, LoadingState, EmptyState, ErrorState } from '@/components/shared/page-header'
import { KpiCard } from '@/components/shared/kpi-card'
import { EmployeeCombobox } from '@/components/shared/employee-combobox'
import { ReportExportBar } from '@/components/shared/report-export-bar'
import { PaginationBar } from '@/components/shared/pagination-bar'
import { ContextualImportModal } from '@/features/attendance/components/contextual-import-modal'
import { LeaveDocumentActions } from '@/features/leave/leave-document-actions'
import { DocumentSignaturesButton } from '@/features/signatures/mobile-signature-dialog'
import type { LeaveBalance, LeaveRequest, LeaveTypeSummary, Paginated } from '@/types'

const statusStyle: Record<string, string> = {
  pending: 'bg-warning/10 text-warning',
  approved: 'bg-success/10 text-success',
  rejected: 'bg-destructive/10 text-destructive',
  cancelled: 'bg-muted text-muted-foreground',
}

const STATUS_KEYS: Record<string, string> = {
  pending: 'leaveCategoryPage.statuses.pending',
  approved: 'leaveCategoryPage.statuses.approved',
  rejected: 'leaveCategoryPage.statuses.rejected',
  cancelled: 'leaveCategoryPage.statuses.cancelled',
}

interface LeaveSummary {
  total_records: number
  unique_employees: number
  total_days: number
  approved_count: number
  pending_count: number
  rejected_count: number
  deduct_count: number
  no_deduct_count: number
}

interface LeaveCategoryPageProps {
  category: 'day_off' | 'vacation'
}

function calcHoursDiff(start: string, end: string): string {
  if (!start || !end) return ''
  const [sh, sm] = start.split(':').map(Number)
  const [eh, em] = end.split(':').map(Number)
  if ([sh, sm, eh, em].some((n) => Number.isNaN(n))) return ''
  const mins = eh * 60 + em - (sh * 60 + sm)
  if (mins <= 0) return ''
  return String(Math.round((mins / 60) * 100) / 100)
}

export function LeaveCategoryPage({
  category,
  embeddedEmployee,
}: LeaveCategoryPageProps & { embeddedEmployee?: { id: number; full_name: string } }) {
  const { t } = useTranslation()
  const [searchParams, setSearchParams] = useSearchParams()
  const qc = useQueryClient()
  const user = useAuthStore((s) => s.user)
  const isAdmin = hasAnyRole(user, ['super-admin', 'admin', 'hr-manager', 'manager'])
  const canCreate = isAdmin || hasPermission(user, 'create_leave')
  const canApprove = isAdmin || hasPermission(user, 'approve_leave')
  const canDelete = isAdmin || hasPermission(user, 'delete_leave') || hasPermission(user, 'update_leave')

  const [search, setSearch] = useState('')
  const [employeeId, setEmployeeId] = useState(() => embeddedEmployee ? String(embeddedEmployee.id) : (searchParams.get('employee_id') ?? ''))
  const [balanceYear, setBalanceYear] = useState<number>(() => new Date().getFullYear())
  const [statusFilter, setStatusFilter] = useState('all')
  const [deductFilter, setDeductFilter] = useState<'all' | '1' | '0'>('all')
  const [page, setPage] = useState(1)
  const [perPage, setPerPage] = useState(30)
  const [selectedIds, setSelectedIds] = useState<number[]>([])
  const [dialogOpen, setDialogOpen] = useState(false)

  const today = new Date().toISOString().slice(0, 10)
  const [form, setForm] = useState({
    employee_id: embeddedEmployee ? String(embeddedEmployee.id) : '',
    leave_type_id: '',
    start_date: today,
    end_date: today,
    is_hourly: false,
    start_time: '08:00',
    end_time: '12:00',
    total_hours: '4',
    reason: '',
  })

  useEffect(() => {
    const paramEmp = embeddedEmployee ? String(embeddedEmployee.id) : (searchParams.get('employee_id') ?? '')
    setEmployeeId(paramEmp)
    setPage(1)
    setSelectedIds([])
    setForm((prev) => ({ ...prev, employee_id: paramEmp }))
  }, [category, embeddedEmployee, searchParams])

  useEffect(() => {
    setPage(1)
  }, [search, employeeId, statusFilter, deductFilter])

  const { data: leaveTypes } = useQuery({
    queryKey: ['leave-types'],
    queryFn: () => api.get<LeaveTypeSummary[]>('leave/types'),
  })

  const selectedBalanceQuery = useQuery({
    queryKey: ['leave-balance', employeeId, balanceYear],
    queryFn: () =>
      api.get<LeaveBalance>('leave/balance', {
        employee_id: Number(employeeId),
        year: balanceYear,
      }),
    enabled: Boolean(employeeId),
  })

  const modalYear = useMemo(() => {
    const parsed = Number(form.start_date?.slice(0, 4))
    return Number.isFinite(parsed) && parsed >= 2000 ? parsed : new Date().getFullYear()
  }, [form.start_date])

  const modalBalanceQuery = useQuery({
    queryKey: ['leave-balance', form.employee_id, modalYear],
    queryFn: () =>
      api.get<LeaveBalance>('leave/balance', {
        employee_id: Number(form.employee_id),
        year: modalYear,
      }),
    enabled: dialogOpen && Boolean(form.employee_id),
  })

  const dayOffBlockedByVacationRule = Boolean(
    category === 'day_off'
    && modalBalanceQuery.data?.require_vacation_exhausted_before_day_off
    && (modalBalanceQuery.data?.days_remaining ?? 0) > 0,
  )

  const defaultLeaveTypeId = useMemo(() => {
    if (!leaveTypes || leaveTypes.length === 0) return ''
    if (category === 'vacation') {
      return String(leaveTypes.find((t) => t.code === 'vacation')?.id ?? leaveTypes[0].id)
    }
    return String(
      leaveTypes.find((t) => t.code === 'day_off' || t.code === 'personal')?.id ?? leaveTypes[0].id,
    )
  }, [leaveTypes, category])

  useEffect(() => {
    if (defaultLeaveTypeId && !form.leave_type_id) {
      setForm((prev) => ({ ...prev, leave_type_id: defaultLeaveTypeId }))
    }
  }, [defaultLeaveTypeId, form.leave_type_id])

  const requests = useQuery({
    queryKey: ['leave-category', category, search, employeeId, statusFilter, deductFilter, page, perPage],
    queryFn: () =>
      api.get<Paginated<LeaveRequest> & { summary?: LeaveSummary }>('leave', {
        occurrence_type: category,
        search: search || undefined,
        employee_id: employeeId ? Number(employeeId) : undefined,
        status: statusFilter !== 'all' ? statusFilter : undefined,
        deduct_from_salary: deductFilter !== 'all' ? deductFilter : undefined,
        page,
        per_page: perPage,
      }),
  })

  const deleteOneMutation = useMutation({
    mutationFn: (id: number) => api.delete(`leave/${id}`),
    onSuccess: (_res, id) => {
      toast.success(t('leaveCategoryPage.delete.successOne'))
      setSelectedIds((prev) => prev.filter((x) => x !== id))
      qc.invalidateQueries({ queryKey: ['leave-category'] })
      qc.invalidateQueries({ queryKey: ['leave'] })
    },
    onError: (e) => toast.error(getApiErrorMessage(e, t('leaveCategoryPage.delete.errorOne'))),
  })

  const bulkDeleteMutation = useMutation({
    mutationFn: (ids: number[]) => api.post<{ deleted_count: number }>('leave/bulk-delete', { ids }),
    onSuccess: (res) => {
      toast.success(t('leaveCategoryPage.delete.successBulk', { count: res.deleted_count }))
      setSelectedIds([])
      qc.invalidateQueries({ queryKey: ['leave-category'] })
      qc.invalidateQueries({ queryKey: ['leave'] })
    },
    onError: (e) => toast.error(getApiErrorMessage(e, t('leaveCategoryPage.delete.errorBulk'))),
  })

  const handleBulkDelete = () => {
    if (selectedIds.length === 0) return
    if (window.confirm(t('leaveCategoryPage.delete.confirmBulk', { count: selectedIds.length }))) {
      bulkDeleteMutation.mutate(selectedIds)
    }
  }

  const createMutation = useMutation({
    mutationFn: () =>
      api.post('leave', {
        employee_id: Number(form.employee_id),
        leave_type_id: Number(form.leave_type_id || defaultLeaveTypeId),
        occurrence_type: category,
        start_date: form.start_date,
        end_date: form.is_hourly ? form.start_date : form.end_date,
        is_hourly: category === 'day_off' ? form.is_hourly : false,
        start_time: category === 'day_off' && form.is_hourly ? form.start_time : null,
        end_time: category === 'day_off' && form.is_hourly ? form.end_time : null,
        total_hours: category === 'day_off' && form.is_hourly && form.total_hours ? Number(form.total_hours) : null,
        reason: form.reason || null,
      }),
    onSuccess: () => {
      toast.success(category === 'day_off' ? t('leaveCategoryPage.dayOffCreatedToast') : t('leaveCategoryPage.vacationCreatedToast'))
      setDialogOpen(false)
      qc.invalidateQueries({ queryKey: ['leave-category'] })
      qc.invalidateQueries({ queryKey: ['leave-balance'] })
    },
    onError: (e) => toast.error(getApiErrorMessage(e, t('leaveCategoryPage.saveError'))),
  })

  const decide = useMutation({
    mutationFn: ({ id, action }: { id: number; action: 'approve' | 'reject' }) =>
      api.post(`leave/${id}/${action}`, {}),
    onSuccess: () => {
      toast.success(t('leaveCategoryPage.statusUpdatedToast'))
      qc.invalidateQueries({ queryKey: ['leave-category'] })
      qc.invalidateQueries({ queryKey: ['leave-balance'] })
    },
    onError: (e) => toast.error(getApiErrorMessage(e, t('leaveCategoryPage.statusUpdateError'))),
  })

  const isDayOff = category === 'day_off'
  const title = isDayOff ? t('leaveCategoryPage.dayOffTitle') : t('leaveCategoryPage.vacationTitle')
  const description = isDayOff
    ? t('leaveCategoryPage.dayOffDescription')
    : t('leaveCategoryPage.vacationDescription')

  const rows = requests.data?.data ?? []
  const allIds = rows.map((r) => r.id)
  const allSelected = allIds.length > 0 && allIds.every((id) => selectedIds.includes(id))

  const toggleAll = () => {
    setSelectedIds((prev) => (allSelected ? prev.filter((id) => !allIds.includes(id)) : [...new Set([...prev, ...allIds])]))
  }
  const toggleOne = (id: number) => {
    setSelectedIds((prev) => (prev.includes(id) ? prev.filter((x) => x !== id) : [...prev, id]))
  }

  const previewFraction = useMemo(() => {
    const hrs = Number(form.total_hours || 0)
    if (!Number.isFinite(hrs) || hrs <= 0) return '0'
    return (Math.min(1, hrs / 8)).toLocaleString('pt-AO', { maximumFractionDigits: 2 })
  }, [form.total_hours])

  return (
    <div className="space-y-6">
      {!embeddedEmployee ? (
        <PageHeader
          eyebrow={t('leaveCategoryPage.eyebrow')}
          title={title}
          description={description}
          actions={
            <div className="flex flex-wrap items-center gap-2">
              <ReportExportBar
                endpoint="leave/report.pdf"
                filenamePrefix={isDayOff ? 'relatorio-folgas' : 'relatorio-ferias'}
                selectedIds={selectedIds}
                onClearSelection={() => setSelectedIds([])}
                filters={{
                  occurrence_type: category,
                  employee_id: employeeId ? Number(employeeId) : undefined,
                  status: statusFilter !== 'all' ? statusFilter : undefined,
                  search: search || undefined,
                }}
              />
              {canDelete && selectedIds.length > 0 && (
                <Button
                  variant="destructive"
                  onClick={handleBulkDelete}
                  disabled={bulkDeleteMutation.isPending}
                >
                  {bulkDeleteMutation.isPending ? (
                    <Loader2 className="mr-2 h-4 w-4 animate-spin" />
                  ) : (
                    <Trash2 className="mr-2 h-4 w-4" />
                  )}
                  {t('leaveCategoryPage.delete.button', { count: selectedIds.length })}
                </Button>
              )}
              {canCreate && (
                <>
                  <ContextualImportModal
                    context={isDayOff ? 'days_off' : 'vacations'}
                    onSuccess={() => {
                      qc.invalidateQueries({ queryKey: ['leave-category'] })
                      qc.invalidateQueries({ queryKey: ['leave'] })
                    }}
                  />
                  <Button onClick={() => setDialogOpen(true)}>
                    <Plus className="mr-2 h-4 w-4" />
                    {isDayOff ? t('leaveCategoryPage.scheduleDayOff') : t('leaveCategoryPage.scheduleVacation')}
                  </Button>
                </>
              )}
            </div>
          }
        />
      ) : (
        <div className="flex flex-wrap items-center justify-end gap-2">
          <ReportExportBar
            endpoint="leave/report.pdf"
            filenamePrefix={isDayOff ? 'relatorio-folgas' : 'relatorio-ferias'}
            selectedIds={selectedIds}
            onClearSelection={() => setSelectedIds([])}
            filters={{
              occurrence_type: category,
              employee_id: embeddedEmployee.id,
              status: statusFilter !== 'all' ? statusFilter : undefined,
              search: search || undefined,
            }}
          />
          {canCreate && (
            <Button size="sm" onClick={() => setDialogOpen(true)}>
              <Plus className="mr-1.5 h-4 w-4" />
              {isDayOff ? t('leaveCategoryPage.scheduleDayOff') : t('leaveCategoryPage.scheduleVacation')}
            </Button>
          )}
        </div>
      )}

      <Card>
        <CardContent className="flex flex-wrap items-end gap-3 pt-6">
          <div className="flex-1 min-w-[200px] space-y-1.5">
            <Label className="text-xs">{t('leaveCategoryPage.searchLabel')}</Label>
            <Input
              value={search}
              onChange={(e) => setSearch(e.target.value)}
              placeholder={t('leaveCategoryPage.searchPlaceholder')}
            />
          </div>
          {!embeddedEmployee && (
            <div className="w-[240px] space-y-1.5">
              <Label className="text-xs">{t('leaveCategoryPage.employee')}</Label>
              <EmployeeCombobox
                allowAll
                value={employeeId}
                onChange={(v) => {
                  setEmployeeId(v)
                  const next = new URLSearchParams(searchParams)
                  if (v) next.set('employee_id', v)
                  else next.delete('employee_id')
                  setSearchParams(next, { replace: true })
                }}
              />
            </div>
          )}
          <div className="space-y-1.5">
            <Label className="text-xs">{t('leaveCategoryPage.status')}</Label>
            <Select value={statusFilter} onValueChange={setStatusFilter}>
              <SelectTrigger className="w-[150px]"><SelectValue /></SelectTrigger>
              <SelectContent>
                <SelectItem value="all">{t('leaveCategoryPage.all')}</SelectItem>
                <SelectItem value="pending">{t('leaveCategoryPage.statuses.pending')}</SelectItem>
                <SelectItem value="approved">{t('leaveCategoryPage.statuses.approved')}</SelectItem>
                <SelectItem value="rejected">{t('leaveCategoryPage.statuses.rejected')}</SelectItem>
              </SelectContent>
            </Select>
          </div>
          <div className="space-y-1.5">
            <Label className="text-xs">{t('leaveCategoryPage.discount.label')}</Label>
            <Select value={deductFilter} onValueChange={(v) => setDeductFilter(v as 'all' | '1' | '0')}>
              <SelectTrigger className="w-[160px]"><SelectValue /></SelectTrigger>
              <SelectContent>
                <SelectItem value="all">{t('leaveCategoryPage.discount.all')}</SelectItem>
                <SelectItem value="1">{t('leaveCategoryPage.discount.with')}</SelectItem>
                <SelectItem value="0">{t('leaveCategoryPage.discount.without')}</SelectItem>
              </SelectContent>
            </Select>
          </div>
        </CardContent>
      </Card>

      {employeeId && selectedBalanceQuery.data && (
        <Card className="border-primary/30 bg-primary/[0.03]">
          <CardContent className="pt-5 pb-4 space-y-4">
            <div className="flex flex-wrap items-center justify-between gap-3">
              <div className="flex items-center gap-2">
                <Palmtree className="h-4 w-4 text-primary" />
                <div>
                  <h3 className="text-sm font-semibold">
                    {t('leaveCategoryPage.balance.title', { name: selectedBalanceQuery.data.employee_name ?? `#${employeeId}` })}
                  </h3>
                  <p className="text-xs text-muted-foreground">
                    {t('leaveCategoryPage.balance.subtitle', {
                      days: selectedBalanceQuery.data.annual_entitlement,
                      year: selectedBalanceQuery.data.year ?? balanceYear,
                    })}
                    {selectedBalanceQuery.data.require_vacation_exhausted_before_day_off && (
                      <> · {t('leaveCategoryPage.balance.exhaustRuleHint')}</>
                    )}
                  </p>
                </div>
              </div>
              <div className="flex items-center gap-2">
                <Label className="text-xs text-muted-foreground">{t('leaveCategoryPage.balance.year')}</Label>
                <Input
                  type="number"
                  min={2020}
                  max={2100}
                  className="h-8 w-[90px] bg-background text-xs"
                  value={balanceYear}
                  onChange={(e) => {
                    const parsed = Number(e.target.value)
                    if (Number.isFinite(parsed) && parsed >= 2000 && parsed <= 2100) {
                      setBalanceYear(parsed)
                    }
                  }}
                />
              </div>
            </div>

            <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
              <div className="rounded-lg border bg-background p-3">
                <p className="text-[11px] uppercase tracking-wider text-muted-foreground">{t('leaveCategoryPage.balance.totalAnnual')}</p>
                <p className="mt-1 text-xl font-bold tabular-nums">{selectedBalanceQuery.data.annual_entitlement} d</p>
              </div>
              <div className="rounded-lg border bg-background p-3">
                <p className="text-[11px] uppercase tracking-wider text-muted-foreground">{t('leaveCategoryPage.balance.used')}</p>
                <p className="mt-1 text-xl font-bold tabular-nums text-info">{selectedBalanceQuery.data.days_used} d</p>
              </div>
              <div className="rounded-lg border border-primary/40 bg-background p-3">
                <p className="text-[11px] uppercase tracking-wider text-muted-foreground">{t('leaveCategoryPage.balance.remaining')}</p>
                <p className="mt-1 text-xl font-bold tabular-nums text-primary">{selectedBalanceQuery.data.days_remaining} d</p>
              </div>
              <div className="rounded-lg border bg-background p-3">
                <p className="text-[11px] uppercase tracking-wider text-muted-foreground">{t('leaveCategoryPage.balance.pending')}</p>
                <p className="mt-1 text-xl font-bold tabular-nums text-warning">{selectedBalanceQuery.data.days_pending} d</p>
              </div>
            </div>

            <div className="space-y-1">
              <div className="flex items-center justify-between text-xs text-muted-foreground">
                <span>{t('leaveCategoryPage.balance.progress')}</span>
                <span className="font-medium text-foreground">
                  {t('leaveCategoryPage.balance.usedPct', {
                    pct: Math.min(
                      100,
                      Math.round(
                        ((selectedBalanceQuery.data.days_used || 0)
                          / Math.max(1, selectedBalanceQuery.data.annual_entitlement || 22))
                          * 100,
                      ),
                    ),
                  })}
                </span>
              </div>
              <div className="h-2 w-full overflow-hidden rounded-full bg-muted">
                <div
                  className="h-full rounded-full bg-primary transition-all"
                  style={{
                    width: `${Math.min(
                      100,
                      Math.round(
                        ((selectedBalanceQuery.data.days_used || 0)
                          / Math.max(1, selectedBalanceQuery.data.annual_entitlement || 22))
                          * 100,
                      ),
                    )}%`,
                  }}
                />
              </div>
            </div>
          </CardContent>
        </Card>
      )}

      {requests.data?.summary && (
        <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
          <KpiCard
            label={isDayOff ? t('leaveCategoryPage.summary.totalDaysOff') : t('leaveCategoryPage.summary.totalVacations')}
            value={requests.data.summary.total_records}
            subtitle={t('leaveCategoryPage.summary.employeesCount', { count: requests.data.summary.unique_employees })}
            icon={Users}
            accent="primary"
          />
          <KpiCard
            label={t('leaveCategoryPage.summary.totalDays')}
            value={`${requests.data.summary.total_days} d`}
            subtitle={t('leaveCategoryPage.summary.approvedPending', {
              approved: requests.data.summary.approved_count,
              pending: requests.data.summary.pending_count,
            })}
            icon={CalendarDays}
            accent="info"
          />
          <KpiCard
            label={t('leaveCategoryPage.discount.with')}
            value={requests.data.summary.deduct_count}
            subtitle={t('leaveCategoryPage.summary.deductSubtitle')}
            icon={Receipt}
            accent="destructive"
          />
          <KpiCard
            label={t('leaveCategoryPage.discount.without')}
            value={requests.data.summary.no_deduct_count}
            subtitle={t('leaveCategoryPage.summary.noDeductSubtitle')}
            icon={CheckCircle2}
            accent="success"
          />
        </div>
      )}

      {requests.isLoading && <LoadingState />}
      {requests.isError && <ErrorState message={t('leaveCategoryPage.loadError')} onRetry={requests.refetch} />}
      {!requests.isLoading && rows.length === 0 && (
        <EmptyState
          title={isDayOff ? t('leaveCategoryPage.emptyDayOffTitle') : t('leaveCategoryPage.emptyVacationTitle')}
          description={t('leaveCategoryPage.emptyDescription')}
        />
      )}

      {rows.length > 0 && (
        <Card>
          <CardContent className="p-0">
            <div className="overflow-x-auto">
              <table className="w-full min-w-[920px]">
                <thead className="border-b border-border bg-muted/30 text-left text-xs uppercase text-muted-foreground">
                  <tr>
                    <th className="w-10 px-4 py-3">
                      <Checkbox checked={allSelected} onCheckedChange={toggleAll} aria-label={t('leaveCategoryPage.selectAll')} />
                    </th>
                    <th className="px-4 py-3 font-medium">{t('leaveCategoryPage.colEmployee')}</th>
                    <th className="px-4 py-3 font-medium">{t('leaveCategoryPage.colPeriodSchedule')}</th>
                    <th className="px-4 py-3 font-medium text-right">{t('leaveCategoryPage.colDuration')}</th>
                    <th className="px-4 py-3 font-medium text-center">{t('leaveCategoryPage.discount.label')}</th>
                    <th className="px-4 py-3 font-medium">{t('leaveCategoryPage.colDocuments')}</th>
                    <th className="px-4 py-3 font-medium">{t('leaveCategoryPage.colStatus')}</th>
                    <th className="px-4 py-3 font-medium text-right">{t('leaveCategoryPage.colActions')}</th>
                  </tr>
                </thead>
                <tbody className="divide-y divide-border text-sm">
                  {rows.map((r) => (
                    <tr key={r.id} className="hover:bg-muted/30">
                      <td className="px-4 py-3">
                        <Checkbox
                          checked={selectedIds.includes(r.id)}
                          onCheckedChange={() => toggleOne(r.id)}
                          aria-label={t('leaveCategoryPage.selectOne', { id: r.id })}
                        />
                      </td>
                      <td className="px-4 py-3">
                        <p className="font-medium">{r.employee?.full_name ?? `#${r.employee_id}`}</p>
                        <p className="text-xs text-muted-foreground">{r.employee?.employee_code}</p>
                      </td>
                      <td className="px-4 py-3">
                        <p className="font-medium">
                          {r.start_date}
                          {!r.is_hourly && r.end_date !== r.start_date ? ` – ${r.end_date}` : ''}
                        </p>
                        {r.is_hourly && r.start_time && r.end_time && (
                          <p className="text-xs text-primary flex items-center gap-1 mt-0.5">
                            <Clock className="h-3 w-3" />
                            {r.start_time} – {r.end_time}
                          </p>
                        )}
                      </td>
                      <td className="px-4 py-3 text-right">
                        {r.is_hourly ? (
                          <Badge variant="outline" className="bg-primary/5 text-primary border-primary/25">
                            {t('leaveCategoryPage.hoursDayLabel', { hours: r.total_hours ?? 0, days: r.total_days })}
                          </Badge>
                        ) : (
                          <span className="font-medium">{t('leaveCategoryPage.daysCount', { days: r.total_days })}</span>
                        )}
                      </td>
                      <td className="px-4 py-3 text-center">
                        <Badge variant={r.deduct_from_salary ? 'destructive' : 'secondary'}>
                          {r.deduct_from_salary ? t('leaveCategoryPage.discount.with') : t('leaveCategoryPage.discount.without')}
                        </Badge>
                      </td>
                      <td className="px-4 py-3">
                        <LeaveDocumentActions leave={r} />
                      </td>
                      <td className="px-4 py-3">
                        <Badge className={statusStyle[r.status] ?? ''}>
                          {STATUS_KEYS[r.status] ? t(STATUS_KEYS[r.status]) : r.status}
                        </Badge>
                      </td>
                      <td className="px-4 py-3 text-right">
                        <div className="flex items-center justify-end gap-1">
                          <DocumentSignaturesButton
                            signableType="leave_request"
                            signableId={r.id}
                            documentTitle={`${r.leave_type?.name ?? t('leaveCategoryPage.absenceDefault')} — ${r.employee?.full_name ?? ''}`}
                            compact
                          />
                          <Button
                            type="button"
                            variant="ghost"
                            size="icon-sm"
                            title={t('leaveCategoryPage.receiptPdfTitle')}
                            onClick={() => api.downloadFile(`leave/${r.id}/receipt.pdf`, `comprovativo-${r.id}.pdf`)}
                          >
                            <FileDown className="h-3.5 w-3.5" />
                          </Button>
                          {canApprove && r.status === 'pending' && (
                            <>
                              <Button
                                type="button"
                                variant="ghost"
                                size="icon-sm"
                                className="text-success"
                                onClick={() => decide.mutate({ id: r.id, action: 'approve' })}
                              >
                                <Check className="h-4 w-4" />
                              </Button>
                              <Button
                                type="button"
                                variant="ghost"
                                size="icon-sm"
                                className="text-destructive"
                                onClick={() => decide.mutate({ id: r.id, action: 'reject' })}
                              >
                                <X className="h-4 w-4" />
                              </Button>
                            </>
                          )}
                          {canDelete && (
                            <Button
                              type="button"
                              variant="ghost"
                              size="icon-sm"
                              className="text-destructive"
                              title={t('leaveCategoryPage.delete.title')}
                              disabled={deleteOneMutation.isPending}
                              onClick={() => {
                                if (window.confirm(t('leaveCategoryPage.delete.confirmOne', { name: r.employee?.full_name ?? `#${r.employee_id}`, date: r.start_date }))) {
                                  deleteOneMutation.mutate(r.id)
                                }
                              }}
                            >
                              <Trash2 className="h-3.5 w-3.5" />
                            </Button>
                          )}
                        </div>
                      </td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
            <PaginationBar
              meta={requests.data?.meta}
              page={page}
              onPageChange={setPage}
              perPage={perPage}
              onPerPageChange={setPerPage}
            />
          </CardContent>
        </Card>
      )}

      <Dialog open={dialogOpen} onOpenChange={setDialogOpen}>
        <DialogContent className="sm:max-w-lg">
          <DialogHeader>
            <DialogTitle>{isDayOff ? t('leaveCategoryPage.scheduleDayOff') : t('leaveCategoryPage.scheduleVacation')}</DialogTitle>
            <DialogDescription>
              {isDayOff
                ? t('leaveCategoryPage.modalDayOffDesc')
                : t('leaveCategoryPage.modalVacationDesc')}
            </DialogDescription>
          </DialogHeader>
          <div className="grid gap-4 py-2 min-w-0 [&>*]:min-w-0">
            <div className="space-y-1.5">
              <Label>{t('leaveCategoryPage.employeeRequired')}</Label>
              <EmployeeCombobox
                value={form.employee_id}
                onChange={(v) => setForm((p) => ({ ...p, employee_id: v }))}
              />
            </div>

            {form.employee_id && modalBalanceQuery.data && (
              <div className={`rounded-lg border p-3 text-xs ${dayOffBlockedByVacationRule ? 'border-destructive/50 bg-destructive/10 text-destructive' : 'border-border bg-muted/30 text-muted-foreground'}`}>
                <div className="flex items-start gap-2">
                  {dayOffBlockedByVacationRule && <AlertTriangle className="mt-0.5 h-4 w-4 shrink-0" />}
                  <div className="space-y-0.5">
                    <p className="font-semibold text-foreground">
                      {t('leaveCategoryPage.balance.modalSummary', {
                        year: modalYear,
                        used: modalBalanceQuery.data.days_used,
                        total: modalBalanceQuery.data.annual_entitlement,
                      })}{' '}
                      ·{' '}
                      <span className="text-primary">
                        {t('leaveCategoryPage.balance.modalRemaining', { remaining: modalBalanceQuery.data.days_remaining })}
                      </span>
                    </p>
                    {dayOffBlockedByVacationRule && (
                      <p>
                        {t('leaveCategoryPage.balance.dayOffBlocked', { total: modalBalanceQuery.data.annual_entitlement })}
                      </p>
                    )}
                  </div>
                </div>
              </div>
            )}

            {isDayOff && (
              <div className="space-y-2 rounded-lg border border-border bg-muted/20 p-3">
                <Label className="text-xs font-semibold uppercase tracking-wider text-muted-foreground">
                  {t('leaveCategoryPage.dayOffModality')}
                </Label>
                <div className="grid grid-cols-2 gap-2">
                  <Button
                    type="button"
                    variant={!form.is_hourly ? 'default' : 'outline'}
                    size="sm"
                    onClick={() => setForm((p) => ({ ...p, is_hourly: false }))}
                  >
                    {t('leaveCategoryPage.fullDay')}
                  </Button>
                  <Button
                    type="button"
                    variant={form.is_hourly ? 'default' : 'outline'}
                    size="sm"
                    onClick={() => setForm((p) => ({ ...p, is_hourly: true, end_date: p.start_date }))}
                  >
                    {t('leaveCategoryPage.hourlyHalfDay')}
                  </Button>
                </div>

                {form.is_hourly && (
                  <div className="space-y-3 pt-2">
                    <div className="flex flex-wrap gap-2">
                      <Button
                        type="button"
                        variant="secondary"
                        size="sm"
                        className="text-xs"
                        onClick={() =>
                          setForm((p) => ({ ...p, start_time: '08:00', end_time: '12:00', total_hours: '4' }))
                        }
                      >
                        {t('leaveCategoryPage.halfDayMorning')}
                      </Button>
                      <Button
                        type="button"
                        variant="secondary"
                        size="sm"
                        className="text-xs"
                        onClick={() =>
                          setForm((p) => ({ ...p, start_time: '13:00', end_time: '17:00', total_hours: '4' }))
                        }
                      >
                        {t('leaveCategoryPage.halfDayAfternoon')}
                      </Button>
                    </div>
                    <div className="grid grid-cols-3 gap-2">
                      <div className="space-y-1">
                        <Label className="text-xs">{t('leaveCategoryPage.startLabel')}</Label>
                        <Input
                          type="time"
                          value={form.start_time}
                          onChange={(e) => {
                            const st = e.target.value
                            const hrs = calcHoursDiff(st, form.end_time)
                            setForm((p) => ({ ...p, start_time: st, total_hours: hrs || p.total_hours }))
                          }}
                        />
                      </div>
                      <div className="space-y-1">
                        <Label className="text-xs">{t('leaveCategoryPage.endLabel')}</Label>
                        <Input
                          type="time"
                          value={form.end_time}
                          onChange={(e) => {
                            const et = e.target.value
                            const hrs = calcHoursDiff(form.start_time, et)
                            setForm((p) => ({ ...p, end_time: et, total_hours: hrs || p.total_hours }))
                          }}
                        />
                      </div>
                      <div className="space-y-1">
                        <Label className="text-xs">{t('leaveCategoryPage.hoursLabel')}</Label>
                        <Input
                          type="number"
                          step="0.5"
                          min="0.5"
                          max="12"
                          value={form.total_hours}
                          onChange={(e) => setForm((p) => ({ ...p, total_hours: e.target.value }))}
                        />
                      </div>
                    </div>
                    <p className="text-xs text-muted-foreground">
                      {t('leaveCategoryPage.estimatedEquivPrefix')}{' '}
                      <strong>{t('leaveCategoryPage.estimatedEquivValue', { hours: form.total_hours || 0, fraction: previewFraction })}</strong>{' '}
                      {t('leaveCategoryPage.estimatedEquivSuffix')}
                    </p>
                  </div>
                )}
              </div>
            )}

            <div className={form.is_hourly ? 'grid grid-cols-1 gap-3' : 'grid grid-cols-2 gap-3'}>
              <div className="space-y-1.5">
                <Label>{form.is_hourly ? t('leaveCategoryPage.dayOffDateRequired') : t('leaveCategoryPage.startDateRequired')}</Label>
                <Input
                  type="date"
                  value={form.start_date}
                  onChange={(e) => {
                    const val = e.target.value
                    setForm((p) => ({
                      ...p,
                      start_date: val,
                      end_date: p.is_hourly || p.end_date < val ? val : p.end_date,
                    }))
                  }}
                />
              </div>
              {!form.is_hourly && (
                <div className="space-y-1.5">
                  <Label>{t('leaveCategoryPage.endDateRequired')}</Label>
                  <Input
                    type="date"
                    min={form.start_date}
                    value={form.end_date}
                    onChange={(e) => setForm((p) => ({ ...p, end_date: e.target.value }))}
                  />
                </div>
              )}
            </div>

            <div className="space-y-1.5">
              <Label>{t('leaveCategoryPage.reasonNotesLabel')}</Label>
              <Textarea
                rows={2}
                value={form.reason}
                onChange={(e) => setForm((p) => ({ ...p, reason: e.target.value }))}
              />
            </div>
          </div>
          <DialogFooter>
            <Button variant="outline" onClick={() => setDialogOpen(false)}>{t('leaveCategoryPage.cancel')}</Button>
            <Button
              disabled={!form.employee_id || !form.start_date || dayOffBlockedByVacationRule || createMutation.isPending}
              onClick={() => createMutation.mutate()}
            >
              {createMutation.isPending && <Loader2 className="mr-2 h-4 w-4 animate-spin" />}
              {t('leaveCategoryPage.save')}
            </Button>
          </DialogFooter>
        </DialogContent>
      </Dialog>
    </div>
  )
}
