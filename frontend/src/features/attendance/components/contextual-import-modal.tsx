import { useRef, useState } from 'react'
import { useTranslation } from 'react-i18next'
import {
  AlertTriangle,
  CheckCircle2,
  Download,
  FileSpreadsheet,
  Loader2,
  UploadCloud,
  Users,
  CalendarDays,
  Clock,
} from 'lucide-react'
import {
  Dialog,
  DialogContent,
  DialogDescription,
  DialogHeader,
  DialogTitle,
  DialogTrigger,
} from '@/components/ui/dialog'
import { Button } from '@/components/ui/button'
import { Badge } from '@/components/ui/badge'
import { Card, CardContent } from '@/components/ui/card'
import { Checkbox } from '@/components/ui/checkbox'
import { api, getApiErrorMessage } from '@/lib/api'

export type AttendanceImportContext = 'lates' | 'days_off' | 'vacations' | 'unjustified_absences'

interface UnmatchedEmployee {
  name: string
  rows_count: number
}

interface ContextualImportResponse {
  context: AttendanceImportContext
  sheet_title: string
  dry_run: boolean
  total_rows: number
  ready_records: number
  unique_employees_matched: number
  status_breakdown: {
    pending: number
    approved: number
    rejected: number
  }
  metrics: Record<string, number>
  anomalies: {
    missing_employee_name?: Array<{ row: number; external_id?: string }>
    unmatched_employees?: UnmatchedEmployee[]
    missing_date?: Array<{ row: number; employee?: string }>
    inverted_dates_swapped?: Array<{ row: number; employee?: string; original_start: string; original_end: string }>
    rejected_skipped?: Array<{ row: number; employee?: string }>
    duplicates_in_file?: Array<{ row: number; employee?: string; date?: string }>
  }
  imported: {
    records_created: number
    records_updated: number
    records_skipped: number
    payroll_records_marked_outdated: number
  }
  duration_seconds: number
}

const CONTEXT_CONFIG: Record<
  AttendanceImportContext,
  {
    templateFilename: string
    supportsIncludeRejected: boolean
  }
> = {
  lates: {
    templateFilename: 'Modelo_Importacao_Atrasos_HumanCore.xlsx',
    supportsIncludeRejected: true,
  },
  days_off: {
    templateFilename: 'Modelo_Importacao_Folgas_HumanCore.xlsx',
    supportsIncludeRejected: false,
  },
  vacations: {
    templateFilename: 'Modelo_Importacao_Ferias_HumanCore.xlsx',
    supportsIncludeRejected: false,
  },
  unjustified_absences: {
    templateFilename: 'Modelo_Importacao_Faltas_Injustificadas_HumanCore.xlsx',
    supportsIncludeRejected: true,
  },
}

interface ContextualImportModalProps {
  context: AttendanceImportContext
  onSuccess?: () => void
}

export function ContextualImportModal({ context, onSuccess }: ContextualImportModalProps) {
  const { t } = useTranslation()
  const config = CONTEXT_CONFIG[context]
  const [open, setOpen] = useState(false)
  const [step, setStep] = useState<'upload' | 'preview' | 'importing' | 'success'>('upload')
  const [file, setFile] = useState<File | null>(null)
  const [includeRejected, setIncludeRejected] = useState(false)
  const [preview, setPreview] = useState<ContextualImportResponse | null>(null)
  const [result, setResult] = useState<ContextualImportResponse | null>(null)
  const [loading, setLoading] = useState(false)
  const [downloadingTemplate, setDownloadingTemplate] = useState(false)
  const [isDragging, setIsDragging] = useState(false)
  const [errorMessage, setErrorMessage] = useState<string | null>(null)
  const fileInputRef = useRef<HTMLInputElement>(null)

  const resetState = () => {
    setFile(null)
    setPreview(null)
    setResult(null)
    setIncludeRejected(false)
    setStep('upload')
    setErrorMessage(null)
    setLoading(false)
    if (fileInputRef.current) {
      fileInputRef.current.value = ''
    }
  }

  const runPreview = async (selectedFile: File, withRejected: boolean) => {
    setErrorMessage(null)
    setLoading(true)
    try {
      const formData = new FormData()
      formData.append('file', selectedFile)
      formData.append('include_rejected', withRejected ? '1' : '0')

      const data = await api.upload<ContextualImportResponse>(
        `imports/attendance/${context}/preview`,
        formData,
      )
      setPreview(data)
      setStep('preview')
    } catch (err: unknown) {
      setErrorMessage(getApiErrorMessage(err, t('contextualImport.analysisError')))
    } finally {
      setLoading(false)
    }
  }

  const handleFileChange = async (selectedFile: File) => {
    setFile(selectedFile)
    await runPreview(selectedFile, includeRejected)
  }

  const handleToggleIncludeRejected = async (checked: boolean) => {
    setIncludeRejected(checked)
    if (file && step === 'preview') {
      await runPreview(file, checked)
    }
  }

  const handleProcessImport = async () => {
    if (!file) return
    setStep('importing')
    setErrorMessage(null)

    try {
      const formData = new FormData()
      formData.append('file', file)
      formData.append('include_rejected', includeRejected ? '1' : '0')

      const data = await api.upload<ContextualImportResponse>(
        `imports/attendance/${context}/process`,
        formData,
      )
      setResult(data)
      setStep('success')
      onSuccess?.()
    } catch (err: unknown) {
      setErrorMessage(getApiErrorMessage(err, t('contextualImport.processError')))
      setStep('preview')
    }
  }

  const handleDownloadTemplate = async () => {
    setErrorMessage(null)
    setDownloadingTemplate(true)
    try {
      await api.downloadFile(`imports/attendance/${context}/template`, config.templateFilename)
    } catch (err: unknown) {
      setErrorMessage(getApiErrorMessage(err, t('contextualImport.analysisError')))
    } finally {
      setDownloadingTemplate(false)
    }
  }

  const unmatchedEmployees = preview?.anomalies.unmatched_employees ?? []
  const missingNames = preview?.anomalies.missing_employee_name?.length ?? 0
  const missingDates = preview?.anomalies.missing_date?.length ?? 0
  const invertedDates = preview?.anomalies.inverted_dates_swapped?.length ?? 0
  const rejectedSkipped = preview?.anomalies.rejected_skipped?.length ?? 0
  const duplicatesInFile = preview?.anomalies.duplicates_in_file?.length ?? 0

  const hasAnomalies =
    unmatchedEmployees.length > 0 ||
    missingNames > 0 ||
    missingDates > 0 ||
    invertedDates > 0 ||
    rejectedSkipped > 0 ||
    duplicatesInFile > 0

  return (
    <Dialog
      open={open}
      onOpenChange={(isOpen) => {
        setOpen(isOpen)
        if (!isOpen) resetState()
      }}
    >
      <DialogTrigger asChild>
        <Button variant="outline" className="h-auto min-h-9 max-w-full whitespace-normal text-center">
          <FileSpreadsheet className="mr-2 h-4 w-4 shrink-0 text-emerald-600" />
          {t('contextualImport.importExcel')}
        </Button>
      </DialogTrigger>
      <DialogContent className="w-[95vw] max-w-4xl sm:max-w-4xl max-h-[90vh] overflow-y-auto">
        <DialogHeader>
          <DialogTitle className="flex items-center gap-2 text-xl font-semibold">
            <FileSpreadsheet className="h-5 w-5 text-emerald-600" />
            {t(`contextualImport.contexts.${context}.title`)}
          </DialogTitle>
          <DialogDescription>
            {t(`contextualImport.contexts.${context}.description`)}
          </DialogDescription>
        </DialogHeader>

        {errorMessage && (
          <div className="flex items-start gap-3 rounded-lg bg-destructive/10 p-4 text-sm text-destructive">
            <AlertTriangle className="h-5 w-5 shrink-0" />
            <p className="flex-1">{errorMessage}</p>
          </div>
        )}

        {step === 'upload' && (
          <div className="space-y-6 py-4">
            <div
              onClick={() => !loading && fileInputRef.current?.click()}
              onDragOver={(e) => {
                e.preventDefault()
                setIsDragging(true)
              }}
              onDragLeave={() => setIsDragging(false)}
              onDrop={(e) => {
                e.preventDefault()
                setIsDragging(false)
                const dropped = e.dataTransfer.files?.[0]
                if (dropped && !loading) void handleFileChange(dropped)
              }}
              className={`cursor-pointer rounded-xl border-2 border-dashed p-8 text-center transition-colors ${
                isDragging
                  ? 'border-primary bg-primary/5'
                  : 'border-muted-foreground/30 bg-muted/20 hover:border-primary/60 hover:bg-muted/40'
              }`}
            >
              <input
                ref={fileInputRef}
                type="file"
                accept=".xlsx,.xls,.csv"
                className="hidden"
                onChange={(e) => {
                  const f = e.target.files?.[0]
                  if (f) void handleFileChange(f)
                }}
              />
              <div className="flex flex-col items-center justify-center gap-3">
                <div className="rounded-full bg-emerald-500/10 p-4 text-emerald-600">
                  {loading ? <Loader2 className="h-8 w-8 animate-spin" /> : <UploadCloud className="h-8 w-8" />}
                </div>
                <div>
                  <p className="text-base font-medium">
                    {loading ? t('contextualImport.analyzing') : t('contextualImport.dropFile')}
                  </p>
                  <p className="mt-1 text-xs text-muted-foreground">
                    {t('contextualImport.compatibility')}
                  </p>
                </div>
              </div>
            </div>

            <div className="flex items-center justify-between gap-3 rounded-lg border bg-card p-4">
              <div>
                <h4 className="text-sm font-medium">{t('contextualImport.needTemplate')}</h4>
                <p className="text-xs text-muted-foreground">{t('contextualImport.templateDescription')}</p>
              </div>
              <Button
                variant="outline"
                size="sm"
                onClick={handleDownloadTemplate}
                disabled={downloadingTemplate}
                className="h-auto min-h-8 whitespace-normal text-center"
              >
                {downloadingTemplate ? (
                  <Loader2 className="mr-1.5 h-4 w-4 shrink-0 animate-spin" />
                ) : (
                  <Download className="mr-1.5 h-4 w-4 shrink-0" />
                )}
                {t('contextualImport.downloadTemplate')}
              </Button>
            </div>
          </div>
        )}

        {step === 'preview' && preview && (
          <div className="space-y-5 py-2">
            <div className="grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-4">
              <Card className="border-primary/20 bg-primary/5">
                <CardContent className="flex items-center gap-3.5 p-4">
                  <div className="rounded-lg bg-primary/10 p-2.5 text-primary shrink-0">
                    <FileSpreadsheet className="h-5 w-5" />
                  </div>
                  <div className="min-w-0">
                    <p className="text-xs font-medium text-muted-foreground leading-snug">
                      {t('contextualImport.totalRows')}
                    </p>
                    <p className="mt-0.5 text-2xl font-bold tabular-nums">{preview.total_rows}</p>
                  </div>
                </CardContent>
              </Card>

              <Card className="border-emerald-500/20 bg-emerald-500/5">
                <CardContent className="flex items-center gap-3.5 p-4">
                  <div className="rounded-lg bg-emerald-500/10 p-2.5 text-emerald-600 shrink-0">
                    <CheckCircle2 className="h-5 w-5" />
                  </div>
                  <div className="min-w-0">
                    <p className="text-xs font-medium text-muted-foreground leading-snug">
                      {t('contextualImport.readyRecords')}
                    </p>
                    <p className="mt-0.5 text-2xl font-bold tabular-nums text-emerald-700 dark:text-emerald-400">
                      {preview.ready_records}
                    </p>
                  </div>
                </CardContent>
              </Card>

              <Card className="border-blue-500/20 bg-blue-500/5">
                <CardContent className="flex items-center gap-3.5 p-4">
                  <div className="rounded-lg bg-blue-500/10 p-2.5 text-blue-600 shrink-0">
                    <Users className="h-5 w-5" />
                  </div>
                  <div className="min-w-0">
                    <p className="text-xs font-medium text-muted-foreground leading-snug">
                      {t('contextualImport.matchedEmployees')}
                    </p>
                    <p className="mt-0.5 text-2xl font-bold tabular-nums text-blue-700 dark:text-blue-400">
                      {preview.unique_employees_matched}
                    </p>
                  </div>
                </CardContent>
              </Card>

              <Card className="border-amber-500/20 bg-amber-500/5">
                <CardContent className="flex items-center gap-3.5 p-4">
                  <div className="rounded-lg bg-amber-500/10 p-2.5 text-amber-600 shrink-0">
                    {context === 'lates' ? (
                      <Clock className="h-5 w-5" />
                    ) : (
                      <CalendarDays className="h-5 w-5" />
                    )}
                  </div>
                  <div className="min-w-0">
                    <p className="text-xs font-medium text-muted-foreground leading-snug">
                      {context === 'lates'
                        ? t('contextualImport.totalLateMinutes')
                        : t('contextualImport.totalDays')}
                    </p>
                    <p className="mt-0.5 text-2xl font-bold tabular-nums text-amber-700 dark:text-amber-400">
                      {context === 'lates'
                        ? preview.metrics.total_late_minutes ?? 0
                        : preview.metrics.total_days ??
                          preview.metrics.total_vacation_days ??
                          preview.metrics.total_days_expanded ??
                          0}
                    </p>
                  </div>
                </CardContent>
              </Card>
            </div>

            <div className="flex flex-wrap items-center gap-2 text-sm">
              <span className="font-medium text-muted-foreground">{t('contextualImport.statusBreakdown')}:</span>
              <Badge variant="secondary" className="px-2.5 py-1 text-xs">
                {t('contextualImport.statuses.approved')}: {preview.status_breakdown.approved}
              </Badge>
              <Badge variant="secondary" className="px-2.5 py-1 text-xs">
                {t('contextualImport.statuses.pending')}: {preview.status_breakdown.pending}
              </Badge>
              <Badge variant="secondary" className="px-2.5 py-1 text-xs">
                {t('contextualImport.statuses.rejected')}: {preview.status_breakdown.rejected}
              </Badge>
            </div>

            {hasAnomalies && (
              <div className="space-y-3 rounded-lg border border-amber-500/20 bg-amber-500/10 p-4 text-sm">
                <div className="flex items-center gap-2 font-semibold text-amber-800 dark:text-amber-400">
                  <AlertTriangle className="h-4 w-4 shrink-0" />
                  {t('contextualImport.qualityDiagnosis')}
                </div>
                <ul className="list-inside list-disc space-y-1.5 text-muted-foreground">
                  {missingNames > 0 && (
                    <li>{t('contextualImport.anomalies.missingEmployeeName', { count: missingNames })}</li>
                  )}
                  {missingDates > 0 && (
                    <li>{t('contextualImport.anomalies.missingDate', { count: missingDates })}</li>
                  )}
                  {invertedDates > 0 && (
                    <li>{t('contextualImport.anomalies.invertedDates', { count: invertedDates })}</li>
                  )}
                  {rejectedSkipped > 0 && (
                    <li>{t('contextualImport.anomalies.rejectedSkipped', { count: rejectedSkipped })}</li>
                  )}
                  {duplicatesInFile > 0 && (
                    <li>{t('contextualImport.anomalies.duplicatesInFile', { count: duplicatesInFile })}</li>
                  )}
                  {unmatchedEmployees.length > 0 && (
                    <li>
                      {t('contextualImport.anomalies.unmatchedEmployees', {
                        count: unmatchedEmployees.length,
                      })}
                    </li>
                  )}
                </ul>

                {unmatchedEmployees.length > 0 && (
                  <div className="mt-2 flex max-h-40 flex-wrap gap-1.5 overflow-y-auto rounded-md border bg-background/80 p-3">
                    {unmatchedEmployees.map((u) => (
                      <Badge key={u.name} variant="outline" className="text-xs font-normal">
                        {u.name} ({u.rows_count})
                      </Badge>
                    ))}
                  </div>
                )}
              </div>
            )}

            {config.supportsIncludeRejected && (
              <div className="flex items-center space-x-2 border-t pt-2">
                <Checkbox
                  id={`include-rejected-${context}`}
                  checked={includeRejected}
                  disabled={loading}
                  onCheckedChange={(checked) => void handleToggleIncludeRejected(Boolean(checked))}
                />
                <label
                  htmlFor={`include-rejected-${context}`}
                  className="cursor-pointer text-sm font-medium leading-none"
                >
                  {t('contextualImport.includeRejected')}
                </label>
              </div>
            )}

            <div className="flex flex-wrap items-center justify-between gap-2 border-t pt-4">
              <Button variant="ghost" onClick={resetState}>
                {t('contextualImport.chooseAnotherFile')}
              </Button>
              <Button
                onClick={handleProcessImport}
                disabled={loading || preview.ready_records === 0}
                className="gap-2"
              >
                {loading ? (
                  <Loader2 className="h-4 w-4 animate-spin" />
                ) : (
                  <CheckCircle2 className="h-4 w-4 shrink-0" />
                )}
                {t('contextualImport.confirmImport', { count: preview.ready_records })}
              </Button>
            </div>
          </div>
        )}

        {step === 'importing' && (
          <div className="space-y-4 py-12 text-center">
            <Loader2 className="mx-auto h-12 w-12 animate-spin text-primary" />
            <div className="space-y-1">
              <h3 className="text-lg font-semibold">{t('contextualImport.processing')}</h3>
              <p className="text-sm text-muted-foreground">{t('contextualImport.processingDescription')}</p>
            </div>
          </div>
        )}

        {step === 'success' && result && (
          <div className="space-y-6 py-4 text-center">
            <div className="mx-auto inline-block rounded-full bg-emerald-500/10 p-4 text-emerald-600">
              <CheckCircle2 className="h-12 w-12" />
            </div>

            <div className="space-y-1">
              <h3 className="text-xl font-bold">{t('contextualImport.successTitle')}</h3>
              <p className="text-sm text-muted-foreground">{t('contextualImport.successDescription')}</p>
            </div>

            <div className="grid grid-cols-2 gap-3 text-left sm:grid-cols-4">
              <div className="rounded-lg border bg-card p-3">
                <p className="text-xs text-muted-foreground">{t('contextualImport.created')}</p>
                <p className="text-lg font-bold text-emerald-600">+{result.imported.records_created}</p>
              </div>
              <div className="rounded-lg border bg-card p-3">
                <p className="text-xs text-muted-foreground">{t('contextualImport.updated')}</p>
                <p className="text-lg font-bold text-blue-600">{result.imported.records_updated}</p>
              </div>
              <div className="rounded-lg border bg-card p-3">
                <p className="text-xs text-muted-foreground">{t('contextualImport.skipped')}</p>
                <p className="text-lg font-bold text-muted-foreground">{result.imported.records_skipped}</p>
              </div>
              <div className="rounded-lg border bg-card p-3">
                <p className="text-xs text-muted-foreground">{t('contextualImport.executionTime')}</p>
                <p className="text-lg font-bold">{result.duration_seconds}s</p>
              </div>
            </div>

            <div className="flex justify-center border-t pt-4">
              <Button onClick={() => setOpen(false)} className="px-8">
                {t('contextualImport.close')}
              </Button>
            </div>
          </div>
        )}
      </DialogContent>
    </Dialog>
  )
}
