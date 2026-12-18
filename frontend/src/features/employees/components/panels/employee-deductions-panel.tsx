import { useState } from 'react'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { Ban, Loader2, Plus, Receipt, Trash2 } from 'lucide-react'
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
import { Switch } from '@/components/ui/switch'
import { Textarea } from '@/components/ui/textarea'
import { ErrorState, LoadingState } from '@/components/shared/page-header'
import { DeductionDocumentActions } from '@/features/deductions/deduction-document-actions'
import {
  areInstallmentsValid,
  buildEvenInstallmentRows,
  DeductionInstallmentsList,
  DeductionInstallmentsPlanner,
  type InstallmentDraftRow,
} from '@/features/deductions/deduction-installments-planner'
import type { Deduction, DeductionType, Paginated } from '@/types'

export type DeductionPanelType = 'advance' | 'fine' | 'debit' | 'others'

const categoryTitles: Record<DeductionPanelType, string> = {
  advance: 'Vales / Adiantamentos',
  fine: 'Multas',
  debit: 'Débitos',
  others: 'Outros Descontos',
}

function fmtMoney(value: number, currency = 'AOA') {
  return `${value.toLocaleString('pt-AO', { minimumFractionDigits: 2, maximumFractionDigits: 2 })} ${currency}`
}

export function EmployeeDeductionsPanel({
  employeeId,
  fixedType,
  currency = 'AOA',
  canManage = true,
}: {
  employeeId: number
  fixedType: DeductionPanelType
  currency?: string
  canManage?: boolean
}) {
  const qc = useQueryClient()
  const currentMonth = new Date().toISOString().slice(0, 7)
  const [createOpen, setCreateOpen] = useState(false)
  const [actionDialog, setActionDialog] = useState<{ mode: 'cancel' | 'delete'; deduction: Deduction } | null>(null)
  const [actionReason, setActionReason] = useState('')
  const [form, setForm] = useState({
    name: '',
    deduction_type: (fixedType === 'others' ? 'loan' : fixedType) as DeductionType,
    amount_type: 'fixed' as 'fixed' | 'percentage',
    amount: '',
    percentage: '',
    total_amount: '',
    installment_count: '',
    start_period: currentMonth,
    is_recurring: false,
    description: '',
  })
  const [installmentRows, setInstallmentRows] = useState<InstallmentDraftRow[]>([])

  const query = useQuery({
    queryKey: ['deductions', 'employee', employeeId, fixedType],
    queryFn: () =>
      api.get<Paginated<Deduction>>('deductions', {
        employee_id: employeeId,
        ...(fixedType === 'others' ? {} : { deduction_type: fixedType }),
        per_page: 100,
      }),
  })

  const allItems = query.data?.data ?? []
  const items = fixedType === 'others'
    ? allItems.filter((d) => !['advance', 'fine', 'debit'].includes(d.deduction_type))
    : allItems

  const totalConfigured = items.reduce((sum, d) => sum + Number(d.total_amount ?? d.amount ?? 0), 0)
  const totalPaid = items.reduce((sum, d) => sum + Number(d.paid_amount ?? 0), 0)
  const totalRemaining = Math.max(0, totalConfigured - totalPaid)

  const syncInstallmentGrid = (totalVal: string, countVal: string, startPeriodVal: string) => {
    const total = Number(totalVal)
    const count = Number(countVal)
    if (Number.isFinite(total) && total > 0 && Number.isInteger(count) && count >= 1 && count <= 60) {
      setInstallmentRows(
        buildEvenInstallmentRows(count, /^\d{4}-\d{2}$/.test(startPeriodVal) ? startPeriodVal : currentMonth),
      )
    } else if (!totalVal && !countVal) {
      setInstallmentRows([])
    }
  }

  const openCreate = () => {
    setForm({
      name: '',
      deduction_type: (fixedType === 'others' ? 'loan' : fixedType) as DeductionType,
      amount_type: 'fixed',
      amount: '',
      percentage: '',
      total_amount: '',
      installment_count: '',
      start_period: currentMonth,
      is_recurring: false,
      description: '',
    })
    setInstallmentRows([])
    setCreateOpen(true)
  }

  const saveMutation = useMutation({
    mutationFn: () => {
      const total = Number(form.total_amount)
      const count = Number(form.installment_count)
      const hasInstallments = form.amount_type === 'fixed' && Number.isFinite(total) && total > 0 && Number.isInteger(count) && count > 0

      return api.post<Deduction>('deductions', {
        employee_id: employeeId,
        name: form.name.trim(),
        deduction_type: form.deduction_type,
        amount_type: form.amount_type,
        amount: form.amount_type === 'fixed'
          ? (hasInstallments ? Math.round((total / count) * 100) / 100 : Number(form.amount))
          : 0,
        percentage: form.amount_type === 'percentage' ? Number(form.percentage) : null,
        total_amount: hasInstallments ? total : null,
        installment_count: hasInstallments ? count : null,
        starts_at: form.start_period ? `${form.start_period}-01` : null,
        is_recurring: form.is_recurring,
        description: form.description.trim() || null,
        ...(hasInstallments && installmentRows.length > 0 ? { installments: installmentRows } : {}),
      })
    },
    onSuccess: () => {
      toast.success('Desconto configurado com sucesso.')
      setCreateOpen(false)
      qc.invalidateQueries({ queryKey: ['deductions'] })
      qc.invalidateQueries({ queryKey: ['employees', employeeId, 'payroll-settings'] })
    },
    onError: (e) => toast.error(getApiErrorMessage(e, 'Erro ao configurar desconto.')),
  })

  const actionMutation = useMutation({
    mutationFn: ({ mode, id, reason }: { mode: 'cancel' | 'delete'; id: number; reason: string }) =>
      mode === 'cancel' ? api.post(`deductions/${id}/cancel`, { reason }) : api.delete(`deductions/${id}`, { reason }),
    onSuccess: (_res, vars) => {
      toast.success(vars.mode === 'cancel' ? 'Desconto cancelado.' : 'Desconto eliminado.')
      setActionDialog(null)
      setActionReason('')
      qc.invalidateQueries({ queryKey: ['deductions'] })
    },
    onError: (e) => toast.error(getApiErrorMessage(e, 'Erro ao processar ação.')),
  })

  const totalAmountValue = Number(form.total_amount)
  const installmentCountValue = Number(form.installment_count)
  const hasInstallmentPlanner = form.amount_type === 'fixed' && totalAmountValue > 0 && installmentCountValue > 0 && installmentRows.length > 0
  const invalidInstallments = hasInstallmentPlanner && !areInstallmentsValid(installmentRows, totalAmountValue)

  if (query.isLoading) return <LoadingState />
  if (query.isError) return <ErrorState message="Não foi possível carregar os descontos deste funcionário." onRetry={() => query.refetch()} />

  return (
    <div className="space-y-5">
      <div className="flex flex-wrap items-center justify-between gap-3">
        <div className="grid grid-cols-3 gap-3 flex-1">
          <div className="rounded-lg border border-border bg-muted/20 p-3">
            <p className="text-[11px] uppercase text-muted-foreground">Total ({categoryTitles[fixedType]})</p>
            <p className="text-base font-bold mt-0.5">{fmtMoney(totalConfigured, currency)}</p>
          </div>
          <div className="rounded-lg border border-border bg-muted/20 p-3">
            <p className="text-[11px] uppercase text-muted-foreground">Liquidado</p>
            <p className="text-base font-bold text-emerald-600 mt-0.5">{fmtMoney(totalPaid, currency)}</p>
          </div>
          <div className="rounded-lg border border-border bg-muted/20 p-3">
            <p className="text-[11px] uppercase text-muted-foreground">Em Aberto</p>
            <p className="text-base font-bold text-rose-600 mt-0.5">{fmtMoney(totalRemaining, currency)}</p>
          </div>
        </div>
        {canManage && (
          <Button size="sm" className="gap-1.5" onClick={openCreate}>
            <Plus className="h-4 w-4" />
            Configurar Desconto
          </Button>
        )}
      </div>

      {items.length === 0 ? (
        <Card className="border-dashed">
          <CardContent className="py-10 text-center space-y-2">
            <Receipt className="mx-auto h-8 w-8 text-muted-foreground/50" />
            <p className="text-sm font-medium">Nenhum registo em {categoryTitles[fixedType]}</p>
            <p className="text-xs text-muted-foreground">Clique em &quot;Configurar Desconto&quot; para adicionar um lançamento para este funcionário.</p>
          </CardContent>
        </Card>
      ) : (
        <div className="space-y-3">
          {items.map((d) => {
            const total = Number(d.total_amount ?? d.amount ?? 0)
            const paid = Number(d.paid_amount ?? 0)
            const canDelete = d.status !== 'cancelled' && paid <= 0

            return (
              <Card key={d.id}>
                <CardContent className="p-4 space-y-3">
                  <div className="flex flex-wrap items-start justify-between gap-3">
                    <div className="space-y-1">
                      <div className="flex flex-wrap items-center gap-2">
                        <span className="font-semibold text-sm">{d.name}</span>
                        <Badge variant={d.status === 'active' ? 'default' : 'secondary'} className="text-[11px]">
                          {d.status}
                        </Badge>
                        {d.is_recurring && <Badge variant="outline" className="text-[11px]">Recorrente</Badge>}
                      </div>
                      <p className="text-xs text-muted-foreground">
                        {d.start_period ? `Início: ${d.start_period}` : 'Imediato'}
                        {d.installment_count ? ` · ${d.installment_count} prestações` : ''}
                      </p>
                      {d.notes && <p className="text-xs text-muted-foreground">{d.notes}</p>}
                    </div>
                    <div className="text-right">
                      <p className="text-base font-bold text-rose-600">{fmtMoney(total, currency)}</p>
                      <p className="text-[11px] text-muted-foreground">Pago: {fmtMoney(paid, currency)}</p>
                    </div>
                  </div>

                  {d.installments && d.installments.length > 0 && (
                    <DeductionInstallmentsList installments={d.installments} />
                  )}

                  <div className="flex flex-wrap items-center justify-between gap-2 border-t border-border/60 pt-2">
                    <DeductionDocumentActions deduction={d} />
                    {canManage && d.status !== 'cancelled' && (
                      <div className="flex items-center gap-1.5">
                        <Button
                          type="button"
                          variant="outline"
                          size="sm"
                          className="h-7 text-xs gap-1"
                          onClick={() => {
                            setActionReason('')
                            setActionDialog({ mode: 'cancel', deduction: d })
                          }}
                        >
                          <Ban className="h-3 w-3" />
                          Cancelar
                        </Button>
                        {canDelete && (
                          <Button
                            type="button"
                            variant="ghost"
                            size="sm"
                            className="h-7 text-xs text-destructive gap-1"
                            onClick={() => {
                              setActionReason('')
                              setActionDialog({ mode: 'delete', deduction: d })
                            }}
                          >
                            <Trash2 className="h-3 w-3" />
                            Eliminar
                          </Button>
                        )}
                      </div>
                    )}
                  </div>
                </CardContent>
              </Card>
            )
          })}
        </div>
      )}

      <Dialog open={createOpen} onOpenChange={setCreateOpen}>
        <DialogContent className="max-h-[90vh] overflow-y-auto sm:max-w-xl">
          <DialogHeader>
            <DialogTitle>Configurar {categoryTitles[fixedType]}</DialogTitle>
            <DialogDescription>Configure o desconto e, se aplicável, o plano de prestações para este funcionário.</DialogDescription>
          </DialogHeader>
          <div className="space-y-4">
            <div className="grid gap-3 sm:grid-cols-2">
              <div className="space-y-1.5">
                <Label>Designação *</Label>
                <Input
                  placeholder="Ex: Vale salarial, Multa atraso..."
                  value={form.name}
                  onChange={(e) => setForm((p) => ({ ...p, name: e.target.value }))}
                />
              </div>
              {fixedType === 'others' && (
                <div className="space-y-1.5">
                  <Label>Tipo</Label>
                  <Select
                    value={form.deduction_type}
                    onValueChange={(v) => setForm((p) => ({ ...p, deduction_type: v as DeductionType }))}
                  >
                    <SelectTrigger><SelectValue /></SelectTrigger>
                    <SelectContent>
                      <SelectItem value="loan">Empréstimo</SelectItem>
                      <SelectItem value="damage">Dano / Reparação</SelectItem>
                      <SelectItem value="other">Outro</SelectItem>
                    </SelectContent>
                  </Select>
                </div>
              )}
            </div>

            <div className="grid gap-3 sm:grid-cols-3">
              <div className="space-y-1.5">
                <Label>Cálculo</Label>
                <Select
                  value={form.amount_type}
                  onValueChange={(v) => setForm((p) => ({ ...p, amount_type: v as 'fixed' | 'percentage' }))}
                >
                  <SelectTrigger><SelectValue /></SelectTrigger>
                  <SelectContent>
                    <SelectItem value="fixed">Valor Fixo</SelectItem>
                    <SelectItem value="percentage">Percentagem (%)</SelectItem>
                  </SelectContent>
                </Select>
              </div>
              {form.amount_type === 'fixed' ? (
                <div className="space-y-1.5">
                  <Label>Valor Parcela / Único ({currency})</Label>
                  <Input
                    type="number"
                    min="0"
                    step="0.01"
                    value={form.amount}
                    disabled={Boolean(form.total_amount && form.installment_count)}
                    onChange={(e) => setForm((p) => ({ ...p, amount: e.target.value }))}
                  />
                </div>
              ) : (
                <div className="space-y-1.5">
                  <Label>Percentagem (%)</Label>
                  <Input
                    type="number"
                    min="0"
                    max="100"
                    step="0.01"
                    value={form.percentage}
                    onChange={(e) => setForm((p) => ({ ...p, percentage: e.target.value }))}
                  />
                </div>
              )}
              <div className="space-y-1.5">
                <Label>Mês de Início</Label>
                <Input
                  type="month"
                  value={form.start_period}
                  onChange={(e) => {
                    const val = e.target.value
                    setForm((p) => ({ ...p, start_period: val }))
                    syncInstallmentGrid(form.total_amount, form.installment_count, val)
                  }}
                />
              </div>
            </div>

            {form.amount_type === 'fixed' && (
              <div className="grid gap-3 sm:grid-cols-2 rounded-lg border border-border p-3 bg-muted/20">
                <div className="space-y-1.5">
                  <Label className="text-xs">Valor Total Parcelado (opcional)</Label>
                  <Input
                    type="number"
                    min="0"
                    step="0.01"
                    placeholder="Ex: 100000"
                    value={form.total_amount}
                    onChange={(e) => {
                      const val = e.target.value
                      setForm((p) => ({ ...p, total_amount: val }))
                      syncInstallmentGrid(val, form.installment_count, form.start_period)
                    }}
                  />
                </div>
                <div className="space-y-1.5">
                  <Label className="text-xs">Nº de Prestações</Label>
                  <Input
                    type="number"
                    min="1"
                    max="60"
                    placeholder="Ex: 4"
                    value={form.installment_count}
                    onChange={(e) => {
                      const val = e.target.value
                      setForm((p) => ({ ...p, installment_count: val }))
                      syncInstallmentGrid(form.total_amount, val, form.start_period)
                    }}
                  />
                </div>
              </div>
            )}

            {hasInstallmentPlanner && (
              <DeductionInstallmentsPlanner
                totalAmount={totalAmountValue}
                rows={installmentRows}
                onChange={setInstallmentRows}
              />
            )}

            <label className="flex items-center gap-2 text-sm cursor-pointer">
              <Switch
                checked={form.is_recurring}
                onCheckedChange={(checked) => setForm((p) => ({ ...p, is_recurring: checked }))}
              />
              Desconto recorrente mensalmente
            </label>

            <div className="space-y-1.5">
              <Label>Descrição / Motivo</Label>
              <Textarea
                rows={2}
                value={form.description}
                onChange={(e) => setForm((p) => ({ ...p, description: e.target.value }))}
              />
            </div>
          </div>
          <DialogFooter>
            <Button type="button" variant="outline" onClick={() => setCreateOpen(false)}>Cancelar</Button>
            <Button
              type="button"
              disabled={!form.name.trim() || invalidInstallments || saveMutation.isPending}
              onClick={() => saveMutation.mutate()}
            >
              {saveMutation.isPending && <Loader2 className="mr-2 h-4 w-4 animate-spin" />}
              Guardar
            </Button>
          </DialogFooter>
        </DialogContent>
      </Dialog>

      <Dialog open={actionDialog !== null} onOpenChange={(open) => { if (!open) setActionDialog(null) }}>
        <DialogContent>
          <DialogHeader>
            <DialogTitle>{actionDialog?.mode === 'cancel' ? 'Cancelar Desconto' : 'Eliminar Desconto'}</DialogTitle>
            <DialogDescription>Informe o motivo da operação (mínimo 3 caracteres).</DialogDescription>
          </DialogHeader>
          <Textarea
            rows={3}
            value={actionReason}
            onChange={(e) => setActionReason(e.target.value)}
            placeholder="Motivo..."
          />
          <DialogFooter>
            <Button type="button" variant="outline" onClick={() => setActionDialog(null)}>Cancelar</Button>
            <Button
              type="button"
              variant="destructive"
              disabled={actionReason.trim().length < 3 || actionMutation.isPending || !actionDialog}
              onClick={() => {
                if (!actionDialog) return
                actionMutation.mutate({
                  mode: actionDialog.mode,
                  id: actionDialog.deduction.id,
                  reason: actionReason.trim(),
                })
              }}
            >
              Confirmar
            </Button>
          </DialogFooter>
        </DialogContent>
      </Dialog>
    </div>
  )
}
