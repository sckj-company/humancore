import { useEffect, useState } from 'react'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { CheckCircle2, Clock, Loader2, Plus, Save, SlidersHorizontal, Trash2, User } from 'lucide-react'
import { toast } from 'sonner'
import { api, getApiErrorMessage } from '@/lib/api'
import { Badge } from '@/components/ui/badge'
import { Button } from '@/components/ui/button'
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card'
import { Checkbox } from '@/components/ui/checkbox'
import { Input } from '@/components/ui/input'
import { Label } from '@/components/ui/label'
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select'
import { Sheet, SheetContent, SheetDescription, SheetHeader, SheetTitle } from '@/components/ui/sheet'
import { Textarea } from '@/components/ui/textarea'
import { ErrorState, LoadingState } from '@/components/shared/page-header'

type AllowancePeriod = 'daily' | 'weekly' | 'fixed'

export interface OtherAllowanceItem {
  name: string
  amount: number
  inss_applicable?: boolean
  irt_applicable?: boolean
}

export interface SalaryConfigurationRecord {
  id: number
  employee_id: number
  title: string | null
  base_salary: number
  overtime_hourly_rate: number | null
  meal_allowance: number
  meal_allowance_period: AllowancePeriod
  transport_allowance: number
  transport_allowance_period: AllowancePeriod
  housing_allowance: number
  function_allowance: number
  vacation_allowance: number
  christmas_allowance: number
  family_allowance: number
  additional_allowance: number
  bonus_allowance: number
  other_allowances: OtherAllowanceItem[]
  notes: string | null
  is_active: boolean
  created_by: { id: number; name: string; email: string } | null
  created_at: string | null
  updated_at: string | null
}

export interface SalaryConfigurationsResponse {
  configurations: SalaryConfigurationRecord[]
  latest: SalaryConfigurationRecord | null
  contract_base_salary: number | null
}

interface OtherAllowanceDraft {
  name: string
  amount: string
  inss_applicable: boolean
  irt_applicable: boolean
}

interface SalaryConfigFormState {
  title: string
  base_salary: string
  overtime_hourly_rate: string
  meal_allowance: string
  meal_allowance_period: AllowancePeriod
  transport_allowance: string
  transport_allowance_period: AllowancePeriod
  housing_allowance: string
  function_allowance: string
  vacation_allowance: string
  christmas_allowance: string
  family_allowance: string
  additional_allowance: string
  bonus_allowance: string
  other_allowances: OtherAllowanceDraft[]
  notes: string
}

const emptyFormState = (baseSalaryFallback = ''): SalaryConfigFormState => ({
  title: '',
  base_salary: baseSalaryFallback,
  overtime_hourly_rate: '',
  meal_allowance: '0',
  meal_allowance_period: 'daily',
  transport_allowance: '0',
  transport_allowance_period: 'daily',
  housing_allowance: '0',
  function_allowance: '0',
  vacation_allowance: '0',
  christmas_allowance: '0',
  family_allowance: '0',
  additional_allowance: '0',
  bonus_allowance: '0',
  other_allowances: [],
  notes: '',
})

const periodLabel: Record<AllowancePeriod, string> = {
  daily: 'Diário',
  weekly: 'Semanal',
  fixed: 'Fixo / Folha',
}

function fmtMoney(value: number, currency = 'AOA') {
  return `${value.toLocaleString('pt-AO', { minimumFractionDigits: 2, maximumFractionDigits: 2 })} ${currency}`
}

export function EmployeeSalaryConfigSheet({
  employeeId,
  employeeName,
  currency = 'AOA',
  open,
  onOpenChange,
  canManage,
}: {
  employeeId: number
  employeeName: string
  currency?: string
  open: boolean
  onOpenChange: (open: boolean) => void
  canManage: boolean
}) {
  const queryClient = useQueryClient()
  const [showCreateForm, setShowCreateForm] = useState(false)
  const [form, setForm] = useState<SalaryConfigFormState>(() => emptyFormState())

  const query = useQuery({
    queryKey: ['employees', employeeId, 'salary-configurations'],
    queryFn: () => api.get<SalaryConfigurationsResponse>(`employees/${employeeId}/salary-configurations`),
    enabled: open && Boolean(employeeId),
  })

  const prefillFromLatest = (latest: SalaryConfigurationRecord | null, contractBase: number | null) => {
    if (!latest) {
      setForm(emptyFormState(contractBase != null ? String(contractBase) : ''))
      return
    }
    setForm({
      title: '',
      base_salary: String(latest.base_salary ?? 0),
      overtime_hourly_rate: latest.overtime_hourly_rate != null ? String(latest.overtime_hourly_rate) : '',
      meal_allowance: String(latest.meal_allowance ?? 0),
      meal_allowance_period: latest.meal_allowance_period ?? 'daily',
      transport_allowance: String(latest.transport_allowance ?? 0),
      transport_allowance_period: latest.transport_allowance_period ?? 'daily',
      housing_allowance: String(latest.housing_allowance ?? 0),
      function_allowance: String(latest.function_allowance ?? 0),
      vacation_allowance: String(latest.vacation_allowance ?? 0),
      christmas_allowance: String(latest.christmas_allowance ?? 0),
      family_allowance: String(latest.family_allowance ?? 0),
      additional_allowance: String(latest.additional_allowance ?? 0),
      bonus_allowance: String(latest.bonus_allowance ?? 0),
      other_allowances: (latest.other_allowances ?? []).map((item) => ({
        name: item.name,
        amount: String(item.amount),
        inss_applicable: item.inss_applicable ?? true,
        irt_applicable: item.irt_applicable ?? true,
      })),
      notes: '',
    })
  }

  useEffect(() => {
    if (!open) {
      setShowCreateForm(false)
    }
  }, [open])

  const createMutation = useMutation({
    mutationFn: () => {
      const baseSalary = Number(form.base_salary)
      if (!Number.isFinite(baseSalary) || baseSalary < 0) {
        throw new Error('Informe um salário base válido.')
      }

      const toNum = (v: string) => {
        const parsed = Number(v)
        return Number.isFinite(parsed) && parsed >= 0 ? parsed : 0
      }

      const overtimeTrimmed = form.overtime_hourly_rate.trim()
      const overtimeRate = overtimeTrimmed === '' ? null : toNum(overtimeTrimmed)

      return api.post<SalaryConfigurationRecord>(`employees/${employeeId}/salary-configurations`, {
        title: form.title.trim() || null,
        base_salary: baseSalary,
        overtime_hourly_rate: overtimeRate,
        meal_allowance: toNum(form.meal_allowance),
        meal_allowance_period: form.meal_allowance_period,
        transport_allowance: toNum(form.transport_allowance),
        transport_allowance_period: form.transport_allowance_period,
        housing_allowance: toNum(form.housing_allowance),
        function_allowance: toNum(form.function_allowance),
        vacation_allowance: toNum(form.vacation_allowance),
        christmas_allowance: toNum(form.christmas_allowance),
        family_allowance: toNum(form.family_allowance),
        additional_allowance: toNum(form.additional_allowance),
        bonus_allowance: toNum(form.bonus_allowance),
        other_allowances: form.other_allowances
          .filter((item) => item.name.trim() !== '' && toNum(item.amount) > 0)
          .map((item) => ({
            name: item.name.trim(),
            amount: toNum(item.amount),
            inss_applicable: item.inss_applicable,
            irt_applicable: item.irt_applicable,
          })),
        notes: form.notes.trim() || null,
      })
    },
    onSuccess: () => {
      toast.success('Nova configuração de salário criada e definida como ativa.')
      setShowCreateForm(false)
      queryClient.invalidateQueries({ queryKey: ['employees', employeeId, 'salary-configurations'] })
      queryClient.invalidateQueries({ queryKey: ['employees', employeeId, 'payroll-settings'] })
      queryClient.invalidateQueries({ queryKey: ['employees', String(employeeId)] })
    },
    onError: (error) => {
      toast.error(getApiErrorMessage(error, 'Erro ao criar configuração de salário.'))
    },
  })

  const configurations = query.data?.configurations ?? []
  const latest = query.data?.latest ?? null

  return (
    <Sheet open={open} onOpenChange={onOpenChange}>
      <SheetContent
        side="right"
        className="flex w-[80vw] max-w-[80vw] flex-col gap-0 p-0 sm:max-w-[80vw]"
      >
        <SheetHeader className="shrink-0 border-b border-border bg-muted/20 px-6 py-4">
          <div className="flex flex-wrap items-center justify-between gap-3 pr-8">
            <div className="space-y-1">
              <SheetTitle className="flex items-center gap-2 text-lg">
                <SlidersHorizontal className="h-5 w-5 text-primary" />
                Configuração de Salário — {employeeName}
              </SheetTitle>
              <SheetDescription>
                Defina tudo o que compõe o salário (salário base, subsídios, hora extra e afins). Podem ser criadas várias configurações; o processamento salarial utiliza sempre a última criada.
              </SheetDescription>
            </div>
            {canManage && !showCreateForm && (
              <Button
                size="sm"
                className="gap-1.5"
                onClick={() => {
                  prefillFromLatest(latest, query.data?.contract_base_salary ?? null)
                  setShowCreateForm(true)
                }}
              >
                <Plus className="h-4 w-4" />
                Nova Configuração
              </Button>
            )}
          </div>
        </SheetHeader>

        <div className="flex-1 overflow-y-auto p-6 space-y-6">
          {query.isLoading ? (
            <LoadingState />
          ) : query.isError ? (
            <ErrorState message="Não foi possível carregar as configurações de salário." onRetry={() => query.refetch()} />
          ) : (
            <>
              {showCreateForm && canManage && (
                <Card className="border-primary/40 shadow-sm">
                  <CardHeader className="pb-3">
                    <CardTitle className="text-base">Nova Configuração de Salário</CardTitle>
                    <CardDescription>
                      Ao guardar, esta configuração passará imediatamente a ser a ativa para os próximos processamentos salariais.
                    </CardDescription>
                  </CardHeader>
                  <CardContent className="space-y-5">
                    <div className="grid gap-4 sm:grid-cols-3">
                      <div className="space-y-1.5">
                        <Label>Título / Referência (opcional)</Label>
                        <Input
                          placeholder="Ex: Ajuste Salarial 2026"
                          value={form.title}
                          onChange={(e) => setForm((p) => ({ ...p, title: e.target.value }))}
                        />
                      </div>
                      <div className="space-y-1.5">
                        <Label>Salário Base ({currency}) *</Label>
                        <Input
                          type="number"
                          min="0"
                          step="0.01"
                          required
                          value={form.base_salary}
                          onChange={(e) => setForm((p) => ({ ...p, base_salary: e.target.value }))}
                        />
                      </div>
                      <div className="space-y-1.5">
                        <Label>Valor da Hora Extra ({currency}/h)</Label>
                        <Input
                          type="number"
                          min="0"
                          step="0.01"
                          placeholder="Calculado automaticamente se vazio"
                          value={form.overtime_hourly_rate}
                          onChange={(e) => setForm((p) => ({ ...p, overtime_hourly_rate: e.target.value }))}
                        />
                      </div>
                    </div>

                    <div className="grid gap-4 sm:grid-cols-2">
                      <div className="rounded-lg border border-border p-3.5 space-y-3">
                        <p className="text-sm font-medium">Subsídio de Alimentação</p>
                        <div className="grid gap-3 sm:grid-cols-2">
                          <div className="space-y-1">
                            <Label className="text-xs">Valor ({currency})</Label>
                            <Input
                              type="number"
                              min="0"
                              step="0.01"
                              value={form.meal_allowance}
                              onChange={(e) => setForm((p) => ({ ...p, meal_allowance: e.target.value }))}
                            />
                          </div>
                          <div className="space-y-1">
                            <Label className="text-xs">Periodicidade</Label>
                            <Select
                              value={form.meal_allowance_period}
                              onValueChange={(v) => setForm((p) => ({ ...p, meal_allowance_period: v as AllowancePeriod }))}
                            >
                              <SelectTrigger><SelectValue /></SelectTrigger>
                              <SelectContent>
                                <SelectItem value="daily">Diário</SelectItem>
                                <SelectItem value="weekly">Semanal</SelectItem>
                                <SelectItem value="fixed">Fixo por Folha</SelectItem>
                              </SelectContent>
                            </Select>
                          </div>
                        </div>
                      </div>

                      <div className="rounded-lg border border-border p-3.5 space-y-3">
                        <p className="text-sm font-medium">Subsídio de Transporte</p>
                        <div className="grid gap-3 sm:grid-cols-2">
                          <div className="space-y-1">
                            <Label className="text-xs">Valor ({currency})</Label>
                            <Input
                              type="number"
                              min="0"
                              step="0.01"
                              value={form.transport_allowance}
                              onChange={(e) => setForm((p) => ({ ...p, transport_allowance: e.target.value }))}
                            />
                          </div>
                          <div className="space-y-1">
                            <Label className="text-xs">Periodicidade</Label>
                            <Select
                              value={form.transport_allowance_period}
                              onValueChange={(v) => setForm((p) => ({ ...p, transport_allowance_period: v as AllowancePeriod }))}
                            >
                              <SelectTrigger><SelectValue /></SelectTrigger>
                              <SelectContent>
                                <SelectItem value="daily">Diário</SelectItem>
                                <SelectItem value="weekly">Semanal</SelectItem>
                                <SelectItem value="fixed">Fixo por Folha</SelectItem>
                              </SelectContent>
                            </Select>
                          </div>
                        </div>
                      </div>
                    </div>

                    <div className="grid gap-4 sm:grid-cols-3 lg:grid-cols-4">
                      <div className="space-y-1.5">
                        <Label className="text-xs">Subsídio de Habitação</Label>
                        <Input type="number" min="0" step="0.01" value={form.housing_allowance} onChange={(e) => setForm((p) => ({ ...p, housing_allowance: e.target.value }))} />
                      </div>
                      <div className="space-y-1.5">
                        <Label className="text-xs">Subsídio de Função</Label>
                        <Input type="number" min="0" step="0.01" value={form.function_allowance} onChange={(e) => setForm((p) => ({ ...p, function_allowance: e.target.value }))} />
                      </div>
                      <div className="space-y-1.5">
                        <Label className="text-xs">Subsídio de Férias</Label>
                        <Input type="number" min="0" step="0.01" value={form.vacation_allowance} onChange={(e) => setForm((p) => ({ ...p, vacation_allowance: e.target.value }))} />
                      </div>
                      <div className="space-y-1.5">
                        <Label className="text-xs">Subsídio de Natal</Label>
                        <Input type="number" min="0" step="0.01" value={form.christmas_allowance} onChange={(e) => setForm((p) => ({ ...p, christmas_allowance: e.target.value }))} />
                      </div>
                      <div className="space-y-1.5">
                        <Label className="text-xs">Abono de Família</Label>
                        <Input type="number" min="0" step="0.01" value={form.family_allowance} onChange={(e) => setForm((p) => ({ ...p, family_allowance: e.target.value }))} />
                      </div>
                      <div className="space-y-1.5">
                        <Label className="text-xs">Abono Adicional</Label>
                        <Input type="number" min="0" step="0.01" value={form.additional_allowance} onChange={(e) => setForm((p) => ({ ...p, additional_allowance: e.target.value }))} />
                      </div>
                      <div className="space-y-1.5">
                        <Label className="text-xs">Bónus / Prémio</Label>
                        <Input type="number" min="0" step="0.01" value={form.bonus_allowance} onChange={(e) => setForm((p) => ({ ...p, bonus_allowance: e.target.value }))} />
                      </div>
                    </div>

                    <div className="space-y-3 rounded-lg border border-border p-3.5">
                      <div className="flex items-center justify-between gap-2">
                        <div>
                          <p className="text-sm font-medium">Outros Subsídios / Componentes (e afins)</p>
                          <p className="text-xs text-muted-foreground">Adicione rubricas específicas que também compõem este salário.</p>
                        </div>
                        <Button
                          type="button"
                          variant="outline"
                          size="sm"
                          className="gap-1"
                          onClick={() =>
                            setForm((p) => ({
                              ...p,
                              other_allowances: [
                                ...p.other_allowances,
                                { name: '', amount: '', inss_applicable: true, irt_applicable: true },
                              ],
                            }))
                          }
                        >
                          <Plus className="h-3.5 w-3.5" />
                          Adicionar
                        </Button>
                      </div>
                      {form.other_allowances.map((item, idx) => (
                        <div key={idx} className="grid gap-3 items-center sm:grid-cols-12 rounded-md border border-border/60 bg-muted/20 p-2.5">
                          <div className="sm:col-span-5">
                            <Input
                              placeholder="Nome da rubrica (ex: Risco, Assiduidade)"
                              value={item.name}
                              onChange={(e) =>
                                setForm((p) => ({
                                  ...p,
                                  other_allowances: p.other_allowances.map((row, i) =>
                                    i === idx ? { ...row, name: e.target.value } : row,
                                  ),
                                }))
                              }
                            />
                          </div>
                          <div className="sm:col-span-3">
                            <Input
                              type="number"
                              min="0"
                              step="0.01"
                              placeholder="Valor"
                              value={item.amount}
                              onChange={(e) =>
                                setForm((p) => ({
                                  ...p,
                                  other_allowances: p.other_allowances.map((row, i) =>
                                    i === idx ? { ...row, amount: e.target.value } : row,
                                  ),
                                }))
                              }
                            />
                          </div>
                          <div className="sm:col-span-3 flex items-center gap-3 text-xs">
                            <label className="flex items-center gap-1.5 cursor-pointer">
                              <Checkbox
                                checked={item.inss_applicable}
                                onCheckedChange={(checked) =>
                                  setForm((p) => ({
                                    ...p,
                                    other_allowances: p.other_allowances.map((row, i) =>
                                      i === idx ? { ...row, inss_applicable: Boolean(checked) } : row,
                                    ),
                                  }))
                                }
                              />
                              INSS
                            </label>
                            <label className="flex items-center gap-1.5 cursor-pointer">
                              <Checkbox
                                checked={item.irt_applicable}
                                onCheckedChange={(checked) =>
                                  setForm((p) => ({
                                    ...p,
                                    other_allowances: p.other_allowances.map((row, i) =>
                                      i === idx ? { ...row, irt_applicable: Boolean(checked) } : row,
                                    ),
                                  }))
                                }
                              />
                              IRT
                            </label>
                          </div>
                          <div className="sm:col-span-1 flex justify-end">
                            <Button
                              type="button"
                              variant="ghost"
                              size="icon-sm"
                              onClick={() =>
                                setForm((p) => ({
                                  ...p,
                                  other_allowances: p.other_allowances.filter((_, i) => i !== idx),
                                }))
                              }
                            >
                              <Trash2 className="h-4 w-4 text-destructive" />
                            </Button>
                          </div>
                        </div>
                      ))}
                    </div>

                    <div className="space-y-1.5">
                      <Label>Observações</Label>
                      <Textarea
                        rows={2}
                        placeholder="Notas ou justificação desta configuração..."
                        value={form.notes}
                        onChange={(e) => setForm((p) => ({ ...p, notes: e.target.value }))}
                      />
                    </div>

                    <div className="flex justify-end gap-2">
                      <Button type="button" variant="outline" onClick={() => setShowCreateForm(false)}>
                        Cancelar
                      </Button>
                      <Button
                        type="button"
                        disabled={createMutation.isPending}
                        onClick={() => createMutation.mutate()}
                      >
                        {createMutation.isPending ? (
                          <Loader2 className="mr-2 h-4 w-4 animate-spin" />
                        ) : (
                          <Save className="mr-2 h-4 w-4" />
                        )}
                        Guardar Nova Configuração
                      </Button>
                    </div>
                  </CardContent>
                </Card>
              )}

              {configurations.length === 0 ? (
                <Card className="border-dashed">
                  <CardContent className="py-10 text-center space-y-3">
                    <SlidersHorizontal className="mx-auto h-9 w-9 text-muted-foreground/50" />
                    <div className="space-y-1">
                      <p className="font-medium">Nenhuma configuração de salário criada</p>
                      <p className="text-sm text-muted-foreground">
                        Crie a primeira configuração de salário para definir salário base, subsídios, hora extra e afins para este funcionário.
                      </p>
                    </div>
                    {canManage && !showCreateForm && (
                      <Button
                        size="sm"
                        className="gap-1.5"
                        onClick={() => {
                          prefillFromLatest(null, query.data?.contract_base_salary ?? null)
                          setShowCreateForm(true)
                        }}
                      >
                        <Plus className="h-4 w-4" />
                        Criar Primeira Configuração
                      </Button>
                    )}
                  </CardContent>
                </Card>
              ) : (
                <div className="space-y-4">
                  <div className="flex items-center justify-between">
                    <h3 className="text-sm font-semibold text-muted-foreground uppercase tracking-wider">
                      Configurações Registadas ({configurations.length})
                    </h3>
                  </div>

                  {configurations.map((cfg) => (
                    <Card
                      key={cfg.id}
                      className={cfg.is_active ? 'border-emerald-500/40 bg-emerald-500/[0.02]' : ''}
                    >
                      <CardHeader className="pb-3">
                        <div className="flex flex-wrap items-start justify-between gap-2">
                          <div className="space-y-1">
                            <div className="flex flex-wrap items-center gap-2">
                              <CardTitle className="text-base">
                                {cfg.title || `Configuração #${cfg.id}`}
                              </CardTitle>
                              {cfg.is_active ? (
                                <Badge className="bg-emerald-600 text-white gap-1">
                                  <CheckCircle2 className="h-3 w-3" />
                                  Ativa (Última Criada)
                                </Badge>
                              ) : (
                                <Badge variant="secondary">Histórico</Badge>
                              )}
                            </div>
                            <CardDescription className="flex flex-wrap items-center gap-3 text-xs">
                              {cfg.created_at && (
                                <span className="inline-flex items-center gap-1">
                                  <Clock className="h-3 w-3" />
                                  {new Date(cfg.created_at).toLocaleString('pt-PT')}
                                </span>
                              )}
                              {cfg.created_by && (
                                <span className="inline-flex items-center gap-1">
                                  <User className="h-3 w-3" />
                                  {cfg.created_by.name}
                                </span>
                              )}
                            </CardDescription>
                          </div>
                          <div className="text-right">
                            <p className="text-[11px] uppercase text-muted-foreground">Salário Base</p>
                            <p className="text-lg font-bold text-primary">{fmtMoney(cfg.base_salary, currency)}</p>
                          </div>
                        </div>
                      </CardHeader>
                      <CardContent className="space-y-3">
                        <div className="grid gap-3 sm:grid-cols-3 lg:grid-cols-4 text-xs">
                          <div className="rounded-md border border-border/60 p-2.5">
                            <p className="text-muted-foreground">Hora Extra</p>
                            <p className="font-semibold mt-0.5">
                              {cfg.overtime_hourly_rate != null ? `${fmtMoney(cfg.overtime_hourly_rate, currency)}/h` : 'Automático'}
                            </p>
                          </div>
                          <div className="rounded-md border border-border/60 p-2.5">
                            <p className="text-muted-foreground">Alimentação ({periodLabel[cfg.meal_allowance_period]})</p>
                            <p className="font-semibold mt-0.5">{fmtMoney(cfg.meal_allowance, currency)}</p>
                          </div>
                          <div className="rounded-md border border-border/60 p-2.5">
                            <p className="text-muted-foreground">Transporte ({periodLabel[cfg.transport_allowance_period]})</p>
                            <p className="font-semibold mt-0.5">{fmtMoney(cfg.transport_allowance, currency)}</p>
                          </div>
                          {cfg.housing_allowance > 0 && (
                            <div className="rounded-md border border-border/60 p-2.5">
                              <p className="text-muted-foreground">Habitação</p>
                              <p className="font-semibold mt-0.5">{fmtMoney(cfg.housing_allowance, currency)}</p>
                            </div>
                          )}
                          {cfg.function_allowance > 0 && (
                            <div className="rounded-md border border-border/60 p-2.5">
                              <p className="text-muted-foreground">Função</p>
                              <p className="font-semibold mt-0.5">{fmtMoney(cfg.function_allowance, currency)}</p>
                            </div>
                          )}
                          {cfg.vacation_allowance > 0 && (
                            <div className="rounded-md border border-border/60 p-2.5">
                              <p className="text-muted-foreground">Férias</p>
                              <p className="font-semibold mt-0.5">{fmtMoney(cfg.vacation_allowance, currency)}</p>
                            </div>
                          )}
                          {cfg.christmas_allowance > 0 && (
                            <div className="rounded-md border border-border/60 p-2.5">
                              <p className="text-muted-foreground">Natal</p>
                              <p className="font-semibold mt-0.5">{fmtMoney(cfg.christmas_allowance, currency)}</p>
                            </div>
                          )}
                          {cfg.family_allowance > 0 && (
                            <div className="rounded-md border border-border/60 p-2.5">
                              <p className="text-muted-foreground">Abono Família</p>
                              <p className="font-semibold mt-0.5">{fmtMoney(cfg.family_allowance, currency)}</p>
                            </div>
                          )}
                          {cfg.additional_allowance > 0 && (
                            <div className="rounded-md border border-border/60 p-2.5">
                              <p className="text-muted-foreground">Abono Adicional</p>
                              <p className="font-semibold mt-0.5">{fmtMoney(cfg.additional_allowance, currency)}</p>
                            </div>
                          )}
                          {cfg.bonus_allowance > 0 && (
                            <div className="rounded-md border border-border/60 p-2.5">
                              <p className="text-muted-foreground">Bónus / Prémio</p>
                              <p className="font-semibold mt-0.5">{fmtMoney(cfg.bonus_allowance, currency)}</p>
                            </div>
                          )}
                          {(cfg.other_allowances ?? []).map((other, i) => (
                            <div key={i} className="rounded-md border border-border/60 p-2.5">
                              <p className="text-muted-foreground">{other.name}</p>
                              <p className="font-semibold mt-0.5">{fmtMoney(other.amount, currency)}</p>
                            </div>
                          ))}
                        </div>
                        {cfg.notes && (
                          <p className="text-xs text-muted-foreground border-t border-border/60 pt-2">
                            {cfg.notes}
                          </p>
                        )}
                      </CardContent>
                    </Card>
                  ))}
                </div>
              )}
            </>
          )}
        </div>
      </SheetContent>
    </Sheet>
  )
}
