import { useMemo, useRef, useState } from 'react'
import { useTranslation } from 'react-i18next'
import { toast } from 'sonner'
import {
  AlertTriangle,
  ArrowRight,
  CheckCircle2,
  ChevronDown,
  ChevronUp,
  FileSpreadsheet,
  FileText,
  GitCompareArrows,
  Loader2,
  Search,
  UploadCloud,
  UserCheck,
} from 'lucide-react'
import { api, getApiErrorMessage } from '@/lib/api'
import { Badge } from '@/components/ui/badge'
import { Button } from '@/components/ui/button'
import { Card, CardContent } from '@/components/ui/card'
import { Checkbox } from '@/components/ui/checkbox'
import {
  Dialog,
  DialogContent,
  DialogDescription,
  DialogFooter,
  DialogHeader,
  DialogTitle,
} from '@/components/ui/dialog'
import { Input } from '@/components/ui/input'
import type { Tenant } from '@/types'

interface ReconciliationFieldChange {
  field: string
  label: string
  before: string
  after: string
  changed: boolean
}

interface ReconciliationItem {
  employee_id: number
  employee_code: string | null
  system_full_name: string
  document_full_name: string
  row_index: number
  match_score: number
  match_confidence: 'exact' | 'high' | 'partial'
  match_reasons: string[]
  has_changes: boolean
  changed_fields_count: number
  planned_actions?: string[]
  before: Record<string, string>
  after: Record<string, string>
  changes: ReconciliationFieldChange[]
}

interface UnmatchedDocumentRow {
  row_index: number
  full_name: string
  parsed_fields: Record<string, string>
}

interface SystemEmployeeOption {
  id: number
  employee_code: string | null
  full_name: string
  id_document_number: string | null
  tax_id: string | null
  social_security_id: string | null
  before: Record<string, string>
}

interface PreviewResponse {
  tenant: { id: number; name: string }
  summary: {
    total_document_rows: number
    total_system_employees: number
    matched_total: number
    matched_with_changes: number
    matched_without_changes: number
    partial_matches: number
    unmatched_document_rows: number
  }
  items: ReconciliationItem[]
  unmatched_document_rows: UnmatchedDocumentRow[]
  system_employees: SystemEmployeeOption[]
  field_labels: Record<string, string>
}

interface ApplyResponse {
  updated_count: number
  skipped_count: number
  deactivated_count: number
  reactivated_count: number
  contracts_created_count: number
  contracts_updated_count: number
  contracts_deactivated_count: number
  change_logs: Array<{ employee_id: number; name: string; actions: string[] }>
  updated_ids: number[]
  errors: Array<{ employee_id: number; name?: string; message: string }>
}

interface Props {
  tenant: Tenant | null
  open: boolean
  onOpenChange: (open: boolean) => void
  onSuccess?: () => void
}

type FilterTab = 'changes' | 'partial' | 'all' | 'unmatched'

const GENDER_OPTIONS = [
  { value: '', label: '—' },
  { value: 'male', label: 'Masculino' },
  { value: 'female', label: 'Feminino' },
  { value: 'other', label: 'Outro' },
]

const MARITAL_OPTIONS = [
  { value: '', label: '—' },
  { value: 'single', label: 'Solteiro(a)' },
  { value: 'married', label: 'Casado(a)' },
  { value: 'divorced', label: 'Divorciado(a)' },
  { value: 'widowed', label: 'Viúvo(a)' },
]

const STATUS_OPTIONS = [
  { value: 'active', label: 'Ativo' },
  { value: 'inactive', label: 'Inativo' },
  { value: 'suspended', label: 'Suspenso' },
  { value: 'terminated', label: 'Terminado' },
]

export function EmployeeReconciliationModal({ tenant, open, onOpenChange, onSuccess }: Props) {
  const { t } = useTranslation()
  const fileInputRef = useRef<HTMLInputElement>(null)

  const [step, setStep] = useState<'upload' | 'review' | 'saving' | 'success'>('upload')
  const [loading, setLoading] = useState(false)
  const [isDragging, setIsDragging] = useState(false)
  const [errorMessage, setErrorMessage] = useState<string | null>(null)

  const [previewData, setPreviewData] = useState<PreviewResponse | null>(null)
  const [items, setItems] = useState<ReconciliationItem[]>([])
  const [unmatchedRows, setUnmatchedRows] = useState<UnmatchedDocumentRow[]>([])
  const [editedValues, setEditedValues] = useState<Record<number, Record<string, string>>>({})
  const [selectedIds, setSelectedIds] = useState<Record<number, boolean>>({})
  const [expandedAllFields, setExpandedAllFields] = useState<Record<number, boolean>>({})
  const [filterTab, setFilterTab] = useState<FilterTab>('changes')
  const [searchQuery, setSearchQuery] = useState('')
  const [applyResult, setApplyResult] = useState<ApplyResponse | null>(null)

  const resetState = () => {
    setStep('upload')
    setLoading(false)
    setErrorMessage(null)
    setPreviewData(null)
    setItems([])
    setUnmatchedRows([])
    setEditedValues({})
    setSelectedIds({})
    setExpandedAllFields({})
    setFilterTab('changes')
    setSearchQuery('')
    setApplyResult(null)
    if (fileInputRef.current) {
      fileInputRef.current.value = ''
    }
  }

  const handleClose = (nextOpen: boolean) => {
    if (!nextOpen) {
      resetState()
    }
    onOpenChange(nextOpen)
  }

  const handleFilesSelected = async (fileList: FileList | File[]) => {
    if (!tenant) return
    const files = Array.from(fileList)
    if (files.length === 0) return

    setLoading(true)
    setErrorMessage(null)

    try {
      const formData = new FormData()
      files.forEach((f) => formData.append('files[]', f))

      const data = await api.upload<PreviewResponse>(
        `superadmin/tenants/${tenant.id}/employees/reconciliation/preview`,
        formData,
      )

      const initialEdits: Record<number, Record<string, string>> = {}
      const initialSelected: Record<number, boolean> = {}
      for (const item of data.items) {
        initialEdits[item.employee_id] = { ...item.after }
        initialSelected[item.employee_id] = item.has_changes
      }

      setPreviewData(data)
      setItems(data.items)
      setUnmatchedRows(data.unmatched_document_rows)
      setEditedValues(initialEdits)
      setSelectedIds(initialSelected)
      setFilterTab(data.summary.matched_with_changes > 0 ? 'changes' : 'all')
      setStep('review')
    } catch (err: unknown) {
      setErrorMessage(
        getApiErrorMessage(err, t('reconciliation.analyzeError', { defaultValue: 'Erro ao analisar o ficheiro enviado.' })),
      )
    } finally {
      setLoading(false)
    }
  }

  const handleFieldEdit = (employeeId: number, field: string, value: string) => {
    setEditedValues((prev) => {
      const nextEmp = {
        ...(prev[employeeId] ?? {}),
        [field]: value,
      }
      if (field === 'base_salary' && value.trim() !== '' && !Number.isNaN(Number(value))) {
        nextEmp.status = Number(value) <= 0 ? 'inactive' : 'active'
      }
      return {
        ...prev,
        [employeeId]: nextEmp,
      }
    })
    setSelectedIds((prev) => ({ ...prev, [employeeId]: true }))
  }

  const handleManualLinkUnmatched = (rowIndex: number, targetEmployeeId: number) => {
    if (!previewData || !targetEmployeeId) return
    const docRow = unmatchedRows.find((r) => r.row_index === rowIndex)
    const sysEmp = previewData.system_employees.find((e) => e.id === targetEmployeeId)
    if (!docRow || !sysEmp) return

    const after: Record<string, string> = {}
    const changes: ReconciliationFieldChange[] = []
    let changedCount = 0

    for (const [field, label] of Object.entries(previewData.field_labels)) {
      const oldVal = (sysEmp.before[field] ?? '').trim()
      const docVal = (docRow.parsed_fields[field] ?? '').trim()
      const nextVal = docVal !== '' ? docVal : oldVal
      after[field] = nextVal
      const changed = oldVal !== nextVal
      if (changed) changedCount++
      changes.push({ field, label, before: oldVal, after: nextVal, changed })
    }

    const newItem: ReconciliationItem = {
      employee_id: sysEmp.id,
      employee_code: sysEmp.employee_code,
      system_full_name: sysEmp.full_name,
      document_full_name: docRow.full_name,
      row_index: docRow.row_index,
      match_score: 100,
      match_confidence: 'partial',
      match_reasons: ['Associado manualmente'],
      has_changes: changedCount > 0,
      changed_fields_count: changedCount,
      before: sysEmp.before,
      after,
      changes,
    }

    setItems((prev) => {
      const filtered = prev.filter((item) => item.employee_id !== sysEmp.id)
      return [newItem, ...filtered]
    })
    setUnmatchedRows((prev) => prev.filter((r) => r.row_index !== rowIndex))
    setEditedValues((prev) => ({ ...prev, [sysEmp.id]: { ...after } }))
    setSelectedIds((prev) => ({ ...prev, [sysEmp.id]: true }))
    setFilterTab('changes')
    toast.success(`"${docRow.full_name}" associado a "${sysEmp.full_name}".`)
  }

  const itemHasEffectiveChanges = (item: ReconciliationItem): boolean => {
    const currentEdits = editedValues[item.employee_id] ?? item.after
    return Object.keys(item.before).some(
      (field) => (item.before[field] ?? '').trim() !== (currentEdits[field] ?? '').trim(),
    )
  }

  const filteredItems = useMemo(() => {
    const q = searchQuery.trim().toLowerCase()
    return items.filter((item) => {
      if (filterTab === 'changes' && !itemHasEffectiveChanges(item)) return false
      if (filterTab === 'partial' && item.match_confidence !== 'partial') return false
      if (q) {
        const haystack = [
          item.system_full_name,
          item.document_full_name,
          item.employee_code ?? '',
          item.before.id_document_number ?? '',
          editedValues[item.employee_id]?.id_document_number ?? '',
          editedValues[item.employee_id]?.tax_id ?? '',
          editedValues[item.employee_id]?.social_security_id ?? '',
        ]
          .join(' ')
          .toLowerCase()
        if (!haystack.includes(q)) return false
      }
      return true
    })
  }, [items, filterTab, searchQuery, editedValues])

  const selectedCount = useMemo(
    () => items.filter((item) => selectedIds[item.employee_id]).length,
    [items, selectedIds],
  )

  const handleApply = async () => {
    if (!tenant) return
    const updates = items
      .filter((item) => selectedIds[item.employee_id])
      .map((item) => ({
        employee_id: item.employee_id,
        fields: editedValues[item.employee_id] ?? item.after,
      }))

    if (updates.length === 0) {
      toast.error(t('reconciliation.selectAtLeastOne', { defaultValue: 'Selecione pelo menos um funcionário para atualizar.' }))
      return
    }

    setStep('saving')
    setErrorMessage(null)

    try {
      const result = await api.post<ApplyResponse>(
        `superadmin/tenants/${tenant.id}/employees/reconciliation/apply`,
        { updates },
      )
      setApplyResult(result)
      setStep('success')
      if (result.updated_count > 0) {
        toast.success(`${result.updated_count} funcionário(s) atualizado(s) com sucesso.`)
        onSuccess?.()
      }
    } catch (err: unknown) {
      setErrorMessage(
        getApiErrorMessage(err, t('reconciliation.applyError', { defaultValue: 'Erro ao persistir as alterações.' })),
      )
      setStep('review')
    }
  }

  const confidenceBadge = (confidence: ReconciliationItem['match_confidence']) => {
    if (confidence === 'exact') {
      return <Badge className="bg-emerald-500/15 text-emerald-700 hover:bg-emerald-500/15 dark:text-emerald-300">Correspondência exata</Badge>
    }
    if (confidence === 'high') {
      return <Badge className="bg-sky-500/15 text-sky-700 hover:bg-sky-500/15 dark:text-sky-300">Correspondência alta</Badge>
    }
    return <Badge className="bg-amber-500/15 text-amber-700 hover:bg-amber-500/15 dark:text-amber-300">Correspondência parcial</Badge>
  }

  return (
    <Dialog open={open} onOpenChange={handleClose}>
      <DialogContent className="flex h-[92vh] w-[96vw] max-w-[96vw] flex-col gap-0 overflow-hidden p-0 sm:max-w-[95vw] xl:max-w-[1380px]">
        <DialogHeader className="border-b bg-muted/20 px-6 py-4">
          <DialogTitle className="flex flex-wrap items-center gap-2 text-lg">
            <GitCompareArrows className="h-5 w-5 text-primary" />
            {t('reconciliation.title', { defaultValue: 'Conciliação e Correção de Dados de Funcionários' })}
            {tenant && <Badge variant="outline">{tenant.name}</Badge>}
          </DialogTitle>
          <DialogDescription>
            {t('reconciliation.description', {
              defaultValue:
                'Envie um ficheiro PDF ou Excel com os dados corretos dos funcionários. O sistema compara com os registos atuais, mostra o Antes e o Depois e permite editar antes de persistir.',
            })}
          </DialogDescription>
        </DialogHeader>

        <div className="flex min-h-0 flex-1 flex-col gap-4 overflow-hidden px-6 py-4">
        {errorMessage && (
          <div className="flex items-start gap-2 rounded-md border border-destructive/30 bg-destructive/10 px-3 py-2 text-xs text-destructive">
            <AlertTriangle className="mt-0.5 h-4 w-4 shrink-0" />
            <span>{errorMessage}</span>
          </div>
        )}

        {/* STEP 1: UPLOAD */}
        {step === 'upload' && (
          <div className="space-y-4 py-2">
            <div
              onDragOver={(e) => {
                e.preventDefault()
                setIsDragging(true)
              }}
              onDragLeave={() => setIsDragging(false)}
              onDrop={(e) => {
                e.preventDefault()
                setIsDragging(false)
                if (e.dataTransfer.files?.length) void handleFilesSelected(e.dataTransfer.files)
              }}
              onClick={() => !loading && fileInputRef.current?.click()}
              className={`flex cursor-pointer flex-col items-center justify-center rounded-lg border-2 border-dashed p-10 text-center transition-colors ${
                isDragging ? 'border-primary bg-primary/5' : 'border-muted-foreground/25 hover:border-primary/50 hover:bg-muted/30'
              }`}
            >
              <input
                ref={fileInputRef}
                type="file"
                multiple
                accept=".pdf,.xlsx,.xls,.csv"
                className="hidden"
                onChange={(e) => {
                  if (e.target.files?.length) void handleFilesSelected(e.target.files)
                  e.target.value = ''
                }}
              />
              {loading ? (
                <>
                  <Loader2 className="mb-3 h-10 w-10 animate-spin text-primary" />
                  <p className="text-sm font-medium">A analisar e comparar funcionários...</p>
                  <p className="mt-1 text-xs text-muted-foreground">A extrair nomes, documentos, NIF, INSS e contactos.</p>
                </>
              ) : (
                <>
                  <UploadCloud className="mb-3 h-10 w-10 text-primary" />
                  <p className="text-sm font-medium">Arraste e largue um ou mais ficheiros PDF ou Excel aqui, ou clique para selecionar</p>
                  <p className="mt-1 text-xs text-muted-foreground">Formatos suportados: .pdf, .xlsx, .xls, .csv (pode selecionar vários ficheiros em simultâneo)</p>
                  <div className="mt-4 flex items-center gap-3 text-xs text-muted-foreground">
                    <span className="inline-flex items-center gap-1"><FileText className="h-3.5 w-3.5" /> PDF tabular</span>
                    <span className="inline-flex items-center gap-1"><FileSpreadsheet className="h-3.5 w-3.5" /> Excel / CSV</span>
                  </div>
                </>
              )}
            </div>
          </div>
        )}

        {/* STEP 2: REVIEW & EDIT */}
        {step === 'review' && previewData && (
          <div className="flex min-h-0 flex-1 flex-col gap-3 overflow-hidden">
            {/* KPI Summary */}
            <div className="grid grid-cols-2 gap-2 sm:grid-cols-4">
              <Card>
                <CardContent className="p-3">
                  <p className="text-[11px] text-muted-foreground">No documento</p>
                  <p className="text-lg font-bold">{previewData.summary.total_document_rows}</p>
                </CardContent>
              </Card>
              <Card>
                <CardContent className="p-3">
                  <p className="text-[11px] text-muted-foreground">Com alterações</p>
                  <p className="text-lg font-bold text-primary">
                    {items.filter((i) => itemHasEffectiveChanges(i)).length}
                  </p>
                </CardContent>
              </Card>
              <Card>
                <CardContent className="p-3">
                  <p className="text-[11px] text-muted-foreground">Corresp. parcial (nome)</p>
                  <p className="text-lg font-bold text-amber-600">{previewData.summary.partial_matches}</p>
                </CardContent>
              </Card>
              <Card>
                <CardContent className="p-3">
                  <p className="text-[11px] text-muted-foreground">Não encontrados</p>
                  <p className="text-lg font-bold text-muted-foreground">{unmatchedRows.length}</p>
                </CardContent>
              </Card>
            </div>

            {/* Filter tabs & search */}
            <div className="flex flex-wrap items-center justify-between gap-2">
              <div className="flex flex-wrap gap-1.5">
                <Button
                  size="sm"
                  variant={filterTab === 'changes' ? 'default' : 'outline'}
                  onClick={() => setFilterTab('changes')}
                >
                  Com alterações ({items.filter((i) => itemHasEffectiveChanges(i)).length})
                </Button>
                <Button
                  size="sm"
                  variant={filterTab === 'partial' ? 'default' : 'outline'}
                  onClick={() => setFilterTab('partial')}
                >
                  Correspondência parcial ({items.filter((i) => i.match_confidence === 'partial').length})
                </Button>
                <Button
                  size="sm"
                  variant={filterTab === 'all' ? 'default' : 'outline'}
                  onClick={() => setFilterTab('all')}
                >
                  Todos ({items.length})
                </Button>
                <Button
                  size="sm"
                  variant={filterTab === 'unmatched' ? 'default' : 'outline'}
                  onClick={() => setFilterTab('unmatched')}
                >
                  Não encontrados ({unmatchedRows.length})
                </Button>
              </div>

              <div className="flex items-center gap-2">
                <div className="relative w-56">
                  <Search className="absolute left-2.5 top-2.5 h-3.5 w-3.5 text-muted-foreground" />
                  <Input
                    value={searchQuery}
                    onChange={(e) => setSearchQuery(e.target.value)}
                    placeholder="Filtrar por nome, BI, NIF..."
                    className="h-8 pl-8 text-xs"
                  />
                </div>
                {filterTab !== 'unmatched' && (
                  <Button
                    size="sm"
                    variant="ghost"
                    className="h-8 text-xs"
                    onClick={() => {
                      const allSelected = filteredItems.every((i) => selectedIds[i.employee_id])
                      setSelectedIds((prev) => {
                        const next = { ...prev }
                        for (const item of filteredItems) {
                          next[item.employee_id] = !allSelected
                        }
                        return next
                      })
                    }}
                  >
                    {filteredItems.every((i) => selectedIds[i.employee_id]) ? 'Desmarcar visíveis' : 'Selecionar visíveis'}
                  </Button>
                )}
              </div>
            </div>

            {/* Scrollable List */}
            <div className="min-h-0 flex-1 space-y-3 overflow-y-auto pr-1">
              {filterTab === 'unmatched' ? (
                unmatchedRows.length === 0 ? (
                  <div className="rounded-md border p-8 text-center text-sm text-muted-foreground">
                    Todos os registos do documento foram associados a funcionários do sistema.
                  </div>
                ) : (
                  unmatchedRows.map((row) => (
                    <div key={row.row_index} className="rounded-md border p-3 text-xs">
                      <div className="flex flex-wrap items-center justify-between gap-2">
                        <div>
                          <span className="font-semibold">{row.full_name || '(Sem nome)'}</span>
                          <span className="ml-2 text-muted-foreground">Linha #{row.row_index}</span>
                          <div className="mt-1 flex flex-wrap gap-2 text-[11px] text-muted-foreground">
                            {row.parsed_fields.id_document_number && <span>BI: {row.parsed_fields.id_document_number}</span>}
                            {row.parsed_fields.tax_id && <span>NIF: {row.parsed_fields.tax_id}</span>}
                            {row.parsed_fields.social_security_id && <span>INSS: {row.parsed_fields.social_security_id}</span>}
                            {row.parsed_fields.phone && <span>Tel: {row.parsed_fields.phone}</span>}
                          </div>
                        </div>
                        <select
                          aria-label={`Associar ${row.full_name} a funcionário`}
                          className="h-8 max-w-[280px] rounded-md border border-input bg-background px-2 text-xs"
                          defaultValue=""
                          onChange={(e) => {
                            const empId = Number(e.target.value)
                            if (empId > 0) handleManualLinkUnmatched(row.row_index, empId)
                          }}
                        >
                          <option value="">Associar manualmente a funcionário...</option>
                          {previewData.system_employees.map((emp) => (
                            <option key={emp.id} value={emp.id}>
                              {emp.full_name} {emp.employee_code ? `(${emp.employee_code})` : ''}
                            </option>
                          ))}
                        </select>
                      </div>
                    </div>
                  ))
                )
              ) : filteredItems.length === 0 ? (
                <div className="rounded-md border p-8 text-center text-sm text-muted-foreground">
                  Nenhum funcionário corresponde ao filtro atual.
                </div>
              ) : (
                filteredItems.map((item) => {
                  const showAll = Boolean(expandedAllFields[item.employee_id])
                  const currentEdits = editedValues[item.employee_id] ?? item.after
                  const visibleChanges = item.changes.filter((c) => {
                    if (showAll) return true
                    const currentVal = (currentEdits[c.field] ?? '').trim()
                    return (item.before[c.field] ?? '').trim() !== currentVal || c.changed
                  })

                  return (
                    <div
                      key={item.employee_id}
                      className={`rounded-lg border p-3 transition-colors ${
                        selectedIds[item.employee_id] ? 'border-primary/40 bg-primary/[0.02]' : 'bg-card'
                      }`}
                    >
                      <div className="flex flex-wrap items-start justify-between gap-2">
                        <div className="flex items-start gap-2.5">
                          <Checkbox
                            checked={Boolean(selectedIds[item.employee_id])}
                            onCheckedChange={(checked) =>
                              setSelectedIds((prev) => ({ ...prev, [item.employee_id]: Boolean(checked) }))
                            }
                            className="mt-1"
                          />
                          <div>
                            <div className="flex flex-wrap items-center gap-2 text-sm font-semibold">
                              <span>{item.system_full_name || '(Sem nome)'}</span>
                              {item.employee_code && (
                                <span className="font-mono text-xs font-normal text-muted-foreground">({item.employee_code})</span>
                              )}
                              <ArrowRight className="h-3.5 w-3.5 text-muted-foreground" />
                              <span className="text-primary">{item.document_full_name}</span>
                            </div>
                            <div className="mt-1 flex flex-wrap items-center gap-1.5">
                              {confidenceBadge(item.match_confidence)}
                              {item.match_reasons.map((reason) => (
                                <Badge key={reason} variant="secondary" className="text-[10px]">
                                  {reason}
                                </Badge>
                              ))}
                              {(item.planned_actions ?? []).map((action) => (
                                <Badge
                                  key={action}
                                  className="bg-primary/10 text-[10px] text-primary hover:bg-primary/10"
                                >
                                  {action}
                                </Badge>
                              ))}
                              <span className="text-[11px] text-muted-foreground">Linha #{item.row_index}</span>
                            </div>
                          </div>
                        </div>

                        <Button
                          size="sm"
                          variant="ghost"
                          className="h-7 px-2 text-xs"
                          onClick={() =>
                            setExpandedAllFields((prev) => ({
                              ...prev,
                              [item.employee_id]: !prev[item.employee_id],
                            }))
                          }
                        >
                          {showAll ? (
                            <>
                              <ChevronUp className="mr-1 h-3.5 w-3.5" /> Só alterações
                            </>
                          ) : (
                            <>
                              <ChevronDown className="mr-1 h-3.5 w-3.5" /> Ver todos os campos
                            </>
                          )}
                        </Button>
                      </div>

                      {visibleChanges.length > 0 ? (
                        <div className="mt-3 overflow-x-auto rounded-md border">
                          <table className="w-full text-xs">
                            <thead className="bg-muted/50 text-left text-[11px] text-muted-foreground">
                              <tr>
                                <th className="w-56 px-3 py-2 font-medium">Campo</th>
                                <th className="w-1/3 px-3 py-2 font-medium">Antes (Sistema)</th>
                                <th className="px-3 py-2 font-medium">Depois (Documento — mandatório, editável)</th>
                              </tr>
                            </thead>
                            <tbody className="divide-y divide-border">
                              {visibleChanges.map((change) => {
                                const beforeVal = item.before[change.field] ?? ''
                                const afterVal = currentEdits[change.field] ?? ''
                                const isModified = beforeVal.trim() !== afterVal.trim()

                                return (
                                  <tr key={change.field} className={isModified ? 'bg-amber-500/[0.04]' : ''}>
                                    <td className="px-2.5 py-1.5 font-medium text-foreground">{change.label}</td>
                                    <td className="px-2.5 py-1.5 text-muted-foreground">
                                      {beforeVal ? (
                                        <span className={isModified ? 'line-through decoration-destructive/60' : ''}>
                                          {beforeVal}
                                        </span>
                                      ) : (
                                        <span className="italic text-muted-foreground/60">(vazio)</span>
                                      )}
                                    </td>
                                    <td className="px-2.5 py-1.5">
                                      {change.field === 'gender' ? (
                                        <select
                                          className="h-7 w-full rounded border border-input bg-background px-2 text-xs"
                                          value={afterVal}
                                          onChange={(e) => handleFieldEdit(item.employee_id, change.field, e.target.value)}
                                        >
                                          {GENDER_OPTIONS.map((opt) => (
                                            <option key={opt.value} value={opt.value}>
                                              {opt.label}
                                            </option>
                                          ))}
                                        </select>
                                      ) : change.field === 'marital_status' ? (
                                        <select
                                          className="h-7 w-full rounded border border-input bg-background px-2 text-xs"
                                          value={afterVal}
                                          onChange={(e) => handleFieldEdit(item.employee_id, change.field, e.target.value)}
                                        >
                                          {MARITAL_OPTIONS.map((opt) => (
                                            <option key={opt.value} value={opt.value}>
                                              {opt.label}
                                            </option>
                                          ))}
                                        </select>
                                      ) : change.field === 'status' ? (
                                        <select
                                          className="h-7 w-full rounded border border-input bg-background px-2 text-xs"
                                          value={afterVal}
                                          onChange={(e) => handleFieldEdit(item.employee_id, change.field, e.target.value)}
                                        >
                                          {STATUS_OPTIONS.map((opt) => (
                                            <option key={opt.value} value={opt.value}>
                                              {opt.label}
                                            </option>
                                          ))}
                                        </select>
                                      ) : (
                                        <Input
                                          type={
                                            ['birth_date', 'id_document_expiry', 'hired_at'].includes(change.field)
                                              ? 'date'
                                              : change.field === 'base_salary'
                                                ? 'number'
                                                : 'text'
                                          }
                                          step={change.field === 'base_salary' ? '0.01' : undefined}
                                          min={change.field === 'base_salary' ? '0' : undefined}
                                          value={afterVal}
                                          onChange={(e) => handleFieldEdit(item.employee_id, change.field, e.target.value)}
                                          className={`h-7 text-xs ${isModified ? 'border-primary/60 font-medium' : ''}`}
                                        />
                                      )}
                                    </td>
                                  </tr>
                                )
                              })}
                            </tbody>
                          </table>
                        </div>
                      ) : (
                        <p className="mt-2 text-xs text-muted-foreground">
                          Dados já alinhados com o documento (clique em "Ver todos os campos" se desejar editar manualmente).
                        </p>
                      )}
                    </div>
                  )
                })
              )}
            </div>
          </div>
        )}

        {/* STEP 3: SAVING */}
        {step === 'saving' && (
          <div className="flex flex-col items-center justify-center py-12 text-center">
            <Loader2 className="mb-3 h-10 w-10 animate-spin text-primary" />
            <p className="text-sm font-medium">A persistir alterações dos funcionários...</p>
          </div>
        )}

        {/* STEP 4: SUCCESS */}
        {step === 'success' && applyResult && (
          <div className="flex min-h-0 flex-1 flex-col gap-4 overflow-y-auto py-2">
            <div className="flex flex-col items-center text-center">
              <CheckCircle2 className="mb-2 h-11 w-11 text-emerald-600" />
              <h3 className="text-base font-semibold">Conciliação concluída com sucesso</h3>
              <p className="mt-1 text-sm text-muted-foreground">
                {applyResult.updated_count} funcionário(s) atualizado(s) · {applyResult.skipped_count} sem alterações pendentes.
              </p>
            </div>

            <div className="grid grid-cols-2 gap-2 sm:grid-cols-5">
              <Card>
                <CardContent className="p-2.5 text-center">
                  <p className="text-[11px] text-muted-foreground">Desativados (salário 0)</p>
                  <p className="text-base font-bold text-amber-600">{applyResult.deactivated_count}</p>
                </CardContent>
              </Card>
              <Card>
                <CardContent className="p-2.5 text-center">
                  <p className="text-[11px] text-muted-foreground">Reativados</p>
                  <p className="text-base font-bold text-emerald-600">{applyResult.reactivated_count}</p>
                </CardContent>
              </Card>
              <Card>
                <CardContent className="p-2.5 text-center">
                  <p className="text-[11px] text-muted-foreground">Contratos criados</p>
                  <p className="text-base font-bold text-primary">{applyResult.contracts_created_count}</p>
                </CardContent>
              </Card>
              <Card>
                <CardContent className="p-2.5 text-center">
                  <p className="text-[11px] text-muted-foreground">Salários atualizados</p>
                  <p className="text-base font-bold text-sky-600">{applyResult.contracts_updated_count}</p>
                </CardContent>
              </Card>
              <Card>
                <CardContent className="p-2.5 text-center">
                  <p className="text-[11px] text-muted-foreground">Contratos desativados</p>
                  <p className="text-base font-bold text-muted-foreground">{applyResult.contracts_deactivated_count}</p>
                </CardContent>
              </Card>
            </div>

            {applyResult.change_logs.length > 0 && (
              <div className="rounded-md border p-3 text-xs">
                <p className="mb-2 font-semibold text-foreground">Resumo claro das alterações aplicadas:</p>
                <ul className="space-y-1.5">
                  {applyResult.change_logs.map((log) => (
                    <li key={log.employee_id} className="rounded bg-muted/40 px-2.5 py-1.5">
                      <span className="font-semibold text-foreground">{log.name}:</span>{' '}
                      <span className="text-muted-foreground">{log.actions.join(' · ')}</span>
                    </li>
                  ))}
                </ul>
              </div>
            )}

            {applyResult.errors.length > 0 && (
              <div className="rounded-md border border-amber-500/40 bg-amber-500/10 p-3 text-xs">
                <p className="mb-1.5 font-semibold text-amber-800 dark:text-amber-300">
                  Registos não atualizados por conflito ({applyResult.errors.length}):
                </p>
                <ul className="list-disc space-y-1 pl-4 text-amber-900 dark:text-amber-200">
                  {applyResult.errors.map((err) => (
                    <li key={err.employee_id}>
                      {err.name ? `${err.name}: ` : ''}
                      {err.message}
                    </li>
                  ))}
                </ul>
              </div>
            )}
          </div>
        )}

        </div>

        <DialogFooter className="border-t bg-muted/20 px-6 py-3.5">
          {step === 'upload' && (
            <Button variant="outline" onClick={() => handleClose(false)}>
              Cancelar
            </Button>
          )}
          {step === 'review' && (
            <div className="flex w-full flex-wrap items-center justify-between gap-2">
              <Button variant="outline" onClick={resetState}>
                Enviar outro ficheiro
              </Button>
              <div className="flex items-center gap-2">
                <span className="text-xs text-muted-foreground">{selectedCount} selecionado(s)</span>
                <Button variant="outline" onClick={() => handleClose(false)}>
                  Cancelar
                </Button>
                <Button onClick={() => void handleApply()} disabled={selectedCount === 0}>
                  <UserCheck className="mr-1.5 h-4 w-4" />
                  Confirmar e Guardar ({selectedCount})
                </Button>
              </div>
            </div>
          )}
          {step === 'success' && (
            <div className="flex gap-2">
              <Button variant="outline" onClick={resetState}>
                Conciliar outro ficheiro
              </Button>
              <Button onClick={() => handleClose(false)}>Fechar</Button>
            </div>
          )}
        </DialogFooter>
      </DialogContent>
    </Dialog>
  )
}
