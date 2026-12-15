import { useEffect, useState } from 'react'
import { useSearchParams } from 'react-router-dom'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { Loader2, Plus, Trash2 } from 'lucide-react'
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
import { EmployeeCombobox } from '@/components/shared/employee-combobox'
import { ReportExportBar } from '@/components/shared/report-export-bar'
import type { Paginated } from '@/types'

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

export function EmployeeSchedulesPage() {
  const [searchParams, setSearchParams] = useSearchParams()
  const qc = useQueryClient()
  const user = useAuthStore((s) => s.user)
  const canManage = hasAnyRole(user, ['super-admin', 'admin', 'hr-manager', 'manager'])

  const [search, setSearch] = useState('')
  const [employeeId, setEmployeeId] = useState(() => searchParams.get('employee_id') ?? '')
  const [shiftFilter, setShiftFilter] = useState('all')
  const [selectedIds, setSelectedIds] = useState<number[]>([])
  const [dialogOpen, setDialogOpen] = useState(false)

  const [form, setForm] = useState({
    employee_id: '',
    shift_id: '',
    effective_from: new Date().toISOString().slice(0, 10),
    effective_to: '',
    replace_previous: false,
    notes: '',
  })

  useEffect(() => {
    const paramEmp = searchParams.get('employee_id') ?? ''
    setEmployeeId(paramEmp)
    setForm((p) => ({ ...p, employee_id: paramEmp }))
  }, [searchParams])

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

  const query = useQuery({
    queryKey: ['employee-schedules-global', search, employeeId, shiftFilter],
    queryFn: () =>
      api.get<Paginated<ScheduleRow>>('employee-schedules', {
        search: search || undefined,
        employee_id: employeeId ? Number(employeeId) : undefined,
        shift_id: shiftFilter !== 'all' ? Number(shiftFilter) : undefined,
        per_page: 30,
      }),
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
      toast.success('Escala atribuída com sucesso.')
      setDialogOpen(false)
      qc.invalidateQueries({ queryKey: ['employee-schedules-global'] })
    },
    onError: (e) => toast.error(getApiErrorMessage(e, 'Erro ao atribuir escala.')),
  })

  const deleteMutation = useMutation({
    mutationFn: (id: number) => api.delete(`employee-schedules/${id}`),
    onSuccess: () => {
      toast.success('Escala removida.')
      qc.invalidateQueries({ queryKey: ['employee-schedules-global'] })
    },
    onError: (e) => toast.error(getApiErrorMessage(e, 'Erro ao remover escala.')),
  })

  const toggleActiveMutation = useMutation({
    mutationFn: ({ id, isActive }: { id: number; isActive: boolean }) =>
      api.put(`employee-schedules/${id}`, { is_active: isActive }),
    onSuccess: (_res, vars) => {
      toast.success(vars.isActive ? 'Escala ativada.' : 'Escala desativada.')
      qc.invalidateQueries({ queryKey: ['employee-schedules-global'] })
    },
    onError: (e) => toast.error(getApiErrorMessage(e, 'Erro ao atualizar estado da escala.')),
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
      <PageHeader
        eyebrow="Presença"
        title="Escalas dos Funcionários"
        description="Atribuição e histórico de turnos por funcionário"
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
            {canManage && (
              <Button onClick={() => setDialogOpen(true)}>
                <Plus className="mr-2 h-4 w-4" />
                Atribuir Escala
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
              placeholder="Nome ou código do funcionário..."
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
            <Label className="text-xs">Turno</Label>
            <Select value={shiftFilter} onValueChange={setShiftFilter}>
              <SelectTrigger className="w-[190px]"><SelectValue /></SelectTrigger>
              <SelectContent>
                <SelectItem value="all">Todos os turnos</SelectItem>
                {(shiftsQuery.data?.data ?? []).map((s) => (
                  <SelectItem key={s.id} value={String(s.id)}>{s.name}</SelectItem>
                ))}
              </SelectContent>
            </Select>
          </div>
        </CardContent>
      </Card>

      {query.isLoading && <LoadingState />}
      {query.isError && <ErrorState message="Não foi possível carregar as escalas." onRetry={query.refetch} />}
      {!query.isLoading && rows.length === 0 && (
        <EmptyState title="Sem escalas" description="Nenhuma escala atribuída para os filtros selecionados." />
      )}

      {rows.length > 0 && (
        <Card>
          <CardContent className="p-0">
            <div className="overflow-x-auto">
              <table className="w-full min-w-[820px]">
                <thead className="border-b border-border bg-muted/30 text-left text-xs uppercase text-muted-foreground">
                  <tr>
                    <th className="w-10 px-4 py-3">
                      <Checkbox checked={allSelected} onCheckedChange={toggleAll} aria-label="Selecionar todos" />
                    </th>
                    <th className="px-4 py-3 font-medium">Funcionário</th>
                    <th className="px-4 py-3 font-medium">Turno</th>
                    <th className="px-4 py-3 font-medium">Horário</th>
                    <th className="px-4 py-3 font-medium">Vigência</th>
                    <th className="px-4 py-3 font-medium">Estado</th>
                    {canManage && <th className="px-4 py-3 font-medium text-right">Ações</th>}
                  </tr>
                </thead>
                <tbody className="divide-y divide-border text-sm">
                  {rows.map((r) => (
                    <tr key={r.id} className="hover:bg-muted/30">
                      <td className="px-4 py-3">
                        <Checkbox
                          checked={selectedIds.includes(r.id)}
                          onCheckedChange={() => toggleOne(r.id)}
                          aria-label={`Selecionar escala ${r.id}`}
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
                        {r.effective_from} – {r.effective_to ?? 'Sem termo'}
                      </td>
                      <td className="px-4 py-3">
                        <Badge className={r.is_active ? 'bg-success/10 text-success' : 'bg-muted text-muted-foreground'}>
                          {r.is_active ? 'Ativa' : 'Inativa'}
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
                              {r.is_active ? 'Desativar' : 'Ativar'}
                            </Button>
                            <Button variant="ghost" size="icon-sm" className="text-destructive" onClick={() => deleteMutation.mutate(r.id)}>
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
          </CardContent>
        </Card>
      )}

      <Dialog open={dialogOpen} onOpenChange={setDialogOpen}>
        <DialogContent className="sm:max-w-lg">
          <DialogHeader>
            <DialogTitle>Atribuir Escala</DialogTitle>
            <DialogDescription>Pesquise o funcionário e selecione o turno e data de início.</DialogDescription>
          </DialogHeader>
          <div className="grid gap-4 py-2 min-w-0 [&>*]:min-w-0">
            <div className="space-y-1.5">
              <Label>Funcionário *</Label>
              <EmployeeCombobox
                value={form.employee_id}
                onChange={(v) => setForm((p) => ({ ...p, employee_id: v }))}
              />
            </div>
            <div className="space-y-1.5">
              <Label>Turno *</Label>
              <Select value={form.shift_id} onValueChange={(v) => setForm((p) => ({ ...p, shift_id: v }))}>
                <SelectTrigger><SelectValue placeholder="Selecionar turno..." /></SelectTrigger>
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
                <Label>Data de Início *</Label>
                <Input
                  type="date"
                  value={form.effective_from}
                  onChange={(e) => setForm((p) => ({ ...p, effective_from: e.target.value }))}
                />
              </div>
              <div className="space-y-1.5">
                <Label>Data de Fim (opcional)</Label>
                <Input
                  type="date"
                  min={form.effective_from}
                  value={form.effective_to}
                  onChange={(e) => setForm((p) => ({ ...p, effective_to: e.target.value }))}
                />
              </div>
            </div>
            <div className="space-y-1.5">
              <Label>Observações</Label>
              <Textarea rows={2} value={form.notes} onChange={(e) => setForm((p) => ({ ...p, notes: e.target.value }))} />
            </div>
          </div>
          <DialogFooter>
            <Button variant="outline" onClick={() => setDialogOpen(false)}>Cancelar</Button>
            <Button
              disabled={!form.employee_id || !form.shift_id || !form.effective_from || createMutation.isPending}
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
