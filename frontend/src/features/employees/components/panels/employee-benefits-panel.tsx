import { useState } from 'react'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { Gift, Loader2, Pencil, Plus, Trash2 } from 'lucide-react'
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
import type { AmountType, Benefit, BenefitType, Paginated } from '@/types'

function fmtMoney(value: number, currency = 'AOA') {
  return `${value.toLocaleString('pt-AO', { minimumFractionDigits: 2, maximumFractionDigits: 2 })} ${currency}`
}

export function EmployeeBenefitsPanel({
  employeeId,
  currency = 'AOA',
  canManage = true,
}: {
  employeeId: number
  currency?: string
  canManage?: boolean
}) {
  const qc = useQueryClient()
  const [dialogOpen, setDialogOpen] = useState(false)
  const [editing, setEditing] = useState<Benefit | null>(null)
  const [form, setForm] = useState({
    name: '',
    benefit_type: 'health_insurance' as BenefitType,
    provider: '',
    amount_type: 'fixed' as AmountType,
    amount: '',
    percentage: '',
    is_taxable: false,
    status: 'active',
    notes: '',
  })

  const query = useQuery({
    queryKey: ['benefits', 'employee', employeeId],
    queryFn: () => api.get<Paginated<Benefit>>('benefits', { employee_id: employeeId, per_page: 100 }),
  })

  const items = query.data?.data ?? []
  const totalFixed = items.reduce((sum, b) => sum + (b.amount_type === 'fixed' ? Number(b.amount || 0) : 0), 0)

  const openCreate = () => {
    setEditing(null)
    setForm({
      name: '',
      benefit_type: 'health_insurance',
      provider: '',
      amount_type: 'fixed',
      amount: '',
      percentage: '',
      is_taxable: false,
      status: 'active',
      notes: '',
    })
    setDialogOpen(true)
  }

  const openEdit = (item: Benefit) => {
    setEditing(item)
    setForm({
      name: item.name,
      benefit_type: item.benefit_type ?? 'health_insurance',
      provider: item.provider ?? '',
      amount_type: item.amount_type ?? 'fixed',
      amount: item.amount_type === 'percentage' ? '' : String(item.amount ?? 0),
      percentage: item.percentage != null ? String(item.percentage) : '',
      is_taxable: Boolean(item.is_taxable),
      status: item.status ?? 'active',
      notes: item.notes ?? '',
    })
    setDialogOpen(true)
  }

  const saveMutation = useMutation({
    mutationFn: () => {
      const payload = {
        employee_id: employeeId,
        name: form.name.trim(),
        benefit_type: form.benefit_type,
        provider: form.provider.trim() || null,
        amount_type: form.amount_type,
        amount: form.amount_type === 'fixed' ? Number(form.amount || 0) : 0,
        percentage: form.amount_type === 'percentage' ? Number(form.percentage || 0) : null,
        is_taxable: form.is_taxable,
        status: form.status,
        notes: form.notes.trim() || null,
      }
      return editing ? api.patch(`benefits/${editing.id}`, payload) : api.post('benefits', payload)
    },
    onSuccess: () => {
      toast.success(editing ? 'Benefício atualizado.' : 'Benefício atribuído ao funcionário.')
      setDialogOpen(false)
      qc.invalidateQueries({ queryKey: ['benefits'] })
    },
    onError: (e) => toast.error(getApiErrorMessage(e, 'Erro ao guardar benefício.')),
  })

  const deleteMutation = useMutation({
    mutationFn: (id: number) => api.delete(`benefits/${id}`),
    onSuccess: () => {
      toast.success('Benefício removido.')
      qc.invalidateQueries({ queryKey: ['benefits'] })
    },
    onError: (e) => toast.error(getApiErrorMessage(e, 'Erro ao remover benefício.')),
  })

  if (query.isLoading) return <LoadingState />
  if (query.isError) return <ErrorState message="Não foi possível carregar os benefícios deste funcionário." onRetry={() => query.refetch()} />

  return (
    <div className="space-y-5">
      <div className="flex flex-wrap items-center justify-between gap-3">
        <div className="grid grid-cols-2 gap-3 flex-1">
          <div className="rounded-lg border border-border bg-muted/20 p-3">
            <p className="text-[11px] uppercase text-muted-foreground">Benefícios Atribuídos</p>
            <p className="text-lg font-bold mt-0.5">{items.length}</p>
          </div>
          <div className="rounded-lg border border-border bg-muted/20 p-3">
            <p className="text-[11px] uppercase text-muted-foreground">Total Fixo</p>
            <p className="text-lg font-bold text-primary mt-0.5">{fmtMoney(totalFixed, currency)}</p>
          </div>
        </div>
        {canManage && (
          <Button size="sm" className="gap-1.5" onClick={openCreate}>
            <Plus className="h-4 w-4" />
            Atribuir Benefício
          </Button>
        )}
      </div>

      {items.length === 0 ? (
        <Card className="border-dashed">
          <CardContent className="py-10 text-center space-y-2">
            <Gift className="mx-auto h-8 w-8 text-muted-foreground/50" />
            <p className="text-sm font-medium">Nenhum benefício atribuído a este funcionário</p>
          </CardContent>
        </Card>
      ) : (
        <div className="space-y-3">
          {items.map((item) => (
            <Card key={item.id}>
              <CardContent className="flex flex-wrap items-center justify-between gap-3 p-4">
                <div className="space-y-1">
                  <div className="flex items-center gap-2">
                    <span className="font-semibold text-sm">{item.name}</span>
                    <Badge variant={item.status === 'active' ? 'default' : 'secondary'} className="text-[11px]">
                      {item.status_label ?? item.status}
                    </Badge>
                    {item.is_taxable && <Badge variant="outline" className="text-[11px]">Tributável</Badge>}
                  </div>
                  <p className="text-xs text-muted-foreground">
                    {item.provider ? `Fornecedor: ${item.provider}` : item.type_label ?? item.benefit_type}
                  </p>
                </div>
                <div className="flex items-center gap-3">
                  <div className="text-right text-xs">
                    <p className="font-semibold text-sm text-primary">
                      {item.amount_type === 'percentage'
                        ? `${item.percentage ?? 0}%`
                        : fmtMoney(Number(item.amount || 0), currency)}
                    </p>
                    <p className="text-muted-foreground">{item.amount_type_label ?? item.amount_type}</p>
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
            <DialogTitle>{editing ? 'Editar Benefício' : 'Atribuir Benefício'}</DialogTitle>
            <DialogDescription>Configure o benefício para este funcionário.</DialogDescription>
          </DialogHeader>
          <div className="space-y-4">
            <div className="grid gap-3 sm:grid-cols-2">
              <div className="space-y-1.5">
                <Label>Nome *</Label>
                <Input value={form.name} onChange={(e) => setForm((p) => ({ ...p, name: e.target.value }))} />
              </div>
              <div className="space-y-1.5">
                <Label>Tipo</Label>
                <Select value={form.benefit_type} onValueChange={(v) => setForm((p) => ({ ...p, benefit_type: v as BenefitType }))}>
                  <SelectTrigger><SelectValue /></SelectTrigger>
                  <SelectContent>
                    <SelectItem value="health_insurance">Seguro de Saúde</SelectItem>
                    <SelectItem value="life_insurance">Seguro de Vida</SelectItem>
                    <SelectItem value="meal_voucher">Cartão Alimentação</SelectItem>
                    <SelectItem value="transport">Transporte</SelectItem>
                    <SelectItem value="housing">Habitação</SelectItem>
                    <SelectItem value="education">Educação</SelectItem>
                    <SelectItem value="other">Outro</SelectItem>
                  </SelectContent>
                </Select>
              </div>
            </div>
            <div className="grid gap-3 sm:grid-cols-3">
              <div className="space-y-1.5">
                <Label>Fornecedor</Label>
                <Input value={form.provider} onChange={(e) => setForm((p) => ({ ...p, provider: e.target.value }))} />
              </div>
              <div className="space-y-1.5">
                <Label>Cálculo</Label>
                <Select value={form.amount_type} onValueChange={(v) => setForm((p) => ({ ...p, amount_type: v as AmountType }))}>
                  <SelectTrigger><SelectValue /></SelectTrigger>
                  <SelectContent>
                    <SelectItem value="fixed">Valor Fixo</SelectItem>
                    <SelectItem value="percentage">Percentagem (%)</SelectItem>
                  </SelectContent>
                </Select>
              </div>
              {form.amount_type === 'fixed' ? (
                <div className="space-y-1.5">
                  <Label>Valor ({currency})</Label>
                  <Input type="number" min="0" step="0.01" value={form.amount} onChange={(e) => setForm((p) => ({ ...p, amount: e.target.value }))} />
                </div>
              ) : (
                <div className="space-y-1.5">
                  <Label>Percentagem (%)</Label>
                  <Input type="number" min="0" max="100" step="0.01" value={form.percentage} onChange={(e) => setForm((p) => ({ ...p, percentage: e.target.value }))} />
                </div>
              )}
            </div>
            <label className="flex items-center gap-2 text-sm cursor-pointer">
              <Switch
                checked={form.is_taxable}
                onCheckedChange={(checked) => setForm((p) => ({ ...p, is_taxable: checked }))}
              />
              Tributável (INSS/IRT)
            </label>
            <div className="space-y-1.5">
              <Label>Observações</Label>
              <Textarea rows={2} value={form.notes} onChange={(e) => setForm((p) => ({ ...p, notes: e.target.value }))} />
            </div>
          </div>
          <DialogFooter>
            <Button type="button" variant="outline" onClick={() => setDialogOpen(false)}>Cancelar</Button>
            <Button type="button" disabled={!form.name.trim() || saveMutation.isPending} onClick={() => saveMutation.mutate()}>
              {saveMutation.isPending && <Loader2 className="mr-2 h-4 w-4 animate-spin" />}
              Guardar
            </Button>
          </DialogFooter>
        </DialogContent>
      </Dialog>
    </div>
  )
}
