import { useState } from 'react'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { Clock, Loader2, Plus } from 'lucide-react'
import { toast } from 'sonner'
import { api, getApiErrorMessage } from '@/lib/api'
import { formatMinutesToHours } from '@/lib/format'
import { Badge } from '@/components/ui/badge'
import { Button } from '@/components/ui/button'
import { Card, CardContent } from '@/components/ui/card'
import { Checkbox } from '@/components/ui/checkbox'
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog'
import { Input } from '@/components/ui/input'
import { Label } from '@/components/ui/label'
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select'
import { Textarea } from '@/components/ui/textarea'
import { ErrorState, LoadingState } from '@/components/shared/page-header'
import type { AttendanceRecord, Paginated } from '@/types'

const statusLabels: Record<string, string> = {
  present: 'Presente',
  late: 'Atraso',
  absent: 'Falta Injustificada',
  half_day: 'Meio Dia',
  justified: 'Justificada',
  excused: 'Dispensado',
  vacation: 'Férias',
  sick: 'Doença',
}

export function EmployeeAttendancePanel({
  employeeId,
  statusFilter,
  canManage = true,
}: {
  employeeId: number
  statusFilter?: 'late' | 'absent'
  canManage?: boolean
}) {
  const qc = useQueryClient()
  const [manualOpen, setManualOpen] = useState(false)
  const [form, setForm] = useState({
    date: new Date().toISOString().slice(0, 10),
    status: statusFilter ?? 'present',
    clock_in: '',
    clock_out: '',
    deduct_from_salary: statusFilter === 'absent',
    notes: '',
  })

  const query = useQuery({
    queryKey: ['attendance', 'employee', employeeId, statusFilter ?? 'all'],
    queryFn: () =>
      api.get<Paginated<AttendanceRecord>>('attendance', {
        employee_id: employeeId,
        ...(statusFilter ? { status: statusFilter } : {}),
        per_page: 100,
      }),
  })

  const records = query.data?.data ?? []
  const totalLateMin = records.reduce((s, r) => s + Number(r.late_minutes || 0), 0)
  const totalOvertimeMin = records.reduce((s, r) => s + Number(r.overtime_minutes || 0), 0)

  const saveMutation = useMutation({
    mutationFn: () =>
      api.post('attendance/manual', {
        employee_id: employeeId,
        date: form.date,
        status: form.status,
        clock_in: form.clock_in || null,
        clock_out: form.clock_out || null,
        deduct_from_salary: form.deduct_from_salary,
        notes: form.notes.trim() || null,
      }),
    onSuccess: () => {
      toast.success('Registo de ponto guardado.')
      setManualOpen(false)
      qc.invalidateQueries({ queryKey: ['attendance'] })
    },
    onError: (e) => toast.error(getApiErrorMessage(e, 'Erro ao guardar ponto.')),
  })

  if (query.isLoading) return <LoadingState />
  if (query.isError) return <ErrorState message="Não foi possível carregar os registos de ponto." onRetry={() => query.refetch()} />

  return (
    <div className="space-y-5">
      <div className="flex flex-wrap items-center justify-between gap-3">
        <div className="grid grid-cols-3 gap-3 flex-1">
          <div className="rounded-lg border border-border bg-muted/20 p-3">
            <p className="text-[11px] uppercase text-muted-foreground">Registos</p>
            <p className="text-lg font-bold mt-0.5">{records.length}</p>
          </div>
          <div className="rounded-lg border border-border bg-muted/20 p-3">
            <p className="text-[11px] uppercase text-muted-foreground">Atraso Total</p>
            <p className="text-lg font-bold text-amber-600 mt-0.5">{formatMinutesToHours(totalLateMin)}</p>
          </div>
          <div className="rounded-lg border border-border bg-muted/20 p-3">
            <p className="text-[11px] uppercase text-muted-foreground">Hora Extra Total</p>
            <p className="text-lg font-bold text-emerald-600 mt-0.5">{formatMinutesToHours(totalOvertimeMin)}</p>
          </div>
        </div>
        {canManage && (
          <Button size="sm" className="gap-1.5" onClick={() => setManualOpen(true)}>
            <Plus className="h-4 w-4" />
            Registar Ponto
          </Button>
        )}
      </div>

      {records.length === 0 ? (
        <Card className="border-dashed">
          <CardContent className="py-10 text-center space-y-2">
            <Clock className="mx-auto h-8 w-8 text-muted-foreground/50" />
            <p className="text-sm font-medium">Nenhum registo encontrado</p>
          </CardContent>
        </Card>
      ) : (
        <div className="space-y-2">
          {records.map((r) => (
            <Card key={r.id}>
              <CardContent className="flex flex-wrap items-center justify-between gap-3 p-3.5 text-sm">
                <div className="space-y-0.5">
                  <div className="flex items-center gap-2">
                    <span className="font-semibold">{r.date}</span>
                    <Badge variant="outline" className="text-[11px]">{statusLabels[r.status] ?? r.status}</Badge>
                    {r.deduct_from_salary && <Badge variant="destructive" className="text-[11px]">Descontar</Badge>}
                  </div>
                  {r.notes && <p className="text-xs text-muted-foreground">{r.notes}</p>}
                </div>
                <div className="flex flex-wrap items-center gap-4 text-xs text-muted-foreground">
                  <span>Entrada: <strong className="text-foreground">{r.clock_in || '—'}</strong></span>
                  <span>Saída: <strong className="text-foreground">{r.clock_out || '—'}</strong></span>
                  {Number(r.late_minutes) > 0 && <span className="text-amber-600">Atraso: {r.late_minutes}m</span>}
                  {Number(r.overtime_minutes) > 0 && <span className="text-emerald-600">Extra: {r.overtime_minutes}m</span>}
                </div>
              </CardContent>
            </Card>
          ))}
        </div>
      )}

      <Dialog open={manualOpen} onOpenChange={setManualOpen}>
        <DialogContent className="sm:max-w-md">
          <DialogHeader>
            <DialogTitle>Registo Manual de Ponto</DialogTitle>
            <DialogDescription>Registe manualmente a presença, atraso ou falta deste funcionário.</DialogDescription>
          </DialogHeader>
          <div className="space-y-4">
            <div className="grid gap-3 sm:grid-cols-2">
              <div className="space-y-1.5">
                <Label>Data *</Label>
                <Input type="date" value={form.date} onChange={(e) => setForm((p) => ({ ...p, date: e.target.value }))} />
              </div>
              <div className="space-y-1.5">
                <Label>Estado</Label>
                <Select value={form.status} onValueChange={(v) => setForm((p) => ({ ...p, status: v as 'late' | 'absent' }))}>
                  <SelectTrigger><SelectValue /></SelectTrigger>
                  <SelectContent>
                    <SelectItem value="present">Presente</SelectItem>
                    <SelectItem value="late">Atraso</SelectItem>
                    <SelectItem value="absent">Falta Injustificada</SelectItem>
                    <SelectItem value="half_day">Meio Dia</SelectItem>
                    <SelectItem value="justified">Justificada</SelectItem>
                  </SelectContent>
                </Select>
              </div>
            </div>
            <div className="grid gap-3 sm:grid-cols-2">
              <div className="space-y-1.5">
                <Label>Hora Entrada</Label>
                <Input type="time" value={form.clock_in} onChange={(e) => setForm((p) => ({ ...p, clock_in: e.target.value }))} />
              </div>
              <div className="space-y-1.5">
                <Label>Hora Saída</Label>
                <Input type="time" value={form.clock_out} onChange={(e) => setForm((p) => ({ ...p, clock_out: e.target.value }))} />
              </div>
            </div>
            <label className="flex items-center gap-2 text-sm cursor-pointer">
              <Checkbox
                checked={form.deduct_from_salary}
                onCheckedChange={(c) => setForm((p) => ({ ...p, deduct_from_salary: Boolean(c) }))}
              />
              Descontar no salário
            </label>
            <div className="space-y-1.5">
              <Label>Observações</Label>
              <Textarea rows={2} value={form.notes} onChange={(e) => setForm((p) => ({ ...p, notes: e.target.value }))} />
            </div>
          </div>
          <DialogFooter>
            <Button type="button" variant="outline" onClick={() => setManualOpen(false)}>Cancelar</Button>
            <Button type="button" disabled={saveMutation.isPending} onClick={() => saveMutation.mutate()}>
              {saveMutation.isPending && <Loader2 className="mr-2 h-4 w-4 animate-spin" />}
              Guardar
            </Button>
          </DialogFooter>
        </DialogContent>
      </Dialog>
    </div>
  )
}
