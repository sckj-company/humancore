import { Fragment, useMemo, useRef, useState } from 'react'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { useTranslation } from 'react-i18next'
import { Link, useNavigate, useParams, useSearchParams } from 'react-router-dom'
import {
  ArrowLeft, ChevronDown, ChevronRight, Play, CheckCircle2, Lock, FileDown, Users,
  TrendingUp, Wallet, Building2, AlertTriangle, AlertCircle, Info,
  Loader2, Clock, Calendar, FileText, BarChart3, XCircle, Send,
  Banknote, RotateCcw, History, X, ExternalLink, Settings2, Calculator, Plus, Trash2, Search,
  Printer, RefreshCw, FileCheck2, FileUp, GripVertical, Copy, Paperclip, Upload, Download, ArrowUpDown, ArrowUp, ArrowDown,
} from 'lucide-react'
import { toast } from 'sonner'
import { api, getApiErrorMessage } from '@/lib/api'
import { formatMinutesToHours } from '@/lib/format'
import { useAuthStore, hasFieldPermission, hasPermission } from '@/stores/auth-store'
import { Button } from '@/components/ui/button'
import { Badge } from '@/components/ui/badge'
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card'
import { Checkbox } from '@/components/ui/checkbox'
import { Input } from '@/components/ui/input'
import { Label } from '@/components/ui/label'
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select'
import { Textarea } from '@/components/ui/textarea'
import {
  Dialog,
  DialogContent,
  DialogDescription,
  DialogFooter,
  DialogHeader,
  DialogTitle,
} from '@/components/ui/dialog'
import { LoadingState, ErrorState } from '@/components/shared/page-header'
import { PdfLanguageDialog, usePdfLanguagePrompt, type PdfLanguage } from '@/components/shared/pdf-language-dialog'
import { DocumentSignaturesButton } from '@/features/signatures/mobile-signature-dialog'
import { ProcessPeriodDialog } from '@/features/payroll/process-period-dialog'
import { PayrollPeriodReportDialog } from '@/features/payroll/payroll-period-report-dialog'
import { DuplicatePeriodDialog } from '@/features/payroll/duplicate-period-dialog'
import { ContextualChatButton } from '@/features/chat/components/contextual-chat-button'
import type {
  PayrollPeriod,
  PayrollPeriodEvent,
  PayrollRecord,
  PayrollValidationIssue,
  PayrollValidationReport,
} from '@/types'

// ─── Helpers ────────────────────────────────────────────────────────────────

const fmt = new Intl.NumberFormat('pt-AO', { minimumFractionDigits: 2, maximumFractionDigits: 2 })
const fmtCurrency = (n?: number | null) => (n != null ? fmt.format(n) : '—')

function formatDate(date?: string | null, locale = 'pt-AO'): string {
  if (!date) return '—'
  const raw = String(date).trim().split('T')[0]
  const [y, m, d] = raw.split('-').map(Number)
  if (!isNaN(y) && !isNaN(m) && !isNaN(d)) {
    return new Intl.DateTimeFormat(locale, { day: '2-digit', month: 'long', year: 'numeric' }).format(
      new Date(y, m - 1, d),
    )
  }
  return date
}

function getPayrollComponent(record: PayrollRecord, code: string): { amount: number; rate: number | null } | null {
  const item = record.items?.find((entry) => entry.code === code)
  if (item) {
    return { amount: Math.abs(Number(item.amount)), rate: item.rate == null ? null : Number(item.rate) }
  }

  const legacyItem = record.details?.breakdown?.find((entry) => entry.code === code)
  if (legacyItem) return { amount: Math.abs(Number(legacyItem.amount)), rate: null }

  return null
}

function formatRate(rate: number | null): string | null {
  return rate == null || !Number.isFinite(rate)
    ? null
    : `${new Intl.NumberFormat('pt-AO', { maximumFractionDigits: 2 }).format(rate)}%`
}

function formatSignedAmount(amount: number | null | undefined): string {
  if (amount == null || !Number.isFinite(amount)) return '—'
  const abs = Math.abs(amount)
  return `${amount < 0 ? '-' : ''}${fmtCurrency(abs)}`
}

const LIVE_CHECKED_VALIDATION_CODES = new Set([
  'MISSING_CONTRACT',
  'EXPIRED_CONTRACT',
  'MISSING_INSS_RULE',
  'MISSING_IRT_TABLE',
])

function formatValidationIssueMessage(
  t: ReturnType<typeof useTranslation>['t'],
  issue: {
    code: string
    message: string
    employee_name?: string
    params?: Record<string, string | number | null | undefined>
  },
  fallbackEmployeeName?: string,
): string {
  const employeeName = issue.employee_name ?? issue.params?.employee_name ?? fallbackEmployeeName ?? ''
  return t(`payroll.detail.validation.issues.${issue.code}`, {
    ...(issue.params ?? {}),
    employee_name: employeeName,
    defaultValue: issue.message,
  })
}

function getValidationIssueAction(issue: PayrollValidationIssue): { to: string; labelKey: string; defaultLabel: string } | null {
  switch (issue.code) {
    case 'MISSING_INSS_RULE':
      return { to: '/settings/payroll-tax-rules?tab=inss', labelKey: 'payroll.detail.validation.resolveInss', defaultLabel: 'Configurar INSS' }
    case 'MISSING_IRT_TABLE':
      return { to: '/settings/payroll-tax-rules?tab=irt', labelKey: 'payroll.detail.validation.resolveIrt', defaultLabel: 'Configurar IRT' }
    case 'MISSING_CONTRACT':
    case 'EXPIRED_CONTRACT':
      return issue.employee_id
        ? { to: `/employees/${issue.employee_id}?tab=contract`, labelKey: 'payroll.detail.validation.resolveContract', defaultLabel: 'Gerir contrato' }
        : null
    case 'UNREGULATED_COMPONENT':
      return { to: '/settings/salary-component-regulations', labelKey: 'payroll.detail.validation.resolveRegulation', defaultLabel: 'Regulamentar' }
    case 'PENDING_LEAVES':
      return { to: '/leave', labelKey: 'payroll.detail.validation.resolveLeaves', defaultLabel: 'Ver licenças' }
    default:
      return null
  }
}

// ─── Status config ──────────────────────────────────────────────────────────

const statusConfig: Record<string, { label: string; color: string }> = {
  open: { label: 'Aberto', color: 'bg-blue-500/10 text-blue-600 border-blue-500/20' },
  processing: { label: 'A Processar', color: 'bg-amber-500/10 text-amber-600 border-amber-500/20' },
  completed: { label: 'Calculado', color: 'bg-indigo-500/10 text-indigo-600 border-indigo-500/20' },
  failed: { label: 'Com Erros', color: 'bg-red-500/10 text-red-600 border-red-500/20' },
  pending_validation: { label: 'Pendente Validação', color: 'bg-cyan-500/10 text-cyan-600 border-cyan-500/20' },
  pending_approval: { label: 'Pendente Aprovação', color: 'bg-orange-500/10 text-orange-600 border-orange-500/20' },
  approved: { label: 'Aprovado', color: 'bg-emerald-500/10 text-emerald-600 border-emerald-500/20' },
  paid: { label: 'Pago', color: 'bg-green-500/10 text-green-600 border-green-500/20' },
  closed: { label: 'Fechado', color: 'bg-muted text-muted-foreground border-border' },
  cancelled: { label: 'Cancelado', color: 'bg-red-500/10 text-red-600 border-red-500/20' },
}

const eventLabel: Record<string, string> = {
  simulated: 'Simulado',
  processed: 'Processado',
  validated: 'Validado',
  submitted: 'Submetido',
  approved: 'Aprovado',
  rejected: 'Rejeitado',
  closed: 'Fechado',
  reopened: 'Reaberto',
  paid: 'Pago',
  marked_historical: 'Histórica',
}

const eventColor: Record<string, string> = {
  simulated: 'bg-blue-500/10 text-blue-600 border-blue-500/20',
  processed: 'bg-indigo-500/10 text-indigo-600 border-indigo-500/20',
  validated: 'bg-cyan-500/10 text-cyan-600 border-cyan-500/20',
  submitted: 'bg-indigo-500/10 text-indigo-600 border-indigo-500/20',
  approved: 'bg-emerald-500/10 text-emerald-600 border-emerald-500/20',
  rejected: 'bg-red-500/10 text-red-600 border-red-500/20',
  closed: 'bg-muted text-muted-foreground border-border',
  reopened: 'bg-amber-500/10 text-amber-600 border-amber-500/20',
  paid: 'bg-green-500/10 text-green-600 border-green-500/20',
  marked_historical: 'bg-blue-500/10 text-blue-600 border-blue-500/20',
}

const categoryConfig: Record<string, { label: string; color: string }> = {
  earning: { label: 'Vencimento', color: 'text-emerald-600' },
  deduction: { label: 'Desconto', color: 'text-red-600' },
  tax: { label: 'Imposto', color: 'text-orange-600' },
  employer_contribution: { label: 'Encargo Patronal', color: 'text-blue-600' },
  employer_cost: { label: 'Custo Total', color: 'text-indigo-600' },
}

// ─── Main Page ───────────────────────────────────────────────────────────────

export function PayrollPeriodDetailPage({ section = 'summary' }: { section?: 'summary' | 'validations' | 'history' } = {}) {
  const { id } = useParams<{ id: string }>()
  const navigate = useNavigate()
  const { t, i18n } = useTranslation()
  const [searchParams] = useSearchParams()
  const rawTab = searchParams.get('tab')
  const activeTab = rawTab ? (rawTab === 'detail' ? 'summary' : rawTab) : section
  const qc = useQueryClient()
  const user = useAuthStore((s) => s.user)
  const locale = i18n.language || 'pt-AO'

  const [approveOpen, setApproveOpen] = useState(false)
  const [rejectOpen, setRejectOpen] = useState(false)
  const [rejectReason, setRejectReason] = useState('')
  const [reopenOpen, setReopenOpen] = useState(false)
  const [reopenReason, setReopenReason] = useState('')
  const [warningsAck, setWarningsAck] = useState(false)
  const [processOpen, setProcessOpen] = useState(false)
  const [reportOpen, setReportOpen] = useState(false)
  const [duplicateOpen, setDuplicateOpen] = useState(false)
  const attachmentInputRef = useRef<HTMLInputElement>(null)
  const pdfPrompt = usePdfLanguagePrompt()

  const { data, isLoading, isError, refetch } = useQuery({
    queryKey: ['payroll-period', id],
    queryFn: () => api.get<PayrollPeriod>(`payroll/periods/${id}`),
    enabled: !!id,
    staleTime: 0,
    refetchOnMount: 'always',
    refetchOnWindowFocus: true,
    refetchInterval: (query) => (query.state.data?.status === 'processing' ? 800 : false),
  })

  const statusNow = data?.status
  const needsValidation =
    statusNow === 'open' ||
    statusNow === 'failed' ||
    statusNow === 'processing' ||
    statusNow === 'completed' ||
    statusNow === 'pending_validation'

  const {
    data: validationReport,
    refetch: refetchValidations,
    isFetching: isValidating,
  } = useQuery({
    queryKey: ['payroll-period-validations', id],
    queryFn: () => api.get<PayrollValidationReport>(`payroll/periods/${id}/validations`),
    enabled: !!id && needsValidation,
    staleTime: 0,
    refetchOnMount: 'always',
    refetchOnWindowFocus: true,
  })

  const invalidate = () => {
    qc.invalidateQueries({ queryKey: ['payroll-period', id] })
    qc.invalidateQueries({ queryKey: ['payroll-periods'] })
    qc.invalidateQueries({ queryKey: ['payroll-period-validations', id] })
  }

  const openProcess = () => setProcessOpen(true)

  const submitMutation = useMutation({
    mutationFn: () => api.post(`payroll/periods/${id}/submit`),
    onSuccess: () => {
      toast.success(t('payroll.detail.messages.submitted', { defaultValue: 'Período submetido para aprovação' }))
      setWarningsAck(false)
      invalidate()
      navigate(`/payroll/${id}/validations`, { replace: true })
    },
    onError: (e) => toast.error(getApiErrorMessage(e, t('payroll.detail.messages.submitError', { defaultValue: 'Erro ao submeter' }))),
  })

  const approveMutation = useMutation({
    mutationFn: () => api.post(`payroll/periods/${id}/approve`),
    onSuccess: () => {
      toast.success(t('payroll.detail.messages.approved', { defaultValue: 'Folha aprovada com sucesso' }))
      setApproveOpen(false)
      invalidate()
    },
    onError: (e) => toast.error(getApiErrorMessage(e, t('payroll.detail.messages.approveError', { defaultValue: 'Erro ao aprovar' }))),
  })

  const rejectMutation = useMutation({
    mutationFn: (reason: string) => api.post(`payroll/periods/${id}/reject`, { reason }),
    onSuccess: () => {
      toast.success(t('payroll.detail.messages.rejected', { defaultValue: 'Folha rejeitada; devolvida para correções' }))
      setRejectOpen(false)
      setRejectReason('')
      invalidate()
    },
    onError: (e) => toast.error(getApiErrorMessage(e, t('payroll.detail.messages.rejectError', { defaultValue: 'Erro ao rejeitar' }))),
  })

  const closeMutation = useMutation({
    mutationFn: () => api.post(`payroll/periods/${id}/close`),
    onSuccess: () => { toast.success(t('payroll.detail.messages.closed', { defaultValue: 'Período fechado' })); invalidate() },
    onError: (e) => toast.error(getApiErrorMessage(e, t('payroll.detail.messages.closeError', { defaultValue: 'Erro ao fechar' }))),
  })

  const reopenMutation = useMutation({
    mutationFn: (reason: string) => api.post(`payroll/periods/${id}/reopen`, { reason }),
    onSuccess: () => {
      toast.success(t('payroll.detail.messages.reopened', { defaultValue: 'Período reaberto para recálculo' }))
      setReopenOpen(false)
      setReopenReason('')
      invalidate()
    },
    onError: (e) => toast.error(getApiErrorMessage(e, t('payroll.detail.messages.reopenError', { defaultValue: 'Erro ao reabrir' }))),
  })

  const payMutation = useMutation({
    mutationFn: () => api.post(`payroll/periods/${id}/pay`),
    onSuccess: () => { toast.success(t('payroll.detail.messages.paid', { defaultValue: 'Pagamento registado' })); invalidate() },
    onError: (e) => toast.error(getApiErrorMessage(e, t('payroll.detail.messages.payError', { defaultValue: 'Erro ao registar pagamento' }))),
  })

  const recalculateMutation = useMutation({
    mutationFn: (recordsPayload: Array<Record<string, unknown>>) =>
      api.post<PayrollPeriod>(`payroll/periods/${id}/recalculate`, { records: recordsPayload }),
    onSuccess: (updatedPeriod) => {
      toast.success(t('payroll.detail.recalculatedSuccess'))
      qc.setQueryData(['payroll-period', id], updatedPeriod)
      invalidate()
    },
    onError: (e) => toast.error(getApiErrorMessage(e, t('payroll.detail.recalculateError'))),
  })

  const reorderRecordsMutation = useMutation({
    mutationFn: (recordIds: number[]) =>
      api.post<PayrollPeriod>(`payroll/periods/${id}/records/reorder`, { record_ids: recordIds }),
    onMutate: async (recordIds) => {
      const queryKey = ['payroll-period', id] as const
      await qc.cancelQueries({ queryKey })
      const previous = qc.getQueryData<PayrollPeriod>(queryKey)
      if (previous?.records) {
        const byId = new Map(previous.records.map((rec) => [rec.id, rec]))
        const reorderedSubset = recordIds
          .map((rid) => byId.get(rid))
          .filter((rec): rec is PayrollRecord => Boolean(rec))
        if (reorderedSubset.length === recordIds.length) {
          const subsetSet = new Set(recordIds)
          let subsetCursor = 0
          const nextRecords = previous.records.map((rec) =>
            subsetSet.has(rec.id) ? reorderedSubset[subsetCursor++] : rec,
          )
          qc.setQueryData<PayrollPeriod>(queryKey, {
            ...previous,
            records: nextRecords,
          })
        }
      }
      return { previous, queryKey }
    },
    onSuccess: (updatedPeriod) => {
      qc.setQueryData(['payroll-period', id], updatedPeriod)
    },
    onError: (e, _vars, context) => {
      if (context?.previous) {
        qc.setQueryData(context.queryKey, context.previous)
      }
      toast.error(getApiErrorMessage(e, t('payroll.detail.reorderError', { defaultValue: 'Não foi possível reordenar os funcionários da folha.' })))
    },
  })

  const canReorderRecords =
    hasPermission(user, 'process_payroll')
    || hasPermission(user, 'approve_payroll')
    || hasPermission(user, 'close_payroll')

  const markHistoricalMutation = useMutation({
    mutationFn: () => api.post<PayrollPeriod>(`payroll/periods/${id}/mark-historical`, { status: 'paid' }),
    onSuccess: () => {
      toast.success(
        t('payroll.periodsPage.markedHistoricalSuccess', {
          defaultValue: 'Período marcado como folha histórica. Já pode anexar os relatórios.',
        }),
      )
      invalidate()
      setReportOpen(true)
    },
    onError: (e) => toast.error(getApiErrorMessage(e, t('common.error'))),
  })

  const uploadAttachmentMutation = useMutation({
    mutationFn: (file: File) => {
      const formData = new FormData()
      formData.append('file', file)
      return api.upload<PayrollPeriod>(`payroll/periods/${id}/attachment`, formData)
    },
    onSuccess: (updatedPeriod) => {
      qc.setQueryData(['payroll-period', id], updatedPeriod)
      invalidate()
      toast.success(t('payroll.detail.attachmentUploaded', { defaultValue: 'Anexo da folha salarial guardado com sucesso.' }))
    },
    onError: (e) => toast.error(getApiErrorMessage(e, t('payroll.detail.attachmentUploadError', { defaultValue: 'Não foi possível guardar o anexo da folha.' }))),
  })

  const deleteAttachmentMutation = useMutation({
    mutationFn: () => api.delete<PayrollPeriod>(`payroll/periods/${id}/attachment`),
    onSuccess: (updatedPeriod) => {
      qc.setQueryData(['payroll-period', id], updatedPeriod)
      invalidate()
      toast.success(t('payroll.detail.attachmentDeleted', { defaultValue: 'Anexo da folha salarial removido.' }))
    },
    onError: (e) => toast.error(getApiErrorMessage(e, t('payroll.detail.attachmentDeleteError', { defaultValue: 'Não foi possível remover o anexo.' }))),
  })

  const handleDownloadAttachment = async () => {
    if (!data?.attachment) return
    try {
      await api.downloadFile(`payroll/periods/${id}/attachment/download`, data.attachment.name)
    } catch (error) {
      toast.error(getApiErrorMessage(error, t('payroll.detail.attachmentDownloadError', { defaultValue: 'Não foi possível descarregar o anexo.' })))
    }
  }

  const downloadPayslip = (recordId: number, filename: string) => {
    pdfPrompt.requestPdf(async (lang: PdfLanguage) => {
      const tid = toast.loading(t('payroll.detail.payslipGenerating'))
      try {
        await api.downloadFile(`payroll/records/${recordId}/payslip.pdf`, filename, { lang })
        toast.success(t('payslips.downloaded'), { id: tid })
      } catch (error) {
        toast.error(getApiErrorMessage(error, t('payslips.downloadError')), { id: tid })
      }
    })
  }

  const downloadPeriodPayroll = (filename: string) => {
    pdfPrompt.requestPdf(async (lang: PdfLanguage) => {
      const tid = toast.loading(t('payroll.detail.periodPdfGenerating'))
      try {
        await api.downloadFile(`payroll/periods/${id}/payslip.pdf`, filename, { lang })
        toast.success(t('payroll.detail.periodPdfDownloaded'), { id: tid })
      } catch (error) {
        toast.error(getApiErrorMessage(error, t('payroll.detail.periodPdfError')), { id: tid })
      }
    })
  }

  const downloadPeriodInssMap = (filename: string) => {
    pdfPrompt.requestPdf(async (lang: PdfLanguage) => {
      const tid = toast.loading(t('payroll.detail.inssMapGenerating', { defaultValue: 'A gerar mapa de INSS…' }))
      try {
        await api.downloadFile(`payroll/periods/${id}/inss-map.pdf`, filename, { lang })
        toast.success(t('payroll.detail.inssMapDownloaded', { defaultValue: 'Mapa de INSS descarregado.' }), { id: tid })
      } catch (error) {
        toast.error(getApiErrorMessage(error, t('payroll.detail.inssMapError', { defaultValue: 'Não foi possível gerar o mapa de INSS.' })), { id: tid })
      }
    })
  }

  const downloadPeriodIrtMap = (filename: string) => {
    pdfPrompt.requestPdf(async (lang: PdfLanguage) => {
      const tid = toast.loading(t('payroll.detail.irtMapGenerating', { defaultValue: 'A gerar mapa de IRT…' }))
      try {
        await api.downloadFile(`payroll/periods/${id}/irt-map.pdf`, filename, { lang })
        toast.success(t('payroll.detail.irtMapDownloaded', { defaultValue: 'Mapa de IRT descarregado.' }), { id: tid })
      } catch (error) {
        toast.error(getApiErrorMessage(error, t('payroll.detail.irtMapError', { defaultValue: 'Não foi possível gerar o mapa de IRT.' })), { id: tid })
      }
    })
  }

  const printBulkPayslips = (recordIds: number[]) => {
    if (recordIds.length === 0) {
      toast.warning(t('payroll.detail.selectAtLeastOneEmployee', { defaultValue: 'Selecione pelo menos um funcionário.' }))
      return
    }
    pdfPrompt.requestPdf(async (lang: PdfLanguage) => {
      const printWindow = window.open('', '_blank')
      const tid = toast.loading(t('payroll.detail.bulkPayslipsGenerating', { defaultValue: 'A gerar recibos selecionados…' }))
      try {
        const blob = await api.fetchBlobPost(
          `payroll/periods/${id}/payslips/bulk.pdf`,
          { record_ids: recordIds, lang, disposition: 'inline' },
        )
        const blobUrl = URL.createObjectURL(blob)
        if (printWindow) {
          printWindow.location.href = blobUrl
          window.setTimeout(() => URL.revokeObjectURL(blobUrl), 60_000)
        } else {
          const anchor = document.createElement('a')
          anchor.href = blobUrl
          anchor.download = `recibos-lote-${id}.pdf`
          document.body.appendChild(anchor)
          anchor.click()
          anchor.remove()
          window.setTimeout(() => URL.revokeObjectURL(blobUrl), 5_000)
        }
        toast.success(t('payroll.detail.bulkPayslipsReady', { defaultValue: 'Recibos prontos para impressão.' }), { id: tid })
      } catch (error) {
        printWindow?.close()
        toast.error(getApiErrorMessage(error, t('payroll.detail.bulkPayslipsError', { defaultValue: 'Não foi possível gerar os recibos em massa.' })), { id: tid })
      }
    })
  }

  const downloadBulkPayslips = (recordIds: number[], filename: string) => {
    if (recordIds.length === 0) {
      toast.warning(t('payroll.detail.selectAtLeastOneEmployee', { defaultValue: 'Selecione pelo menos um funcionário.' }))
      return
    }
    pdfPrompt.requestPdf(async (lang: PdfLanguage) => {
      const tid = toast.loading(t('payroll.detail.bulkPayslipsGenerating', { defaultValue: 'A gerar recibos selecionados…' }))
      try {
        await api.downloadFilePost(
          `payroll/periods/${id}/payslips/bulk.pdf`,
          { record_ids: recordIds, lang, disposition: 'attachment' },
          filename,
        )
        toast.success(t('payslips.downloaded'), { id: tid })
      } catch (error) {
        toast.error(getApiErrorMessage(error, t('payroll.detail.bulkPayslipsError', { defaultValue: 'Não foi possível gerar os recibos em massa.' })), { id: tid })
      }
    })
  }

  if (isLoading) return <LoadingState />
  if (isError) return <ErrorState message={t('payroll.detail.messages.loadError', { defaultValue: 'Não foi possível carregar o período.' })} onRetry={refetch} />
  if (!data) return null

  const records = data.records ?? []
  const status = statusConfig[data.status] ?? { label: data.status, color: 'bg-muted text-muted-foreground' }

  const recordsWithErrors = records.filter(
    (r) => r.validation_errors && r.validation_errors.length > 0,
  )
  const blockingErrors = recordsWithErrors.filter((r) =>
    r.validation_errors?.some((e) => e.severity === 'error' || e.severity === 'blocking'),
  )
  const warnings = recordsWithErrors.filter((r) =>
    r.validation_errors?.every((e) => e.severity !== 'error' && e.severity !== 'blocking'),
  )

  const hasLiveReport = validationReport !== undefined
  const blockingCount = hasLiveReport ? validationReport.blocking_count : blockingErrors.length
  const warningCount = hasLiveReport ? validationReport.warning_count : warnings.length
  const canSubmit =
    (data.status === 'completed' || data.status === 'pending_validation') &&
    hasPermission(user, 'process_payroll') &&
    blockingCount === 0 &&
    (warningCount === 0 || warningsAck)
  const submitDisabledReason =
    blockingCount > 0
      ? t('payroll.detail.validation.submitBlockedErrors', {
        count: blockingCount,
        defaultValue: `Existem ${blockingCount} erro(s) impeditivo(s). Corrija antes de submeter.`,
      })
      : warningCount > 0 && !warningsAck
        ? t('payroll.detail.validation.submitConfirmWarnings', {
          defaultValue: 'Confirme que reviu os avisos antes de submeter.',
        })
        : undefined

  // KPI calculations
  const totalGross = data.total_gross ?? records.reduce((s, r) => s + (r.gross_salary ?? 0), 0)
  const totalNet = data.total_net ?? records.reduce((s, r) => s + (r.net_salary ?? 0), 0)
  const totalEmployerCost = data.totals_snapshot?.total_employer_cost
    ?? records.reduce((s, r) => s + (r.employer_cost ?? r.gross_salary ?? 0), 0)
  const employeeCount = data.employee_count ?? records.length

  const events = data.events ?? []

  return (
    <div className="space-y-6">
      {/* Breadcrumb */}
      <div className="flex items-center justify-between">
        <div className="flex items-center gap-2 text-sm text-muted-foreground">
          <Button variant="ghost" size="icon-sm" asChild>
            <Link to="/payroll"><ArrowLeft className="h-4 w-4" /></Link>
          </Button>
          <Link to="/payroll" className="hover:text-foreground transition-colors">{t('payroll.detail.breadcrumb')}</Link>
          <ChevronRight className="h-3.5 w-3.5" />
          <span className="text-foreground font-semibold">{data.name}</span>
        </div>
        <Button variant="outline" size="sm" asChild>
          <Link to="/payroll"><ArrowLeft className="mr-1.5 h-3.5 w-3.5" />{t('payroll.detail.back')}</Link>
        </Button>
      </div>

      {/* Hero Card */}
      <Card className="border-border/80 shadow-xs bg-card">
        <CardContent className="p-6">
          <div className="flex flex-col lg:flex-row lg:items-center justify-between gap-6">
            <div className="flex flex-col sm:flex-row items-start gap-5">
              <div className="rounded-xl bg-primary/10 p-3.5 text-primary shrink-0">
                <FileText className="h-7 w-7" />
              </div>
              <div className="min-w-0">
                <div className="flex flex-wrap items-center gap-2">
                  <h1 className="text-2xl font-bold tracking-tight text-foreground">{data.name}</h1>
                  <Badge variant="outline" className={`font-medium ${status.color}`}>
                    {t(`payroll.periodStatuses.${data.status}`, { defaultValue: status.label })}
                  </Badge>
                  {(data.is_external || data.totals_snapshot?.is_external) && (
                    <Badge variant="outline" className="text-xs">
                      {t('payroll.periodsPage.historicalBadge', { defaultValue: 'Histórica' })}
                    </Badge>
                  )}
                </div>
                <p className="mt-1.5 text-sm text-muted-foreground flex flex-wrap items-center gap-3">
                  <span className="inline-flex items-center gap-1.5">
                    <Calendar className="h-3.5 w-3.5" />
                    {formatDate(data.period_start, locale)} – {formatDate(data.period_end, locale)}
                  </span>
                  <span className="inline-flex items-center gap-1.5">
                    <Clock className="h-3.5 w-3.5" />
                    {t(`payroll.periodTypes.${data.period_type}`)}
                  </span>
                  {data.payment_date && (
                    <span className="inline-flex items-center gap-1.5">
                      <Wallet className="h-3.5 w-3.5" />
                      {t('payroll.detail.paymentDate')} {formatDate(data.payment_date, locale)}
                    </span>
                  )}
                </p>
                {data.approved_at && (
                  <p className="mt-1 text-xs text-muted-foreground">
                    {t('payroll.detail.approvedAt')} {formatDate(data.approved_at, locale)}
                  </p>
                )}
              </div>
            </div>
            {/* Contextual Actions */}
            <div className="flex flex-wrap items-center justify-end gap-2 shrink-0">
              <ContextualChatButton
                contextType="payroll_period"
                contextId={data.id}
                contextLabel={`Folha: ${data.name}`}
                contextUrl={`/payroll/${data.id}`}
                label="Chat da Folha"
              />
              {(data.status === 'open' ||
                data.status === 'failed' ||
                data.status === 'processing' ||
                data.status === 'completed' ||
                data.status === 'pending_validation') &&
                hasPermission(user, 'process_payroll') && (
                  <Button size="sm" onClick={openProcess}>
                    <Play className="mr-1.5 h-3.5 w-3.5" />
                    {t('payroll.detail.process')}
                  </Button>
                )}
              {(data.status === 'open' || data.status === 'failed') &&
                records.length === 0 &&
                (hasPermission(user, 'process_payroll') ||
                  hasPermission(user, 'approve_payroll') ||
                  hasPermission(user, 'close_payroll')) && (
                  <Button
                    size="sm"
                    variant="outline"
                    disabled={markHistoricalMutation.isPending}
                    onClick={() => {
                      if (
                        window.confirm(
                          t('payroll.periodsPage.markHistoricalConfirm', {
                            name: data.name,
                            defaultValue: `Converter o período "${data.name}" em folha histórica (sem processamento no sistema) para enviar os relatórios já prontos?`,
                          }),
                        )
                      ) {
                        markHistoricalMutation.mutate()
                      }
                    }}
                  >
                    {markHistoricalMutation.isPending ? (
                      <Loader2 className="mr-1.5 h-3.5 w-3.5 animate-spin" />
                    ) : (
                      <FileUp className="mr-1.5 h-3.5 w-3.5" />
                    )}
                    {t('payroll.periodsPage.markHistoricalAction', {
                      defaultValue: 'Enviar Relatórios (Sem Processar)',
                    })}
                  </Button>
                )}
              {data.status === 'processing' && (
                <div className="flex items-center gap-2 rounded-lg bg-amber-500/10 border border-amber-500/30 px-3 py-1.5 text-xs text-amber-700">
                  <Loader2 className="h-3.5 w-3.5 animate-spin" />
                  {data.progress_message ?? t('payroll.detail.processing')}
                  {data.progress_total != null && (
                    <span className="font-mono">
                      ({data.progress_done ?? 0}/{data.progress_total})
                    </span>
                  )}
                </div>
              )}
              {(data.status === 'completed' || data.status === 'pending_validation') && hasPermission(user, 'process_payroll') && (
                <Button
                  size="sm"
                  onClick={() => submitMutation.mutate()}
                  disabled={!canSubmit || submitMutation.isPending}
                  title={submitDisabledReason}
                >
                  {submitMutation.isPending
                    ? <Loader2 className="mr-1.5 h-3.5 w-3.5 animate-spin" />
                    : <Send className="mr-1.5 h-3.5 w-3.5" />}
                  {t('payroll.detail.submit')}
                </Button>
              )}
              {(data.status === 'completed' || data.status === 'pending_approval') && hasPermission(user, 'approve_payroll') && (
                <>
                  <DocumentSignaturesButton
                    signableType="payroll_period"
                    signableId={Number(id)}
                    documentTitle={data.name ?? `Folha #${id}`}
                  />
                  <Button
                    size="sm"
                    onClick={() => setApproveOpen(true)}
                    disabled={approveMutation.isPending}
                  >
                    {approveMutation.isPending
                      ? <Loader2 className="mr-1.5 h-3.5 w-3.5 animate-spin" />
                      : <CheckCircle2 className="mr-1.5 h-3.5 w-3.5" />}
                    {t('payroll.detail.approve')}
                  </Button>
                  <Button
                    size="sm"
                    variant="destructive"
                    onClick={() => setRejectOpen(true)}
                    disabled={rejectMutation.isPending}
                  >
                    <X className="mr-1.5 h-3.5 w-3.5" />
                    {t('payroll.detail.reject')}
                  </Button>
                </>
              )}
              {(data.status === 'completed' || data.status === 'approved') && hasPermission(user, 'close_payroll') && (
                <Button
                  size="sm"
                  variant="outline"
                  onClick={() => closeMutation.mutate()}
                  disabled={closeMutation.isPending}
                >
                  {closeMutation.isPending
                    ? <Loader2 className="mr-1.5 h-3.5 w-3.5 animate-spin" />
                    : <Lock className="mr-1.5 h-3.5 w-3.5" />}
                  {t('payroll.detail.close')}
                </Button>
              )}
              {(data.status === 'approved' || data.status === 'closed') && hasPermission(user, 'close_payroll') && (
                <Button
                  size="sm"
                  onClick={() => payMutation.mutate()}
                  disabled={payMutation.isPending}
                >
                  {payMutation.isPending
                    ? <Loader2 className="mr-1.5 h-3.5 w-3.5 animate-spin" />
                    : <Banknote className="mr-1.5 h-3.5 w-3.5" />}
                  {t('payroll.detail.registerPayment')}
                </Button>
              )}
              {(hasPermission(user, 'create_payroll') || hasPermission(user, 'process_payroll')) && (
                <Button
                  size="sm"
                  variant="outline"
                  onClick={() => setDuplicateOpen(true)}
                >
                  <Copy className="mr-1.5 h-3.5 w-3.5" />
                  {t('payroll.duplicate.button', { defaultValue: 'Duplicar Folha' })}
                </Button>
              )}
              {(data.status === 'approved' || data.status === 'closed' || data.status === 'paid') && (
                <Button
                  size="sm"
                  variant="outline"
                  onClick={() => setReportOpen(true)}
                >
                  <FileCheck2 className="mr-1.5 h-3.5 w-3.5 text-primary" />
                  {t('payrollReport.manageButton', { defaultValue: 'Relatório & Documentos' })}
                  {(data.report?.documents_count ?? 0) > 0 && (
                    <Badge variant="secondary" className="ml-1.5 h-4 px-1 text-[10px]">
                      {data.report?.documents_count}
                    </Badge>
                  )}
                </Button>
              )}
              {data.status === 'closed' && hasPermission(user, 'close_payroll') && (
                <Button
                  size="sm"
                  variant="outline"
                  onClick={() => setReopenOpen(true)}
                >
                  <RotateCcw className="mr-1.5 h-3.5 w-3.5" />
                  {t('payroll.detail.reopen')}
                </Button>
              )}
            </div>
          </div>
        </CardContent>
      </Card>

      {/* KPI Bar */}
      <div className="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
        <KpiCard
          icon={<Users className="h-5 w-5" />}
          iconBg="bg-blue-500/10 text-blue-600"
          label={t('payroll.detail.employees')}
          value={String(employeeCount)}
        />
        {hasFieldPermission(user, 'payroll', 'gross_salary', 'view') && (
          <KpiCard
            icon={<TrendingUp className="h-5 w-5" />}
            iconBg="bg-emerald-500/10 text-emerald-600"
            label={t('payroll.detail.grossTotal')}
            value={fmtCurrency(totalGross)}
            sub="AOA"
          />
        )}
        {hasFieldPermission(user, 'payroll', 'net_salary', 'view') && (
          <KpiCard
            icon={<Wallet className="h-5 w-5" />}
            iconBg="bg-primary/10 text-primary"
            label={t('payroll.detail.netTotal')}
            value={fmtCurrency(totalNet)}
            sub="AOA"
          />
        )}
        {hasFieldPermission(user, 'payroll', 'employer_cost', 'view') && (
          <KpiCard
            icon={<Building2 className="h-5 w-5" />}
            iconBg="bg-amber-500/10 text-amber-600"
            label={t('payroll.detail.employerCost')}
            value={fmtCurrency(totalEmployerCost)}
            sub="AOA"
          />
        )}
      </div>

      {/* Anexo único da folha salarial (PDF, Excel, etc.) */}
      {(() => {
        const canManageAttachment =
          (data.can_attach_documents ?? !['cancelled', 'failed'].includes(data.status))
          && (hasPermission(user, 'process_payroll')
            || hasPermission(user, 'approve_payroll')
            || hasPermission(user, 'close_payroll'))
        const formattedSize = data.attachment?.size
          ? data.attachment.size >= 1024 * 1024
            ? `${(data.attachment.size / (1024 * 1024)).toFixed(2)} MB`
            : `${Math.max(1, Math.round(data.attachment.size / 1024))} KB`
          : null

        return (
          <Card className={data.require_payroll_documents && !data.has_attachment ? 'border-amber-500/40 bg-amber-500/[0.03]' : undefined}>
            <CardContent className="flex flex-col gap-3 py-4 sm:flex-row sm:items-center sm:justify-between">
              <input
                ref={attachmentInputRef}
                type="file"
                accept=".pdf,.xls,.xlsx,.csv,.ods,.doc,.docx,.png,.jpg,.jpeg,.webp"
                className="hidden"
                onChange={(e) => {
                  const file = e.target.files?.[0]
                  if (file) {
                    uploadAttachmentMutation.mutate(file)
                  }
                  e.target.value = ''
                }}
              />
              <div className="flex items-start gap-3">
                <div className="flex h-9 w-9 shrink-0 items-center justify-center rounded-lg bg-primary/10 text-primary">
                  <Paperclip className="h-4 w-4" />
                </div>
                <div className="space-y-0.5">
                  <div className="flex flex-wrap items-center gap-2">
                    <p className="text-sm font-semibold text-foreground">
                      Anexo da Folha Salarial (PDF / Excel)
                    </p>
                    {data.require_payroll_documents && (
                      <Badge
                        variant="outline"
                        className={
                          data.has_attachment
                            ? 'border-emerald-500/40 bg-emerald-500/10 text-[10px] text-emerald-700 dark:text-emerald-300'
                            : 'border-amber-500/40 bg-amber-500/10 text-[10px] text-amber-700 dark:text-amber-300'
                        }
                      >
                        {data.has_attachment ? 'Obrigatório (anexado)' : 'Obrigatório'}
                      </Badge>
                    )}
                  </div>
                  {data.has_attachment && data.attachment ? (
                    <p className="text-xs text-muted-foreground">
                      <span className="font-medium text-foreground">{data.attachment.name}</span>
                      {formattedSize ? ` · ${formattedSize}` : ''}
                      {data.attachment.uploaded_at
                        ? ` · ${new Date(data.attachment.uploaded_at).toLocaleString()}`
                        : ''}
                      {data.attachment.uploaded_by_name ? ` (${data.attachment.uploaded_by_name})` : ''}
                    </p>
                  ) : (
                    <p className="text-xs text-muted-foreground">
                      Anexe o ficheiro único da folha salarial deste mês (PDF, Excel, CSV, Word ou imagem — ex.: folha enviada pela empresa).
                    </p>
                  )}
                </div>
              </div>

              <div className="flex flex-wrap items-center gap-2">
                {data.has_attachment && data.attachment && (
                  <Button
                    type="button"
                    size="sm"
                    variant="outline"
                    onClick={() => void handleDownloadAttachment()}
                  >
                    <Download className="mr-1.5 h-3.5 w-3.5" />
                    Descarregar
                  </Button>
                )}
                {canManageAttachment && (
                  <Button
                    type="button"
                    size="sm"
                    variant={data.has_attachment ? 'outline' : 'default'}
                    disabled={uploadAttachmentMutation.isPending}
                    onClick={() => attachmentInputRef.current?.click()}
                  >
                    {uploadAttachmentMutation.isPending ? (
                      <Loader2 className="mr-1.5 h-3.5 w-3.5 animate-spin" />
                    ) : (
                      <Upload className="mr-1.5 h-3.5 w-3.5" />
                    )}
                    {data.has_attachment ? 'Substituir Ficheiro' : 'Anexar Ficheiro'}
                  </Button>
                )}
                {canManageAttachment && data.has_attachment && !['paid', 'closed'].includes(data.status) && (
                  <Button
                    type="button"
                    size="sm"
                    variant="ghost"
                    className="text-destructive hover:bg-destructive/10 hover:text-destructive"
                    disabled={deleteAttachmentMutation.isPending}
                    onClick={() => {
                      if (window.confirm('Remover o anexo desta folha salarial?')) {
                        deleteAttachmentMutation.mutate()
                      }
                    }}
                  >
                    {deleteAttachmentMutation.isPending ? (
                      <Loader2 className="mr-1.5 h-3.5 w-3.5 animate-spin" />
                    ) : (
                      <Trash2 className="mr-1.5 h-3.5 w-3.5" />
                    )}
                    Remover
                  </Button>
                )}
              </div>
            </CardContent>
          </Card>
        )
      })()}

      {/* Navegação de secções */}
      <div className="w-full space-y-4">
        <div className="flex flex-wrap gap-2">
          <Button asChild size="sm" variant={activeTab === 'summary' ? 'default' : 'outline'}>
            <Link to={`/payroll/${id}`} className="gap-1.5">
              <BarChart3 className="h-3.5 w-3.5" />
              {t('payroll.detail.summaryTab')}
            </Link>
          </Button>
          <Button asChild size="sm" variant={activeTab === 'validations' ? 'default' : 'outline'}>
            <Link to={`/payroll/${id}/validations`} className="gap-1.5">
              <AlertTriangle className="h-3.5 w-3.5" />
              {t('payroll.detail.validationsTab')}
              {blockingCount > 0 ? (
                <Badge variant="destructive" className="ml-0.5 text-[10px] h-4 px-1 font-semibold">
                  {blockingCount}
                </Badge>
              ) : warningCount > 0 ? (
                <Badge variant="outline" className="ml-0.5 text-[10px] h-4 px-1 font-semibold border-amber-500/40 bg-amber-500/10 text-amber-700">
                  {warningCount}
                </Badge>
              ) : null}
            </Link>
          </Button>
          <Button asChild size="sm" variant={activeTab === 'history' ? 'default' : 'outline'}>
            <Link to={`/payroll/${id}/history`} className="gap-1.5">
              <History className="h-3.5 w-3.5" />
              {t('payroll.detail.historyTab')}
            </Link>
          </Button>
        </div>

        {activeTab === 'summary' && (
          <div>
          <SummaryTab
            records={records}
            validationReport={validationReport}
            periodStatus={data.status}
            periodId={data.id}
            canEditRecords={!['approved', 'closed', 'paid', 'cancelled'].includes(data.status) && hasPermission(user, 'process_payroll')}
            canReorderRecords={canReorderRecords}
            isRecalculating={recalculateMutation.isPending}
            isReorderingRecords={reorderRecordsMutation.isPending}
            onRecalculate={async (payload) => {
              await recalculateMutation.mutateAsync(payload)
            }}
            onReorderRecords={(recordIds) => {
              reorderRecordsMutation.mutate(recordIds)
            }}
            onDownloadPeriod={downloadPeriodPayroll}
            onDownloadInssMap={downloadPeriodInssMap}
            onDownloadIrtMap={downloadPeriodIrtMap}
            onDownloadPayslip={downloadPayslip}
            onPrintBulkPayslips={printBulkPayslips}
            onDownloadBulkPayslips={downloadBulkPayslips}
          />
          </div>
        )}

        {activeTab === 'validations' && (
          <div>
          <ValidationsTab
            report={validationReport}
            blockingErrors={blockingErrors}
            warnings={warnings}
            allClean={blockingCount === 0 && warningCount === 0}
            warningsAck={warningsAck}
            onWarningsAckChange={setWarningsAck}
            canSubmit={canSubmit}
            submitDisabledReason={submitDisabledReason}
            isSubmitting={submitMutation.isPending}
            onSubmit={() => submitMutation.mutate()}
            isValidating={isValidating}
            onRevalidate={() => {
              void refetch()
              void refetchValidations()
            }}
            showSubmit={
              (data.status === 'completed' || data.status === 'pending_validation') &&
              hasPermission(user, 'process_payroll')
            }
          />
          </div>
        )}

        {activeTab === 'history' && (
          <div>
            <HistoryTab events={events} locale={locale} />
          </div>
        )}
      </div>

      {/* ── Dialog: Processamento ── */}
      <ProcessPeriodDialog
        periodId={Number(id)}
        open={processOpen}
        onOpenChange={setProcessOpen}
        onFinished={() => invalidate()}
      />

      <PayrollPeriodReportDialog
        periodId={Number(id)}
        periodName={data.name}
        open={reportOpen}
        onOpenChange={setReportOpen}
        onSaved={() => invalidate()}
      />

      {/* ── Dialog: Aprovação ── */}
      <DuplicatePeriodDialog
        sourcePeriod={data}
        open={duplicateOpen}
        onOpenChange={setDuplicateOpen}
      />

      <Dialog open={approveOpen} onOpenChange={setApproveOpen}>
        <DialogContent>
          <DialogHeader>
            <DialogTitle>{t('payroll.detail.dialogs.approveTitle')}</DialogTitle>
            <DialogDescription>
              {t('payroll.detail.dialogs.approveDescription')}
            </DialogDescription>
          </DialogHeader>
          <div className="space-y-3">
            <div className="grid gap-2 sm:grid-cols-2">
              <div className="rounded-lg bg-muted/50 p-3">
                <p className="text-xs text-muted-foreground">{t('payroll.detail.grossTotal')}</p>
                <p className="text-sm font-semibold font-mono">{fmtCurrency(totalGross)}</p>
              </div>
              <div className="rounded-lg bg-muted/50 p-3">
                <p className="text-xs text-muted-foreground">{t('payroll.detail.netTotal')}</p>
                <p className="text-sm font-semibold font-mono">{fmtCurrency(totalNet)}</p>
              </div>
              <div className="rounded-lg bg-muted/50 p-3">
                <p className="text-xs text-muted-foreground">{t('payroll.detail.employerCost')}</p>
                <p className="text-sm font-semibold font-mono">{fmtCurrency(totalEmployerCost)}</p>
              </div>
              <div className="rounded-lg bg-muted/50 p-3">
                <p className="text-xs text-muted-foreground">{t('payroll.detail.employees')}</p>
                <p className="text-sm font-semibold font-mono">{employeeCount}</p>
              </div>
            </div>
            {data.rejection_reason && (
              <div className="rounded-lg border border-amber-500/30 bg-amber-500/10 p-3 text-sm text-amber-700">
                <strong>{t('payroll.detail.dialogs.previousRejection')}</strong> {data.rejection_reason}
              </div>
            )}
          </div>
          <DialogFooter>
            <Button variant="outline" onClick={() => setApproveOpen(false)}>{t('payroll.detail.dialogs.cancel')}</Button>
            <Button
              onClick={() => approveMutation.mutate()}
              disabled={approveMutation.isPending}
            >
              {approveMutation.isPending && <Loader2 className="mr-1.5 h-3.5 w-3.5 animate-spin" />}
              {t('payroll.detail.dialogs.approve')}
            </Button>
          </DialogFooter>
        </DialogContent>
      </Dialog>

      {/* ── Dialog: Rejeição ── */}
      <Dialog open={rejectOpen} onOpenChange={setRejectOpen}>
        <DialogContent>
          <DialogHeader>
            <DialogTitle>{t('payroll.detail.dialogs.rejectTitle')}</DialogTitle>
            <DialogDescription>
              {t('payroll.detail.dialogs.rejectDescription')}
            </DialogDescription>
          </DialogHeader>
          <div className="space-y-1.5">
            <Label htmlFor="reject-reason">{t('payroll.detail.dialogs.reasonRequired')}</Label>
            <Textarea
              id="reject-reason"
              rows={3}
              value={rejectReason}
              onChange={(e) => setRejectReason(e.target.value)}
              placeholder={t('payroll.detail.dialogs.rejectPlaceholder')}
            />
          </div>
          <DialogFooter>
            <Button variant="outline" onClick={() => setRejectOpen(false)}>{t('payroll.detail.dialogs.cancel')}</Button>
            <Button
              variant="destructive"
              disabled={rejectReason.trim().length === 0 || rejectMutation.isPending}
              onClick={() => rejectMutation.mutate(rejectReason.trim())}
            >
              {rejectMutation.isPending && <Loader2 className="mr-1.5 h-3.5 w-3.5 animate-spin" />}
              {t('payroll.detail.reject')}
            </Button>
          </DialogFooter>
        </DialogContent>
      </Dialog>

      {/* ── Dialog: Reabertura ── */}
      <Dialog open={reopenOpen} onOpenChange={setReopenOpen}>
        <DialogContent>
          <DialogHeader>
            <DialogTitle>{t('payroll.detail.dialogs.reopenTitle')}</DialogTitle>
            <DialogDescription>
              {t('payroll.detail.dialogs.reopenDescription')}
            </DialogDescription>
          </DialogHeader>
          <div className="space-y-3">
            <div className="rounded-lg border border-amber-500/30 bg-amber-500/10 p-3 text-sm text-amber-700">
              {t('payroll.detail.dialogs.reopenWarning')}
            </div>
            <div className="space-y-1.5">
              <Label htmlFor="detail-reopen-reason">{t('payroll.detail.dialogs.reasonRequired')}</Label>
              <Textarea
                id="detail-reopen-reason"
                rows={3}
                value={reopenReason}
                onChange={(e) => setReopenReason(e.target.value)}
                placeholder={t('payroll.periodsPage.reasonPlaceholder')}
              />
            </div>
          </div>
          <DialogFooter>
            <Button variant="outline" onClick={() => setReopenOpen(false)}>{t('payroll.detail.dialogs.cancel')}</Button>
            <Button
              disabled={reopenReason.trim().length === 0 || reopenMutation.isPending}
              onClick={() => reopenMutation.mutate(reopenReason.trim())}
            >
              {reopenMutation.isPending && <Loader2 className="mr-1.5 h-3.5 w-3.5 animate-spin" />}
              {t('payroll.detail.reopen')}
            </Button>
          </DialogFooter>
        </DialogContent>
      </Dialog>

      <PdfLanguageDialog
        open={pdfPrompt.open}
        onOpenChange={pdfPrompt.onOpenChange}
        onSelect={pdfPrompt.handleSelect}
      />
    </div>
  )
}

// ─── KPI Card ────────────────────────────────────────────────────────────────

function KpiCard({
  icon,
  iconBg,
  label,
  value,
  sub,
}: {
  icon: React.ReactNode
  iconBg: string
  label: string
  value: string
  sub?: string
}) {
  return (
    <Card className="p-4 flex items-center gap-3">
      <div className={`rounded-lg p-2.5 ${iconBg} shrink-0`}>{icon}</div>
      <div className="min-w-0">
        <p className="text-xs text-muted-foreground font-medium">{label}</p>
        <p className="text-sm font-semibold truncate text-foreground font-mono">{value}</p>
        {sub && <p className="text-[11px] text-muted-foreground">{sub}</p>}
      </div>
    </Card>
  )
}

// ─── Tab: Resumo ─────────────────────────────────────────────────────────────

interface RecordDraft {
  work_days: string
  absent_days: string
  overtime_hours: string
  late_minutes: string
  apply_inss: boolean
  apply_irt: boolean
  components: Record<string, string>
  extra_items: Array<{ name: string; type: 'earning' | 'deduction'; amount: string }>
}

const STANDARD_COMPONENTS = [
  { code: 'base_salary', label: 'Salário Base' },
  { code: 'overtime', label: 'Horas Extras (valor)' },
  { code: 'meal_allowance', label: 'Subsídio de Alimentação' },
  { code: 'transport_allowance', label: 'Subsídio de Transporte' },
  { code: 'vacation_subsidy', label: 'Subsídio de Férias' },
  { code: 'christmas_subsidy', label: 'Subsídio de Natal' },
  { code: 'family_allowance', label: 'Abono de Família' },
  { code: 'additional_allowance', label: 'Abono Adicional' },
  { code: 'bonus', label: 'Bónus de Desempenho' },
  { code: 'absence', label: 'Faltas (desconto direto)' },
  { code: 'lateness', label: 'Atrasos (desconto direto)' },
]

const NON_EDITABLE_CODES = new Set(['inss', 'irt', 'employer_inss'])

function getRecordAdditionals(record: PayrollRecord): number {
  if (record.additional_earnings != null) {
    return Math.max(0, Number(record.additional_earnings))
  }
  if (record.items && record.items.length > 0) {
    return record.items
      .filter((item) => item.category === 'earning' && item.code !== 'base_salary')
      .reduce((sum, item) => sum + Math.max(0, Number(item.amount)), 0)
  }
  return Math.max(0, (record.gross_salary ?? 0) - (record.base_salary ?? 0))
}

function getRecordAdditionalsSummary(record: PayrollRecord): string {
  const items = (record.items ?? []).filter((item) => item.category === 'earning' && item.code !== 'base_salary' && Number(item.amount) > 0)
  if (items.length === 0) return ''
  return items.map((item) => `${item.name}: ${fmtCurrency(Number(item.amount))}`).join(' · ')
}

function buildDraftFromRecord(record: PayrollRecord): RecordDraft {
  const existingComponents: Record<string, string> = {}
  if (record.manual_adjustments?.components) {
    for (const [k, v] of Object.entries(record.manual_adjustments.components)) {
      if (v != null) existingComponents[k] = String(v)
    }
  }
  const existingExtra = (record.manual_adjustments?.extra_items ?? []).map((item) => ({
    name: item.name,
    type: item.type,
    amount: String(item.amount),
  }))

  return {
    work_days: String(record.manual_adjustments?.work_days ?? record.work_days ?? 0),
    absent_days: String(record.manual_adjustments?.absent_days ?? record.absent_days ?? 0),
    overtime_hours: String(record.manual_adjustments?.overtime_hours ?? record.overtime_hours ?? 0),
    late_minutes: String(record.manual_adjustments?.late_minutes ?? record.details?.late_minutes ?? 0),
    apply_inss: record.apply_inss ?? record.manual_adjustments?.apply_inss ?? true,
    apply_irt: record.apply_irt ?? record.manual_adjustments?.apply_irt ?? true,
    components: existingComponents,
    extra_items: existingExtra,
  }
}

function resolveLiveItemMetrics(
  item: NonNullable<PayrollRecord['items']>[number],
  record: PayrollRecord,
  draft: RecordDraft,
): { quantity: number | null; amount: number } {
  const rawQty = item.quantity == null ? null : Number(item.quantity)
  const rawAmount = Math.abs(Number(item.amount))
  const rawBase = item.base_amount == null ? null : Number(item.base_amount)
  const parseDraftNum = (val: string, fallback: number) => {
    const parsed = Number(val)
    return val.trim() !== '' && Number.isFinite(parsed) && parsed >= 0 ? parsed : fallback
  }

  const draftWorkDays = parseDraftNum(draft.work_days, record.work_days ?? 0)
  const draftAbsentDays = parseDraftNum(draft.absent_days, record.absent_days ?? 0)
  const draftOvertimeHours = parseDraftNum(draft.overtime_hours, record.overtime_hours ?? 0)
  const draftLateMinutes = parseDraftNum(draft.late_minutes, record.details?.late_minutes ?? 0)

  let liveQty = rawQty
  let unitRate: number | null = rawBase

  if (['meal_subsidy', 'meal_allowance', 'transport_allowance'].includes(item.code) && rawQty != null) {
    const isWeekly = (record.work_days ?? 0) > 0 && Math.abs(rawQty - (record.work_days ?? 0) / 5) < 0.05
    liveQty = isWeekly ? Number((draftWorkDays / 5).toFixed(2)) : draftWorkDays
    if (unitRate == null && rawQty > 0) {
      unitRate = rawAmount / rawQty
    }
  } else if (item.code === 'absence') {
    liveQty = draftAbsentDays
    if (unitRate == null && rawQty != null && rawQty > 0) {
      unitRate = rawAmount / rawQty
    }
  } else if (item.code === 'overtime') {
    liveQty = draftOvertimeHours
    if (unitRate == null && rawQty != null && rawQty > 0) {
      unitRate = rawAmount / rawQty
    }
  } else if (item.code === 'lateness') {
    liveQty = draftLateMinutes
    if (unitRate != null && unitRate > 0) {
      return {
        quantity: liveQty,
        amount: Number(((liveQty / 60) * unitRate).toFixed(2)),
      }
    }
    return { quantity: liveQty, amount: rawAmount }
  }

  if (liveQty !== rawQty && unitRate != null && liveQty != null) {
    return {
      quantity: liveQty,
      amount: Number((unitRate * liveQty).toFixed(2)),
    }
  }

  return { quantity: liveQty, amount: rawAmount }
}

type RecordSortKey =
  | 'custom'
  | 'name'
  | 'code'
  | 'base_salary'
  | 'additionals'
  | 'gross_salary'
  | 'inss'
  | 'irt'
  | 'other_deductions'
  | 'net_salary'
  | 'employer_cost'
  | 'status'

const ptCollator = new Intl.Collator('pt', { sensitivity: 'base', numeric: true })

function getRecordSortValue(r: PayrollRecord, key: Exclude<RecordSortKey, 'custom'>): string | number {
  switch (key) {
    case 'name':
      return r.employee?.full_name ?? ''
    case 'code':
      return r.employee?.employee_code ?? ''
    case 'base_salary':
      return Number(r.base_salary ?? 0)
    case 'additionals':
      return Number(getRecordAdditionals(r))
    case 'gross_salary':
      return Number(r.gross_salary ?? 0)
    case 'inss':
      return Number(getPayrollComponent(r, 'inss')?.amount ?? 0)
    case 'irt':
      return Number(getPayrollComponent(r, 'irt')?.amount ?? Math.abs(r.total_taxes ?? 0))
    case 'other_deductions': {
      const inss = getPayrollComponent(r, 'inss')?.amount ?? 0
      return Math.max(0, Number(r.total_deductions ?? 0) - inss)
    }
    case 'net_salary':
      return Number(r.net_salary ?? 0)
    case 'employer_cost':
      return Number(r.employer_cost ?? r.gross_salary ?? 0)
    case 'status':
      return r.status ?? ''
  }
}

function SummaryTab({
  records,
  validationReport,
  periodStatus,
  periodId,
  canEditRecords,
  canReorderRecords,
  isRecalculating,
  isReorderingRecords,
  onRecalculate,
  onReorderRecords,
  onDownloadPeriod,
  onDownloadInssMap,
  onDownloadIrtMap,
  onDownloadPayslip,
  onPrintBulkPayslips,
  onDownloadBulkPayslips,
}: {
  records: PayrollRecord[]
  validationReport?: PayrollValidationReport
  periodStatus: string
  periodId: number
  canEditRecords: boolean
  canReorderRecords: boolean
  isRecalculating: boolean
  isReorderingRecords: boolean
  onRecalculate: (payload: Array<Record<string, unknown>>) => Promise<void>
  onReorderRecords: (recordIds: number[]) => void
  onDownloadPeriod: (filename: string) => void
  onDownloadInssMap: (filename: string) => void
  onDownloadIrtMap: (filename: string) => void
  onDownloadPayslip: (id: number, filename: string) => void
  onPrintBulkPayslips: (recordIds: number[]) => void
  onDownloadBulkPayslips: (recordIds: number[], filename: string) => void
}) {
  const { t } = useTranslation()
  const user = useAuthStore((s) => s.user)
  const [expandedIds, setExpandedIds] = useState<Set<number>>(new Set())
  const [selectedRecordIds, setSelectedRecordIds] = useState<Set<number>>(new Set())
  const [drafts, setDrafts] = useState<Record<number, RecordDraft>>({})
  const [search, setSearch] = useState('')
  const [departmentFilter, setDepartmentFilter] = useState('all')
  const [recordStatusFilter, setRecordStatusFilter] = useState('all')
  const [contractTypeFilter, setContractTypeFilter] = useState('all')
  const [sortKey, setSortKey] = useState<RecordSortKey>('custom')
  const [sortDir, setSortDir] = useState<'asc' | 'desc'>('asc')
  const [draggedRecordId, setDraggedRecordId] = useState<number | null>(null)
  const [dragOverRecordId, setDragOverRecordId] = useState<number | null>(null)
  const [dropPosition, setDropPosition] = useState<'before' | 'after'>('before')
  const [bulkEditOpen, setBulkEditOpen] = useState(false)
  const [bulkForm, setBulkForm] = useState<{
    work_days: string
    absent_days: string
    overtime_hours: string
    late_minutes: string
    apply_inss: 'keep' | 'include' | 'exclude'
    apply_irt: 'keep' | 'include' | 'exclude'
    components: Record<string, string>
    extra_items: Array<{ name: string; type: 'earning' | 'deduction'; amount: string }>
    replace_extra_items: boolean
  }>({
    work_days: '',
    absent_days: '',
    overtime_hours: '',
    late_minutes: '',
    apply_inss: 'keep',
    apply_irt: 'keep',
    components: {},
    extra_items: [],
    replace_extra_items: false,
  })

  const validSelectedIds = useMemo(() => {
    const existing = new Set(records.map((r) => r.id))
    return new Set([...selectedRecordIds].filter((rid) => existing.has(rid)))
  }, [records, selectedRecordIds])

  const liveIssueKeySet = useMemo(() => {
    if (!validationReport) return null
    const keys = new Set<string>()
    for (const issue of [...validationReport.errors, ...validationReport.warnings]) {
      keys.add(`${issue.code}:${issue.employee_id ?? 'period'}`)
    }
    return keys
  }, [validationReport])

  const getActiveRecordAlerts = (r: PayrollRecord) => {
    const raw = r.validation_errors ?? []
    if (!liveIssueKeySet) return raw
    return raw.filter((err) => {
      if (!LIVE_CHECKED_VALIDATION_CODES.has(err.code)) return true
      return liveIssueKeySet.has(`${err.code}:${r.employee_id}`) || liveIssueKeySet.has(`${err.code}:period`)
    })
  }

  const departmentOptions = useMemo(() => {
    const names = new Set<string>()
    for (const r of records) {
      if (r.employee?.department) names.add(r.employee.department)
    }
    return Array.from(names).sort()
  }, [records])

  const contractTypeOptions = useMemo(() => {
    const types = new Set<string>()
    for (const r of records) {
      const ct = r.contract_type ?? r.contract?.contract_type
      if (ct) types.add(ct)
    }
    return Array.from(types).sort()
  }, [records])

  const filteredRecords = useMemo(() => {
    const q = search.trim().toLowerCase()
    const base = records.filter((r) => {
      if (q) {
        const name = (r.employee?.full_name ?? '').toLowerCase()
        const code = (r.employee?.employee_code ?? '').toLowerCase()
        if (!name.includes(q) && !code.includes(q)) return false
      }
      if (departmentFilter !== 'all' && (r.employee?.department ?? '') !== departmentFilter) {
        return false
      }
      const ct = r.contract_type ?? r.contract?.contract_type ?? ''
      if (contractTypeFilter !== 'all' && ct !== contractTypeFilter) {
        return false
      }
      if (recordStatusFilter !== 'all') {
        if (recordStatusFilter === 'outdated' && !r.is_outdated) return false
        if (recordStatusFilter === 'with_errors' && !(r.validation_errors && r.validation_errors.length > 0)) return false
        if (recordStatusFilter !== 'outdated' && recordStatusFilter !== 'with_errors' && r.status !== recordStatusFilter) return false
      }
      return true
    })

    if (sortKey === 'custom') {
      return base
    }

    const dirMultiplier = sortDir === 'asc' ? 1 : -1
    return [...base].sort((a, b) => {
      const valA = getRecordSortValue(a, sortKey)
      const valB = getRecordSortValue(b, sortKey)
      let cmp = 0
      if (typeof valA === 'number' && typeof valB === 'number') {
        cmp = valA - valB
      } else {
        cmp = ptCollator.compare(String(valA), String(valB))
      }
      if (cmp !== 0) return cmp * dirMultiplier
      return ptCollator.compare(a.employee?.full_name ?? '', b.employee?.full_name ?? '')
    })
  }, [records, search, departmentFilter, contractTypeFilter, recordStatusFilter, sortKey, sortDir])

  const toggleColumnSort = (key: Exclude<RecordSortKey, 'custom'>, defaultDir: 'asc' | 'desc' = 'asc') => {
    if (sortKey === key) {
      if (sortDir === defaultDir) {
        setSortDir(defaultDir === 'asc' ? 'desc' : 'asc')
      } else {
        setSortKey('custom')
        setSortDir('asc')
      }
    } else {
      setSortKey(key)
      setSortDir(defaultDir)
    }
  }

  const renderSortIcon = (key: Exclude<RecordSortKey, 'custom'>) => {
    if (sortKey !== key) return <ArrowUpDown className="h-3 w-3 opacity-45" />
    return sortDir === 'asc' ? <ArrowUp className="h-3 w-3 text-primary" /> : <ArrowDown className="h-3 w-3 text-primary" />
  }

  const canDragRows = canReorderRecords && sortKey === 'custom'

  const hasRecordFilters = Boolean(
    search.trim() || departmentFilter !== 'all' || recordStatusFilter !== 'all' || contractTypeFilter !== 'all' || sortKey !== 'custom',
  )
  const resetRecordFilters = () => {
    setSearch('')
    setDepartmentFilter('all')
    setRecordStatusFilter('all')
    setContractTypeFilter('all')
    setSortKey('custom')
    setSortDir('asc')
  }

  const canViewBase = hasFieldPermission(user, 'payroll', 'base_salary', 'view')
  const canViewAllowances = hasFieldPermission(user, 'payroll', 'allowances', 'view')
  const canViewGross = hasFieldPermission(user, 'payroll', 'gross_salary', 'view')
  const canViewInss = hasFieldPermission(user, 'payroll', 'inss', 'view')
  const canViewIrt = hasFieldPermission(user, 'payroll', 'irt', 'view')
  const canViewDeductions = hasFieldPermission(user, 'payroll', 'deductions', 'view')
  const canViewNet = hasFieldPermission(user, 'payroll', 'net_salary', 'view')
  const canViewEmployerCost = hasFieldPermission(user, 'payroll', 'employer_cost', 'view')
  const canViewAttendance = hasFieldPermission(user, 'payroll', 'attendance_metrics', 'view')
  const canEditAttendance = canEditRecords && hasFieldPermission(user, 'payroll', 'attendance_metrics', 'edit')
  const canEditAllowances = canEditRecords && hasFieldPermission(user, 'payroll', 'allowances', 'edit')
  const canEditDeductions = canEditRecords && hasFieldPermission(user, 'payroll', 'deductions', 'edit')
  const visibleColumnCount = 4
    + (canReorderRecords ? 1 : 0)
    + (canViewBase ? 1 : 0)
    + (canViewAllowances ? 1 : 0)
    + (canViewGross ? 1 : 0)
    + (canViewInss ? 1 : 0)
    + (canViewIrt ? 1 : 0)
    + (canViewDeductions ? 1 : 0)
    + (canViewNet ? 1 : 0)
    + (canViewEmployerCost ? 1 : 0)

  if (records.length === 0) {
    return (
      <Card>
        <CardContent className="py-16 text-center">
          <FileText className="mx-auto h-10 w-10 text-muted-foreground/40 mb-3" />
          <p className="text-muted-foreground font-medium">{t('payroll.detail.noRecords')}</p>
          <p className="text-sm text-muted-foreground/70 mt-1">{t('payroll.detail.processToGenerate')}</p>
        </CardContent>
      </Card>
    )
  }

  const clearDragState = () => {
    setDraggedRecordId(null)
    setDragOverRecordId(null)
  }

  const handleRecordDrop = (targetRecordId: number) => {
    if (draggedRecordId === null || draggedRecordId === targetRecordId) {
      clearDragState()
      return
    }
    const items = [...filteredRecords]
    const fromIndex = items.findIndex((rec) => rec.id === draggedRecordId)
    const toIndex = items.findIndex((rec) => rec.id === targetRecordId)
    if (fromIndex === -1 || toIndex === -1) {
      clearDragState()
      return
    }
    const [moved] = items.splice(fromIndex, 1)
    let insertIndex = fromIndex < toIndex ? toIndex - 1 : toIndex
    if (dropPosition === 'after') {
      insertIndex += 1
    }
    items.splice(insertIndex, 0, moved)
    clearDragState()
    onReorderRecords(items.map((rec) => rec.id))
  }

  const allExpanded = filteredRecords.length > 0 && filteredRecords.every((r) => expandedIds.has(r.id))
  const allFilteredSelected = filteredRecords.length > 0 && filteredRecords.every((r) => validSelectedIds.has(r.id))
  const someFilteredSelected = filteredRecords.some((r) => validSelectedIds.has(r.id)) && !allFilteredSelected
  const toggleSelectRecord = (recordId: number) => {
    setSelectedRecordIds((prev) => {
      const next = new Set(prev)
      if (next.has(recordId)) next.delete(recordId)
      else next.add(recordId)
      return next
    })
  }
  const toggleSelectAllFiltered = () => {
    setSelectedRecordIds((prev) => {
      const next = new Set(prev)
      if (allFilteredSelected) {
        for (const r of filteredRecords) next.delete(r.id)
      } else {
        for (const r of filteredRecords) next.add(r.id)
      }
      return next
    })
  }
  const dirtyCount = Object.keys(drafts).length
  const outdatedRecords = records.filter((r) => r.is_outdated)
  const handleRecalculateOutdated = async () => {
    const payload = outdatedRecords.map((r) => ({
      employee_id: r.employee_id,
      ...(r.manual_adjustments ?? {}),
    }))
    await onRecalculate(payload)
  }
  const toggleRow = (recordId: number) => {
    setExpandedIds((prev) => {
      const next = new Set(prev)
      if (next.has(recordId)) {
        next.delete(recordId)
      } else {
        next.add(recordId)
      }
      return next
    })
  }
  const toggleAll = () => {
    if (allExpanded) {
      setExpandedIds(new Set())
    } else {
      setExpandedIds(new Set(filteredRecords.map((r) => r.id)))
    }
  }
  const updateDraft = (record: PayrollRecord, updater: (prev: RecordDraft) => RecordDraft) => {
    setDrafts((prev) => {
      const base = prev[record.employee_id] ?? buildDraftFromRecord(record)
      return { ...prev, [record.employee_id]: updater(base) }
    })
  }
  const handleRecalculateBatch = async () => {
    const payload = Object.entries(drafts).map(([employeeId, draft]) => {
      const components: Record<string, number> = {}
      for (const [code, val] of Object.entries(draft.components)) {
        if (val.trim() !== '') {
          const parsed = Number(val)
          if (Number.isFinite(parsed) && parsed >= 0) {
            components[code] = parsed
          }
        }
      }
      const extra_items = draft.extra_items
        .filter((item) => item.name.trim() !== '' && Number.isFinite(Number(item.amount)) && Number(item.amount) >= 0)
        .map((item) => ({
          name: item.name.trim(),
          type: item.type,
          amount: Number(item.amount),
        }))

      return {
        employee_id: Number(employeeId),
        work_days: draft.work_days.trim() === '' ? null : Math.max(0, Number(draft.work_days)),
        absent_days: draft.absent_days.trim() === '' ? null : Math.max(0, Number(draft.absent_days)),
        overtime_hours: draft.overtime_hours.trim() === '' ? null : Math.max(0, Number(draft.overtime_hours)),
        late_minutes: draft.late_minutes.trim() === '' ? null : Math.max(0, Math.round(Number(draft.late_minutes))),
        apply_inss: draft.apply_inss,
        apply_irt: draft.apply_irt,
        components,
        extra_items,
      }
    })
    await onRecalculate(payload)
    setDrafts({})
  }

  const handleApplyBulkEdit = async () => {
    const selectedRecords = records.filter((r) => validSelectedIds.has(r.id))
    if (selectedRecords.length === 0) return

    const bulkComponents: Record<string, number> = {}
    for (const [code, val] of Object.entries(bulkForm.components)) {
      if (val.trim() !== '' && Number.isFinite(Number(val)) && Number(val) >= 0) {
        bulkComponents[code] = Number(val)
      }
    }

    const bulkExtras = bulkForm.extra_items
      .filter((it) => it.name.trim() !== '' && Number.isFinite(Number(it.amount)) && Number(it.amount) >= 0)
      .map((it) => ({
        name: it.name.trim(),
        type: it.type,
        amount: Number(it.amount),
      }))

    const payload = selectedRecords.map((rec) => {
      const existingAdj = rec.manual_adjustments ?? {}
      const existingComps: Record<string, number> = {}
      if (existingAdj.components) {
        for (const [k, v] of Object.entries(existingAdj.components)) {
          if (v != null && Number.isFinite(Number(v))) existingComps[k] = Number(v)
        }
      }
      const mergedComponents = { ...existingComps, ...bulkComponents }
      const existingExtras = (existingAdj.extra_items ?? []).map((item) => ({
        name: item.name,
        type: item.type,
        amount: Number(item.amount),
      }))
      const mergedExtras = bulkForm.replace_extra_items
        ? bulkExtras
        : [...existingExtras, ...bulkExtras]

      return {
        employee_id: rec.employee_id,
        work_days:
          bulkForm.work_days.trim() !== ''
            ? Math.max(0, Number(bulkForm.work_days))
            : (existingAdj.work_days ?? null),
        absent_days:
          bulkForm.absent_days.trim() !== ''
            ? Math.max(0, Number(bulkForm.absent_days))
            : (existingAdj.absent_days ?? null),
        overtime_hours:
          bulkForm.overtime_hours.trim() !== ''
            ? Math.max(0, Number(bulkForm.overtime_hours))
            : (existingAdj.overtime_hours ?? null),
        late_minutes:
          bulkForm.late_minutes.trim() !== ''
            ? Math.max(0, Math.round(Number(bulkForm.late_minutes)))
            : (existingAdj.late_minutes ?? null),
        apply_inss:
          bulkForm.apply_inss === 'keep'
            ? (rec.apply_inss ?? true)
            : bulkForm.apply_inss === 'include',
        apply_irt:
          bulkForm.apply_irt === 'keep'
            ? (rec.apply_irt ?? true)
            : bulkForm.apply_irt === 'include',
        components: mergedComponents,
        extra_items: mergedExtras,
      }
    })

    await onRecalculate(payload)
    setBulkEditOpen(false)
    setBulkForm({
      work_days: '',
      absent_days: '',
      overtime_hours: '',
      late_minutes: '',
      apply_inss: 'keep',
      apply_irt: 'keep',
      components: {},
      extra_items: [],
      replace_extra_items: false,
    })
  }

  const handleQuickBulkTaxUpdate = async (patch: { apply_inss?: boolean; apply_irt?: boolean }) => {
    const selectedRecords = records.filter((r) => validSelectedIds.has(r.id))
    if (selectedRecords.length === 0) return

    const payload = selectedRecords.map((rec) => ({
      employee_id: rec.employee_id,
      ...(rec.manual_adjustments ?? {}),
      apply_inss: patch.apply_inss ?? (rec.apply_inss ?? true),
      apply_irt: patch.apply_irt ?? (rec.apply_irt ?? true),
    }))

    await onRecalculate(payload)
    setSelectedRecordIds(new Set())
  }

  const canDownloadPayslip = periodStatus === 'approved' || periodStatus === 'paid' || periodStatus === 'closed'

  const totalsBase = filteredRecords.reduce((s, r) => s + (r.base_salary ?? 0), 0)
  const totalsAdditionals = filteredRecords.reduce((s, r) => s + getRecordAdditionals(r), 0)
  const totalsGross = filteredRecords.reduce((s, r) => s + (r.gross_salary ?? 0), 0)
  const totalsNet = filteredRecords.reduce((s, r) => s + (r.net_salary ?? 0), 0)
  const totalsInss = filteredRecords.reduce((sum, record) => sum + (getPayrollComponent(record, 'inss')?.amount ?? 0), 0)
  const totalsEmployerInss = filteredRecords.reduce(
    (sum, record) => sum + (getPayrollComponent(record, 'employer_inss')?.amount ?? Number(record.employer_inss ?? 0)),
    0,
  )
  const totalsIrt = filteredRecords.reduce((sum, record) => sum + (getPayrollComponent(record, 'irt')?.amount ?? Math.abs(record.total_taxes ?? 0)), 0)
  const totalsOtherDeductions = filteredRecords.reduce((sum, record) => {
    const inssAmount = getPayrollComponent(record, 'inss')?.amount ?? 0
    return sum + Math.max(0, (record.total_deductions ?? 0) - inssAmount)
  }, 0)
  const totalsCost = filteredRecords.reduce((s, r) => s + (r.employer_cost ?? r.gross_salary ?? 0), 0)

  return (
    <div className="space-y-4">
      <Card>
        <CardContent className="p-0">
          <div className="flex flex-wrap items-center justify-between gap-3 border-b border-border px-5 py-3">
            <p className="text-sm font-semibold text-foreground">{t('payroll.detail.summaryTab')}</p>
            <div className="flex flex-wrap items-center gap-2">
              {canEditRecords && outdatedRecords.length > 0 && dirtyCount === 0 && (
                <Button
                  size="sm"
                  variant="outline"
                  className="border-orange-500/40 text-orange-700 hover:bg-orange-500/10"
                  onClick={handleRecalculateOutdated}
                  disabled={isRecalculating}
                >
                  {isRecalculating ? (
                    <Loader2 className="mr-1.5 h-4 w-4 animate-spin" />
                  ) : (
                    <RotateCcw className="mr-1.5 h-4 w-4" />
                  )}
                  {t('payroll.detail.recalculateOutdated', { count: outdatedRecords.length })}
                </Button>
              )}
              {canEditRecords && dirtyCount > 0 && (
                <>
                  <Button
                    size="sm"
                    variant="ghost"
                    onClick={() => setDrafts({})}
                    disabled={isRecalculating}
                  >
                    <X className="mr-1.5 h-4 w-4" />
                    {t('payroll.detail.discardChanges')}
                  </Button>
                  <Button
                    size="sm"
                    onClick={handleRecalculateBatch}
                    disabled={isRecalculating}
                  >
                    {isRecalculating ? (
                      <Loader2 className="mr-1.5 h-4 w-4 animate-spin" />
                    ) : (
                      <Calculator className="mr-1.5 h-4 w-4" />
                    )}
                    {t('payroll.detail.recalculateBatch', { count: dirtyCount })}
                  </Button>
                </>
              )}
              <Button
                size="sm"
                variant="ghost"
                onClick={toggleAll}
              >
                {allExpanded ? <ChevronDown className="mr-1.5 h-4 w-4" /> : <ChevronRight className="mr-1.5 h-4 w-4" />}
                {allExpanded ? t('payroll.detail.collapseAll') : t('payroll.detail.expandAll')}
              </Button>
              <Button
                size="sm"
                variant={validSelectedIds.size > 0 ? 'default' : 'outline'}
                onClick={() => onPrintBulkPayslips(Array.from(validSelectedIds))}
              >
                <Printer className="mr-1.5 h-4 w-4" />
                {validSelectedIds.size > 0
                  ? `${t('payroll.detail.printBulkPayslips', { defaultValue: 'Imprimir recibos' })} (${validSelectedIds.size})`
                  : t('payroll.detail.printBulkPayslips', { defaultValue: 'Imprimir recibos' })}
              </Button>
              <Button
                size="sm"
                variant="outline"
                onClick={() => onDownloadPeriod(`folha-salarial-${periodId}.pdf`)}
              >
                <FileDown className="mr-1.5 h-4 w-4" />
                {t('payroll.detail.downloadPeriodPdf')}
              </Button>
              {canViewInss && (
                <Button
                  size="sm"
                  variant="outline"
                  onClick={() => onDownloadInssMap(`mapa-inss-${periodId}.pdf`)}
                >
                  <FileDown className="mr-1.5 h-4 w-4" />
                  {t('payroll.detail.downloadInssMap', { defaultValue: 'Mapa INSS (PDF)' })}
                </Button>
              )}
              {canViewIrt && (
                <Button
                  size="sm"
                  variant="outline"
                  onClick={() => onDownloadIrtMap(`mapa-irt-${periodId}.pdf`)}
                >
                  <FileDown className="mr-1.5 h-4 w-4" />
                  {t('payroll.detail.downloadIrtMap', { defaultValue: 'Mapa IRT (PDF)' })}
                </Button>
              )}
            </div>
          </div>
          {validSelectedIds.size > 0 && (
            <div className="flex flex-wrap items-center justify-between gap-2 border-b border-primary/20 bg-primary/5 px-5 py-2.5">
              <span className="text-xs font-medium text-primary">
                {t('payroll.detail.selectedEmployeesCount', {
                  count: validSelectedIds.size,
                  defaultValue: `${validSelectedIds.size} funcionário(s) selecionado(s)`,
                })}
              </span>
              <div className="flex flex-wrap items-center gap-2">
                {canEditRecords && (
                  <>
                    <Button
                      size="sm"
                      variant="secondary"
                      disabled={isRecalculating}
                      onClick={() => setBulkEditOpen(true)}
                    >
                      <Calculator className="mr-1.5 h-3.5 w-3.5" />
                      {t('payroll.detail.bulkEditAndRecalculate', {
                        defaultValue: 'Editar e Recalcular em Massa',
                      })}{' '}
                      ({validSelectedIds.size})
                    </Button>
                    <Button
                      size="sm"
                      variant="outline"
                      disabled={isRecalculating}
                      onClick={() => void handleQuickBulkTaxUpdate({ apply_inss: false })}
                      title="Excluir funcionários selecionados do INSS e recalcular"
                    >
                      Sem INSS
                    </Button>
                    <Button
                      size="sm"
                      variant="outline"
                      disabled={isRecalculating}
                      onClick={() => void handleQuickBulkTaxUpdate({ apply_irt: false })}
                      title="Excluir funcionários selecionados do IRT e recalcular"
                    >
                      Sem IRT
                    </Button>
                  </>
                )}
                <Button
                  size="sm"
                  onClick={() => onPrintBulkPayslips(Array.from(validSelectedIds))}
                >
                  <Printer className="mr-1.5 h-3.5 w-3.5" />
                  {t('payroll.detail.printBulkPayslips', { defaultValue: 'Imprimir recibos' })} ({validSelectedIds.size})
                </Button>
                <Button
                  size="sm"
                  variant="outline"
                  onClick={() => onDownloadBulkPayslips(Array.from(validSelectedIds), `recibos-lote-${periodId}.pdf`)}
                >
                  <FileDown className="mr-1.5 h-3.5 w-3.5" />
                  {t('payroll.detail.downloadBulkPayslips', { defaultValue: 'Descarregar PDF' })} ({validSelectedIds.size})
                </Button>
                <Button
                  size="sm"
                  variant="ghost"
                  onClick={() => setSelectedRecordIds(new Set())}
                >
                  <X className="mr-1.5 h-3.5 w-3.5" />
                  {t('payroll.detail.clearSelection', { defaultValue: 'Limpar seleção' })}
                </Button>
              </div>
            </div>
          )}
          <div className="flex flex-wrap items-center gap-3 border-b border-border bg-muted/15 px-5 py-3">
            <div className="relative min-w-[200px] flex-1">
              <Search className="absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-muted-foreground" />
              <Input
                value={search}
                onChange={(e) => setSearch(e.target.value)}
                placeholder={t('payroll.detail.searchEmployeePlaceholder', { defaultValue: 'Filtrar por funcionário ou código...' })}
                className="h-9 pl-9"
              />
            </div>
            {departmentOptions.length > 0 && (
              <Select value={departmentFilter} onValueChange={setDepartmentFilter}>
                <SelectTrigger className="h-9 w-full sm:w-44">
                  <SelectValue placeholder={t('employeesPage.department')} />
                </SelectTrigger>
                <SelectContent>
                  <SelectItem value="all">{t('payroll.detail.allDepartments', { defaultValue: 'Todos departamentos' })}</SelectItem>
                  {departmentOptions.map((dept) => (
                    <SelectItem key={dept} value={dept}>{dept}</SelectItem>
                  ))}
                </SelectContent>
              </Select>
            )}
            <Select value={recordStatusFilter} onValueChange={setRecordStatusFilter}>
              <SelectTrigger className="h-9 w-full sm:w-40">
                <SelectValue placeholder={t('common.status')} />
              </SelectTrigger>
              <SelectContent>
                <SelectItem value="all">{t('common.all')}</SelectItem>
                <SelectItem value="calculated">{t('payroll.recordStatuses.calculated', { defaultValue: 'Calculado' })}</SelectItem>
                <SelectItem value="approved">{t('payroll.recordStatuses.approved', { defaultValue: 'Aprovado' })}</SelectItem>
                <SelectItem value="paid">{t('payroll.recordStatuses.paid', { defaultValue: 'Pago' })}</SelectItem>
                <SelectItem value="outdated">{t('payroll.detail.outdatedFilter', { defaultValue: 'Desatualizado' })}</SelectItem>
                <SelectItem value="with_errors">{t('payroll.detail.withErrorsFilter', { defaultValue: 'Com alertas' })}</SelectItem>
              </SelectContent>
            </Select>
            {contractTypeOptions.length > 0 && (
              <Select value={contractTypeFilter} onValueChange={setContractTypeFilter}>
                <SelectTrigger className="h-9 w-full sm:w-40">
                  <SelectValue placeholder={t('employeesPage.contractType', { defaultValue: 'Contrato' })} />
                </SelectTrigger>
                <SelectContent>
                  <SelectItem value="all">{t('payroll.detail.allContracts', { defaultValue: 'Todos contratos' })}</SelectItem>
                  {contractTypeOptions.map((ct) => (
                    <SelectItem key={ct} value={ct}>{ct}</SelectItem>
                  ))}
                </SelectContent>
              </Select>
            )}
            <Select
              value={sortKey === 'custom' ? 'custom' : `${sortKey}:${sortDir}`}
              onValueChange={(value) => {
                if (value === 'custom') {
                  setSortKey('custom')
                  setSortDir('asc')
                  return
                }
                const [nextKey, nextDir] = value.split(':') as [Exclude<RecordSortKey, 'custom'>, 'asc' | 'desc']
                setSortKey(nextKey)
                setSortDir(nextDir)
              }}
            >
              <SelectTrigger className="h-9 w-full sm:w-48" aria-label={t('payroll.detail.sortBy', { defaultValue: 'Ordenar por' })}>
                <ArrowUpDown className="mr-1.5 h-3.5 w-3.5 shrink-0 text-muted-foreground" />
                <SelectValue placeholder={t('payroll.detail.sortBy', { defaultValue: 'Ordenar por' })} />
              </SelectTrigger>
              <SelectContent>
                <SelectItem value="custom">{t('payroll.detail.sortDefault', { defaultValue: 'Ordem da folha (padrão)' })}</SelectItem>
                <SelectItem value="name:asc">{t('payroll.detail.sortNameAsc', { defaultValue: 'Nome (A → Z)' })}</SelectItem>
                <SelectItem value="name:desc">{t('payroll.detail.sortNameDesc', { defaultValue: 'Nome (Z → A)' })}</SelectItem>
                <SelectItem value="code:asc">{t('payroll.detail.sortCodeAsc', { defaultValue: 'Código (A → Z)' })}</SelectItem>
                <SelectItem value="net_salary:desc">{t('payroll.detail.sortNetDesc', { defaultValue: 'Líquido (Maior → Menor)' })}</SelectItem>
                <SelectItem value="net_salary:asc">{t('payroll.detail.sortNetAsc', { defaultValue: 'Líquido (Menor → Maior)' })}</SelectItem>
                <SelectItem value="gross_salary:desc">{t('payroll.detail.sortGrossDesc', { defaultValue: 'Bruto (Maior → Menor)' })}</SelectItem>
                <SelectItem value="base_salary:desc">{t('payroll.detail.sortBaseDesc', { defaultValue: 'Base (Maior → Menor)' })}</SelectItem>
              </SelectContent>
            </Select>
            <span className="text-xs text-muted-foreground">
              {filteredRecords.length} / {records.length}
            </span>
            {hasRecordFilters && (
              <Button type="button" size="sm" variant="ghost" onClick={resetRecordFilters}>
                <X className="mr-1 h-3.5 w-3.5" />
                {t('employeesPage.clearFilters', { defaultValue: 'Limpar filtros' })}
              </Button>
            )}
          </div>
          <div className="overflow-x-auto">
            <table className="w-full">
              <thead className="border-b border-border bg-muted/30 text-left text-xs uppercase text-muted-foreground">
                <tr>
                  {canReorderRecords && (
                    <th className="w-8 pl-3 pr-0 py-3" aria-label={t('common.reorder', { defaultValue: 'Reordenar' })} />
                  )}
                  <th className="w-10 px-4 py-3">
                    <Checkbox
                      checked={allFilteredSelected ? true : someFilteredSelected ? 'indeterminate' : false}
                      onCheckedChange={toggleSelectAllFiltered}
                      aria-label={t('payroll.detail.selectAllVisible', { defaultValue: 'Selecionar todos os funcionários visíveis' })}
                    />
                  </th>
                  <th className="px-5 py-3 font-medium">
                    <button type="button" onClick={() => toggleColumnSort('name', 'asc')} className="inline-flex items-center gap-1 hover:text-foreground">
                      {t('payroll.detail.employee')}
                      {renderSortIcon('name')}
                    </button>
                  </th>
                  {canViewBase && (
                    <th className="px-5 py-3 font-medium text-right">
                      <button type="button" onClick={() => toggleColumnSort('base_salary', 'desc')} className="inline-flex items-center justify-end gap-1 hover:text-foreground">
                        {t('payroll.detail.base')}
                        {renderSortIcon('base_salary')}
                      </button>
                    </th>
                  )}
                  {canViewAllowances && (
                    <th className="px-5 py-3 font-medium text-right">
                      <button type="button" onClick={() => toggleColumnSort('additionals', 'desc')} className="inline-flex items-center justify-end gap-1 hover:text-foreground">
                        {t('payroll.detail.additionals', { defaultValue: 'Adicionais' })}
                        {renderSortIcon('additionals')}
                      </button>
                    </th>
                  )}
                  {canViewGross && (
                    <th className="px-5 py-3 font-medium text-right">
                      <button type="button" onClick={() => toggleColumnSort('gross_salary', 'desc')} className="inline-flex items-center justify-end gap-1 hover:text-foreground">
                        {t('payroll.detail.gross')}
                        {renderSortIcon('gross_salary')}
                      </button>
                    </th>
                  )}
                  {canViewInss && (
                    <th className="px-5 py-3 font-medium text-right">
                      <button type="button" onClick={() => toggleColumnSort('inss', 'desc')} className="inline-flex items-center justify-end gap-1 hover:text-foreground">
                        {t('payroll.detail.inss')}
                        {renderSortIcon('inss')}
                      </button>
                    </th>
                  )}
                  {canViewIrt && (
                    <th className="px-5 py-3 font-medium text-right">
                      <button type="button" onClick={() => toggleColumnSort('irt', 'desc')} className="inline-flex items-center justify-end gap-1 hover:text-foreground">
                        {t('payroll.detail.irt')}
                        {renderSortIcon('irt')}
                      </button>
                    </th>
                  )}
                  {canViewDeductions && (
                    <th className="px-5 py-3 font-medium text-right">
                      <button type="button" onClick={() => toggleColumnSort('other_deductions', 'desc')} className="inline-flex items-center justify-end gap-1 hover:text-foreground">
                        {t('payroll.detail.otherDeductions')}
                        {renderSortIcon('other_deductions')}
                      </button>
                    </th>
                  )}
                  {canViewNet && (
                    <th className="px-5 py-3 font-medium text-right">
                      <button type="button" onClick={() => toggleColumnSort('net_salary', 'desc')} className="inline-flex items-center justify-end gap-1 hover:text-foreground">
                        {t('payroll.detail.net')}
                        {renderSortIcon('net_salary')}
                      </button>
                    </th>
                  )}
                  {canViewEmployerCost && (
                    <th className="px-5 py-3 font-medium text-right">
                      <button type="button" onClick={() => toggleColumnSort('employer_cost', 'desc')} className="inline-flex items-center justify-end gap-1 hover:text-foreground">
                        {t('payroll.detail.employerCost')}
                        {renderSortIcon('employer_cost')}
                      </button>
                    </th>
                  )}
                  <th className="px-5 py-3 font-medium text-right">
                    <button type="button" onClick={() => toggleColumnSort('status', 'asc')} className="inline-flex items-center justify-end gap-1 hover:text-foreground">
                      {t('payroll.detail.status')}
                      {renderSortIcon('status')}
                    </button>
                  </th>
                  <th className="px-5 py-3 font-medium text-right">{t('payroll.detail.payslip')}</th>
                </tr>
              </thead>
              <tbody className="divide-y divide-border text-sm">
                {filteredRecords.length === 0 ? (
                  <tr>
                    <td colSpan={visibleColumnCount} className="px-5 py-10 text-center text-sm text-muted-foreground">
                      {t('payroll.detail.noFilteredRecords', { defaultValue: 'Nenhum funcionário corresponde aos filtros aplicados.' })}
                    </td>
                  </tr>
                ) : filteredRecords.map((r) => {
                  const inssAmount = getPayrollComponent(r, 'inss')?.amount ?? null
                  const irtAmount = getPayrollComponent(r, 'irt')?.amount ?? Math.abs(r.total_taxes ?? 0)
                  const otherDeductions = Math.max(0, (r.total_deductions ?? 0) - (inssAmount ?? 0))
                  const activeAlerts = getActiveRecordAlerts(r)
                  const hasErrors = activeAlerts.length > 0
                  const isExpanded = expandedIds.has(r.id)
                  const isSelected = validSelectedIds.has(r.id)
                  const lateMinutes = r.details?.late_minutes ?? 0
                  const draft = drafts[r.employee_id]
                  const isDirty = Boolean(draft)
                  const activeDraft = draft ?? buildDraftFromRecord(r)
                  const isDragged = draggedRecordId === r.id
                  const isDropTarget = dragOverRecordId === r.id && draggedRecordId !== r.id

                  return (
                    <Fragment key={r.id}>
                      <tr
                        draggable={canDragRows && !isReorderingRecords}
                        onDragStart={(ev) => {
                          if (!canDragRows) return
                          setDraggedRecordId(r.id)
                          ev.dataTransfer.effectAllowed = 'move'
                          ev.dataTransfer.setData('text/plain', String(r.id))
                        }}
                        onDragOver={(ev) => {
                          if (!canDragRows || draggedRecordId === null || draggedRecordId === r.id) return
                          ev.preventDefault()
                          ev.dataTransfer.dropEffect = 'move'
                          const rect = ev.currentTarget.getBoundingClientRect()
                          const nextPos = ev.clientY < rect.top + rect.height / 2 ? 'before' : 'after'
                          if (dragOverRecordId !== r.id || dropPosition !== nextPos) {
                            setDragOverRecordId(r.id)
                            setDropPosition(nextPos)
                          }
                        }}
                        onDrop={(ev) => {
                          if (!canDragRows) return
                          ev.preventDefault()
                          handleRecordDrop(r.id)
                        }}
                        onDragEnd={clearDragState}
                        onClick={() => toggleRow(r.id)}
                        aria-expanded={isExpanded}
                        className={`cursor-pointer transition-colors hover:bg-muted/40 ${isExpanded ? 'bg-muted/30' : isSelected ? 'bg-primary/[0.04]' : ''} ${isDragged ? 'opacity-50' : ''} ${isDropTarget ? (dropPosition === 'before' ? 'border-t-2 border-t-primary' : 'border-b-2 border-b-primary') : ''}`}
                      >
                        {canReorderRecords && (
                          <td
                            className="w-8 pl-3 pr-0 py-3 cursor-grab active:cursor-grabbing text-muted-foreground/60 hover:text-foreground"
                            onClick={(e) => e.stopPropagation()}
                            title={t('common.dragToReorder', { defaultValue: 'Arrastar para reordenar' })}
                          >
                            <GripVertical className="h-4 w-4" />
                          </td>
                        )}
                        <td className="w-10 px-4 py-3" onClick={(e) => e.stopPropagation()}>
                          <Checkbox
                            checked={isSelected}
                            onCheckedChange={() => toggleSelectRecord(r.id)}
                            aria-label={t('payroll.detail.selectEmployee', {
                              name: r.employee?.full_name ?? `#${r.employee_id}`,
                              defaultValue: `Selecionar ${r.employee?.full_name ?? `#${r.employee_id}`}`,
                            })}
                          />
                        </td>
                        <td className="px-5 py-3">
                          <div className="flex items-center gap-2.5">
                            <span className="text-muted-foreground shrink-0">
                              {isExpanded ? <ChevronDown className="h-4 w-4" /> : <ChevronRight className="h-4 w-4" />}
                            </span>
                            <div>
                              <div className="flex items-center gap-2">
                                <p className="font-medium">{r.employee?.full_name ?? `#${r.employee_id}`}</p>
                                {r.is_outdated && (
                                  <Badge variant="outline" className="text-[10px] h-4 px-1.5 bg-orange-500/15 text-orange-700 border-orange-500/30">
                                    {t('payroll.detail.outdatedRecord')}
                                  </Badge>
                                )}
                                {isDirty && (
                                  <Badge variant="secondary" className="text-[10px] h-4 px-1.5 bg-amber-500/15 text-amber-700 border-amber-500/30">
                                    {t('payroll.detail.pendingRecalculation')}
                                  </Badge>
                                )}
                                {(r.details?.deferred_deductions?.length ?? 0) > 0 && (
                                  <Badge variant="outline" className="text-[10px] h-4 px-1.5 bg-sky-500/10 text-sky-700 border-sky-500/30">
                                    {t('payroll.detail.excessCarriedOverBadge', { defaultValue: 'Excedente transitado' })}
                                  </Badge>
                                )}
                              </div>
                              <p className="text-xs text-muted-foreground font-mono">{r.employee?.employee_code}</p>
                            </div>
                          </div>
                        </td>
                        {canViewBase && <td className="px-5 py-3 text-right font-mono text-muted-foreground">{fmtCurrency(r.base_salary)}</td>}
                        {canViewAllowances && (() => {
                          const addVal = getRecordAdditionals(r)
                          const addTitle = getRecordAdditionalsSummary(r)
                          return (
                            <td
                              className={`px-5 py-3 text-right font-mono ${addVal > 0 ? 'text-emerald-600 font-medium' : 'text-muted-foreground'}`}
                              title={addTitle || undefined}
                            >
                              {addVal > 0 ? `+${fmtCurrency(addVal)}` : fmtCurrency(0)}
                            </td>
                          )
                        })()}
                        {canViewGross && <td className="px-5 py-3 text-right font-mono font-medium">{fmtCurrency(r.gross_salary)}</td>}
                        {canViewInss && (
                          <td className="px-5 py-3 text-right font-mono text-orange-600" onClick={(e) => e.stopPropagation()}>
                            <div className="flex items-center justify-end gap-2">
                              {canEditRecords && (
                                <Checkbox
                                  checked={activeDraft.apply_inss}
                                  onCheckedChange={(checked) =>
                                    updateDraft(r, (prev) => ({ ...prev, apply_inss: Boolean(checked) }))
                                  }
                                  title="Incluir no cálculo do INSS"
                                  aria-label={`Incluir INSS ${r.employee?.full_name ?? ''}`}
                                />
                              )}
                              {!activeDraft.apply_inss ? (
                                <Badge variant="outline" className="text-[10px] h-5 px-1.5 text-muted-foreground">
                                  Sem INSS
                                </Badge>
                              ) : (
                                <span>{inssAmount != null ? formatSignedAmount(-inssAmount) : '—'}</span>
                              )}
                            </div>
                          </td>
                        )}
                        {canViewIrt && (
                          <td className="px-5 py-3 text-right font-mono text-orange-600" onClick={(e) => e.stopPropagation()}>
                            <div className="flex items-center justify-end gap-2">
                              {canEditRecords && (
                                <Checkbox
                                  checked={activeDraft.apply_irt}
                                  onCheckedChange={(checked) =>
                                    updateDraft(r, (prev) => ({ ...prev, apply_irt: Boolean(checked) }))
                                  }
                                  title="Incluir no cálculo do IRT"
                                  aria-label={`Incluir IRT ${r.employee?.full_name ?? ''}`}
                                />
                              )}
                              {!activeDraft.apply_irt ? (
                                <Badge variant="outline" className="text-[10px] h-5 px-1.5 text-muted-foreground">
                                  Sem IRT
                                </Badge>
                              ) : (
                                <span>{formatSignedAmount(-irtAmount)}</span>
                              )}
                            </div>
                          </td>
                        )}
                        {canViewDeductions && (
                          <td className="px-5 py-3 text-right font-mono text-destructive">
                            {otherDeductions > 0 ? formatSignedAmount(-otherDeductions) : '—'}
                          </td>
                        )}
                        {canViewNet && <td className="px-5 py-3 text-right font-mono font-semibold text-emerald-700">{fmtCurrency(r.net_salary)}</td>}
                        {canViewEmployerCost && (
                          <td className="px-5 py-3 text-right font-mono text-blue-700">
                            {r.employer_cost != null ? fmtCurrency(r.employer_cost) : '—'}
                          </td>
                        )}
                        <td className="px-5 py-3 text-right">
                          <div className="flex items-center justify-end gap-1">
                            {hasErrors && <AlertCircle className="h-3.5 w-3.5 text-destructive" />}
                            <Badge variant="outline" className="capitalize text-xs">
                              {t(`payroll.recordStatuses.${r.status}`, { defaultValue: r.status })}
                            </Badge>
                          </div>
                        </td>
                        <td className="px-5 py-3 text-right" onClick={(e) => e.stopPropagation()}>
                          <div className="flex items-center justify-end gap-1">
                            {canDownloadPayslip && (
                              <Button
                                variant="ghost"
                                size="icon-sm"
                                title={t('payroll.detail.downloadPayslip')}
                                onClick={() => onDownloadPayslip(r.id, `recibo-${r.employee?.employee_code ?? r.id}.pdf`)}
                              >
                                <FileDown className="h-4 w-4" />
                              </Button>
                            )}
                          </div>
                        </td>
                      </tr>
                      {isExpanded && (
                        <tr className="bg-muted/15">
                          <td colSpan={visibleColumnCount} className="p-4 sm:p-5">
                            <div className="space-y-4">
                              {/* Accordion Header & Quick Actions */}
                              <div className="flex flex-wrap items-center justify-between gap-3 rounded-lg border border-border bg-card px-4 py-3">
                                {canViewAttendance ? (
                                  <div className="flex flex-wrap items-center gap-4 text-xs text-muted-foreground">
                                    <span>
                                      <strong className="text-foreground">{t('payroll.detail.workDays')}:</strong>{' '}
                                      <span className="font-mono">{r.work_days ?? 0}</span>
                                    </span>
                                    <span>
                                      <strong className="text-foreground">{t('payroll.detail.absentDays')}:</strong>{' '}
                                      <span className="font-mono">{r.absent_days ?? 0}</span>
                                    </span>
                                    <span>
                                      <strong className="text-foreground">{t('payroll.detail.overtimeHours')}:</strong>{' '}
                                      <span className="font-mono">{formatMinutesToHours(Math.round((r.overtime_hours ?? 0) * 60))}</span>
                                    </span>
                                    <span>
                                      <strong className="text-foreground">{t('payroll.detail.lateMinutes')}:</strong>{' '}
                                      <span className="font-mono">{formatMinutesToHours(lateMinutes)}</span>
                                    </span>
                                  </div>
                                ) : <span />}
                                <div className="flex flex-wrap items-center gap-2">
                                  <Button variant="outline" size="sm" asChild>
                                    <Link to={`/employees/${r.employee_id}`}>
                                      <ExternalLink className="mr-1.5 h-3.5 w-3.5" />
                                      {t('payroll.detail.viewEmployee')}
                                    </Link>
                                  </Button>
                                  <Button variant="outline" size="sm" asChild>
                                    <Link to={`/employees/${r.employee_id}?tab=payroll`}>
                                      <Settings2 className="mr-1.5 h-3.5 w-3.5" />
                                      {t('payroll.detail.manageRemuneration')}
                                    </Link>
                                  </Button>
                                  {canDownloadPayslip && (
                                    <Button
                                      size="sm"
                                      onClick={() => onDownloadPayslip(r.id, `recibo-${r.employee?.employee_code ?? r.id}.pdf`)}
                                    >
                                      <FileDown className="mr-1.5 h-3.5 w-3.5" />
                                      {t('payroll.detail.downloadPayslip')}
                                    </Button>
                                  )}
                                </div>
                              </div>

                              {r.is_outdated && r.outdated_reason && (
                                <div className="rounded-lg border border-orange-500/30 bg-orange-500/10 px-3 py-2 text-xs text-orange-800 flex items-center gap-2">
                                  <AlertTriangle className="h-3.5 w-3.5 shrink-0" />
                                  <span>{r.outdated_reason}</span>
                                </div>
                              )}

                              {(r.details?.deferred_deductions?.length ?? 0) > 0 && (
                                <div className="rounded-lg border border-sky-500/30 bg-sky-500/5 p-3 space-y-2 text-xs">
                                  <div className="flex flex-wrap items-center justify-between gap-2">
                                    <p className="font-semibold text-sky-900 dark:text-sky-200 flex items-center gap-1.5">
                                      <Info className="h-3.5 w-3.5 shrink-0" />
                                      {r.details?.deduction_cap?.max_non_tax_percent
                                        ? `Teto legal aplicado (${r.details.deduction_cap.max_non_tax_percent}% do salário base) e proteção de líquido ≥ 0,00`
                                        : 'Proteção de salário líquido mínimo (0,00 AOA) aplicada aos descontos'}
                                    </p>
                                    <Badge variant="outline" className="font-mono text-[11px] border-sky-500/40 text-sky-800 dark:text-sky-200">
                                      Excedente: {fmtCurrency(r.details?.deduction_cap?.total_deferred_amount ?? 0)} AOA →{' '}
                                      {r.details?.deduction_cap?.carry_over_enabled
                                        ? `Transita para ${r.details?.deduction_cap?.target_month}`
                                        : 'Sem transição automática'}
                                    </Badge>
                                  </div>
                                  <div className="overflow-x-auto rounded border border-sky-500/20 bg-background/80">
                                    <table className="w-full text-[11px]">
                                      <thead className="bg-muted/40 text-left uppercase text-muted-foreground">
                                        <tr>
                                          <th className="px-2.5 py-1.5 font-semibold">Desconto Limitado</th>
                                          <th className="px-2.5 py-1.5 font-semibold text-right">Valor Solicitado</th>
                                          <th className="px-2.5 py-1.5 font-semibold text-right">Descontado Neste Mês</th>
                                          <th className="px-2.5 py-1.5 font-semibold text-right">Excedente Transitado ({r.details?.deduction_cap?.target_month})</th>
                                        </tr>
                                      </thead>
                                      <tbody className="divide-y divide-border">
                                        {r.details!.deferred_deductions!.map((def, idx) => (
                                          <tr key={idx}>
                                            <td className="px-2.5 py-1.5 font-medium">{def.name}</td>
                                            <td className="px-2.5 py-1.5 text-right font-mono">{fmtCurrency(def.requested_amount)}</td>
                                            <td className="px-2.5 py-1.5 text-right font-mono text-emerald-700">{fmtCurrency(def.applied_amount)}</td>
                                            <td className="px-2.5 py-1.5 text-right font-mono font-semibold text-sky-700">{fmtCurrency(def.deferred_amount)}</td>
                                          </tr>
                                        ))}
                                      </tbody>
                                    </table>
                                  </div>
                                </div>
                              )}

                              {(() => {
                                if (!isDirty) return null
                                let estGross = r.gross_salary ?? 0
                                let estDedAndTax = (r.total_deductions ?? 0) + (r.total_taxes ?? 0)
                                for (const item of r.items ?? []) {
                                  const overrideRaw = activeDraft.components[item.code]
                                  const nextAbs = overrideRaw != null && overrideRaw.trim() !== '' && Number.isFinite(Number(overrideRaw))
                                    ? Math.max(0, Number(overrideRaw))
                                    : resolveLiveItemMetrics(item, r, activeDraft).amount
                                  const oldAbs = Math.abs(Number(item.amount))
                                  if (item.category === 'deduction' || item.category === 'tax') {
                                    estDedAndTax += nextAbs - oldAbs
                                  } else if (item.category === 'earning') {
                                    estGross += nextAbs - oldAbs
                                  }
                                }
                                for (const [code, val] of Object.entries(activeDraft.components)) {
                                  if (r.items?.some((it) => it.code === code)) continue
                                  const parsed = Number(val)
                                  if (!Number.isFinite(parsed) || parsed < 0) continue
                                  estGross += parsed
                                }
                                for (const extra of activeDraft.extra_items) {
                                  const parsed = Number(extra.amount)
                                  if (!Number.isFinite(parsed) || parsed < 0) continue
                                  if (extra.type === 'deduction') estDedAndTax += parsed
                                  else estGross += parsed
                                }
                                if (estGross - estDedAndTax >= 0) return null
                                return (
                                  <div className="rounded-lg border border-destructive/40 bg-destructive/10 px-3 py-2 text-xs text-destructive flex items-center gap-2">
                                    <AlertCircle className="h-3.5 w-3.5 shrink-0" />
                                    <span>
                                      {t('payroll.detail.netNegativeRealtimeWarning', {
                                        deductions: fmtCurrency(estDedAndTax),
                                        gross: fmtCurrency(estGross),
                                      })}
                                    </span>
                                  </div>
                                )
                              })()}

                              {hasErrors && (
                                <div className="rounded-lg border border-destructive/30 bg-destructive/5 p-3 space-y-1.5">
                                  <p className="text-xs font-semibold text-destructive flex items-center gap-1.5">
                                    <AlertTriangle className="h-3.5 w-3.5" />
                                    {t('payroll.detail.validationAlerts')}
                                  </p>
                                  <ul className="space-y-1 text-xs text-muted-foreground">
                                    {activeAlerts.map((err, idx) => (
                                      <li key={idx} className="flex items-start gap-2">
                                        <Badge variant={err.severity === 'error' || err.severity === 'blocking' ? 'destructive' : 'outline'} className="text-[10px] h-4 px-1 shrink-0 mt-0.5">
                                          {t(`payroll.detail.validation.severity.${err.severity}`, { defaultValue: err.severity })}
                                        </Badge>
                                        <span className="whitespace-pre-line">
                                          {formatValidationIssueMessage(t, err, r.employee?.full_name)}
                                        </span>
                                      </li>
                                    ))}
                                  </ul>
                                </div>
                              )}

                              {canEditAttendance && (
                                <Card className="border-primary/20 bg-primary/[0.02]">
                                  <CardHeader className="pb-2 pt-4 px-4">
                                    <div className="flex flex-wrap items-center justify-between gap-2">
                                      <div>
                                        <CardTitle className="text-sm font-semibold">{t('payroll.detail.editQuantitiesTitle')}</CardTitle>
                                        <p className="text-xs text-muted-foreground mt-0.5">{t('payroll.detail.editQuantitiesHint')}</p>
                                      </div>
                                      {dirtyCount > 0 && (
                                        <Button size="sm" onClick={handleRecalculateBatch} disabled={isRecalculating}>
                                          {isRecalculating ? <Loader2 className="mr-1.5 h-3.5 w-3.5 animate-spin" /> : <Calculator className="mr-1.5 h-3.5 w-3.5" />}
                                          {t('payroll.detail.recalculateBatch', { count: dirtyCount })}
                                        </Button>
                                      )}
                                    </div>
                                  </CardHeader>
                                  <CardContent className="px-4 pb-4">
                                    <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
                                      <div className="space-y-1">
                                        <Label className="text-xs">{t('payroll.detail.workDays')}</Label>
                                        <Input
                                          type="number"
                                          min="0"
                                          max="31"
                                          step="0.5"
                                          className="h-8 font-mono text-xs"
                                          value={activeDraft.work_days}
                                          onChange={(e) => {
                                            const raw = e.target.value
                                            const expectedDays = r.details?.scheduled_work_days ?? ((r.work_days ?? 0) + (r.absent_days ?? 0))
                                            const parsedWork = Number(raw)
                                            updateDraft(r, (d) => {
                                              const nextComponents = { ...d.components }
                                              delete nextComponents.absence
                                              delete nextComponents.meal_allowance
                                              delete nextComponents.meal_subsidy
                                              delete nextComponents.transport_allowance
                                              return {
                                                ...d,
                                                work_days: raw,
                                                absent_days: raw.trim() !== '' && Number.isFinite(parsedWork)
                                                  ? String(Math.max(0, expectedDays - Math.max(0, parsedWork)))
                                                  : d.absent_days,
                                                components: nextComponents,
                                              }
                                            })
                                          }}
                                        />
                                      </div>
                                      <div className="space-y-1">
                                        <Label className="text-xs">{t('payroll.detail.absentDays')}</Label>
                                        <Input
                                          type="number"
                                          min="0"
                                          max="31"
                                          step="0.5"
                                          className="h-8 font-mono text-xs"
                                          value={activeDraft.absent_days}
                                          onChange={(e) => {
                                            const raw = e.target.value
                                            const expectedDays = r.details?.scheduled_work_days ?? ((r.work_days ?? 0) + (r.absent_days ?? 0))
                                            const parsedAbsent = Number(raw)
                                            updateDraft(r, (d) => {
                                              const nextComponents = { ...d.components }
                                              delete nextComponents.absence
                                              delete nextComponents.meal_allowance
                                              delete nextComponents.meal_subsidy
                                              delete nextComponents.transport_allowance
                                              return {
                                                ...d,
                                                absent_days: raw,
                                                work_days: raw.trim() !== '' && Number.isFinite(parsedAbsent)
                                                  ? String(Math.max(0, expectedDays - Math.max(0, parsedAbsent)))
                                                  : d.work_days,
                                                components: nextComponents,
                                              }
                                            })
                                          }}
                                        />
                                      </div>
                                      <div className="space-y-1">
                                        <Label className="text-xs">{t('payroll.detail.overtimeHours')}</Label>
                                        <Input
                                          type="number"
                                          min="0"
                                          max="500"
                                          step="0.5"
                                          className="h-8 font-mono text-xs"
                                          value={activeDraft.overtime_hours}
                                          onChange={(e) => updateDraft(r, (d) => {
                                            const nextComponents = { ...d.components }
                                            delete nextComponents.overtime
                                            return { ...d, overtime_hours: e.target.value, components: nextComponents }
                                          })}
                                        />
                                      </div>
                                      <div className="space-y-1">
                                        <Label className="text-xs">{t('payroll.detail.lateMinutes')}</Label>
                                        <Input
                                          type="number"
                                          min="0"
                                          max="10000"
                                          step="1"
                                          className="h-8 font-mono text-xs"
                                          value={activeDraft.late_minutes}
                                          onChange={(e) => updateDraft(r, (d) => {
                                            const nextComponents = { ...d.components }
                                            delete nextComponents.lateness
                                            return { ...d, late_minutes: e.target.value, components: nextComponents }
                                          })}
                                        />
                                        <p className="text-[10px] text-muted-foreground leading-tight">
                                          Em minutos (para definir o valor em AOA, edite a linha Atrasos abaixo).
                                        </p>
                                      </div>
                                    </div>
                                  </CardContent>
                                </Card>
                              )}

                              <EmployeeRecordDetail
                                record={r}
                                canEditRecords={canEditRecords}
                                canEditAllowances={canEditAllowances}
                                canEditDeductions={canEditDeductions}
                                draft={activeDraft}
                                onUpdateDraft={(updater) => updateDraft(r, updater)}
                              />
                            </div>
                          </td>
                        </tr>
                      )}
                    </Fragment>
                  )
                })}
              </tbody>
              {/* Footer totals */}
              <tfoot className="border-t-2 border-border bg-muted/40 text-sm font-semibold">
                <tr>
                  {canReorderRecords && <td className="w-8 pl-3 pr-0 py-3" />}
                  <td className="w-10 px-4 py-3" />
                  <td className="px-5 py-3 text-muted-foreground uppercase text-xs">{t('payroll.detail.totals')}</td>
                  {canViewBase && <td className="px-5 py-3 text-right font-mono text-muted-foreground">{fmtCurrency(totalsBase)}</td>}
                  {canViewAllowances && <td className="px-5 py-3 text-right font-mono text-emerald-600">{fmtCurrency(totalsAdditionals)}</td>}
                  {canViewGross && <td className="px-5 py-3 text-right font-mono">{fmtCurrency(totalsGross)}</td>}
                  {canViewInss && <td className="px-5 py-3 text-right font-mono text-orange-600">{fmtCurrency(totalsInss)}</td>}
                  {canViewIrt && <td className="px-5 py-3 text-right font-mono text-orange-600">{fmtCurrency(totalsIrt)}</td>}
                  {canViewDeductions && <td className="px-5 py-3 text-right font-mono text-destructive">{fmtCurrency(totalsOtherDeductions)}</td>}
                  {canViewNet && <td className="px-5 py-3 text-right font-mono text-emerald-700">{fmtCurrency(totalsNet)}</td>}
                  {canViewEmployerCost && <td className="px-5 py-3 text-right font-mono text-blue-700">{fmtCurrency(totalsCost)}</td>}
                  <td colSpan={2} />
                </tr>
              </tfoot>
            </table>
          </div>
        </CardContent>
      </Card>

      {/* Modal de Edição e Recálculo em Massa */}
      <Dialog open={bulkEditOpen} onOpenChange={setBulkEditOpen}>
        <DialogContent className="flex max-h-[92vh] w-[95vw] max-w-[95vw] sm:max-w-4xl flex-col overflow-hidden">
          <DialogHeader className="shrink-0">
            <DialogTitle className="flex items-center gap-2">
              <Calculator className="h-5 w-5 text-primary" />
              Edição e Recálculo em Massa ({validSelectedIds.size} funcionários selecionados)
            </DialogTitle>
            <DialogDescription>
              Preencha apenas os campos que pretende aplicar aos {validSelectedIds.size} funcionários selecionados. Os campos deixados em branco manterão o valor atual de cada funcionário.
            </DialogDescription>
          </DialogHeader>

          <div className="flex-1 min-h-0 overflow-y-auto space-y-5 py-2 pr-1">
            {canEditAttendance && (
              <div className="space-y-2.5 rounded-xl border border-border bg-muted/20 p-4">
                <p className="text-xs font-bold uppercase tracking-wide text-muted-foreground">
                  1. Métricas de Assiduidade e Horas
                </p>
                <div className="grid grid-cols-2 sm:grid-cols-4 gap-3">
                  <div>
                    <Label className="text-xs">{t('payroll.detail.workDays')}</Label>
                    <Input
                      type="number"
                      min="0"
                      max="31"
                      step="0.5"
                      placeholder="Manter atual"
                      value={bulkForm.work_days}
                      onChange={(e) => setBulkForm((p) => ({ ...p, work_days: e.target.value }))}
                      className="mt-1 h-8 font-mono text-xs"
                    />
                  </div>
                  <div>
                    <Label className="text-xs">{t('payroll.detail.absentDays')}</Label>
                    <Input
                      type="number"
                      min="0"
                      max="31"
                      step="0.5"
                      placeholder="Manter atual"
                      value={bulkForm.absent_days}
                      onChange={(e) => setBulkForm((p) => ({ ...p, absent_days: e.target.value }))}
                      className="mt-1 h-8 font-mono text-xs"
                    />
                  </div>
                  <div>
                    <Label className="text-xs">{t('payroll.detail.overtimeHours')}</Label>
                    <Input
                      type="number"
                      min="0"
                      max="500"
                      step="0.5"
                      placeholder="Manter atual"
                      value={bulkForm.overtime_hours}
                      onChange={(e) => setBulkForm((p) => ({ ...p, overtime_hours: e.target.value }))}
                      className="mt-1 h-8 font-mono text-xs"
                    />
                  </div>
                  <div>
                    <Label className="text-xs">{t('payroll.detail.lateMinutes')}</Label>
                    <Input
                      type="number"
                      min="0"
                      max="10000"
                      step="1"
                      placeholder="Manter atual"
                      value={bulkForm.late_minutes}
                      onChange={(e) => setBulkForm((p) => ({ ...p, late_minutes: e.target.value }))}
                      className="mt-1 h-8 font-mono text-xs"
                    />
                  </div>
                </div>
              </div>
            )}

            {(canEditAllowances || canEditDeductions) && (
              <div className="space-y-2.5 rounded-xl border border-border bg-muted/20 p-4">
                <p className="text-xs font-bold uppercase tracking-wide text-muted-foreground">
                  Impostos e Contribuições (INSS / IRT)
                </p>
                <div className="grid grid-cols-1 sm:grid-cols-2 gap-3">
                  <div>
                    <Label className="text-xs">Abrangência INSS</Label>
                    <Select
                      value={bulkForm.apply_inss}
                      onValueChange={(value: 'keep' | 'include' | 'exclude') =>
                        setBulkForm((p) => ({ ...p, apply_inss: value }))
                      }
                    >
                      <SelectTrigger className="mt-1 h-8 text-xs">
                        <SelectValue />
                      </SelectTrigger>
                      <SelectContent>
                        <SelectItem value="keep">Manter atual</SelectItem>
                        <SelectItem value="include">Incluir no INSS</SelectItem>
                        <SelectItem value="exclude">Excluir do INSS (Sem INSS)</SelectItem>
                      </SelectContent>
                    </Select>
                  </div>
                  <div>
                    <Label className="text-xs">Abrangência IRT</Label>
                    <Select
                      value={bulkForm.apply_irt}
                      onValueChange={(value: 'keep' | 'include' | 'exclude') =>
                        setBulkForm((p) => ({ ...p, apply_irt: value }))
                      }
                    >
                      <SelectTrigger className="mt-1 h-8 text-xs">
                        <SelectValue />
                      </SelectTrigger>
                      <SelectContent>
                        <SelectItem value="keep">Manter atual</SelectItem>
                        <SelectItem value="include">Incluir no IRT</SelectItem>
                        <SelectItem value="exclude">Excluir do IRT (Sem IRT)</SelectItem>
                      </SelectContent>
                    </Select>
                  </div>
                </div>
              </div>
            )}

            {(canEditAllowances || canEditDeductions) && (
              <div className="space-y-2.5 rounded-xl border border-border bg-muted/20 p-4">
                <p className="text-xs font-bold uppercase tracking-wide text-muted-foreground">
                  2. Salário Base, Horas Extras, Subsídios e Descontos (INSS/IRT são automáticos)
                </p>
                <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-3">
                  {STANDARD_COMPONENTS.filter((comp) => {
                    if (comp.code === 'absence' || comp.code === 'lateness') return canEditDeductions
                    return canEditAllowances || comp.code === 'base_salary'
                  }).map((comp) => (
                    <div key={comp.code}>
                      <Label className="text-xs">{comp.label}</Label>
                      <Input
                        type="number"
                        min="0"
                        step="0.01"
                        placeholder="Manter valor individual"
                        value={bulkForm.components[comp.code] ?? ''}
                        onChange={(e) =>
                          setBulkForm((p) => ({
                            ...p,
                            components: { ...p.components, [comp.code]: e.target.value },
                          }))
                        }
                        className="mt-1 h-8 font-mono text-xs"
                      />
                    </div>
                  ))}
                </div>
              </div>
            )}

            {(canEditAllowances || canEditDeductions) && (
              <div className="space-y-3 rounded-xl border border-border bg-muted/20 p-4">
                <div className="flex flex-wrap items-center justify-between gap-2">
                  <p className="text-xs font-bold uppercase tracking-wide text-muted-foreground">
                    3. Rubricas Extra em Massa (Bónus, Prémios ou Descontos Extra)
                  </p>
                  <Button
                    type="button"
                    size="sm"
                    variant="outline"
                    className="h-7 text-xs gap-1"
                    onClick={() =>
                      setBulkForm((p) => ({
                        ...p,
                        extra_items: [
                          ...p.extra_items,
                          { name: '', type: canEditAllowances ? 'earning' : 'deduction', amount: '' },
                        ],
                      }))
                    }
                  >
                    <Plus className="h-3.5 w-3.5" /> Adicionar Rubrica
                  </Button>
                </div>

                {bulkForm.extra_items.length > 0 && (
                  <div className="space-y-2">
                    {bulkForm.extra_items.map((item, idx) => (
                      <div key={idx} className="grid grid-cols-12 gap-2 items-center">
                        <div className="col-span-5">
                          <Input
                            placeholder="Nome da rubrica (ex: Prémio Mensal)"
                            value={item.name}
                            onChange={(e) =>
                              setBulkForm((p) => ({
                                ...p,
                                extra_items: p.extra_items.map((it, i) =>
                                  i === idx ? { ...it, name: e.target.value } : it,
                                ),
                              }))
                            }
                            className="h-8 text-xs"
                          />
                        </div>
                        <div className="col-span-3">
                          <Select
                            value={item.type}
                            onValueChange={(v) =>
                              setBulkForm((p) => ({
                                ...p,
                                extra_items: p.extra_items.map((it, i) =>
                                  i === idx ? { ...it, type: v as 'earning' | 'deduction' } : it,
                                ),
                              }))
                            }
                          >
                            <SelectTrigger className="h-8 text-xs">
                              <SelectValue />
                            </SelectTrigger>
                            <SelectContent>
                              {canEditAllowances && <SelectItem value="earning">Rendimento (+)</SelectItem>}
                              {canEditDeductions && <SelectItem value="deduction">Desconto (-)</SelectItem>}
                            </SelectContent>
                          </Select>
                        </div>
                        <div className="col-span-3">
                          <Input
                            type="number"
                            min="0"
                            step="0.01"
                            placeholder="Valor"
                            value={item.amount}
                            onChange={(e) =>
                              setBulkForm((p) => ({
                                ...p,
                                extra_items: p.extra_items.map((it, i) =>
                                  i === idx ? { ...it, amount: e.target.value } : it,
                                ),
                              }))
                            }
                            className="h-8 font-mono text-xs"
                          />
                        </div>
                        <div className="col-span-1 flex justify-end">
                          <Button
                            type="button"
                            size="icon-sm"
                            variant="ghost"
                            className="text-destructive"
                            onClick={() =>
                              setBulkForm((p) => ({
                                ...p,
                                extra_items: p.extra_items.filter((_, i) => i !== idx),
                              }))
                            }
                          >
                            <Trash2 className="h-3.5 w-3.5" />
                          </Button>
                        </div>
                      </div>
                    ))}

                    <label className="flex items-center gap-2 text-xs text-muted-foreground pt-1">
                      <input
                        type="checkbox"
                        checked={bulkForm.replace_extra_items}
                        onChange={(e) => setBulkForm((p) => ({ ...p, replace_extra_items: e.target.checked }))}
                      />
                      Substituir rubricas extra manuais anteriores dos funcionários selecionados
                    </label>
                  </div>
                )}
              </div>
            )}
          </div>

          <DialogFooter className="shrink-0 gap-2">
            <Button variant="outline" size="sm" onClick={() => setBulkEditOpen(false)} disabled={isRecalculating}>
              Cancelar
            </Button>
            <Button size="sm" onClick={handleApplyBulkEdit} disabled={isRecalculating || validSelectedIds.size === 0}>
              {isRecalculating ? (
                <Loader2 className="mr-1.5 h-4 w-4 animate-spin" />
              ) : (
                <Calculator className="mr-1.5 h-4 w-4" />
              )}
              Aplicar e Recalcular ({validSelectedIds.size})
            </Button>
          </DialogFooter>
        </DialogContent>
      </Dialog>
      {(canViewInss || canViewIrt) && (
        <div className={`grid gap-3 sm:grid-cols-2 ${canViewInss && canViewIrt ? 'lg:grid-cols-4' : canViewInss ? 'lg:grid-cols-3' : 'lg:grid-cols-1'}`}>
          {canViewInss && (
            <>
              <InssTotalCard label={t('payroll.detail.inssEmployeeTotal')} value={totalsInss} />
              <InssTotalCard label={t('payroll.detail.inssEmployerTotal')} value={totalsEmployerInss} />
              <InssTotalCard label={t('payroll.detail.inssCombinedTotal')} value={totalsInss + totalsEmployerInss} />
            </>
          )}
          {canViewIrt && (
            <InssTotalCard
              label={t('payroll.detail.irtTotal', { defaultValue: 'IRT total / 工资所得税总额' })}
              value={totalsIrt}
            />
          )}
        </div>
      )}
    </div>
  )
}

function InssTotalCard({ label, value }: { label: string; value: number }) {
  return (
    <Card>
      <CardContent className="p-4">
        <p className="text-xs font-medium text-muted-foreground">{label}</p>
        <p className="mt-1 font-mono text-lg font-semibold text-foreground">{fmtCurrency(value)} AOA</p>
      </CardContent>
    </Card>
  )
}

// ─── Detalhe por Funcionário (Accordion Content) ─────────────────────────────

function EmployeeRecordDetail({
  record,
  canEditRecords,
  canEditAllowances,
  canEditDeductions,
  draft,
  onUpdateDraft,
}: {
  record: PayrollRecord
  canEditRecords: boolean
  canEditAllowances: boolean
  canEditDeductions: boolean
  draft: RecordDraft
  onUpdateDraft: (updater: (prev: RecordDraft) => RecordDraft) => void
}) {
  const { t, i18n } = useTranslation()
  const user = useAuthStore((s) => s.user)
  const canViewBase = hasFieldPermission(user, 'payroll', 'base_salary', 'view')
  const canViewAllowances = hasFieldPermission(user, 'payroll', 'allowances', 'view')
  const canViewGross = hasFieldPermission(user, 'payroll', 'gross_salary', 'view')
  const canViewInss = hasFieldPermission(user, 'payroll', 'inss', 'view')
  const canViewIrt = hasFieldPermission(user, 'payroll', 'irt', 'view')
  const canViewDeductions = hasFieldPermission(user, 'payroll', 'deductions', 'view')
  const canViewNet = hasFieldPermission(user, 'payroll', 'net_salary', 'view')
  const canViewEmployerCost = hasFieldPermission(user, 'payroll', 'employer_cost', 'view')
  const canEditBaseSalary = canEditRecords && (hasFieldPermission(user, 'payroll', 'base_salary', 'edit') || canEditAllowances)
  const canEdit = canEditBaseSalary || canEditAllowances || canEditDeductions

  const [selectedStdCode, setSelectedStdCode] = useState('')
  const [selectedStdAmount, setSelectedStdAmount] = useState('')
  const [extraName, setExtraName] = useState('')
  const [extraType, setExtraType] = useState<'earning' | 'deduction'>(canEditAllowances ? 'earning' : 'deduction')
  const [extraAmount, setExtraAmount] = useState('')

  const inssComponent = getPayrollComponent(record, 'inss')
  const employerInssComponent = getPayrollComponent(record, 'employer_inss')
  const inssEmployee = inssComponent?.amount ?? null
  const employerInss = employerInssComponent?.amount ?? record.employer_inss ?? 0
  const irtAmount = getPayrollComponent(record, 'irt')?.amount ?? Math.abs(record.total_taxes ?? 0)
  const otherDeductions = Math.max(0, (record.total_deductions ?? 0) - (inssEmployee ?? 0))
  const snapshotEmployeeRate = record.snapshot?.inss_employee_rate
  const snapshotEmployerRate = record.snapshot?.inss_employer_rate
  const inssRate = inssComponent?.rate ?? (typeof snapshotEmployeeRate === 'number' ? snapshotEmployeeRate : null)
  const employerInssRate = employerInssComponent?.rate ?? (typeof snapshotEmployerRate === 'number' ? snapshotEmployerRate : null)
  const inssLabel = formatRate(inssRate) ? `${t('payroll.detail.inss')} (${formatRate(inssRate)})` : t('payroll.detail.inss')
  const employerInssLabel = formatRate(employerInssRate)
    ? `${t('payroll.detail.employerContribution')} (${formatRate(employerInssRate)})`
    : t('payroll.detail.employerContribution')

  return (
    <div className="space-y-4">
      {/* KPI mini-cards */}
      <div className="grid gap-3 sm:grid-cols-4 lg:grid-cols-8">
        {canViewBase && <MiniKpi label={t('payroll.detail.salaryBase')} value={fmtCurrency(record.base_salary)} />}
        {canViewAllowances && (
          <MiniKpi
            label={t('payroll.detail.additionals', { defaultValue: 'Adicionais' })}
            value={fmtCurrency(getRecordAdditionals(record))}
            success={getRecordAdditionals(record) > 0}
          />
        )}
        {canViewGross && <MiniKpi label={t('payroll.detail.salaryGross')} value={fmtCurrency(record.gross_salary)} highlight />}
        {canViewInss && <MiniKpi label={inssLabel} value={inssEmployee == null ? '—' : formatSignedAmount(-inssEmployee)} danger />}
        {canViewIrt && <MiniKpi label={t('payroll.detail.irt')} value={formatSignedAmount(-irtAmount)} danger />}
        {canViewDeductions && <MiniKpi label={t('payroll.detail.otherDeductions')} value={otherDeductions > 0 ? formatSignedAmount(-otherDeductions) : '—'} danger />}
        {canViewNet && <MiniKpi label={t('payroll.detail.net')} value={fmtCurrency(record.net_salary)} success />}
        {canViewEmployerCost && <MiniKpi label={t('payroll.detail.employerCost')} value={fmtCurrency(record.employer_cost)} />}
      </div>

      {/* Items breakdown table */}
      <Card>
        <CardHeader className="pb-3 pt-5 px-5">
          <CardTitle className="text-sm font-semibold">{t('payroll.detail.componentDetails')}</CardTitle>
        </CardHeader>
        <CardContent className="p-0">
          {(!record.items || record.items.length === 0) ? (
            <div className="px-5 pb-5">
              {/* Fallback: use legacy breakdown */}
              {record.details?.breakdown && record.details.breakdown.length > 0 ? (
                <div className="overflow-x-auto">
                  <table className="w-full text-sm">
                    <thead className="border-b border-border text-xs uppercase text-muted-foreground">
                      <tr>
                        <th className="px-4 py-2 text-left font-medium">{t('payroll.detail.description')}</th>
                        <th className="px-4 py-2 text-left font-medium">{t('payroll.detail.type')}</th>
                        <th className="px-4 py-2 text-right font-medium">{t('payroll.detail.value')}</th>
                      </tr>
                    </thead>
                    <tbody className="divide-y divide-border">
                      {record.details.breakdown.map((item, i) => (
                        <tr key={i} className="hover:bg-muted/30">
                          <td className="px-4 py-2.5 font-medium">{item.name}</td>
                          <td className="px-4 py-2.5">
                            <Badge variant="outline" className="text-xs capitalize">{t(`payroll.detail.categories.${item.type}`, { defaultValue: item.type })}</Badge>
                          </td>
                          <td className={`px-4 py-2.5 text-right font-mono font-medium ${item.type === 'deduction' || item.type === 'tax' ? 'text-destructive' : 'text-emerald-700'}`}>
                            {item.type === 'deduction' || item.type === 'tax' ? '-' : ''}{fmtCurrency(Math.abs(item.amount))}
                          </td>
                        </tr>
                      ))}
                    </tbody>
                  </table>
                </div>
              ) : (
                <p className="text-sm text-muted-foreground py-4 text-center">
                  {t('payroll.detail.noComponents')}
                </p>
              )}
            </div>
          ) : (
            <div className="overflow-x-auto">
              <table className="w-full text-sm">
                <thead className="border-b border-border text-xs uppercase text-muted-foreground">
                  <tr>
                    <th className="px-5 py-3 text-left font-medium">{t('payroll.detail.description')}</th>
                    <th className="px-5 py-3 text-left font-medium">{t('payroll.detail.category')}</th>
                    <th className="px-5 py-3 text-right font-medium">{t('payroll.detail.base')}</th>
                    <th className="px-5 py-3 text-right font-medium">{t('payroll.detail.quantity')}</th>
                    <th className="px-5 py-3 text-right font-medium">{t('payroll.detail.rate')}</th>
                    <th className="px-5 py-3 text-right font-medium">{t('payroll.detail.value')}</th>
                  </tr>
                </thead>
                <tbody className="divide-y divide-border">
                  {record.items!.map((item) => {
                    const catCfg = categoryConfig[item.category] ?? { label: item.category, color: '' }
                    const isNeg = item.category === 'deduction' || item.category === 'tax'
                    const isLegalLocked = NON_EDITABLE_CODES.has(item.code)
                    const isEditableItem =
                      !isLegalLocked
                      && !item.code.startsWith('manual_')
                      && (item.code === 'base_salary'
                        ? canEditBaseSalary
                        : item.category === 'deduction'
                          ? canEditDeductions
                          : canEditAllowances)
                    const overriddenValue = draft.components[item.code]
                    const liveMetrics = resolveLiveItemMetrics(item, record, draft)
                    return (
                      <tr key={item.id} className="hover:bg-muted/30">
                        <td className="px-5 py-3 font-medium">
                          <div className="flex items-center gap-1.5">
                            <span>{item.name}</span>
                            {isLegalLocked && (
                              <Badge variant="outline" className="text-[10px] h-4 px-1.5 gap-0.5 text-muted-foreground">
                                <Lock className="h-2.5 w-2.5" />
                                Legal
                              </Badge>
                            )}
                          </div>
                        </td>
                        <td className="px-5 py-3">
                          <span className={`text-xs font-medium ${catCfg.color}`}>{t(`payroll.detail.categories.${item.category}`, { defaultValue: catCfg.label })}</span>
                        </td>
                        <td className="px-5 py-3 text-right font-mono text-muted-foreground">
                          {item.base_amount != null ? fmtCurrency(item.base_amount) : '—'}
                        </td>
                        <td className="px-5 py-3 text-right font-mono text-muted-foreground">
                          {liveMetrics.quantity != null ? liveMetrics.quantity : '—'}
                        </td>
                        <td className="px-5 py-3 text-right font-mono text-muted-foreground">
                          {item.rate != null ? `${new Intl.NumberFormat(i18n.language, { maximumFractionDigits: 2 }).format(Number(item.rate))}%` : '—'}
                        </td>
                        <td className={`px-5 py-3 text-right font-mono font-semibold ${isNeg ? 'text-destructive' : catCfg.color}`}>
                          {isEditableItem ? (
                            <Input
                              type="number"
                              min="0"
                              step="0.01"
                              className="ml-auto h-8 w-32 text-right font-mono text-xs"
                              value={overriddenValue ?? String(liveMetrics.amount)}
                              onChange={(e) => onUpdateDraft((d) => ({
                                ...d,
                                components: { ...d.components, [item.code]: e.target.value },
                              }))}
                            />
                          ) : (
                            <>{isNeg ? '-' : ''}{fmtCurrency(liveMetrics.amount)}</>
                          )}
                        </td>
                      </tr>
                    )
                  })}
                  {canEdit && Object.entries(draft.components)
                    .filter(([code]) => !record.items?.some((item) => item.code === code))
                    .map(([code, value]) => {
                      const std = STANDARD_COMPONENTS.find((c) => c.code === code)
                      return (
                        <tr key={`pending-${code}`} className="bg-amber-500/5">
                          <td className="px-5 py-3 font-medium">{std?.label ?? code}</td>
                          <td className="px-5 py-3">
                            <Badge variant="outline" className="text-[10px]">{t('payroll.detail.pendingRecalculation')}</Badge>
                          </td>
                          <td className="px-5 py-3 text-right text-muted-foreground">—</td>
                          <td className="px-5 py-3 text-right text-muted-foreground">—</td>
                          <td className="px-5 py-3 text-right text-muted-foreground">—</td>
                          <td className="px-5 py-3 text-right">
                            <div className="flex items-center justify-end gap-1.5">
                              <Input
                                type="number"
                                min="0"
                                step="0.01"
                                className="h-8 w-32 text-right font-mono text-xs"
                                value={value}
                                onChange={(e) => onUpdateDraft((d) => ({
                                  ...d,
                                  components: { ...d.components, [code]: e.target.value },
                                }))}
                              />
                              <Button
                                type="button"
                                variant="ghost"
                                size="icon-sm"
                                onClick={() => onUpdateDraft((d) => {
                                  const next = { ...d.components }
                                  delete next[code]
                                  return { ...d, components: next }
                                })}
                              >
                                <Trash2 className="h-3.5 w-3.5 text-destructive" />
                              </Button>
                            </div>
                          </td>
                        </tr>
                      )
                    })}
                  {canEdit && draft.extra_items.map((extra, idx) => (
                    <tr key={`extra-${idx}`} className="bg-amber-500/5">
                      <td className="px-5 py-3 font-medium">{extra.name}</td>
                      <td className="px-5 py-3">
                        <span className={`text-xs font-medium ${extra.type === 'deduction' ? 'text-destructive' : 'text-emerald-600'}`}>
                          {extra.type === 'deduction' ? t('payroll.detail.deduction') : t('payroll.detail.earning')}
                        </span>
                      </td>
                      <td className="px-5 py-3 text-right text-muted-foreground">—</td>
                      <td className="px-5 py-3 text-right text-muted-foreground">—</td>
                      <td className="px-5 py-3 text-right text-muted-foreground">—</td>
                      <td className="px-5 py-3 text-right">
                        <div className="flex items-center justify-end gap-1.5">
                          <Input
                            type="number"
                            min="0"
                            step="0.01"
                            className="h-8 w-32 text-right font-mono text-xs"
                            value={extra.amount}
                            onChange={(e) => onUpdateDraft((d) => ({
                              ...d,
                              extra_items: d.extra_items.map((it, i) => (i === idx ? { ...it, amount: e.target.value } : it)),
                            }))}
                          />
                          <Button
                            type="button"
                            variant="ghost"
                            size="icon-sm"
                            onClick={() => onUpdateDraft((d) => ({
                              ...d,
                              extra_items: d.extra_items.filter((_, i) => i !== idx),
                            }))}
                          >
                            <Trash2 className="h-3.5 w-3.5 text-destructive" />
                          </Button>
                        </div>
                      </td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
          )}

          {canEdit && (
            <div className="border-t border-border bg-muted/20 p-4 space-y-4">
              {/* Bloco 1: Componente padrão */}
              {(canEditAllowances || canEditDeductions) && (
                <div className="rounded-lg border border-border bg-card p-3.5 space-y-2.5">
                  <div>
                    <p className="text-xs font-semibold text-foreground">{t('payroll.detail.addStandardComponentTitle')}</p>
                    <p className="text-[11px] text-muted-foreground">{t('payroll.detail.addStandardComponentHint')}</p>
                  </div>
                  <div className="flex flex-wrap sm:flex-nowrap items-end gap-2">
                    <div className="flex-1 min-w-[180px] space-y-1">
                      <Label className="text-xs">{t('payroll.detail.selectAllowanceToAdd')}</Label>
                      <Select value={selectedStdCode} onValueChange={setSelectedStdCode}>
                        <SelectTrigger className="h-8 text-xs"><SelectValue placeholder={t('payroll.detail.selectAllowanceToAdd')} /></SelectTrigger>
                        <SelectContent>
                          {STANDARD_COMPONENTS.filter((c) => {
                            if (record.items?.some((item) => item.code === c.code)) return false
                            if (c.code === 'absence' || c.code === 'lateness') return canEditDeductions
                            if (c.code === 'base_salary') return canEditBaseSalary
                            return canEditAllowances
                          }).map((c) => (
                            <SelectItem key={c.code} value={c.code}>{c.label}</SelectItem>
                          ))}
                        </SelectContent>
                      </Select>
                    </div>
                    <div className="w-36 space-y-1">
                      <Label className="text-xs">{t('payroll.detail.extraItemAmount')}</Label>
                      <Input
                        type="number"
                        min="0"
                        step="0.01"
                        placeholder="0.00"
                        className="h-8 font-mono text-xs"
                        value={selectedStdAmount}
                        onChange={(e) => setSelectedStdAmount(e.target.value)}
                      />
                    </div>
                    <Button
                      type="button"
                      size="sm"
                      variant="outline"
                      className="h-8 shrink-0"
                      onClick={() => {
                        const val = Number(selectedStdAmount)
                        if (!selectedStdCode || selectedStdAmount.trim() === '' || !Number.isFinite(val) || val < 0) {
                          toast.error(t('payroll.detail.standardComponentValidation'))
                          return
                        }
                        onUpdateDraft((d) => ({
                          ...d,
                          components: { ...d.components, [selectedStdCode]: selectedStdAmount },
                        }))
                        setSelectedStdCode('')
                        setSelectedStdAmount('')
                      }}
                    >
                      <Plus className="mr-1 h-3.5 w-3.5" />
                      {t('settingsPage.add')}
                    </Button>
                  </div>
                </div>
              )}

              {/* Bloco 2: Item avulso personalizado */}
              <div className="rounded-lg border border-border bg-card p-3.5 space-y-2.5">
                <div>
                  <p className="text-xs font-semibold text-foreground">{t('payroll.detail.addCustomItemTitle')}</p>
                  <p className="text-[11px] text-muted-foreground">{t('payroll.detail.addCustomItemHint')}</p>
                </div>
                <div className="flex flex-wrap sm:flex-nowrap items-end gap-2">
                  <div className="flex-1 min-w-[180px] space-y-1">
                    <Label className="text-xs">{t('payroll.detail.extraItemName')}</Label>
                    <Input
                      className="h-8 text-xs"
                      value={extraName}
                      onChange={(e) => setExtraName(e.target.value)}
                      placeholder={t('payroll.detail.extraItemName')}
                    />
                  </div>
                  <div className="w-36 space-y-1">
                    <Label className="text-xs">{t('payroll.detail.extraItemType')}</Label>
                    <Select value={extraType} onValueChange={(v) => setExtraType(v as 'earning' | 'deduction')}>
                      <SelectTrigger className="h-8 text-xs"><SelectValue /></SelectTrigger>
                      <SelectContent>
                        {canEditAllowances && <SelectItem value="earning">{t('payroll.detail.earning')}</SelectItem>}
                        {canEditDeductions && <SelectItem value="deduction">{t('payroll.detail.deduction')}</SelectItem>}
                      </SelectContent>
                    </Select>
                  </div>
                  <div className="w-36 space-y-1">
                    <Label className="text-xs">{t('payroll.detail.extraItemAmount')}</Label>
                    <Input
                      type="number"
                      min="0"
                      step="0.01"
                      className="h-8 font-mono text-xs"
                      value={extraAmount}
                      onChange={(e) => setExtraAmount(e.target.value)}
                      placeholder="0.00"
                    />
                  </div>
                  <Button
                    type="button"
                    size="sm"
                    variant="secondary"
                    className="h-8 shrink-0"
                    onClick={() => {
                      const val = Number(extraAmount)
                      if (!extraName.trim() || extraAmount.trim() === '' || !Number.isFinite(val) || val <= 0) {
                        toast.error(t('payroll.detail.customItemValidation'))
                        return
                      }
                      onUpdateDraft((d) => ({
                        ...d,
                        extra_items: [...d.extra_items, { name: extraName.trim(), type: extraType, amount: extraAmount }],
                      }))
                      setExtraName('')
                      setExtraAmount('')
                    }}
                  >
                    <Plus className="mr-1 h-3.5 w-3.5" />
                    {t('settingsPage.add')}
                  </Button>
                </div>
              </div>
            </div>
          )}
        </CardContent>
      </Card>

      {/* Employer cost breakdown */}
      {canViewEmployerCost && (record.employer_inss != null || record.employer_cost != null) && (
        <Card>
          <CardHeader className="pb-3 pt-5 px-5">
            <CardTitle className="text-sm font-semibold">{t('payroll.detail.employerCharges')}</CardTitle>
          </CardHeader>
          <CardContent className="px-5 pb-5">
            <div className="grid gap-2 sm:grid-cols-3">
              <div className="rounded-lg bg-muted/50 p-3">
                <p className="text-xs text-muted-foreground">{t('payroll.detail.salaryGross')}</p>
                <p className="text-sm font-semibold font-mono">{fmtCurrency(record.gross_salary)}</p>
              </div>
              <div className="rounded-lg bg-blue-500/5 border border-blue-500/20 p-3">
                <p className="text-xs text-muted-foreground">{employerInssLabel}</p>
                <p className="text-sm font-semibold font-mono text-blue-700">{fmtCurrency(employerInss)}</p>
              </div>
              <div className="rounded-lg bg-amber-500/5 border border-amber-500/20 p-3">
                <p className="text-xs text-muted-foreground">{t('payroll.detail.totalCost')}</p>
                <p className="text-sm font-semibold font-mono text-amber-700">{fmtCurrency(record.employer_cost)}</p>
              </div>
            </div>
          </CardContent>
        </Card>
      )}

      {/* Snapshot info */}
      {record.engine_version && (
        <p className="text-xs text-muted-foreground text-right">
          {t('payroll.detail.engineVersion', {
            version: record.engine_version,
            defaultValue: `Motor salarial v${record.engine_version}`,
          })}
          {record.snapshot && typeof record.snapshot === 'object' && (record.snapshot as any).calculated_at
            ? ` · ${t('payroll.detail.calculatedAt', {
              date: (record.snapshot as any).calculated_at,
              defaultValue: `Calculado em ${(record.snapshot as any).calculated_at}`,
            })}`
            : ''}
        </p>
      )}
    </div>
  )
}

function MiniKpi({
  label,
  value,
  highlight,
  danger,
  success,
}: {
  label: string
  value: string
  highlight?: boolean
  danger?: boolean
  success?: boolean
}) {
  return (
    <div className={`rounded-lg border p-3 ${highlight ? 'border-primary/30 bg-primary/5' : danger ? 'border-destructive/20 bg-destructive/5' : success ? 'border-emerald-500/20 bg-emerald-500/5' : 'border-border bg-muted/40'}`}>
      <p className="text-xs text-muted-foreground font-medium">{label}</p>
      <p className={`text-sm font-semibold font-mono mt-0.5 ${highlight ? 'text-primary' : danger ? 'text-destructive' : success ? 'text-emerald-700' : 'text-foreground'}`}>
        {value}
      </p>
    </div>
  )
}

// ─── Tab: Validações ─────────────────────────────────────────────────────────

function ValidationsTab({
  report,
  blockingErrors,
  warnings,
  allClean,
  warningsAck,
  onWarningsAckChange,
  canSubmit,
  submitDisabledReason,
  isSubmitting,
  onSubmit,
  isValidating,
  onRevalidate,
  showSubmit,
}: {
  report?: PayrollValidationReport
  blockingErrors: PayrollRecord[]
  warnings: PayrollRecord[]
  allClean: boolean
  warningsAck: boolean
  onWarningsAckChange: (v: boolean) => void
  canSubmit: boolean
  submitDisabledReason?: string
  isSubmitting: boolean
  onSubmit: () => void
  isValidating: boolean
  onRevalidate: () => void
  showSubmit: boolean
}) {
  const { t } = useTranslation()
  const hasLiveReport = report !== undefined
  const periodErrors = report?.errors ?? []
  const periodWarnings = report?.warnings ?? []
  const displayBlockingCount = hasLiveReport ? report.blocking_count : blockingErrors.length
  const displayWarningCount = hasLiveReport ? report.warning_count : warnings.length
  const hasBlocking = displayBlockingCount > 0
  const hasWarnings = displayWarningCount > 0
  const trulyClean = allClean && !hasBlocking && !hasWarnings

  return (
    <div className="space-y-4">
      <div className="flex items-center justify-end">
        <Button type="button" size="sm" variant="outline" onClick={onRevalidate} disabled={isValidating}>
          <RefreshCw className={`mr-1.5 h-3.5 w-3.5 ${isValidating ? 'animate-spin' : ''}`} />
          {t('payroll.detail.validation.revalidate', { defaultValue: 'Revalidar' })}
        </Button>
      </div>

      {showSubmit && (
        <Card className="border-border/80">
          <CardContent className="px-5 py-4 flex flex-col sm:flex-row sm:items-center justify-between gap-3">
            <div className="text-sm text-muted-foreground">
              {hasBlocking ? (
                <span className="text-destructive font-medium">
                  {t('payroll.detail.validation.blocking')}
                </span>
              ) : hasWarnings ? (
                <span>
                  {t('payroll.detail.validation.warnings')}{' '}
                  {warningsAck ? t('payroll.detail.validation.confirmed') : t('payroll.detail.validation.confirmWarnings')}
                </span>
              ) : (
                <span>{t('payroll.detail.validation.ready')}</span>
              )}
            </div>
            <div className="flex items-center gap-3">
              {hasWarnings && !hasBlocking && (
                <label className="flex items-center gap-2 text-sm cursor-pointer select-none">
                  <Checkbox
                    checked={warningsAck}
                    onCheckedChange={(v) => onWarningsAckChange(v === true)}
                  />
                  {t('payroll.detail.validation.acknowledge')}
                </label>
              )}
              <Button
                size="sm"
                onClick={onSubmit}
                disabled={!canSubmit || isSubmitting}
                title={submitDisabledReason}
              >
                {isSubmitting
                  ? <Loader2 className="mr-1.5 h-3.5 w-3.5 animate-spin" />
                  : <Send className="mr-1.5 h-3.5 w-3.5" />}
                {t('payroll.detail.submit')}
              </Button>
            </div>
          </CardContent>
        </Card>
      )}

      {trulyClean && (
        <Card>
          <CardContent className="py-16 text-center">
            <CheckCircle2 className="mx-auto h-10 w-10 text-emerald-500 mb-3" />
            <p className="font-semibold text-foreground">{t('payroll.detail.validation.cleanTitle')}</p>
            <p className="text-sm text-muted-foreground mt-1">{t('payroll.detail.validation.cleanDescription')}</p>
          </CardContent>
        </Card>
      )}

      {(hasBlocking || periodErrors.length > 0) && (
        <Card className="border-destructive/30">
          <CardHeader className="pb-3 pt-5 px-5">
            <CardTitle className="text-sm font-semibold flex items-center gap-2 text-destructive">
              <XCircle className="h-4 w-4" />
              {t('payroll.detail.validation.blockingTitle')} ({displayBlockingCount})
            </CardTitle>
          </CardHeader>
          <CardContent className="px-5 pb-5 space-y-3">
            {hasLiveReport ? periodErrors.map((e, i) => {
              const action = getValidationIssueAction(e)
              return (
                <div key={`period-err-${i}`} className="flex items-start justify-between gap-3 rounded-lg bg-destructive/5 border border-destructive/20 p-3">
                  <div className="flex items-start gap-3 min-w-0">
                    <XCircle className="h-4 w-4 text-destructive mt-0.5 shrink-0" />
                    <div className="min-w-0">
                      <p className="text-sm font-medium text-destructive">
                        {e.employee_name ?? t('payroll.detail.validation.period')}
                      </p>
                      <p className="text-xs text-muted-foreground whitespace-pre-line">
                        {formatValidationIssueMessage(t, e)}
                      </p>
                    </div>
                  </div>
                  {action && (
                    <Button size="sm" variant="outline" className="shrink-0 h-7 text-xs" asChild>
                      <Link to={action.to}>
                        <ExternalLink className="mr-1 h-3 w-3" />
                        {t(action.labelKey, { defaultValue: action.defaultLabel })}
                      </Link>
                    </Button>
                  )}
                </div>
              )
            }) : blockingErrors.map((r) =>
              r.validation_errors
                ?.filter((e) => e.severity === 'error' || e.severity === 'blocking')
                .map((e, i) => (
                  <div key={`${r.id}-${i}`} className="flex items-start gap-3 rounded-lg bg-destructive/5 border border-destructive/20 p-3">
                    <XCircle className="h-4 w-4 text-destructive mt-0.5 shrink-0" />
                    <div>
                      <p className="text-sm font-medium text-destructive">
                        {r.employee?.full_name ?? `${t('payroll.detail.employee')} #${r.employee_id}`}
                      </p>
                      <p className="text-xs text-muted-foreground whitespace-pre-line">
                        {formatValidationIssueMessage(t, e, r.employee?.full_name)}
                      </p>
                    </div>
                  </div>
                )),
            )}
          </CardContent>
        </Card>
      )}

      {(hasWarnings || periodWarnings.length > 0) && (
        <Card className="border-amber-500/30">
          <CardHeader className="pb-3 pt-5 px-5">
            <CardTitle className="text-sm font-semibold flex items-center gap-2 text-amber-700">
              <AlertCircle className="h-4 w-4" />
              {t('payroll.detail.validation.warningsTitle')} ({displayWarningCount})
            </CardTitle>
          </CardHeader>
          <CardContent className="px-5 pb-5 space-y-3">
            {hasLiveReport ? periodWarnings.map((e, i) => {
              const action = getValidationIssueAction(e)
              return (
                <div key={`period-warn-${i}`} className="flex items-start justify-between gap-3 rounded-lg bg-amber-500/5 border border-amber-500/20 p-3">
                  <div className="flex items-start gap-3 min-w-0">
                    <Info className="h-4 w-4 text-amber-600 mt-0.5 shrink-0" />
                    <div className="min-w-0">
                      <p className="text-sm font-medium text-amber-700">
                        {e.employee_name ?? t('payroll.detail.validation.period')}
                      </p>
                      <p className="text-xs text-muted-foreground whitespace-pre-line">
                        {formatValidationIssueMessage(t, e)}
                      </p>
                    </div>
                  </div>
                  {action && (
                    <Button size="sm" variant="outline" className="shrink-0 h-7 text-xs" asChild>
                      <Link to={action.to}>
                        <ExternalLink className="mr-1 h-3 w-3" />
                        {t(action.labelKey, { defaultValue: action.defaultLabel })}
                      </Link>
                    </Button>
                  )}
                </div>
              )
            }) : warnings.map((r) =>
              r.validation_errors
                ?.filter((e) => e.severity !== 'error' && e.severity !== 'blocking')
                .map((e, i) => (
                  <div key={`${r.id}-${i}`} className="flex items-start gap-3 rounded-lg bg-amber-500/5 border border-amber-500/20 p-3">
                    <Info className="h-4 w-4 text-amber-600 mt-0.5 shrink-0" />
                    <div>
                      <p className="text-sm font-medium text-amber-700">
                        {r.employee?.full_name ?? `${t('payroll.detail.employee')} #${r.employee_id}`}
                      </p>
                      <p className="text-xs text-muted-foreground whitespace-pre-line">
                        {formatValidationIssueMessage(t, e, r.employee?.full_name)}
                      </p>
                    </div>
                  </div>
                )),
            )}
          </CardContent>
        </Card>
      )}
    </div>
  )
}

// ─── Tab: Histórico ──────────────────────────────────────────────────────────

function HistoryTab({ events, locale }: { events: PayrollPeriodEvent[]; locale: string }) {
  const { t } = useTranslation()
  if (events.length === 0) {
    return (
      <Card>
        <CardContent className="py-16 text-center">
          <History className="mx-auto h-10 w-10 text-muted-foreground/40 mb-3" />
          <p className="font-semibold text-foreground">{t('payroll.detail.history.emptyTitle')}</p>
          <p className="text-sm text-muted-foreground mt-1">{t('payroll.detail.history.emptyDescription')}</p>
        </CardContent>
      </Card>
    )
  }

  return (
    <Card>
      <CardContent className="p-0">
        <ul className="divide-y divide-border">
          {events.map((ev) => (
            <li key={ev.id} className="px-5 py-4 flex items-start gap-4">
              <Badge variant="outline" className={`shrink-0 text-xs ${eventColor[ev.event_type] ?? 'bg-muted text-muted-foreground border-border'}`}>
                {t(`payroll.events.${ev.event_type}`, { defaultValue: eventLabel[ev.event_type] ?? ev.event_type })}
              </Badge>
              <div className="min-w-0 flex-1">
                <p className="text-sm text-foreground">{eventLabel[ev.event_type] ? t(`payroll.events.${ev.event_type}`, { defaultValue: eventLabel[ev.event_type] }) : ev.notes ?? ev.event_type}</p>
                <p className="mt-0.5 text-xs text-muted-foreground">
                  {ev.actor?.name ? `${t('payroll.detail.history.by')} ${ev.actor.name} · ` : ''}
                  {formatDate(ev.created_at, locale)}
                </p>
              </div>
            </li>
          ))}
        </ul>
      </CardContent>
    </Card>
  )
}
