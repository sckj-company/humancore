import { useEffect, useState } from 'react'
import { useMutation, useQueryClient } from '@tanstack/react-query'
import { useTranslation } from 'react-i18next'
import { useNavigate } from 'react-router-dom'
import { Copy, Loader2 } from 'lucide-react'
import { toast } from 'sonner'
import { api, getApiErrorMessage } from '@/lib/api'
import { Button } from '@/components/ui/button'
import { Input } from '@/components/ui/input'
import { Label } from '@/components/ui/label'
import {
  Dialog,
  DialogContent,
  DialogDescription,
  DialogFooter,
  DialogHeader,
  DialogTitle,
} from '@/components/ui/dialog'
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select'
import type { PayrollPeriod } from '@/types'

const MONTH_OPTIONS = [
  { value: '01', pt: 'Janeiro', en: 'January', zh: '1月' },
  { value: '02', pt: 'Fevereiro', en: 'February', zh: '2月' },
  { value: '03', pt: 'Março', en: 'March', zh: '3月' },
  { value: '04', pt: 'Abril', en: 'April', zh: '4月' },
  { value: '05', pt: 'Maio', en: 'May', zh: '5月' },
  { value: '06', pt: 'Junho', en: 'June', zh: '6月' },
  { value: '07', pt: 'Julho', en: 'July', zh: '7月' },
  { value: '08', pt: 'Agosto', en: 'August', zh: '8月' },
  { value: '09', pt: 'Setembro', en: 'September', zh: '9月' },
  { value: '10', pt: 'Outubro', en: 'October', zh: '10月' },
  { value: '11', pt: 'Novembro', en: 'November', zh: '11月' },
  { value: '12', pt: 'Dezembro', en: 'December', zh: '12月' },
] as const

function pad2(n: number): string {
  return String(n).padStart(2, '0')
}

function getNextMonthYear(periodStart?: string | null): { month: string; year: string } {
  if (periodStart) {
    const raw = String(periodStart).split('T')[0]
    const [y, m] = raw.split('-').map(Number)
    if (!Number.isNaN(y) && !Number.isNaN(m) && m >= 1 && m <= 12) {
      if (m === 12) {
        return { month: '01', year: String(y + 1) }
      }
      return { month: pad2(m + 1), year: String(y) }
    }
  }
  const now = new Date()
  return { month: pad2(now.getMonth() + 1), year: String(now.getFullYear()) }
}

function getMonthRange(year: number, monthNum: number): { start: string; end: string } {
  const lastDay = new Date(year, monthNum, 0).getDate()
  return {
    start: `${year}-${pad2(monthNum)}-01`,
    end: `${year}-${pad2(monthNum)}-${pad2(lastDay)}`,
  }
}

export function DuplicatePeriodDialog({
  sourcePeriod,
  open,
  onOpenChange,
  onDuplicated,
}: {
  sourcePeriod: PayrollPeriod | null
  open: boolean
  onOpenChange: (open: boolean) => void
  onDuplicated?: (newPeriod: PayrollPeriod) => void
}) {
  const { t, i18n } = useTranslation()
  const navigate = useNavigate()
  const qc = useQueryClient()

  const periodType = sourcePeriod?.period_type ?? 'monthly'
  const isMonthly = periodType === 'monthly'

  const [month, setMonth] = useState('01')
  const [yearText, setYearText] = useState(String(new Date().getFullYear()))
  const [periodStart, setPeriodStart] = useState('')
  const [periodEnd, setPeriodEnd] = useState('')
  const [paymentDate, setPaymentDate] = useState('')
  const [customName, setCustomName] = useState('')
  const [validationError, setValidationError] = useState<string | null>(null)

  useEffect(() => {
    if (!open || !sourcePeriod) return
    const next = getNextMonthYear(sourcePeriod.period_start)
    setMonth(next.month)
    setYearText(next.year)
    const range = getMonthRange(Number(next.year), Number(next.month))
    setPeriodStart(range.start)
    setPeriodEnd(range.end)
    setPaymentDate('')
    setCustomName('')
    setValidationError(null)
  }, [open, sourcePeriod])

  const getMonthLabel = (m: (typeof MONTH_OPTIONS)[number]) => {
    if (i18n.language.startsWith('en')) return m.en
    if (i18n.language.startsWith('zh')) return m.zh
    return m.pt
  }

  const mutation = useMutation({
    mutationFn: (payload: Record<string, unknown>) =>
      api.post<PayrollPeriod>(`payroll/periods/${sourcePeriod?.id}/duplicate`, payload),
    onSuccess: (created) => {
      toast.success(
        t('payroll.duplicate.success', {
          name: created.name,
          defaultValue: `Folha "${created.name}" criada com os cálculos copiados.`,
        }),
      )
      qc.invalidateQueries({ queryKey: ['payroll-periods'] })
      onOpenChange(false)
      if (onDuplicated) {
        onDuplicated(created)
      } else {
        navigate(`/payroll/${created.id}`)
      }
    },
    onError: (err) => {
      toast.error(
        getApiErrorMessage(
          err,
          t('payroll.duplicate.error', { defaultValue: 'Não foi possível duplicar a folha salarial.' }),
        ),
      )
    },
  })

  const handleSubmit = (e: React.FormEvent) => {
    e.preventDefault()
    if (!sourcePeriod) return

    let finalStart = periodStart
    let finalEnd = periodEnd
    let yearNum: number | undefined

    if (isMonthly) {
      const parsedYear = Number(yearText)
      if (!/^\d{4}$/.test(yearText.trim()) || parsedYear < 2000 || parsedYear > 2100) {
        setValidationError(t('payroll.duplicate.invalidYear', { defaultValue: 'Indique um ano válido (2000–2100).' }))
        return
      }
      yearNum = parsedYear
      const range = getMonthRange(parsedYear, Number(month))
      finalStart = range.start
      finalEnd = range.end
    } else {
      if (!finalStart || !finalEnd) {
        setValidationError(t('payroll.duplicate.datesRequired', { defaultValue: 'Indique as datas de início e fim.' }))
        return
      }
      if (finalEnd < finalStart) {
        setValidationError(t('payroll.duplicate.endBeforeStart', { defaultValue: 'A data de fim deve ser igual ou posterior à data de início.' }))
        return
      }
    }

    setValidationError(null)
    mutation.mutate({
      period_type: periodType,
      period_start: finalStart,
      period_end: finalEnd,
      payment_date: paymentDate || null,
      year: yearNum,
      name: customName.trim() || undefined,
    })
  }

  const selectedMonthOption = MONTH_OPTIONS.find((m) => m.value === month) ?? MONTH_OPTIONS[0]
  const recordsCount = sourcePeriod?.records?.length ?? sourcePeriod?.employee_count ?? 0

  return (
    <Dialog open={open} onOpenChange={onOpenChange}>
      <DialogContent className="sm:max-w-md">
        <DialogHeader>
          <DialogTitle className="flex items-center gap-2">
            <Copy className="h-4 w-4 text-primary" />
            {t('payroll.duplicate.title', { defaultValue: 'Copiar / Duplicar Folha Salarial' })}
          </DialogTitle>
          <DialogDescription>
            {t('payroll.duplicate.description', {
              name: sourcePeriod?.name ?? '',
              count: recordsCount,
              defaultValue: `Copia todos os funcionários e cálculos de "${sourcePeriod?.name ?? ''}" (${recordsCount} registo(s)) para um novo período.`,
            })}
          </DialogDescription>
        </DialogHeader>

        <form onSubmit={handleSubmit} className="space-y-4">
          {isMonthly ? (
            <div className="grid grid-cols-1 gap-3 sm:grid-cols-[1fr_120px]">
              <div className="space-y-1.5">
                <Label htmlFor="dup-month">{t('payroll.periodsPage.month', { defaultValue: 'Mês de destino' })}</Label>
                <Select value={month} onValueChange={setMonth}>
                  <SelectTrigger id="dup-month">
                    <SelectValue>{getMonthLabel(selectedMonthOption)}</SelectValue>
                  </SelectTrigger>
                  <SelectContent>
                    {MONTH_OPTIONS.map((m) => (
                      <SelectItem key={m.value} value={m.value}>
                        {getMonthLabel(m)}
                      </SelectItem>
                    ))}
                  </SelectContent>
                </Select>
              </div>
              <div className="space-y-1.5">
                <Label htmlFor="dup-year">{t('payroll.periodsPage.year', { defaultValue: 'Ano' })}</Label>
                <Input
                  id="dup-year"
                  type="number"
                  min={2000}
                  max={2100}
                  value={yearText}
                  onChange={(e) => setYearText(e.target.value)}
                />
              </div>
            </div>
          ) : (
            <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
              <div className="space-y-1.5">
                <Label htmlFor="dup-start">{t('payroll.periodsPage.startDate', { defaultValue: 'Data de início' })}</Label>
                <Input
                  id="dup-start"
                  type="date"
                  value={periodStart}
                  onChange={(e) => setPeriodStart(e.target.value)}
                />
              </div>
              <div className="space-y-1.5">
                <Label htmlFor="dup-end">{t('payroll.periodsPage.endDate', { defaultValue: 'Data de fim' })}</Label>
                <Input
                  id="dup-end"
                  type="date"
                  value={periodEnd}
                  onChange={(e) => setPeriodEnd(e.target.value)}
                />
              </div>
            </div>
          )}

          <div className="space-y-1.5">
            <Label htmlFor="dup-payment-date">{t('payroll.periodsPage.paymentDate', { defaultValue: 'Data de pagamento (opcional)' })}</Label>
            <Input
              id="dup-payment-date"
              type="date"
              value={paymentDate}
              onChange={(e) => setPaymentDate(e.target.value)}
            />
          </div>

          <div className="space-y-1.5">
            <Label htmlFor="dup-name">{t('payroll.duplicate.customName', { defaultValue: 'Nome da nova folha (opcional)' })}</Label>
            <Input
              id="dup-name"
              value={customName}
              onChange={(e) => setCustomName(e.target.value)}
              placeholder={t('payroll.duplicate.customNamePlaceholder', { defaultValue: 'Ex: Setembro/2026 (gerado automaticamente se vazio)' })}
            />
          </div>

          {validationError && (
            <p className="text-xs font-medium text-destructive">{validationError}</p>
          )}

          <DialogFooter className="gap-2">
            <Button type="button" variant="outline" onClick={() => onOpenChange(false)} disabled={mutation.isPending}>
              {t('common.cancel')}
            </Button>
            <Button type="submit" disabled={mutation.isPending}>
              {mutation.isPending ? <Loader2 className="mr-1.5 h-4 w-4 animate-spin" /> : <Copy className="mr-1.5 h-4 w-4" />}
              {t('payroll.duplicate.submit', { defaultValue: 'Duplicar Folha' })}
            </Button>
          </DialogFooter>
        </form>
      </DialogContent>
    </Dialog>
  )
}
