import { useState } from 'react'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { CheckCircle2, FileDown, FileText, History, Loader2, Pencil, Plus } from 'lucide-react'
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
import { ContractHistoryDialog } from '@/features/contracts/contract-history-dialog'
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
  const [editingContract, setEditingContract] = useState<EmployeeContract | null>(null)
  const [historyContract, setHistoryContract] = useState<EmployeeContract | null>(null)
  const [form, setForm] = useState({
    contract_type: 'permanent',
    base_salary: '',
    meal_allowance: '',
    transport_allowance: '',
    service_allowance: '',
    attendance_bonus: '',
    work_hours_per_week: '40',
    start_date: new Date().toISOString().slice(0, 10),
    end_date: '',
    notes: '',
    update_reason: '',
  })

  const query = useQuery({
    queryKey: ['employee-contracts', String(employeeId)],
    queryFn: () => api.get<EmployeeContract[]>(`employees/${employeeId}/contracts`),
  })

  const contracts = query.data ?? []
  const activeContract = contracts.find((c) => c.is_active)

  const openCreate = () => {
    setEditingContract(null)
    setForm({
      contract_type: 'permanent',
      base_salary: '',
      meal_allowance: '',
      transport_allowance: '',
      service_allowance: '',
      attendance_bonus: '',
      work_hours_per_week: '40',
      start_date: new Date().toISOString().slice(0, 10),
      end_date: '',
      notes: '',
      update_reason: '',
    })
    setCreateOpen(true)
  }

  const openEdit = (contract: EmployeeContract) => {
    setEditingContract(contract)
    setForm({
      contract_type: contract.contract_type,
      base_salary: contract.base_salary != null ? String(contract.base_salary) : '',
      meal_allowance: contract.meal_allowance != null ? String(contract.meal_allowance) : '',
      transport_allowance: contract.transport_allowance != null ? String(contract.transport_allowance) : '',
      service_allowance: contract.service_allowance != null ? String(contract.service_allowance) : '',
      attendance_bonus: contract.attendance_bonus != null ? String(contract.attendance_bonus) : '',
      work_hours_per_week: contract.work_hours_per_week != null ? String(contract.work_hours_per_week) : '40',
      start_date: contract.start_date ? String(contract.start_date).slice(0, 10) : '',
      end_date: contract.end_date ? String(contract.end_date).slice(0, 10) : '',
      notes: contract.notes ?? '',
      update_reason: '',
    })
    setCreateOpen(true)
  }

  const saveMutation = useMutation({
    mutationFn: () => {
      const payload: Record<string, unknown> = {
        contract_type: form.contract_type,
        base_salary: Number(form.base_salary || 0),
        meal_allowance: Number(form.meal_allowance),
        transport_allowance: Number(form.transport_allowance),
        service_allowance: Number(form.service_allowance),
        attendance_bonus: Number(form.attendance_bonus),
        salary_frequency: editingContract?.salary_frequency ?? 'monthly',
        work_hours_per_week: Number(form.work_hours_per_week || 40),
        start_date: form.start_date,
        end_date: form.end_date || null,
        notes: form.notes.trim() || null,
      }
      if (editingContract) {
        payload.update_reason = form.update_reason.trim()
        return api.put(`contracts/${editingContract.id}`, payload)
      }
      return api.post(`employees/${employeeId}/contracts`, payload)
    },
    onSuccess: () => {
      toast.success(editingContract ? 'Contrato atualizado com sucesso.' : 'Contrato criado com sucesso.')
      const editedId = editingContract?.id
      setCreateOpen(false)
      setEditingContract(null)
      qc.invalidateQueries({ queryKey: ['employee-contracts'] })
      qc.invalidateQueries({ queryKey: ['contracts-global'] })
      qc.invalidateQueries({ queryKey: ['employees', String(employeeId)] })
      if (editedId) {
        qc.invalidateQueries({ queryKey: ['contract-versions', editedId] })
      }
    },
    onError: (e) => toast.error(getApiErrorMessage(e, editingContract ? 'Erro ao atualizar contrato.' : 'Erro ao criar contrato.')),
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
          <Button size="sm" className="gap-1.5" onClick={openCreate}>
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
                    <Badge variant="outline" className="font-mono text-[10px]">
                      v{c.current_version ?? 1}
                    </Badge>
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
                <div className="grid grid-cols-2 sm:grid-cols-4 gap-2 text-[11px] bg-muted/20 rounded-md p-2">
                  <div><span className="text-muted-foreground block">Alimentação</span><span className="font-medium">{fmtMoney(Number(c.meal_allowance || 0), currency)}</span></div>
                  <div><span className="text-muted-foreground block">Transporte</span><span className="font-medium">{fmtMoney(Number(c.transport_allowance || 0), currency)}</span></div>
                  <div><span className="text-muted-foreground block">Atendimento</span><span className="font-medium">{fmtMoney(Number(c.service_allowance || 0), currency)}</span></div>
                  <div><span className="text-muted-foreground block">Bónus Presença</span><span className="font-medium">{fmtMoney(Number(c.attendance_bonus || 0), currency)}</span></div>
                </div>
                {c.notes && <p className="text-xs text-muted-foreground border-t border-border/50 pt-2">{c.notes}</p>}
                <div className="flex flex-wrap items-center gap-2 border-t border-border/50 pt-2">
                  <Button
                    type="button"
                    variant="outline"
                    size="sm"
                    className="h-7 gap-1.5 text-xs"
                    onClick={() => void api.downloadFile(`contracts/${c.id}/contract.pdf`, `contrato-${c.id}.pdf`)}
                  >
                    <FileDown className="h-3.5 w-3.5" />
                    PDF
                  </Button>
                  <Button
                    type="button"
                    variant="outline"
                    size="sm"
                    className="h-7 gap-1.5 text-xs"
                    onClick={() => setHistoryContract(c)}
                  >
                    <History className="h-3.5 w-3.5" />
                    Histórico
                  </Button>
                  {canManage && (
                    <Button
                      type="button"
                      variant="outline"
                      size="sm"
                      className="h-7 gap-1.5 text-xs"
                      onClick={() => openEdit(c)}
                    >
                      <Pencil className="h-3.5 w-3.5" />
                      Editar
                    </Button>
                  )}
                </div>
              </CardContent>
            </Card>
          ))}
        </div>
      )}

      <Dialog open={createOpen} onOpenChange={(open) => { setCreateOpen(open); if (!open) setEditingContract(null) }}>
        <DialogContent className="sm:max-w-lg">
          <DialogHeader>
            <DialogTitle>{editingContract ? 'Atualizar Contrato' : 'Novo Contrato'}</DialogTitle>
            <DialogDescription>
              {editingContract
                ? 'Atualize os dados do contrato e explique obrigatoriamente o motivo da alteração.'
                : 'Registe um novo contrato para este funcionário.'}
            </DialogDescription>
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
            <div className="grid gap-3 sm:grid-cols-2">
              <div className="space-y-1.5">
                <Label>Subsídio de Alimentação ({currency}) *</Label>
                <Input type="number" min="0" step="0.01" required placeholder="0.00" value={form.meal_allowance} onChange={(e) => setForm((p) => ({ ...p, meal_allowance: e.target.value }))} />
              </div>
              <div className="space-y-1.5">
                <Label>Subsídio de Transporte ({currency}) *</Label>
                <Input type="number" min="0" step="0.01" required placeholder="0.00" value={form.transport_allowance} onChange={(e) => setForm((p) => ({ ...p, transport_allowance: e.target.value }))} />
              </div>
              <div className="space-y-1.5">
                <Label>Subsídio de Atendimento ({currency}) *</Label>
                <Input type="number" min="0" step="0.01" required placeholder="0.00" value={form.service_allowance} onChange={(e) => setForm((p) => ({ ...p, service_allowance: e.target.value }))} />
              </div>
              <div className="space-y-1.5">
                <Label>Bónus de Presença ({currency}) *</Label>
                <Input type="number" min="0" step="0.01" required placeholder="0.00" value={form.attendance_bonus} onChange={(e) => setForm((p) => ({ ...p, attendance_bonus: e.target.value }))} />
              </div>
            </div>
            <p className="text-[11px] text-muted-foreground">
              Estes subsídios e bónus de presença são obrigatórios e contabilizados automaticamente na folha de salário.
            </p>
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
            {editingContract && (
              <div className="space-y-1.5">
                <Label>Motivo da Atualização *</Label>
                <Textarea
                  rows={2}
                  placeholder="Explique obrigatoriamente o motivo desta atualização..."
                  value={form.update_reason}
                  onChange={(e) => setForm((p) => ({ ...p, update_reason: e.target.value }))}
                />
                {form.update_reason.trim().length > 0 && form.update_reason.trim().length < 3 && (
                  <p className="text-[11px] text-destructive">O motivo deve ter pelo menos 3 caracteres.</p>
                )}
              </div>
            )}
          </div>
          <DialogFooter>
            <Button type="button" variant="outline" onClick={() => setCreateOpen(false)}>Cancelar</Button>
            <Button
              type="button"
              disabled={
                (!editingContract && !form.base_salary)
                || (Boolean(editingContract) && editingContract?.base_salary != null && form.base_salary === '')
                || form.meal_allowance === ''
                || form.transport_allowance === ''
                || form.service_allowance === ''
                || form.attendance_bonus === ''
                || saveMutation.isPending
              }
              onClick={() => {
                if (
                  form.meal_allowance === ''
                  || form.transport_allowance === ''
                  || form.service_allowance === ''
                  || form.attendance_bonus === ''
                ) {
                  toast.error('Preencha obrigatoriamente os subsídios de alimentação, transporte, atendimento e bónus de presença.')
                  return
                }
                if (editingContract && form.update_reason.trim().length < 3) {
                  toast.error('Explique obrigatoriamente o motivo da atualização (mínimo 3 caracteres).')
                  return
                }
                saveMutation.mutate()
              }}
            >
              {saveMutation.isPending && <Loader2 className="mr-2 h-4 w-4 animate-spin" />}
              {editingContract ? 'Atualizar' : 'Guardar'}
            </Button>
          </DialogFooter>
        </DialogContent>
      </Dialog>

      <ContractHistoryDialog
        contractId={historyContract?.id ?? null}
        employeeId={employeeId}
        open={Boolean(historyContract)}
        canManage={canManage}
        onOpenChange={(open) => {
          if (!open) setHistoryContract(null)
        }}
      />
    </div>
  )
}
