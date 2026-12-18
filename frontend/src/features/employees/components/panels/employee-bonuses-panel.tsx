import { useState } from 'react'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { Award, CheckCircle2, Loader2, Pencil, Plus, Trash2 } from 'lucide-react'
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
import type { EmployeeBonus, Paginated } from '@/types'

const bonusTypeLabels: Record<'performance' | 'caminha_juntos' | 'other', string> = {
  performance: 'Bónus de Desempenho',
  caminha_juntos: 'Bónus Caminha Juntos',
  other: 'Outros Bónus',
}

function fmtMoney(value: number, currency = 'AOA') {
  return `${value.toLocaleString('pt-AO', { minimumFractionDigits: 2, maximumFractionDigits: 2 })} ${currency}`
}

export function EmployeeBonusesPanel({
  employeeId,
  bonusType,
  currency = 'AOA',
  canManage = true,
}: {
  employeeId: number
  bonusType: 'performance' | 'caminha_juntos' | 'other'
  currency?: string
  canManage?: boolean
}) {
  const qc = useQueryClient()
  const currentMonth = new Date().toISOString().slice(0, 7)
  const [dialogOpen, setDialogOpen] = useState(false)
  const [editing, setEditing] = useState<EmployeeBonus | null>(null)
  const [form, setForm] = useState({
    name: '',
    amount_type: 'fixed' as 'fixed' | 'percentage',
    amount: '',
    percentage: '',
    reference_month: currentMonth,
    effective_date: new Date().toISOString().slice(0, 10),
    is_recurring: false,
    is_taxable: true,
    status: 'active',
    notes: '',
  })

  const query = useQuery({
    queryKey: ['bonuses', 'employee', employeeId, bonusType],
    queryFn: () =>
      api.get<Paginated<EmployeeBonus>>('bonuses', {
        employee_id: employeeId,
        bonus_type: bonusType,
        per_page: 100,
      }),
  })

  const items = query.data?.data ?? []
  const activeCount = items.filter((b) => b.status === 'active').length
  const totalFixed = items.reduce((sum, b) => sum + (b.amount_type === 'fixed' ? Number(b.amount || 0) : 0), 0)

  const openCreate = () => {
    setEditing(null)
    setForm({
      name: '',
      amount_type: 'fixed',
      amount: '',
      percentage: '',
      reference_month: currentMonth,
      effective_date: new Date().toISOString().slice(0, 10),
      is_recurring: false,
      is_taxable: true,
      status: 'active',
      notes: '',
    })
    setDialogOpen(true)
  }

  const openEdit = (item: EmployeeBonus) => {
    setEditing(item)
    setForm({
      name: item.name,
      amount_type: item.amount_type ?? 'fixed',
      amount: item.amount_type === 'percentage' ? '' : String(item.amount),
      percentage: item.percentage != null ? String(item.percentage) : '',
      reference_month: item.reference_month ?? currentMonth,
      effective_date: item.effective_date ?? new Date().toISOString().slice(0, 10),
      is_recurring: item.is_recurring,
      is_taxable: item.is_taxable,
      status: item.status,
      notes: item.notes ?? '',
    })
    setDialogOpen(true)
  }

  const saveMutation = useMutation({
    mutationFn: () => {
      const payload = {
        employee_id: employeeId,
        bonus_type: bonusType,
        name: form.name.trim(),
        amount_type: form.amount_type,
        amount: form.amount_type === 'fixed' ? Number(form.amount) : 0,
        percentage: form.amount_type === 'percentage' ? Number(form.percentage) : null,
        reference_month: form.is_recurring ? null : (form.reference_month || null),
        effective_date: form.effective_date || null,
        is_recurring: form.is_recurring,
        is_taxable: form.is_taxable,
        status: form.status,
        notes: form.notes.trim() || null,
      }
      return editing ? api.put(`bonuses/${editing.id}`, payload) : api.post('bonuses', payload)
    },
    onSuccess: () => {
      toast.success(editing ? 'Bónus atualizado com sucesso.' : 'Bónus configurado com sucesso.')
      setDialogOpen(false)
      qc.invalidateQueries({ queryKey: ['bonuses'] })
    },
    onError: (e) => toast.error(getApiErrorMessage(e, 'Erro ao guardar bónus.')),
  })

  const deleteMutation = useMutation({
    mutationFn: (id: number) => api.delete(`bonuses/${id}`),
    onSuccess: () => {
      toast.success('Bónus removido.')
      qc.invalidateQueries({ queryKey: ['bonuses'] })
    },
    onError: (e) => toast.error(getApiErrorMessage(e, 'Erro ao remover bónus.')),
  })

  if (query.isLoading) return <LoadingState />
  if (query.isError) return <ErrorState message="Não foi possível carregar os bónus deste funcionário." onRetry={() => query.refetch()} />

  return (
    <div className="space-y-5">
      <div className="flex flex-wrap items-center justify-between gap-3">
        <div className="grid grid-cols-2 sm:grid-cols-3 gap-3 flex-1">
          <div className="rounded-lg border border-border bg-muted/20 p-3">
            <p className="text-[11px] uppercase text-muted-foreground">Registos ({bonusTypeLabels[bonusType]})</p>
            <p className="text-lg font-bold mt-0.5">{items.length}</p>
          </div>
          <div className="rounded-lg border border-border bg-muted/20 p-3">
            <p className="text-[11px] uppercase text-muted-foreground">Ativos</p>
            <p className="text-lg font-bold text-emerald-600 mt-0.5">{activeCount}</p>
          </div>
          <div className="rounded-lg border border-border bg-muted/20 p-3 col-span-2 sm:col-span-1">
            <p className="text-[11px] uppercase text-muted-foreground">Total Fixo</p>
            <p className="text-lg font-bold text-primary mt-0.5">{fmtMoney(totalFixed, currency)}</p>
          </div>
        </div>
        {canManage && (
          <Button size="sm" className="gap-1.5" onClick={openCreate}>
            <Plus className="h-4 w-4" />
            Configurar Bónus
          </Button>
        )}
      </div>

      {items.length === 0 ? (
        <Card className="border-dashed">
          <CardContent className="py-10 text-center space-y-2">
            <Award className="mx-auto h-8 w-8 text-muted-foreground/50" />
            <p className="text-sm font-medium">Nenhum {bonusTypeLabels[bonusType].toLowerCase()} configurado para este funcionário</p>
            <p className="text-xs text-muted-foreground">Use o botão acima para adicionar uma nova configuração de bónus.</p>
          </CardContent>
        </Card>
      ) : (
        <div className="space-y-3">
          {items.map((item) => (
            <Card key={item.id}>
              <CardContent className="flex flex-wrap items-center justify-between gap-4 p-4">
                <div className="space-y-1">
                  <div className="flex flex-wrap items-center gap-2">
                    <span className="font-semibold text-sm">{item.name}</span>
                    <Badge variant={item.status === 'active' ? 'default' : 'secondary'} className="text-[11px]">
                      {item.status === 'active' ? (
                        <span className="inline-flex items-center gap-1"><CheckCircle2 className="h-3 w-3" />Ativo</span>
                      ) : item.status}
                    </Badge>
                    {item.is_recurring && <Badge variant="outline" className="text-[11px]">Recorrente</Badge>}
                    {item.is_taxable && <Badge variant="outline" className="text-[11px]">Tributável</Badge>}
                  </div>
                  <p className="text-xs text-muted-foreground">
                    {item.is_recurring
                      ? 'Aplicado em todos os processamentos ativos'
                      : `Mês de referência: ${item.reference_month || item.effective_date || '—'}`}
                  </p>
                  {item.notes && <p className="text-xs text-muted-foreground">{item.notes}</p>}
                </div>

                <div className="flex items-center gap-3">
                  <div className="text-right">
                    <p className="text-base font-bold text-primary">
                      {item.amount_type === 'percentage'
                        ? `${item.percentage ?? 0}%`
                        : fmtMoney(Number(item.amount || 0), currency)}
                    </p>
                    <p className="text-[11px] text-muted-foreground">
                      {item.amount_type === 'percentage' ? 'Sobre salário base' : 'Valor fixo'}
                    </p>
                  </div>
                  {canManage && (
                    <div className="flex items-center gap-1">
                      <Button type="button" variant="ghost" size="icon-sm" onClick={() => openEdit(item)}>
                        <Pencil className="h-4 w-4" />
                      </Button>
                      <Button
                        type="button"
                        variant="ghost"
                        size="icon-sm"
                        disabled={deleteMutation.isPending}
                        onClick={() => deleteMutation.mutate(item.id)}
                      >
                        <Trash2 className="h-4 w-4 text-destructive" />
                      </Button>
                    </div>
                  )}
                </div>
              </CardContent>
            </Card>
          ))}
        </div>
      )}

      <Dialog open={dialogOpen} onOpenChange={setDialogOpen}>
        <DialogContent className="sm:max-w-lg">
          <DialogHeader>
            <DialogTitle>{editing ? 'Editar Configuração de Bónus' : `Configurar ${bonusTypeLabels[bonusType]}`}</DialogTitle>
            <DialogDescription>Defina os parâmetros do bónus exclusivamente para este funcionário.</DialogDescription>
          </DialogHeader>
          <div className="space-y-4">
            <div className="space-y-1.5">
              <Label>Designação *</Label>
              <Input
                placeholder="Ex: Bónus de Produtividade"
                value={form.name}
                onChange={(e) => setForm((p) => ({ ...p, name: e.target.value }))}
              />
            </div>

            <div className="grid gap-3 sm:grid-cols-2">
              <div className="space-y-1.5">
                <Label>Tipo de Cálculo</Label>
                <Select
                  value={form.amount_type}
                  onValueChange={(v) => setForm((p) => ({ ...p, amount_type: v as 'fixed' | 'percentage' }))}
                >
                  <SelectTrigger><SelectValue /></SelectTrigger>
                  <SelectContent>
                    <SelectItem value="fixed">Valor Fixo ({currency})</SelectItem>
                    <SelectItem value="percentage">Percentagem (%)</SelectItem>
                  </SelectContent>
                </Select>
              </div>
              {form.amount_type === 'fixed' ? (
                <div className="space-y-1.5">
                  <Label>Valor ({currency}) *</Label>
                  <Input
                    type="number"
                    min="0"
                    step="0.01"
                    value={form.amount}
                    onChange={(e) => setForm((p) => ({ ...p, amount: e.target.value }))}
                  />
                </div>
              ) : (
                <div className="space-y-1.5">
                  <Label>Percentagem (%) *</Label>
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
            </div>

            <div className="grid gap-3 sm:grid-cols-2">
              <div className="space-y-1.5">
                <Label>Mês de Referência</Label>
                <Input
                  type="month"
                  value={form.reference_month}
                  disabled={form.is_recurring}
                  onChange={(e) => setForm((p) => ({ ...p, reference_month: e.target.value }))}
                />
              </div>
              <div className="space-y-1.5">
                <Label>Estado</Label>
                <Select value={form.status} onValueChange={(v) => setForm((p) => ({ ...p, status: v }))}>
                  <SelectTrigger><SelectValue /></SelectTrigger>
                  <SelectContent>
                    <SelectItem value="active">Ativo</SelectItem>
                    <SelectItem value="inactive">Inativo</SelectItem>
                  </SelectContent>
                </Select>
              </div>
            </div>

            <div className="flex flex-wrap gap-6 pt-1">
              <label className="flex items-center gap-2 text-sm cursor-pointer">
                <Switch
                  checked={form.is_recurring}
                  onCheckedChange={(checked) => setForm((p) => ({ ...p, is_recurring: checked }))}
                />
                Recorrente mensalmente
              </label>
              <label className="flex items-center gap-2 text-sm cursor-pointer">
                <Switch
                  checked={form.is_taxable}
                  onCheckedChange={(checked) => setForm((p) => ({ ...p, is_taxable: checked }))}
                />
                Tributável (INSS/IRT)
              </label>
            </div>

            <div className="space-y-1.5">
              <Label>Observações</Label>
              <Textarea
                rows={2}
                value={form.notes}
                onChange={(e) => setForm((p) => ({ ...p, notes: e.target.value }))}
              />
            </div>
          </div>
          <DialogFooter>
            <Button type="button" variant="outline" onClick={() => setDialogOpen(false)}>Cancelar</Button>
            <Button
              type="button"
              disabled={!form.name.trim() || saveMutation.isPending}
              onClick={() => saveMutation.mutate()}
            >
              {saveMutation.isPending && <Loader2 className="mr-2 h-4 w-4 animate-spin" />}
              Guardar
            </Button>
          </DialogFooter>
        </DialogContent>
      </Dialog>
    </div>
  )
}
