import { useEffect, useState, type ChangeEvent } from 'react'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { useTranslation } from 'react-i18next'
import {
  CheckCircle2,
  Circle,
  Download,
  Eye,
  FileCheck2,
  Loader2,
  Plus,
  Save,
  Sparkles,
  Trash2,
  Upload,
  X,
} from 'lucide-react'
import { toast } from 'sonner'
import { api, getApiErrorMessage } from '@/lib/api'
import { compressImageIfNeeded } from '@/lib/file-upload'
import { Badge } from '@/components/ui/badge'
import { Button } from '@/components/ui/button'
import {
  Dialog,
  DialogContent,
  DialogDescription,
  DialogHeader,
  DialogTitle,
} from '@/components/ui/dialog'
import { Input } from '@/components/ui/input'
import { Label } from '@/components/ui/label'
import { Textarea } from '@/components/ui/textarea'
import type {
  PayrollPeriodReport,
  PayrollPeriodReportDocument,
  PayrollPeriodReportDocumentType,
} from '@/types'

type SystemAttachableType = 'payroll_sheet' | 'payslips_summary_pdf' | 'attendance_report'

interface StandardDocDefinition {
  type: Exclude<PayrollPeriodReportDocumentType, 'other' | 'complete_report'>
  labelKey: string
  defaultLabel: string
  mandatory?: boolean
  systemAttachType?: SystemAttachableType
}

const STANDARD_DOC_DEFINITIONS: StandardDocDefinition[] = [
  {
    type: 'inss_guide',
    labelKey: 'payrollReport.types.inss_guide',
    defaultLabel: 'Guia de Pagamento INSS',
    mandatory: true,
  },
  {
    type: 'inss_payment_proof',
    labelKey: 'payrollReport.types.inss_payment_proof',
    defaultLabel: 'Comprovativo de Pagamento do INSS',
    mandatory: true,
  },
  {
    type: 'payslips_summary_pdf',
    labelKey: 'payrollReport.types.payslips_summary_pdf',
    defaultLabel: 'PDF Resumo de Todos os Recibos',
    mandatory: true,
    systemAttachType: 'payslips_summary_pdf',
  },
  {
    type: 'payroll_sheet',
    labelKey: 'payrollReport.types.payroll_sheet',
    defaultLabel: 'Folha de Salário',
    mandatory: true,
    systemAttachType: 'payroll_sheet',
  },
  {
    type: 'irt_guide',
    labelKey: 'payrollReport.types.irt_guide',
    defaultLabel: 'Guia IRT',
  },
  {
    type: 'irt_payment_proof',
    labelKey: 'payrollReport.types.irt_payment_proof',
    defaultLabel: 'Comprovativo de Pagamento IRT',
  },
  {
    type: 'bank_transfer_proof',
    labelKey: 'payrollReport.types.bank_transfer_proof',
    defaultLabel: 'Comprovativo de Transferência Bancária',
  },
  {
    type: 'attendance_report',
    labelKey: 'payrollReport.types.attendance_report',
    defaultLabel: 'Relatório de Assiduidade',
    systemAttachType: 'attendance_report',
  },
]

type FlagSelectValue = '0' | '1' | 'not_needed'

interface OtherDraftRow {
  uid: string
  title: string
  sent: FlagSelectValue
  paid: FlagSelectValue
  file: File | null
}

function boolToSelect(v: boolean): '1' | '0' {
  return v ? '1' : '0'
}

function toFlagChoice(v: boolean, notNeeded?: boolean): FlagSelectValue {
  if (notNeeded) return 'not_needed'
  return v ? '1' : '0'
}

export function PayrollPeriodReportDialog({
  periodId,
  periodName,
  open,
  onOpenChange,
  onSaved,
}: {
  periodId: number | null
  periodName?: string
  open: boolean
  onOpenChange: (open: boolean) => void
  onSaved?: () => void
}) {
  const { t } = useTranslation()

  const { data, isLoading, dataUpdatedAt, refetch } = useQuery({
    queryKey: ['payroll-period-report', periodId],
    queryFn: () => api.get<PayrollPeriodReport>(`payroll/periods/${periodId}/report`),
    enabled: open && periodId != null,
    staleTime: 0,
    refetchOnMount: 'always',
  })

  const isHistorical = Boolean(data?.is_external) || (data != null && (data.records_count ?? 1) === 0)

  return (
    <Dialog open={open} onOpenChange={onOpenChange}>
      <DialogContent className="max-h-[92vh] overflow-y-auto sm:max-w-4xl">
        <DialogHeader>
          <DialogTitle className="flex items-center gap-2">
            <FileCheck2 className="h-5 w-5 text-primary" />
            {isHistorical
              ? t('payrollReport.historicalSingleTitle', { defaultValue: 'Relatório Completo da Folha Histórica' })
              : t('payrollReport.dialogTitle', { defaultValue: 'Relatório de Conformidade & Documentos da Folha' })}
            {periodName ? ` — ${periodName}` : ''}
          </DialogTitle>
          <DialogDescription>
            {isHistorical
              ? t('payrollReport.historicalSingleBanner', {
                  defaultValue:
                    'Folha passada (sem processamento no sistema): carregue apenas o relatório completo que já possui, marque os itens que o compõem e defina o estado.',
                })
              : t('payrollReport.dialogDescription', {
                  defaultValue: 'Registe os documentos obrigatórios, anexe comprovativos e informe para cada item se foi enviado e/ou pago.',
                })}
          </DialogDescription>
        </DialogHeader>

        {isLoading || !data || periodId == null ? (
          <div className="flex justify-center py-10">
            <Loader2 className="h-5 w-5 animate-spin text-muted-foreground" />
          </div>
        ) : isHistorical ? (
          <HistoricalCompleteReportDialogBody
            key={`hist-${periodId}-${dataUpdatedAt}`}
            periodId={periodId}
            periodName={periodName}
            initialReport={data}
            onRefetch={() => {
              void refetch()
              onSaved?.()
            }}
          />
        ) : (
          <PayrollPeriodReportDialogBody
            key={`period-${periodId}`}
            periodId={periodId}
            initialReport={data}
            onRefetch={() => {
              void refetch()
              onSaved?.()
            }}
          />
        )}
      </DialogContent>
    </Dialog>
  )
}

function HistoricalCompleteReportDialogBody({
  periodId,
  periodName,
  initialReport,
  onRefetch,
}: {
  periodId: number
  periodName?: string
  initialReport: PayrollPeriodReport
  onRefetch: () => void
}) {
  const { t, i18n } = useTranslation()
  const qc = useQueryClient()

  const completeDocs = initialReport.documents.filter((d) => d.document_type === 'complete_report')
  const completeDoc = completeDocs.length > 0 ? completeDocs[completeDocs.length - 1] : null
  const legacyDocs = initialReport.documents.filter((d) => d.id !== completeDoc?.id)

  const [selectedFile, setSelectedFile] = useState<File | null>(null)
  const [includedItems, setIncludedItems] = useState<PayrollPeriodReportDocumentType[]>(() => {
    if (initialReport.included_items && initialReport.included_items.length > 0) {
      return initialReport.included_items
    }
    if (initialReport.id !== null) {
      const inferred: PayrollPeriodReportDocumentType[] = []
      if (initialReport.payroll_sheet_sent) inferred.push('payroll_sheet')
      if (initialReport.payslips_summary_sent) inferred.push('payslips_summary_pdf')
      if (initialReport.inss_guide_sent) inferred.push('inss_guide')
      if (initialReport.inss_payment_proof_sent || initialReport.inss_paid) inferred.push('inss_payment_proof')
      if (inferred.length > 0) return inferred
    }
    return ['payroll_sheet', 'payslips_summary_pdf', 'inss_guide', 'inss_payment_proof']
  })
  const [isSentChoice, setIsSentChoice] = useState<FlagSelectValue>(() => {
    const nn = initialReport.not_needed_flags
    if (nn?.complete_report?.sent || (nn?.inss_guide?.sent && nn?.inss_payment_proof?.sent && nn?.payslips_summary_pdf?.sent && nn?.payroll_sheet?.sent)) {
      return 'not_needed'
    }
    const val =
      completeDoc?.is_sent ??
      (initialReport.inss_guide_sent ||
        initialReport.inss_payment_proof_sent ||
        initialReport.payroll_sheet_sent ||
        initialReport.payslips_summary_sent ||
        initialReport.id === null)
    return val ? '1' : '0'
  })
  const [inssPaidChoice, setInssPaidChoice] = useState<FlagSelectValue>(() => {
    const nn = initialReport.not_needed_flags
    if (nn?.inss_payment_proof?.paid || nn?.complete_report?.paid) {
      return 'not_needed'
    }
    return initialReport.inss_paid || Boolean(completeDoc?.is_paid) ? '1' : '0'
  })
  const [isSummaryComplete, setIsSummaryComplete] = useState<boolean>(initialReport.is_summary_complete)
  const [title, setTitle] = useState<string>(initialReport.title ?? completeDoc?.title ?? '')
  const [notes, setNotes] = useState<string>(initialReport.notes ?? '')

  const buildHistoricalNotNeededFlags = () => {
    const flags: Record<string, { sent: boolean; paid: boolean }> = {}
    const sentNN = isSentChoice === 'not_needed'
    const paidNN = inssPaidChoice === 'not_needed'
    if (sentNN || paidNN) {
      flags.complete_report = { sent: sentNN, paid: paidNN }
      for (const item of STANDARD_DOC_DEFINITIONS) {
        const itemSentNN = sentNN
        const itemPaidNN = item.type === 'inss_payment_proof' ? paidNN : false
        if (itemSentNN || itemPaidNN) {
          flags[item.type] = { sent: itemSentNN, paid: itemPaidNN }
        }
      }
    }
    return flags
  }

  const invalidateAll = () => {
    qc.invalidateQueries({ queryKey: ['payroll-period-report', periodId] })
    qc.invalidateQueries({ queryKey: ['payroll-period', String(periodId)] })
    qc.invalidateQueries({ queryKey: ['payroll-periods'] })
    qc.invalidateQueries({ queryKey: ['superadmin'] })
    onRefetch()
  }

  const toggleItem = (type: PayrollPeriodReportDocumentType) => {
    setIncludedItems((prev) => (prev.includes(type) ? prev.filter((item) => item !== type) : [...prev, type]))
  }

  const uploadCompleteMutation = useMutation({
    mutationFn: async () => {
      if (!selectedFile) {
        throw new Error(t('payrollReport.fileRequired', { defaultValue: 'Selecione um ficheiro.' }))
      }
      const processed = await compressImageIfNeeded(selectedFile)
      const defaultTitle = periodName
        ? `${t('payrollReport.completeDocDefaultTitle', { defaultValue: 'Relatório Completo' })} — ${periodName}`
        : t('payrollReport.completeDocDefaultTitle', { defaultValue: 'Relatório Completo' })

      const fd = new FormData()
      fd.append('document_type', 'complete_report')
      fd.append('title', title.trim() || defaultTitle)
      fd.append('is_sent', isSentChoice === '1' ? '1' : '0')
      fd.append('is_paid', inssPaidChoice === '1' ? '1' : '0')
      fd.append('sent_not_needed', isSentChoice === 'not_needed' ? '1' : '0')
      fd.append('paid_not_needed', inssPaidChoice === 'not_needed' ? '1' : '0')
      fd.append('is_summary_complete', isSummaryComplete ? '1' : '0')
      if (notes.trim()) fd.append('notes', notes.trim())
      for (const item of includedItems) {
        fd.append('included_items[]', item)
      }
      const nnFlags = buildHistoricalNotNeededFlags()
      for (const [k, v] of Object.entries(nnFlags)) {
        fd.append(`not_needed_flags[${k}][sent]`, v.sent ? '1' : '0')
        fd.append(`not_needed_flags[${k}][paid]`, v.paid ? '1' : '0')
      }
      fd.append('file', processed)

      return api.upload(`payroll/periods/${periodId}/report/documents`, fd)
    },
    onSuccess: () => {
      setSelectedFile(null)
      toast.success(
        t('payrollReport.completeUploadedSuccess', {
          defaultValue: 'Relatório completo enviado e guardado com sucesso.',
        }),
      )
      invalidateAll()
    },
    onError: (e) =>
      toast.error(
        getApiErrorMessage(e, t('payrollReport.docUploadError', { defaultValue: 'Erro ao subir documento.' })),
      ),
  })

  const saveStatesMutation = useMutation({
    mutationFn: () => {
      const isSentBool = isSentChoice === '1'
      const inssPaidBool = inssPaidChoice === '1'
      return api.put<PayrollPeriodReport>(`payroll/periods/${periodId}/report`, {
        title: title.trim() || null,
        notes: notes.trim() || null,
        inss_guide_sent: isSentBool && includedItems.includes('inss_guide'),
        inss_payment_proof_sent: isSentBool && includedItems.includes('inss_payment_proof'),
        inss_paid: inssPaidBool,
        payslips_summary_sent: isSentBool && includedItems.includes('payslips_summary_pdf'),
        payroll_sheet_sent: isSentBool && includedItems.includes('payroll_sheet'),
        is_summary_complete: isSummaryComplete,
        is_sent: isSentBool,
        included_items: includedItems,
        not_needed_flags: buildHistoricalNotNeededFlags(),
      })
    },
    onSuccess: () => {
      toast.success(t('payrollReport.savedSuccess', { defaultValue: 'Estados do relatório guardados com sucesso.' }))
      invalidateAll()
    },
    onError: (e) =>
      toast.error(getApiErrorMessage(e, t('payrollReport.saveError', { defaultValue: 'Erro ao guardar relatório.' }))),
  })

  const deleteDocMutation = useMutation({
    mutationFn: (docId: number) => api.delete(`payroll/periods/${periodId}/report/documents/${docId}`),
    onSuccess: () => {
      toast.success(t('payrollReport.docDeleted', { defaultValue: 'Documento removido do relatório.' }))
      invalidateAll()
    },
    onError: (e) => toast.error(getApiErrorMessage(e, t('common.error'))),
  })

  const handleViewDocument = async (doc: PayrollPeriodReportDocument) => {
    const previewTab = window.open('', '_blank')
    if (previewTab) {
      previewTab.document.write('<p style="font-family:sans-serif;padding:24px;">A abrir documento...</p>')
    }
    try {
      const blob = await api.fetchBlob(`payroll/periods/${periodId}/report/documents/${doc.id}/download`, {
        inline: 1,
      })
      const blobUrl = URL.createObjectURL(blob)
      if (previewTab && !previewTab.closed) {
        previewTab.location.href = blobUrl
      } else {
        window.open(blobUrl, '_blank')
      }
      window.setTimeout(() => URL.revokeObjectURL(blobUrl), 60_000)
    } catch (error) {
      if (previewTab && !previewTab.closed) previewTab.close()
      toast.error(
        getApiErrorMessage(
          error,
          t('payrollReport.viewError', { defaultValue: 'Não foi possível visualizar o documento.' }),
        ),
      )
    }
  }

  const isBusy = uploadCompleteMutation.isPending || saveStatesMutation.isPending || deleteDocMutation.isPending
  const allChecked = includedItems.length === STANDARD_DOC_DEFINITIONS.length

  return (
    <div className="space-y-4">
      <div className="flex flex-wrap items-center justify-between gap-2 rounded-md border border-blue-500/30 bg-blue-500/5 px-3 py-2 text-xs text-blue-700 dark:text-blue-300">
        <span>
          {t('payrollReport.historicalSingleBanner', {
            defaultValue:
              'Folha passada (sem processamento no sistema): carregue apenas o relatório completo que já possui, marque os itens que o compõem e defina o estado.',
          })}
        </span>
        <Badge variant={isSummaryComplete ? 'success' : 'warning'}>
          {isSummaryComplete
            ? t('payrollReport.summaryComplete', { defaultValue: 'Resumo: Concluído' })
            : t('payrollReport.summaryPending', { defaultValue: 'Resumo: Pendente' })}
        </Badge>
      </div>

      {/* 1. Ficheiro do Relatório Completo */}
      <div className="space-y-3 rounded-lg border bg-card p-4">
        <div className="flex flex-wrap items-center justify-between gap-2">
          <div className="flex items-center gap-2">
            {completeDoc ? (
              <CheckCircle2 className="h-4 w-4 shrink-0 text-emerald-600" />
            ) : (
              <Circle className="h-4 w-4 shrink-0 text-muted-foreground" />
            )}
            <Label className="text-xs font-semibold">
              {t('payrollReport.completeFileLabel', { defaultValue: 'Ficheiro do Relatório Completo' })}
            </Label>
          </div>
          <Badge variant={completeDoc ? 'success' : 'outline'} className="text-[10px]">
            {completeDoc
              ? t('payrollReport.attached', { defaultValue: 'Anexado' })
              : t('payrollReport.notAttached', { defaultValue: 'Por anexar' })}
          </Badge>
        </div>

        {completeDoc && (
          <div className="flex flex-wrap items-center justify-between gap-2 rounded-md border border-emerald-500/40 bg-emerald-500/5 px-3 py-2 text-xs">
            <div className="min-w-0 flex-1">
              <p className="truncate font-medium text-foreground">{completeDoc.file_name}</p>
              <p className="truncate text-[11px] text-muted-foreground">
                {completeDoc.created_at ? new Date(completeDoc.created_at).toLocaleString(i18n.language) : ''}
              </p>
            </div>
            <div className="flex items-center gap-1.5">
              <Button
                type="button"
                size="sm"
                variant="outline"
                className="h-7 px-2.5 text-xs"
                onClick={() => void handleViewDocument(completeDoc)}
              >
                <Eye className="mr-1 h-3.5 w-3.5" />
                {t('payrollReport.viewDocument', { defaultValue: 'Visualizar' })}
              </Button>
              <Button
                type="button"
                size="icon-sm"
                variant="outline"
                className="h-7 w-7"
                title={t('common.download', { defaultValue: 'Transferir' })}
                onClick={() =>
                  void api.downloadFile(
                    `payroll/periods/${periodId}/report/documents/${completeDoc.id}/download`,
                    completeDoc.file_name,
                  )
                }
              >
                <Download className="h-3.5 w-3.5" />
              </Button>
              <Button
                type="button"
                size="icon-sm"
                variant="ghost"
                className="h-7 w-7 text-destructive hover:text-destructive"
                title={t('common.delete', { defaultValue: 'Eliminar' })}
                disabled={isBusy}
                onClick={() => {
                  if (
                    window.confirm(
                      t('payrollReport.confirmDeleteDoc', { defaultValue: 'Remover este documento do relatório?' }),
                    )
                  ) {
                    deleteDocMutation.mutate(completeDoc.id)
                  }
                }}
              >
                <Trash2 className="h-3.5 w-3.5" />
              </Button>
            </div>
          </div>
        )}

        <div className="space-y-1">
          {completeDoc && (
            <Label className="text-[11px] text-muted-foreground">
              {t('payrollReport.replaceCompleteFile', {
                defaultValue: 'Substituir ficheiro do relatório completo (opcional)',
              })}
            </Label>
          )}
          <Input
            type="file"
            accept=".pdf,.png,.jpg,.jpeg,.webp,.doc,.docx,.xls,.xlsx,.csv,.ods"
            className="h-9 text-xs"
            onChange={(e: ChangeEvent<HTMLInputElement>) => setSelectedFile(e.target.files?.[0] ?? null)}
          />
        </div>
      </div>

      {/* 2. Composição do relatório (checkboxes apenas, sem uploads individuais) */}
      <div className="space-y-2.5 rounded-lg border bg-card p-4">
        <div className="flex items-center justify-between gap-2">
          <Label className="text-xs font-semibold">
            {t('payrollReport.compositionTitle', { defaultValue: 'O que compõe este relatório' })}
          </Label>
          <button
            type="button"
            className="text-xs text-primary hover:underline"
            onClick={() =>
              setIncludedItems(allChecked ? [] : STANDARD_DOC_DEFINITIONS.map((def) => def.type))
            }
          >
            {allChecked
              ? t('superAdminPage.clearCompanies', { defaultValue: 'Limpar' })
              : t('superAdminPage.selectAllCompanies', { defaultValue: 'Selecionar todas' })}
          </button>
        </div>

        <div className="grid gap-2 sm:grid-cols-2">
          {STANDARD_DOC_DEFINITIONS.map((def) => {
            const checked = includedItems.includes(def.type)
            return (
              <label
                key={def.type}
                className={`flex cursor-pointer items-center gap-2 rounded-md border px-3 py-2 text-xs transition-colors ${
                  checked ? 'border-primary/50 bg-primary/10 font-medium' : 'border-border/60 hover:bg-muted/40'
                }`}
              >
                <input
                  type="checkbox"
                  className="h-4 w-4 shrink-0 accent-primary"
                  checked={checked}
                  onChange={() => toggleItem(def.type)}
                />
                <span className="flex-1">{t(def.labelKey, { defaultValue: def.defaultLabel })}</span>
              </label>
            )
          })}
        </div>
      </div>

      {/* 3. Estado do relatório + Ação principal */}
      <div className="space-y-3 rounded-lg border bg-card p-4">
        <Label className="text-xs font-semibold">
          {t('payrollReport.statusSectionTitle', { defaultValue: 'Estado do relatório' })}
        </Label>

        <div className="grid gap-3 sm:grid-cols-3">
          <div className="space-y-1">
            <Label className="text-xs">{t('payrollReport.sentStateLabel', { defaultValue: 'Estado de envio' })}</Label>
            <select
              className="h-9 w-full rounded-md border border-input bg-background px-2.5 text-xs"
              value={isSentChoice}
              onChange={(e) => setIsSentChoice(e.target.value as FlagSelectValue)}
            >
              <option value="0">{t('payrollReport.notSent', { defaultValue: 'Não enviado' })}</option>
              <option value="1">{t('payrollReport.sent', { defaultValue: 'Enviado' })}</option>
              <option value="not_needed">{t('payrollReport.notNeeded', { defaultValue: 'Não precisa' })}</option>
            </select>
          </div>

          <div className="space-y-1">
            <Label className="text-xs">{t('payrollReport.inssPaidLabel', { defaultValue: 'INSS Pago?' })}</Label>
            <select
              className="h-9 w-full rounded-md border border-input bg-background px-2.5 text-xs"
              value={inssPaidChoice}
              onChange={(e) => setInssPaidChoice(e.target.value as FlagSelectValue)}
            >
              <option value="0">{t('payrollReport.notPaid', { defaultValue: 'Não pago' })}</option>
              <option value="1">{t('payrollReport.paid', { defaultValue: 'Pago' })}</option>
              <option value="not_needed">{t('payrollReport.notNeeded', { defaultValue: 'Não precisa' })}</option>
            </select>
          </div>

          <div className="space-y-1">
            <Label className="text-xs">
              {t('payrollReport.summarySituationLabel', { defaultValue: 'Situação do resumo (concluído?)' })}
            </Label>
            <select
              className="h-9 w-full rounded-md border border-input bg-background px-2.5 text-xs font-medium"
              value={boolToSelect(isSummaryComplete)}
              onChange={(e) => setIsSummaryComplete(e.target.value === '1')}
            >
              <option value="0">{t('payrollReport.booleanNoPending', { defaultValue: 'Não — Pendente / Incompleto' })}</option>
              <option value="1">{t('payrollReport.booleanYesComplete', { defaultValue: 'Sim — Concluído / Verificado' })}</option>
            </select>
          </div>

          <div className="space-y-1 sm:col-span-3">
            <Label className="text-xs">
              {t('payrollReport.reportTitleLabel', { defaultValue: 'Título / Referência do relatório (opcional)' })}
            </Label>
            <Input
              value={title}
              onChange={(e) => setTitle(e.target.value)}
              placeholder={t('payrollReport.reportTitlePlaceholder', { defaultValue: 'Ex: Fecho mensal INSS/IRT' })}
              className="h-9 text-xs"
            />
          </div>

          <div className="space-y-1 sm:col-span-3">
            <Label className="text-xs">{t('common.notes', { defaultValue: 'Observações' })}</Label>
            <Textarea
              rows={2}
              value={notes}
              onChange={(e) => setNotes(e.target.value)}
              placeholder={t('payrollReport.notesPlaceholder', { defaultValue: 'Notas sobre envio das guias ou pagamento...' })}
              className="text-xs"
            />
          </div>
        </div>

        <div className="flex justify-end gap-2 pt-1">
          {selectedFile ? (
            <Button
              type="button"
              size="sm"
              disabled={isBusy}
              onClick={() => uploadCompleteMutation.mutate()}
            >
              {uploadCompleteMutation.isPending ? (
                <Loader2 className="mr-1.5 h-3.5 w-3.5 animate-spin" />
              ) : (
                <Upload className="mr-1.5 h-3.5 w-3.5" />
              )}
              {t('payrollReport.uploadAndSaveComplete', { defaultValue: 'Enviar e Guardar Relatório Completo' })}
            </Button>
          ) : (
            <Button
              type="button"
              size="sm"
              disabled={isBusy}
              onClick={() => saveStatesMutation.mutate()}
            >
              {saveStatesMutation.isPending ? (
                <Loader2 className="mr-1.5 h-3.5 w-3.5 animate-spin" />
              ) : (
                <Save className="mr-1.5 h-3.5 w-3.5" />
              )}
              {t('payrollReport.saveCompleteStates', { defaultValue: 'Guardar Composição e Estados' })}
            </Button>
          )}
        </div>
      </div>

      {/* Outros ficheiros já anexados anteriormente (caso existam) */}
      {legacyDocs.length > 0 && (
        <div className="space-y-2 rounded-lg border bg-muted/20 p-3">
          <Label className="text-xs font-medium text-muted-foreground">
            {t('payrollReport.otherAttachedDocs', { defaultValue: 'Outros ficheiros já anexados' })} ({legacyDocs.length})
          </Label>
          <div className="space-y-1.5">
            {legacyDocs.map((doc) => (
              <div
                key={doc.id}
                className="flex flex-wrap items-center justify-between gap-2 rounded-md border border-border/60 bg-background px-2.5 py-1.5 text-xs"
              >
                <div className="min-w-0 flex-1">
                  <p className="truncate font-medium">{doc.title}</p>
                  <p className="truncate text-[11px] text-muted-foreground">{doc.file_name}</p>
                </div>
                <div className="flex items-center gap-1">
                  <Button
                    type="button"
                    size="sm"
                    variant="outline"
                    className="h-7 px-2 text-xs"
                    onClick={() => void handleViewDocument(doc)}
                  >
                    <Eye className="mr-1 h-3 w-3" />
                    {t('payrollReport.viewDocument', { defaultValue: 'Visualizar' })}
                  </Button>
                  <Button
                    type="button"
                    size="icon-sm"
                    variant="outline"
                    className="h-7 w-7"
                    title={t('common.download', { defaultValue: 'Transferir' })}
                    onClick={() =>
                      void api.downloadFile(
                        `payroll/periods/${periodId}/report/documents/${doc.id}/download`,
                        doc.file_name,
                      )
                    }
                  >
                    <Download className="h-3.5 w-3.5" />
                  </Button>
                  <Button
                    type="button"
                    size="icon-sm"
                    variant="ghost"
                    className="h-7 w-7 text-destructive hover:text-destructive"
                    title={t('common.delete', { defaultValue: 'Eliminar' })}
                    disabled={isBusy}
                    onClick={() => {
                      if (
                        window.confirm(
                          t('payrollReport.confirmDeleteDoc', { defaultValue: 'Remover este documento do relatório?' }),
                        )
                      ) {
                        deleteDocMutation.mutate(doc.id)
                      }
                    }}
                  >
                    <Trash2 className="h-3.5 w-3.5" />
                  </Button>
                </div>
              </div>
            ))}
          </div>
        </div>
      )}
    </div>
  )
}

function buildInitialRowStates(
  report: PayrollPeriodReport,
): Record<string, { sent: FlagSelectValue; paid: FlagSelectValue }> {
  const docsByType = new Map<PayrollPeriodReportDocumentType, PayrollPeriodReportDocument[]>()
  for (const doc of report.documents) {
    const list = docsByType.get(doc.document_type) ?? []
    list.push(doc)
    docsByType.set(doc.document_type, list)
  }
  const latestOf = (type: PayrollPeriodReportDocumentType): PayrollPeriodReportDocument | null => {
    const list = docsByType.get(type)
    return list && list.length > 0 ? list[list.length - 1] : null
  }
  const nn = report.not_needed_flags ?? {}

  return {
    inss_guide: {
      sent: toFlagChoice(report.inss_guide_sent || Boolean(latestOf('inss_guide')?.is_sent), nn.inss_guide?.sent),
      paid: toFlagChoice(Boolean(latestOf('inss_guide')?.is_paid), nn.inss_guide?.paid),
    },
    inss_payment_proof: {
      sent: toFlagChoice(
        report.inss_payment_proof_sent || Boolean(latestOf('inss_payment_proof')?.is_sent),
        nn.inss_payment_proof?.sent,
      ),
      paid: toFlagChoice(
        report.inss_paid || Boolean(latestOf('inss_payment_proof')?.is_paid),
        nn.inss_payment_proof?.paid,
      ),
    },
    payslips_summary_pdf: {
      sent: toFlagChoice(
        report.payslips_summary_sent || Boolean(latestOf('payslips_summary_pdf')?.is_sent),
        nn.payslips_summary_pdf?.sent,
      ),
      paid: toFlagChoice(Boolean(latestOf('payslips_summary_pdf')?.is_paid), nn.payslips_summary_pdf?.paid),
    },
    payroll_sheet: {
      sent: toFlagChoice(
        report.payroll_sheet_sent || Boolean(latestOf('payroll_sheet')?.is_sent),
        nn.payroll_sheet?.sent,
      ),
      paid: toFlagChoice(Boolean(latestOf('payroll_sheet')?.is_paid), nn.payroll_sheet?.paid),
    },
    irt_guide: {
      sent: toFlagChoice(Boolean(latestOf('irt_guide')?.is_sent), nn.irt_guide?.sent),
      paid: toFlagChoice(Boolean(latestOf('irt_guide')?.is_paid), nn.irt_guide?.paid),
    },
    irt_payment_proof: {
      sent: toFlagChoice(Boolean(latestOf('irt_payment_proof')?.is_sent), nn.irt_payment_proof?.sent),
      paid: toFlagChoice(Boolean(latestOf('irt_payment_proof')?.is_paid), nn.irt_payment_proof?.paid),
    },
    bank_transfer_proof: {
      sent: toFlagChoice(Boolean(latestOf('bank_transfer_proof')?.is_sent), nn.bank_transfer_proof?.sent),
      paid: toFlagChoice(Boolean(latestOf('bank_transfer_proof')?.is_paid), nn.bank_transfer_proof?.paid),
    },
    attendance_report: {
      sent: toFlagChoice(Boolean(latestOf('attendance_report')?.is_sent), nn.attendance_report?.sent),
      paid: toFlagChoice(Boolean(latestOf('attendance_report')?.is_paid), nn.attendance_report?.paid),
    },
  }
}

function PayrollPeriodReportDialogBody({
  periodId,
  initialReport,
  onRefetch,
}: {
  periodId: number
  initialReport: PayrollPeriodReport
  onRefetch: () => void
}) {
  const { t, i18n } = useTranslation()
  const qc = useQueryClient()

  const docsByType = (() => {
    const map = new Map<PayrollPeriodReportDocumentType, PayrollPeriodReportDocument[]>()
    for (const doc of initialReport.documents) {
      const list = map.get(doc.document_type) ?? []
      list.push(doc)
      map.set(doc.document_type, list)
    }
    return map
  })()

  const latestOf = (type: PayrollPeriodReportDocumentType): PayrollPeriodReportDocument | null => {
    const list = docsByType.get(type)
    return list && list.length > 0 ? list[list.length - 1] : null
  }

  const [title, setTitle] = useState(initialReport.title ?? '')
  const [notes, setNotes] = useState(initialReport.notes ?? '')
  const [isSummaryComplete, setIsSummaryComplete] = useState(initialReport.is_summary_complete)

  const [rowStates, setRowStates] = useState<Record<string, { sent: FlagSelectValue; paid: FlagSelectValue }>>(() =>
    buildInitialRowStates(initialReport),
  )

  const [pendingFiles, setPendingFiles] = useState<Record<string, File | null>>({})
  const [fileInputKeys, setFileInputKeys] = useState<Record<string, number>>({})
  const [otherDrafts, setOtherDrafts] = useState<OtherDraftRow[]>([])
  const [busyKey, setBusyKey] = useState<string | null>(null)
  const [uploadProgress, setUploadProgress] = useState<{ done: number; total: number } | null>(null)

  useEffect(() => {
    setTitle(initialReport.title ?? '')
    setNotes(initialReport.notes ?? '')
    setIsSummaryComplete(initialReport.is_summary_complete)
    setRowStates(buildInitialRowStates(initialReport))
  }, [initialReport])

  const buildNotNeededFlagsPayload = () => {
    const flags: Record<string, { sent: boolean; paid: boolean }> = {}
    const existing = initialReport.not_needed_flags ?? {}
    for (const [key, val] of Object.entries(existing)) {
      if (key.startsWith('doc_') && (val.sent || val.paid)) {
        flags[key] = { sent: Boolean(val.sent), paid: Boolean(val.paid) }
      }
    }
    for (const [type, st] of Object.entries(rowStates)) {
      const sentNN = st.sent === 'not_needed'
      const paidNN = st.paid === 'not_needed'
      if (sentNN || paidNN) {
        flags[type] = { sent: sentNN, paid: paidNN }
      }
    }
    return flags
  }

  const invalidateAll = () => {
    qc.invalidateQueries({ queryKey: ['payroll-period-report', periodId] })
    qc.invalidateQueries({ queryKey: ['payroll-period', String(periodId)] })
    qc.invalidateQueries({ queryKey: ['payroll-periods'] })
    qc.invalidateQueries({ queryKey: ['superadmin'] })
    onRefetch()
  }

  const bulkSaveMutation = useMutation({
    mutationFn: async () => {
      const pendingStandardDefs = STANDARD_DOC_DEFINITIONS.filter(
        (def) => !latestOf(def.type) && Boolean(pendingFiles[def.type]),
      )
      const draftWithoutFile = otherDrafts.find((draft) => draft.title.trim() !== '' && !draft.file)
      if (draftWithoutFile) {
        throw new Error(
          t('payrollReport.draftFileRequired', {
            title: draftWithoutFile.title.trim(),
            defaultValue: `Selecione um ficheiro para "${draftWithoutFile.title.trim()}" ou remova o rascunho.`,
          }),
        )
      }
      const pendingOtherDrafts = otherDrafts.filter((draft) => Boolean(draft.file))

      const totalUploads = pendingStandardDefs.length + pendingOtherDrafts.length
      if (totalUploads > 0) {
        setUploadProgress({ done: 0, total: totalUploads })
      }

      let uploadedCount = 0
      const newOtherNotNeeded: Record<string, { sent: boolean; paid: boolean }> = {}

      for (const def of pendingStandardDefs) {
        const file = pendingFiles[def.type]
        if (!file) continue
        const processed = await compressImageIfNeeded(file)
        const state = rowStates[def.type] ?? { sent: '0' as FlagSelectValue, paid: '0' as FlagSelectValue }
        const fd = new FormData()
        fd.append('document_type', def.type)
        fd.append('title', t(def.labelKey, { defaultValue: def.defaultLabel }))
        fd.append('is_sent', state.sent === '1' ? '1' : '0')
        fd.append('is_paid', state.paid === '1' ? '1' : '0')
        fd.append('sent_not_needed', state.sent === 'not_needed' ? '1' : '0')
        fd.append('paid_not_needed', state.paid === 'not_needed' ? '1' : '0')
        fd.append('file', processed)

        await api.upload(`payroll/periods/${periodId}/report/documents`, fd)
        setPendingFiles((prev) => ({ ...prev, [def.type]: null }))
        setFileInputKeys((prev) => ({ ...prev, [def.type]: (prev[def.type] ?? 0) + 1 }))
        uploadedCount += 1
        setUploadProgress({ done: uploadedCount, total: totalUploads })
      }

      for (const draft of pendingOtherDrafts) {
        if (!draft.file) continue
        const processed = await compressImageIfNeeded(draft.file)
        const fd = new FormData()
        fd.append('document_type', 'other')
        fd.append('title', draft.title.trim() || t('payrollReport.types.other', { defaultValue: 'Outro Documento' }))
        fd.append('is_sent', draft.sent === '1' ? '1' : '0')
        fd.append('is_paid', draft.paid === '1' ? '1' : '0')
        fd.append('sent_not_needed', draft.sent === 'not_needed' ? '1' : '0')
        fd.append('paid_not_needed', draft.paid === 'not_needed' ? '1' : '0')
        fd.append('file', processed)

        const res = await api.upload<{ document?: { id: number } }>(
          `payroll/periods/${periodId}/report/documents`,
          fd,
        )
        if (res?.document?.id && (draft.sent === 'not_needed' || draft.paid === 'not_needed')) {
          newOtherNotNeeded[`doc_${res.document.id}`] = {
            sent: draft.sent === 'not_needed',
            paid: draft.paid === 'not_needed',
          }
        }
        setOtherDrafts((prev) => prev.filter((item) => item.uid !== draft.uid))
        uploadedCount += 1
        setUploadProgress({ done: uploadedCount, total: totalUploads })
      }

      await api.put<PayrollPeriodReport>(`payroll/periods/${periodId}/report`, {
        title: title.trim() || null,
        notes: notes.trim() || null,
        inss_guide_sent: rowStates.inss_guide?.sent === '1',
        inss_payment_proof_sent: rowStates.inss_payment_proof?.sent === '1',
        inss_paid: rowStates.inss_payment_proof?.paid === '1',
        payslips_summary_sent: rowStates.payslips_summary_pdf?.sent === '1',
        payroll_sheet_sent: rowStates.payroll_sheet?.sent === '1',
        is_summary_complete: isSummaryComplete,
        not_needed_flags: {
          ...buildNotNeededFlagsPayload(),
          ...newOtherNotNeeded,
        },
      })

      return { uploadedCount }
    },
    onSuccess: ({ uploadedCount }) => {
      if (uploadedCount > 0) {
        toast.success(
          t('payrollReport.bulkSavedSuccess', {
            count: uploadedCount,
            defaultValue: `${uploadedCount} documento(s) enviado(s) e estados guardados com sucesso.`,
          }),
        )
      } else {
        toast.success(t('payrollReport.savedSuccess', { defaultValue: 'Estados do relatório guardados com sucesso.' }))
      }
      invalidateAll()
    },
    onError: (e) => {
      toast.error(getApiErrorMessage(e, t('payrollReport.saveError', { defaultValue: 'Erro ao guardar relatório.' })))
      invalidateAll()
    },
    onSettled: () => setUploadProgress(null),
  })

  const attachSystemMutation = useMutation({
    mutationFn: async ({ docType, isSent, isPaid }: { docType: SystemAttachableType; isSent: boolean; isPaid: boolean }) => {
      setBusyKey(`sys-${docType}`)
      return api.post(`payroll/periods/${periodId}/report/documents/attach-system`, {
        document_type: docType,
        is_sent: isSent,
        is_paid: isPaid,
      })
    },
    onSuccess: () => {
      toast.success(t('payrollReport.systemAttached', { defaultValue: 'PDF do sistema gerado e anexado ao relatório.' }))
      invalidateAll()
    },
    onError: (e) => toast.error(getApiErrorMessage(e, t('payrollReport.docUploadError', { defaultValue: 'Erro ao anexar PDF do sistema.' }))),
    onSettled: () => setBusyKey(null),
  })

  const updateDocMutation = useMutation({
    mutationFn: ({
      docId,
      patch,
    }: {
      docId: number
      patch: { is_paid?: boolean; is_sent?: boolean; sent_not_needed?: boolean; paid_not_needed?: boolean }
    }) => api.patch(`payroll/periods/${periodId}/report/documents/${docId}`, patch),
    onSuccess: () => {
      toast.success(t('payrollReport.docUpdated', { defaultValue: 'Estado do documento atualizado.' }))
      invalidateAll()
    },
    onError: (e) => toast.error(getApiErrorMessage(e, t('common.error'))),
  })

  const deleteDocMutation = useMutation({
    mutationFn: (docId: number) => api.delete(`payroll/periods/${periodId}/report/documents/${docId}`),
    onSuccess: () => {
      toast.success(t('payrollReport.docDeleted', { defaultValue: 'Documento removido do relatório.' }))
      invalidateAll()
    },
    onError: (e) => toast.error(getApiErrorMessage(e, t('common.error'))),
  })

  const handleViewDocument = async (doc: PayrollPeriodReportDocument) => {
    const previewTab = window.open('', '_blank')
    if (previewTab) {
      previewTab.document.write('<p style="font-family:sans-serif;padding:24px;">A abrir documento...</p>')
    }
    try {
      const blob = await api.fetchBlob(`payroll/periods/${periodId}/report/documents/${doc.id}/download`, { inline: 1 })
      const blobUrl = URL.createObjectURL(blob)
      if (previewTab && !previewTab.closed) {
        previewTab.location.href = blobUrl
      } else {
        window.open(blobUrl, '_blank')
      }
      window.setTimeout(() => URL.revokeObjectURL(blobUrl), 60_000)
    } catch (error) {
      if (previewTab && !previewTab.closed) previewTab.close()
      toast.error(getApiErrorMessage(error, t('payrollReport.viewError', { defaultValue: 'Não foi possível visualizar o documento.' })))
    }
  }

  const handleDownloadTaxMap = async (mapType: 'inss' | 'irt') => {
    setBusyKey(`map-${mapType}`)
    try {
      await api.downloadFile(
        `payroll/periods/${periodId}/${mapType}-map.pdf`,
        `mapa-${mapType}-periodo-${periodId}.pdf`,
      )
      toast.success(t('common.success'))
    } catch (error) {
      toast.error(getApiErrorMessage(error, t('payrollReport.mapDownloadError', { defaultValue: 'Não foi possível gerar o mapa solicitado.' })))
    } finally {
      setBusyKey(null)
    }
  }

  const handleStandardFlagChange = (
    type: string,
    attachedDoc: PayrollPeriodReportDocument | null,
    field: 'sent' | 'paid',
    value: FlagSelectValue,
  ) => {
    setRowStates((prev) => ({
      ...prev,
      [type]: {
        sent: prev[type]?.sent ?? '0',
        paid: prev[type]?.paid ?? '0',
        [field]: value,
      },
    }))
    if (attachedDoc) {
      const patch =
        field === 'sent'
          ? { is_sent: value === '1', sent_not_needed: value === 'not_needed' }
          : { is_paid: value === '1', paid_not_needed: value === 'not_needed' }
      updateDocMutation.mutate({ docId: attachedDoc.id, patch })
    }
  }

  const handleAddOtherRow = () => {
    setOtherDrafts((prev) => [
      ...prev,
      {
        uid: `${Date.now()}-${Math.random().toString(36).slice(2, 7)}`,
        title: '',
        sent: '0',
        paid: '0',
        file: null,
      },
    ])
  }

  const otherDocuments = docsByType.get('other') ?? []
  const hasProcessedRecords = (initialReport.records_count ?? (initialReport.is_external ? 0 : 1)) > 0
  const pendingStandardCount = STANDARD_DOC_DEFINITIONS.filter(
    (def) => !latestOf(def.type) && Boolean(pendingFiles[def.type]),
  ).length
  const pendingOtherCount = otherDrafts.filter((draft) => Boolean(draft.file)).length
  const pendingUploadCount = pendingStandardCount + pendingOtherCount

  return (
    <div className="space-y-4">
      {!hasProcessedRecords && (
        <div className="rounded-md border border-blue-500/30 bg-blue-500/5 px-3 py-2 text-xs text-blue-700 dark:text-blue-300">
          {t('payrollReport.historicalBanner', {
            defaultValue:
              'Folha histórica (sem processamento no sistema): anexe diretamente os seus documentos e relatórios já prontos em cada item abaixo.',
          })}
        </div>
      )}

      <div className="flex flex-wrap items-center justify-between gap-2 rounded-md border bg-muted/20 px-3 py-2">
        <span className="text-xs text-muted-foreground">
          {t('payrollReport.mandatoryChecklistDescBulk', {
            defaultValue:
              'Selecione os ficheiros em cada item, defina Enviado/Pago nos seletores e clique no botão único abaixo para enviar todos os documentos e guardar os estados.',
          })}
        </span>
        <div className="flex flex-wrap items-center gap-1.5">
          {hasProcessedRecords && (
            <>
              <Button
                type="button"
                size="sm"
                variant="outline"
                className="h-7 px-2.5 text-xs"
                disabled={busyKey !== null}
                onClick={() => void handleDownloadTaxMap('inss')}
              >
                {busyKey === 'map-inss' ? <Loader2 className="mr-1 h-3.5 w-3.5 animate-spin" /> : <Download className="mr-1 h-3.5 w-3.5" />}
                {t('payroll.detail.downloadInssMap', { defaultValue: 'Mapa INSS (PDF)' })}
              </Button>
              <Button
                type="button"
                size="sm"
                variant="outline"
                className="h-7 px-2.5 text-xs"
                disabled={busyKey !== null}
                onClick={() => void handleDownloadTaxMap('irt')}
              >
                {busyKey === 'map-irt' ? <Loader2 className="mr-1 h-3.5 w-3.5 animate-spin" /> : <Download className="mr-1 h-3.5 w-3.5" />}
                {t('payroll.detail.downloadIrtMap', { defaultValue: 'Mapa IRT (PDF)' })}
              </Button>
            </>
          )}
          <Badge variant={isSummaryComplete ? 'success' : 'warning'}>
            {isSummaryComplete
              ? t('payrollReport.summaryComplete', { defaultValue: 'Resumo: Concluído' })
              : t('payrollReport.summaryPending', { defaultValue: 'Resumo: Pendente' })}
          </Badge>
        </div>
      </div>

      {/* Lista Unificada de Tipos Padrão + Upload/Visualizar Inline */}
      <div className="space-y-2.5">
        {STANDARD_DOC_DEFINITIONS.map((def, idx) => {
          const doc = latestOf(def.type)
          const extraCount = (docsByType.get(def.type)?.length ?? 0) - 1
          const state = rowStates[def.type] ?? { sent: '0' as FlagSelectValue, paid: '0' as FlagSelectValue }
          const isSentNotNeeded = state.sent === 'not_needed'
          const selectedFile = pendingFiles[def.type] ?? null
          const isRowSystem = busyKey === `sys-${def.systemAttachType}`

          return (
            <div
              key={def.type}
              className={`space-y-2.5 rounded-lg border p-3 transition-colors ${
                doc
                  ? 'border-emerald-500/40 bg-emerald-500/5'
                  : isSentNotNeeded
                    ? 'border-border/70 bg-muted/20'
                    : 'border-border bg-card'
              }`}
            >
              <div className="flex flex-wrap items-center justify-between gap-2">
                <div className="flex min-w-0 items-center gap-2">
                  {doc ? (
                    <CheckCircle2 className="h-4 w-4 shrink-0 text-emerald-600" />
                  ) : (
                    <Circle className="h-4 w-4 shrink-0 text-muted-foreground" />
                  )}
                  <span className="text-xs font-semibold text-foreground">
                    {idx + 1}. {t(def.labelKey, { defaultValue: def.defaultLabel })}
                  </span>
                  {def.mandatory && !isSentNotNeeded && (
                    <Badge variant={doc ? 'success' : 'destructive'} className="text-[10px]">
                      {t('payrollReport.mandatoryBadge', { defaultValue: 'Obrigatório' })}
                    </Badge>
                  )}
                  <Badge variant={doc ? 'secondary' : isSentNotNeeded ? 'secondary' : 'outline'} className="text-[10px]">
                    {doc
                      ? t('payrollReport.attached', { defaultValue: 'Anexado' })
                      : isSentNotNeeded
                        ? t('payrollReport.notNeeded', { defaultValue: 'Não precisa' })
                        : t('payrollReport.notAttached', { defaultValue: 'Por anexar' })}
                  </Badge>
                  {extraCount > 0 && (
                    <Badge variant="outline" className="text-[10px]">
                      +{extraCount}
                    </Badge>
                  )}
                </div>

                {/* Selects de Estado inline: Enviado & Pago */}
                <div className="flex flex-wrap items-center gap-2">
                  <select
                    aria-label={`${def.defaultLabel} — ${t('payrollReport.sentStateLabel', { defaultValue: 'Estado de envio' })}`}
                    className="h-8 rounded-md border border-input bg-background px-2 text-xs"
                    value={state.sent}
                    disabled={updateDocMutation.isPending}
                    onChange={(e) => handleStandardFlagChange(def.type, doc, 'sent', e.target.value as FlagSelectValue)}
                  >
                    <option value="0">{t('payrollReport.notSent', { defaultValue: 'Não enviado' })}</option>
                    <option value="1">{t('payrollReport.sent', { defaultValue: 'Enviado' })}</option>
                    <option value="not_needed">{t('payrollReport.notNeeded', { defaultValue: 'Não precisa' })}</option>
                  </select>

                  <select
                    aria-label={`${def.defaultLabel} — ${t('payrollReport.docPaidState', { defaultValue: 'Já foi pago?' })}`}
                    className="h-8 rounded-md border border-input bg-background px-2 text-xs"
                    value={state.paid}
                    disabled={updateDocMutation.isPending}
                    onChange={(e) => handleStandardFlagChange(def.type, doc, 'paid', e.target.value as FlagSelectValue)}
                  >
                    <option value="0">{t('payrollReport.notPaid', { defaultValue: 'Não pago' })}</option>
                    <option value="1">{t('payrollReport.paid', { defaultValue: 'Pago' })}</option>
                    <option value="not_needed">{t('payrollReport.notNeeded', { defaultValue: 'Não precisa' })}</option>
                  </select>
                </div>
              </div>

              {doc ? (
                <div className="flex flex-wrap items-center justify-between gap-2 rounded-md border border-border/60 bg-background px-2.5 py-2 text-xs">
                  <div className="min-w-0 flex-1">
                    <p className="truncate font-medium text-foreground">{doc.file_name}</p>
                    <p className="truncate text-[11px] text-muted-foreground">
                      {doc.created_at ? new Date(doc.created_at).toLocaleString(i18n.language) : ''}
                      {doc.notes ? ` · ${doc.notes}` : ''}
                    </p>
                  </div>
                  <div className="flex flex-wrap items-center gap-1.5">
                    <Button
                      type="button"
                      size="sm"
                      variant="outline"
                      className="h-7 px-2.5 text-xs"
                      onClick={() => void handleViewDocument(doc)}
                    >
                      <Eye className="mr-1 h-3.5 w-3.5" />
                      {t('payrollReport.viewDocument', { defaultValue: 'Visualizar' })}
                    </Button>
                    <Button
                      type="button"
                      size="icon-sm"
                      variant="outline"
                      className="h-7 w-7"
                      title={t('common.download', { defaultValue: 'Transferir' })}
                      onClick={() =>
                        void api.downloadFile(
                          `payroll/periods/${periodId}/report/documents/${doc.id}/download`,
                          doc.file_name,
                        )
                      }
                    >
                      <Download className="h-3.5 w-3.5" />
                    </Button>
                    <Button
                      type="button"
                      size="icon-sm"
                      variant="ghost"
                      className="h-7 w-7 text-destructive hover:text-destructive"
                      title={t('common.delete', { defaultValue: 'Eliminar' })}
                      disabled={deleteDocMutation.isPending}
                      onClick={() => {
                        if (window.confirm(t('payrollReport.confirmDeleteDoc', { defaultValue: 'Remover este documento do relatório?' }))) {
                          deleteDocMutation.mutate(doc.id)
                        }
                      }}
                    >
                      <Trash2 className="h-3.5 w-3.5" />
                    </Button>
                  </div>
                </div>
              ) : (
                <div className="flex flex-wrap items-center gap-2">
                  <Input
                    key={fileInputKeys[def.type] ?? 0}
                    type="file"
                    accept=".pdf,.png,.jpg,.jpeg,.webp,.doc,.docx,.xls,.xlsx,.csv,.ods"
                    className="h-8 min-w-[200px] flex-1 text-xs"
                    disabled={bulkSaveMutation.isPending}
                    onChange={(e: ChangeEvent<HTMLInputElement>) =>
                      setPendingFiles((prev) => ({ ...prev, [def.type]: e.target.files?.[0] ?? null }))
                    }
                  />
                  {selectedFile && (
                    <div className="flex items-center gap-1">
                      <Badge variant="secondary" className="text-[10px]">
                        {t('payrollReport.readyToUpload', { defaultValue: 'Pronto a enviar' })}
                      </Badge>
                      <Button
                        type="button"
                        size="icon-sm"
                        variant="ghost"
                        className="h-7 w-7"
                        title={t('common.clear', { defaultValue: 'Limpar' })}
                        disabled={bulkSaveMutation.isPending}
                        onClick={() => {
                          setPendingFiles((prev) => ({ ...prev, [def.type]: null }))
                          setFileInputKeys((prev) => ({ ...prev, [def.type]: (prev[def.type] ?? 0) + 1 }))
                        }}
                      >
                        <X className="h-3.5 w-3.5" />
                      </Button>
                    </div>
                  )}
                  {def.systemAttachType && (hasProcessedRecords || def.systemAttachType === 'attendance_report') && (
                    <Button
                      type="button"
                      size="sm"
                      variant="outline"
                      className="h-8 text-xs"
                      disabled={busyKey !== null || bulkSaveMutation.isPending}
                      onClick={() =>
                        attachSystemMutation.mutate({
                          docType: def.systemAttachType!,
                          isSent: state.sent === '1',
                          isPaid: state.paid === '1',
                        })
                      }
                    >
                      {isRowSystem ? (
                        <Loader2 className="mr-1.5 h-3.5 w-3.5 animate-spin" />
                      ) : (
                        <Sparkles className="mr-1.5 h-3.5 w-3.5 text-primary" />
                      )}
                      {t('payrollReport.attachFromSystem', { defaultValue: 'Anexar do sistema' })}
                    </Button>
                  )}
                </div>
              )}
            </div>
          )
        })}

        {/* Documentos "Outros" já guardados */}
        {otherDocuments.map((doc) => {
          const docNN = initialReport.not_needed_flags?.[`doc_${doc.id}`]
          return (
          <div key={doc.id} className="space-y-2 rounded-lg border border-emerald-500/40 bg-emerald-500/5 p-3">
            <div className="flex flex-wrap items-center justify-between gap-2">
              <div className="flex min-w-0 items-center gap-2">
                <CheckCircle2 className="h-4 w-4 shrink-0 text-emerald-600" />
                <span className="truncate text-xs font-semibold text-foreground">{doc.title}</span>
                <Badge variant="outline" className="text-[10px]">
                  {t('payrollReport.types.other', { defaultValue: 'Outro' })}
                </Badge>
              </div>
              <div className="flex flex-wrap items-center gap-2">
                <select
                  aria-label={`${doc.title} — ${t('payrollReport.sentStateLabel', { defaultValue: 'Envio' })}`}
                  className="h-8 rounded-md border border-input bg-background px-2 text-xs"
                  value={toFlagChoice(doc.is_sent, docNN?.sent)}
                  disabled={updateDocMutation.isPending}
                  onChange={(e) => {
                    const val = e.target.value as FlagSelectValue
                    updateDocMutation.mutate({
                      docId: doc.id,
                      patch: { is_sent: val === '1', sent_not_needed: val === 'not_needed' },
                    })
                  }}
                >
                  <option value="0">{t('payrollReport.notSent', { defaultValue: 'Não enviado' })}</option>
                  <option value="1">{t('payrollReport.sent', { defaultValue: 'Enviado' })}</option>
                  <option value="not_needed">{t('payrollReport.notNeeded', { defaultValue: 'Não precisa' })}</option>
                </select>
                <select
                  aria-label={`${doc.title} — ${t('payrollReport.docPaidState', { defaultValue: 'Pagamento' })}`}
                  className="h-8 rounded-md border border-input bg-background px-2 text-xs"
                  value={toFlagChoice(doc.is_paid, docNN?.paid)}
                  disabled={updateDocMutation.isPending}
                  onChange={(e) => {
                    const val = e.target.value as FlagSelectValue
                    updateDocMutation.mutate({
                      docId: doc.id,
                      patch: { is_paid: val === '1', paid_not_needed: val === 'not_needed' },
                    })
                  }}
                >
                  <option value="0">{t('payrollReport.notPaid', { defaultValue: 'Não pago' })}</option>
                  <option value="1">{t('payrollReport.paid', { defaultValue: 'Pago' })}</option>
                  <option value="not_needed">{t('payrollReport.notNeeded', { defaultValue: 'Não precisa' })}</option>
                </select>
              </div>
            </div>
            <div className="flex flex-wrap items-center justify-between gap-2 rounded-md border border-border/60 bg-background px-2.5 py-2 text-xs">
              <p className="min-w-0 flex-1 truncate font-medium text-foreground">{doc.file_name}</p>
              <div className="flex items-center gap-1.5">
                <Button
                  type="button"
                  size="sm"
                  variant="outline"
                  className="h-7 px-2.5 text-xs"
                  onClick={() => void handleViewDocument(doc)}
                >
                  <Eye className="mr-1 h-3.5 w-3.5" />
                  {t('payrollReport.viewDocument', { defaultValue: 'Visualizar' })}
                </Button>
                <Button
                  type="button"
                  size="icon-sm"
                  variant="outline"
                  className="h-7 w-7"
                  title={t('common.download', { defaultValue: 'Transferir' })}
                  onClick={() =>
                    void api.downloadFile(
                      `payroll/periods/${periodId}/report/documents/${doc.id}/download`,
                      doc.file_name,
                    )
                  }
                >
                  <Download className="h-3.5 w-3.5" />
                </Button>
                <Button
                  type="button"
                  size="icon-sm"
                  variant="ghost"
                  className="h-7 w-7 text-destructive hover:text-destructive"
                  title={t('common.delete', { defaultValue: 'Eliminar' })}
                  disabled={deleteDocMutation.isPending}
                  onClick={() => {
                    if (window.confirm(t('payrollReport.confirmDeleteDoc', { defaultValue: 'Remover este documento do relatório?' }))) {
                      deleteDocMutation.mutate(doc.id)
                    }
                  }}
                >
                  <Trash2 className="h-3.5 w-3.5" />
                </Button>
              </div>
            </div>
          </div>
          )
        })}

        {/* Novos rascunhos de "Outros" adicionados ao clicar em "+ Adicionar outro documento" */}
        {otherDrafts.map((draft) => (
          <div key={draft.uid} className="space-y-2.5 rounded-lg border border-dashed border-primary/50 bg-primary/5 p-3">
            <div className="flex flex-wrap items-center justify-between gap-2">
              <Input
                value={draft.title}
                disabled={bulkSaveMutation.isPending}
                placeholder={t('payrollReport.otherTitlePlaceholder', { defaultValue: 'Nome do documento extra (ex: Seguro / Declaração)...' })}
                className="h-8 min-w-[220px] flex-1 bg-background text-xs"
                onChange={(e) =>
                  setOtherDrafts((prev) =>
                    prev.map((item) => (item.uid === draft.uid ? { ...item, title: e.target.value } : item)),
                  )
                }
              />
              <div className="flex flex-wrap items-center gap-2">
                <select
                  className="h-8 rounded-md border border-input bg-background px-2 text-xs"
                  value={draft.sent}
                  disabled={bulkSaveMutation.isPending}
                  onChange={(e) =>
                    setOtherDrafts((prev) =>
                      prev.map((item) => (item.uid === draft.uid ? { ...item, sent: e.target.value as FlagSelectValue } : item)),
                    )
                  }
                >
                  <option value="0">{t('payrollReport.notSent', { defaultValue: 'Não enviado' })}</option>
                  <option value="1">{t('payrollReport.sent', { defaultValue: 'Enviado' })}</option>
                  <option value="not_needed">{t('payrollReport.notNeeded', { defaultValue: 'Não precisa' })}</option>
                </select>
                <select
                  className="h-8 rounded-md border border-input bg-background px-2 text-xs"
                  value={draft.paid}
                  disabled={bulkSaveMutation.isPending}
                  onChange={(e) =>
                    setOtherDrafts((prev) =>
                      prev.map((item) => (item.uid === draft.uid ? { ...item, paid: e.target.value as FlagSelectValue } : item)),
                    )
                  }
                >
                  <option value="0">{t('payrollReport.notPaid', { defaultValue: 'Não pago' })}</option>
                  <option value="1">{t('payrollReport.paid', { defaultValue: 'Pago' })}</option>
                  <option value="not_needed">{t('payrollReport.notNeeded', { defaultValue: 'Não precisa' })}</option>
                </select>
                <Button
                  type="button"
                  size="icon-sm"
                  variant="ghost"
                  className="h-8 w-8"
                  title={t('common.cancel', { defaultValue: 'Cancelar' })}
                  disabled={bulkSaveMutation.isPending}
                  onClick={() => setOtherDrafts((prev) => prev.filter((item) => item.uid !== draft.uid))}
                >
                  <X className="h-3.5 w-3.5" />
                </Button>
              </div>
            </div>
            <div className="flex flex-wrap items-center gap-2">
              <Input
                type="file"
                accept=".pdf,.png,.jpg,.jpeg,.webp,.doc,.docx,.xls,.xlsx,.csv,.ods"
                className="h-8 min-w-[200px] flex-1 bg-background text-xs"
                disabled={bulkSaveMutation.isPending}
                onChange={(e: ChangeEvent<HTMLInputElement>) =>
                  setOtherDrafts((prev) =>
                    prev.map((item) =>
                      item.uid === draft.uid ? { ...item, file: e.target.files?.[0] ?? null } : item,
                    ),
                  )
                }
              />
              {draft.file && (
                <Badge variant="secondary" className="text-[10px]">
                  {t('payrollReport.readyToUpload', { defaultValue: 'Pronto a enviar' })}
                </Badge>
              )}
            </div>
          </div>
        ))}

        <Button
          type="button"
          size="sm"
          variant="outline"
          className="w-full border-dashed text-xs"
          onClick={handleAddOtherRow}
        >
          <Plus className="mr-1.5 h-3.5 w-3.5" />
          {t('payrollReport.addOtherDocument', { defaultValue: 'Adicionar outros documentos' })}
        </Button>
      </div>

      {/* Situação Geral do Resumo & Guardar */}
      <div className="space-y-3 rounded-lg border bg-card p-4">
        <div className="grid gap-3 sm:grid-cols-3">
          <div className="space-y-1">
            <Label className="text-xs font-semibold">
              {t('payrollReport.summarySituationLabel', { defaultValue: 'Situação do resumo (concluído?)' })}
            </Label>
            <select
              className="h-9 w-full rounded-md border border-input bg-background px-2.5 text-xs font-medium"
              value={boolToSelect(isSummaryComplete)}
              onChange={(e) => setIsSummaryComplete(e.target.value === '1')}
            >
              <option value="0">{t('payrollReport.booleanNoPending', { defaultValue: 'Não — Pendente / Incompleto' })}</option>
              <option value="1">{t('payrollReport.booleanYesComplete', { defaultValue: 'Sim — Concluído / Verificado' })}</option>
            </select>
          </div>
          <div className="space-y-1 sm:col-span-2">
            <Label className="text-xs">
              {t('payrollReport.reportTitleLabel', { defaultValue: 'Título / Referência do relatório (opcional)' })}
            </Label>
            <Input
              value={title}
              onChange={(e) => setTitle(e.target.value)}
              placeholder={t('payrollReport.reportTitlePlaceholder', { defaultValue: 'Ex: Fecho mensal INSS/IRT' })}
              className="h-9 text-xs"
            />
          </div>
          <div className="space-y-1 sm:col-span-3">
            <Label className="text-xs">{t('common.notes', { defaultValue: 'Observações' })}</Label>
            <Textarea
              rows={2}
              value={notes}
              onChange={(e) => setNotes(e.target.value)}
              placeholder={t('payrollReport.notesPlaceholder', { defaultValue: 'Notas sobre envio das guias ou pagamento...' })}
              className="text-xs"
            />
          </div>
        </div>

        <div className="flex justify-end">
          <Button
            type="button"
            size="sm"
            disabled={
              bulkSaveMutation.isPending ||
              busyKey !== null ||
              updateDocMutation.isPending ||
              deleteDocMutation.isPending
            }
            onClick={() => bulkSaveMutation.mutate()}
          >
            {bulkSaveMutation.isPending ? (
              <Loader2 className="mr-1.5 h-3.5 w-3.5 animate-spin" />
            ) : pendingUploadCount > 0 ? (
              <Upload className="mr-1.5 h-3.5 w-3.5" />
            ) : (
              <Save className="mr-1.5 h-3.5 w-3.5" />
            )}
            {uploadProgress
              ? t('payrollReport.uploadingProgress', {
                  done: uploadProgress.done,
                  total: uploadProgress.total,
                  defaultValue: `A enviar ${uploadProgress.done}/${uploadProgress.total}...`,
                })
              : pendingUploadCount > 0
                ? t('payrollReport.uploadAllAndSave', {
                    count: pendingUploadCount,
                    defaultValue: `Enviar documentos e guardar estados (${pendingUploadCount})`,
                  })
                : t('payrollReport.saveStatesButton', { defaultValue: 'Guardar estados do relatório' })}
          </Button>
        </div>
      </div>
    </div>
  )
}
