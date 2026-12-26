import { useEffect, useRef, useState } from 'react'
import { useSearchParams } from 'react-router-dom'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { useTranslation } from 'react-i18next'
import { AlertCircle, CheckCircle2, Clock, ExternalLink, FileText, Filter, Fingerprint, Loader2, LogIn, LogOut, Pencil, Plus, Receipt, Trash2, Upload, Users } from 'lucide-react'
import { BiometricDevicesPanel } from './biometric-devices-panel'
import { toast } from 'sonner'
import { api, getApiErrorMessage } from '@/lib/api'
import { formatMinutesToHours } from '@/lib/format'
import { useAuthStore, hasAnyRole } from '@/stores/auth-store'
import { Card, CardContent } from '@/components/ui/card'
import { Button } from '@/components/ui/button'
import { Badge } from '@/components/ui/badge'
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select'
import { Input } from '@/components/ui/input'
import { Label } from '@/components/ui/label'
import { Switch } from '@/components/ui/switch'
import { Textarea } from '@/components/ui/textarea'
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog'
import { PageHeader, LoadingState, EmptyState, ErrorState } from '@/components/shared/page-header'
import { KpiCard } from '@/components/shared/kpi-card'
import { PaginationBar } from '@/components/shared/pagination-bar'
import { EmployeeCombobox } from '@/components/shared/employee-combobox'
import { ReportExportBar } from '@/components/shared/report-export-bar'
import { Checkbox } from '@/components/ui/checkbox'
import type { Paginated } from '@/types'

const statusStyle: Record<string, string> = {
  present: 'bg-success/10 text-success',
  late: 'bg-warning/10 text-warning',
  absent: 'bg-destructive/10 text-destructive',
  half_day: 'bg-info/10 text-info',
  holiday: 'bg-muted text-muted-foreground',
  justified: 'bg-info/10 text-info',
  sick: 'bg-warning/10 text-warning',
  vacation: 'bg-muted text-muted-foreground',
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

interface AttendanceDTO {
  id: number
  employee_id: number
  date: string
  clock_in: string | null
  clock_out: string | null
  total_worked: number | null
  status: string
  late_minutes: number
  overtime_minutes?: number
  overtime_amount?: number | null
  normal_hours?: number
  notes: string | null
  late_document_path?: string | null
  late_document_name?: string | null
  late_document_uploaded_at?: string | null
  deduct_from_salary?: boolean
  shift_id?: number | null
  shift?: { id: number; name: string; start_time: string; end_time: string; work_hours?: number } | null
  employee?: { id: number; full_name: string; employee_code: string }
}

interface MySchedule {
  id: number
  shift: { id: number; name: string; start_time: string; end_time: string } | null
}

interface EmployeeSchedule {
  id: number
  shift_id: number
  effective_from: string
  effective_to: string | null
  is_active: boolean
  shift: { id: number; name: string; start_time: string; end_time: string } | null
}

function LateDocumentActions({
  record,
  onUploaded,
}: {
  record: AttendanceDTO
  onUploaded: () => void
}) {
  const fileRef = useRef<HTMLInputElement | null>(null)
  const [downloading, setDownloading] = useState(false)
  const [uploading, setUploading] = useState(false)

  if (record.status !== 'late' && record.status !== 'absent' && !(record.late_minutes > 0)) {
    return <span className="text-xs text-muted-foreground">—</span>
  }

  const handleDownloadPdf = async () => {
    setDownloading(true)
    try {
      await api.downloadFile(
        `attendance/${record.id}/late-declaration.pdf`,
        `comprovativo-atraso-${record.date}.pdf`,
      )
    } catch (e) {
      toast.error(getApiErrorMessage(e, 'Erro ao gerar documento PDF de atraso.'))
    } finally {
      setDownloading(false)
    }
  }

  const handleUpload = async (file: File | undefined) => {
    if (!file) return
    setUploading(true)
    try {
      const formData = new FormData()
      formData.append('file', file)
      await api.upload(`attendance/${record.id}/late-declaration`, formData)
      toast.success('Documento assinado carregado com sucesso.')
      onUploaded()
    } catch (e) {
      toast.error(getApiErrorMessage(e, 'Erro ao carregar documento assinado.'))
    } finally {
      setUploading(false)
    }
  }

  return (
    <div className="flex items-center justify-end gap-1">
      <input
        ref={fileRef}
        type="file"
        accept=".pdf,image/*"
        className="hidden"
        onChange={(e) => {
          void handleUpload(e.target.files?.[0])
          e.target.value = ''
        }}
      />
      <Button
        type="button"
        size="sm"
        variant="outline"
        className="h-7 px-2 text-xs"
        disabled={downloading}
        onClick={() => void handleDownloadPdf()}
        title="Gerar PDF para assinar"
      >
        {downloading ? <Loader2 className="mr-1 h-3 w-3 animate-spin" /> : <FileText className="mr-1 h-3 w-3" />}
        PDF
      </Button>
      <Button
        type="button"
        size="sm"
        variant="outline"
        className="h-7 px-2 text-xs"
        disabled={uploading}
        onClick={() => fileRef.current?.click()}
        title="Carregar documento assinado"
      >
        {uploading ? <Loader2 className="mr-1 h-3 w-3 animate-spin" /> : <Upload className="mr-1 h-3 w-3" />}
        Assinado
      </Button>
      {record.late_document_path && (
        <Button type="button" size="icon-sm" variant="ghost" asChild title={record.late_document_name ?? 'Ver documento assinado'}>
          <a href={record.late_document_path} target="_blank" rel="noopener noreferrer">
            <ExternalLink className="h-3.5 w-3.5 text-emerald-600" />
          </a>
        </Button>
      )}
    </div>
  )
}

export function AttendancePage({ embeddedEmployee }: { embeddedEmployee?: { id: number; full_name: string } } = {}) {
  const { t, i18n } = useTranslation()
  const user = useAuthStore((s) => s.user)
  const isAdmin = hasAnyRole(user, ['super-admin', 'admin', 'hr-manager'])
  const [tab, setTab] = useState<'records' | 'devices'>('records')

  return (
    <div className="space-y-6">
      {!embeddedEmployee && (
        <PageHeader
          title={t('attendance.title')}
          description={isAdmin ? t('attendance.allDescription') : t('attendance.myDescription')}
          actions={
            isAdmin ? (
              <div className="flex items-center gap-1 rounded-lg border border-border bg-muted/40 p-1">
                <Button
                  size="sm"
                  variant={tab === 'records' ? 'default' : 'ghost'}
                  onClick={() => setTab('records')}
                >
                  <Clock className="mr-1.5 h-3.5 w-3.5" />
                  Presenças
                </Button>
                <Button
                  size="sm"
                  variant={tab === 'devices' ? 'default' : 'ghost'}
                  onClick={() => setTab('devices')}
                >
                  <Fingerprint className="mr-1.5 h-3.5 w-3.5" />
                  Terminais Biométricos
                </Button>
              </div>
            ) : undefined
          }
        />
      )}
      {isAdmin ? (tab === 'devices' && !embeddedEmployee ? <BiometricDevicesPanel /> : <AdminAttendanceView embeddedEmployee={embeddedEmployee} />) : <EmployeeAttendanceView />}
    </div>
  )
}

function EmployeeAttendanceView() {
  const { t, i18n } = useTranslation()
  const queryClient = useQueryClient()
  const [selectedShiftId, setSelectedShiftId] = useState('')

  const { data: schedules = [], isLoading: isLoadingSchedules } = useQuery({
    queryKey: ['my-schedules'],
    queryFn: () => api.get<MySchedule[]>('my-schedule'),
  })

  const assignedShifts = schedules.flatMap((schedule) => schedule.shift ? [schedule.shift] : [])

  useEffect(() => {
    if (!selectedShiftId && assignedShifts.length === 1) {
      setSelectedShiftId(String(assignedShifts[0].id))
    }
  }, [schedules, selectedShiftId])

  const { data: today, isLoading, refetch } = useQuery({
    queryKey: ['attendance-today', selectedShiftId],
    queryFn: () => api.get<AttendanceDTO | null>('attendance/today', selectedShiftId ? { shift_id: Number(selectedShiftId) } : undefined),
  })

  const [historyPage, setHistoryPage] = useState(1)
  const { data: history } = useQuery({
    queryKey: ['attendance-my-history', historyPage],
    queryFn: () => api.get<Paginated<AttendanceDTO>>('attendance/my-history', { page: historyPage, per_page: 15 }),
  })

  const invalidate = () => {
    queryClient.invalidateQueries({ queryKey: ['attendance-today'] })
    queryClient.invalidateQueries({ queryKey: ['attendance-my-history'] })
    refetch()
  }

  const toggleMutation = useMutation({
    mutationFn: () => api.post<AttendanceDTO>('attendance/toggle', selectedShiftId ? { shift_id: Number(selectedShiftId) } : {}),
    onSuccess: () => {
      toast.success('Registo atualizado com sucesso')
      invalidate()
    },
    onError: (e) => toast.error(getApiErrorMessage(e, 'Erro ao registar presença')),
  })

  const isClockedIn = !!today?.clock_in && !today?.clock_out

  return (
    <div className="space-y-6">
      <Card>
        <CardContent className="flex flex-col items-center gap-4 py-10 text-center">
          <div className="flex h-16 w-16 items-center justify-center rounded-full bg-primary/10">
            <Clock className="h-8 w-8 text-primary" />
          </div>
          {isLoading ? (
            <Loader2 className="h-6 w-6 animate-spin text-muted-foreground" />
          ) : (
            <>
              {assignedShifts.length > 0 && (
                <div className="w-full max-w-sm text-left">
                  <Label htmlFor="attendance-shift">{t('attendance.shift')}</Label>
                  <Select value={selectedShiftId} onValueChange={setSelectedShiftId}>
                    <SelectTrigger id="attendance-shift" className="mt-1">
                      <SelectValue placeholder={t('attendance.selectShift')} />
                    </SelectTrigger>
                    <SelectContent>
                      {assignedShifts.map((shift) => (
                        <SelectItem key={shift.id} value={String(shift.id)}>
                          {shift.name} ({shift.start_time}–{shift.end_time})
                        </SelectItem>
                      ))}
                    </SelectContent>
                  </Select>
                </div>
              )}
              <div>
                <p className="text-sm text-muted-foreground">{formatDate(today?.date ?? '', i18n.language)}</p>
                {isClockedIn ? (
                  <p className="mt-1 text-2xl font-semibold">{today?.clock_in}</p>
                ) : (
                  <p className="mt-1 text-2xl font-semibold">—:—</p>
                )}
              </div>
              {today && isClockedIn && today.status && (
                <Badge className={statusStyle[today.status] ?? ''} variant="secondary">
                  {today.status}
                </Badge>
              )}
              {!isLoadingSchedules && assignedShifts.length === 0 && (
                <div className="flex w-full max-w-md items-start gap-2 rounded-lg border border-amber-500/30 bg-amber-500/10 p-3 text-left text-xs text-amber-800 dark:text-amber-300">
                  <AlertCircle className="mt-0.5 h-4 w-4 shrink-0" />
                  <span>
                    {t('attendance.noShiftAssignedWarning', {
                      defaultValue: 'Não possui nenhum turno vinculado para hoje. Contacte os Recursos Humanos para atribuir um turno antes de registar presença.',
                    })}
                  </span>
                </div>
              )}
              <Button
                size="lg"
                disabled={toggleMutation.isPending || isLoadingSchedules || assignedShifts.length === 0 || (assignedShifts.length > 1 && !selectedShiftId)}
                onClick={() => toggleMutation.mutate()}
                variant={isClockedIn ? 'outline' : 'default'}
              >
                {toggleMutation.isPending ? (
                  <Loader2 className="mr-2 h-4 w-4 animate-spin" />
                ) : isClockedIn ? (
                  <LogOut className="mr-2 h-4 w-4" />
                ) : (
                  <LogIn className="mr-2 h-4 w-4" />
                )}
                {isClockedIn ? t('attendance.clockOut') : t('attendance.clockIn')}
              </Button>
            </>
          )}
        </CardContent>
      </Card>

      <Card>
        <CardContent className="p-0">
          <div className="border-b border-border px-6 py-4 text-sm font-medium">{t('attendance.myHistory')}</div>
          {history && history.data.length === 0 ? (
            <EmptyState title={t('attendance.table.emptyTitle')} description={t('attendance.table.emptyMyDesc')} />
          ) : (
            <div className="overflow-x-auto">
              <table className="w-full">
                <thead className="border-b border-border bg-muted/30 text-left text-xs uppercase text-muted-foreground">
                  <tr>
                    <th className="px-6 py-3 font-medium">{t('common.date')}</th>
                    <th className="px-6 py-3 font-medium">{t('attendance.shift')}</th>
                    <th className="px-6 py-3 font-medium">{t('attendance.table.clockIn')}</th>
                    <th className="px-6 py-3 font-medium">{t('attendance.table.clockOut')}</th>
                    <th className="px-6 py-3 font-medium text-right">{t('attendance.normalHours')}</th>
                    <th className="px-6 py-3 font-medium text-right">{t('attendance.table.hours')}</th>
                    <th className="px-6 py-3 font-medium text-right">{t('employeeDetail.text.overtime')}</th>
                    <th className="px-6 py-3 font-medium text-right">{t('attendance.overtimeAmount')}</th>
                    <th className="px-6 py-3 font-medium text-right">{t('employeeDetail.text.lateArrivals')}</th>
                    <th className="px-6 py-3 font-medium text-right">{t('common.status')}</th>
                    <th className="px-6 py-3 font-medium text-right">{t('attendance.table.receipt')}</th>
                  </tr>
                </thead>
                <tbody className="divide-y divide-border text-sm">
                  {history?.data.map((r) => (
                    <tr key={r.id} className="transition-colors hover:bg-muted/30">
                      <td className="px-6 py-3 text-muted-foreground">{formatDate(r.date, i18n.language)}</td>
                      <td className="px-6 py-3">{r.shift?.name ?? '—'}</td>
                      <td className="px-6 py-3">{r.clock_in ?? '—'}</td>
                      <td className="px-6 py-3">{r.clock_out ?? '—'}</td>
                      <td className="px-6 py-3 text-right font-mono text-muted-foreground">
                        {formatMinutesToHours(Math.round((r.normal_hours ?? r.shift?.work_hours ?? 8) * 60))}
                      </td>
                      <td className="px-6 py-3 text-right font-mono">
                        {r.total_worked != null ? formatMinutesToHours(r.total_worked) : '—'}
                      </td>
                      <td className="px-6 py-3 text-right font-mono text-muted-foreground">
                        {formatMinutesToHours(r.overtime_minutes)}
                      </td>
                      <td className="px-6 py-3 text-right font-mono">
                        {r.overtime_amount != null ? r.overtime_amount.toLocaleString(i18n.language, { minimumFractionDigits: 2, maximumFractionDigits: 2 }) : '—'}
                      </td>
                      <td className="px-6 py-3 text-right font-mono">
                        {r.late_minutes > 0 ? (
                          <Badge variant="outline" className="bg-warning/10 text-warning border-warning/30 font-mono">
                            {formatMinutesToHours(r.late_minutes)}
                          </Badge>
                        ) : (
                          <span className="text-muted-foreground">—</span>
                        )}
                      </td>
                      <td className="px-6 py-3 text-right">
                        <Badge className={statusStyle[r.status] ?? ''} variant="secondary">
                          {r.status}
                        </Badge>
                      </td>
                      <td className="px-6 py-3 text-right">
                        <LateDocumentActions
                          record={r}
                          onUploaded={() => void queryClient.invalidateQueries({ queryKey: ['attendance-my-history'] })}
                        />
                      </td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
          )}
          <PaginationBar meta={history?.meta} page={historyPage} onPageChange={setHistoryPage} />
        </CardContent>
      </Card>
    </div>
  )
}

function AdminAttendanceView({ embeddedEmployee }: { embeddedEmployee?: { id: number; full_name: string } }) {
  const { t, i18n } = useTranslation()
  const [searchParams, setSearchParams] = useSearchParams()
  const [status, setStatus] = useState('all')
  const [employeeFilter, setEmployeeFilter] = useState(() => embeddedEmployee ? String(embeddedEmployee.id) : (searchParams.get('employee_id') ?? ''))
  const [search, setSearch] = useState('')
  const [selectedIds, setSelectedIds] = useState<number[]>([])
  const [editing, setEditing] = useState<AttendanceDTO | null>(null)
  const [editForm, setEditForm] = useState({ clock_in: '', clock_out: '', status: 'present', notes: '', shift_id: '', deduct_from_salary: false })
  const [createOpen, setCreateOpen] = useState(false)
  const todayIso = new Date().toISOString().slice(0, 10)
  const [createForm, setCreateForm] = useState({
    employee_id: embeddedEmployee ? String(embeddedEmployee.id) : '',
    date: todayIso,
    shift_id: '',
    clock_in: '08:00',
    clock_out: '17:00',
    status: 'present',
    deduct_from_salary: false,
    notes: '',
  })
  const queryClient = useQueryClient()

  const [deductFilter, setDeductFilter] = useState<'all' | '1' | '0'>('all')
  const [page, setPage] = useState(1)
  const [perPage, setPerPage] = useState(30)

  useEffect(() => {
    const paramEmp = embeddedEmployee ? String(embeddedEmployee.id) : (searchParams.get('employee_id') ?? '')
    setEmployeeFilter(paramEmp)
    setPage(1)
    setCreateForm((p) => ({ ...p, employee_id: paramEmp }))
  }, [embeddedEmployee, searchParams])

  useEffect(() => {
    setPage(1)
  }, [status, employeeFilter, search, deductFilter])

  const params: Record<string, string | number> = { page, per_page: perPage }
  if (status !== 'all') params.status = status
  if (employeeFilter) params.employee_id = Number(employeeFilter)
  if (search) params.search = search
  if (deductFilter !== 'all') params.deduct_from_salary = deductFilter

  const { data, isLoading, isError, refetch } = useQuery({
    queryKey: ['attendance', params],
    queryFn: () => api.get<Paginated<AttendanceDTO> & { summary?: AttendanceSummary }>('attendance', params),
  })

  const deleteOneMutation = useMutation({
    mutationFn: (id: number) => api.delete(`attendance/${id}`),
    onSuccess: (_res, id) => {
      toast.success('Registo de presença eliminado com sucesso.')
      setSelectedIds((prev) => prev.filter((x) => x !== id))
      queryClient.invalidateQueries({ queryKey: ['attendance'] })
      queryClient.invalidateQueries({ queryKey: ['attendance-filtered'] })
    },
    onError: (e) => toast.error(getApiErrorMessage(e, 'Erro ao eliminar registo de presença.')),
  })

  const bulkDeleteMutation = useMutation({
    mutationFn: (ids: number[]) => api.post<{ deleted_count: number }>('attendance/bulk-delete', { ids }),
    onSuccess: (res) => {
      toast.success(`${res.deleted_count} registo(s) eliminado(s) com sucesso.`)
      setSelectedIds([])
      queryClient.invalidateQueries({ queryKey: ['attendance'] })
      queryClient.invalidateQueries({ queryKey: ['attendance-filtered'] })
    },
    onError: (e) => toast.error(getApiErrorMessage(e, 'Erro ao eliminar registos selecionados.')),
  })
  const { data: scheduleData, isLoading: isLoadingEditSchedules } = useQuery({
    queryKey: ['attendance-editor-schedules', editing?.employee_id],
    queryFn: () => api.get<Paginated<EmployeeSchedule>>('employee-schedules', { employee_id: editing?.employee_id, per_page: 100 }),
    enabled: !!editing,
  })
  const editShifts = (scheduleData?.data ?? []).filter((schedule) =>
    (schedule.is_active || schedule.shift_id === editing?.shift_id)
    && schedule.effective_from <= (editing?.date ?? '')
    && (!schedule.effective_to || schedule.effective_to >= (editing?.date ?? ''))
    && schedule.shift,
  )

  const { data: createScheduleData, isLoading: isLoadingCreateSchedules } = useQuery({
    queryKey: ['attendance-creator-schedules', createForm.employee_id],
    queryFn: () => api.get<Paginated<EmployeeSchedule>>('employee-schedules', { employee_id: createForm.employee_id, per_page: 100 }),
    enabled: createOpen && Boolean(createForm.employee_id),
  })
  const createShifts = (createScheduleData?.data ?? []).filter((schedule) =>
    schedule.is_active
    && schedule.effective_from <= createForm.date
    && (!schedule.effective_to || schedule.effective_to >= createForm.date)
    && schedule.shift,
  )

  useEffect(() => {
    if (createShifts.length === 1 && !createForm.shift_id) {
      setCreateForm((p) => ({ ...p, shift_id: String(createShifts[0].shift_id) }))
    } else if (createShifts.length > 0 && createForm.shift_id && !createShifts.some((s) => String(s.shift_id) === createForm.shift_id)) {
      setCreateForm((p) => ({ ...p, shift_id: createShifts.length === 1 ? String(createShifts[0].shift_id) : '' }))
    }
  }, [createShifts.length, createForm.employee_id, createForm.date])

  const allShiftsQuery = useQuery({
    queryKey: ['shifts-options-attendance'],
    queryFn: () => api.get<Paginated<{ id: number; name: string; start_time: string; end_time: string }>>('shifts', { per_page: 100 }),
    enabled: createOpen,
  })
  const allShifts = allShiftsQuery.data?.data ?? []

  const selectedCreateShift =
    createShifts.find((s) => String(s.shift_id) === createForm.shift_id)?.shift
    ?? allShifts.find((s) => String(s.id) === createForm.shift_id)
    ?? createShifts[0]?.shift
    ?? null
  const estimatedLateMinutes = (() => {
    if (!createForm.clock_in || !selectedCreateShift?.start_time) return 0
    const [ih, im] = createForm.clock_in.split(':').map(Number)
    const [sh, sm] = selectedCreateShift.start_time.split(':').map(Number)
    if ([ih, im, sh, sm].some((n) => Number.isNaN(n))) return 0
    return Math.max(0, (ih * 60 + im) - (sh * 60 + sm))
  })()

  const createMutation = useMutation({
    mutationFn: () =>
      api.post('attendance/manual', {
        employee_id: Number(createForm.employee_id),
        date: createForm.date,
        shift_id: createForm.shift_id ? Number(createForm.shift_id) : undefined,
        assign_shift: createShifts.length === 0 && Boolean(createForm.shift_id),
        clock_in: createForm.clock_in || null,
        clock_out: createForm.clock_out || null,
        status: estimatedLateMinutes > 0 && createForm.status === 'present' ? 'late' : createForm.status,
        deduct_from_salary: createForm.deduct_from_salary,
        notes: createForm.notes || null,
      }),
    onSuccess: () => {
      toast.success('Presença registada com sucesso.')
      queryClient.invalidateQueries({ queryKey: ['attendance'] })
      queryClient.invalidateQueries({ queryKey: ['attendance-filtered'] })
      setCreateOpen(false)
      setCreateForm({
        employee_id: employeeFilter || '',
        date: todayIso,
        shift_id: '',
        clock_in: '08:00',
        clock_out: '17:00',
        status: 'present',
        deduct_from_salary: false,
        notes: '',
      })
    },
    onError: (e) => toast.error(getApiErrorMessage(e, 'Erro ao registar presença.')),
  })

  const editMutation = useMutation({
    mutationFn: () => {
      if (!editing) throw new Error(t('attendance.editError'))

      return api.put(`attendance/${editing.id}`, {
        clock_in: editForm.clock_in || null,
        clock_out: editForm.clock_out || null,
        status: editForm.status,
        notes: editForm.notes || null,
        shift_id: editForm.shift_id ? Number(editForm.shift_id) : editing.shift_id ?? null,
        deduct_from_salary: editForm.deduct_from_salary,
      })
    },
    onSuccess: () => {
      toast.success(t('attendance.updated'))
      queryClient.invalidateQueries({ queryKey: ['attendance'] })
      queryClient.invalidateQueries({ queryKey: ['attendance-filtered'] })
      setEditing(null)
    },
    onError: (e) => toast.error(getApiErrorMessage(e, t('attendance.editError'))),
  })

  const rows = data?.data ?? []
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
      <Card>
        <CardContent className="pt-6">
          <div className="flex flex-wrap items-end justify-between gap-3">
            <div className="flex flex-wrap items-end gap-3">
              {!embeddedEmployee && (
                <>
                  <div className="w-56">
                    <Input
                      value={search}
                      onChange={(e) => setSearch(e.target.value)}
                      placeholder="Pesquisar funcionário..."
                    />
                  </div>
                  <div className="w-60">
                    <EmployeeCombobox
                      allowAll
                      value={employeeFilter}
                      onChange={(v) => {
                        setEmployeeFilter(v)
                        const next = new URLSearchParams(searchParams)
                        if (v) next.set('employee_id', v)
                        else next.delete('employee_id')
                        setSearchParams(next, { replace: true })
                      }}
                    />
                  </div>
                </>
              )}
              <div className="w-48">
                <Select value={status} onValueChange={setStatus}>
                  <SelectTrigger>
                    <Filter className="mr-2 h-4 w-4" />
                    <SelectValue placeholder={t('common.status')} />
                  </SelectTrigger>
                  <SelectContent>
                    <SelectItem value="all">{t('common.all')}</SelectItem>
                    <SelectItem value="present">Presente</SelectItem>
                    <SelectItem value="late">Atrasado</SelectItem>
                    <SelectItem value="absent">Falta</SelectItem>
                    <SelectItem value="half_day">Meio-dia</SelectItem>
                    <SelectItem value="justified">Justificado</SelectItem>
                  </SelectContent>
                </Select>
              </div>
              <div className="w-44">
                <Select value={deductFilter} onValueChange={(v) => setDeductFilter(v as 'all' | '1' | '0')}>
                  <SelectTrigger>
                    <SelectValue placeholder="Desconto" />
                  </SelectTrigger>
                  <SelectContent>
                    <SelectItem value="all">Todos (Desconto)</SelectItem>
                    <SelectItem value="1">Com desconto</SelectItem>
                    <SelectItem value="0">Sem desconto</SelectItem>
                  </SelectContent>
                </Select>
              </div>
            </div>
            <div className="flex flex-wrap items-center gap-2">
              {selectedIds.length > 0 && (
                <Button
                  variant="destructive"
                  disabled={bulkDeleteMutation.isPending}
                  onClick={() => {
                    if (window.confirm(`Tem a certeza que deseja eliminar os ${selectedIds.length} registo(s) selecionado(s)?`)) {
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
              <ReportExportBar
                endpoint="attendance/list-report.pdf"
                filenamePrefix="relatorio-presencas"
                selectedIds={selectedIds}
                onClearSelection={() => setSelectedIds([])}
                filters={{
                  status: status !== 'all' ? status : undefined,
                  employee_id: employeeFilter ? Number(employeeFilter) : undefined,
                  search: search || undefined,
                }}
              />
              <Button onClick={() => setCreateOpen(true)}>
                <Plus className="mr-2 h-4 w-4" />
                {t('attendance.table.registerAttendance')}
              </Button>
            </div>
          </div>
        </CardContent>
      </Card>

      {data?.summary && (
        <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
          <KpiCard
            label={t('attendance.kpi.totalRecords')}
            value={data.summary.total_records}
            subtitle={t('attendance.kpi.employeesCount', { count: data.summary.unique_employees })}
            icon={Users}
            accent="primary"
          />
          <KpiCard
            label={t('attendance.kpi.latesAbsences')}
            value={`${data.summary.late_count} / ${data.summary.absent_count}`}
            subtitle={t('attendance.kpi.lateMinutesSubtitle', { minutes: data.summary.total_late_minutes })}
            icon={AlertCircle}
            accent="warning"
          />
          <KpiCard
            label={t('attendance.kpi.withDeduction')}
            value={data.summary.deduct_count}
            subtitle={t('attendance.kpi.deductSubtitle')}
            icon={Receipt}
            accent="destructive"
          />
          <KpiCard
            label={t('attendance.kpi.withoutDeduction')}
            value={data.summary.no_deduct_count}
            subtitle={t('attendance.kpi.noDeductSubtitle')}
            icon={CheckCircle2}
            accent="success"
          />
        </div>
      )}

      {isLoading && <LoadingState />}
      {isError && <ErrorState message={t('attendance.table.loadError')} onRetry={refetch} />}

      {data && data.data.length === 0 && (
        <EmptyState title={t('attendance.table.emptyTitle')} description={t('attendance.table.emptyAdminDesc')} />
      )}

      {data && data.data.length > 0 && (
        <Card>
          <CardContent className="p-0">
            <div className="overflow-x-auto">
              <table className="w-full">
                <thead className="border-b border-border bg-muted/30 text-left text-xs uppercase text-muted-foreground">
                  <tr>
                    <th className="w-10 px-4 py-3">
                      <Checkbox checked={allSelected} onCheckedChange={toggleAll} aria-label={t('attendance.table.selectAll')} />
                    </th>
                    <th className="px-6 py-3 font-medium">{t('attendance.table.employee')}</th>
                    <th className="px-6 py-3 font-medium">{t('common.date')}</th>
                    <th className="px-6 py-3 font-medium">{t('attendance.shift')}</th>
                    <th className="px-6 py-3 font-medium">{t('attendance.table.clockIn')}</th>
                    <th className="px-6 py-3 font-medium">{t('attendance.table.clockOut')}</th>
                    <th className="px-6 py-3 font-medium text-right">{t('attendance.normalHours')}</th>
                    <th className="px-6 py-3 font-medium text-right">{t('attendance.table.hours')}</th>
                    <th className="px-6 py-3 font-medium text-right">{t('employeeDetail.text.overtime')}</th>
                    <th className="px-6 py-3 font-medium text-right">{t('attendance.overtimeAmount')}</th>
                    <th className="px-6 py-3 font-medium text-right">{t('attendance.table.late')}</th>
                    <th className="px-6 py-3 font-medium text-center">{t('attendance.table.deduction')}</th>
                    <th className="px-6 py-3 font-medium text-right">{t('common.status')}</th>
                    <th className="px-6 py-3 font-medium text-right">{t('attendance.table.lateReceipt')}</th>
                    <th className="px-6 py-3 font-medium text-right">{t('attendance.table.adjust')}</th>
                  </tr>
                </thead>
                <tbody className="divide-y divide-border text-sm">
                  {data.data.map((r) => (
                    <tr key={r.id} className="transition-colors hover:bg-muted/30">
                      <td className="px-4 py-3">
                        <Checkbox
                          checked={selectedIds.includes(r.id)}
                          onCheckedChange={() => toggleOne(r.id)}
                          aria-label={`Selecionar ${r.id}`}
                        />
                      </td>
                      <td className="px-6 py-3">
                        <div>
                          <p className="font-medium">{r.employee?.full_name ?? `#${r.employee_id}`}</p>
                          <p className="text-xs text-muted-foreground">{r.employee?.employee_code}</p>
                        </div>
                      </td>
                      <td className="px-6 py-3 text-muted-foreground">{formatDate(r.date, i18n.language)}</td>
                      <td className="px-6 py-3">{r.shift?.name ?? '—'}</td>
                      <td className="px-6 py-3">{r.clock_in ?? '—'}</td>
                      <td className="px-6 py-3">{r.clock_out ?? '—'}</td>
                      <td className="px-6 py-3 text-right font-mono text-muted-foreground">
                        {formatMinutesToHours(Math.round((r.normal_hours ?? r.shift?.work_hours ?? 8) * 60))}
                      </td>
                      <td className="px-6 py-3 text-right font-mono">
                        {r.total_worked != null ? formatMinutesToHours(r.total_worked) : '—'}
                      </td>
                      <td className="px-6 py-3 text-right font-mono text-muted-foreground">
                        {formatMinutesToHours(r.overtime_minutes)}
                      </td>
                      <td className="px-6 py-3 text-right font-mono">
                        {r.overtime_amount != null ? r.overtime_amount.toLocaleString(i18n.language, { minimumFractionDigits: 2, maximumFractionDigits: 2 }) : '—'}
                      </td>
                      <td className="px-6 py-3 text-right font-mono">
                        {r.late_minutes > 0 ? (
                          <Badge variant="outline" className="bg-warning/10 text-warning border-warning/30 font-mono">
                            {formatMinutesToHours(r.late_minutes)}
                          </Badge>
                        ) : (
                          <span className="text-muted-foreground">—</span>
                        )}
                      </td>
                      <td className="px-6 py-3 text-center">
                        <Badge variant={r.deduct_from_salary ? 'destructive' : 'secondary'}>
                          {r.deduct_from_salary ? 'Com desconto' : 'Sem desconto'}
                        </Badge>
                      </td>
                      <td className="px-6 py-3 text-right">
                        <Badge className={statusStyle[r.status] ?? ''} variant="secondary">
                          {r.status}
                        </Badge>
                      </td>
                      <td className="px-6 py-3 text-right">
                        <LateDocumentActions
                          record={r}
                          onUploaded={() => void queryClient.invalidateQueries({ queryKey: ['attendance'] })}
                        />
                      </td>
                      <td className="px-6 py-3 text-right">
                        <div className="flex items-center justify-end gap-1">
                          <Button size="icon-sm" variant="ghost" aria-label={t('common.edit')} onClick={() => {
                            setEditing(r)
                            setEditForm({ clock_in: r.clock_in ?? '', clock_out: r.clock_out ?? '', status: r.status, notes: r.notes ?? '', shift_id: r.shift_id ? String(r.shift_id) : '', deduct_from_salary: r.deduct_from_salary ?? false })
                          }}>
                            <Pencil className="h-4 w-4" />
                          </Button>
                          <Button
                            size="icon-sm"
                            variant="ghost"
                            className="text-destructive"
                            aria-label="Eliminar registo"
                            disabled={deleteOneMutation.isPending}
                            onClick={() => {
                              if (window.confirm(`Eliminar este registo de ${r.employee?.full_name ?? `#${r.employee_id}`} (${r.date})?`)) {
                                deleteOneMutation.mutate(r.id)
                              }
                            }}
                          >
                            <Trash2 className="h-4 w-4" />
                          </Button>
                        </div>
                      </td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
            <PaginationBar
              meta={data?.meta}
              page={page}
              onPageChange={setPage}
              perPage={perPage}
              onPerPageChange={setPerPage}
            />
          </CardContent>
        </Card>
      )}
      <Dialog open={createOpen} onOpenChange={setCreateOpen}>
        <DialogContent className="sm:max-w-lg">
          <DialogHeader>
            <DialogTitle>Registar Presença</DialogTitle>
            <DialogDescription>
              Pesquise o funcionário e registe a marcação. Atrasos e horas extras são calculados automaticamente pelo turno.
            </DialogDescription>
          </DialogHeader>
          <div className="grid gap-4 py-2 min-w-0 [&>*]:min-w-0">
            <div className="space-y-1.5">
              <Label>Funcionário *</Label>
              <EmployeeCombobox
                value={createForm.employee_id}
                onChange={(v) => setCreateForm((p) => ({ ...p, employee_id: v, shift_id: '' }))}
              />
            </div>
            <div className="grid grid-cols-2 gap-3">
              <div className="space-y-1.5">
                <Label>Data *</Label>
                <Input
                  type="date"
                  max={todayIso}
                  value={createForm.date}
                  onChange={(e) => setCreateForm((p) => ({ ...p, date: e.target.value }))}
                />
              </div>
              <div className="space-y-1.5">
                <Label>Estado</Label>
                <Select value={createForm.status} onValueChange={(v) => setCreateForm((p) => ({ ...p, status: v }))}>
                  <SelectTrigger><SelectValue /></SelectTrigger>
                  <SelectContent>
                    {['present', 'late', 'absent', 'half_day', 'justified', 'sick', 'vacation', 'holiday'].map((v) => (
                      <SelectItem key={v} value={v}>{t(`employeeDetail.attendanceStatus.${v}`, { defaultValue: v })}</SelectItem>
                    ))}
                  </SelectContent>
                </Select>
              </div>
            </div>

            {createForm.employee_id && (
              createShifts.length > 0 ? (
                <div className="space-y-1.5">
                  <Label>Turno *</Label>
                  <Select value={createForm.shift_id} onValueChange={(v) => setCreateForm((p) => ({ ...p, shift_id: v }))}>
                    <SelectTrigger><SelectValue placeholder={t('attendance.selectShift')} /></SelectTrigger>
                    <SelectContent>
                      {createShifts.map((s) => (
                        <SelectItem key={s.id} value={String(s.shift_id)}>
                          {s.shift?.name} ({s.shift?.start_time}–{s.shift?.end_time})
                        </SelectItem>
                      ))}
                    </SelectContent>
                  </Select>
                </div>
              ) : !isLoadingCreateSchedules && (
                <div className="space-y-2.5 rounded-lg border border-amber-500/30 bg-amber-500/10 p-3">
                  <div className="flex items-start gap-2 text-xs text-amber-800 dark:text-amber-300">
                    <AlertCircle className="mt-0.5 h-4 w-4 shrink-0" />
                    <span>Este funcionário não possui turno vinculado. Selecione um turno abaixo para vinculá-lo automaticamente ao guardar esta presença.</span>
                  </div>
                  <div className="space-y-1.5">
                    <Label className="text-xs">Vincular Turno *</Label>
                    <Select value={createForm.shift_id} onValueChange={(v) => setCreateForm((p) => ({ ...p, shift_id: v }))}>
                      <SelectTrigger className="bg-background"><SelectValue placeholder="Selecione um turno para vincular" /></SelectTrigger>
                      <SelectContent>
                        {allShifts.map((s) => (
                          <SelectItem key={s.id} value={String(s.id)}>
                            {s.name} ({s.start_time}–{s.end_time})
                          </SelectItem>
                        ))}
                      </SelectContent>
                    </Select>
                  </div>
                </div>
              )
            )}

            <div className="grid grid-cols-2 gap-3">
              <div className="space-y-1.5">
                <Label>Hora de Entrada</Label>
                <Input
                  type="time"
                  value={createForm.clock_in}
                  onChange={(e) => setCreateForm((p) => ({ ...p, clock_in: e.target.value }))}
                />
              </div>
              <div className="space-y-1.5">
                <Label>Hora de Saída</Label>
                <Input
                  type="time"
                  value={createForm.clock_out}
                  onChange={(e) => setCreateForm((p) => ({ ...p, clock_out: e.target.value }))}
                />
              </div>
            </div>

            {estimatedLateMinutes > 0 && (
              <div className="flex items-center justify-between rounded-lg border border-warning/30 bg-warning/10 px-3 py-2 text-xs text-warning">
                <span>Atraso detetado face ao turno ({selectedCreateShift?.start_time}):</span>
                <strong>{formatMinutesToHours(estimatedLateMinutes)} (será listado em Atrasos)</strong>
              </div>
            )}

            <div className="flex items-center justify-between rounded-lg border border-border p-3">
              <div>
                <Label className="text-sm font-medium">{t('employeeDetail.text.deductSalary')}</Label>
                <p className="text-xs text-muted-foreground">Aplicar impacto financeiro no processamento salarial</p>
              </div>
              <Switch
                checked={createForm.deduct_from_salary}
                onCheckedChange={(checked) => setCreateForm((p) => ({ ...p, deduct_from_salary: checked }))}
              />
            </div>

            <div className="space-y-1.5">
              <Label>{t('common.notes')}</Label>
              <Textarea
                rows={2}
                value={createForm.notes}
                onChange={(e) => setCreateForm((p) => ({ ...p, notes: e.target.value }))}
              />
            </div>
          </div>
          <DialogFooter>
            <Button variant="outline" onClick={() => setCreateOpen(false)}>{t('common.cancel')}</Button>
            <Button
              disabled={
                !createForm.employee_id
                || !createForm.date
                || isLoadingCreateSchedules
                || !createForm.shift_id
                || createMutation.isPending
              }
              onClick={() => createMutation.mutate()}
            >
              {createMutation.isPending && <Loader2 className="mr-2 h-4 w-4 animate-spin" />}
              Guardar Presença
            </Button>
          </DialogFooter>
        </DialogContent>
      </Dialog>

      <Dialog open={!!editing} onOpenChange={(open) => { if (!open) setEditing(null) }}>
        <DialogContent>
          <DialogHeader>
            <DialogTitle>{t('attendance.editTitle')}</DialogTitle>
            <DialogDescription>
              {editing?.employee?.full_name} · {editing ? formatDate(editing.date, i18n.language) : ''} · {editing?.shift?.name ?? '—'}
            </DialogDescription>
          </DialogHeader>
          <div className="space-y-3">
            <div className="grid grid-cols-2 gap-3">
              <div className="space-y-1.5">
                <Label>{t('attendance.clockIn')}</Label>
                <Input type="time" value={editForm.clock_in} onChange={(event) => setEditForm((form) => ({ ...form, clock_in: event.target.value }))} />
              </div>
              <div className="space-y-1.5">
                <Label>{t('attendance.clockOut')}</Label>
                <Input type="time" value={editForm.clock_out} onChange={(event) => setEditForm((form) => ({ ...form, clock_out: event.target.value }))} />
              </div>
            </div>
            <div className="space-y-1.5">
              <Label>{t('common.status')}</Label>
              <Select value={editForm.status} onValueChange={(value) => setEditForm((form) => ({ ...form, status: value }))}>
                <SelectTrigger><SelectValue /></SelectTrigger>
                <SelectContent>
                  {['present', 'late', 'absent', 'half_day', 'holiday', 'vacation', 'sick', 'justified'].map((value) => (
                    <SelectItem key={value} value={value}>{t(`employeeDetail.attendanceStatus.${value}`)}</SelectItem>
                  ))}
                </SelectContent>
              </Select>
            </div>
            {editShifts.length > 0 ? (
              <div className="space-y-1.5">
                <Label>{t('attendance.shift')}</Label>
                <Select value={editForm.shift_id} onValueChange={(value) => setEditForm((form) => ({ ...form, shift_id: value }))}>
                  <SelectTrigger><SelectValue placeholder={t('attendance.selectShift')} /></SelectTrigger>
                  <SelectContent>
                    {editShifts.map((schedule) => (
                      <SelectItem key={schedule.id} value={String(schedule.shift_id)}>
                        {schedule.shift?.name} ({schedule.shift?.start_time}–{schedule.shift?.end_time})
                      </SelectItem>
                    ))}
                  </SelectContent>
                </Select>
              </div>
            ) : !isLoadingEditSchedules && (
              <div className="flex items-start gap-2 rounded-lg border border-amber-500/30 bg-amber-500/10 p-3 text-xs text-amber-800 dark:text-amber-300">
                <AlertCircle className="mt-0.5 h-4 w-4 shrink-0" />
                <span>
                  {t('attendance.noActiveShiftForDateWarning', {
                    defaultValue: 'Este funcionário não possui turno ativo atribuído para esta data. Vincule um turno antes de alterar a marcação.',
                  })}
                </span>
              </div>
            )}
            <div className="space-y-1.5">
              <Label>{t('common.notes')}</Label>
              <Input value={editForm.notes} onChange={(event) => setEditForm((form) => ({ ...form, notes: event.target.value }))} />
            </div>
            <label className="flex items-center gap-2 text-sm">
              <input
                type="checkbox"
                checked={editForm.deduct_from_salary}
                onChange={(event) => setEditForm((form) => ({ ...form, deduct_from_salary: event.target.checked }))}
                className="h-4 w-4"
              />
              {t('employeeDetail.text.deductSalary')}
            </label>
          </div>
          <DialogFooter>
            <Button variant="outline" onClick={() => setEditing(null)}>{t('common.cancel')}</Button>
            <Button onClick={() => editMutation.mutate()} disabled={editMutation.isPending || isLoadingEditSchedules || editShifts.length === 0 || (editShifts.length > 1 && !editForm.shift_id)}>
              {editMutation.isPending && <Loader2 className="mr-2 h-4 w-4 animate-spin" />}
              {t('common.save')}
            </Button>
          </DialogFooter>
        </DialogContent>
      </Dialog>
    </div>
  )
}

function formatDate(date: string, locale: string): string {
  if (!date) return '—'
  return new Intl.DateTimeFormat(locale).format(new Date(date))
}
