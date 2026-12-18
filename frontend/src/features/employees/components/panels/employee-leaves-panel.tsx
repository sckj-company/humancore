import { useState } from 'react'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { Calendar, CheckCircle2, Loader2, Plus, XCircle } from 'lucide-react'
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
import type { LeaveRequest, Paginated } from '@/types'

interface LeaveTypeOption {
  id: number
  name: string
  code: string
}

export function EmployeeLeavesPanel({
  employeeId,
  category,
  canManage = true,
}: {
  employeeId: number
  category: 'day_off' | 'vacation'
  canManage?: boolean
}) {
  const qc = useQueryClient()
  const [createOpen, setCreateOpen] = useState(false)
  const [form, setForm] = useState({
    leave_type_id: '',
    start_date: new Date().toISOString().slice(0, 10),
    end_date: new Date().toISOString().slice(0, 10),
    reason: '',
  })

  const typesQuery = useQuery({
    queryKey: ['leave-types'],
    queryFn: () => api.get<LeaveTypeOption[]>('leave/types'),
  })

  const balanceQuery = useQuery({
    queryKey: ['leave-balance', employeeId],
    queryFn: () => api.get<{ annual_entitlement: number; days_used: number; days_remaining: number; days_pending: number }>('leaves/balance', { employee_id: employeeId }),
  })

  const query = useQuery({
    queryKey: ['leave', 'employee', employeeId, category],
    queryFn: () =>
      api.get<Paginated<LeaveRequest>>('leave', {
        employee_id: employeeId,
        category,
        per_page: 100,
      }),
  })

  const items = query.data?.data ?? []

  const createMutation = useMutation({
    mutationFn: () =>
      api.post('leave', {
        employee_id: employeeId,
        leave_type_id: Number(form.leave_type_id),
        start_date: form.start_date,
        end_date: form.end_date,
        reason: form.reason.trim() || null,
      }),
    onSuccess: () => {
      toast.success('Pedido registado com sucesso.')
      setCreateOpen(false)
      qc.invalidateQueries({ queryKey: ['leave'] })
      qc.invalidateQueries({ queryKey: ['leave-balance'] })
    },
    onError: (e) => toast.error(getApiErrorMessage(e, 'Erro ao registar pedido.')),
  })

  const actionMutation = useMutation({
    mutationFn: ({ id, action }: { id: number; action: 'approve' | 'reject' }) => api.post(`leave/${id}/${action}`, {}),
    onSuccess: () => {
      toast.success('Estado atualizado.')
      qc.invalidateQueries({ queryKey: ['leave'] })
      qc.invalidateQueries({ queryKey: ['leave-balance'] })
    },
    onError: (e) => toast.error(getApiErrorMessage(e, 'Erro ao atualizar estado.')),
  })

  if (query.isLoading) return <LoadingState />
  if (query.isError) return <ErrorState message="Não foi possível carregar os pedidos deste funcionário." onRetry={() => query.refetch()} />

  const balance = balanceQuery.data

  return (
    <div className="space-y-5">
      <div className="flex flex-wrap items-center justify-between gap-3">
        <div className="grid grid-cols-3 gap-3 flex-1">
          <div className="rounded-lg border border-border bg-muted/20 p-3">
            <p className="text-[11px] uppercase text-muted-foreground">Direito Anual</p>
            <p className="text-lg font-bold mt-0.5">{balance?.annual_entitlement ?? '—'} d</p>
          </div>
          <div className="rounded-lg border border-border bg-muted/20 p-3">
            <p className="text-[11px] uppercase text-muted-foreground">Usados</p>
            <p className="text-lg font-bold text-amber-600 mt-0.5">{balance?.days_used ?? 0} d</p>
          </div>
          <div className="rounded-lg border border-border bg-muted/20 p-3">
            <p className="text-[11px] uppercase text-muted-foreground">Disponíveis</p>
            <p className="text-lg font-bold text-emerald-600 mt-0.5">{balance?.days_remaining ?? '—'} d</p>
          </div>
        </div>
        {canManage && (
          <Button size="sm" className="gap-1.5" onClick={() => setCreateOpen(true)}>
            <Plus className="h-4 w-4" />
            {category === 'vacation' ? 'Registar Férias' : 'Registar Folga'}
          </Button>
        )}
      </div>

      {items.length === 0 ? (
        <Card className="border-dashed">
          <CardContent className="py-10 text-center space-y-2">
            <Calendar className="mx-auto h-8 w-8 text-muted-foreground/50" />
            <p className="text-sm font-medium">Nenhum registo encontrado</p>
          </CardContent>
        </Card>
      ) : (
        <div className="space-y-2.5">
          {items.map((item) => (
            <Card key={item.id}>
              <CardContent className="flex flex-wrap items-center justify-between gap-3 p-4">
                <div className="space-y-1">
                  <div className="flex items-center gap-2">
                    <span className="font-semibold text-sm">{item.leave_type?.name ?? 'Ausência'}</span>
                    <Badge variant={item.status === 'approved' ? 'default' : item.status === 'rejected' ? 'destructive' : 'secondary'} className="text-[11px]">
                      {item.status}
                    </Badge>
                  </div>
                  <p className="text-xs text-muted-foreground">
                    {item.start_date} a {item.end_date} ({item.total_days} dias)
                  </p>
                  {item.reason && <p className="text-xs text-muted-foreground">{item.reason}</p>}
                </div>
                {canManage && item.status === 'pending' && (
                  <div className="flex items-center gap-1.5">
                    <Button size="sm" variant="outline" className="h-8 gap-1 text-emerald-600" onClick={() => actionMutation.mutate({ id: item.id, action: 'approve' })}>
                      <CheckCircle2 className="h-3.5 w-3.5" />
                      Aprovar
                    </Button>
                    <Button size="sm" variant="outline" className="h-8 gap-1 text-destructive" onClick={() => actionMutation.mutate({ id: item.id, action: 'reject' })}>
                      <XCircle className="h-3.5 w-3.5" />
                      Rejeitar
                    </Button>
                  </div>
                )}
              </CardContent>
            </Card>
          ))}
        </div>
      )}

      <Dialog open={createOpen} onOpenChange={setCreateOpen}>
        <DialogContent className="sm:max-w-md">
          <DialogHeader>
            <DialogTitle>{category === 'vacation' ? 'Registar Férias' : 'Registar Folga'}</DialogTitle>
            <DialogDescription>Submeta o pedido para este funcionário.</DialogDescription>
          </DialogHeader>
          <div className="space-y-4">
            <div className="space-y-1.5">
              <Label>Tipo de Ausência *</Label>
              <Select value={form.leave_type_id} onValueChange={(v) => setForm((p) => ({ ...p, leave_type_id: v }))}>
                <SelectTrigger><SelectValue placeholder="Selecione..." /></SelectTrigger>
                <SelectContent>
                  {(typesQuery.data ?? []).map((lt) => (
                    <SelectItem key={lt.id} value={String(lt.id)}>{lt.name}</SelectItem>
                  ))}
                </SelectContent>
              </Select>
            </div>
            <div className="grid gap-3 sm:grid-cols-2">
              <div className="space-y-1.5">
                <Label>Início *</Label>
                <Input type="date" value={form.start_date} onChange={(e) => setForm((p) => ({ ...p, start_date: e.target.value }))} />
              </div>
              <div className="space-y-1.5">
                <Label>Fim *</Label>
                <Input type="date" value={form.end_date} onChange={(e) => setForm((p) => ({ ...p, end_date: e.target.value }))} />
              </div>
            </div>
            <div className="space-y-1.5">
              <Label>Motivo / Observações</Label>
              <Textarea rows={2} value={form.reason} onChange={(e) => setForm((p) => ({ ...p, reason: e.target.value }))} />
            </div>
          </div>
          <DialogFooter>
            <Button type="button" variant="outline" onClick={() => setCreateOpen(false)}>Cancelar</Button>
            <Button type="button" disabled={!form.leave_type_id || createMutation.isPending} onClick={() => createMutation.mutate()}>
              {createMutation.isPending && <Loader2 className="mr-2 h-4 w-4 animate-spin" />}
              Guardar
            </Button>
          </DialogFooter>
        </DialogContent>
      </Dialog>
    </div>
  )
}
