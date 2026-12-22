import { useEffect, useMemo, useState } from 'react'
import { useTranslation } from 'react-i18next'
import { Link } from 'react-router-dom'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import {
  Loader2,
  Play,
  Users,
  AlertTriangle,
  CheckCircle2,
  XCircle,
  Search,
  Info,
  CreditCard,
  Clock,
  Package,
  ChevronDown,
  ChevronUp,
} from 'lucide-react'
import { toast } from 'sonner'
import { api, getApiErrorMessage } from '@/lib/api'
import { Button } from '@/components/ui/button'
import { Badge } from '@/components/ui/badge'
import { Checkbox } from '@/components/ui/checkbox'
import { Input } from '@/components/ui/input'
import { Label } from '@/components/ui/label'
import { Progress } from '@/components/ui/progress'
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select'
import { ScrollArea } from '@/components/ui/scroll-area'
import {
  Dialog,
  DialogContent,
  DialogDescription,
  DialogFooter,
  DialogHeader,
  DialogTitle,
} from '@/components/ui/dialog'
import type { PayrollPeriodProgress, ProcessableEmployee } from '@/types'

interface ProcessPeriodDialogProps {
  periodId: number
  initialBranchId?: number | null
  open: boolean
  onOpenChange: (open: boolean) => void
  onFinished: () => void
}

type Phase = 'select' | 'running' | 'done' | 'error'

export function ProcessPeriodDialog({
  periodId,
  initialBranchId = null,
  open,
  onOpenChange,
  onFinished,
}: ProcessPeriodDialogProps) {
  const { t } = useTranslation()
  const qc = useQueryClient()
  const [phase, setPhase] = useState<Phase>('select')
  const [selectedBranchId, setSelectedBranchId] = useState<string>(() => (initialBranchId ? String(initialBranchId) : ''))
  const [manualSelection, setManualSelection] = useState<Set<number> | null>(null)
  const [taxFlags, setTaxFlags] = useState<Record<number, { apply_inss: boolean; apply_irt: boolean }>>({})
  const [employeeSearch, setEmployeeSearch] = useState('')
  const [showPendingDetails, setShowPendingDetails] = useState(true)

  useEffect(() => {
    if (open) {
      setSelectedBranchId(initialBranchId ? String(initialBranchId) : '')
    }
  }, [open, initialBranchId])

  const { data: branches = [] } = useQuery({
    queryKey: ['branches'],
    queryFn: () => api.get<{ id: number; name: string; is_headquarter?: boolean; status?: string }[]>('branches'),
    enabled: open,
  })
  const activeBranches = branches.filter((b) => !b.status || b.status === 'active')

  const { data: employees, isLoading, isError } = useQuery({
    queryKey: ['payroll-processable-employees', periodId, selectedBranchId],
    queryFn: () =>
      api.get<ProcessableEmployee[]>(
        `payroll/periods/${periodId}/processable-employees`,
        selectedBranchId ? { branch_id: Number(selectedBranchId) } : undefined,
      ),
    enabled: open && phase === 'select',
  })

  const eligible = useMemo(
    () => (employees ?? []).filter((e) => e.eligible),
    [employees],
  )

  const filteredEmployees = useMemo(() => {
    const query = employeeSearch.trim().toLocaleLowerCase()
    if (!query) return employees ?? []
    return (employees ?? []).filter((employee) =>
      `${employee.full_name} ${employee.employee_code}`.toLocaleLowerCase().includes(query),
    )
  }, [employees, employeeSearch])

  const selectedIds = useMemo(
    () => manualSelection ?? new Set(eligible.map((e) => e.id)),
    [manualSelection, eligible],
  )

  const selectedDuplicates = useMemo(() => {
    const selectedList = (employees ?? []).filter((e) => selectedIds.has(e.id))
    return selectedList.filter(
      (emp) =>
        emp.is_duplicate &&
        (emp.duplicate_reasons ?? []).some((reason) =>
          reason.peer_ids.some((peerId) => selectedIds.has(peerId)),
        ),
    )
  }, [employees, selectedIds])

  const hasBlockingDuplicates = selectedDuplicates.length > 0

  const fmtAmount = (value?: number | string | null) =>
    new Intl.NumberFormat('pt-AO', { minimumFractionDigits: 2, maximumFractionDigits: 2 }).format(Number(value ?? 0))

  // Funcionários selecionados com adiantamentos, parcelas ou pendências que vão impactar o processamento da folha
  const selectedPendingInfo = useMemo(() => {
    const selectedList = (employees ?? []).filter((e) => selectedIds.has(e.id))
    const withAdvances = selectedList.filter((e) => (e.advances_and_deductions?.length ?? 0) > 0)
    const withAttendanceOrAssets = selectedList.filter(
      (e) =>
        (e.pending_impacts?.deductible_absence_days ?? 0) > 0 ||
        (e.pending_impacts?.late_minutes ?? 0) > 0 ||
        (e.pending_impacts?.unreturned_assets_count ?? 0) > 0,
    )
    const totalAdvancesDiscount = withAdvances.reduce(
      (acc, emp) => acc + Number(emp.total_discount_this_period ?? 0),
      0,
    )
    const totalInstallmentsCount = withAdvances.reduce(
      (acc, emp) => acc + (emp.advances_and_deductions?.length ?? 0),
      0,
    )

    return {
      withAdvances,
      withAttendanceOrAssets,
      totalAdvancesDiscount,
      totalInstallmentsCount,
      hasAnyImpact: withAdvances.length > 0 || withAttendanceOrAssets.length > 0,
    }
  }, [employees, selectedIds])

  const progressEnabled = open && (phase === 'running' || phase === 'done')
  const { data: progress } = useQuery({
    queryKey: ['payroll-period-progress', periodId],
    queryFn: () => api.get<PayrollPeriodProgress>(`payroll/periods/${periodId}/progress`),
    enabled: progressEnabled,
    refetchInterval: phase === 'running' ? 400 : false,
  })

  const processMutation = useMutation({
    mutationFn: (employeeIds: number[]) => {
      const empById = new Map((employees ?? []).map((e) => [e.id, e]))
      const tax_overrides = employeeIds
        .map((id) => {
          const flags = taxFlags[id]
          const emp = empById.get(id)
          if (!flags && emp?.apply_inss !== false && emp?.apply_irt !== false) return null
          return {
            employee_id: id,
            apply_inss: flags?.apply_inss ?? emp?.apply_inss ?? true,
            apply_irt: flags?.apply_irt ?? emp?.apply_irt ?? true,
          }
        })
        .filter((item): item is { employee_id: number; apply_inss: boolean; apply_irt: boolean } => item !== null)

      return api.post<{ status: string; processed: number; total: number; progress_message?: string | null }>(
        `payroll/periods/${periodId}/process`,
        {
          ...(activeBranches.length > 0 ? { branch_id: selectedBranchId ? Number(selectedBranchId) : null } : {}),
          employee_ids: employeeIds,
          ...(tax_overrides.length > 0 ? { tax_overrides } : {}),
        },
      )
    },
    onMutate: () => setPhase('running'),
    onSuccess: (result) => {
      setPhase('done')
      toast.success(`${t('payroll.processDialog.doneDescription')} ${result.processed}/${result.total}`)
      qc.invalidateQueries({ queryKey: ['payroll-period', String(periodId)] })
      qc.invalidateQueries({ queryKey: ['payroll-period-progress', periodId] })
      qc.invalidateQueries({ queryKey: ['payroll-periods'] })
      qc.invalidateQueries({ queryKey: ['payroll-period-validations', String(periodId)] })
      onFinished()
    },
    onError: (e) => {
      setPhase('error')
      toast.error(getApiErrorMessage(e, 'Erro ao processar'))
    },
  })

  const toggle = (id: number) => {
    setManualSelection((prev) => {
      const base = prev ?? new Set(eligible.map((e) => e.id))
      const next = new Set(base)
      if (next.has(id)) next.delete(id)
      else next.add(id)
      return next
    })
  }

  const selectAll = () => {
    setManualSelection(new Set(eligible.map((e) => e.id)))
  }

  const selectNone = () => {
    setManualSelection(new Set())
  }

  const handleClose = (nextOpen: boolean) => {
    if (!nextOpen && phase === 'running') return
    onOpenChange(nextOpen)
    if (!nextOpen) {
      setPhase('select')
      setManualSelection(null)
      setTaxFlags({})
      setEmployeeSearch('')
      processMutation.reset()
    }
  }

  const total = progress?.progress_total ?? processMutation.data?.total ?? eligible.length
  const done = progress?.progress_done ?? 0
  const percent = total > 0 ? Math.min(100, Math.round((done / total) * 100)) : phase === 'done' ? 100 : 0
  const message = progress?.progress_message ?? (phase === 'running' ? 'A processar…' : undefined)
  const finalStatus = progress?.status ?? processMutation.data?.status

  return (
    <Dialog open={open} onOpenChange={handleClose}>
      <DialogContent className="flex h-[90vh] max-h-[90vh] w-[calc(100vw-2rem)] flex-col overflow-hidden sm:max-w-4xl">
        <DialogHeader className="shrink-0">
          <DialogTitle className="flex items-center gap-2">
            <Users className="h-4 w-4" />
            {t('payroll.processDialog.title')}
          </DialogTitle>
          <DialogDescription>
            {phase === 'select' && t('payroll.processDialog.selectDescription')}
            {phase === 'running' && t('payroll.processDialog.runningDescription')}
            {phase === 'done' && t('payroll.processDialog.doneDescription')}
            {phase === 'error' && t('payroll.processDialog.errorDescription')}
          </DialogDescription>
        </DialogHeader>

        {phase === 'select' && (
          <div className="flex min-h-0 flex-1 flex-col gap-3">
            {activeBranches.length > 0 && (
              <div className="flex flex-wrap items-center gap-3 rounded-lg border border-border/70 bg-muted/20 p-2.5">
                <Label htmlFor="process-branch-select" className="text-xs font-semibold whitespace-nowrap">
                  Filial a Processar:
                </Label>
                <Select
                  value={selectedBranchId || 'all'}
                  onValueChange={(v) => {
                    setSelectedBranchId(v === 'all' ? '' : v)
                    setManualSelection(null)
                  }}
                >
                  <SelectTrigger id="process-branch-select" className="h-8 w-64 bg-background text-xs">
                    <SelectValue placeholder="Todas as filiais" />
                  </SelectTrigger>
                  <SelectContent>
                    <SelectItem value="all">Todas as filiais</SelectItem>
                    {activeBranches.map((b) => (
                      <SelectItem key={b.id} value={String(b.id)}>
                        {b.name}{b.is_headquarter ? ' (Sede)' : ''}
                      </SelectItem>
                    ))}
                  </SelectContent>
                </Select>
              </div>
            )}
            {isLoading && (
              <div className="flex items-center justify-center py-8 text-muted-foreground">
                <Loader2 className="mr-2 h-4 w-4 animate-spin" /> {t('payroll.processDialog.loadingEmployees')}
              </div>
            )}
            {isError && (
              <div className="rounded-lg border border-destructive/30 bg-destructive/5 p-3 text-sm text-destructive">
                {t('payroll.processDialog.loadError')}
              </div>
            )}
            {!isLoading && !isError && eligible.length === 0 && (
              <div className="rounded-lg border border-amber-500/30 bg-amber-500/10 p-3 text-sm text-amber-700">
                {t('payroll.processDialog.noneEligible')}
              </div>
            )}
            {eligible.length > 0 && (
              <>
                {/* Quadro Informativo de Adiantamentos, Parcelas e Pendências com Impacto na Folha */}
                <div className="rounded-xl border border-amber-500/40 bg-amber-500/10 p-3.5 text-xs">
                  <div className="flex flex-wrap items-center justify-between gap-2">
                    <div className="flex items-center gap-2">
                      <Info className="h-4 w-4 text-amber-700 dark:text-amber-300 shrink-0" />
                      <div>
                        <p className="font-bold text-amber-900 dark:text-amber-200">
                          {t('payroll.processDialog.informativeAdvancesTitle', {
                            defaultValue: 'Resumo Informativo de Adiantamentos, Parcelas e Pendências no Processamento',
                          })}
                        </p>
                        <p className="text-[11px] text-amber-800/90 dark:text-amber-300/90">
                          {selectedPendingInfo.withAdvances.length > 0
                            ? `${selectedPendingInfo.withAdvances.length} funcionário(s) com adiantamentos/descontos ativos (${selectedPendingInfo.totalInstallmentsCount} rubrica(s)) · Total a descontar nesta folha: ${fmtAmount(selectedPendingInfo.totalAdvancesDiscount)} AOA`
                            : 'Nenhum funcionário selecionado possui adiantamentos ou parcelas pendentes para descontar neste período.'}
                        </p>
                      </div>
                    </div>
                    {selectedPendingInfo.hasAnyImpact && (
                      <Button
                        type="button"
                        size="sm"
                        variant="ghost"
                        className="h-7 px-2 text-xs text-amber-900 dark:text-amber-200"
                        onClick={() => setShowPendingDetails((v) => !v)}
                      >
                        {showPendingDetails ? (
                          <>
                            <ChevronUp className="mr-1 h-3.5 w-3.5" /> Ocultar detalhes
                          </>
                        ) : (
                          <>
                            <ChevronDown className="mr-1 h-3.5 w-3.5" /> Ver detalhes ({selectedPendingInfo.withAdvances.length + selectedPendingInfo.withAttendanceOrAssets.length})
                          </>
                        )}
                      </Button>
                    )}
                  </div>

                  {showPendingDetails && selectedPendingInfo.hasAnyImpact && (
                    <div className="mt-2.5 max-h-44 overflow-y-auto rounded-lg border border-amber-500/30 bg-background/95 divide-y divide-border">
                      {selectedPendingInfo.withAdvances.map((emp) => (
                        <div key={`adv-${emp.id}`} className="p-2.5 space-y-1.5">
                          <div className="flex items-center justify-between gap-2">
                            <span className="font-semibold text-foreground">
                              {emp.full_name}{' '}
                              <span className="font-mono text-muted-foreground">({emp.employee_code})</span>
                            </span>
                            <Badge variant="outline" className="font-mono text-[11px] border-destructive/30 text-destructive">
                              Desconto na folha: - {fmtAmount(emp.total_discount_this_period)} AOA
                            </Badge>
                          </div>
                          <div className="space-y-1">
                            {(emp.advances_and_deductions ?? []).map((adv) => (
                              <div
                                key={adv.id}
                                className="flex flex-wrap items-center justify-between gap-2 rounded-md bg-muted/50 px-2.5 py-1.5 text-[11px]"
                              >
                                <div className="flex flex-wrap items-center gap-1.5">
                                  <CreditCard className="h-3.5 w-3.5 text-amber-600 shrink-0" />
                                  <span className="font-semibold text-foreground">
                                    {adv.type_label}: {adv.name}
                                  </span>
                                  <Badge variant="secondary" className="text-[10px] h-4 px-1.5 font-semibold">
                                    Parcela a descontar: {adv.current_installment_label}
                                  </Badge>
                                  {adv.installment_count > 0 && (
                                    <span className="text-muted-foreground">
                                      (Total: {adv.installment_count} parcelas · Restam: {adv.remaining_installments_count})
                                    </span>
                                  )}
                                </div>
                                <div className="flex items-center gap-3 font-mono">
                                  <span className="text-muted-foreground">
                                    Saldo: {fmtAmount(adv.remaining_balance)} / {fmtAmount(adv.total_amount)}
                                  </span>
                                  <span className="font-bold text-destructive">
                                    {adv.will_discount_this_period
                                      ? `- ${fmtAmount(adv.discount_amount_this_period)} AOA`
                                      : '0,00 AOA (outro mês)'}
                                  </span>
                                </div>
                              </div>
                            ))}
                          </div>
                        </div>
                      ))}

                      {selectedPendingInfo.withAttendanceOrAssets.map((emp) => {
                        const imp = emp.pending_impacts
                        if (!imp) return null
                        return (
                          <div
                            key={`imp-${emp.id}`}
                            className="px-2.5 py-2 flex flex-wrap items-center justify-between gap-2 text-[11px]"
                          >
                            <span className="font-medium text-foreground">
                              {emp.full_name}{' '}
                              <span className="font-mono text-muted-foreground">({emp.employee_code})</span>
                            </span>
                            <div className="flex flex-wrap items-center gap-2">
                              {imp.deductible_absence_days > 0 && (
                                <Badge variant="outline" className="text-[10px] border-red-500/30 text-red-600">
                                  {imp.deductible_absence_days} dia(s) falta dedutível
                                </Badge>
                              )}
                              {imp.late_minutes > 0 && (
                                <Badge variant="outline" className="text-[10px] border-amber-500/30 text-amber-700">
                                  <Clock className="mr-1 h-3 w-3" />
                                  {imp.late_minutes} min atraso ({imp.late_days_count} dia(s))
                                </Badge>
                              )}
                              {imp.unreturned_assets_count > 0 && (
                                <Badge variant="outline" className="text-[10px] border-orange-500/30 text-orange-700">
                                  <Package className="mr-1 h-3 w-3" />
                                  {imp.unreturned_assets_count} activo(s) atribuído(s) ({fmtAmount(imp.unreturned_assets_liability)} AOA)
                                </Badge>
                              )}
                            </div>
                          </div>
                        )
                      })}
                    </div>
                  )}
                </div>

                {hasBlockingDuplicates && (
                  <div className="rounded-xl border border-destructive/50 bg-destructive/10 p-3.5 text-xs text-destructive">
                    <div className="flex items-start gap-2">
                      <XCircle className="mt-0.5 h-4 w-4 shrink-0" />
                      <div className="min-w-0 flex-1 space-y-1.5">
                        <p className="font-bold">
                          Processamento bloqueado: {selectedDuplicates.length} funcionário(s) duplicado(s) selecionado(s)
                        </p>
                        <p className="text-[11px] opacity-90">
                          Existem funcionários com os mesmos dados (nome completo, nº de documento, NIF ou INSS). Corrija ou remova os registos duplicados, ou desmarque o duplicado antes de processar.
                        </p>
                        <ul className="space-y-1 pt-0.5">
                          {selectedDuplicates.map((dup) => (
                            <li key={`dup-alert-${dup.id}`} className="flex flex-wrap items-center justify-between gap-2 rounded bg-background/80 px-2.5 py-1.5 text-foreground">
                              <span className="min-w-0">
                                <span className="font-semibold">{dup.full_name}</span>{' '}
                                <span className="font-mono text-muted-foreground">({dup.employee_code})</span>
                                {' — '}
                                <span className="text-destructive">
                                  {(dup.duplicate_reasons ?? [])
                                    .map((r) => `${r.label}: ${r.value}`)
                                    .join(' · ')}
                                </span>
                              </span>
                              <Link
                                to={`/employees/${dup.id}`}
                                className="shrink-0 font-medium text-primary underline hover:no-underline"
                              >
                                Ver ficha
                              </Link>
                            </li>
                          ))}
                        </ul>
                      </div>
                    </div>
                  </div>
                )}

                <div className="relative">
                  <Search className="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-muted-foreground" />
                  <Input
                    value={employeeSearch}
                    onChange={(event) => setEmployeeSearch(event.target.value)}
                    placeholder={t('payroll.processDialog.search')}
                    aria-label={t('payroll.processDialog.searchAria')}
                    className="pl-9"
                  />
                </div>
                <div className="flex items-center justify-between gap-2">
                  <p className="text-sm text-muted-foreground">
                    <span className="font-medium text-foreground">{selectedIds.size}</span> de{' '}
                    {eligible.length} {t('payroll.processDialog.selected')}
                  </p>
                  <div className="flex gap-2">
                    <Button type="button" variant="outline" size="sm" onClick={selectAll}>
                      {t('payroll.processDialog.all')}
                    </Button>
                    <Button type="button" variant="outline" size="sm" onClick={selectNone}>
                      {t('payroll.processDialog.none')}
                    </Button>
                  </div>
                </div>
                <ScrollArea className="min-h-32 flex-1 rounded-lg border border-border">
                  <ul className="divide-y divide-border">
                    {filteredEmployees.map((emp) => {
                      const advances = emp.advances_and_deductions ?? []
                      const impacts = emp.pending_impacts
                      return (
                        <li
                          key={emp.id}
                          className={`flex min-h-16 items-center gap-3 px-3 py-2.5 ${
                            emp.is_duplicate ? 'bg-destructive/5' : ''
                          }`}
                        >
                          <Checkbox
                            checked={selectedIds.has(emp.id)}
                            disabled={!emp.eligible}
                            onCheckedChange={() => toggle(emp.id)}
                            aria-label={`Seleccionar ${emp.full_name}`}
                          />
                          <div className="min-w-0 flex-1">
                            <div className="flex flex-wrap items-center gap-1.5">
                              <button
                                type="button"
                                disabled={!emp.eligible}
                                aria-pressed={selectedIds.has(emp.id)}
                                onClick={() => toggle(emp.id)}
                                className="truncate text-left text-sm font-medium hover:text-primary disabled:cursor-not-allowed disabled:opacity-60"
                              >
                                {emp.full_name}
                              </button>
                              {advances.map((adv) => (
                                <Badge
                                  key={adv.id}
                                  variant="outline"
                                  className="text-[10px] h-4 px-1.5 bg-amber-500/10 text-amber-800 dark:text-amber-300 border-amber-500/30"
                                >
                                  {adv.type_label}: {adv.current_installment_label} (-{fmtAmount(adv.discount_amount_this_period)})
                                </Badge>
                              ))}
                              {(impacts?.deductible_absence_days ?? 0) > 0 && (
                                <Badge variant="outline" className="text-[10px] h-4 px-1.5 border-red-500/30 text-red-600">
                                  {impacts!.deductible_absence_days}d falta
                                </Badge>
                              )}
                              {(impacts?.late_minutes ?? 0) > 0 && (
                                <Badge variant="outline" className="text-[10px] h-4 px-1.5 border-amber-500/30 text-amber-700">
                                  {impacts!.late_minutes}m atraso
                                </Badge>
                              )}
                              {emp.is_duplicate && (
                                <Badge
                                  variant="destructive"
                                  className="text-[10px] h-4 px-1.5"
                                  title={(emp.duplicate_reasons ?? [])
                                    .map((r) => `${r.label} (${r.value}) igual a: ${r.peer_names.join(', ')}`)
                                    .join(' | ')}
                                >
                                  Duplicado ({(emp.duplicate_reasons ?? []).map((r) => r.label).join(', ')})
                                </Badge>
                              )}
                              {emp.has_expired_documents && (
                                <Badge
                                  variant="outline"
                                  className="text-[10px] h-4 px-1.5 border-rose-500/40 bg-rose-500/10 text-rose-700 dark:text-rose-300"
                                  title={(emp.expired_documents ?? [])
                                    .map((d) => `${d.label}${d.expiry_date ? ` (${d.expiry_date})` : ''}`)
                                    .join(', ')}
                                >
                                  {(emp.expired_documents?.length ?? 0) > 1
                                    ? `${emp.expired_documents!.length} doc. expirados`
                                    : 'Doc. expirado'}
                                </Badge>
                              )}
                            </div>
                            <p className="truncate text-xs text-muted-foreground">
                              {emp.employee_code}
                              {emp.position ? ` · ${emp.position}` : ''}
                            </p>
                          </div>
                          {emp.is_contract_expired ? (
                            <Badge variant="outline" className="text-[10px] bg-warning/10 text-warning border-warning/20">
                              Contrato Expirado
                            </Badge>
                          ) : (
                            <div className="flex items-center gap-3">
                              {emp.eligible && (
                                <div className="flex items-center gap-2.5" onClick={(e) => e.stopPropagation()}>
                                  <label className="flex items-center gap-1 text-[11px] font-medium text-muted-foreground cursor-pointer select-none">
                                    <Checkbox
                                      checked={taxFlags[emp.id]?.apply_inss ?? emp.apply_inss ?? true}
                                      onCheckedChange={(checked) =>
                                        setTaxFlags((prev) => ({
                                          ...prev,
                                          [emp.id]: {
                                            apply_inss: Boolean(checked),
                                            apply_irt: prev[emp.id]?.apply_irt ?? emp.apply_irt ?? true,
                                          },
                                        }))
                                      }
                                      aria-label={`INSS ${emp.full_name}`}
                                    />
                                    INSS
                                  </label>
                                  <label className="flex items-center gap-1 text-[11px] font-medium text-muted-foreground cursor-pointer select-none">
                                    <Checkbox
                                      checked={taxFlags[emp.id]?.apply_irt ?? emp.apply_irt ?? true}
                                      onCheckedChange={(checked) =>
                                        setTaxFlags((prev) => ({
                                          ...prev,
                                          [emp.id]: {
                                            apply_inss: prev[emp.id]?.apply_inss ?? emp.apply_inss ?? true,
                                            apply_irt: Boolean(checked),
                                          },
                                        }))
                                      }
                                      aria-label={`IRT ${emp.full_name}`}
                                    />
                                    IRT
                                  </label>
                                </div>
                              )}
                              <span className="font-mono text-xs text-muted-foreground">
                                {emp.base_salary != null
                                  ? new Intl.NumberFormat('pt-AO').format(Number(emp.base_salary))
                                  : '—'}
                              </span>
                            </div>
                          )}
                        </li>
                      )
                    })}
                    {filteredEmployees.length === 0 && (
                      <li className="px-4 py-10 text-center text-sm text-muted-foreground">
                        {t('payroll.processDialog.notFound')}
                      </li>
                    )}
                  </ul>
                </ScrollArea>
              </>
            )}
          </div>
        )}

        {(phase === 'running' || phase === 'done' || phase === 'error') && (
          <div className="space-y-4 py-1">
            <div className="space-y-2">
              <div className="flex items-center justify-between text-sm">
                <span className="text-muted-foreground">
                  {phase === 'running' ? t('payroll.processDialog.progress') : phase === 'done' ? t('payroll.processDialog.completed') : t('payroll.processDialog.failed')}
                </span>
                <span className="font-mono font-medium">
                  {phase === 'running' ? `${done}/${total}` : `${percent}%`}
                </span>
              </div>
              <Progress value={percent} className="h-2.5" />
              <p className="text-xs text-muted-foreground">{phase === 'running' ? t('payroll.processDialog.working') : message ?? '—'}</p>
            </div>

            {phase === 'running' && (
              <div className="flex items-center gap-2 rounded-lg bg-primary/5 border border-primary/20 p-3 text-sm">
                <Loader2 className="h-4 w-4 animate-spin text-primary shrink-0" />
                {t('payroll.processDialog.doNotClose')}
              </div>
            )}

            {phase === 'done' && finalStatus && (
              <div
                className={`flex items-start gap-2 rounded-lg border p-3 text-sm ${
                  finalStatus === 'completed'
                    ? 'border-emerald-500/30 bg-emerald-500/10 text-emerald-700'
                    : finalStatus === 'pending_validation'
                      ? 'border-amber-500/30 bg-amber-500/10 text-amber-700'
                      : 'border-destructive/30 bg-destructive/5 text-destructive'
                }`}
              >
                {finalStatus === 'completed' ? (
                  <CheckCircle2 className="h-4 w-4 mt-0.5 shrink-0" />
                ) : finalStatus === 'failed' ? (
                  <XCircle className="h-4 w-4 mt-0.5 shrink-0" />
                ) : (
                  <AlertTriangle className="h-4 w-4 mt-0.5 shrink-0" />
                )}
                <div>
                  <p className="font-medium">
                    {finalStatus === 'completed' && t('payroll.processDialog.completedSuccess')}
                    {finalStatus === 'pending_validation' && t('payroll.processDialog.completedWarnings')}
                    {finalStatus === 'failed' && t('payroll.processDialog.completedErrors')}
                    {!['completed', 'pending_validation', 'failed'].includes(finalStatus) &&
                      `${t('payroll.processDialog.finalStatus')} ${finalStatus}`}
                  </p>
                  <p className="text-xs opacity-80 mt-0.5">
                    {processMutation.data?.processed ?? done} / {processMutation.data?.total ?? total} {t('payroll.processDialog.processedCount')}
                  </p>
                </div>
              </div>
            )}

            {phase === 'error' && (
              <div className="rounded-lg border border-destructive/30 bg-destructive/5 p-3 text-sm text-destructive">
                {getApiErrorMessage(processMutation.error, t('payroll.processDialog.errorDescription'))}
              </div>
            )}
          </div>
        )}

        <DialogFooter className="shrink-0 flex-wrap gap-2 [&>button]:h-auto [&>button]:min-h-8 [&>button]:whitespace-normal [&>button]:text-center">
          {phase === 'select' && (
            <>
              <Button variant="outline" onClick={() => handleClose(false)}>
                {t('payroll.processDialog.cancel')}
              </Button>
              <Button
                disabled={selectedIds.size === 0 || hasBlockingDuplicates || processMutation.isPending}
                onClick={() => processMutation.mutate(Array.from(selectedIds))}
              >
                {processMutation.isPending ? (
                  <Loader2 className="mr-1.5 h-3.5 w-3.5 animate-spin" />
                ) : (
                  <Play className="mr-1.5 h-3.5 w-3.5" />
                )}
                {t('payroll.processDialog.processButton')} ({selectedIds.size})
              </Button>
            </>
          )}
          {phase === 'running' && (
            <Button variant="outline" disabled>
              <Loader2 className="mr-1.5 h-3.5 w-3.5 animate-spin" />
              {t('payroll.processDialog.processingButton')}
            </Button>
          )}
          {(phase === 'done' || phase === 'error') && (
            <Button onClick={() => handleClose(false)}>{t('payroll.processDialog.close')}</Button>
          )}
        </DialogFooter>
      </DialogContent>
    </Dialog>
  )
}
