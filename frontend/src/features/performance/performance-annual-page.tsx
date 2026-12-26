import { useState } from 'react'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { useTranslation } from 'react-i18next'
import { Award, Calculator, CheckCircle2, Loader2 } from 'lucide-react'
import { toast } from 'sonner'
import { api, getApiErrorMessage } from '@/lib/api'
import { useAuthStore, hasPermission } from '@/stores/auth-store'
import { Card, CardContent } from '@/components/ui/card'
import { Button } from '@/components/ui/button'
import { Input } from '@/components/ui/input'
import { Label } from '@/components/ui/label'
import { Badge } from '@/components/ui/badge'
import {
  Dialog,
  DialogContent,
  DialogDescription,
  DialogFooter,
  DialogHeader,
  DialogTitle,
} from '@/components/ui/dialog'
import { PageHeader, LoadingState, EmptyState, ErrorState } from '@/components/shared/page-header'
import { CaminhamosJuntosTab } from './caminhamos-juntos-tab'
import type { AnnualPerformanceSummaryRow } from '@/types'

const MONTH_KEYS = ['01', '02', '03', '04', '05', '06', '07', '08', '09', '10', '11', '12'] as const

function fmtMoney(val: number) {
  return new Intl.NumberFormat('pt-AO', { minimumFractionDigits: 2, maximumFractionDigits: 2 }).format(val)
}

export function PerformanceAnnualPage({
  embeddedEmployee,
  defaultProgramTab = 'caminhamos_juntos',
}: {
  embeddedEmployee?: { id: number; full_name: string }
  defaultProgramTab?: 'caminhamos_juntos' | 'classic'
} = {}) {
  const { t } = useTranslation()
  const qc = useQueryClient()
  const user = useAuthStore((s) => s.user)
  const canCreate = hasPermission(user, 'create_performance')

  const currentYear = new Date().getFullYear()
  const [programTab, setProgramTab] = useState<'caminhamos_juntos' | 'classic'>(defaultProgramTab)
  const [year, setYear] = useState<number>(currentYear)
  const [search, setSearch] = useState('')
  const [calcTarget, setCalcTarget] = useState<AnnualPerformanceSummaryRow | null>(null)
  const [overrideTarget, setOverrideTarget] = useState('')
  const [paymentMonth, setPaymentMonth] = useState(`${currentYear}-12`)
  const [notes, setNotes] = useState('')

  const summaryQuery = useQuery({
    queryKey: ['performance-annual-summary', year, search],
    queryFn: () =>
      api.get<AnnualPerformanceSummaryRow[]>('performance/annual-summary', {
        year,
        search: search || undefined,
      }),
    refetchOnMount: 'always',
  })

  const calculateMutation = useMutation({
    mutationFn: () => {
      if (!calcTarget) throw new Error(t('performance.annual.noEmployeeSelectedError'))
      return api.post('performance/annual-bonus/calculate', {
        employee_id: calcTarget.employee_id,
        reference_year: year,
        annual_bonus_target: overrideTarget !== '' ? Number(overrideTarget) : undefined,
        payment_reference_month: paymentMonth || `${year}-12`,
        notes: notes || null,
      })
    },
    onSuccess: () => {
      toast.success(t('performance.annual.calculatedToast'))
      setCalcTarget(null)
      qc.invalidateQueries({ queryKey: ['performance-annual-summary'] })
    },
    onError: (e) => toast.error(getApiErrorMessage(e, t('performance.annual.calculateError'))),
  })

  const approveMutation = useMutation({
    mutationFn: (row: AnnualPerformanceSummaryRow) =>
      api.post(`performance/annual-bonus/${row.annual_bonus!.id}/approve`, {
        payment_reference_month: row.annual_bonus?.payment_reference_month || `${year}-12`,
      }),
    onSuccess: () => {
      toast.success(t('performance.annual.approvedToast'))
      qc.invalidateQueries({ queryKey: ['performance-annual-summary'] })
      qc.invalidateQueries({ queryKey: ['bonuses'] })
    },
    onError: (e) => toast.error(getApiErrorMessage(e, t('performance.annual.approveError'))),
  })

  const openCalcDialog = (row: AnnualPerformanceSummaryRow) => {
    setCalcTarget(row)
    setOverrideTarget(row.annual_bonus_target > 0 ? String(row.annual_bonus_target) : '')
    setPaymentMonth(row.annual_bonus?.payment_reference_month || `${year}-12`)
    setNotes('')
  }

  const allRows = summaryQuery.data ?? []
  const rows = embeddedEmployee
    ? allRows.filter((r) => r.employee_id === embeddedEmployee.id)
    : allRows

  return (
    <div className="space-y-6">
      {!embeddedEmployee && (
        <PageHeader
          title={t('performance.annual.title')}
          description={t('performance.annual.description')}
        />
      )}

      <div className="flex flex-wrap gap-2">
        <Button
          variant={programTab === 'caminhamos_juntos' ? 'default' : 'outline'}
          onClick={() => setProgramTab('caminhamos_juntos')}
        >
          {t('caminhamosJuntos.tabTitle')}
        </Button>
        <Button
          variant={programTab === 'classic' ? 'default' : 'outline'}
          onClick={() => setProgramTab('classic')}
        >
          {t('caminhamosJuntos.classicTabTitle')}
        </Button>
      </div>

      <Card>
        <CardContent className="flex flex-wrap items-end gap-3 pt-6">
          <div className="space-y-1.5">
            <Label className="text-xs">{t('performance.annual.yearLabel')}</Label>
            <Input
              type="number"
              className="w-[120px]"
              min={2020}
              max={2100}
              value={year}
              onChange={(e) => setYear(Number(e.target.value) || currentYear)}
            />
          </div>
          {!embeddedEmployee && (
            <div className="flex-1 min-w-[220px] space-y-1.5">
              <Label className="text-xs">{t('performance.annual.searchEmployeeLabel')}</Label>
              <Input
                value={search}
                onChange={(e) => setSearch(e.target.value)}
                placeholder={t('performance.annual.searchEmployeePlaceholder')}
              />
            </div>
          )}
        </CardContent>
      </Card>

      {programTab === 'caminhamos_juntos' ? (
        <CaminhamosJuntosTab
          year={year}
          onYearChange={setYear}
          search={search}
          embeddedEmployeeId={embeddedEmployee?.id}
        />
      ) : summaryQuery.isLoading ? (
        <LoadingState />
      ) : summaryQuery.isError ? (
        <ErrorState message={t('performance.annual.loadError')} onRetry={summaryQuery.refetch} />
      ) : rows.length === 0 ? (
        <EmptyState title={t('performance.annual.emptyTitle')} />
      ) : (
        <Card>
          <CardContent className="p-0">
            <div className="overflow-x-auto">
              <table className="w-full text-sm">
                <thead>
                  <tr className="border-b text-left text-xs uppercase text-muted-foreground">
                    <th className="px-4 py-3 font-medium">{t('performance.annual.colEmployee')}</th>
                    <th className="px-4 py-3 font-medium">{t('performance.annual.colEvaluatedMonths', { year })}</th>
                    <th className="px-4 py-3 font-medium text-right">{t('performance.annual.colAnnualAvg')}</th>
                    <th className="px-4 py-3 font-medium text-right">{t('performance.annual.colContractBonus')}</th>
                    <th className="px-4 py-3 font-medium text-right">{t('performance.annual.colReceivableAmount')}</th>
                    <th className="px-4 py-3 font-medium">{t('performance.annual.colStatus')}</th>
                    <th className="px-4 py-3 text-right font-medium">{t('performance.annual.colActions')}</th>
                  </tr>
                </thead>
                <tbody>
                  {rows.map((row) => {
                    const saved = row.annual_bonus
                    const finalAmount = saved ? saved.calculated_amount : row.projected_amount
                    const isApproved = saved?.status === 'approved' || saved?.status === 'paid'

                    return (
                      <tr key={row.employee_id} className="border-b last:border-0">
                        <td className="px-4 py-3">
                          <div className="font-medium">{row.full_name}</div>
                          <div className="text-xs text-muted-foreground">
                            {row.employee_code}{row.department ? ` · ${row.department}` : ''}
                          </div>
                        </td>
                        <td className="px-4 py-3">
                          <div className="flex flex-wrap gap-1">
                            {MONTH_KEYS.map((mKey) => {
                              const mLabel = t(`performance.annual.monthsShort.${mKey}`)
                              const entry = row.months[mKey]
                              if (!entry) {
                                return (
                                  <span key={mKey} className="rounded bg-muted/50 px-1.5 py-0.5 text-[10px] text-muted-foreground">
                                    {mLabel}: —
                                  </span>
                                )
                              }
                              const colorClass =
                                entry.status === 'approved'
                                  ? 'bg-success/15 text-success'
                                  : entry.status === 'rejected'
                                    ? 'bg-destructive/15 text-destructive'
                                    : 'bg-warning/15 text-warning'
                              return (
                                <span
                                  key={mKey}
                                  title={`${mLabel}: ${entry.percentage.toFixed(1)}% (${entry.status})`}
                                  className={`rounded px-1.5 py-0.5 text-[10px] font-medium ${colorClass}`}
                                >
                                  {mLabel}: {entry.percentage.toFixed(0)}%
                                </span>
                              )
                            })}
                          </div>
                          <div className="mt-1 text-xs text-muted-foreground">
                            {t('performance.annual.approvedMonthsCount', { count: row.months_evaluated })}
                            {row.pending_months > 0 ? ` · ${t('performance.annual.pendingMonthsCount', { count: row.pending_months })}` : ''}
                          </div>
                        </td>
                        <td className="px-4 py-3 text-right font-semibold">
                          {row.average_percentage.toFixed(2)}%
                        </td>
                        <td className="px-4 py-3 text-right font-mono text-xs">
                          {row.annual_bonus_target > 0 ? `${fmtMoney(row.annual_bonus_target)} AOA` : t('performance.annual.notDefined')}
                        </td>
                        <td className="px-4 py-3 text-right font-mono font-semibold text-primary">
                          {fmtMoney(finalAmount)} AOA
                        </td>
                        <td className="px-4 py-3">
                          {saved ? (
                            <Badge variant={isApproved ? 'success' : 'secondary'}>
                              {saved.status_label}
                            </Badge>
                          ) : (
                            <Badge variant="outline">{t('performance.annual.toCalculate')}</Badge>
                          )}
                        </td>
                        <td className="px-4 py-3 text-right">
                          {canCreate && (
                            <div className="flex justify-end gap-1">
                              {!isApproved && (
                                <Button
                                  size="sm"
                                  variant="outline"
                                  disabled={row.months_evaluated === 0}
                                  onClick={() => openCalcDialog(row)}
                                >
                                  <Calculator className="mr-1 h-3.5 w-3.5" />
                                  {saved ? t('performance.annual.recalculateBtn') : t('performance.annual.calculateBtn')}
                                </Button>
                              )}
                              {saved && saved.status === 'draft' && (
                                <Button
                                  size="sm"
                                  onClick={() => approveMutation.mutate(row)}
                                  disabled={approveMutation.isPending}
                                >
                                  <Award className="mr-1 h-3.5 w-3.5" />
                                  {t('performance.annual.approveGenerateBtn')}
                                </Button>
                              )}
                              {isApproved && (
                                <span className="inline-flex items-center gap-1 text-xs text-success">
                                  <CheckCircle2 className="h-3.5 w-3.5" />
                                  {t('performance.annual.sentBadge', { month: saved?.payment_reference_month ?? '' })}
                                </span>
                              )}
                            </div>
                          )}
                        </td>
                      </tr>
                    )
                  })}
                </tbody>
              </table>
            </div>
          </CardContent>
        </Card>
      )}

      <Dialog open={!!calcTarget} onOpenChange={(o) => !o && setCalcTarget(null)}>
        <DialogContent>
          <DialogHeader>
            <DialogTitle>{t('performance.annual.calcModalTitle', { name: calcTarget?.full_name ?? '' })}</DialogTitle>
            <DialogDescription>
              {t('performance.annual.calcModalDescPrefix', { count: calcTarget?.months_evaluated ?? 0 })}{' '}
              <strong>{calcTarget?.average_percentage.toFixed(2)}%</strong> {t('performance.annual.calcModalDescSuffix')}
            </DialogDescription>
          </DialogHeader>
          <div className="space-y-3">
            <div className="space-y-1.5">
              <Label>{t('performance.annual.baseBonusLabel')}</Label>
              <Input
                type="number"
                min={0}
                step="0.01"
                value={overrideTarget}
                onChange={(e) => setOverrideTarget(e.target.value)}
                placeholder={t('performance.annual.baseBonusPlaceholder')}
              />
            </div>
            <div className="space-y-1.5">
              <Label>{t('performance.annual.paymentMonthLabel')}</Label>
              <Input
                type="month"
                value={paymentMonth}
                onChange={(e) => setPaymentMonth(e.target.value)}
              />
            </div>
            <div className="rounded-md bg-muted/50 p-3 text-sm">
              <div className="flex justify-between">
                <span>{t('performance.annual.calculatedAmountLabel')}</span>
                <strong className="text-primary">
                  {fmtMoney(
                    (Number(overrideTarget || 0) * ((calcTarget?.average_percentage ?? 0) / 100))
                  )}{' '}
                  AOA
                </strong>
              </div>
            </div>
            <div className="space-y-1.5">
              <Label>{t('performance.annual.notesOptionalLabel')}</Label>
              <Input value={notes} onChange={(e) => setNotes(e.target.value)} placeholder={t('performance.annual.notesPlaceholder')} />
            </div>
          </div>
          <DialogFooter>
            <Button variant="outline" onClick={() => setCalcTarget(null)}>{t('common.cancel')}</Button>
            <Button
              onClick={() => calculateMutation.mutate()}
              disabled={!overrideTarget || Number(overrideTarget) <= 0 || calculateMutation.isPending}
            >
              {calculateMutation.isPending && <Loader2 className="mr-2 h-4 w-4 animate-spin" />}
              {t('performance.annual.saveCalculationBtn')}
            </Button>
          </DialogFooter>
        </DialogContent>
      </Dialog>
    </div>
  )
}
