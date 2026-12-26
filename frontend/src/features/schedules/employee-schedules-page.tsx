import { useEffect, useState } from 'react'
import { useSearchParams } from 'react-router-dom'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { useTranslation } from 'react-i18next'
import { CalendarDays, CheckCircle2, Loader2, Plus, Trash2, Users, XCircle } from 'lucide-react'
import { toast } from 'sonner'
import { api, getApiErrorMessage } from '@/lib/api'
import { useAuthStore, hasAnyRole } from '@/stores/auth-store'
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
import type { Paginated } from '@/types'

interface ScheduleSummary {
  total_records: number
  unique_employees: number
  unique_shifts: number
  active_count: number
  inactive_count: number
}

interface ScheduleRow {
  id: number
  employee_id: number
  shift_id: number
  effective_from: string
  effective_to: string | null
  is_active: boolean
  notes?: string | null
  employee?: { id: number; full_name: string; employee_code: string } | null
  shift?: { id: number; name: string; start_time: string; end_time: string; work_hours?: number | null } | null
}

interface ShiftOption {
  id: number
  name: string
  start_time: string
  end_time: string
}

export function EmployeeSchedulesPage({ embeddedEmployee }: { embeddedEmployee?: { id: number; full_name: string } } = {}) {
  const { t } = useTranslation()
  const [searchParams, setSearchParams] = useSearchParams()
  const qc = useQueryClient()
  const user = useAuthStore((s) => s.user)
  const canManage = hasAnyRole(user, ['super-admin', 'admin', 'hr-manager', 'manager'])

  const [search, setSearch] = useState('')
  const [employeeId, setEmployeeId] = useState(() => embeddedEmployee ? String(embeddedEmployee.id) : (searchParams.get('employee_id') ?? ''))
  const [shiftFilter, setShiftFilter] = useState('all')
  const [selectedIds, setSelectedIds] = useState<number[]>([])
  const [dialogOpen, setDialogOpen] = useState(false)
  const [deptDialogOpen, setDeptDialogOpen] = useState(false)
  const [deptForm, setDeptForm] = useState({
    department_id: '',
    shift_id: '',
    effective_from: new Date().toISOString().slice(0, 10),
    effective_to: '',
    replace_previous: true,
    notes: '',
  })

  const departmentsQuery = useQuery({
    queryKey: ['departments-list'],
    queryFn: () => api.get<{ id: number; name: string }[] | Paginated<{ id: number; name: string }>>('departments', { per_page: 100 }),
    enabled: deptDialogOpen,
  })
  const departments = Array.isArray(departmentsQuery.data)
    ? departmentsQuery.data
    : (departmentsQuery.data?.data ?? [])

  const bulkDeptMutation = useMutation({
    mutationFn: () =>
      api.post<{ assigned_count: number }>('employee-schedules/bulk-department', {
        department_id: Number(deptForm.department_id),
        shift_id: Number(deptForm.shift_id),
        effective_from: deptForm.effective_from,
        effective_to: deptForm.effective_to || null,
        replace_previous: deptForm.replace_previous,
        notes: deptForm.notes.trim() || null,
      }),
    onSuccess: (res) => {
      toast.success(`Turno atribuído a ${res?.assigned_count ?? 0} funcionário(s) do departamento.`)
      setDeptDialogOpen(false)
      setDeptForm({
        department_id: '',
        shift_id: '',
        effective_from: new Date().toISOString().slice(0, 10),
        effective_to: '',
        replace_previous: true,
        notes: '',
      })
      qc.invalidateQueries({ queryKey: ['employee-schedules'] })
    },
    onError: (e) => toast.error(getApiErrorMessage(e, 'Erro ao atribuir turno ao departamento.')),
  })

  const [form, setForm] = useState({
    employee_id: embeddedEmployee ? String(embeddedEmployee.id) : '',
    shift_id: '',
    effective_from: new Date().toISOString().slice(0, 10),
    effective_to: '',
    replace_previous: false,
    notes: '',
  })

  useEffect(() => {
    const paramEmp = embeddedEmployee ? String(embeddedEmployee.id) : (searchParams.get('employee_id') ?? '')
    setEmployeeId(paramEmp)
    setForm((p) => ({ ...p, employee_id: paramEmp }))
  }, [embeddedEmployee, searchParams])

  const selectedEmployeeQuery = useQuery({
    queryKey: ['employee-schedule-contract', form.employee_id],
    queryFn: () =>
      api.get<{
        id: number
        active_contract?: { start_date?: string | null; end_date?: string | null } | null
      }>(`employees/${form.employee_id}`),
    enabled: dialogOpen && Boolean(form.employee_id),
  })

  useEffect(() => {
    const emp = selectedEmployeeQuery.data
    if (!emp) return
    setForm((prev) => ({
      ...prev,
      effective_from: emp.active_contract?.start_date
        ? String(emp.active_contract.start_date).slice(0, 10)
        : prev.effective_from,
      effective_to: emp.active_contract?.end_date
        ? String(emp.active_contract.end_date).slice(0, 10)
        : '',
    }))
  }, [selectedEmployeeQuery.data])

  const shiftsQuery = useQuery({
    queryKey: ['shifts-options'],
    queryFn: () => api.get<Paginated<ShiftOption>>('shifts', { per_page: 100 }),
  })

  const [page, setPage] = useState(1)
  const [perPage, setPerPage] = useState(30)

  useEffect(() => {
    setPage(1)
  }, [search, employeeId, shiftFilter])

  const query = useQuery({
    queryKey: ['employee-schedules-global', search, employeeId, shiftFilter, page, perPage],
    queryFn: () =>
      api.get<Paginated<ScheduleRow> & { summary?: ScheduleSummary }>('employee-schedules', {
        search: search || undefined,
        employee_id: employeeId ? Number(employeeId) : undefined,
        shift_id: shiftFilter !== 'all' ? Number(shiftFilter) : undefined,
        page,
        per_page: perPage,
      }),
  })

  const bulkDeleteMutation = useMutation({
    mutationFn: (ids: number[]) => api.post<{ deleted_count: number }>('employee-schedules/bulk-delete', { ids }),
    onSuccess: (res) => {
      toast.success(`${res.deleted_count} escala(s) eliminada(s) com sucesso.`)
      setSelectedIds([])
      qc.invalidateQueries({ queryKey: ['employee-schedules-global'] })
    },
    onError: (e) => toast.error(getApiErrorMessage(e, t('employeeSchedulesPage.deleteError'))),
  })

  const createMutation = useMutation({
    mutationFn: () =>
      api.post('employee-schedules', {
        employee_id: Number(form.employee_id),
        shift_id: Number(form.shift_id),
        effective_from: form.effective_from,
        effective_to: form.effective_to || null,
        replace_previous: form.replace_previous,
        notes: form.notes || null,
      }),
    onSuccess: () => {
      toast.success(t('employeeSchedulesPage.createdToast'))
      setDialogOpen(false)
      qc.invalidateQueries({ queryKey: ['employee-schedules-global'] })
    },
    onError: (e) => toast.error(getApiErrorMessage(e, t('employeeSchedulesPage.createError'))),
  })

  const deleteMutation = useMutation({
    mutationFn: (id: number) => api.delete(`employee-schedules/${id}`),
    onSuccess: () => {
      toast.success(t('employeeSchedulesPage.deletedToast'))
      qc.invalidateQueries({ queryKey: ['employee-schedules-global'] })
    },
    onError: (e) => toast.error(getApiErrorMessage(e, t('employeeSchedulesPage.deleteError'))),
  })

  const toggleActiveMutation = useMutation({
    mutationFn: ({ id, isActive }: { id: number; isActive: boolean }) =>
      api.put(`employee-schedules/${id}`, { is_active: isActive }),
    onSuccess: (_res, vars) => {
      toast.success(vars.isActive ? t('employeeSchedulesPage.activatedToast') : t('employeeSchedulesPage.deactivatedToast'))
      qc.invalidateQueries({ queryKey: ['employee-schedules-global'] })
    },
    onError: (e) => toast.error(getApiErrorMessage(e, t('employeeSchedulesPage.toggleError'))),
  })

  const rows = query.data?.data ?? []
  const allIds = rows.map((r) => r.id)
  const allSelected = allIds.length > 0 && allIds.every((id) => selectedIds.includes(id))
  const toggleAll = () => {
    setSelectedIds((prev) => (allSelected ? prev.filter((id) => !allIds.includes(id)) : [...new Set([...prev, ...allIds])]))
  }
  const toggleOne = (id: number) => {
    setSelectedIds((prev) => (prev.includes(id) ? prev.filter((x) => x !== id) : [...prev, id]))
  }

  return (
    <div className="space-y-6">
      {!embeddedEmployee ? (
        <PageHeader
          eyebrow={t('employeeSchedulesPage.eyebrow')}
          title={t('employeeSchedulesPage.title')}
          description={t('employeeSchedulesPage.description')}
          actions={
            <div className="flex flex-wrap items-center gap-2">
              <ReportExportBar
                endpoint="employee-schedules/report.pdf"
                filenamePrefix="relatorio-escalas"
                selectedIds={selectedIds}
                onClearSelection={() => setSelectedIds([])}
                filters={{
                  search: search || undefined,
                  employee_id: employeeId ? Number(employeeId) : undefined,
                  shift_id: shiftFilter !== 'all' ? Number(shiftFilter) : undefined,
                }}
              />
              {canManage && selectedIds.length > 0 && (
                <Button
                  variant="destructive"
                  disabled={bulkDeleteMutation.isPending}
                  onClick={() => {
                    if (window.confirm(`Tem a certeza que deseja eliminar as ${selectedIds.length} escala(s) selecionada(s)?`)) {
                      bulkDeleteMutation.mutate(selectedIds)
                    }
                  }}
                >
                  {bulkDeleteMutation.isPending ? (
                    <Loader2 className="mr-2 h-4 w-4 animate-spin" />
                  ) : (
                    <Trash2 className="mr-2 h-4 w-4" />
                  )}
                  Eliminar ({selectedIds.length})
                </Button>
              )}
              {canManage && (
                <>
                  <Button variant="outline" onClick={() => setDeptDialogOpen(true)}>
                    <Plus className="mr-2 h-4 w-4" />
                    Turno por Departamento
                  </Button>
                  <Button onClick={() => setDialogOpen(true)}>
                    <Plus className="mr-2 h-4 w-4" />
                    {t('employeeSchedulesPage.assignSchedule')}
                  </Button>
                </>
              )}
            </div>
          }
        />
      ) : (
        <div className="flex flex-wrap items-center justify-end gap-2">
          <ReportExportBar
            endpoint="employee-schedules/report.pdf"
            filenamePrefix="relatorio-escalas"
            selectedIds={selectedIds}
            onClearSelection={() => setSelectedIds([])}
            filters={{
              search: search || undefined,
              employee_id: embeddedEmployee.id,
              shift_id: shiftFilter !== 'all' ? Number(shiftFilter) : undefined,
            }}
          />
          {canManage && (
            <Button size="sm" onClick={() => setDialogOpen(true)}>
              <Plus className="mr-1.5 h-4 w-4" />
              {t('employeeSchedulesPage.assignSchedule')}
            </Button>
          )}
        </div>
      )}

      <Card>
        <CardContent className="flex flex-wrap items-end gap-3 pt-6">
          <div className="flex-1 min-w-[200px] space-y-1.5">
            <Label className="text-xs">{t('employeeSchedulesPage.searchLabel')}</Label>
            <Input
              value={search}
              onChange={(e) => setSearch(e.target.value)}
              placeholder={t('employeeSchedulesPage.searchPlaceholder')}
            />
          </div>
          {!embeddedEmployee && (
            <div className="w-[240px] space-y-1.5">
              <Label className="text-xs">{t('employeeSchedulesPage.employee')}</Label>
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
            <Label className="text-xs">{t('employeeSchedulesPage.shift')}</Label>
            <Select value={shiftFilter} onValueChange={setShiftFilter}>
              <SelectTrigger className="w-[190px]"><SelectValue /></SelectTrigger>
              <SelectContent>
                <SelectItem value="all">{t('employeeSchedulesPage.allShifts')}</SelectItem>
                {(shiftsQuery.data?.data ?? []).map((s) => (
                  <SelectItem key={s.id} value={String(s.id)}>{s.name}</SelectItem>
                ))}
              </SelectContent>
            </Select>
          </div>
        </CardContent>
      </Card>

      {query.data?.summary && (
        <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
          <KpiCard
            label={t('employeeSchedulesPage.kpi.totalSchedules')}
            value={query.data.summary.total_records}
            subtitle={t('employeeSchedulesPage.kpi.shiftsCount', { count: query.data.summary.unique_shifts })}
            icon={CalendarDays}
            accent="primary"
          />
          <KpiCard
            label={t('employeeSchedulesPage.kpi.employees')}
            value={query.data.summary.unique_employees}
            subtitle={t('employeeSchedulesPage.kpi.withSchedule')}
            icon={Users}
            accent="info"
          />
          <KpiCard
            label={t('employeeSchedulesPage.kpi.active')}
            value={query.data.summary.active_count}
            subtitle={t('employeeSchedulesPage.kpi.inEffect')}
            icon={CheckCircle2}
            accent="success"
          />
          <KpiCard
            label={t('employeeSchedulesPage.kpi.inactive')}
            value={query.data.summary.inactive_count}
            subtitle={t('employeeSchedulesPage.kpi.historyDisabled')}
            icon={XCircle}
            accent="warning"
          />
        </div>
      )}

      {query.isLoading && <LoadingState />}
      {query.isError && <ErrorState message={t('employeeSchedulesPage.loadError')} onRetry={query.refetch} />}
      {!query.isLoading && rows.length === 0 && (
        <EmptyState title={t('employeeSchedulesPage.emptyTitle')} description={t('employeeSchedulesPage.emptyDescription')} />
      )}

      {rows.length > 0 && (
        <Card>
          <CardContent className="p-0">
            <div className="overflow-x-auto">
              <table className="w-full min-w-[820px]">
                <thead className="border-b border-border bg-muted/30 text-left text-xs uppercase text-muted-foreground">
                  <tr>
                    <th className="w-10 px-4 py-3">
                      <Checkbox checked={allSelected} onCheckedChange={toggleAll} aria-label={t('employeeSchedulesPage.selectAll')} />
                    </th>
                    <th className="px-4 py-3 font-medium">{t('employeeSchedulesPage.colEmployee')}</th>
                    <th className="px-4 py-3 font-medium">{t('employeeSchedulesPage.colShift')}</th>
                    <th className="px-4 py-3 font-medium">{t('employeeSchedulesPage.colSchedule')}</th>
                    <th className="px-4 py-3 font-medium">{t('employeeSchedulesPage.colValidity')}</th>
                    <th className="px-4 py-3 font-medium">{t('employeeSchedulesPage.colStatus')}</th>
                    {canManage && <th className="px-4 py-3 font-medium text-right">{t('employeeSchedulesPage.colActions')}</th>}
                  </tr>
                </thead>
                <tbody className="divide-y divide-border text-sm">
                  {rows.map((r) => (
                    <tr key={r.id} className="hover:bg-muted/30">
                      <td className="px-4 py-3">
                        <Checkbox
                          checked={selectedIds.includes(r.id)}
                          onCheckedChange={() => toggleOne(r.id)}
                          aria-label={t('employeeSchedulesPage.selectOne', { id: r.id })}
                        />
                      </td>
                      <td className="px-4 py-3">
                        <p className="font-medium">{r.employee?.full_name ?? `#${r.employee_id}`}</p>
                        <p className="text-xs text-muted-foreground">{r.employee?.employee_code}</p>
                      </td>
                      <td className="px-4 py-3 font-medium">{r.shift?.name ?? '—'}</td>
                      <td className="px-4 py-3 text-muted-foreground">
                        {r.shift ? `${r.shift.start_time} – ${r.shift.end_time}` : '—'}
                      </td>
                      <td className="px-4 py-3 text-muted-foreground">
                        {r.effective_from} – {r.effective_to ?? t('employeeSchedulesPage.noEndDate')}
                      </td>
                      <td className="px-4 py-3">
                        <Badge className={r.is_active ? 'bg-success/10 text-success' : 'bg-muted text-muted-foreground'}>
                          {r.is_active ? t('employeeSchedulesPage.active') : t('employeeSchedulesPage.inactive')}
                        </Badge>
                      </td>
                      {canManage && (
                        <td className="px-4 py-3 text-right">
                          <div className="flex items-center justify-end gap-1">
                            <Button
                              variant="ghost"
                              size="sm"
                              disabled={toggleActiveMutation.isPending}
                              onClick={() => toggleActiveMutation.mutate({ id: r.id, isActive: !r.is_active })}
                            >
                              {r.is_active ? t('employeeSchedulesPage.deactivate') : t('employeeSchedulesPage.activate')}
                            </Button>
                            <Button
                              variant="ghost"
                              size="icon-sm"
                              className="text-destructive"
                              onClick={() => {
                                if (window.confirm(`Eliminar esta escala de ${r.employee?.full_name ?? `#${r.employee_id}`}?`)) {
                                  deleteMutation.mutate(r.id)
                                }
                              }}
                            >
                              <Trash2 className="h-3.5 w-3.5" />
                            </Button>
                          </div>
                        </td>
                      )}
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
            <PaginationBar
              meta={query.data?.meta}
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
            <DialogTitle>{t('employeeSchedulesPage.modalTitle')}</DialogTitle>
            <DialogDescription>{t('employeeSchedulesPage.modalDesc')}</DialogDescription>
          </DialogHeader>
          <div className="grid gap-4 py-2 min-w-0 [&>*]:min-w-0">
            <div className="space-y-1.5">
              <Label>{t('employeeSchedulesPage.employeeRequired')}</Label>
              <EmployeeCombobox
                value={form.employee_id}
                onChange={(v) => setForm((p) => ({ ...p, employee_id: v }))}
              />
            </div>
            <div className="space-y-1.5">
              <Label>{t('employeeSchedulesPage.shiftRequired')}</Label>
              <Select value={form.shift_id} onValueChange={(v) => setForm((p) => ({ ...p, shift_id: v }))}>
                <SelectTrigger><SelectValue placeholder={t('employeeSchedulesPage.selectShiftPlaceholder')} /></SelectTrigger>
                <SelectContent>
                  {(shiftsQuery.data?.data ?? []).map((s) => (
                    <SelectItem key={s.id} value={String(s.id)}>
                      {s.name} ({s.start_time} – {s.end_time})
                    </SelectItem>
                  ))}
                </SelectContent>
              </Select>
            </div>
            <div className="grid grid-cols-2 gap-3">
              <div className="space-y-1.5">
                <Label>{t('employeeSchedulesPage.startDateRequired')}</Label>
                <Input
                  type="date"
                  value={form.effective_from}
                  onChange={(e) => setForm((p) => ({ ...p, effective_from: e.target.value }))}
                />
              </div>
              <div className="space-y-1.5">
                <Label>{t('employeeSchedulesPage.endDateOptional')}</Label>
                <Input
                  type="date"
                  min={form.effective_from}
                  value={form.effective_to}
                  onChange={(e) => setForm((p) => ({ ...p, effective_to: e.target.value }))}
                />
              </div>
            </div>
            <div className="space-y-1.5">
              <Label>{t('employeeSchedulesPage.notesLabel')}</Label>
              <Textarea rows={2} value={form.notes} onChange={(e) => setForm((p) => ({ ...p, notes: e.target.value }))} />
            </div>
          </div>
          <DialogFooter>
            <Button variant="outline" onClick={() => setDialogOpen(false)}>{t('employeeSchedulesPage.cancel')}</Button>
            <Button
              disabled={!form.employee_id || !form.shift_id || !form.effective_from || createMutation.isPending}
              onClick={() => createMutation.mutate()}
            >
              {createMutation.isPending && <Loader2 className="mr-2 h-4 w-4 animate-spin" />}
              {t('employeeSchedulesPage.save')}
            </Button>
          </DialogFooter>
        </DialogContent>
      </Dialog>

      <Dialog open={deptDialogOpen} onOpenChange={setDeptDialogOpen}>
        <DialogContent className="sm:max-w-md">
          <DialogHeader>
            <DialogTitle>Definir Turno por Departamento</DialogTitle>
            <DialogDescription>
              Atribui o turno selecionado a todos os funcionários ativos do departamento.
            </DialogDescription>
          </DialogHeader>
          <div className="space-y-4">
            <div className="space-y-1.5">
              <Label>Departamento *</Label>
              <Select value={deptForm.department_id} onValueChange={(v) => setDeptForm((p) => ({ ...p, department_id: v }))}>
                <SelectTrigger><SelectValue placeholder="Selecionar departamento" /></SelectTrigger>
                <SelectContent>
                  {departments.map((d) => (
                    <SelectItem key={d.id} value={String(d.id)}>{d.name}</SelectItem>
                  ))}
                </SelectContent>
              </Select>
            </div>
            <div className="space-y-1.5">
              <Label>Turno *</Label>
              <Select value={deptForm.shift_id} onValueChange={(v) => setDeptForm((p) => ({ ...p, shift_id: v }))}>
                <SelectTrigger><SelectValue placeholder="Selecionar turno" /></SelectTrigger>
                <SelectContent>
                  {(shiftsQuery.data?.data ?? []).map((s) => (
                    <SelectItem key={s.id} value={String(s.id)}>
                      {s.name} ({s.start_time}–{s.end_time})
                    </SelectItem>
                  ))}
                </SelectContent>
              </Select>
            </div>
            <div className="grid grid-cols-2 gap-3">
              <div className="space-y-1.5">
                <Label>Vigência Início *</Label>
                <Input
                  type="date"
                  value={deptForm.effective_from}
                  onChange={(e) => setDeptForm((p) => ({ ...p, effective_from: e.target.value }))}
                />
              </div>
              <div className="space-y-1.5">
                <Label>Vigência Fim (opcional)</Label>
                <Input
                  type="date"
                  min={deptForm.effective_from}
                  value={deptForm.effective_to}
                  onChange={(e) => setDeptForm((p) => ({ ...p, effective_to: e.target.value }))}
                />
              </div>
            </div>
            <label className="flex items-center gap-2 text-xs text-muted-foreground cursor-pointer">
              <Checkbox
                checked={deptForm.replace_previous}
                onCheckedChange={(v) => setDeptForm((p) => ({ ...p, replace_previous: Boolean(v) }))}
              />
              Substituir turnos ativos anteriores dos funcionários
            </label>
            <div className="space-y-1.5">
              <Label>Observações</Label>
              <Textarea
                rows={2}
                value={deptForm.notes}
                onChange={(e) => setDeptForm((p) => ({ ...p, notes: e.target.value }))}
              />
            </div>
          </div>
          <DialogFooter>
            <Button variant="outline" onClick={() => setDeptDialogOpen(false)}>Cancelar</Button>
            <Button
              disabled={!deptForm.department_id || !deptForm.shift_id || !deptForm.effective_from || bulkDeptMutation.isPending}
              onClick={() => bulkDeptMutation.mutate()}
            >
              {bulkDeptMutation.isPending && <Loader2 className="mr-2 h-4 w-4 animate-spin" />}
              Aplicar ao Departamento
            </Button>
          </DialogFooter>
        </DialogContent>
      </Dialog>
    </div>
  )
}
