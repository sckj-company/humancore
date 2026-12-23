import { Fragment, useEffect, useMemo, useState } from 'react'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { useTranslation } from 'react-i18next'
import { Link } from 'react-router-dom'
import {
  AlertTriangle,
  Archive,
  Building2,
  CheckCircle2,
  ChevronDown,
  ChevronRight,
  ClipboardList,
  Download,
  FileSpreadsheet,
  FileText,
  Loader2,
  Save,
  Search,
  ShieldCheck,
  Wallet,
  XCircle,
} from 'lucide-react'
import { toast } from 'sonner'
import { api, getApiErrorMessage } from '@/lib/api'
import { hasPermission, useAuthStore } from '@/stores/auth-store'
import { Badge } from '@/components/ui/badge'
import { Button } from '@/components/ui/button'
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card'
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
import { DocumentSignaturesButton } from '@/features/signatures/mobile-signature-dialog'
import type {
  CompanyDossierInspectResponse,
  CompanyDossierSection,
  CompanyMonthlyApprovalStatus,
  CompanyMonthlyReportStatus,
  CompanyPayrollOverviewItem,
  CompanyPayrollOverviewResponse,
  CompanyPayrollReportPeriodicity,
  Tenant,
} from '@/types'

export const MONTHS = [
  { value: 1, pt: 'Janeiro', en: 'January', zh: '1月' },
  { value: 2, pt: 'Fevereiro', en: 'February', zh: '2月' },
  { value: 3, pt: 'Março', en: 'March', zh: '3月' },
  { value: 4, pt: 'Abril', en: 'April', zh: '4月' },
  { value: 5, pt: 'Maio', en: 'May', zh: '5月' },
  { value: 6, pt: 'Junho', en: 'June', zh: '6月' },
  { value: 7, pt: 'Julho', en: 'July', zh: '7月' },
  { value: 8, pt: 'Agosto', en: 'August', zh: '8月' },
  { value: 9, pt: 'Setembro', en: 'September', zh: '9月' },
  { value: 10, pt: 'Outubro', en: 'October', zh: '10月' },
  { value: 11, pt: 'Novembro', en: 'November', zh: '11月' },
  { value: 12, pt: 'Dezembro', en: 'December', zh: '12月' },
] as const

const DOSSIER_SECTION_OPTIONS: Array<{
  id: CompanyDossierSection
  labelKey: string
  defaultLabel: string
}> = [
    { id: 'payroll_sheet', labelKey: 'companyReports.sections.payroll_sheet', defaultLabel: 'Folha de Salário' },
    { id: 'payslips', labelKey: 'companyReports.sections.payslips', defaultLabel: 'Recibos (espelhados de cada funcionário)' },
    { id: 'inss_map', labelKey: 'companyReports.sections.inss_map', defaultLabel: 'Mapa de INSS' },
    { id: 'irt_map', labelKey: 'companyReports.sections.irt_map', defaultLabel: 'Mapa de IRT' },
    { id: 'inss_guide', labelKey: 'companyReports.sections.inss_guide', defaultLabel: 'Guia de Pagamento de INSS' },
    { id: 'inss_payment_proof', labelKey: 'companyReports.sections.inss_payment_proof', defaultLabel: 'Comprovativo de Pagamento de INSS' },
    { id: 'attendance', labelKey: 'companyReports.sections.attendance', defaultLabel: 'Assiduidade' },
  ]

const COMPANY_SERVICE_OPTIONS = [
  { value: 'inss_monthly', label: 'Ajuda a resolver INSS - Mensal' },
  { value: 'legal_consulting_monthly', label: 'Serviço de consultoria jurídica - Mensal' },
  { value: 'legal_consulting', label: 'Serviço de consultoria jurídica' },
  { value: 'hr_monthly', label: 'Serviço de Recursos humanos - Mensal' },
] as const

const COMPANY_SERVICE_LABELS: Record<string, string> = Object.fromEntries(
  COMPANY_SERVICE_OPTIONS.map((item) => [item.value, item.label]),
)

export function localizedMonthName(monthNum: number, lang: string): string {
  const m = MONTHS.find((item) => item.value === monthNum) ?? MONTHS[0]
  if (lang.startsWith('en')) return m.en
  if (lang.startsWith('zh')) return m.zh
  return m.pt
}

export function resolvePeriodDateRange(
  periodicity: CompanyPayrollReportPeriodicity,
  year: number,
  month: number,
  quarter: number,
  semester: number,
): { startDate: string; endDate: string } {
  const pad2 = (n: number) => String(n).padStart(2, '0')
  const lastDay = (y: number, m: number) => new Date(y, m, 0).getDate()

  if (periodicity === 'monthly') {
    const safeMonth = Math.min(12, Math.max(1, month))
    const mm = pad2(safeMonth)
    return {
      startDate: `${year}-${mm}-01`,
      endDate: `${year}-${mm}-${pad2(lastDay(year, safeMonth))}`,
    }
  }

  if (periodicity === 'quarterly') {
    const safeQuarter = Math.min(4, Math.max(1, quarter))
    const startMonth = (safeQuarter - 1) * 3 + 1
    const endMonth = safeQuarter * 3
    return {
      startDate: `${year}-${pad2(startMonth)}-01`,
      endDate: `${year}-${pad2(endMonth)}-${pad2(lastDay(year, endMonth))}`,
    }
  }

  if (periodicity === 'semiannual') {
    if (semester === 2) {
      return { startDate: `${year}-07-01`, endDate: `${year}-12-31` }
    }
    return { startDate: `${year}-01-01`, endDate: `${year}-06-30` }
  }

  return { startDate: `${year}-01-01`, endDate: `${year}-12-31` }
}

function BoolBadge({
  ok,
  trueText,
  falseText,
  notNeeded = false,
}: {
  ok: boolean
  trueText: string
  falseText: string
  notNeeded?: boolean
}) {
  if (notNeeded) {
    return (
      <Badge variant="secondary" className="text-[10px] font-medium">
        0
      </Badge>
    )
  }
  return (
    <Badge variant={ok ? 'success' : 'destructive'} className="text-[10px] font-medium">
      {ok ? trueText : falseText}
    </Badge>
  )
}

export function CompanyDossierModal({
  tenants,
  initialTenantId,
  initialYear,
  initialMonth,
  open,
  onOpenChange,
}: {
  tenants: Tenant[]
  initialTenantId?: number | null
  initialYear?: number
  initialMonth?: number
  open: boolean
  onOpenChange: (open: boolean) => void
}) {
  const { t } = useTranslation()
  const now = new Date()

  return (
    <Dialog open={open} onOpenChange={onOpenChange}>
      <DialogContent className="max-h-[92vh] overflow-y-auto sm:max-w-2xl">
        <DialogHeader>
          <DialogTitle className="flex items-center gap-2">
            <FileSpreadsheet className="h-5 w-5 text-primary" />
            {t('companyReports.dossierTitle', { defaultValue: 'Resumo Completo da Empresa (Dossiê PDF)' })}
          </DialogTitle>
          <DialogDescription>
            {t('companyReports.dossierDescription', {
              defaultValue: 'Selecione os documentos a incluir no PDF completo. A impressão só é permitida se o comprovativo do INSS tiver sido enviado no relatório da folha.',
            })}
          </DialogDescription>
        </DialogHeader>

        {open && (
          <CompanyDossierModalBody
            key={`${initialTenantId ?? 'none'}-${initialYear ?? now.getFullYear()}-${initialMonth ?? now.getMonth() + 1}`}
            tenants={tenants}
            defaultTenantId={initialTenantId ?? tenants[0]?.id ?? null}
            defaultYear={initialYear ?? now.getFullYear()}
            defaultMonth={initialMonth ?? now.getMonth() + 1}
            onClose={() => onOpenChange(false)}
          />
        )}
      </DialogContent>
    </Dialog>
  )
}

function CompanyDossierModalBody({
  tenants,
  defaultTenantId,
  defaultYear,
  defaultMonth,
  onClose,
}: {
  tenants: Tenant[]
  defaultTenantId: number | null
  defaultYear: number
  defaultMonth: number
  onClose: () => void
}) {
  const { t, i18n } = useTranslation()
  const [tenantId, setTenantId] = useState<number | null>(defaultTenantId)
  const [year, setYear] = useState<number>(defaultYear)
  const [month, setMonth] = useState<number>(defaultMonth)
  const [periodId, setPeriodId] = useState<number | ''>('')
  const [sections, setSections] = useState<CompanyDossierSection[]>(DOSSIER_SECTION_OPTIONS.map((s) => s.id))
  const [lang, setLang] = useState<'bilingual' | 'pt'>('bilingual')
  const [busy, setBusy] = useState(false)

  const inspectQuery = useQuery({
    queryKey: ['superadmin', 'company-dossier-inspect', tenantId, year, month, periodId],
    queryFn: () =>
      api.get<CompanyDossierInspectResponse>(`superadmin/payroll-reports/tenants/${tenantId}/inspect`, {
        year,
        month,
        ...(periodId ? { period_id: periodId } : {}),
      }),
    enabled: tenantId != null,
    staleTime: 0,
    refetchOnMount: 'always',
  })

  const toggleSection = (sec: CompanyDossierSection) => {
    setSections((prev) =>
      prev.includes(sec) ? prev.filter((item) => item !== sec) : [...prev, sec],
    )
  }

  const handleDownloadStandaloneMap = async (mapType: 'inss' | 'irt') => {
    if (tenantId == null || !inspectQuery.data?.period) return
    setBusy(true)
    try {
      await api.downloadFile(
        `superadmin/payroll-reports/tenants/${tenantId}/${mapType}-map.pdf`,
        `mapa-${mapType}-${inspectQuery.data.tenant.slug}-${year}-${String(month).padStart(2, '0')}.pdf`,
        {
          year,
          month,
          lang,
          ...(periodId ? { period_id: Number(periodId) } : { period_id: inspectQuery.data.period.id }),
        },
      )
      toast.success(t('common.success'))
    } catch (error) {
      toast.error(
        getApiErrorMessage(
          error,
          mapType === 'inss'
            ? t('payroll.detail.inssMapError', { defaultValue: 'Não foi possível gerar o mapa de INSS.' })
            : t('payroll.detail.irtMapError', { defaultValue: 'Não foi possível gerar o mapa de IRT.' }),
        ),
      )
    } finally {
      setBusy(false)
    }
  }

  const handleDownloadDossier = async () => {
    if (tenantId == null || !inspectQuery.data?.can_print) return
    if (sections.length === 0) {
      toast.error(t('companyReports.selectAtLeastOneSection', { defaultValue: 'Selecione pelo menos uma secção para o PDF.' }))
      return
    }

    setBusy(true)
    try {
      const payload = {
        year,
        month,
        period_id: periodId ? Number(periodId) : inspectQuery.data.period?.id ?? undefined,
        sections,
        lang,
        disposition: 'attachment' as const,
      }

      await api.downloadFilePost(
        `superadmin/payroll-reports/tenants/${tenantId}/dossier.pdf`,
        payload,
        `resumo-completo-${inspectQuery.data.tenant.slug}-${year}-${String(month).padStart(2, '0')}.pdf`,
      )
      toast.success(t('common.success'))
    } catch (error) {
      toast.error(getApiErrorMessage(error, t('companyReports.dossierError', { defaultValue: 'Erro ao gerar PDF completo da empresa.' })))
    } finally {
      setBusy(false)
    }
  }

  const inspect = inspectQuery.data

  return (
    <div className="space-y-4">
      <div className="grid gap-3 sm:grid-cols-3">
        <div className="space-y-1 sm:col-span-3">
          <Label className="text-xs">{t('superAdminPage.companyLabel', { defaultValue: 'Empresa' })}</Label>
          <select
            className="h-9 w-full rounded-md border border-input bg-background px-3 text-xs"
            value={tenantId ?? ''}
            onChange={(e) => {
              setTenantId(Number(e.target.value))
              setPeriodId('')
            }}
          >
            {tenants.map((tnt) => (
              <option key={tnt.id} value={tnt.id}>
                {tnt.name}{tnt.tax_id ? ` — NIF ${tnt.tax_id}` : ''}
              </option>
            ))}
          </select>
        </div>

        <div className="space-y-1">
          <Label className="text-xs">{t('payroll.periodsPage.year', { defaultValue: 'Ano' })}</Label>
          <Input
            type="number"
            min={2000}
            max={2100}
            className="h-9 text-xs"
            value={year}
            onChange={(e) => {
              setYear(Number(e.target.value) || new Date().getFullYear())
              setPeriodId('')
            }}
          />
        </div>

        <div className="space-y-1">
          <Label className="text-xs">{t('schedules.month', { defaultValue: 'Mês' })}</Label>
          <select
            className="h-9 w-full rounded-md border border-input bg-background px-2.5 text-xs"
            value={month}
            onChange={(e) => {
              setMonth(Number(e.target.value))
              setPeriodId('')
            }}
          >
            {MONTHS.map((m) => (
              <option key={m.value} value={m.value}>
                {localizedMonthName(m.value, i18n.language)}
              </option>
            ))}
          </select>
        </div>

        <div className="space-y-1">
          <Label className="text-xs">{t('companyReports.pdfLanguage', { defaultValue: 'Idioma do PDF' })}</Label>
          <select
            className="h-9 w-full rounded-md border border-input bg-background px-2.5 text-xs"
            value={lang}
            onChange={(e) => setLang(e.target.value as 'bilingual' | 'pt')}
          >
            <option value="bilingual">{t('pdfLanguage.bilingual', { defaultValue: 'Bilingue (PT + 中文)' })}</option>
            <option value="pt">{t('pdfLanguage.portuguese', { defaultValue: 'Português (PT)' })}</option>
          </select>
        </div>

        {inspect && inspect.available_periods.length > 0 && (
          <div className="space-y-1 sm:col-span-3">
            <Label className="text-xs">{t('companyReports.specificPeriodOptional', { defaultValue: 'Folha salarial específica (opcional)' })}</Label>
            <select
              className="h-9 w-full rounded-md border border-input bg-background px-2.5 text-xs"
              value={periodId}
              onChange={(e) => setPeriodId(e.target.value ? Number(e.target.value) : '')}
            >
              <option value="">{t('companyReports.autoMatchMonth', { defaultValue: 'Detetar automaticamente pelo mês selecionado' })}</option>
              {inspect.available_periods.map((ap) => (
                <option key={ap.id} value={ap.id}>
                  {ap.name} ({ap.period_start} → {ap.period_end}) — {ap.has_inss_payment_proof ? (ap.inss_paid ? 'INSS Pago ✓' : 'INSS c/ Comprov. (Não Pago)') : 'Sem Comprovativo INSS'}
                </option>
              ))}
            </select>
          </div>
        )}
      </div>

      {/* Estado de verificação INSS & bloqueio */}
      {inspectQuery.isFetching ? (
        <div className="flex items-center gap-2 rounded-md border bg-muted/30 p-3 text-xs text-muted-foreground">
          <Loader2 className="h-4 w-4 animate-spin" />
          {t('companyReports.checkingCompliance', { defaultValue: 'A verificar estado da folha e comprovativo INSS...' })}
        </div>
      ) : inspect ? (
        <div
          className={`space-y-2 rounded-md border p-3 text-xs ${inspect.can_print
            ? 'border-emerald-500/40 bg-emerald-500/10'
            : 'border-destructive/40 bg-destructive/10'
            }`}
        >
          <div className="flex flex-wrap items-center justify-between gap-2">
            <span className="flex items-center gap-1.5 font-semibold">
              {inspect.can_print ? (
                <CheckCircle2 className="h-4 w-4 text-emerald-600" />
              ) : (
                <XCircle className="h-4 w-4 text-destructive" />
              )}
              {inspect.period
                ? `${inspect.period.name} (${inspect.period.employees_count} func.)`
                : t('companyReports.noPeriodFound', { defaultValue: 'Sem folha encontrada no período' })}
            </span>
            <div className="flex flex-wrap gap-1.5">
              <Badge variant={inspect.has_inss_payment_proof ? 'success' : 'destructive'}>
                {inspect.has_inss_payment_proof
                  ? t('companyReports.proofAttached', { defaultValue: 'Comprovativo INSS: Enviado' })
                  : t('companyReports.proofMissing', { defaultValue: 'Comprovativo INSS: Ausente' })}
              </Badge>
              {inspect.has_inss_payment_proof && (
                <Badge variant={inspect.inss_paid ? 'success' : 'warning'}>
                  {inspect.inss_paid
                    ? t('payrollReport.paid', { defaultValue: 'INSS: Pago' })
                    : t('payrollReport.notPaid', { defaultValue: 'INSS: Não Pago' })}
                </Badge>
              )}
            </div>
          </div>

          {!inspect.can_print && inspect.blocking_reason && (
            <p className="text-destructive font-medium">{inspect.blocking_reason}</p>
          )}
        </div>
      ) : null}

      {/* Secções a incluir */}
      <div className="space-y-2 rounded-md border p-3">
        <div className="flex items-center justify-between">
          <Label className="text-xs font-semibold">
            {t('companyReports.sectionsTitle', { defaultValue: 'Conteúdo a incluir no Resumo Completo PDF' })}
          </Label>
          <button
            type="button"
            className="text-xs text-primary hover:underline"
            onClick={() =>
              setSections((prev) =>
                prev.length === DOSSIER_SECTION_OPTIONS.length ? [] : DOSSIER_SECTION_OPTIONS.map((s) => s.id),
              )
            }
          >
            {sections.length === DOSSIER_SECTION_OPTIONS.length
              ? t('superAdminPage.clearCompanies', { defaultValue: 'Limpar' })
              : t('superAdminPage.selectAllCompanies', { defaultValue: 'Selecionar todas' })}
          </button>
        </div>

        <div className="grid gap-2 sm:grid-cols-2">
          {DOSSIER_SECTION_OPTIONS.map((opt) => {
            const checked = sections.includes(opt.id)
            return (
              <label
                key={opt.id}
                className={`flex cursor-pointer items-center gap-2 rounded border px-2.5 py-2 text-xs transition-colors ${checked ? 'border-primary/50 bg-primary/10 font-medium' : 'border-border/60 hover:bg-muted/40'
                  }`}
              >
                <input
                  type="checkbox"
                  className="h-4 w-4 accent-primary"
                  checked={checked}
                  onChange={() => toggleSection(opt.id)}
                />
                <span>{t(opt.labelKey, { defaultValue: opt.defaultLabel })}</span>
              </label>
            )
          })}
        </div>
      </div>

      {/* Download separado dos Mapas INSS e IRT (independente de comprovativo) */}
      <div className="flex flex-wrap items-center justify-between gap-2 rounded-md border bg-muted/20 px-3 py-2">
        <span className="text-xs font-medium text-muted-foreground">
          {t('companyReports.standaloneMapsLabel', { defaultValue: 'Mapas individuais (PDF)' })}
        </span>
        <div className="flex flex-wrap gap-2">
          <Button
            type="button"
            size="sm"
            variant="outline"
            disabled={!inspect?.period || (inspect.period.records_count ?? inspect.period.employees_count ?? 0) === 0 || busy}
            onClick={() => void handleDownloadStandaloneMap('inss')}
          >
            {busy ? <Loader2 className="mr-1.5 h-3.5 w-3.5 animate-spin" /> : <Download className="mr-1.5 h-3.5 w-3.5" />}
            {t('payroll.detail.downloadInssMap', { defaultValue: 'Mapa INSS (PDF)' })}
          </Button>
          <Button
            type="button"
            size="sm"
            variant="outline"
            disabled={!inspect?.period || (inspect.period.records_count ?? inspect.period.employees_count ?? 0) === 0 || busy}
            onClick={() => void handleDownloadStandaloneMap('irt')}
          >
            {busy ? <Loader2 className="mr-1.5 h-3.5 w-3.5 animate-spin" /> : <Download className="mr-1.5 h-3.5 w-3.5" />}
            {t('payroll.detail.downloadIrtMap', { defaultValue: 'Mapa IRT (PDF)' })}
          </Button>
        </div>
      </div>

      <DialogFooter className="gap-2 sm:justify-between">
        <div className="flex items-center gap-2">
          <Button type="button" variant="outline" onClick={onClose}>
            {t('common.cancel', { defaultValue: 'Cancelar' })}
          </Button>
          {tenantId ? (
            <DocumentSignaturesButton
              signableType="tenant_report"
              signableId={tenantId}
              documentTitle={`Dossiê — ${inspect?.tenant?.name ?? `#${tenantId}`}`}
            />
          ) : null}
        </div>
        <Button
          type="button"
          disabled={!inspect?.can_print || sections.length === 0 || busy}
          onClick={() => void handleDownloadDossier()}
        >
          {busy ? <Loader2 className="mr-1.5 h-4 w-4 animate-spin" /> : <Download className="mr-1.5 h-4 w-4" />}
          {t('companyReports.downloadDossier', { defaultValue: 'Baixar PDF Completo' })}
        </Button>
      </DialogFooter>
    </div>
  )
}

const MONTHLY_STATUS_SELECT_CLASSES: Record<CompanyMonthlyReportStatus, string> = {
  ok: 'border-emerald-500/50 bg-emerald-500/10 text-emerald-700 dark:text-emerald-300 font-medium',
  andamento: 'border-amber-500/50 bg-amber-500/10 text-amber-700 dark:text-amber-300 font-medium',
  cancelado: 'border-rose-500/50 bg-rose-500/10 text-rose-700 dark:text-rose-300 font-medium',
}

const APPROVAL_STATUS_SELECT_CLASSES: Record<CompanyMonthlyApprovalStatus, string> = {
  autorizado: 'border-emerald-500/50 bg-emerald-500/10 text-emerald-700 dark:text-emerald-300 font-medium',
  pendente: 'border-amber-500/50 bg-amber-500/10 text-amber-700 dark:text-amber-300 font-medium',
  nao: 'border-emerald-500/50 bg-emerald-500/10 text-emerald-700 dark:text-emerald-300 font-medium',
}

interface MonthlyEntryDraft {
  status: CompanyMonthlyReportStatus
  approval_status: CompanyMonthlyApprovalStatus
  approval_status_manual: boolean
  observation: string
  situation: string
}

export interface InssApprovalReportRow {
  tenant_id: number
  name: string
  tax_id: string | null
  inss_number: string | null
  period_name: string
  period_status: string
  needs_inss?: boolean
  has_comparison: boolean
  comparison_state: 'aligned' | 'divergent' | 'not_compared' | 'not_needed'
  total_issues: number | null
  pdf_filename: string | null
  compared_at: string | null
  paying_employees: number
  non_paying_employees: number
  system_inss_3: number
  system_inss_8: number
  system_inss_11: number
  file_inss_3: number | null
  file_inss_8: number | null
  file_inss_11: number | null
  difference_11: number | null
}

export interface InssApprovalReportResponse {
  range: {
    label: string
    start_date: string
    end_date: string
    code: string
  }
  rows: InssApprovalReportRow[]
  totals: {
    companies_count: number
    companies_with_inss_count?: number
    not_needed_count?: number
    compared_count: number
    aligned_count: number
    divergent_count: number
    not_compared_count: number
    paying_employees: number
    non_paying_employees: number
    system_inss_3: number
    system_inss_8: number
    system_inss_11: number
    file_inss_11: number
  }
}

export interface CompanyPayrollReportsTabProps {
  tenants: Tenant[]
  embedded?: boolean
  controlledMode?: 'compliance' | 'monthly_companies' | 'inss_approval'
  controlledPeriodicity?: CompanyPayrollReportPeriodicity
  controlledYear?: number
  controlledMonth?: number
  controlledQuarter?: number
  controlledSemester?: number
  controlledLang?: 'bilingual' | 'pt'
  controlledSearch?: string
  controlledStatusFilter?: 'active' | 'inactive' | 'all'
  onYearChange?: (year: number) => void
  onMonthChange?: (month: number) => void
}

export function CompanyPayrollReportsTab({
  tenants,
  embedded = false,
  controlledMode,
  controlledPeriodicity,
  controlledYear,
  controlledMonth,
  controlledQuarter,
  controlledSemester,
  controlledLang,
  controlledSearch,
  controlledStatusFilter,
  onYearChange,
  onMonthChange,
}: CompanyPayrollReportsTabProps) {
  const { t, i18n } = useTranslation()
  const qc = useQueryClient()
  const [initialNow] = useState(() => new Date())
  const currentDateLabel = `${String(initialNow.getDate()).padStart(2, '0')}/${String(initialNow.getMonth() + 1).padStart(2, '0')}/${initialNow.getFullYear()}`
  const numFmt = useMemo(() => new Intl.NumberFormat(i18n.language, { maximumFractionDigits: 2 }), [i18n.language])
  const [page, setPage] = useState(1)
  const [perPage, setPerPage] = useState(20)

  const [viewMode, setViewMode] = useState<'compliance' | 'monthly_companies' | 'inss_approval' | null>(null)
  const [periodicity, setPeriodicity] = useState<CompanyPayrollReportPeriodicity>('monthly')
  const [year, setYear] = useState<number>(initialNow.getFullYear())
  const [month, setMonth] = useState<number>(initialNow.getMonth() + 1)
  const [quarter, setQuarter] = useState<number>(Math.floor(initialNow.getMonth() / 3) + 1)
  const [semester, setSemester] = useState<number>(initialNow.getMonth() < 6 ? 1 : 2)
  const [lang, setLang] = useState<'bilingual' | 'pt'>('bilingual')
  const [companySearch, setCompanySearch] = useState('')
  const [statusFilter, setStatusFilter] = useState<'active' | 'inactive' | 'all'>('active')
  const [selectedTenantIds, setSelectedTenantIds] = useState<number[]>([])
  const [monthlyDrafts, setMonthlyDrafts] = useState<Record<string, Record<number, MonthlyEntryDraft>>>({})
  const [savingMonthly, setSavingMonthly] = useState(false)

  const [dossierTargetId, setDossierTargetId] = useState<number | null>(null)
  const [bulkZipDialogOpen, setBulkZipDialogOpen] = useState(false)
  const [bulkSections, setBulkSections] = useState<CompanyDossierSection[]>(DOSSIER_SECTION_OPTIONS.map((s) => s.id))
  const [busyAction, setBusyAction] = useState<string | null>(null)
  const [expandedFinanceTenants, setExpandedFinanceTenants] = useState<Set<number>>(() => new Set())

  const toggleFinanceTenant = (tenantId: number) => {
    setExpandedFinanceTenants((prev) => {
      const next = new Set(prev)
      if (next.has(tenantId)) next.delete(tenantId)
      else next.add(tenantId)
      return next
    })
  }

  const activeViewMode = embedded ? (controlledMode ?? 'compliance') : viewMode
  const effectivePeriodicity = embedded ? (controlledPeriodicity ?? 'monthly') : periodicity
  const effectiveYear = embedded ? (controlledYear ?? initialNow.getFullYear()) : year
  const effectiveMonth = embedded ? (controlledMonth ?? initialNow.getMonth() + 1) : month
  const effectiveQuarter = embedded ? (controlledQuarter ?? Math.floor(initialNow.getMonth() / 3) + 1) : quarter
  const effectiveSemester = embedded ? (controlledSemester ?? (initialNow.getMonth() < 6 ? 1 : 2)) : semester
  const effectiveLang = embedded ? (controlledLang ?? 'bilingual') : lang
  const effectiveSearch = embedded ? (controlledSearch ?? '') : companySearch
  const effectiveStatusFilter = embedded ? (controlledStatusFilter ?? 'active') : statusFilter

  const updateYear = (nextYear: number) => {
    if (embedded && onYearChange) {
      onYearChange(nextYear)
    } else {
      setYear(nextYear)
    }
  }

  const updateMonth = (nextMonth: number) => {
    if (embedded && onMonthChange) {
      onMonthChange(nextMonth)
    } else {
      setMonth(nextMonth)
    }
  }

  const overviewParams = useMemo(() => {
    const base: Record<string, unknown> = {
      periodicity: effectivePeriodicity,
      year: effectiveYear,
    }
    if (effectivePeriodicity === 'monthly') base.month = effectiveMonth
    if (effectivePeriodicity === 'quarterly') base.quarter = effectiveQuarter
    if (effectivePeriodicity === 'semiannual') base.semester = effectiveSemester
    return base
  }, [effectivePeriodicity, effectiveYear, effectiveMonth, effectiveQuarter, effectiveSemester])

  const overviewQuery = useQuery({
    queryKey: ['superadmin', 'payroll-reports-overview', overviewParams],
    queryFn: () => api.get<CompanyPayrollOverviewResponse>('superadmin/payroll-reports/overview', overviewParams),
    staleTime: 0,
    refetchOnMount: 'always',
  })

  const isInssApprovalMode = activeViewMode === 'inss_approval'

  const inssApprovalQuery = useQuery({
    queryKey: ['superadmin', 'payroll-reports-inss-approval', effectiveYear, effectiveMonth],
    queryFn: () =>
      api.get<InssApprovalReportResponse>('superadmin/payroll-reports/inss-approval', {
        year: effectiveYear,
        month: effectiveMonth,
      }),
    enabled: isInssApprovalMode,
    staleTime: 0,
    refetchOnMount: 'always',
  })

  const tenantStatusById = useMemo(() => {
    const map = new Map<number, Tenant['status']>()
    for (const tnt of tenants) {
      map.set(tnt.id, tnt.status)
    }
    return map
  }, [tenants])

  const getCompanyStatus = (c: CompanyPayrollOverviewItem): Tenant['status'] =>
    tenantStatusById.get(c.tenant_id) ?? c.status ?? 'active'

  const overview = overviewQuery.data
  const allCompanies = useMemo(() => overview?.companies ?? [], [overview?.companies])

  const { activeCount, inactiveCount, allCount } = useMemo(() => {
    const overviewCompanies = overview?.companies
    if (overviewCompanies) {
      let active = 0
      let inactive = 0
      for (const c of overviewCompanies) {
        if ((tenantStatusById.get(c.tenant_id) ?? c.status ?? 'active') === 'active') active += 1
        else inactive += 1
      }
      return { activeCount: active, inactiveCount: inactive, allCount: overviewCompanies.length }
    }
    let active = 0
    let inactive = 0
    for (const tnt of tenants) {
      if (tnt.status === 'active') active += 1
      else inactive += 1
    }
    return { activeCount: active, inactiveCount: inactive, allCount: tenants.length }
  }, [overview?.companies, tenants, tenantStatusById])

  const statusFilteredCompanies = useMemo(() => {
    if (effectiveStatusFilter === 'all') return allCompanies
    if (effectiveStatusFilter === 'active') {
      return allCompanies.filter((c) => (tenantStatusById.get(c.tenant_id) ?? c.status ?? 'active') === 'active')
    }
    return allCompanies.filter((c) => (tenantStatusById.get(c.tenant_id) ?? c.status ?? 'active') !== 'active')
  }, [allCompanies, effectiveStatusFilter, tenantStatusById])

  const visibleCompanies = useMemo(() => {
    const q = effectiveSearch.trim().toLocaleLowerCase()
    const filtered = !q
      ? statusFilteredCompanies
      : statusFilteredCompanies.filter((c) =>
        `${c.name} ${c.tax_id ?? ''} ${c.slug}`.toLocaleLowerCase().includes(q),
      )

    return [...filtered].sort((a, b) => {
      const aActive = (tenantStatusById.get(a.tenant_id) ?? a.status ?? 'active') === 'active' ? 0 : 1
      const bActive = (tenantStatusById.get(b.tenant_id) ?? b.status ?? 'active') === 'active' ? 0 : 1
      return aActive - bActive
    })
  }, [statusFilteredCompanies, effectiveSearch, tenantStatusById])

  const validSelectedTenantIds = useMemo(() => {
    const validIds = new Set(statusFilteredCompanies.map((c) => c.tenant_id))
    return selectedTenantIds.filter((id) => validIds.has(id))
  }, [selectedTenantIds, statusFilteredCompanies])

  const selectedIdSet = useMemo(() => new Set(validSelectedTenantIds), [validSelectedTenantIds])

  const scopedCompanies = useMemo(() => {
    if (validSelectedTenantIds.length > 0) {
      return statusFilteredCompanies.filter((c) => selectedIdSet.has(c.tenant_id))
    }
    return visibleCompanies
  }, [validSelectedTenantIds.length, statusFilteredCompanies, selectedIdSet, visibleCompanies])

  const kpis = useMemo(() => {
    let companiesWithApproved = 0
    let inssPaidPeriodsCount = 0
    let inssProofAttachedCount = 0
    let totalInssIrt = 0
    let totalNet = 0
    let readyCount = 0

    for (const c of scopedCompanies) {
      if (c.has_approved_payroll) companiesWithApproved += 1
      if (c.ready_for_dossier) readyCount += 1
      inssPaidPeriodsCount += c.compliance.counts?.inss_paid ?? c.periods.filter((p) => p.inss_paid).length
      inssProofAttachedCount +=
        c.compliance.counts?.inss_payment_proof_attached ?? c.periods.filter((p) => p.inss_payment_proof_attached).length
      totalInssIrt += c.total_inss + c.total_irt
      totalNet += c.total_net
    }

    return {
      companiesTotal: scopedCompanies.length,
      companiesWithApproved,
      inssPaidPeriodsCount,
      inssProofAttachedCount,
      totalInssIrt,
      totalNet,
      readyCount,
    }
  }, [scopedCompanies])

  const exportTenantIds = useMemo(() => {
    if (validSelectedTenantIds.length > 0) return validSelectedTenantIds
    if (effectiveStatusFilter !== 'all' || effectiveSearch.trim() !== '') {
      if (isInssApprovalMode) {
        return (inssApprovalQuery.data?.rows ?? [])
          .filter((r) => {
            if (effectiveStatusFilter !== 'all') {
              const st = tenantStatusById.get(r.tenant_id) ?? 'active'
              if (effectiveStatusFilter === 'active' && st !== 'active') return false
              if (effectiveStatusFilter === 'inactive' && st === 'active') return false
            }
            const q = effectiveSearch.trim().toLowerCase()
            if (!q) return true
            return (
              r.name.toLowerCase().includes(q)
              || (r.tax_id ?? '').toLowerCase().includes(q)
              || (r.inss_number ?? '').toLowerCase().includes(q)
            )
          })
          .map((r) => r.tenant_id)
      }
      return visibleCompanies.map((c) => c.tenant_id)
    }
    return undefined
  }, [validSelectedTenantIds, effectiveStatusFilter, effectiveSearch, visibleCompanies, isInssApprovalMode, inssApprovalQuery.data?.rows, tenantStatusById])

  const allVisibleSelected =
    visibleCompanies.length > 0 && visibleCompanies.every((c) => selectedIdSet.has(c.tenant_id))
  const someVisibleSelected = visibleCompanies.some((c) => selectedIdSet.has(c.tenant_id))

  const handleStatusFilterChange = (next: 'active' | 'inactive' | 'all') => {
    setStatusFilter(next)
    setSelectedTenantIds([])
  }

  const toggleCompany = (id: number) => {
    setSelectedTenantIds((prev) => (prev.includes(id) ? prev.filter((item) => item !== id) : [...prev, id]))
  }

  const toggleSelectAllVisible = () => {
    const visibleIds = visibleCompanies.map((c) => c.tenant_id)
    if (allVisibleSelected) {
      const visibleSet = new Set(visibleIds)
      setSelectedTenantIds((prev) => prev.filter((id) => !visibleSet.has(id)))
    } else {
      setSelectedTenantIds((prev) => Array.from(new Set([...prev, ...visibleIds])))
    }
  }

  const periodKey = `${effectiveYear}-${effectiveMonth}`

  const getServerMonthlyEntry = (c: CompanyPayrollOverviewItem): MonthlyEntryDraft => ({
    status: c.monthly_report?.status ?? 'andamento',
    approval_status: c.monthly_report?.approval_status ?? 'nao',
    approval_status_manual: Boolean(c.monthly_report?.approval_status_manual),
    observation: c.monthly_report?.observation ?? '',
    situation: c.monthly_report?.situation ?? '',
  })

  const getMonthlyEntry = (c: CompanyPayrollOverviewItem): MonthlyEntryDraft =>
    monthlyDrafts[periodKey]?.[c.tenant_id] ?? getServerMonthlyEntry(c)

  const isMonthlyRowDirty = (c: CompanyPayrollOverviewItem, override?: MonthlyEntryDraft): boolean => {
    const draft = override ?? monthlyDrafts[periodKey]?.[c.tenant_id]
    if (!draft) return false
    const server = getServerMonthlyEntry(c)
    return (
      draft.status !== server.status ||
      draft.approval_status !== server.approval_status ||
      draft.observation !== server.observation ||
      draft.situation !== server.situation
    )
  }

  const dirtyMonthlyEntries = useMemo(() => {
    const periodDrafts = monthlyDrafts[periodKey]
    if (!periodDrafts) return []
    const entries: Array<{ tenant_id: number } & MonthlyEntryDraft> = []
    for (const c of allCompanies) {
      const draft = periodDrafts[c.tenant_id]
      if (!draft) continue
      const server = getServerMonthlyEntry(c)
      if (
        draft.status !== server.status ||
        draft.approval_status !== server.approval_status ||
        draft.observation !== server.observation ||
        draft.situation !== server.situation
      ) {
        entries.push({ tenant_id: c.tenant_id, ...draft })
      }
    }
    return entries
  }, [allCompanies, monthlyDrafts, periodKey])

  const monthlyKpis = useMemo(() => {
    let ok = 0
    let andamento = 0
    let cancelado = 0
    const periodDrafts = monthlyDrafts[periodKey] ?? {}
    for (const c of scopedCompanies) {
      const st = periodDrafts[c.tenant_id]?.status ?? c.monthly_report?.status ?? 'andamento'
      if (st === 'ok') ok += 1
      else if (st === 'cancelado') cancelado += 1
      else andamento += 1
    }
    return {
      total: scopedCompanies.length,
      ok,
      andamento,
      cancelado,
    }
  }, [scopedCompanies, monthlyDrafts, periodKey])

  const applySavedEntriesToCache = (savedList: Array<{ tenant_id: number; status: CompanyMonthlyReportStatus; approval_status?: CompanyMonthlyApprovalStatus | null; approval_status_manual?: boolean; observation: string; situation: string; updated_at?: string | null }>) => {
    const byTenant = new Map(savedList.map((item) => [item.tenant_id, item]))
    qc.setQueryData<CompanyPayrollOverviewResponse>(
      ['superadmin', 'payroll-reports-overview', overviewParams],
      (old) =>
        old
          ? {
            ...old,
            companies: old.companies.map((c) => {
              const saved = byTenant.get(c.tenant_id)
              if (!saved) return c
              return {
                ...c,
                monthly_report: {
                  status: saved.status,
                  approval_status: saved.approval_status ?? c.monthly_report?.approval_status ?? 'nao',
                  computed_approval_status: c.monthly_report?.computed_approval_status,
                  approval_status_manual: saved.approval_status_manual ?? c.monthly_report?.approval_status_manual ?? false,
                  observation: saved.observation ?? '',
                  situation: saved.situation ?? '',
                  updated_at: saved.updated_at ?? null,
                },
              }
            }),
          }
          : old,
    )
    setMonthlyDrafts((prev) => {
      const current = prev[periodKey]
      if (!current) return prev
      const nextPeriod = { ...current }
      for (const saved of savedList) {
        delete nextPeriod[saved.tenant_id]
      }
      return { ...prev, [periodKey]: nextPeriod }
    })
  }

  const persistMonthlyEntries = async (
    entries: Array<{ tenant_id: number } & MonthlyEntryDraft>,
    options?: { showToast?: boolean },
  ): Promise<boolean> => {
    if (entries.length === 0) return true
    setSavingMonthly(true)
    try {
      const saved = await api.put<Array<{ tenant_id: number; status: CompanyMonthlyReportStatus; approval_status?: CompanyMonthlyApprovalStatus | null; approval_status_manual?: boolean; observation: string; situation: string; updated_at?: string | null }>>(
        'superadmin/payroll-reports/monthly-companies',
        { year: effectiveYear, month: effectiveMonth, entries },
      )
      applySavedEntriesToCache(saved)
      if (options?.showToast) {
        toast.success(t('companyReports.monthlySavedToast', { defaultValue: 'Dados do formulário mensal guardados.' }))
      }
      return true
    } catch (error) {
      toast.error(getApiErrorMessage(error, t('companyReports.monthlySaveError', { defaultValue: 'Erro ao guardar dados do formulário mensal.' })))
      return false
    } finally {
      setSavingMonthly(false)
    }
  }

  const updateMonthlyDraft = (c: CompanyPayrollOverviewItem, patch: Partial<MonthlyEntryDraft>): MonthlyEntryDraft => {
    const base = getMonthlyEntry(c)
    const updated: MonthlyEntryDraft = { ...base, ...patch }
    setMonthlyDrafts((prev) => ({
      ...prev,
      [periodKey]: {
        ...(prev[periodKey] ?? {}),
        [c.tenant_id]: updated,
      },
    }))
    return updated
  }

  const currentUser = useAuthStore((s) => s.user)
  const canUpdateTenantService = hasPermission(currentUser, 'update_tenant') || (currentUser?.roles ?? []).some((r) => ['super-admin', 'super-admin-limited'].includes(r))

  const setCompanyServiceType = useMutation({
    mutationFn: ({ id, service_type }: { id: number; service_type: string | null }) =>
      api.put<Tenant>(`superadmin/tenants/${id}`, { service_type }),
    onSuccess: (_updated, variables) => {
      qc.setQueryData<CompanyPayrollOverviewResponse>(
        ['superadmin', 'payroll-reports-overview', overviewParams],
        (old) =>
          old
            ? {
              ...old,
              companies: old.companies.map((item) =>
                item.tenant_id === variables.id
                  ? { ...item, service_type: (variables.service_type as CompanyPayrollOverviewItem['service_type']) ?? null }
                  : item,
              ),
            }
            : old,
      )
      qc.invalidateQueries({ queryKey: ['superadmin', 'tenants'] })
      qc.invalidateQueries({ queryKey: ['superadmin', 'all-tenants-for-scopes'] })
      toast.success(t('superAdminPage.serviceTypeUpdated', { defaultValue: 'Serviço da empresa atualizado com sucesso.' }))
    },
    onError: (error) => toast.error(getApiErrorMessage(error, t('common.error'))),
  })

  const handleDownloadMonthlyCompaniesPdf = async () => {
    setBusyAction('monthly-companies-attachment')
    try {
      const entriesMap = new Map<number, { tenant_id: number } & MonthlyEntryDraft>()
      for (const c of scopedCompanies) {
        entriesMap.set(c.tenant_id, { tenant_id: c.tenant_id, ...getMonthlyEntry(c) })
      }
      for (const d of dirtyMonthlyEntries) {
        entriesMap.set(d.tenant_id, d)
      }
      const entries = Array.from(entriesMap.values())

      const payload = {
        year: effectiveYear,
        month: effectiveMonth,
        tenant_ids: exportTenantIds,
        entries,
        lang: effectiveLang,
        disposition: 'attachment' as const,
      }

      await api.downloadFilePost(
        'superadmin/payroll-reports/monthly-companies.pdf',
        payload,
        `formulario-acompanhamento-empresas-${effectiveYear}-${String(effectiveMonth).padStart(2, '0')}.pdf`,
      )

      applySavedEntriesToCache(
        entries.map((entry) => ({
          ...entry,
          updated_at: new Date().toISOString(),
        })),
      )
      toast.success(t('common.success'))
    } catch (error) {
      toast.error(
        getApiErrorMessage(
          error,
          t('companyReports.monthlyReportPdfError', { defaultValue: 'Erro ao gerar formulário mensal de empresas.' }),
        ),
      )
    } finally {
      setBusyAction(null)
    }
  }

  const handleDownloadGeneralSummary = async () => {
    setBusyAction('general-attachment')
    try {
      const payload = {
        periodicity: effectivePeriodicity,
        year: effectiveYear,
        month: effectivePeriodicity === 'monthly' ? effectiveMonth : undefined,
        quarter: effectivePeriodicity === 'quarterly' ? effectiveQuarter : undefined,
        semester: effectivePeriodicity === 'semiannual' ? effectiveSemester : undefined,
        tenant_ids: exportTenantIds,
        lang: effectiveLang,
        disposition: 'attachment' as const,
      }
      await api.downloadFilePost(
        'superadmin/payroll-reports/general-summary.pdf',
        payload,
        `resumo-geral-empresas-${overviewQuery.data?.range.code ?? effectiveYear}.pdf`,
      )
      toast.success(t('common.success'))
    } catch (error) {
      toast.error(getApiErrorMessage(error, t('companyReports.summaryError', { defaultValue: 'Erro ao gerar resumo geral.' })))
    } finally {
      setBusyAction(null)
    }
  }

  const handleDownloadInssApprovalPdf = async () => {
    setBusyAction('inss-approval')
    try {
      const payload = {
        year: effectiveYear,
        month: effectiveMonth,
        tenant_ids: exportTenantIds,
        lang: effectiveLang,
        disposition: 'attachment' as const,
      }
      await api.downloadFilePost(
        'superadmin/payroll-reports/inss-approval.pdf',
        payload,
        `relatorio-aprovacao-inss-${effectiveYear}-${String(effectiveMonth).padStart(2, '0')}.pdf`,
      )
      toast.success(t('common.success'))
    } catch (error) {
      toast.error(
        getApiErrorMessage(
          error,
          t('companyReports.inssApprovalError', { defaultValue: 'Erro ao gerar relatório de aprovação do INSS.' }),
        ),
      )
    } finally {
      setBusyAction(null)
    }
  }

  const handleBulkZipDownload = async () => {
    if (bulkSections.length === 0) {
      toast.error(t('companyReports.selectAtLeastOneSection', { defaultValue: 'Selecione pelo menos uma secção para incluir.' }))
      return
    }
    setBusyAction('bulk-zip')
    try {
      await api.downloadFilePost(
        'superadmin/payroll-reports/bulk-singular.zip',
        {
          tenant_ids: exportTenantIds,
          year: effectiveYear,
          month: effectiveMonth,
          sections: bulkSections,
          lang: effectiveLang,
        },
        `relatorios-empresas-${effectiveYear}-${String(effectiveMonth).padStart(2, '0')}.zip`,
      )
      setBulkZipDialogOpen(false)
      toast.success(t('companyReports.bulkZipSuccess', { defaultValue: 'Pacote ZIP de relatórios gerado com sucesso.' }))
    } catch (error) {
      toast.error(getApiErrorMessage(error, t('companyReports.bulkZipError', { defaultValue: 'Erro ao gerar pacote ZIP de relatórios.' })))
    } finally {
      setBusyAction(null)
    }
  }

  const handleRowTaxMap = async (c: CompanyPayrollOverviewItem, mapType: 'inss' | 'irt') => {
    setBusyAction(`row-${mapType}-${c.tenant_id}`)
    try {
      await api.downloadFile(
        `superadmin/payroll-reports/tenants/${c.tenant_id}/${mapType}-map.pdf`,
        `mapa-${mapType}-${c.slug}-${effectiveYear}-${String(effectiveMonth).padStart(2, '0')}.pdf`,
        {
          year: effectiveYear,
          month: effectiveMonth,
          lang: effectiveLang,
          ...(c.latest_period_id ? { period_id: c.latest_period_id } : {}),
        },
      )
      toast.success(t('common.success'))
    } catch (error) {
      toast.error(
        getApiErrorMessage(
          error,
          mapType === 'inss'
            ? t('payroll.detail.inssMapError', { defaultValue: 'Não foi possível gerar o mapa de INSS.' })
            : t('payroll.detail.irtMapError', { defaultValue: 'Não foi possível gerar o mapa de IRT.' }),
        ),
      )
    } finally {
      setBusyAction(null)
    }
  }

  const scopeBadgeLabel =
    validSelectedTenantIds.length === 1
      ? t('companyReports.scopeSingle', { defaultValue: '1 empresa (Singular)' })
      : validSelectedTenantIds.length > 1
        ? t('companyReports.scopeSelected', {
          count: validSelectedTenantIds.length,
          defaultValue: `${validSelectedTenantIds.length} selecionadas`,
        })
        : effectiveStatusFilter === 'active'
          ? t('companyReports.scopeActiveAll', { count: visibleCompanies.length, defaultValue: `Ativas (${visibleCompanies.length})` })
          : effectiveStatusFilter === 'inactive'
            ? t('companyReports.scopeInactiveAll', { count: visibleCompanies.length, defaultValue: `Inativas (${visibleCompanies.length})` })
            : t('companyReports.scopeAll', { count: visibleCompanies.length, defaultValue: `Todas (${visibleCompanies.length})` })

  const isMonthlyMode = activeViewMode === 'monthly_companies'

  const filteredInssApprovalRows = useMemo(() => {
    const rows = inssApprovalQuery.data?.rows ?? []
    const q = effectiveSearch.trim().toLowerCase()
    const filtered = rows.filter((r) => {
      if (effectiveStatusFilter !== 'all') {
        const st = tenantStatusById.get(r.tenant_id) ?? 'active'
        if (effectiveStatusFilter === 'active' && st !== 'active') return false
        if (effectiveStatusFilter === 'inactive' && st === 'active') return false
      }
      if (!q) return true
      return (
        r.name.toLowerCase().includes(q)
        || (r.tax_id ?? '').toLowerCase().includes(q)
        || (r.inss_number ?? '').toLowerCase().includes(q)
      )
    })

    return [...filtered].sort((a, b) => {
      const aActive = (tenantStatusById.get(a.tenant_id) ?? 'active') === 'active' ? 0 : 1
      const bActive = (tenantStatusById.get(b.tenant_id) ?? 'active') === 'active' ? 0 : 1
      return aActive - bActive
    })
  }, [inssApprovalQuery.data?.rows, effectiveSearch, effectiveStatusFilter, tenantStatusById])

  useEffect(() => {
    setPage(1)
  }, [
    activeViewMode,
    effectiveSearch,
    effectiveStatusFilter,
    effectiveYear,
    effectiveMonth,
    effectiveQuarter,
    effectiveSemester,
    effectivePeriodicity,
    perPage,
  ])

  const activeTotalRows = isInssApprovalMode ? filteredInssApprovalRows.length : visibleCompanies.length
  const lastPage = Math.max(1, Math.ceil(activeTotalRows / perPage))
  const safePage = Math.min(page, lastPage)
  const paginatedInssApprovalRows = useMemo(
    () => filteredInssApprovalRows.slice((safePage - 1) * perPage, safePage * perPage),
    [filteredInssApprovalRows, safePage, perPage],
  )
  const paginatedVisibleCompanies = useMemo(
    () => visibleCompanies.slice((safePage - 1) * perPage, safePage * perPage),
    [visibleCompanies, safePage, perPage],
  )

  const activeSignatureTenantId = Number(
    (scopedCompanies.length === 1 ? scopedCompanies[0]?.tenant_id : 0) ||
      localStorage.getItem('hrms_selected_tenant') ||
      currentUser?.tenant?.id ||
      scopedCompanies[0]?.tenant_id ||
      (inssApprovalQuery.data?.rows?.[0]?.tenant_id ?? 0) ||
      0,
  )

  const reportActionButtons = (
    <div className="flex flex-wrap items-center gap-2">
      {activeSignatureTenantId > 0 && (
        <DocumentSignaturesButton
          signableType="tenant_report"
          signableId={activeSignatureTenantId}
          documentTitle="Relatório de Folha"
        />
      )}
      {isInssApprovalMode ? (
        <Button
          type="button"
          size="sm"
          disabled={busyAction !== null || inssApprovalQuery.isLoading || filteredInssApprovalRows.length === 0}
          onClick={() => void handleDownloadInssApprovalPdf()}
        >
          {busyAction === 'inss-approval' ? (
            <Loader2 className="mr-1.5 h-3.5 w-3.5 animate-spin" />
          ) : (
            <ShieldCheck className="mr-1.5 h-3.5 w-3.5" />
          )}
          {t('companyReports.downloadInssApprovalPdf', { defaultValue: 'Baixar Relatório Aprovação INSS PDF' })}
          {validSelectedTenantIds.length > 0 ? ` (${validSelectedTenantIds.length})` : ''}
        </Button>
      ) : isMonthlyMode ? (
        <>
          <Button
            type="button"
            variant="outline"
            size="sm"
            disabled={savingMonthly || busyAction !== null || dirtyMonthlyEntries.length === 0}
            onClick={() => void persistMonthlyEntries(dirtyMonthlyEntries, { showToast: true })}
          >
            {savingMonthly ? <Loader2 className="mr-1.5 h-3.5 w-3.5 animate-spin" /> : <Save className="mr-1.5 h-3.5 w-3.5" />}
            {t('companyReports.monthlySaveBtn', { defaultValue: 'Guardar Alterações' })}
            {dirtyMonthlyEntries.length > 0 ? ` (${dirtyMonthlyEntries.length})` : ''}
          </Button>
          <Button
            type="button"
            size="sm"
            disabled={busyAction !== null || overviewQuery.isLoading || scopedCompanies.length === 0}
            onClick={() => void handleDownloadMonthlyCompaniesPdf()}
          >
            {busyAction === 'monthly-companies-attachment' ? (
              <Loader2 className="mr-1.5 h-3.5 w-3.5 animate-spin" />
            ) : (
              <Download className="mr-1.5 h-3.5 w-3.5" />
            )}
            {t('companyReports.downloadMonthlyCompaniesPdf', { defaultValue: 'Baixar Formulário Mensal PDF' })}
          </Button>
        </>
      ) : (
        <>
          <Button
            type="button"
            size="sm"
            disabled={busyAction !== null || overviewQuery.isLoading || scopedCompanies.length === 0}
            onClick={() => void handleDownloadGeneralSummary()}
          >
            {busyAction === 'general-attachment' ? <Loader2 className="mr-1.5 h-3.5 w-3.5 animate-spin" /> : <Download className="mr-1.5 h-3.5 w-3.5" />}
            {t('companyReports.downloadGeneralPdf', { defaultValue: 'Baixar Resumo Geral PDF' })}
          </Button>
          <Button
            type="button"
            size="sm"
            variant="secondary"
            disabled={busyAction !== null || overviewQuery.isLoading || scopedCompanies.length === 0}
            onClick={() => setBulkZipDialogOpen(true)}
          >
            <Archive className="mr-1.5 h-3.5 w-3.5" />
            {t('companyReports.bulkSingularZipBtn', {
              defaultValue: `Baixar Singulares em Massa (${localizedMonthName(effectiveMonth, i18n.language)})`,
            })}
          </Button>
        </>
      )}
    </div>
  )

  const allInssSelected =
    filteredInssApprovalRows.length > 0 && filteredInssApprovalRows.every((r) => selectedIdSet.has(r.tenant_id))
  const someInssSelected = filteredInssApprovalRows.some((r) => selectedIdSet.has(r.tenant_id))
  const toggleSelectAllInssVisible = () => {
    const visibleIds = filteredInssApprovalRows.map((r) => r.tenant_id)
    if (allInssSelected) {
      const visibleSet = new Set(visibleIds)
      setSelectedTenantIds((prev) => prev.filter((id) => !visibleSet.has(id)))
    } else {
      setSelectedTenantIds((prev) => Array.from(new Set([...prev, ...visibleIds])))
    }
  }

  const inssTotals = inssApprovalQuery.data?.totals

  const contextKpisSection = isInssApprovalMode && inssTotals ? (
    <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
      <Card>
        <CardContent className="pt-5">
          <p className="text-xs text-muted-foreground">Total Empresas / Não Precisa</p>
          <p className="mt-1 text-xl font-bold tabular-nums">
            {inssTotals.companies_count}
            <span className="ml-1.5 text-xs font-normal text-muted-foreground">
              ({inssTotals.not_needed_count ?? 0} não precisa)
            </span>
          </p>
        </CardContent>
      </Card>
      <Card>
        <CardContent className="pt-5">
          <p className="text-xs text-muted-foreground">Alinhadas / Divergentes / Pendentes</p>
          <p className="mt-1 text-xl font-bold tabular-nums">
            <span className="text-emerald-600">{inssTotals.aligned_count}</span>
            {' / '}
            <span className="text-rose-600">{inssTotals.divergent_count}</span>
            {' / '}
            <span className="text-amber-600">{inssTotals.not_compared_count}</span>
          </p>
        </CardContent>
      </Card>
      <Card>
        <CardContent className="pt-5">
          <p className="text-xs text-muted-foreground">Func. Pagam / Não Pagam INSS</p>
          <p className="mt-1 text-xl font-bold tabular-nums">
            {inssTotals.paying_employees} / {inssTotals.non_paying_employees}
          </p>
        </CardContent>
      </Card>
      <Card>
        <CardContent className="pt-5">
          <p className="text-xs text-muted-foreground">Total Sistema (11%) vs Arquivo</p>
          <p className="mt-1 text-sm font-bold tabular-nums">
            {numFmt.format(inssTotals.system_inss_11)} / {numFmt.format(inssTotals.file_inss_11)} AOA
          </p>
        </CardContent>
      </Card>
    </div>
  ) : overview ? (
    isMonthlyMode ? (
      <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
        <Card>
          <CardContent className="pt-5">
            <p className="text-xs text-muted-foreground">{t('companyReports.kpiMonthlyTotal', { defaultValue: 'Empresas no Formulário' })}</p>
            <p className="mt-1 text-xl font-bold tabular-nums">{monthlyKpis.total}</p>
          </CardContent>
        </Card>
        <Card>
          <CardContent className="pt-5">
            <p className="text-xs text-muted-foreground">{t('companyReports.kpiMonthlyOk', { defaultValue: 'Estado: Ok' })}</p>
            <p className="mt-1 text-xl font-bold tabular-nums text-emerald-600">{monthlyKpis.ok}</p>
          </CardContent>
        </Card>
        <Card>
          <CardContent className="pt-5">
            <p className="text-xs text-muted-foreground">{t('companyReports.kpiMonthlyProgress', { defaultValue: 'Estado: Andamento' })}</p>
            <p className="mt-1 text-xl font-bold tabular-nums text-amber-600">{monthlyKpis.andamento}</p>
          </CardContent>
        </Card>
        <Card>
          <CardContent className="pt-5">
            <p className="text-xs text-muted-foreground">{t('companyReports.kpiMonthlyCancelled', { defaultValue: 'Estado: Cancelado' })}</p>
            <p className="mt-1 text-xl font-bold tabular-nums text-rose-600">{monthlyKpis.cancelado}</p>
          </CardContent>
        </Card>
      </div>
    ) : (
      <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
        <Card>
          <CardContent className="pt-5">
            <p className="text-xs text-muted-foreground">{t('companyReports.kpiApproved', { defaultValue: 'Empresas c/ Folha Aprovada' })}</p>
            <p className="mt-1 text-xl font-bold tabular-nums">
              {kpis.companiesWithApproved} / {kpis.companiesTotal}
            </p>
          </CardContent>
        </Card>
        <Card>
          <CardContent className="pt-5">
            <p className="text-xs text-muted-foreground">{t('companyReports.kpiInssPaid', { defaultValue: 'INSS Pago / Comprovativos' })}</p>
            <p className="mt-1 text-xl font-bold tabular-nums">
              {kpis.inssPaidPeriodsCount} / {kpis.inssProofAttachedCount}
            </p>
          </CardContent>
        </Card>
        <Card>
          <CardContent className="pt-5">
            <p className="text-xs text-muted-foreground">{t('companyReports.kpiTotalInssIrt', { defaultValue: 'Total INSS + IRT' })}</p>
            <p className="mt-1 text-xl font-bold tabular-nums">
              {numFmt.format(kpis.totalInssIrt)} AOA
            </p>
          </CardContent>
        </Card>
        <Card>
          <CardContent className="pt-5">
            <p className="text-xs text-muted-foreground">{t('companyReports.kpiTotalNet', { defaultValue: 'Total Salário Líquido' })}</p>
            <p className="mt-1 text-xl font-bold tabular-nums text-emerald-600">
              {numFmt.format(kpis.totalNet)} AOA
            </p>
          </CardContent>
        </Card>
      </div>
    )
  ) : null

  return (
    <div className="space-y-4">
      {!embedded && (
        <Card>
          <CardHeader className="pb-3">
            <div className="flex flex-wrap items-start justify-between gap-3">
              <div>
                <CardTitle className="flex items-center gap-2 text-base">
                  <FileSpreadsheet className="h-4 w-4 text-primary" />
                  {t('companyReports.tabTitle', { defaultValue: 'Relatórios Gerais, Dossiês por Empresa & Estados INSS' })}
                </CardTitle>
                <CardDescription>
                  {t('companyReports.tabDescription', {
                    defaultValue: 'Consulte o estado de envio/pagamento de todas as empresas ou selecione empresas específicas. Gere o PDF de Resumo Geral (mensal, trimestral, semestral ou anual) ou baixe dossiês completos singulares em massa.',
                  })}
                </CardDescription>
              </div>
              {viewMode !== null && (
                <Badge variant="outline" className="text-xs">
                  {scopeBadgeLabel}
                </Badge>
              )}
            </div>
          </CardHeader>
          <CardContent className="pt-0">
            <div className="flex flex-wrap items-center gap-2 border-t pt-3">
              <Button
                type="button"
                variant={viewMode === 'compliance' ? 'default' : 'outline'}
                size="sm"
                disabled={busyAction !== null}
                onClick={() => setViewMode('compliance')}
              >
                <FileSpreadsheet className="mr-1.5 h-3.5 w-3.5" />
                {t('companyReports.monthlyReportModeBtn', { defaultValue: 'Relatório Mensal' })}
              </Button>
              <Button
                type="button"
                variant={viewMode === 'monthly_companies' ? 'default' : 'outline'}
                size="sm"
                disabled={busyAction !== null}
                onClick={() => {
                  if (periodicity !== 'monthly') {
                    setPeriodicity('monthly')
                  }
                  setViewMode('monthly_companies')
                }}
              >
                <ClipboardList className="mr-1.5 h-3.5 w-3.5" />
                {t('companyReports.monthlyFormModeBtn', { defaultValue: 'Formulário Mensal' })}
              </Button>
              <Button
                type="button"
                variant={viewMode === 'inss_approval' ? 'default' : 'outline'}
                size="sm"
                disabled={busyAction !== null}
                onClick={() => {
                  if (periodicity !== 'monthly') {
                    setPeriodicity('monthly')
                  }
                  setViewMode('inss_approval')
                }}
              >
                <ShieldCheck className="mr-1.5 h-3.5 w-3.5" />
                {t('companyReports.inssApprovalModeBtn', { defaultValue: 'Relatório Aprovação INSS' })}
              </Button>
            </div>
          </CardContent>
        </Card>
      )}

      {!embedded && viewMode === null ? (
        <Card>
          <CardContent className="flex flex-col items-center justify-center gap-3 py-12 text-center">
            <FileSpreadsheet className="h-10 w-10 text-muted-foreground/60" />
            <div className="space-y-1">
              <p className="text-sm font-medium text-foreground">
                {t('companyReports.selectContextPromptTitle', { defaultValue: 'Selecione o tipo de documento' })}
              </p>
              <p className="max-w-md text-xs text-muted-foreground">
                {t('companyReports.selectContextPromptDescription', {
                  defaultValue: 'Escolha Formulário Mensal ou Relatório Mensal acima para abrir a tabela correspondente.',
                })}
              </p>
            </div>
          </CardContent>
        </Card>
      ) : (
        <>
          {contextKpisSection}

          {embedded && (
            <div className="flex flex-wrap items-center justify-between gap-2 rounded-md border bg-muted/20 px-3 py-2">
              <div className="flex flex-wrap items-center gap-2 text-xs text-muted-foreground">
                <Badge variant="outline" className="text-xs">
                  {scopeBadgeLabel}
                </Badge>
                {validSelectedTenantIds.length > 0 && (
                  <Button
                    type="button"
                    size="sm"
                    variant="ghost"
                    className="h-7 px-2 text-xs"
                    onClick={() => setSelectedTenantIds([])}
                  >
                    {t('companyReports.clearSelection', { defaultValue: 'Limpar seleção' })} ({validSelectedTenantIds.length})
                  </Button>
                )}
                {overview ? (
                  <span>
                    {overview.range.label} · {overview.range.start_date} → {overview.range.end_date}
                  </span>
                ) : null}
              </div>
              {reportActionButtons}
            </div>
          )}

          <div
            className={
              embedded
                ? 'overflow-hidden rounded-md border'
                : 'overflow-hidden rounded-xl border bg-card text-card-foreground shadow-sm'
            }
          >
            {!embedded && (
              <div className="space-y-3 border-b p-4">
                <div className="flex flex-wrap items-center justify-between gap-2">
                  <div className="relative min-w-[220px] flex-1">
                    <Search className="pointer-events-none absolute left-2.5 top-1/2 h-3.5 w-3.5 -translate-y-1/2 text-muted-foreground" />
                    <Input
                      value={companySearch}
                      onChange={(e) => setCompanySearch(e.target.value)}
                      placeholder={t('superAdminPage.searchCompanies', { defaultValue: 'Pesquisar empresas por nome ou NIF...' })}
                      className="h-9 pl-8 text-xs"
                    />
                  </div>
                  <div className="flex flex-wrap items-center gap-2">
                    <div className="inline-flex rounded-md border bg-muted/40 p-0.5">
                      <Button
                        type="button"
                        size="sm"
                        variant={statusFilter === 'active' ? 'default' : 'ghost'}
                        className="h-7 px-2.5 text-xs"
                        onClick={() => handleStatusFilterChange('active')}
                      >
                        {t('companyReports.statusFilterActive', { defaultValue: 'Ativas' })} ({activeCount})
                      </Button>
                      <Button
                        type="button"
                        size="sm"
                        variant={statusFilter === 'inactive' ? 'default' : 'ghost'}
                        className="h-7 px-2.5 text-xs"
                        onClick={() => handleStatusFilterChange('inactive')}
                      >
                        {t('companyReports.statusFilterInactive', { defaultValue: 'Inativas' })} ({inactiveCount})
                      </Button>
                      <Button
                        type="button"
                        size="sm"
                        variant={statusFilter === 'all' ? 'default' : 'ghost'}
                        className="h-7 px-2.5 text-xs"
                        onClick={() => handleStatusFilterChange('all')}
                      >
                        {t('companyReports.statusFilterAll', { defaultValue: 'Todas' })} ({allCount})
                      </Button>
                    </div>
                    {validSelectedTenantIds.length > 0 && (
                      <Button
                        type="button"
                        size="sm"
                        variant="ghost"
                        className="h-8 text-xs"
                        onClick={() => setSelectedTenantIds([])}
                      >
                        {t('companyReports.clearSelection', { defaultValue: 'Limpar seleção' })} ({validSelectedTenantIds.length})
                      </Button>
                    )}
                  </div>
                </div>

                <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
                  <div className="space-y-1">
                    <Label className="text-xs">{t('companyReports.periodicity', { defaultValue: 'Periodicidade' })}</Label>
                    <select
                      className="h-9 w-full rounded-md border border-input bg-background px-2.5 text-xs"
                      value={periodicity}
                      onChange={(e) => {
                        const next = e.target.value as CompanyPayrollReportPeriodicity
                        setPeriodicity(next)
                        if (next !== 'monthly' && viewMode === 'monthly_companies') {
                          setViewMode('compliance')
                        }
                      }}
                    >
                      <option value="monthly">{t('companyReports.periodicities.monthly', { defaultValue: 'Mensal' })}</option>
                      <option value="quarterly">{t('companyReports.periodicities.quarterly', { defaultValue: 'Trimestral' })}</option>
                      <option value="semiannual">{t('companyReports.periodicities.semiannual', { defaultValue: 'Semestral' })}</option>
                      <option value="annual">{t('companyReports.periodicities.annual', { defaultValue: 'Anual' })}</option>
                    </select>
                  </div>

                  <div className="space-y-1">
                    <Label className="text-xs">{t('payroll.periodsPage.year', { defaultValue: 'Ano' })}</Label>
                    <Input
                      type="number"
                      min={2000}
                      max={2100}
                      className="h-9 text-xs"
                      value={year}
                      onChange={(e) => setYear(Number(e.target.value) || initialNow.getFullYear())}
                    />
                  </div>

                  {periodicity === 'monthly' && (
                    <div className="space-y-1">
                      <Label className="text-xs">{t('schedules.month', { defaultValue: 'Mês' })}</Label>
                      <select
                        className="h-9 w-full rounded-md border border-input bg-background px-2.5 text-xs"
                        value={month}
                        onChange={(e) => setMonth(Number(e.target.value))}
                      >
                        {MONTHS.map((m) => (
                          <option key={m.value} value={m.value}>
                            {localizedMonthName(m.value, i18n.language)}
                          </option>
                        ))}
                      </select>
                    </div>
                  )}

                  {periodicity === 'quarterly' && (
                    <div className="space-y-1">
                      <Label className="text-xs">{t('companyReports.quarter', { defaultValue: 'Trimestre' })}</Label>
                      <select
                        className="h-9 w-full rounded-md border border-input bg-background px-2.5 text-xs"
                        value={quarter}
                        onChange={(e) => setQuarter(Number(e.target.value))}
                      >
                        <option value={1}>1º Trimestre (Jan – Mar)</option>
                        <option value={2}>2º Trimestre (Abr – Jun)</option>
                        <option value={3}>3º Trimestre (Jul – Set)</option>
                        <option value={4}>4º Trimestre (Out – Dez)</option>
                      </select>
                    </div>
                  )}

                  {periodicity === 'semiannual' && (
                    <div className="space-y-1">
                      <Label className="text-xs">{t('companyReports.semester', { defaultValue: 'Semestre' })}</Label>
                      <select
                        className="h-9 w-full rounded-md border border-input bg-background px-2.5 text-xs"
                        value={semester}
                        onChange={(e) => setSemester(Number(e.target.value))}
                      >
                        <option value={1}>1º Semestre (Jan – Jun)</option>
                        <option value={2}>2º Semestre (Jul – Dez)</option>
                      </select>
                    </div>
                  )}

                  <div className="space-y-1">
                    <Label className="text-xs">{t('companyReports.pdfLanguage', { defaultValue: 'Idioma PDF' })}</Label>
                    <select
                      className="h-9 w-full rounded-md border border-input bg-background px-2.5 text-xs"
                      value={lang}
                      onChange={(e) => setLang(e.target.value as 'bilingual' | 'pt')}
                    >
                      <option value="bilingual">{t('pdfLanguage.bilingual', { defaultValue: 'Bilingue (PT + 中文)' })}</option>
                      <option value="pt">{t('pdfLanguage.portuguese', { defaultValue: 'Português (PT)' })}</option>
                    </select>
                  </div>
                </div>

                <div className="flex flex-wrap items-center justify-between gap-2 border-t pt-3">
                  <div className="flex flex-wrap items-center gap-2 text-xs text-muted-foreground">
                    <Badge variant="outline" className="text-xs">
                      {scopeBadgeLabel}
                    </Badge>
                    {overview ? (
                      <span>
                        {overview.range.label} · {overview.range.start_date} → {overview.range.end_date}
                      </span>
                    ) : null}
                  </div>
                  {reportActionButtons}
                </div>
              </div>
            )}

            {isMonthlyMode && (
              <div className="flex flex-wrap items-center justify-between gap-2 border-b bg-primary/5 px-4 py-2 text-xs">
                <span className="font-semibold text-foreground">
                  {t('companyReports.trackingFormTitle', {
                    defaultValue: 'Formulário de Acompanhamento das Empresas',
                  })}
                </span>
                <span className="text-muted-foreground">
                  {t('companyReports.trackingFormSubtitle', {
                    defaultValue: 'Preencha Estado, Observação e Situação; o PDF acompanha o idioma selecionado (PT ou Bilíngue).',
                  })}
                </span>
              </div>
            )}
            {isInssApprovalMode ? (
              inssApprovalQuery.isLoading ? (
                <div className="flex justify-center py-10">
                  <Loader2 className="h-5 w-5 animate-spin text-muted-foreground" />
                </div>
              ) : (
                <div className="overflow-x-auto">
                  <table className="w-full text-xs">
                    <thead className="border-b bg-muted/50 text-left text-[11px] uppercase tracking-wider text-muted-foreground">
                      <tr>
                        <th className="w-10 px-3 py-2.5">
                          <input
                            type="checkbox"
                            className="h-4 w-4 cursor-pointer accent-primary"
                            aria-label="Selecionar todas as empresas visíveis"
                            ref={(el) => {
                              if (el) el.indeterminate = someInssSelected && !allInssSelected
                            }}
                            checked={allInssSelected}
                            onChange={toggleSelectAllInssVisible}
                          />
                        </th>
                        <th className="px-3 py-2.5 font-medium">Empresa</th>
                        <th className="px-3 py-2.5 font-medium">Estado Comparação ({localizedMonthName(effectiveMonth, i18n.language)}/{effectiveYear})</th>
                        <th className="px-3 py-2.5 text-center font-medium">Pagam INSS</th>
                        <th className="px-3 py-2.5 text-center font-medium">Não Pagam</th>
                        <th className="px-3 py-2.5 text-right font-medium">Sistema 3%</th>
                        <th className="px-3 py-2.5 text-right font-medium">Sistema 8%</th>
                        <th className="px-3 py-2.5 text-right font-medium">Sistema Total (11%)</th>
                        <th className="px-3 py-2.5 text-right font-medium">Arquivo Comparação</th>
                        <th className="px-3 py-2.5 text-right font-medium">Diferença</th>
                      </tr>
                    </thead>
                    <tbody className="divide-y">
                      {paginatedInssApprovalRows.map((row) => {
                        const isSelected = selectedIdSet.has(row.tenant_id)
                        return (
                        <tr key={row.tenant_id} className={isSelected ? 'bg-primary/5 hover:bg-primary/10' : 'hover:bg-muted/30'}>
                          <td className="w-10 px-3 py-2.5">
                            <input
                              type="checkbox"
                              className="h-4 w-4 cursor-pointer accent-primary"
                              checked={isSelected}
                              aria-label={`Selecionar ${row.name}`}
                              onChange={() => toggleCompany(row.tenant_id)}
                            />
                          </td>
                          <td className="px-3 py-2.5">
                            <Link
                              to={`/admin/tenants/${row.tenant_id}`}
                              className="font-medium text-foreground hover:text-primary hover:underline"
                            >
                              {row.name}
                            </Link>
                            <p className="font-mono text-[10px] text-muted-foreground">
                              {row.tax_id ? `NIF: ${row.tax_id}` : ''}
                              {row.tax_id && row.inss_number ? ' · ' : ''}
                              {row.inss_number ? `NISS: ${row.inss_number}` : ''}
                            </p>
                          </td>
                          <td className="px-3 py-2.5">
                            {row.comparison_state === 'not_needed' ? (
                              <Badge variant="secondary" className="text-[10px]">
                                Não precisa
                              </Badge>
                            ) : row.comparison_state === 'aligned' ? (
                              <Badge className="bg-emerald-500/15 text-emerald-700 hover:bg-emerald-500/15 text-[10px]">
                                Alinhado / Aprovado
                              </Badge>
                            ) : row.comparison_state === 'divergent' ? (
                              <Badge className="bg-rose-500/15 text-rose-700 hover:bg-rose-500/15 text-[10px]">
                                Divergências ({row.total_issues})
                              </Badge>
                            ) : (
                              <Badge className="bg-amber-500/15 text-amber-700 hover:bg-amber-500/15 text-[10px]">
                                Não comparado
                              </Badge>
                            )}
                            {row.has_comparison && (
                              <p className="mt-0.5 text-[10px] text-muted-foreground">
                                {row.pdf_filename ?? 'Ficheiro INSS'} ({row.compared_at})
                              </p>
                            )}
                          </td>
                          <td className="px-3 py-2.5 text-center font-semibold tabular-nums">{row.paying_employees}</td>
                          <td className="px-3 py-2.5 text-center tabular-nums text-muted-foreground">{row.non_paying_employees}</td>
                          <td className="px-3 py-2.5 text-right tabular-nums">{numFmt.format(row.system_inss_3)}</td>
                          <td className="px-3 py-2.5 text-right tabular-nums">{numFmt.format(row.system_inss_8)}</td>
                          <td className="px-3 py-2.5 text-right font-semibold tabular-nums">{numFmt.format(row.system_inss_11)}</td>
                          <td className="px-3 py-2.5 text-right font-semibold tabular-nums">
                            {row.file_inss_11 !== null ? numFmt.format(row.file_inss_11) : '—'}
                          </td>
                          <td className="px-3 py-2.5 text-right tabular-nums">
                            {row.difference_11 !== null ? (
                              Math.abs(row.difference_11) < 0.01 ? (
                                <span className="text-emerald-600">0,00</span>
                              ) : (
                                <span className="font-semibold text-rose-600">{numFmt.format(row.difference_11)}</span>
                              )
                            ) : (
                              '—'
                            )}
                          </td>
                        </tr>
                        )
                      })}
                      {filteredInssApprovalRows.length === 0 && (
                        <tr>
                          <td colSpan={10} className="px-3 py-8 text-center text-muted-foreground">
                            Nenhuma empresa encontrada com os filtros atuais.
                          </td>
                        </tr>
                      )}
                    </tbody>
                  </table>
                </div>
              )
            ) : overviewQuery.isLoading ? (
              <div className="flex justify-center py-10">
                <Loader2 className="h-5 w-5 animate-spin text-muted-foreground" />
              </div>
            ) : (
              <div className="overflow-x-auto">
                <table className="w-full text-xs">
                  <thead className="bg-muted/50 text-left text-muted-foreground">
                    <tr>
                      <th className="w-10 px-3 py-2.5">
                        <input
                          ref={(el) => {
                            if (el) el.indeterminate = someVisibleSelected && !allVisibleSelected
                          }}
                          type="checkbox"
                          className="h-4 w-4 cursor-pointer accent-primary"
                          checked={allVisibleSelected}
                          disabled={visibleCompanies.length === 0}
                          aria-label={t('companyReports.selectAllVisible', { defaultValue: 'Selecionar todas as empresas listadas' })}
                          onChange={toggleSelectAllVisible}
                        />
                      </th>
                      {isMonthlyMode ? (
                        <>
                          <th className="w-12 px-3 py-2.5 text-center font-medium">{t('companyReports.colNumber', { defaultValue: 'Nº' })}</th>
                          <th className="w-28 px-3 py-2.5 text-center font-medium">{t('companyReports.colDate', { defaultValue: 'Data' })}</th>
                          <th className="px-3 py-2.5 font-medium">{t('superAdminPage.companyLabel', { defaultValue: 'Empresa' })}</th>
                          <th className="min-w-[220px] px-3 py-2.5 font-medium">{t('companyReports.colServiceProvided', { defaultValue: 'Serviço Prestado' })}</th>
                          <th className="w-40 px-3 py-2.5 font-medium">{t('companyReports.colState', { defaultValue: 'Estado' })}</th>
                          <th className="min-w-[220px] px-3 py-2.5 font-medium">{t('companyReports.colObservation', { defaultValue: 'Observação' })}</th>
                          <th className="min-w-[200px] px-3 py-2.5 font-medium">{t('companyReports.colSituation', { defaultValue: 'Situação' })}</th>
                        </>
                      ) : (
                        <>
                          <th className="px-3 py-2.5 font-medium">{t('superAdminPage.companyLabel', { defaultValue: 'Empresa' })}</th>
                          <th className="px-3 py-2.5 text-center font-medium">{t('companyReports.colPeriods', { defaultValue: 'Folhas' })}</th>
                          <th className="px-3 py-2.5 text-center font-medium">{t('payrollReport.short.inss_guide', { defaultValue: 'Guia INSS' })}</th>
                          <th className="px-3 py-2.5 text-center font-medium">{t('payrollReport.short.inss_proof', { defaultValue: 'Comp. INSS' })}</th>
                          <th className="px-3 py-2.5 text-center font-medium">{t('payrollReport.short.inss_paid', { defaultValue: 'Situação de pagamento' })}</th>
                          <th className="px-3 py-2.5 text-center font-medium">{t('payrollReport.short.payslips', { defaultValue: 'Recibo de salário' })}</th>
                          <th className="px-3 py-2.5 text-center font-medium">{t('payrollReport.short.sheet', { defaultValue: 'Folha' })}</th>
                          <th className="px-3 py-2.5 text-center font-medium">{t('payrollReport.short.summary', { defaultValue: 'Resumo' })}</th>
                          <th className="w-36 px-3 py-2.5 font-medium">{t('companyReports.colApprovalStatus', { defaultValue: 'Situação de Aprovação' })}</th>
                          <th className="min-w-[175px] px-3 py-2.5 font-medium">{t('companyReports.colInssTotals', { defaultValue: 'INSS (Sistema vs PDF)' })}</th>
                          <th className="px-3 py-2.5 text-right font-medium">{t('payroll.periodsPage.netTotal', { defaultValue: 'Líquido' })}</th>
                          <th className="px-3 py-2.5 text-right font-medium">{t('common.actions', { defaultValue: 'Ações' })}</th>
                        </>
                      )}
                    </tr>
                  </thead>
                  <tbody className="divide-y divide-border">
                    {paginatedVisibleCompanies.map((c: CompanyPayrollOverviewItem, idx: number) => {
                      const isSelected = selectedIdSet.has(c.tenant_id)
                      const companyStatus = getCompanyStatus(c)
                      const monthlyEntry = getMonthlyEntry(c)
                      const companyCell = (
                        <td className="px-3 py-2.5 align-top">
                          <div className="flex items-center gap-2">
                            <Building2 className="h-3.5 w-3.5 shrink-0 text-primary" />
                            <div>
                              <div className="flex flex-wrap items-center gap-1.5">
                                <Link
                                  to={`/admin/tenants/${c.tenant_id}`}
                                  className="font-medium text-foreground hover:text-primary hover:underline"
                                >
                                  {c.name}
                                </Link>
                                {companyStatus !== 'active' && (
                                  <Badge
                                    variant={companyStatus === 'suspended' ? 'warning' : 'secondary'}
                                    className="px-1.5 py-0 text-[10px]"
                                  >
                                    {t(`superAdminPage.tenantStatuses.${companyStatus}`, { defaultValue: companyStatus })}
                                  </Badge>
                                )}
                              </div>
                              <p className="font-mono text-[10px] text-muted-foreground">
                                NIF: {c.tax_id || '—'} · {c.employees_count} func.
                              </p>
                            </div>
                          </div>
                        </td>
                      )
                      return (
                        <tr key={c.tenant_id} className={isSelected ? 'bg-primary/5 hover:bg-primary/10' : 'hover:bg-muted/30'}>
                          <td className="w-10 px-3 py-2.5 align-top">
                            <input
                              type="checkbox"
                              className="h-4 w-4 cursor-pointer accent-primary"
                              checked={isSelected}
                              aria-label={t('companyReports.selectCompany', {
                                name: c.name,
                                defaultValue: `Selecionar ${c.name}`,
                              })}
                              onChange={() => toggleCompany(c.tenant_id)}
                            />
                          </td>
                          {isMonthlyMode && monthlyEntry ? (
                            <>
                              <td className="px-3 py-2.5 text-center align-top font-mono text-xs tabular-nums text-muted-foreground">
                                {(safePage - 1) * perPage + idx + 1}
                              </td>
                              <td className="px-3 py-2.5 text-center align-top font-mono text-xs whitespace-nowrap text-muted-foreground">
                                {currentDateLabel}
                              </td>
                              {companyCell}
                              <td className="px-3 py-2.5 align-top">
                                {canUpdateTenantService ? (
                                  <select
                                    aria-label={`${t('companyReports.colServiceProvided', { defaultValue: 'Serviço Prestado' })} — ${c.name}`}
                                    className="h-8 w-full min-w-[210px] rounded-md border border-input bg-background px-2 text-xs"
                                    value={c.service_type ?? ''}
                                    disabled={setCompanyServiceType.isPending}
                                    onChange={(e) =>
                                      setCompanyServiceType.mutate({
                                        id: c.tenant_id,
                                        service_type: e.target.value || null,
                                      })
                                    }
                                  >
                                    <option value="">{t('superAdminPage.noServiceOption', { defaultValue: 'Sem serviço' })}</option>
                                    {COMPANY_SERVICE_OPTIONS.map((option) => (
                                      <option key={option.value} value={option.value}>
                                        {option.label}
                                      </option>
                                    ))}
                                  </select>
                                ) : (
                                  <span className="inline-flex items-center rounded-md border border-border/70 bg-muted/40 px-2 py-1 text-xs font-medium whitespace-nowrap text-foreground">
                                    {(c.service_type && COMPANY_SERVICE_LABELS[c.service_type]) ||
                                      t('companyReports.serviceProvidedValue', { defaultValue: 'Serviço de Recursos Humanos - Mensal' })}
                                  </span>
                                )}
                              </td>
                              <td className="px-3 py-2.5 align-top">
                                <select
                                  aria-label={`${t('companyReports.colState', { defaultValue: 'Estado' })} — ${c.name}`}
                                  className={`h-8 w-full rounded-md border px-2 text-xs ${MONTHLY_STATUS_SELECT_CLASSES[monthlyEntry.status]}`}
                                  value={monthlyEntry.status}
                                  onChange={(e) => {
                                    const nextStatus = e.target.value as CompanyMonthlyReportStatus
                                    const updated = updateMonthlyDraft(c, { status: nextStatus })
                                    void persistMonthlyEntries([{ tenant_id: c.tenant_id, ...updated }])
                                  }}
                                >
                                  <option value="andamento">
                                    {t('companyReports.monthlyStates.andamento', { defaultValue: 'Andamento' })}
                                  </option>
                                  <option value="cancelado">
                                    {t('companyReports.monthlyStates.cancelado', { defaultValue: 'Cancelado' })}
                                  </option>
                                  <option value="ok">
                                    {t('companyReports.monthlyStates.ok', { defaultValue: 'Ok' })}
                                  </option>
                                </select>
                              </td>
                              <td className="px-3 py-2.5 align-top">
                                <textarea
                                  rows={2}
                                  aria-label={`${t('companyReports.colObservation', { defaultValue: 'Observação' })} — ${c.name}`}
                                  className="w-full min-w-[200px] resize-y rounded-md border border-input bg-background px-2.5 py-1.5 text-xs focus-visible:outline-none focus-visible:ring-1 focus-visible:ring-ring"
                                  value={monthlyEntry.observation}
                                  placeholder={t('companyReports.observationPlaceholder', { defaultValue: 'Inserir observação...' })}
                                  onChange={(e) => {
                                    updateMonthlyDraft(c, { observation: e.target.value })
                                  }}
                                  onBlur={(e) => {
                                    const current: MonthlyEntryDraft = { ...monthlyEntry, observation: e.target.value }
                                    if (isMonthlyRowDirty(c, current)) {
                                      void persistMonthlyEntries([{ tenant_id: c.tenant_id, ...current }])
                                    }
                                  }}
                                />
                              </td>
                              <td className="px-3 py-2.5 align-top">
                                <textarea
                                  rows={2}
                                  aria-label={`${t('companyReports.colSituation', { defaultValue: 'Situação' })} — ${c.name}`}
                                  className="w-full min-w-[180px] resize-y rounded-md border border-input bg-background px-2.5 py-1.5 text-xs focus-visible:outline-none focus-visible:ring-1 focus-visible:ring-ring"
                                  value={monthlyEntry.situation}
                                  placeholder={t('companyReports.situationPlaceholder', { defaultValue: 'Inserir situação...' })}
                                  onChange={(e) => {
                                    updateMonthlyDraft(c, { situation: e.target.value })
                                  }}
                                  onBlur={(e) => {
                                    const current: MonthlyEntryDraft = { ...monthlyEntry, situation: e.target.value }
                                    if (isMonthlyRowDirty(c, current)) {
                                      void persistMonthlyEntries([{ tenant_id: c.tenant_id, ...current }])
                                    }
                                  }}
                                />
                              </td>
                            </>
                          ) : (
                            <>
                              {companyCell}
                              <td className="px-3 py-2.5 text-center tabular-nums">{c.periods_count}</td>
                              {!c.has_approved_payroll ? (
                                <td colSpan={6} className="px-3 py-2.5 text-center text-muted-foreground">
                                  {t('companyReports.noApprovedInPeriod', { defaultValue: 'Sem folha aprovada neste período' })}
                                </td>
                              ) : (
                                <>
                                  <td className="px-3 py-2.5 text-center">
                                    <BoolBadge
                                      ok={c.compliance.inss_guide_sent}
                                      notNeeded={c.compliance.inss_guide_not_needed}
                                      trueText="Sim"
                                      falseText="Não"
                                    />
                                  </td>
                                  <td className="px-3 py-2.5 text-center">
                                    <BoolBadge
                                      ok={c.compliance.inss_payment_proof_sent}
                                      notNeeded={c.compliance.inss_payment_proof_sent_not_needed}
                                      trueText="Sim"
                                      falseText="Não"
                                    />
                                  </td>
                                  <td className="px-3 py-2.5 text-center">
                                    <BoolBadge
                                      ok={c.compliance.inss_paid}
                                      notNeeded={c.compliance.inss_paid_not_needed}
                                      trueText="Pago"
                                      falseText="Não"
                                    />
                                  </td>
                                  <td className="px-3 py-2.5 text-center">
                                    <BoolBadge
                                      ok={c.compliance.payslips_summary_sent}
                                      notNeeded={c.compliance.payslips_summary_not_needed}
                                      trueText="Sim"
                                      falseText="Não"
                                    />
                                  </td>
                                  <td className="px-3 py-2.5 text-center">
                                    <BoolBadge
                                      ok={c.compliance.payroll_sheet_sent}
                                      notNeeded={c.compliance.payroll_sheet_not_needed}
                                      trueText="Sim"
                                      falseText="Não"
                                    />
                                  </td>
                                  <td className="px-3 py-2.5 text-center">
                                    <BoolBadge ok={c.compliance.is_summary_complete} trueText="Concluído" falseText="Pendente" />
                                  </td>
                                </>
                              )}
                              <td className="px-3 py-2.5 align-top">
                                <select
                                  aria-label={`${t('companyReports.colApprovalStatus', { defaultValue: 'Situação de Aprovação' })} — ${c.name}`}
                                  className={`h-8 w-full min-w-[125px] rounded-md border px-2 text-xs ${APPROVAL_STATUS_SELECT_CLASSES[monthlyEntry.approval_status]}`}
                                  value={monthlyEntry.approval_status}
                                  onChange={(e) => {
                                    const nextApproval = e.target.value as CompanyMonthlyApprovalStatus
                                    const updated = updateMonthlyDraft(c, {
                                      approval_status: nextApproval,
                                      approval_status_manual: true,
                                    })
                                    void persistMonthlyEntries([{ tenant_id: c.tenant_id, ...updated }])
                                  }}
                                >
                                  <option value="pendente">
                                    {t('companyReports.approvalStates.pendente', { defaultValue: 'Pendente' })}
                                  </option>
                                  <option value="autorizado">
                                    {t('companyReports.approvalStates.autorizado', { defaultValue: 'Autorizado' })}
                                  </option>
                                  <option value="nao">
                                    {t('companyReports.approvalStates.nao', { defaultValue: 'Não precisa' })}
                                  </option>
                                </select>
                              </td>
                              <td className="px-3 py-2.5 align-top">
                                <div className="space-y-0.5 text-[11px]">
                                  <div className="flex items-center justify-between gap-2">
                                    <span className="text-muted-foreground">Sistema:</span>
                                    <span className="font-mono font-medium">{numFmt.format(c.total_inss)}</span>
                                  </div>
                                  <div className="flex items-center justify-between gap-2">
                                    <span className="text-muted-foreground">PDF INSS:</span>
                                    <span className="font-mono font-medium">
                                      {c.inss_comparison ? numFmt.format(c.inss_comparison.pdf_total_inss) : '—'}
                                    </span>
                                  </div>
                                  <div>
                                    {c.inss_comparison ? (
                                      <Badge
                                        variant="outline"
                                        className={
                                          c.inss_comparison.is_equal
                                            ? 'border-emerald-500/40 bg-emerald-500/10 text-emerald-700 dark:text-emerald-300 text-[10px]'
                                            : 'border-rose-500/40 bg-rose-500/10 text-rose-700 dark:text-rose-300 text-[10px]'
                                        }
                                      >
                                        {c.inss_comparison.is_equal
                                          ? t('companyReports.inssEqual', { defaultValue: 'Igual' })
                                          : t('companyReports.inssDifferent', { defaultValue: 'Diferente' })}
                                      </Badge>
                                    ) : (
                                      <span className="text-[10px] text-muted-foreground">
                                        {t('companyReports.inssNoPdf', { defaultValue: 'Sem PDF INSS' })}
                                      </span>
                                    )}
                                  </div>
                                </div>
                              </td>
                              <td className="px-3 py-2.5 text-right font-mono font-medium">
                                {numFmt.format(c.total_net)} {c.currency}
                              </td>
                              <td className="px-3 py-2.5 text-right">
                                <div className="flex items-center justify-end gap-1">
                                  {effectivePeriodicity === 'monthly' && c.has_approved_payroll && (
                                    <>
                                      <Button
                                        type="button"
                                        size="sm"
                                        variant="outline"
                                        className="h-7 px-2 text-xs"
                                        disabled={busyAction !== null}
                                        onClick={() => void handleRowTaxMap(c, 'inss')}
                                      >
                                        {busyAction === `row-inss-${c.tenant_id}` ? (
                                          <Loader2 className="h-3 w-3 animate-spin" />
                                        ) : (
                                          'INSS'
                                        )}
                                      </Button>
                                      <Button
                                        type="button"
                                        size="sm"
                                        variant="outline"
                                        className="h-7 px-2 text-xs"
                                        disabled={busyAction !== null}
                                        onClick={() => void handleRowTaxMap(c, 'irt')}
                                      >
                                        {busyAction === `row-irt-${c.tenant_id}` ? (
                                          <Loader2 className="h-3 w-3 animate-spin" />
                                        ) : (
                                          'IRT'
                                        )}
                                      </Button>
                                    </>
                                  )}
                                  <Button
                                    type="button"
                                    size="sm"
                                    variant="outline"
                                    className="h-7 px-2 text-xs"
                                    onClick={() => setDossierTargetId(c.tenant_id)}
                                  >
                                    <FileText className="mr-1 h-3 w-3" />
                                    {t('companyReports.dossierShort', { defaultValue: 'Dossiê PDF' })}
                                  </Button>
                                </div>
                              </td>
                            </>
                          )}
                        </tr>
                      )
                    })}
                    {visibleCompanies.length === 0 && (
                      <tr>
                        <td colSpan={isMonthlyMode ? 8 : 11} className="px-3 py-8 text-center text-muted-foreground">
                          {t('superAdminPage.noCompaniesFound', { defaultValue: 'Nenhuma empresa encontrada.' })}
                        </td>
                      </tr>
                    )}
                  </tbody>
                </table>
              </div>
            )}
            {activeTotalRows > 0 && (
              <div className="flex flex-wrap items-center justify-between gap-3 border-t bg-muted/20 px-4 py-3 text-xs text-muted-foreground">
                <div>
                  {t('common.paginationSummary', {
                    current: safePage,
                    pages: lastPage,
                    total: activeTotalRows,
                    defaultValue: `Página ${safePage} de ${lastPage} · ${activeTotalRows} no total`,
                  })}
                </div>
                <div className="flex flex-wrap items-center gap-2">
                  <select
                    aria-label={t('superAdminPage.perPageLabel', { defaultValue: 'Empresas por página' })}
                    className="h-8 rounded-md border border-input bg-background px-2 text-xs"
                    value={perPage}
                    onChange={(e) => {
                      setPerPage(Number(e.target.value))
                      setPage(1)
                    }}
                  >
                    {[20, 50, 100, 200].map((count) => (
                      <option key={count} value={count}>
                        {t('superAdminPage.perPage', { count, defaultValue: `${count} / página` })}
                      </option>
                    ))}
                  </select>
                  <Button
                    type="button"
                    variant="outline"
                    size="sm"
                    disabled={safePage <= 1}
                    onClick={() => setPage((p) => Math.max(1, p - 1))}
                  >
                    {t('common.previous', { defaultValue: 'Anterior' })}
                  </Button>
                  <Button
                    type="button"
                    variant="outline"
                    size="sm"
                    disabled={safePage >= lastPage}
                    onClick={() => setPage((p) => Math.min(lastPage, p + 1))}
                  >
                    {t('common.next', { defaultValue: 'Próxima' })}
                  </Button>
                </div>
              </div>
            )}
          </div>
          {!isMonthlyMode && !isInssApprovalMode && overview && visibleCompanies.length > 0 && (
            <Card>
              <CardHeader className="pb-3">
                <div className="flex flex-wrap items-center justify-between gap-2">
                  <div>
                    <CardTitle className="flex items-center gap-2 text-base">
                      <Wallet className="h-4 w-4 text-primary" />
                      {t('companyReports.financialSummaryTitle', {
                        defaultValue: 'Resumo Financeiro — Total Pago por Empresa no Período',
                      })}
                    </CardTitle>
                    <CardDescription>
                      {t('companyReports.financialSummaryDesc', {
                        defaultValue: 'Total de recebimentos brutos, descontos, impostos (INSS e IRT), valor líquido pago e custo total por empresa.',
                      })}{' '}
                      <span className="font-medium text-foreground">({overview.range.label})</span>
                    </CardDescription>
                  </div>
                  <Badge variant="outline" className="text-xs">
                    {visibleCompanies.length} {t('companyReports.companiesCount', { defaultValue: 'empresa(s)' })}
                  </Badge>
                </div>
              </CardHeader>
              <CardContent className="p-0">
                <div className="overflow-x-auto">
                  <table className="w-full text-xs">
                    <thead className="border-y bg-muted/40 text-left text-muted-foreground">
                      <tr>
                        <th className="w-9 px-3 py-2.5" />
                        <th className="px-3 py-2.5 font-medium">{t('superAdminPage.companyLabel', { defaultValue: 'Empresa' })}</th>
                        <th className="px-3 py-2.5 text-right font-medium">{t('companyReports.colTotalGross', { defaultValue: 'Total Bruto' })}</th>
                        <th className="px-3 py-2.5 text-right font-medium">{t('companyReports.colTotalDeductions', { defaultValue: 'Descontos' })}</th>
                        <th className="px-3 py-2.5 text-right font-medium">{t('companyReports.colTotalInss', { defaultValue: 'INSS (3%+8%)' })}</th>
                        <th className="px-3 py-2.5 text-right font-medium">{t('companyReports.colTotalIrt', { defaultValue: 'IRT' })}</th>
                        <th className="px-3 py-2.5 text-right font-medium">{t('companyReports.colTotalNetPaid', { defaultValue: 'Líquido Pago' })}</th>
                        <th className="px-3 py-2.5 text-right font-medium">{t('companyReports.colEmployerCost', { defaultValue: 'Custo Empresa' })}</th>
                      </tr>
                    </thead>
                    <tbody className="divide-y divide-border">
                      {visibleCompanies.map((c) => {
                        const isExpanded = expandedFinanceTenants.has(c.tenant_id)
                        const hasPeriods = c.periods && c.periods.length > 0
                        return (
                          <Fragment key={`fin-${c.tenant_id}`}>
                            <tr className="hover:bg-muted/30">
                              <td className="px-3 py-2.5 text-center">
                                {hasPeriods && (
                                  <button
                                    type="button"
                                    onClick={() => toggleFinanceTenant(c.tenant_id)}
                                    className="inline-flex h-6 w-6 items-center justify-center rounded hover:bg-muted"
                                    aria-label={`Expandir períodos de ${c.name}`}
                                  >
                                    {isExpanded ? <ChevronDown className="h-3.5 w-3.5" /> : <ChevronRight className="h-3.5 w-3.5" />}
                                  </button>
                                )}
                              </td>
                              <td className="px-3 py-2.5">
                                <p className="font-medium text-foreground">{c.name}</p>
                                <p className="font-mono text-[10px] text-muted-foreground">
                                  NIF: {c.tax_id || '—'} · {c.periods_count} folha(s) · {c.employees_count} func.
                                </p>
                              </td>
                              <td className="px-3 py-2.5 text-right font-mono">{numFmt.format(c.total_gross)}</td>
                              <td className="px-3 py-2.5 text-right font-mono text-rose-600">{numFmt.format(c.total_deductions)}</td>
                              <td className="px-3 py-2.5 text-right font-mono">{numFmt.format(c.total_inss)}</td>
                              <td className="px-3 py-2.5 text-right font-mono">{numFmt.format(c.total_irt)}</td>
                              <td className="px-3 py-2.5 text-right font-mono font-semibold text-emerald-600">
                                {numFmt.format(c.total_net)} {c.currency}
                              </td>
                              <td className="px-3 py-2.5 text-right font-mono font-semibold">
                                {numFmt.format(c.total_employer_cost)} {c.currency}
                              </td>
                            </tr>
                            {isExpanded && hasPeriods && (
                              <tr className="bg-muted/15">
                                <td colSpan={8} className="px-6 py-3">
                                  <div className="overflow-x-auto rounded-md border border-border bg-background">
                                    <table className="w-full text-[11px]">
                                      <thead className="border-b bg-muted/30 text-left text-muted-foreground">
                                        <tr>
                                          <th className="px-3 py-1.5 font-medium">Período</th>
                                          <th className="px-3 py-1.5 font-medium">Estado</th>
                                          <th className="px-3 py-1.5 text-right font-medium">Func.</th>
                                          <th className="px-3 py-1.5 text-right font-medium">Bruto</th>
                                          <th className="px-3 py-1.5 text-right font-medium">Descontos</th>
                                          <th className="px-3 py-1.5 text-right font-medium">INSS</th>
                                          <th className="px-3 py-1.5 text-right font-medium">IRT</th>
                                          <th className="px-3 py-1.5 text-right font-medium">Líquido</th>
                                          <th className="px-3 py-1.5 text-right font-medium">Custo Empresa</th>
                                        </tr>
                                      </thead>
                                      <tbody className="divide-y divide-border">
                                        {c.periods.map((p) => (
                                          <tr key={p.period_id}>
                                            <td className="px-3 py-1.5 font-medium">{p.period_name}</td>
                                            <td className="px-3 py-1.5 capitalize text-muted-foreground">{p.status}</td>
                                            <td className="px-3 py-1.5 text-right font-mono">{p.employees_count}</td>
                                            <td className="px-3 py-1.5 text-right font-mono">{numFmt.format(p.total_gross)}</td>
                                            <td className="px-3 py-1.5 text-right font-mono text-rose-600">{numFmt.format(p.total_deductions)}</td>
                                            <td className="px-3 py-1.5 text-right font-mono">{numFmt.format(p.total_inss)}</td>
                                            <td className="px-3 py-1.5 text-right font-mono">{numFmt.format(p.total_irt)}</td>
                                            <td className="px-3 py-1.5 text-right font-mono font-semibold text-emerald-600">{numFmt.format(p.total_net)}</td>
                                            <td className="px-3 py-1.5 text-right font-mono font-semibold">{numFmt.format(p.total_employer_cost)}</td>
                                          </tr>
                                        ))}
                                      </tbody>
                                    </table>
                                  </div>
                                </td>
                              </tr>
                            )}
                          </Fragment>
                        )
                      })}
                    </tbody>
                    <tfoot className="border-t-2 bg-muted/50 text-xs font-semibold">
                      <tr>
                        <td colSpan={2} className="px-3 py-2.5 uppercase text-muted-foreground">
                          {t('companyReports.grandTotal', { defaultValue: 'Total Geral do Período' })}
                        </td>
                        <td className="px-3 py-2.5 text-right font-mono">
                          {numFmt.format(visibleCompanies.reduce((sum, c) => sum + c.total_gross, 0))}
                        </td>
                        <td className="px-3 py-2.5 text-right font-mono text-rose-600">
                          {numFmt.format(visibleCompanies.reduce((sum, c) => sum + c.total_deductions, 0))}
                        </td>
                        <td className="px-3 py-2.5 text-right font-mono">
                          {numFmt.format(visibleCompanies.reduce((sum, c) => sum + c.total_inss, 0))}
                        </td>
                        <td className="px-3 py-2.5 text-right font-mono">
                          {numFmt.format(visibleCompanies.reduce((sum, c) => sum + c.total_irt, 0))}
                        </td>
                        <td className="px-3 py-2.5 text-right font-mono text-emerald-600">
                          {numFmt.format(visibleCompanies.reduce((sum, c) => sum + c.total_net, 0))} AOA
                        </td>
                        <td className="px-3 py-2.5 text-right font-mono">
                          {numFmt.format(visibleCompanies.reduce((sum, c) => sum + c.total_employer_cost, 0))} AOA
                        </td>
                      </tr>
                    </tfoot>
                  </table>
                </div>
              </CardContent>
            </Card>
          )}
        </>
      )}

      {/* Modal: Dossiê Completo de Empresa */}
      <CompanyDossierModal
        tenants={tenants}
        initialTenantId={dossierTargetId}
        initialYear={effectiveYear}
        initialMonth={effectiveMonth}
        open={dossierTargetId != null}
        onOpenChange={(nextOpen) => {
          if (!nextOpen) setDossierTargetId(null)
        }}
      />

      {/* Modal: Baixar Relatórios Singulares em Massa (.ZIP) */}
      <Dialog open={bulkZipDialogOpen} onOpenChange={setBulkZipDialogOpen}>
        <DialogContent className="sm:max-w-lg">
          <DialogHeader>
            <DialogTitle className="flex items-center gap-2">
              <Archive className="h-5 w-5 text-primary" />
              {t('companyReports.bulkZipTitle', { defaultValue: 'Baixar Relatórios Singulares em Massa (ZIP)' })}
            </DialogTitle>
            <DialogDescription>
              {t('companyReports.bulkZipDescription', {
                defaultValue: 'Gera um arquivo .ZIP com um PDF completo individual para cada empresa selecionada no mês indicado (apenas empresas com folha aprovada e comprovativo do INSS anexado).',
              })}
            </DialogDescription>
          </DialogHeader>

          <div className="space-y-3">
            <div className="grid grid-cols-2 gap-3">
              <div className="space-y-1">
                <Label className="text-xs">{t('payroll.periodsPage.year', { defaultValue: 'Ano' })}</Label>
                <Input
                  type="number"
                  min={2000}
                  max={2100}
                  className="h-9 text-xs"
                  value={effectiveYear}
                  onChange={(e) => updateYear(Number(e.target.value) || initialNow.getFullYear())}
                />
              </div>
              <div className="space-y-1">
                <Label className="text-xs">{t('schedules.month', { defaultValue: 'Mês' })}</Label>
                <select
                  className="h-9 w-full rounded-md border border-input bg-background px-2.5 text-xs"
                  value={effectiveMonth}
                  onChange={(e) => updateMonth(Number(e.target.value))}
                >
                  {MONTHS.map((m) => (
                    <option key={m.value} value={m.value}>
                      {localizedMonthName(m.value, i18n.language)}
                    </option>
                  ))}
                </select>
              </div>
            </div>

            {kpis.readyCount < scopedCompanies.length && (
              <div className="flex items-start gap-2 rounded-md border border-amber-500/40 bg-amber-500/10 p-2.5 text-xs text-amber-800">
                <AlertTriangle className="mt-0.5 h-4 w-4 shrink-0" />
                <span>
                  {t('companyReports.bulkZipWarning', {
                    ready: kpis.readyCount,
                    total: scopedCompanies.length,
                    defaultValue: `${kpis.readyCount} de ${scopedCompanies.length} empresa(s) possuem comprovativo do INSS pronto no período exibido. Empresas sem comprovativo serão listadas no índice do ZIP.`,
                  })}
                </span>
              </div>
            )}

            <div className="space-y-1.5">
              <Label className="text-xs font-semibold">
                {t('companyReports.sectionsTitle', { defaultValue: 'Conteúdo a incluir em cada PDF' })}
              </Label>
              <div className="grid gap-1.5 sm:grid-cols-2">
                {DOSSIER_SECTION_OPTIONS.map((opt) => {
                  const checked = bulkSections.includes(opt.id)
                  return (
                    <label
                      key={opt.id}
                      className={`flex cursor-pointer items-center gap-2 rounded border px-2.5 py-1.5 text-xs ${checked ? 'border-primary/50 bg-primary/10 font-medium' : 'border-border/60'
                        }`}
                    >
                      <input
                        type="checkbox"
                        className="h-4 w-4 accent-primary"
                        checked={checked}
                        onChange={() =>
                          setBulkSections((prev) =>
                            prev.includes(opt.id) ? prev.filter((item) => item !== opt.id) : [...prev, opt.id],
                          )
                        }
                      />
                      <span>{t(opt.labelKey, { defaultValue: opt.defaultLabel })}</span>
                    </label>
                  )
                })}
              </div>
            </div>
          </div>

          <DialogFooter>
            <Button type="button" variant="outline" onClick={() => setBulkZipDialogOpen(false)}>
              {t('common.cancel', { defaultValue: 'Cancelar' })}
            </Button>
            <Button
              type="button"
              disabled={busyAction === 'bulk-zip' || bulkSections.length === 0}
              onClick={() => void handleBulkZipDownload()}
            >
              {busyAction === 'bulk-zip' ? <Loader2 className="mr-1.5 h-4 w-4 animate-spin" /> : <Download className="mr-1.5 h-4 w-4" />}
              {t('companyReports.generateZipButton', { defaultValue: 'Gerar e Baixar ZIP' })}
            </Button>
          </DialogFooter>
        </DialogContent>
      </Dialog>
    </div>
  )
}
