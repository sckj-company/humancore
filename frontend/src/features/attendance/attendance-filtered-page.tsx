import { useEffect, useState } from 'react'
import { useSearchParams } from 'react-router-dom'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { useTranslation } from 'react-i18next'
import { AlertCircle, CheckCircle2, Clock, FileDown, Loader2, Plus, Receipt, Trash2, Users } from 'lucide-react'
import { toast } from 'sonner'
import { api, getApiErrorMessage } from '@/lib/api'
import { useAuthStore, hasAnyRole } from '@/stores/auth-store'
import { Card, CardContent } from '@/components/ui/card'
import { Button } from '@/components/ui/button'
import { Badge } from '@/components/ui/badge'
import { Checkbox } from '@/components/ui/checkbox'
import { Input } from '@/components/ui/input'
import { Label } from '@/components/ui/label'
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select'
import { Textarea } from '@/components/ui/textarea'
import { Switch } from '@/components/ui/switch'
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
import { DocumentSignaturesButton } from '@/features/signatures/mobile-signature-dialog'
import type { Paginated } from '@/types'

interface AttendanceRow {
  id: number
  employee_id: number
  date: string
  clock_in: string | null
  clock_out: string | null
  total_worked: number | null
  status: string
  late_minutes: number
  deduct_from_salary?: boolean
  notes: string | null
  late_document_path?: string | null
  shift?: { id: number; name: string; start_time: string; end_time: string } | null
  employee?: { id: number; full_name: string; employee_code: string }
}

interface AttendanceSummary {
  total_records: number
  unique_employees: number
  present_count: number
  late_count: number
  absent_count: number
  deduct_count: number
  no_deduct_count: number
  total_late_minutes: number
  total_overtime_minutes: number
}

interface AttendanceFilteredPageProps {
  statusFilter: 'late' | 'absent'
  embeddedEmployee?: { id: number; full_name: string }
}

export function AttendanceFilteredPage({ statusFilter, embeddedEmployee }: AttendanceFilteredPageProps) {
  const { t } = useTranslation()
  const [searchParams, setSearchParams] = useSearchParams()
  const qc = useQueryClient()
  const user = useAuthStore((s) => s.user)
  const canManage = hasAnyRole(user, ['super-admin', 'admin', 'hr-manager', 'manager'])

  const [search, setSearch] = useState('')
  const [employeeId, setEmployeeId] = useState(() => embeddedEmployee ? String(embeddedEmployee.id) : (searchParams.get('employee_id') ?? ''))
  const [dateFrom, setDateFrom] = useState('')
  const [dateTo, setDateTo] = useState('')
  const [deductFilter, setDeductFilter] = useState<'all' | '1' | '0'>('all')
  const [page, setPage] = useState(1)
  const [perPage, setPerPage] = useState(30)
  const [selectedIds, setSelectedIds] = useState<number[]>([])
  const [dialogOpen, setDialogOpen] = useState(false)
  const [manualForm, setManualForm] = useState({
    employee_id: embeddedEmployee ? String(embeddedEmployee.id) : '',
    shift_id: '',
    date: new Date().toISOString().slice(0, 10),
    clock_in: statusFilter === 'late' ? '08:30' : '',
    clock_out: statusFilter === 'late' ? '17:00' : '',
    deduct_from_salary: statusFilter === 'absent',
    notes: '',
  })

  useEffect(() => {
    const paramEmp = embeddedEmployee ? String(embeddedEmployee.id) : (searchParams.get('employee_id') ?? '')
    setEmployeeId(paramEmp)
    setPage(1)
    setSelectedIds([])
    setManualForm((prev) => ({ ...prev, employee_id: paramEmp, shift_id: '' }))
  }, [statusFilter, embeddedEmployee, searchParams])

  useEffect(() => {
    setPage(1)
  }, [search, employeeId, dateFrom, dateTo, deductFilter])

  const { data: scheduleData } = useQuery({
    queryKey: ['attendance-filtered-schedules', manualForm.employee_id],
    queryFn: () =>
      api.get<Paginated<{ id: number; shift_id: number; effective_from: string; effective_to: string | null; is_active: boolean; shift?: { id: number; name: string; start_time: string; end_time: string } | null }>>(
        'employee-schedules',
        { employee_id: manualForm.employee_id, per_page: 100 },
      ),
    enabled: dialogOpen && Boolean(manualForm.employee_id),
  })
  const manualShifts = (scheduleData?.data ?? []).filter(
    (s) => s.is_active && s.effective_from <= manualForm.date && (!s.effective_to || s.effective_to >= manualForm.date) && s.shift,
  )

  useEffect(() => {
    if (manualShifts.length === 1 && !manualForm.shift_id) {
      setManualForm((p) => ({ ...p, shift_id: String(manualShifts[0].shift_id) }))
    }
  }, [manualShifts.length, manualForm.employee_id, manualForm.date])

  const query = useQuery({
    queryKey: ['attendance-filtered', statusFilter, search, employeeId, dateFrom, dateTo, deductFilter, page, perPage],
    queryFn: () =>
      api.get<Paginated<AttendanceRow> & { summary?: AttendanceSummary }>('attendance', {
        status: statusFilter,
        search: search || undefined,
        employee_id: employeeId ? Number(employeeId) : undefined,
        date_from: dateFrom || undefined,
        date_to: dateTo || undefined,
        deduct_from_salary: deductFilter !== 'all' ? deductFilter : undefined,
        page,
        per_page: perPage,
      }),
  })

  const deleteOneMutation = useMutation({
    mutationFn: (id: number) => api.delete(`attendance/${id}`),
    onSuccess: (_res, id) => {
      toast.success('Registo eliminado com sucesso.')
      setSelectedIds((prev) => prev.filter((x) => x !== id))
      qc.invalidateQueries({ queryKey: ['attendance-filtered'] })
      qc.invalidateQueries({ queryKey: ['attendance'] })
    },
    onError: (e) => toast.error(getApiErrorMessage(e, 'Erro ao eliminar registo.')),
  })

  const bulkDeleteMutation = useMutation({
    mutationFn: (ids: number[]) => api.post<{ deleted_count: number }>('attendance/bulk-delete', { ids }),
    onSuccess: (res) => {
      toast.success(`${res.deleted_count} registo(s) eliminado(s) com sucesso.`)
      setSelectedIds([])
      qc.invalidateQueries({ queryKey: ['attendance-filtered'] })
      qc.invalidateQueries({ queryKey: ['attendance'] })
    },
    onError: (e) => toast.error(getApiErrorMessage(e, 'Erro ao eliminar registos selecionados.')),
  })

  const handleBulkDelete = () => {
    if (selectedIds.length === 0) return
    if (window.confirm(`Tem a certeza que deseja eliminar os ${selectedIds.length} registo(s) selecionado(s)? Esta ação não pode ser desfeita.`)) {
      bulkDeleteMutation.mutate(selectedIds)
    }
  }

  const createManual = useMutation({
    mutationFn: () =>
      api.post('attendance/manual', {
        employee_id: Number(manualForm.employee_id),
        shift_id: manualForm.shift_id ? Number(manualForm.shift_id) : undefined,
        date: manualForm.date,
        status: statusFilter,
        clock_in: manualForm.clock_in || null,
        clock_out: manualForm.clock_out || null,
        deduct_from_salary: manualForm.deduct_from_salary,
        notes: manualForm.notes || null,
      }),
    onSuccess: () => {
      toast.success(statusFilter === 'late' ? t('attendanceFilteredPage.lateCreatedToast') : t('attendanceFilteredPage.absentCreatedToast'))
      setDialogOpen(false)
      qc.invalidateQueries({ queryKey: ['attendance-filtered'] })
      qc.invalidateQueries({ queryKey: ['attendance'] })
    },
    onError: (e) => toast.error(getApiErrorMessage(e, t('attendanceFilteredPage.createError'))),
  })

  const isLate = statusFilter === 'late'
  const title = isLate ? t('attendanceFilteredPage.lateTitle') : t('attendanceFilteredPage.absentTitle')
  const description = isLate
    ? t('attendanceFilteredPage.lateDescription')
    : t('attendanceFilteredPage.absentDescription')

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
          eyebrow={t('attendanceFilteredPage.eyebrow')}
          title={title}
          description={description}
          actions={
            <div className="flex flex-wrap items-center gap-2">
              <ReportExportBar
                endpoint="attendance/list-report.pdf"
                filenamePrefix={isLate ? 'relatorio-atrasos' : 'relatorio-faltas-injustificadas'}
                selectedIds={selectedIds}
                onClearSelection={() => setSelectedIds([])}
                filters={{
                  status: statusFilter,
                  employee_id: employeeId ? Number(employeeId) : undefined,
                  date_from: dateFrom || undefined,
                  date_to: dateTo || undefined,
                  search: search || undefined,
                }}
              />
              {canManage && selectedIds.length > 0 && (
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
                  Eliminar ({selectedIds.length})
                </Button>
              )}
              {canManage && (
                <>
                  <ContextualImportModal
                    context={isLate ? 'lates' : 'unjustified_absences'}
                    onSuccess={() => {
                      qc.invalidateQueries({ queryKey: ['attendance-filtered'] })
                      qc.invalidateQueries({ queryKey: ['attendance'] })
                    }}
                  />
                  <Button onClick={() => setDialogOpen(true)}>
                    <Plus className="mr-2 h-4 w-4" />
                    {isLate ? t('attendanceFilteredPage.registerLate') : t('attendanceFilteredPage.registerAbsent')}
                  </Button>
                </>
              )}
            </div>
          }
        />
      ) : (
        <div className="flex flex-wrap items-center justify-end gap-2">
          <ReportExportBar
            endpoint="attendance/list-report.pdf"
            filenamePrefix={isLate ? 'relatorio-atrasos' : 'relatorio-faltas-injustificadas'}
            selectedIds={selectedIds}
            onClearSelection={() => setSelectedIds([])}
            filters={{
              status: statusFilter,
              employee_id: embeddedEmployee.id,
              date_from: dateFrom || undefined,
              date_to: dateTo || undefined,
              search: search || undefined,
            }}
          />
          {canManage && (
            <Button size="sm" onClick={() => setDialogOpen(true)}>
              <Plus className="mr-1.5 h-4 w-4" />
              {isLate ? t('attendanceFilteredPage.registerLate') : t('attendanceFilteredPage.registerAbsent')}
            </Button>
          )}
        </div>
      )}

      <Card>
        <CardContent className="flex flex-wrap items-end gap-3 pt-6">
          <div className="flex-1 min-w-[200px] space-y-1.5">
            <Label className="text-xs">{t('attendanceFilteredPage.searchLabel')}</Label>
            <Input
              value={search}
              onChange={(e) => setSearch(e.target.value)}
              placeholder={t('attendanceFilteredPage.searchPlaceholder')}
            />
          </div>
          {!embeddedEmployee && (
            <div className="w-[240px] space-y-1.5">
              <Label className="text-xs">{t('attendanceFilteredPage.employee')}</Label>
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
            <Label className="text-xs">{t('attendanceFilteredPage.from')}</Label>
            <Input type="date" value={dateFrom} onChange={(e) => setDateFrom(e.target.value)} className="w-[150px]" />
          </div>
          <div className="space-y-1.5">
            <Label className="text-xs">{t('attendanceFilteredPage.to')}</Label>
            <Input type="date" value={dateTo} onChange={(e) => setDateTo(e.target.value)} className="w-[150px]" />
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

      {query.data?.summary && (
        <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
          <KpiCard
            label={isLate ? t('attendanceFilteredPage.kpi.totalLates') : t('attendanceFilteredPage.kpi.totalAbsences')}
            value={query.data.summary.total_records}
            subtitle={t('attendance.kpi.employeesCount', { count: query.data.summary.unique_employees })}
            icon={Users}
            accent="primary"
          />
          {isLate ? (
            <KpiCard
              label={t('attendanceFilteredPage.kpi.lateMinutes')}
              value={`${query.data.summary.total_late_minutes} min`}
              subtitle={t('attendanceFilteredPage.kpi.accumulatedHours', { hours: (query.data.summary.total_late_minutes / 60).toFixed(1) })}
              icon={Clock}
              accent="warning"
            />
          ) : (
            <KpiCard
              label={t('attendanceFilteredPage.kpi.affectedEmployees')}
              value={query.data.summary.unique_employees}
              subtitle={t('attendanceFilteredPage.kpi.absentInFilter')}
              icon={AlertCircle}
              accent="warning"
            />
          )}
          <KpiCard
            label={t('attendance.kpi.withDeduction')}
            value={query.data.summary.deduct_count}
            subtitle={t('attendance.kpi.deductSubtitle')}
            icon={Receipt}
            accent="destructive"
          />
          <KpiCard
            label={t('attendance.kpi.withoutDeduction')}
            value={query.data.summary.no_deduct_count}
            subtitle={t('attendance.kpi.noDeductSubtitle')}
            icon={CheckCircle2}
            accent="success"
          />
        </div>
      )}

      {query.isLoading && <LoadingState />}
      {query.isError && <ErrorState message={t('attendanceFilteredPage.loadError')} onRetry={query.refetch} />}
      {!query.isLoading && rows.length === 0 && (
        <EmptyState
          title={isLate ? t('attendanceFilteredPage.emptyLateTitle') : t('attendanceFilteredPage.emptyAbsentTitle')}
          description={t('attendanceFilteredPage.emptyDescription')}
        />
      )}

      {rows.length > 0 && (
        <Card>
          <CardContent className="p-0">
            <div className="overflow-x-auto">
              <table className="w-full min-w-[820px]">
                <thead className="border-b border-border bg-muted/30 text-left text-xs uppercase text-muted-foreground">
                  <tr>
                    <th className="w-10 px-4 py-3">
                      <Checkbox checked={allSelected} onCheckedChange={toggleAll} aria-label={t('attendanceFilteredPage.selectAll')} />
                    </th>
                    <th className="px-4 py-3 font-medium">{t('attendanceFilteredPage.colEmployee')}</th>
                    <th className="px-4 py-3 font-medium">{t('attendanceFilteredPage.colDate')}</th>
                    <th className="px-4 py-3 font-medium">{t('attendanceFilteredPage.colShift')}</th>
                    <th className="px-4 py-3 font-medium">{t('attendanceFilteredPage.colClockInOut')}</th>
                    {isLate && <th className="px-4 py-3 font-medium text-right">{t('attendanceFilteredPage.colLate')}</th>}
                    <th className="px-4 py-3 font-medium text-center">{t('attendanceFilteredPage.colSalaryDeduction')}</th>
                    <th className="px-4 py-3 font-medium">{t('attendanceFilteredPage.colNotes')}</th>
                    <th className="px-4 py-3 font-medium text-right">{t('attendanceFilteredPage.colReceipt')}</th>
                  </tr>
                </thead>
                <tbody className="divide-y divide-border text-sm">
                  {rows.map((r) => (
                    <tr key={r.id} className="hover:bg-muted/30">
                      <td className="px-4 py-3">
                        <Checkbox
                          checked={selectedIds.includes(r.id)}
                          onCheckedChange={() => toggleOne(r.id)}
                          aria-label={t('attendanceFilteredPage.selectOne', { id: r.id })}
                        />
                      </td>
                      <td className="px-4 py-3">
                        <p className="font-medium">{r.employee?.full_name ?? `#${r.employee_id}`}</p>
                        <p className="text-xs text-muted-foreground">{r.employee?.employee_code}</p>
                      </td>
                      <td className="px-4 py-3 font-medium">{r.date}</td>
                      <td className="px-4 py-3 text-muted-foreground">{r.shift?.name ?? '—'}</td>
                      <td className="px-4 py-3 text-muted-foreground">
                        {r.clock_in ? r.clock_in.slice(0, 5) : '—'} – {r.clock_out ? r.clock_out.slice(0, 5) : '—'}
                      </td>
                      {isLate && (
                        <td className="px-4 py-3 text-right">
                          <Badge variant="outline" className="bg-warning/10 text-warning border-warning/30">
                            {t('attendanceFilteredPage.minutesShort', { min: r.late_minutes })}
                          </Badge>
                        </td>
                      )}
                      <td className="px-4 py-3 text-center">
                        <Badge variant={r.deduct_from_salary ? 'destructive' : 'secondary'}>
                          {r.deduct_from_salary ? t('attendanceFilteredPage.withDeduction') : t('attendanceFilteredPage.withoutDeduction')}
                        </Badge>
                      </td>
                      <td className="px-4 py-3 max-w-[220px] truncate text-xs text-muted-foreground">
                        {r.notes || '—'}
                      </td>
                      <td className="px-4 py-3 text-right">
                        <div className="flex items-center justify-end gap-1">
                          <DocumentSignaturesButton
                            signableType="attendance_record"
                            signableId={r.id}
                            documentTitle={t(
                              r.status === 'absent' ? 'attendanceFilteredPage.docTitleAbsent' : 'attendanceFilteredPage.docTitleLate',
                              { name: r.employee?.full_name ?? '', date: r.date },
                            )}
                            compact
                          />
                          <Button
                            type="button"
                            variant="ghost"
                            size="sm"
                            onClick={() =>
                              api.downloadFile(`attendance/${r.id}/late-declaration.pdf`, `comprovativo-${r.date}.pdf`)
                            }
                          >
                            <FileDown className="h-3.5 w-3.5 mr-1" />
                            {t('attendanceFilteredPage.pdfBtn')}
                          </Button>
                          {r.late_document_path ? (
                            <CheckCircle2 className="h-4 w-4 text-success" />
                          ) : (
                            <AlertCircle className="h-4 w-4 text-muted-foreground/40" />
                          )}
                          {canManage && (
                            <Button
                              type="button"
                              variant="ghost"
                              size="icon-sm"
                              className="text-destructive"
                              title="Eliminar registo"
                              disabled={deleteOneMutation.isPending}
                              onClick={() => {
                                if (window.confirm(`Eliminar este registo de ${r.employee?.full_name ?? `#${r.employee_id}`} (${r.date})?`)) {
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
            <DialogTitle>{isLate ? t('attendanceFilteredPage.modalLateTitle') : t('attendanceFilteredPage.modalAbsentTitle')}</DialogTitle>
            <DialogDescription>{t('attendanceFilteredPage.modalDesc')}</DialogDescription>
          </DialogHeader>
          <div className="grid gap-4 py-2 min-w-0 [&>*]:min-w-0">
            <div className="space-y-1.5">
              <Label>{t('attendanceFilteredPage.employeeRequired')}</Label>
              <EmployeeCombobox
                value={manualForm.employee_id}
                onChange={(v) => setManualForm((p) => ({ ...p, employee_id: v, shift_id: '' }))}
              />
            </div>
            {manualShifts.length > 0 && (
              <div className="space-y-1.5">
                <Label>{t('attendanceFilteredPage.shiftLabel')}</Label>
                <Select value={manualForm.shift_id} onValueChange={(v) => setManualForm((p) => ({ ...p, shift_id: v }))}>
                  <SelectTrigger><SelectValue placeholder={t('attendanceFilteredPage.selectShiftPlaceholder')} /></SelectTrigger>
                  <SelectContent>
                    {manualShifts.map((s) => (
                      <SelectItem key={s.id} value={String(s.shift_id)}>
                        {s.shift?.name} ({s.shift?.start_time}–{s.shift?.end_time})
                      </SelectItem>
                    ))}
                  </SelectContent>
                </Select>
              </div>
            )}
            <div className="space-y-1.5">
              <Label>{t('attendanceFilteredPage.dateRequired')}</Label>
              <Input
                type="date"
                value={manualForm.date}
                onChange={(e) => setManualForm((p) => ({ ...p, date: e.target.value }))}
              />
            </div>
            {isLate && (
              <div className="grid grid-cols-2 gap-3">
                <div className="space-y-1.5">
                  <Label>{t('attendanceFilteredPage.clockInLabel')}</Label>
                  <Input
                    type="time"
                    value={manualForm.clock_in}
                    onChange={(e) => setManualForm((p) => ({ ...p, clock_in: e.target.value }))}
                  />
                </div>
                <div className="space-y-1.5">
                  <Label>{t('attendanceFilteredPage.clockOutLabel')}</Label>
                  <Input
                    type="time"
                    value={manualForm.clock_out}
                    onChange={(e) => setManualForm((p) => ({ ...p, clock_out: e.target.value }))}
                  />
                </div>
              </div>
            )}
            <div className="flex items-center justify-between rounded-lg border border-border p-3">
              <div>
                <Label className="text-sm font-medium">{t('attendanceFilteredPage.deductSalaryLabel')}</Label>
                <p className="text-xs text-muted-foreground">{t('attendanceFilteredPage.deductSalaryDesc')}</p>
              </div>
              <Switch
                checked={manualForm.deduct_from_salary}
                onCheckedChange={(checked) => setManualForm((p) => ({ ...p, deduct_from_salary: checked }))}
              />
            </div>
            <div className="space-y-1.5">
              <Label>{t('attendanceFilteredPage.notesLabel')}</Label>
              <Textarea
                rows={2}
                value={manualForm.notes}
                onChange={(e) => setManualForm((p) => ({ ...p, notes: e.target.value }))}
              />
            </div>
          </div>
          <DialogFooter>
            <Button variant="outline" onClick={() => setDialogOpen(false)}>{t('attendanceFilteredPage.cancel')}</Button>
            <Button
              disabled={!manualForm.employee_id || !manualForm.date || createManual.isPending}
              onClick={() => createManual.mutate()}
            >
              {createManual.isPending && <Loader2 className="mr-2 h-4 w-4 animate-spin" />}
              {t('attendanceFilteredPage.save')}
            </Button>
          </DialogFooter>
        </DialogContent>
      </Dialog>
    </div>
  )
}
