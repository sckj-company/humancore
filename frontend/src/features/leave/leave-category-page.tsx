import { useEffect, useMemo, useState } from 'react'
import { useSearchParams } from 'react-router-dom'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { Check, Clock, FileDown, Loader2, Plus, X } from 'lucide-react'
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
import { EmployeeCombobox } from '@/components/shared/employee-combobox'
import { ReportExportBar } from '@/components/shared/report-export-bar'
import { LeaveDocumentActions } from '@/features/leave/leave-document-actions'
import { DocumentSignaturesButton } from '@/features/signatures/mobile-signature-dialog'
import type { LeaveRequest, LeaveTypeSummary, Paginated } from '@/types'

const statusStyle: Record<string, string> = {
  pending: 'bg-warning/10 text-warning',
  approved: 'bg-success/10 text-success',
  rejected: 'bg-destructive/10 text-destructive',
  cancelled: 'bg-muted text-muted-foreground',
}

const statusLabels: Record<string, string> = {
  pending: 'Pendente',
  approved: 'Aprovado',
  rejected: 'Rejeitado',
  cancelled: 'Cancelado',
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

export function LeaveCategoryPage({ category }: LeaveCategoryPageProps) {
  const [searchParams, setSearchParams] = useSearchParams()
  const qc = useQueryClient()
  const user = useAuthStore((s) => s.user)
  const isAdmin = hasAnyRole(user, ['super-admin', 'admin', 'hr-manager', 'manager'])
  const canCreate = isAdmin || hasPermission(user, 'create_leave')
  const canApprove = isAdmin || hasPermission(user, 'approve_leave')

  const [search, setSearch] = useState('')
  const [employeeId, setEmployeeId] = useState(() => searchParams.get('employee_id') ?? '')
  const [statusFilter, setStatusFilter] = useState('all')
  const [selectedIds, setSelectedIds] = useState<number[]>([])
  const [dialogOpen, setDialogOpen] = useState(false)

  const today = new Date().toISOString().slice(0, 10)
  const [form, setForm] = useState({
    employee_id: '',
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
    const paramEmp = searchParams.get('employee_id') ?? ''
    setEmployeeId(paramEmp)
    setSelectedIds([])
    setForm((prev) => ({ ...prev, employee_id: paramEmp }))
  }, [category, searchParams])

  const { data: leaveTypes } = useQuery({
    queryKey: ['leave-types'],
    queryFn: () => api.get<LeaveTypeSummary[]>('leave/types'),
  })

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
    queryKey: ['leave-category', category, search, employeeId, statusFilter],
    queryFn: () =>
      api.get<Paginated<LeaveRequest>>('leave', {
        occurrence_type: category,
        search: search || undefined,
        employee_id: employeeId ? Number(employeeId) : undefined,
        status: statusFilter !== 'all' ? statusFilter : undefined,
        per_page: 30,
      }),
  })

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
      toast.success(category === 'day_off' ? 'Folga registada com sucesso.' : 'Férias registadas com sucesso.')
      setDialogOpen(false)
      qc.invalidateQueries({ queryKey: ['leave-category'] })
    },
    onError: (e) => toast.error(getApiErrorMessage(e, 'Erro ao guardar registo.')),
  })

  const decide = useMutation({
    mutationFn: ({ id, action }: { id: number; action: 'approve' | 'reject' }) =>
      api.post(`leave/${id}/${action}`, {}),
    onSuccess: () => {
      toast.success('Estado atualizado.')
      qc.invalidateQueries({ queryKey: ['leave-category'] })
    },
    onError: (e) => toast.error(getApiErrorMessage(e, 'Erro ao atualizar estado.')),
  })

  const isDayOff = category === 'day_off'
  const title = isDayOff ? 'Folgas' : 'Férias'
  const description = isDayOff
    ? 'Marcação de folgas por dia inteiro ou por horas (meio dia)'
    : 'Gestão e aprovação de períodos de férias dos funcionários'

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
      <PageHeader
        eyebrow="Presença"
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
            {canCreate && (
              <Button onClick={() => setDialogOpen(true)}>
                <Plus className="mr-2 h-4 w-4" />
                {isDayOff ? 'Marcar Folga' : 'Marcar Férias'}
              </Button>
            )}
          </div>
        }
      />

      <Card>
        <CardContent className="flex flex-wrap items-end gap-3 pt-6">
          <div className="flex-1 min-w-[200px] space-y-1.5">
            <Label className="text-xs">Pesquisar</Label>
            <Input
              value={search}
              onChange={(e) => setSearch(e.target.value)}
              placeholder="Funcionário ou motivo..."
            />
          </div>
          <div className="w-[240px] space-y-1.5">
            <Label className="text-xs">Funcionário</Label>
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
          <div className="space-y-1.5">
            <Label className="text-xs">Estado</Label>
            <Select value={statusFilter} onValueChange={setStatusFilter}>
              <SelectTrigger className="w-[150px]"><SelectValue /></SelectTrigger>
              <SelectContent>
                <SelectItem value="all">Todos</SelectItem>
                <SelectItem value="pending">Pendente</SelectItem>
                <SelectItem value="approved">Aprovado</SelectItem>
                <SelectItem value="rejected">Rejeitado</SelectItem>
              </SelectContent>
            </Select>
          </div>
        </CardContent>
      </Card>

      {requests.isLoading && <LoadingState />}
      {requests.isError && <ErrorState message="Não foi possível carregar os registos." onRetry={requests.refetch} />}
      {!requests.isLoading && rows.length === 0 && (
        <EmptyState title={`Sem ${title.toLowerCase()}`} description="Ainda não existem registos para os filtros selecionados." />
      )}

      {rows.length > 0 && (
        <Card>
          <CardContent className="p-0">
            <div className="overflow-x-auto">
              <table className="w-full min-w-[920px]">
                <thead className="border-b border-border bg-muted/30 text-left text-xs uppercase text-muted-foreground">
                  <tr>
                    <th className="w-10 px-4 py-3">
                      <Checkbox checked={allSelected} onCheckedChange={toggleAll} aria-label="Selecionar todos" />
                    </th>
                    <th className="px-4 py-3 font-medium">Funcionário</th>
                    <th className="px-4 py-3 font-medium">Período / Horário</th>
                    <th className="px-4 py-3 font-medium text-right">Duração</th>
                    <th className="px-4 py-3 font-medium">Documentos</th>
                    <th className="px-4 py-3 font-medium">Estado</th>
                    <th className="px-4 py-3 font-medium text-right">Ações</th>
                  </tr>
                </thead>
                <tbody className="divide-y divide-border text-sm">
                  {rows.map((r) => (
                    <tr key={r.id} className="hover:bg-muted/30">
                      <td className="px-4 py-3">
                        <Checkbox
                          checked={selectedIds.includes(r.id)}
                          onCheckedChange={() => toggleOne(r.id)}
                          aria-label={`Selecionar ${r.id}`}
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
                            {r.total_hours ?? 0}h ({r.total_days} dia)
                          </Badge>
                        ) : (
                          <span className="font-medium">{r.total_days} dia(s)</span>
                        )}
                      </td>
                      <td className="px-4 py-3">
                        <LeaveDocumentActions leave={r} />
                      </td>
                      <td className="px-4 py-3">
                        <Badge className={statusStyle[r.status] ?? ''}>
                          {statusLabels[r.status] ?? r.status}
                        </Badge>
                      </td>
                      <td className="px-4 py-3 text-right">
                        <div className="flex items-center justify-end gap-1">
                          <DocumentSignaturesButton
                            signableType="leave_request"
                            signableId={r.id}
                            documentTitle={`${r.leave_type?.name ?? 'Ausência'} — ${r.employee?.full_name ?? ''}`}
                            compact
                          />
                          <Button
                            type="button"
                            variant="ghost"
                            size="icon-sm"
                            title="Comprovativo PDF"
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
                        </div>
                      </td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
          </CardContent>
        </Card>
      )}

      <Dialog open={dialogOpen} onOpenChange={setDialogOpen}>
        <DialogContent className="sm:max-w-lg">
          <DialogHeader>
            <DialogTitle>{isDayOff ? 'Marcar Folga' : 'Marcar Férias'}</DialogTitle>
            <DialogDescription>
              {isDayOff
                ? 'Marque folga de dia inteiro ou por horas (ex.: meio dia).'
                : 'Pesquise o funcionário e defina o período de férias.'}
            </DialogDescription>
          </DialogHeader>
          <div className="grid gap-4 py-2 min-w-0 [&>*]:min-w-0">
            <div className="space-y-1.5">
              <Label>Funcionário *</Label>
              <EmployeeCombobox
                value={form.employee_id}
                onChange={(v) => setForm((p) => ({ ...p, employee_id: v }))}
              />
            </div>

            {isDayOff && (
              <div className="space-y-2 rounded-lg border border-border bg-muted/20 p-3">
                <Label className="text-xs font-semibold uppercase tracking-wider text-muted-foreground">
                  Modalidade da Folga
                </Label>
                <div className="grid grid-cols-2 gap-2">
                  <Button
                    type="button"
                    variant={!form.is_hourly ? 'default' : 'outline'}
                    size="sm"
                    onClick={() => setForm((p) => ({ ...p, is_hourly: false }))}
                  >
                    Dia inteiro
                  </Button>
                  <Button
                    type="button"
                    variant={form.is_hourly ? 'default' : 'outline'}
                    size="sm"
                    onClick={() => setForm((p) => ({ ...p, is_hourly: true, end_date: p.start_date }))}
                  >
                    Por horas (Meio dia)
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
                        Meio dia — Manhã (08:00–12:00)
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
                        Meio dia — Tarde (13:00–17:00)
                      </Button>
                    </div>
                    <div className="grid grid-cols-3 gap-2">
                      <div className="space-y-1">
                        <Label className="text-xs">Início</Label>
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
                        <Label className="text-xs">Fim</Label>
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
                        <Label className="text-xs">Horas</Label>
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
                      Equivalente estimado: <strong>{form.total_hours || 0}h = {previewFraction} dia</strong> (base 8h/dia ou turno do funcionário).
                    </p>
                  </div>
                )}
              </div>
            )}

            <div className={form.is_hourly ? 'grid grid-cols-1 gap-3' : 'grid grid-cols-2 gap-3'}>
              <div className="space-y-1.5">
                <Label>{form.is_hourly ? 'Data da Folga *' : 'Data de Início *'}</Label>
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
                  <Label>Data de Fim *</Label>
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
              <Label>Motivo / Observações</Label>
              <Textarea
                rows={2}
                value={form.reason}
                onChange={(e) => setForm((p) => ({ ...p, reason: e.target.value }))}
              />
            </div>
          </div>
          <DialogFooter>
            <Button variant="outline" onClick={() => setDialogOpen(false)}>Cancelar</Button>
            <Button
              disabled={!form.employee_id || !form.start_date || createMutation.isPending}
              onClick={() => createMutation.mutate()}
            >
              {createMutation.isPending && <Loader2 className="mr-2 h-4 w-4 animate-spin" />}
              Guardar
            </Button>
          </DialogFooter>
        </DialogContent>
      </Dialog>
    </div>
  )
}
