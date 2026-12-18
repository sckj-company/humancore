import { useState } from 'react'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { Clock, Loader2, Plus, Trash2 } from 'lucide-react'
import { toast } from 'sonner'
import { api, getApiErrorMessage } from '@/lib/api'
import { Badge } from '@/components/ui/badge'
import { Button } from '@/components/ui/button'
import { Card, CardContent } from '@/components/ui/card'
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog'
import { Input } from '@/components/ui/input'
import { Label } from '@/components/ui/label'
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select'
import { Textarea } from '@/components/ui/textarea'
import { ErrorState, LoadingState } from '@/components/shared/page-header'
import type { Paginated } from '@/types'

interface ShiftOption {
  id: number
  name: string
  start_time: string
  end_time: string
}

interface ScheduleRow {
  id: number
  shift_id: number
  effective_from: string
  effective_to: string | null
  is_active: boolean
  notes?: string | null
  shift?: ShiftOption | null
}

export function EmployeeSchedulesPanel({
  employeeId,
  canManage = true,
}: {
  employeeId: number
  canManage?: boolean
}) {
  const qc = useQueryClient()
  const [createOpen, setCreateOpen] = useState(false)
  const [form, setForm] = useState({
    shift_id: '',
    effective_from: new Date().toISOString().slice(0, 10),
    effective_to: '',
    notes: '',
  })

  const shiftsQuery = useQuery({
    queryKey: ['shifts-options'],
    queryFn: () => api.get<Paginated<ShiftOption>>('shifts', { per_page: 100 }),
  })

  const query = useQuery({
    queryKey: ['employee-schedules', employeeId],
    queryFn: () => api.get<Paginated<ScheduleRow>>('employee-schedules', { employee_id: employeeId, per_page: 100 }),
  })

  const schedules = query.data?.data ?? []

  const createMutation = useMutation({
    mutationFn: () =>
      api.post('employee-schedules', {
        employee_id: employeeId,
        shift_id: Number(form.shift_id),
        effective_from: form.effective_from,
        effective_to: form.effective_to || null,
        notes: form.notes.trim() || null,
      }),
    onSuccess: () => {
      toast.success('Escala atribuída com sucesso.')
      setCreateOpen(false)
      qc.invalidateQueries({ queryKey: ['employee-schedules'] })
    },
    onError: (e) => toast.error(getApiErrorMessage(e, 'Erro ao atribuir escala.')),
  })

  const deleteMutation = useMutation({
    mutationFn: (id: number) => api.delete(`employee-schedules/${id}`),
    onSuccess: () => {
      toast.success('Escala removida.')
      qc.invalidateQueries({ queryKey: ['employee-schedules'] })
    },
    onError: (e) => toast.error(getApiErrorMessage(e, 'Erro ao remover escala.')),
  })

  if (query.isLoading) return <LoadingState />
  if (query.isError) return <ErrorState message="Não foi possível carregar as escalas deste funcionário." onRetry={() => query.refetch()} />

  return (
    <div className="space-y-5">
      <div className="flex flex-wrap items-center justify-between gap-3">
        <div className="rounded-lg border border-border bg-muted/20 px-4 py-2.5">
          <p className="text-[11px] uppercase text-muted-foreground">Escalas Atribuídas</p>
          <p className="text-lg font-bold">{schedules.length}</p>
        </div>
        {canManage && (
          <Button size="sm" className="gap-1.5" onClick={() => setCreateOpen(true)}>
            <Plus className="h-4 w-4" />
            Atribuir Escala
          </Button>
        )}
      </div>

      {schedules.length === 0 ? (
        <Card className="border-dashed">
          <CardContent className="py-10 text-center space-y-2">
            <Clock className="mx-auto h-8 w-8 text-muted-foreground/50" />
            <p className="text-sm font-medium">Nenhuma escala atribuída a este funcionário</p>
          </CardContent>
        </Card>
      ) : (
        <div className="space-y-2.5">
          {schedules.map((s) => (
            <Card key={s.id} className={s.is_active ? 'border-emerald-500/40 bg-emerald-500/[0.02]' : ''}>
              <CardContent className="flex flex-wrap items-center justify-between gap-3 p-4">
                <div className="space-y-1">
                  <div className="flex items-center gap-2">
                    <span className="font-semibold text-sm">{s.shift?.name ?? `Turno #${s.shift_id}`}</span>
                    <Badge variant={s.is_active ? 'default' : 'secondary'} className="text-[11px]">
                      {s.is_active ? 'Ativa' : 'Inativa'}
                    </Badge>
                  </div>
                  <p className="text-xs text-muted-foreground">
                    {s.shift ? `${s.shift.start_time} – ${s.shift.end_time} · ` : ''}
                    Vigência: {s.effective_from} {s.effective_to ? `até ${s.effective_to}` : 'em diante'}
                  </p>
                  {s.notes && <p className="text-xs text-muted-foreground">{s.notes}</p>}
                </div>
                {canManage && (
                  <Button
                    type="button"
                    variant="ghost"
                    size="icon-sm"
                    disabled={deleteMutation.isPending}
                    onClick={() => deleteMutation.mutate(s.id)}
                  >
                    <Trash2 className="h-4 w-4 text-destructive" />
                  </Button>
                )}
              </CardContent>
            </Card>
          ))}
        </div>
      )}

      <Dialog open={createOpen} onOpenChange={setCreateOpen}>
        <DialogContent className="sm:max-w-md">
          <DialogHeader>
            <DialogTitle>Atribuir Escala</DialogTitle>
            <DialogDescription>Defina o turno e vigência para este funcionário.</DialogDescription>
          </DialogHeader>
          <div className="space-y-4">
            <div className="space-y-1.5">
              <Label>Turno *</Label>
              <Select value={form.shift_id} onValueChange={(v) => setForm((p) => ({ ...p, shift_id: v }))}>
                <SelectTrigger><SelectValue placeholder="Selecione um turno..." /></SelectTrigger>
                <SelectContent>
                  {(shiftsQuery.data?.data ?? []).map((sh) => (
                    <SelectItem key={sh.id} value={String(sh.id)}>
                      {sh.name} ({sh.start_time} - {sh.end_time})
                    </SelectItem>
                  ))}
                </SelectContent>
              </Select>
            </div>
            <div className="grid gap-3 sm:grid-cols-2">
              <div className="space-y-1.5">
                <Label>Início *</Label>
                <Input type="date" value={form.effective_from} onChange={(e) => setForm((p) => ({ ...p, effective_from: e.target.value }))} />
              </div>
              <div className="space-y-1.5">
                <Label>Fim (opcional)</Label>
                <Input type="date" value={form.effective_to} onChange={(e) => setForm((p) => ({ ...p, effective_to: e.target.value }))} />
              </div>
            </div>
            <div className="space-y-1.5">
              <Label>Observações</Label>
              <Textarea rows={2} value={form.notes} onChange={(e) => setForm((p) => ({ ...p, notes: e.target.value }))} />
            </div>
          </div>
          <DialogFooter>
            <Button type="button" variant="outline" onClick={() => setCreateOpen(false)}>Cancelar</Button>
            <Button type="button" disabled={!form.shift_id || createMutation.isPending} onClick={() => createMutation.mutate()}>
              {createMutation.isPending && <Loader2 className="mr-2 h-4 w-4 animate-spin" />}
              Guardar
            </Button>
          </DialogFooter>
        </DialogContent>
      </Dialog>
    </div>
  )
}
