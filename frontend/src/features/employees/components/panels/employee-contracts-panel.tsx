import { useState } from 'react'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { CheckCircle2, FileText, Loader2, Plus } from 'lucide-react'
import { toast } from 'sonner'
import { api, getApiErrorMessage } from '@/lib/api'
import { Badge } from '@/components/ui/badge'
import { Button } from '@/components/ui/button'
import { Card, CardContent } from '@/components/ui/card'
import {
  Dialog,
  DialogContent,
  DialogDescription,
  DialogFooter,
  DialogHeader,
  DialogTitle,
} from '@/components/ui/dialog'
import { Input } from '@/components/ui/input'
import { Label } from '@/components/ui/label'
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select'
import { Textarea } from '@/components/ui/textarea'
import { ErrorState, LoadingState } from '@/components/shared/page-header'
import type { EmployeeContract } from '@/types'

const contractTypeLabels: Record<string, string> = {
  permanent: 'Efetivo / Indeterminado',
  fixed_term: 'Prazo Determinado',
  part_time: 'Tempo Parcial',
  internship: 'Estágio',
  temporary: 'Temporário',
  probation: 'Experiência',
  outsourced: 'Terceirizado',
  contractor: 'Prestação de Serviços',
}

function fmtMoney(value: number, currency = 'AOA') {
  return `${value.toLocaleString('pt-AO', { minimumFractionDigits: 2, maximumFractionDigits: 2 })} ${currency}`
}

export function EmployeeContractsPanel({
  employeeId,
  currency = 'AOA',
  canManage = true,
}: {
  employeeId: number
  currency?: string
  canManage?: boolean
}) {
  const qc = useQueryClient()
  const [createOpen, setCreateOpen] = useState(false)
  const [form, setForm] = useState({
    contract_type: 'permanent',
    base_salary: '',
    work_hours_per_week: '40',
    start_date: new Date().toISOString().slice(0, 10),
    end_date: '',
    notes: '',
  })

  const query = useQuery({
    queryKey: ['employee-contracts', String(employeeId)],
    queryFn: () => api.get<EmployeeContract[]>(`employees/${employeeId}/contracts`),
  })

  const contracts = query.data ?? []
  const activeContract = contracts.find((c) => c.is_active)

  const createMutation = useMutation({
    mutationFn: () =>
      api.post(`employees/${employeeId}/contracts`, {
        contract_type: form.contract_type,
        base_salary: Number(form.base_salary || 0),
        salary_frequency: 'monthly',
        work_hours_per_week: Number(form.work_hours_per_week || 40),
        start_date: form.start_date,
        end_date: form.end_date || null,
        notes: form.notes.trim() || null,
      }),
    onSuccess: () => {
      toast.success('Contrato criado com sucesso.')
      setCreateOpen(false)
      qc.invalidateQueries({ queryKey: ['employee-contracts'] })
      qc.invalidateQueries({ queryKey: ['employees', String(employeeId)] })
    },
    onError: (e) => toast.error(getApiErrorMessage(e, 'Erro ao criar contrato.')),
  })

  if (query.isLoading) return <LoadingState />
  if (query.isError) return <ErrorState message="Não foi possível carregar os contratos deste funcionário." onRetry={() => query.refetch()} />

  return (
    <div className="space-y-5">
      <div className="flex flex-wrap items-center justify-between gap-3">
        <div className="grid grid-cols-2 gap-3 flex-1">
          <div className="rounded-lg border border-border bg-muted/20 p-3">
            <p className="text-[11px] uppercase text-muted-foreground">Total de Contratos</p>
            <p className="text-lg font-bold mt-0.5">{contracts.length}</p>
          </div>
          <div className="rounded-lg border border-border bg-muted/20 p-3">
            <p className="text-[11px] uppercase text-muted-foreground">Contrato Ativo</p>
            <p className="text-sm font-semibold mt-1">
              {activeContract ? contractTypeLabels[activeContract.contract_type] ?? activeContract.contract_type : 'Sem contrato ativo'}
            </p>
          </div>
        </div>
        {canManage && (
          <Button size="sm" className="gap-1.5" onClick={() => setCreateOpen(true)}>
            <Plus className="h-4 w-4" />
            Novo Contrato
          </Button>
        )}
      </div>

      {contracts.length === 0 ? (
        <Card className="border-dashed">
          <CardContent className="py-10 text-center space-y-2">
            <FileText className="mx-auto h-8 w-8 text-muted-foreground/50" />
            <p className="text-sm font-medium">Nenhum contrato registado para este funcionário</p>
          </CardContent>
        </Card>
      ) : (
        <div className="space-y-3">
          {contracts.map((c) => (
            <Card key={c.id} className={c.is_active ? 'border-emerald-500/40 bg-emerald-500/[0.02]' : ''}>
              <CardContent className="p-4 space-y-2">
                <div className="flex flex-wrap items-center justify-between gap-2">
                  <div className="flex flex-wrap items-center gap-2">
                    <span className="font-semibold text-sm">
                      {contractTypeLabels[c.contract_type] ?? c.contract_type}
                    </span>
                    {c.is_active ? (
                      <Badge className="bg-emerald-600 text-white gap-1 text-[11px]">
                        <CheckCircle2 className="h-3 w-3" />
                        Ativo
                      </Badge>
                    ) : (
                      <Badge variant="secondary" className="text-[11px]">Histórico</Badge>
                    )}
                  </div>
                  <span className="font-bold text-primary text-sm">
                    {fmtMoney(Number(c.base_salary || 0), currency)}
                  </span>
                </div>
                <div className="flex flex-wrap gap-4 text-xs text-muted-foreground">
                  <span>Início: {c.start_date}</span>
                  <span>Fim: {c.end_date || 'Indeterminado'}</span>
                  {c.work_hours_per_week && <span>Carga: {c.work_hours_per_week}h/sem</span>}
                </div>
                {c.notes && <p className="text-xs text-muted-foreground border-t border-border/50 pt-2">{c.notes}</p>}
              </CardContent>
            </Card>
          ))}
        </div>
      )}

      <Dialog open={createOpen} onOpenChange={setCreateOpen}>
        <DialogContent className="sm:max-w-lg">
          <DialogHeader>
            <DialogTitle>Novo Contrato</DialogTitle>
            <DialogDescription>Registe um novo contrato para este funcionário.</DialogDescription>
          </DialogHeader>
          <div className="space-y-4">
            <div className="grid gap-3 sm:grid-cols-2">
              <div className="space-y-1.5">
                <Label>Tipo de Contrato</Label>
                <Select value={form.contract_type} onValueChange={(v) => setForm((p) => ({ ...p, contract_type: v }))}>
                  <SelectTrigger><SelectValue /></SelectTrigger>
                  <SelectContent>
                    {Object.entries(contractTypeLabels).map(([k, label]) => (
                      <SelectItem key={k} value={k}>{label}</SelectItem>
                    ))}
                  </SelectContent>
                </Select>
              </div>
              <div className="space-y-1.5">
                <Label>Salário Base ({currency}) *</Label>
                <Input type="number" min="0" step="0.01" value={form.base_salary} onChange={(e) => setForm((p) => ({ ...p, base_salary: e.target.value }))} />
              </div>
            </div>
            <div className="grid gap-3 sm:grid-cols-3">
              <div className="space-y-1.5">
                <Label>Data de Início *</Label>
                <Input type="date" value={form.start_date} onChange={(e) => setForm((p) => ({ ...p, start_date: e.target.value }))} />
              </div>
              <div className="space-y-1.5">
                <Label>Data de Fim</Label>
                <Input type="date" value={form.end_date} onChange={(e) => setForm((p) => ({ ...p, end_date: e.target.value }))} />
              </div>
              <div className="space-y-1.5">
                <Label>Horas / Semana</Label>
                <Input type="number" min="1" max="80" value={form.work_hours_per_week} onChange={(e) => setForm((p) => ({ ...p, work_hours_per_week: e.target.value }))} />
              </div>
            </div>
            <div className="space-y-1.5">
              <Label>Observações</Label>
              <Textarea rows={2} value={form.notes} onChange={(e) => setForm((p) => ({ ...p, notes: e.target.value }))} />
            </div>
          </div>
          <DialogFooter>
            <Button type="button" variant="outline" onClick={() => setCreateOpen(false)}>Cancelar</Button>
            <Button type="button" disabled={!form.base_salary || createMutation.isPending} onClick={() => createMutation.mutate()}>
              {createMutation.isPending && <Loader2 className="mr-2 h-4 w-4 animate-spin" />}
              Guardar
            </Button>
          </DialogFooter>
        </DialogContent>
      </Dialog>
    </div>
  )
}
