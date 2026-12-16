import { useState } from 'react'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { useTranslation } from 'react-i18next'
import { Plus, Percent, CheckCircle2, XCircle, Send, Loader2, Users } from 'lucide-react'
import { toast } from 'sonner'
import { api, getApiErrorMessage } from '@/lib/api'
import { useAuthStore, hasPermission } from '@/stores/auth-store'
import { Card, CardContent } from '@/components/ui/card'
import { Button } from '@/components/ui/button'
import { Input } from '@/components/ui/input'
import { Label } from '@/components/ui/label'
import { Badge } from '@/components/ui/badge'
import {
  Dialog,
  DialogContent,
  DialogFooter,
  DialogHeader,
  DialogTitle,
  DialogTrigger,
} from '@/components/ui/dialog'
import {
  Select,
  SelectContent,
  SelectItem,
  SelectTrigger,
  SelectValue,
} from '@/components/ui/select'
import { PageHeader, LoadingState, EmptyState, ErrorState } from '@/components/shared/page-header'
import { EmployeeCombobox } from '@/components/shared/employee-combobox'
import type { Department, Employee, PerformanceEvaluation, PerformanceStatus, PerformanceTargetType, Position, Paginated } from '@/types'

export function PerformancePage() {
  const { t } = useTranslation()
  const user = useAuthStore((s) => s.user)
  const canCreate = hasPermission(user, 'create_performance')
  const canUpdate = hasPermission(user, 'update_performance')

  const currentMonth = new Date().toISOString().slice(0, 7)
  const [search, setSearch] = useState('')
  const [targetTypeFilter, setTargetTypeFilter] = useState<'all' | PerformanceTargetType>('all')
  const [statusFilter, setStatusFilter] = useState<string>('all')
  const [monthFilter, setMonthFilter] = useState<string>('')

  const evaluations = useQuery({
    queryKey: ['performance', 'monthly', search, targetTypeFilter, statusFilter, monthFilter],
    queryFn: () =>
      api.get<Paginated<PerformanceEvaluation>>('performance', {
        cycle: 'monthly',
        search: search || undefined,
        target_type: targetTypeFilter !== 'all' ? targetTypeFilter : undefined,
        status: statusFilter !== 'all' ? statusFilter : undefined,
        reference_month: monthFilter || undefined,
        per_page: 30,
      }),
  })

  return (
    <div className="space-y-6">
      <PageHeader
        title={t('performance.monthlyTitle')}
        description={t('performance.monthlyDescription')}
        actions={
          canCreate ? (
            <div className="flex flex-wrap gap-2">
              <BulkMonthlyDialog defaultMonth={monthFilter || currentMonth} onCreated={() => evaluations.refetch()} />
              <NewEvaluationDialog defaultMonth={monthFilter || currentMonth} onCreated={() => evaluations.refetch()} />
            </div>
          ) : undefined
        }
      />

      <Card>
        <CardContent className="flex flex-wrap items-end gap-3 pt-6">
          <div className="flex-1 min-w-[200px] space-y-1.5">
            <Label className="text-xs">{t('common.search')}</Label>
            <Input
              value={search}
              onChange={(e) => setSearch(e.target.value)}
              placeholder={t('performance.searchPlaceholder')}
            />
          </div>
          <div className="space-y-1.5">
            <Label className="text-xs">{t('performance.targetTypeLabel', { defaultValue: 'Avaliado' })}</Label>
            <Select value={targetTypeFilter} onValueChange={(v) => setTargetTypeFilter(v as 'all' | PerformanceTargetType)}>
              <SelectTrigger className="w-[170px]"><SelectValue /></SelectTrigger>
              <SelectContent>
                <SelectItem value="all">{t('common.all')}</SelectItem>
                <SelectItem value="employee">{t('performance.targets.employee', { defaultValue: 'Funcionário' })}</SelectItem>
                <SelectItem value="department">{t('performance.targets.department', { defaultValue: 'Departamento' })}</SelectItem>
                <SelectItem value="position">{t('performance.targets.position', { defaultValue: 'Cargo' })}</SelectItem>
              </SelectContent>
            </Select>
          </div>
          <div className="space-y-1.5">
            <Label className="text-xs">{t('performance.refMonthLabel')}</Label>
            <Input
              type="month"
              className="w-[170px]"
              value={monthFilter}
              onChange={(e) => setMonthFilter(e.target.value)}
            />
          </div>
          <div className="space-y-1.5">
            <Label className="text-xs">{t('performance.statusLabel')}</Label>
            <Select value={statusFilter} onValueChange={setStatusFilter}>
              <SelectTrigger className="w-[180px]"><SelectValue /></SelectTrigger>
              <SelectContent>
                <SelectItem value="all">{t('common.all')}</SelectItem>
                <SelectItem value="draft">{t('performance.statuses.draft')}</SelectItem>
                <SelectItem value="submitted">{t('performance.statuses.submitted')}</SelectItem>
                <SelectItem value="approved">{t('performance.statuses.approved')}</SelectItem>
                <SelectItem value="rejected">{t('performance.statuses.rejected')}</SelectItem>
              </SelectContent>
            </Select>
          </div>
          {monthFilter && (
            <Button variant="ghost" size="sm" onClick={() => setMonthFilter('')}>
              {t('performance.clearMonth')}
            </Button>
          )}
        </CardContent>
      </Card>

      {evaluations.isLoading ? (
        <LoadingState />
      ) : evaluations.isError ? (
        <ErrorState message={t('performance.error')} onRetry={evaluations.refetch} />
      ) : (evaluations.data?.data?.length ?? 0) === 0 ? (
        <EmptyState title={t('performance.empty')} />
      ) : (
        <Card>
          <CardContent className="p-0">
            <div className="overflow-x-auto">
              <table className="w-full text-sm">
                <thead>
                  <tr className="border-b text-left text-xs uppercase text-muted-foreground">
                    <th className="px-4 py-3 font-medium">{t('performance.colMonth')}</th>
                    <th className="px-4 py-3 font-medium">{t('performance.colTarget', { defaultValue: 'Avaliado (Func. / Dept. / Cargo)' })}</th>
                    <th className="px-4 py-3 font-medium">{t('performance.colPerformancePct')}</th>
                    <th className="px-4 py-3 font-medium">{t('performance.colStatus')}</th>
                    <th className="px-4 py-3 text-right font-medium">{t('common.actions')}</th>
                  </tr>
                </thead>
                <tbody>
                  {evaluations.data?.data?.map((ev) => (
                    <EvaluationRow key={ev.id} ev={ev} canUpdate={canUpdate} onChange={() => evaluations.refetch()} />
                  ))}
                </tbody>
              </table>
            </div>
          </CardContent>
        </Card>
      )}
    </div>
  )
}

function EvaluationRow({ ev, canUpdate, onChange }: { ev: PerformanceEvaluation; canUpdate: boolean; onChange: () => void }) {
  const { t } = useTranslation()
  const qc = useQueryClient()

  const submit = useMutation({
    mutationFn: () => api.put<PerformanceEvaluation>(`performance/${ev.id}`, { status: 'submitted' }),
    onSuccess: () => {
      toast.success(t('performance.submittedToast'))
      qc.invalidateQueries({ queryKey: ['performance'] })
      qc.invalidateQueries({ queryKey: ['performance-annual-summary'] })
      onChange()
    },
    onError: (e) => toast.error(getApiErrorMessage(e, t('performance.error'))),
  })
  const approve = useMutation({
    mutationFn: () => api.post<PerformanceEvaluation>(`performance/${ev.id}/approve`),
    onSuccess: () => {
      toast.success(t('performance.approvedToast'))
      qc.invalidateQueries({ queryKey: ['performance'] })
      qc.invalidateQueries({ queryKey: ['performance-annual-summary'] })
      onChange()
    },
    onError: (e) => toast.error(getApiErrorMessage(e, t('performance.error'))),
  })
  const reject = useMutation({
    mutationFn: () => api.post<PerformanceEvaluation>(`performance/${ev.id}/reject`),
    onSuccess: () => {
      toast.success(t('performance.rejectedToast'))
      qc.invalidateQueries({ queryKey: ['performance'] })
      qc.invalidateQueries({ queryKey: ['performance-annual-summary'] })
      onChange()
    },
    onError: (e) => toast.error(getApiErrorMessage(e, t('performance.error'))),
  })

  const pct = ev.percentage ?? ev.score ?? 0
  const targetType = ev.target_type ?? 'employee'
  const targetName = targetType === 'department'
    ? (ev.department?.name ?? '—')
    : targetType === 'position'
      ? (ev.position?.title ?? '—')
      : (ev.employee?.full_name ?? '—')
  const targetSub = targetType === 'employee' ? ev.employee?.employee_code : (ev.target_type_label ?? targetType)

  return (
    <tr className="border-b last:border-0">
      <td className="px-4 py-3 font-medium">{ev.reference_month ?? ev.period}</td>
      <td className="px-4 py-3">
        <div className="flex flex-wrap items-center gap-1.5">
          <span>{targetName}</span>
          {targetType !== 'employee' && (
            <Badge variant="outline" className="text-[11px]">{ev.target_type_label ?? targetType}</Badge>
          )}
        </div>
        {targetSub && (
          <div className="text-xs text-muted-foreground">{targetSub}</div>
        )}
      </td>
      <td className="px-4 py-3">
        <span className="inline-flex items-center gap-1 font-semibold">
          <Percent className="h-3.5 w-3.5 text-primary" />
          {Number(pct).toFixed(2)}%
        </span>
      </td>
      <td className="px-4 py-3"><Badge variant={ev.status_variant}>{ev.status_label}</Badge></td>
      <td className="px-4 py-3 text-right">
        {canUpdate && (
          <div className="flex justify-end gap-1">
            {ev.status === 'draft' && (
              <Button size="sm" variant="ghost" onClick={() => submit.mutate()} disabled={submit.isPending}>
                <Send className="mr-1 h-3.5 w-3.5" /> {t('performance.actions.submit')}
              </Button>
            )}
            {ev.status === 'submitted' && (
              <>
                <Button size="sm" variant="ghost" onClick={() => approve.mutate()} disabled={approve.isPending}>
                  <CheckCircle2 className="mr-1 h-3.5 w-3.5" /> {t('performance.actions.approve')}
                </Button>
                <Button size="sm" variant="ghost" onClick={() => reject.mutate()} disabled={reject.isPending}>
                  <XCircle className="mr-1 h-3.5 w-3.5" /> {t('performance.actions.reject')}
                </Button>
              </>
            )}
          </div>
        )}
      </td>
    </tr>
  )
}

function NewEvaluationDialog({ defaultMonth, onCreated }: { defaultMonth: string; onCreated: () => void }) {
  const { t } = useTranslation()
  const qc = useQueryClient()
  const [open, setOpen] = useState(false)
  const [form, setForm] = useState({
    target_type: 'employee' as PerformanceTargetType,
    employee_id: '',
    department_id: '',
    position_id: '',
    reference_month: defaultMonth,
    score: '',
    strengths: '',
    improvements: '',
    status: 'submitted' as PerformanceStatus,
  })

  const departmentsQuery = useQuery({
    queryKey: ['departments-list'],
    queryFn: () => api.get<Paginated<Department>>('departments', { per_page: 100 }),
    enabled: open && form.target_type === 'department',
  })

  const positionsQuery = useQuery({
    queryKey: ['positions-list'],
    queryFn: () => api.get<Paginated<Position>>('positions', { per_page: 100 }),
    enabled: open && form.target_type === 'position',
  })

  const clampedPct = Math.min(100, Math.max(0, Number(form.score || 0)))

  const create = useMutation({
    mutationFn: () =>
      api.post<PerformanceEvaluation>('performance', {
        target_type: form.target_type,
        employee_id: form.target_type === 'employee' ? Number(form.employee_id) : null,
        department_id: form.target_type === 'department' ? Number(form.department_id) : null,
        position_id: form.target_type === 'position' ? Number(form.position_id) : null,
        period: form.reference_month,
        reference_month: form.reference_month,
        reference_year: Number(form.reference_month.slice(0, 4)),
        cycle: 'monthly',
        max_score: 100,
        score: form.score !== '' ? clampedPct : null,
        strengths: form.strengths || null,
        improvements: form.improvements || null,
        status: form.status === 'submitted' ? 'submitted' : 'draft',
      }),
    onSuccess: () => {
      toast.success(t('performance.monthlyCreatedToast'))
      setOpen(false)
      setForm({ ...form, employee_id: '', department_id: '', position_id: '', score: '', strengths: '', improvements: '' })
      qc.invalidateQueries({ queryKey: ['performance-annual-summary'] })
      onCreated()
    },
    onError: (e) => toast.error(getApiErrorMessage(e, t('performance.error'))),
  })

  const hasTarget =
    (form.target_type === 'employee' && Boolean(form.employee_id))
    || (form.target_type === 'department' && Boolean(form.department_id))
    || (form.target_type === 'position' && Boolean(form.position_id))

  return (
    <Dialog open={open} onOpenChange={setOpen}>
      <DialogTrigger asChild>
        <Button>
          <Plus className="mr-2 h-4 w-4" />
          {t('performance.newMonthlyBtn')}
        </Button>
      </DialogTrigger>
      <DialogContent>
        <DialogHeader>
          <DialogTitle>{t('performance.newMonthlyModalTitle')}</DialogTitle>
        </DialogHeader>
        <div className="space-y-3">
          <div className="space-y-1.5">
            <Label>{t('performance.targetTypeLabel', { defaultValue: 'Tipo de Avaliado' })}</Label>
            <Select
              value={form.target_type}
              onValueChange={(v) => setForm({ ...form, target_type: v as PerformanceTargetType })}
            >
              <SelectTrigger><SelectValue /></SelectTrigger>
              <SelectContent>
                <SelectItem value="employee">{t('performance.targets.employee', { defaultValue: 'Funcionário' })}</SelectItem>
                <SelectItem value="department">{t('performance.targets.department', { defaultValue: 'Departamento' })}</SelectItem>
                <SelectItem value="position">{t('performance.targets.position', { defaultValue: 'Cargo' })}</SelectItem>
              </SelectContent>
            </Select>
          </div>
          {form.target_type === 'employee' && (
            <div className="space-y-1.5">
              <Label>{t('performance.employeeRequired')}</Label>
              <EmployeeCombobox
                value={form.employee_id}
                onChange={(val) => setForm({ ...form, employee_id: val })}
                placeholder={t('performance.selectEmployeePlaceholder')}
              />
            </div>
          )}
          {form.target_type === 'department' && (
            <div className="space-y-1.5">
              <Label>{t('employeesPage.department', { defaultValue: 'Departamento' })} *</Label>
              <Select value={form.department_id} onValueChange={(val) => setForm({ ...form, department_id: val })}>
                <SelectTrigger><SelectValue placeholder={t('common.select', { defaultValue: 'Selecionar departamento' })} /></SelectTrigger>
                <SelectContent>
                  {(departmentsQuery.data?.data ?? []).map((d) => (
                    <SelectItem key={d.id} value={String(d.id)}>{d.name}</SelectItem>
                  ))}
                </SelectContent>
              </Select>
            </div>
          )}
          {form.target_type === 'position' && (
            <div className="space-y-1.5">
              <Label>{t('employeesPage.position', { defaultValue: 'Cargo' })} *</Label>
              <Select value={form.position_id} onValueChange={(val) => setForm({ ...form, position_id: val })}>
                <SelectTrigger><SelectValue placeholder={t('common.select', { defaultValue: 'Selecionar cargo' })} /></SelectTrigger>
                <SelectContent>
                  {(positionsQuery.data?.data ?? []).map((p) => (
                    <SelectItem key={p.id} value={String(p.id)}>{p.title}</SelectItem>
                  ))}
                </SelectContent>
              </Select>
            </div>
          )}
          <div className="grid grid-cols-2 gap-3">
            <div className="space-y-1.5">
              <Label>{t('performance.refMonthRequired')}</Label>
              <Input
                type="month"
                value={form.reference_month}
                onChange={(e) => setForm({ ...form, reference_month: e.target.value })}
              />
            </div>
            <div className="space-y-1.5">
              <Label>{t('performance.initialStatusLabel')}</Label>
              <Select value={form.status} onValueChange={(v) => setForm({ ...form, status: v as PerformanceStatus })}>
                <SelectTrigger><SelectValue /></SelectTrigger>
                <SelectContent>
                  <SelectItem value="draft">{t('performance.statuses.draft')}</SelectItem>
                  <SelectItem value="submitted">{t('performance.statuses.submitted')}</SelectItem>
                </SelectContent>
              </Select>
            </div>
          </div>
          <div className="space-y-1.5">
            <div className="flex items-center justify-between">
              <Label>{t('performance.scoreRangeRequired')}</Label>
              {form.score !== '' && (
                <Badge variant="secondary">{clampedPct.toFixed(2)}%</Badge>
              )}
            </div>
            <Input
              type="number"
              step="0.5"
              min={0}
              max={100}
              placeholder={t('performance.scorePlaceholder')}
              value={form.score}
              onChange={(e) => setForm({ ...form, score: e.target.value })}
            />
          </div>
          <div className="space-y-1.5">
            <Label>{t('performance.strengths')}</Label>
            <textarea
              className="flex min-h-[60px] w-full rounded-md border border-input bg-transparent px-3 py-2 text-sm shadow-sm"
              value={form.strengths}
              onChange={(e) => setForm({ ...form, strengths: e.target.value })}
            />
          </div>
          <div className="space-y-1.5">
            <Label>{t('performance.improvements')}</Label>
            <textarea
              className="flex min-h-[60px] w-full rounded-md border border-input bg-transparent px-3 py-2 text-sm shadow-sm"
              value={form.improvements}
              onChange={(e) => setForm({ ...form, improvements: e.target.value })}
            />
          </div>
        </div>
        <DialogFooter>
          <Button variant="outline" onClick={() => setOpen(false)}>{t('common.cancel')}</Button>
          <Button onClick={() => create.mutate()} disabled={!hasTarget || !form.reference_month || form.score === '' || create.isPending}>
            {create.isPending && <Loader2 className="mr-2 h-4 w-4 animate-spin" />}
            {t('common.save')}
          </Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>
  )
}

function BulkMonthlyDialog({ defaultMonth, onCreated }: { defaultMonth: string; onCreated: () => void }) {
  const { t } = useTranslation()
  const qc = useQueryClient()
  const [open, setOpen] = useState(false)
  const [targetType, setTargetType] = useState<PerformanceTargetType>('employee')
  const [referenceMonth, setReferenceMonth] = useState(defaultMonth)
  const [status, setStatus] = useState<'submitted' | 'approved'>('approved')
  const [scores, setScores] = useState<Record<number, string>>({})

  const employeesQuery = useQuery({
    queryKey: ['employees-for-bulk-perf'],
    queryFn: () => api.get<Paginated<Employee>>('employees', { status: 'active', per_page: 100 }),
    enabled: open && targetType === 'employee',
  })

  const departmentsQuery = useQuery({
    queryKey: ['departments-for-bulk-perf'],
    queryFn: () => api.get<Paginated<Department>>('departments', { per_page: 100 }),
    enabled: open && targetType === 'department',
  })

  const positionsQuery = useQuery({
    queryKey: ['positions-for-bulk-perf'],
    queryFn: () => api.get<Paginated<Position>>('positions', { per_page: 100 }),
    enabled: open && targetType === 'position',
  })

  const bulkSave = useMutation({
    mutationFn: () => {
      const idKey = targetType === 'department' ? 'department_id' : targetType === 'position' ? 'position_id' : 'employee_id'
      const items = Object.entries(scores)
        .filter(([, val]) => val !== '' && !Number.isNaN(Number(val)))
        .map(([targetId, val]) => ({
          [idKey]: Number(targetId),
          score: Math.min(100, Math.max(0, Number(val))),
        }))

      return api.post('performance/monthly-bulk', {
        target_type: targetType,
        reference_month: referenceMonth,
        status,
        items,
      })
    },
    onSuccess: () => {
      toast.success(t('performance.bulkSuccessToast'))
      setOpen(false)
      setScores({})
      qc.invalidateQueries({ queryKey: ['performance-annual-summary'] })
      onCreated()
    },
    onError: (e) => toast.error(getApiErrorMessage(e, t('performance.bulkErrorToast'))),
  })

  const filledCount = Object.values(scores).filter((v) => v !== '').length

  const targetRows: { id: number; title: string; subtitle?: string }[] =
    targetType === 'department'
      ? (departmentsQuery.data?.data ?? []).map((d) => ({ id: d.id, title: d.name, subtitle: d.code ?? undefined }))
      : targetType === 'position'
        ? (positionsQuery.data?.data ?? []).map((p) => ({ id: p.id, title: p.title, subtitle: p.code ?? undefined }))
        : (employeesQuery.data?.data ?? []).map((e) => ({ id: e.id, title: e.full_name, subtitle: e.employee_code }))

  return (
    <Dialog open={open} onOpenChange={setOpen}>
      <DialogTrigger asChild>
        <Button variant="outline">
          <Users className="mr-2 h-4 w-4" />
          {t('performance.bulkBtn')}
        </Button>
      </DialogTrigger>
      <DialogContent className="max-w-2xl">
        <DialogHeader>
          <DialogTitle>{t('performance.bulkModalTitle')}</DialogTitle>
        </DialogHeader>
        <div className="grid grid-cols-3 gap-3">
          <div className="space-y-1.5">
            <Label>{t('performance.targetTypeLabel', { defaultValue: 'Tipo de Avaliado' })}</Label>
            <Select
              value={targetType}
              onValueChange={(v) => {
                setTargetType(v as PerformanceTargetType)
                setScores({})
              }}
            >
              <SelectTrigger><SelectValue /></SelectTrigger>
              <SelectContent>
                <SelectItem value="employee">{t('performance.targets.employeePlural', { defaultValue: 'Funcionários' })}</SelectItem>
                <SelectItem value="department">{t('performance.targets.departmentPlural', { defaultValue: 'Departamentos' })}</SelectItem>
                <SelectItem value="position">{t('performance.targets.positionPlural', { defaultValue: 'Cargos' })}</SelectItem>
              </SelectContent>
            </Select>
          </div>
          <div className="space-y-1.5">
            <Label>{t('performance.refMonthLabel')}</Label>
            <Input type="month" value={referenceMonth} onChange={(e) => setReferenceMonth(e.target.value)} />
          </div>
          <div className="space-y-1.5">
            <Label>{t('performance.saveStatusLabel')}</Label>
            <Select value={status} onValueChange={(v) => setStatus(v as 'submitted' | 'approved')}>
              <SelectTrigger><SelectValue /></SelectTrigger>
              <SelectContent>
                <SelectItem value="submitted">{t('performance.bulkStatusSubmitted')}</SelectItem>
                <SelectItem value="approved">{t('performance.bulkStatusApproved')}</SelectItem>
              </SelectContent>
            </Select>
          </div>
        </div>
        <div className="max-h-[340px] overflow-y-auto rounded-md border">
          <table className="w-full text-sm">
            <thead>
              <tr className="border-b bg-muted/40 text-left text-xs uppercase text-muted-foreground">
                <th className="px-3 py-2">{t('performance.colTarget', { defaultValue: 'Avaliado' })}</th>
                <th className="px-3 py-2 w-[150px]">{t('performance.colPerformancePct')}</th>
              </tr>
            </thead>
            <tbody>
              {targetRows.map((row) => (
                <tr key={row.id} className="border-b last:border-0">
                  <td className="px-3 py-2">
                    <div className="font-medium">{row.title}</div>
                    {row.subtitle && <div className="text-xs text-muted-foreground">{row.subtitle}</div>}
                  </td>
                  <td className="px-3 py-2">
                    <Input
                      type="number"
                      min={0}
                      max={100}
                      step="0.5"
                      placeholder="0 - 100"
                      value={scores[row.id] ?? ''}
                      onChange={(e) => setScores((prev) => ({ ...prev, [row.id]: e.target.value }))}
                    />
                  </td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
        <DialogFooter>
          <Button variant="outline" onClick={() => setOpen(false)}>{t('common.cancel')}</Button>
          <Button onClick={() => bulkSave.mutate()} disabled={filledCount === 0 || !referenceMonth || bulkSave.isPending}>
            {bulkSave.isPending && <Loader2 className="mr-2 h-4 w-4 animate-spin" />}
            {t('performance.saveCount', { count: filledCount })}
          </Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>
  )
}
