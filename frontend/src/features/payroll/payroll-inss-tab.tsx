import { useEffect, useRef, useState } from 'react'
import { useMutation, useQuery } from '@tanstack/react-query'
import { useTranslation } from 'react-i18next'
import { Link } from 'react-router-dom'
import {
  AlertTriangle,
  CheckCircle2,
  Download,
  FileCheck2,
  FileUp,
  Loader2,
  Printer,
  Search,
  ShieldCheck,
  Upload,
  X,
  XCircle,
  ExternalLink,
} from 'lucide-react'
import { toast } from 'sonner'
import { api, getApiErrorMessage } from '@/lib/api'
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card'
import { Button } from '@/components/ui/button'
import { Badge } from '@/components/ui/badge'
import { Input } from '@/components/ui/input'
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select'
import { LoadingState, ErrorState, EmptyState } from '@/components/shared/page-header'

interface InssPeriodOption {
  id: number
  name: string
  period_start: string | null
  period_end: string | null
  status: string
}

interface InssSystemRow {
  record_id: number
  employee_id: number
  employee_code: string
  full_name: string
  social_security_id: string
  department: string
  employee_rate: number
  employer_rate: number
  base_salary: number
  additional_remunerations: number
  inss_base: number
  employee_inss: number
  employer_inss: number
  total_inss: number
}

interface InssTotals {
  total_base_salary: number
  total_additional_remunerations: number
  total_inss_base: number
  total_employee_inss: number
  total_employer_inss: number
  total_inss: number
}

interface InssOverviewResponse {
  period: (InssPeriodOption & { period_type: string }) | null
  available_periods: InssPeriodOption[]
  rows: InssSystemRow[]
  totals: InssTotals
  saved_comparison?: InssComparisonReport | null
}

interface InssPdfRow {
  name: string
  social_security_id: string
  employee_rate: number
  employer_rate: number
  base_salary: number
  additional_remunerations: number
  total: number
  employee_inss: number
  employer_inss: number
}

interface InssDifferenceItem {
  field: string
  label: string
  system_value: string | number | null
  pdf_value: string | number | null
  difference: number | null
  message: string
}

interface InssComparisonRow {
  status: 'aligned' | 'mismatch' | 'only_in_pdf' | 'only_in_system'
  employee_name: string
  social_security_id: string | null
  system: InssSystemRow | null
  pdf: InssPdfRow | null
  differences: InssDifferenceItem[]
}

interface InssTotalsDifference {
  field: string
  label: string
  system_value: number
  pdf_value: number
  difference: number
}

interface InssComparisonReport {
  id?: number
  aligned: boolean
  persisted?: boolean
  month_mismatch?: boolean
  month_mismatch_warning?: string | null
  period: InssPeriodOption
  pdf_url?: string | null
  pdf_filename?: string | null
  compared_at?: string | null
  summary: {
    matched_aligned: number
    matched_with_differences: number
    only_in_pdf: number
    only_in_system: number
    total_issues: number
  }
  pdf_meta: {
    month_label: string | null
    total_rows: number
    totals: InssTotals
  }
  system_totals: InssTotals
  totals_differences: InssTotalsDifference[]
  rows: InssComparisonRow[]
}

const fmt = new Intl.NumberFormat('pt-AO', { minimumFractionDigits: 2, maximumFractionDigits: 2 })
const fmtMoney = (v?: number | null) => (v != null ? fmt.format(v) : '—')

const comparisonBadge: Record<InssComparisonRow['status'], { label: string; className: string }> = {
  aligned: {
    label: 'Alinhado',
    className: 'bg-emerald-500/10 text-emerald-600 border-emerald-500/20',
  },
  mismatch: {
    label: 'Divergência',
    className: 'bg-red-500/10 text-red-600 border-red-500/20',
  },
  only_in_pdf: {
    label: 'Só no PDF INSS',
    className: 'bg-amber-500/10 text-amber-600 border-amber-500/20',
  },
  only_in_system: {
    label: 'Só no Sistema',
    className: 'bg-orange-500/10 text-orange-600 border-orange-500/20',
  },
}

const MONTH_OPTIONS = [
  { value: '1', label: 'Janeiro' },
  { value: '2', label: 'Fevereiro' },
  { value: '3', label: 'Março' },
  { value: '4', label: 'Abril' },
  { value: '5', label: 'Maio' },
  { value: '6', label: 'Junho' },
  { value: '7', label: 'Julho' },
  { value: '8', label: 'Agosto' },
  { value: '9', label: 'Setembro' },
  { value: '10', label: 'Outubro' },
  { value: '11', label: 'Novembro' },
  { value: '12', label: 'Dezembro' },
] as const

export function PayrollInssTab() {
  const { t } = useTranslation()
  const fileInputRef = useRef<HTMLInputElement | null>(null)
  const [selectedMonth, setSelectedMonth] = useState<string | null>(null)
  const [yearInput, setYearInput] = useState<string>('')
  const [hasInitializedFilter, setHasInitializedFilter] = useState(false)
  const [search, setSearch] = useState('')
  const [comparison, setComparison] = useState<InssComparisonReport | null>(null)
  const [uploadedFileName, setUploadedFileName] = useState<string | null>(null)
  const [onlyIssues, setOnlyIssues] = useState(false)
  const [downloadingPdf, setDownloadingPdf] = useState(false)

  const parsedYear = /^\d{4}$/.test(yearInput.trim()) ? Number(yearInput.trim()) : null
  const queryParams: Record<string, string | number> = {}
  if (hasInitializedFilter && selectedMonth !== null) {
    queryParams.month = Number(selectedMonth)
    if (parsedYear !== null) {
      queryParams.year = parsedYear
    }
  }

  const { data, isLoading, isError, refetch } = useQuery({
    queryKey: ['payroll-inss-overview', queryParams],
    queryFn: () => api.get<InssOverviewResponse>('payroll/inss-overview', queryParams),
  })

  useEffect(() => {
    if (hasInitializedFilter || !data) return
    const refDate = data.period?.period_start
    if (refDate) {
      const [y, m] = refDate.split('-')
      if (y && m) {
        setYearInput(y)
        setSelectedMonth(String(Number(m)))
        setHasInitializedFilter(true)
        return
      }
    }
    const now = new Date()
    setYearInput(String(now.getFullYear()))
    setSelectedMonth(String(now.getMonth() + 1))
    setHasInitializedFilter(true)
  }, [data, hasInitializedFilter])

  useEffect(() => {
    if (!data) return
    if (data.saved_comparison) {
      setComparison(data.saved_comparison)
      setUploadedFileName(data.saved_comparison.pdf_filename ?? null)
      setOnlyIssues(!data.saved_comparison.aligned)
    } else {
      setComparison(null)
      setUploadedFileName(null)
    }
  }, [data])

  const compareMutation = useMutation({
    mutationFn: (files: File[]) => {
      const formData = new FormData()
      files.forEach((f) => formData.append('files[]', f))
      if (data?.period?.id) {
        formData.append('period_id', String(data.period.id))
      }
      if (selectedMonth !== null) {
        formData.append('month', String(Number(selectedMonth)))
      }
      if (parsedYear !== null) {
        formData.append('year', String(parsedYear))
      }
      return api.upload<InssComparisonReport>('payroll/inss-compare', formData)
    },
    onSuccess: (report) => {
      setComparison(report)
      setUploadedFileName(report.pdf_filename ?? uploadedFileName)
      setOnlyIssues(!report.aligned)
      if (report.month_mismatch) {
        toast.warning(
          report.month_mismatch_warning
            ?? 'O mês do PDF do INSS é diferente do mês selecionado. A comparação não foi guardada.',
        )
        return
      }
      void refetch()
      if (report.aligned) {
        toast.success(t('payroll.inssTab.alignedToast', { defaultValue: 'Folha do INSS 100% alinhada com o sistema!' }))
      } else {
        toast.warning(
          t('payroll.inssTab.issuesToast', {
            count: report.summary.total_issues,
            defaultValue: `Foram encontradas ${report.summary.total_issues} divergência(s) na comparação com o PDF do INSS.`,
          }),
        )
      }
    },
    onError: (err) => {
      toast.error(
        getApiErrorMessage(
          err,
          t('payroll.inssTab.compareError', { defaultValue: 'Não foi possível analisar o ficheiro do INSS.' }),
        ),
      )
    },
  })

  const handleFilesSelected = (fileList: FileList | null) => {
    if (!fileList || fileList.length === 0) return
    const selectedFiles = Array.from(fileList)
    const allowedMimes = [
      'application/pdf',
      'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
      'application/vnd.ms-excel',
      'text/csv',
    ]
    for (const file of selectedFiles) {
      const lowerName = file.name.toLowerCase()
      const allowedExt = ['.pdf', '.xlsx', '.xls', '.csv'].some((ext) => lowerName.endsWith(ext))
      const allowedMime = allowedMimes.includes(file.type)
      if (!allowedExt && !allowedMime) {
        toast.error(t('payroll.inssTab.pdfOnly', { defaultValue: 'Por favor, selecione apenas ficheiros PDF ou Excel (.xlsx, .xls, .csv) exportados do portal INSS Virtual.' }))
        return
      }
    }
    setUploadedFileName(
      selectedFiles.length > 1
        ? `${selectedFiles.length} ficheiros: ${selectedFiles.map((f) => f.name).join(', ')}`
        : selectedFiles[0].name,
    )
    compareMutation.mutate(selectedFiles)
  }

  const handleDownloadComparisonPdf = async () => {
    if (!comparison?.period?.id) return
    setDownloadingPdf(true)
    try {
      await api.downloadFile(
        'payroll/inss-compare.pdf',
        `comparacao-inss-${selectedMonth ?? 'mes'}-${yearInput || 'ano'}.pdf`,
        { period_id: comparison.period.id },
      )
    } catch (err) {
      toast.error(getApiErrorMessage(err, 'Erro ao gerar PDF de comparação do INSS.'))
    } finally {
      setDownloadingPdf(false)
    }
  }

  if (isLoading && !hasInitializedFilter) return <LoadingState />
  if (isError) return <ErrorState message={t('payroll.inssTab.loadError', { defaultValue: 'Erro ao carregar dados do INSS.' })} onRetry={refetch} />

  const currentMonthLabel = MONTH_OPTIONS.find((m) => m.value === (selectedMonth ?? ''))?.label ?? ''
  const rows = data?.rows ?? []
  const totals = data?.totals ?? {
    total_base_salary: 0,
    total_additional_remunerations: 0,
    total_inss_base: 0,
    total_employee_inss: 0,
    total_employer_inss: 0,
    total_inss: 0,
  }

  const q = search.trim().toLowerCase()
  const filteredSystemRows = rows.filter((row) => {
    if (!q) return true
    return (
      row.full_name.toLowerCase().includes(q)
      || row.employee_code.toLowerCase().includes(q)
      || (row.social_security_id ?? '').toLowerCase().includes(q)
    )
  })

  const filteredComparisonRows = (comparison?.rows ?? []).filter((row) => {
    if (onlyIssues && row.status === 'aligned') return false
    if (!q) return true
    return (
      row.employee_name.toLowerCase().includes(q)
      || (row.social_security_id ?? '').toLowerCase().includes(q)
    )
  })

  return (
    <div className="space-y-6">
      {/* Header bar with period selector & PDF upload */}
      <Card>
        <CardContent className="flex flex-col gap-4 pt-6 lg:flex-row lg:items-center lg:justify-between">
          <div className="space-y-1">
            <div className="flex flex-wrap items-center gap-2">
              <ShieldCheck className="h-5 w-5 text-primary" />
              <h2 className="text-base font-semibold">
                {t('payroll.inssTab.heading', { defaultValue: 'Mapa & Conferência de INSS' })}
              </h2>
              {data?.period ? (
                <>
                  <Badge variant="outline" className="text-xs">
                    {data.period.name}
                  </Badge>
                  <Button variant="ghost" size="sm" asChild className="h-7 px-2 text-xs">
                    <Link to={`/payroll/${data.period.id}`}>
                      {t('payroll.inssTab.openPeriod', { defaultValue: 'Abrir folha' })}
                      <ExternalLink className="ml-1 h-3 w-3" />
                    </Link>
                  </Button>
                </>
              ) : (
                <Badge variant="secondary" className="text-xs">
                  {currentMonthLabel && yearInput ? `${currentMonthLabel}/${yearInput}` : 'Sem folha'}
                </Badge>
              )}
            </div>
            <p className="text-xs text-muted-foreground">
              {t('payroll.inssTab.subtitle', {
                defaultValue: 'Lista dos funcionários da última folha no estado Calculado ou posterior e comparação direta com o PDF ou Excel do INSS Virtual.',
              })}
            </p>
          </div>

          <div className="flex flex-wrap items-center gap-2.5">
            <Select
              value={selectedMonth ?? String(new Date().getMonth() + 1)}
              onValueChange={(val) => {
                setSelectedMonth(val)
                setHasInitializedFilter(true)
                setComparison(null)
                setUploadedFileName(null)
              }}
            >
              <SelectTrigger className="h-9 w-36" aria-label="Mês">
                <SelectValue placeholder="Mês" />
              </SelectTrigger>
              <SelectContent>
                {MONTH_OPTIONS.map((m) => (
                  <SelectItem key={m.value} value={m.value}>
                    {m.label}
                  </SelectItem>
                ))}
              </SelectContent>
            </Select>

            <Input
              type="number"
              min={2000}
              max={2100}
              value={yearInput}
              onChange={(e) => {
                setYearInput(e.target.value)
                setHasInitializedFilter(true)
                setComparison(null)
                setUploadedFileName(null)
              }}
              aria-label="Ano"
              placeholder="Ano"
              className="h-9 w-24 font-mono"
            />

            <input
              ref={fileInputRef}
              type="file"
              multiple
              accept=".pdf,.xlsx,.xls,.csv,application/pdf,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet,application/vnd.ms-excel,text/csv"
              className="hidden"
              onChange={(e) => {
                handleFilesSelected(e.target.files)
                e.target.value = ''
              }}
            />

            <Button
              type="button"
              onClick={() => fileInputRef.current?.click()}
              disabled={compareMutation.isPending || !data?.period}
            >
              {compareMutation.isPending ? (
                <Loader2 className="mr-2 h-4 w-4 animate-spin" />
              ) : (
                <Upload className="mr-2 h-4 w-4" />
              )}
              {t('payroll.inssTab.uploadButton', { defaultValue: 'Comparar com PDF / Excel' })}
            </Button>

            {comparison && (
              <>
                {!comparison.month_mismatch && (
                  <Button
                    type="button"
                    variant="outline"
                    onClick={() => void handleDownloadComparisonPdf()}
                    disabled={downloadingPdf}
                  >
                    {downloadingPdf ? (
                      <Loader2 className="mr-2 h-4 w-4 animate-spin" />
                    ) : (
                      <Printer className="mr-2 h-4 w-4" />
                    )}
                    {t('payroll.inssTab.printComparisonPdf', { defaultValue: 'Imprimir PDF Comparação' })}
                  </Button>
                )}
                {comparison.pdf_url && (
                  <Button type="button" variant="outline" asChild>
                    <a href={comparison.pdf_url} target="_blank" rel="noopener noreferrer">
                      <Download className="mr-2 h-4 w-4" />
                      {t('payroll.inssTab.viewInssPdf', { defaultValue: 'Ficheiro INSS' })}
                    </a>
                  </Button>
                )}
                <Button
                  type="button"
                  variant="outline"
                  size="icon"
                  title={t('payroll.inssTab.clearComparison', { defaultValue: 'Limpar comparação' })}
                  onClick={() => {
                    setComparison(null)
                    setUploadedFileName(null)
                  }}
                >
                  <X className="h-4 w-4" />
                </Button>
              </>
            )}
          </div>
        </CardContent>
      </Card>

      {!data?.period ? (
        <EmptyState
          title={t('payroll.inssTab.emptyTitle', { defaultValue: 'Sem folha calculada para este mês/ano' })}
          description={t('payroll.inssTab.emptyDescription', { defaultValue: 'Não existe nenhuma folha salarial no estado Calculado ou posterior para o mês e ano selecionados. Escolha outro mês/ano acima ou processe a folha.' })}
        />
      ) : (
      <>
      {/* KPI Totals */}
      <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
        <Card className="p-4">
          <p className="text-xs font-medium text-muted-foreground">Total Remunerações (Base INSS)</p>
          <p className="mt-1 text-xl font-bold font-mono">{fmtMoney(totals.total_inss_base)} <span className="text-xs font-normal text-muted-foreground">AOA</span></p>
        </Card>
        <Card className="p-4">
          <p className="text-xs font-medium text-muted-foreground">Total Parcela Segurado (3%)</p>
          <p className="mt-1 text-xl font-bold font-mono text-orange-600">{fmtMoney(totals.total_employee_inss)} <span className="text-xs font-normal text-muted-foreground">AOA</span></p>
        </Card>
        <Card className="p-4">
          <p className="text-xs font-medium text-muted-foreground">Total Parcela Contribuinte (8%)</p>
          <p className="mt-1 text-xl font-bold font-mono text-blue-600">{fmtMoney(totals.total_employer_inss)} <span className="text-xs font-normal text-muted-foreground">AOA</span></p>
        </Card>
        <Card className="p-4">
          <p className="text-xs font-medium text-muted-foreground">Total Contribuições INSS</p>
          <p className="mt-1 text-xl font-bold font-mono text-emerald-600">{fmtMoney(totals.total_inss)} <span className="text-xs font-normal text-muted-foreground">AOA</span></p>
        </Card>
      </div>

      {/* Comparison Result Banner & Table */}
      {comparison && (
        <>
        {comparison.month_mismatch && comparison.month_mismatch_warning && (
          <Card className="border-amber-500/50 bg-amber-500/10">
            <CardContent className="flex items-start gap-3 py-4 text-sm text-amber-900 dark:text-amber-200">
              <AlertTriangle className="mt-0.5 h-5 w-5 shrink-0 text-amber-600" />
              <div>
                <p className="font-semibold">Mês do PDF diferente do mês selecionado</p>
                <p className="mt-0.5 text-xs">{comparison.month_mismatch_warning}</p>
              </div>
            </CardContent>
          </Card>
        )}
        <Card className={comparison.aligned ? 'border-emerald-500/40' : 'border-red-500/40'}>
          <CardHeader className="pb-3">
            <div className="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
              <div className="flex items-start gap-3">
                {comparison.aligned ? (
                  <CheckCircle2 className="mt-0.5 h-5 w-5 shrink-0 text-emerald-600" />
                ) : (
                  <AlertTriangle className="mt-0.5 h-5 w-5 shrink-0 text-red-600" />
                )}
                <div>
                  <CardTitle className="text-base">
                    {comparison.aligned
                      ? 'Folha do INSS 100% alinhada com o sistema'
                      : `Divergências detetadas (${comparison.summary.total_issues} problema(s))`}
                  </CardTitle>
                  <CardDescription className="mt-0.5">
                    {uploadedFileName && <span className="font-mono text-xs">{uploadedFileName}</span>}
                    {comparison.pdf_meta.month_label && (
                      <span className="ml-2 text-xs">· Mês no PDF: <strong>{comparison.pdf_meta.month_label}</strong></span>
                    )}
                  </CardDescription>
                </div>
              </div>

              <div className="flex flex-wrap items-center gap-2">
                <Badge className="bg-emerald-500/10 text-emerald-600 border-emerald-500/20" variant="outline">
                  Alinhados: {comparison.summary.matched_aligned}
                </Badge>
                {comparison.summary.matched_with_differences > 0 && (
                  <Badge className="bg-red-500/10 text-red-600 border-red-500/20" variant="outline">
                    Divergências: {comparison.summary.matched_with_differences}
                  </Badge>
                )}
                {comparison.summary.only_in_pdf > 0 && (
                  <Badge className="bg-amber-500/10 text-amber-600 border-amber-500/20" variant="outline">
                    Só no PDF: {comparison.summary.only_in_pdf}
                  </Badge>
                )}
                {comparison.summary.only_in_system > 0 && (
                  <Badge className="bg-orange-500/10 text-orange-600 border-orange-500/20" variant="outline">
                    Só no Sistema: {comparison.summary.only_in_system}
                  </Badge>
                )}
              </div>
            </div>
          </CardHeader>

          <CardContent className="space-y-4">
            {/* Totals comparison */}
            {comparison.totals_differences.length > 0 && (
              <div className="rounded-lg border border-red-500/30 bg-red-500/5 p-3">
                <p className="mb-2 text-xs font-semibold text-red-700 dark:text-red-400">
                  Diferenças nos Totais Gerais (Sistema vs PDF INSS):
                </p>
                <div className="grid gap-2 sm:grid-cols-2 lg:grid-cols-3">
                  {comparison.totals_differences.map((td) => (
                    <div key={td.field} className="rounded bg-background/80 px-3 py-2 text-xs">
                      <p className="font-medium">{td.label}</p>
                      <p className="mt-0.5 text-muted-foreground font-mono">
                        Sis: {fmtMoney(td.system_value)} · PDF: {fmtMoney(td.pdf_value)} ·{' '}
                        <span className="font-semibold text-red-600">
                          Dif: {td.difference > 0 ? `+${fmtMoney(td.difference)}` : fmtMoney(td.difference)}
                        </span>
                      </p>
                    </div>
                  ))}
                </div>
              </div>
            )}

            {/* Filter bar */}
            <div className="flex flex-wrap items-center justify-between gap-3">
              <div className="relative w-full sm:w-72">
                <Search className="absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-muted-foreground" />
                <Input
                  value={search}
                  onChange={(e) => setSearch(e.target.value)}
                  placeholder="Pesquisar nome ou NISS..."
                  className="h-9 pl-9"
                />
              </div>
              <div className="flex items-center gap-2">
                <Button
                  type="button"
                  size="sm"
                  variant={onlyIssues ? 'outline' : 'default'}
                  onClick={() => setOnlyIssues(false)}
                >
                  Todos ({comparison.rows.length})
                </Button>
                <Button
                  type="button"
                  size="sm"
                  variant={onlyIssues ? 'default' : 'outline'}
                  onClick={() => setOnlyIssues(true)}
                >
                  Apenas divergências ({comparison.rows.filter((r) => r.status !== 'aligned').length})
                </Button>
              </div>
            </div>

            <div className="overflow-x-auto rounded-lg border border-border">
              <table className="w-full text-sm">
                <thead className="border-b border-border bg-muted/40 text-left text-xs uppercase text-muted-foreground">
                  <tr>
                    <th className="px-4 py-2.5 font-medium">Funcionário</th>
                    <th className="px-4 py-2.5 font-medium">Inscrição INSS</th>
                    <th className="px-4 py-2.5 font-medium text-right">Salário Base (Sis / PDF)</th>
                    <th className="px-4 py-2.5 font-medium text-right">Rem. Adic. (Sis / PDF)</th>
                    <th className="px-4 py-2.5 font-medium text-right">Total INSS (Sis / PDF)</th>
                    <th className="px-4 py-2.5 font-medium">Estado / Diagnóstico</th>
                  </tr>
                </thead>
                <tbody className="divide-y divide-border">
                  {filteredComparisonRows.length === 0 ? (
                    <tr>
                      <td colSpan={6} className="px-4 py-8 text-center text-muted-foreground">
                        Nenhum registo encontrado para o filtro atual.
                      </td>
                    </tr>
                  ) : (
                    filteredComparisonRows.map((row, idx) => {
                      const badge = comparisonBadge[row.status]
                      return (
                        <tr
                          key={`${row.employee_name}-${idx}`}
                          className={row.status === 'aligned' ? 'hover:bg-muted/30' : 'bg-red-500/[0.03] hover:bg-red-500/[0.06]'}
                        >
                          <td className="px-4 py-3 font-medium">{row.employee_name}</td>
                          <td className="px-4 py-3 font-mono text-xs text-muted-foreground">
                            {row.social_security_id || '—'}
                          </td>
                          <td className="px-4 py-3 text-right font-mono text-xs">
                            <div>{row.system ? fmtMoney(row.system.base_salary) : '—'}</div>
                            <div className="text-muted-foreground">{row.pdf ? fmtMoney(row.pdf.base_salary) : '—'}</div>
                          </td>
                          <td className="px-4 py-3 text-right font-mono text-xs">
                            <div>{row.system ? fmtMoney(row.system.additional_remunerations) : '—'}</div>
                            <div className="text-muted-foreground">{row.pdf ? fmtMoney(row.pdf.additional_remunerations) : '—'}</div>
                          </td>
                          <td className="px-4 py-3 text-right font-mono text-xs">
                            <div className="font-semibold">{row.system ? fmtMoney(row.system.inss_base) : '—'}</div>
                            <div className="text-muted-foreground">{row.pdf ? fmtMoney(row.pdf.total) : '—'}</div>
                          </td>
                          <td className="px-4 py-3">
                            <div className="space-y-1">
                              <Badge variant="outline" className={badge.className}>
                                {row.status === 'aligned' ? (
                                  <CheckCircle2 className="mr-1 h-3 w-3" />
                                ) : (
                                  <XCircle className="mr-1 h-3 w-3" />
                                )}
                                {badge.label}
                              </Badge>
                              {row.differences.length > 0 && (
                                <ul className="space-y-0.5 text-xs text-red-600 dark:text-red-400">
                                  {row.differences.map((d, dIdx) => (
                                    <li key={dIdx}>• {d.message}</li>
                                  ))}
                                </ul>
                              )}
                            </div>
                          </td>
                        </tr>
                      )
                    })
                  )}
                </tbody>
              </table>
            </div>
          </CardContent>
        </Card>
        </>
      )}

      {/* System INSS Table */}
      <Card>
        <CardHeader className="pb-3">
          <div className="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
            <div className="flex items-center gap-2">
              <FileCheck2 className="h-4 w-4 text-primary" />
              <CardTitle className="text-base">
                Tabela de INSS — {data.period.name} ({rows.length} funcionário(s))
              </CardTitle>
            </div>
            {!comparison && (
              <div className="relative w-full sm:w-72">
                <Search className="absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-muted-foreground" />
                <Input
                  value={search}
                  onChange={(e) => setSearch(e.target.value)}
                  placeholder="Pesquisar funcionário ou NISS..."
                  className="h-9 pl-9"
                />
              </div>
            )}
          </div>
        </CardHeader>
        <CardContent className="p-0">
          <div className="overflow-x-auto">
            <table className="w-full text-sm">
              <thead className="border-b border-border bg-muted/30 text-left text-xs uppercase text-muted-foreground">
                <tr>
                  <th className="px-4 py-3 font-medium">Nome</th>
                  <th className="px-4 py-3 font-medium">Inscrição no INSS</th>
                  <th className="px-4 py-3 font-medium text-right">Taxa Seg.</th>
                  <th className="px-4 py-3 font-medium text-right">Taxa Contrib.</th>
                  <th className="px-4 py-3 font-medium text-right">Salário Base</th>
                  <th className="px-4 py-3 font-medium text-right">Rem. Adicionais</th>
                  <th className="px-4 py-3 font-medium text-right">Total (Base INSS)</th>
                  <th className="px-4 py-3 font-medium text-right">Segurado (3%)</th>
                  <th className="px-4 py-3 font-medium text-right">Contribuinte (8%)</th>
                </tr>
              </thead>
              <tbody className="divide-y divide-border">
                {filteredSystemRows.length === 0 ? (
                  <tr>
                    <td colSpan={9} className="px-4 py-10 text-center text-muted-foreground">
                      {rows.length === 0
                        ? 'Esta folha salarial ainda não possui registos de funcionários.'
                        : 'Nenhum funcionário corresponde à pesquisa.'}
                    </td>
                  </tr>
                ) : (
                  filteredSystemRows.map((row) => (
                    <tr key={row.record_id} className="hover:bg-muted/30">
                      <td className="px-4 py-3">
                        <Link to={`/employees/${row.employee_id}`} className="font-medium hover:text-primary hover:underline">
                          {row.full_name}
                        </Link>
                        <p className="text-xs text-muted-foreground font-mono">{row.employee_code}</p>
                      </td>
                      <td className="px-4 py-3 font-mono text-xs">
                        {row.social_security_id ? (
                          row.social_security_id
                        ) : (
                          <Badge variant="outline" className="text-[10px] border-amber-500/40 bg-amber-500/10 text-amber-700">
                            Sem NISS
                          </Badge>
                        )}
                      </td>
                      <td className="px-4 py-3 text-right font-mono text-xs">{row.employee_rate}%</td>
                      <td className="px-4 py-3 text-right font-mono text-xs">{row.employer_rate}%</td>
                      <td className="px-4 py-3 text-right font-mono">{fmtMoney(row.base_salary)}</td>
                      <td className="px-4 py-3 text-right font-mono">{fmtMoney(row.additional_remunerations)}</td>
                      <td className="px-4 py-3 text-right font-mono font-semibold">{fmtMoney(row.inss_base)}</td>
                      <td className="px-4 py-3 text-right font-mono text-orange-600">{fmtMoney(row.employee_inss)}</td>
                      <td className="px-4 py-3 text-right font-mono text-blue-600">{fmtMoney(row.employer_inss)}</td>
                    </tr>
                  ))
                )}
              </tbody>
              {rows.length > 0 && (
                <tfoot className="border-t-2 border-border bg-muted/40 text-xs font-semibold">
                  <tr>
                    <td colSpan={4} className="px-4 py-3 uppercase text-muted-foreground">Totais da Folha</td>
                    <td className="px-4 py-3 text-right font-mono">{fmtMoney(totals.total_base_salary)}</td>
                    <td className="px-4 py-3 text-right font-mono">{fmtMoney(totals.total_additional_remunerations)}</td>
                    <td className="px-4 py-3 text-right font-mono">{fmtMoney(totals.total_inss_base)}</td>
                    <td className="px-4 py-3 text-right font-mono text-orange-600">{fmtMoney(totals.total_employee_inss)}</td>
                    <td className="px-4 py-3 text-right font-mono text-blue-600">{fmtMoney(totals.total_employer_inss)}</td>
                  </tr>
                </tfoot>
              )}
            </table>
          </div>
        </CardContent>
      </Card>
      </>
      )}
    </div>
  )
}
