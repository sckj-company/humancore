import { useMemo, useRef, useState } from 'react'
import {
  AlertTriangle,
  ArrowRight,
  Building2,
  Check,
  CheckCircle2,
  ChevronDown,
  ChevronRight,
  ChevronsUpDown,
  FileSpreadsheet,
  FileText,
  GitCompareArrows,
  Loader2,
  RefreshCw,
  Trash2,
  Upload,
} from 'lucide-react'
import { toast } from 'sonner'
import { api, getApiErrorMessage } from '@/lib/api'
import { cn } from '@/lib/utils'
import { Badge } from '@/components/ui/badge'
import { Button } from '@/components/ui/button'
import { Checkbox } from '@/components/ui/checkbox'
import {
  Command,
  CommandEmpty,
  CommandGroup,
  CommandInput,
  CommandItem,
  CommandList,
} from '@/components/ui/command'
import {
  Dialog,
  DialogContent,
  DialogDescription,
  DialogFooter,
  DialogHeader,
  DialogTitle,
} from '@/components/ui/dialog'
import { Input } from '@/components/ui/input'
import { Popover, PopoverContent, PopoverTrigger } from '@/components/ui/popover'

interface SimpleTenant {
  id: number
  name: string
  tax_id?: string | null
  inss_number?: string | null
}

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

interface BatchCompanyPreviewResult {
  file_index: number
  filename: string
  status: 'ready' | 'needs_tenant' | 'error'
  auto_detected: boolean
  error?: string
  tenant?: { id: number; name: string }
  summary?: {
    total_document_rows: number
    total_system_employees: number
    matched_total: number
    matched_with_changes: number
    matched_without_changes: number
    partial_matches: number
    unmatched_document_rows: number
  }
  items?: ReconciliationItem[]
  unmatched_document_rows?: UnmatchedDocumentRow[]
  field_labels?: Record<string, string>
}

interface BatchPreviewResponse {
  results: BatchCompanyPreviewResult[]
  tenants: SimpleTenant[]
}

interface BatchApplyCompanyResult {
  tenant_id: number
  tenant_name: string
  updated_count: number
  skipped_count: number
  errors: Array<{ employee_id?: number; name?: string; message: string }>
}

interface BatchApplyResponse {
  total_companies: number
  total_updated_count: number
  total_skipped_count: number
  total_errors: number
  results: BatchApplyCompanyResult[]
}

interface QueuedFile {
  id: string
  file: File
  tenantId: string // 'auto' or stringified tenant id
}

interface Props {
  open: boolean
  onOpenChange: (open: boolean) => void
  tenants?: SimpleTenant[]
  onSuccess?: () => void
}

function TenantSearchSelect({
  value,
  onChange,
  tenants,
  allowAuto = false,
  placeholder = 'Selecionar empresa...',
  className,
}: {
  value: string
  onChange: (val: string) => void
  tenants: SimpleTenant[]
  allowAuto?: boolean
  placeholder?: string
  className?: string
}) {
  const [open, setOpen] = useState(false)

  const selectedLabel = useMemo(() => {
    if (allowAuto && value === 'auto') {
      return 'Automático (detetar do documento)'
    }
    const found = tenants.find((t) => String(t.id) === value)
    return found ? found.name : placeholder
  }, [allowAuto, value, tenants, placeholder])

  return (
    <Popover open={open} onOpenChange={setOpen} modal={true}>
      <PopoverTrigger asChild>
        <Button
          type="button"
          variant="outline"
          role="combobox"
          aria-expanded={open}
          className={cn('h-9 w-80 justify-between font-normal text-xs', className)}
        >
          <span className="truncate">{selectedLabel}</span>
          <ChevronsUpDown className="ml-2 h-3.5 w-3.5 shrink-0 opacity-50" />
        </Button>
      </PopoverTrigger>
      <PopoverContent className="w-80 p-0" align="end">
        <Command>
          <CommandInput placeholder="Pesquisar empresa, NIF ou NISS..." className="h-9 text-xs" />
          <CommandList className="max-h-64">
            <CommandEmpty>Nenhuma empresa encontrada.</CommandEmpty>
            <CommandGroup>
              {allowAuto && (
                <CommandItem
                  value="automatico detetar do documento"
                  onSelect={() => {
                    onChange('auto')
                    setOpen(false)
                  }}
                >
                  <Check className={cn('mr-2 h-3.5 w-3.5', value === 'auto' ? 'opacity-100' : 'opacity-0')} />
                  <span className="text-xs font-medium">Automático (detetar do documento)</span>
                </CommandItem>
              )}
              {tenants.map((t) => {
                const searchText = [t.name, t.tax_id ?? '', t.inss_number ?? ''].filter(Boolean).join(' ')
                const isSelected = value === String(t.id)
                return (
                  <CommandItem
                    key={t.id}
                    value={searchText}
                    onSelect={() => {
                      onChange(String(t.id))
                      setOpen(false)
                    }}
                  >
                    <Check className={cn('mr-2 h-3.5 w-3.5 shrink-0', isSelected ? 'opacity-100' : 'opacity-0')} />
                    <div className="min-w-0 flex-1">
                      <p className="truncate text-xs font-medium">{t.name}</p>
                      {(t.tax_id || t.inss_number) && (
                        <p className="truncate text-[10px] text-muted-foreground">
                          {[t.tax_id ? `NIF: ${t.tax_id}` : '', t.inss_number ? `INSS: ${t.inss_number}` : '']
                            .filter(Boolean)
                            .join(' • ')}
                        </p>
                      )}
                    </div>
                  </CommandItem>
                )
              })}
            </CommandGroup>
          </CommandList>
        </Command>
      </PopoverContent>
    </Popover>
  )
}

export function BatchEmployeeReconciliationModal({ open, onOpenChange, tenants = [], onSuccess }: Props) {
  const fileInputRef = useRef<HTMLInputElement>(null)
  const [step, setStep] = useState<'upload' | 'review' | 'saving' | 'success'>('upload')
  const [queuedFiles, setQueuedFiles] = useState<QueuedFile[]>([])
  const [loading, setLoading] = useState(false)
  const [errorMessage, setErrorMessage] = useState<string | null>(null)

  const [results, setResults] = useState<BatchCompanyPreviewResult[]>([])
  const [availableTenants, setAvailableTenants] = useState<SimpleTenant[]>(() => tenants ?? [])
  const [expandedCompanies, setExpandedCompanies] = useState<Record<number, boolean>>({})
  const [selectedCompanies, setSelectedCompanies] = useState<Record<number, boolean>>({})
  const [selectedEmployees, setSelectedEmployees] = useState<Record<number, Record<number, boolean>>>({})
  const [editedValues, setEditedValues] = useState<Record<number, Record<number, Record<string, string>>>>({})
  const [manualTenantSelection, setManualTenantSelection] = useState<Record<number, string>>({})
  const [retryingFileIdx, setRetryingFileIdx] = useState<number | null>(null)
  const [approvedCompanies, setApprovedCompanies] = useState<Record<number, BatchApplyCompanyResult>>({})
  const [approvingSingleIdx, setApprovingSingleIdx] = useState<number | null>(null)
  const [applySummary, setApplySummary] = useState<BatchApplyResponse | null>(null)

  const resetState = () => {
    setStep('upload')
    setQueuedFiles([])
    setLoading(false)
    setErrorMessage(null)
    setResults([])
    setExpandedCompanies({})
    setSelectedCompanies({})
    setSelectedEmployees({})
    setEditedValues({})
    setManualTenantSelection({})
    setRetryingFileIdx(null)
    setApprovedCompanies({})
    setApprovingSingleIdx(null)
    setApplySummary(null)
  }

  const handleOpenChange = (nextOpen: boolean) => {
    if (!nextOpen) {
      resetState()
    } else {
      setAvailableTenants(tenants ?? [])
    }
    onOpenChange(nextOpen)
  }

  const addFiles = (fileList: FileList | null) => {
    if (!fileList || fileList.length === 0) return
    const next: QueuedFile[] = []
    for (let i = 0; i < fileList.length; i++) {
      const f = fileList[i]
      next.push({
        id: `${f.name}-${f.size}-${Date.now()}-${i}`,
        file: f,
        tenantId: 'auto',
      })
    }
    setQueuedFiles((prev) => [...prev, ...next])
    setErrorMessage(null)
  }

  const handleAnalyzeBatch = async () => {
    if (queuedFiles.length === 0) {
      toast.error('Adicione pelo menos um ficheiro (PDF ou Excel) para comparar.')
      return
    }

    setLoading(true)
    setErrorMessage(null)
    try {
      const formData = new FormData()
      queuedFiles.forEach((qf, idx) => {
        formData.append(`files[${idx}]`, qf.file)
        formData.append(`tenant_ids[${idx}]`, qf.tenantId === 'auto' ? '' : qf.tenantId)
      })

      const res = await api.upload<BatchPreviewResponse>(
        'superadmin/employees/reconciliation/batch-preview',
        formData,
      )

      const nextExpanded: Record<number, boolean> = {}
      const nextSelectedCompanies: Record<number, boolean> = {}
      const nextSelectedEmps: Record<number, Record<number, boolean>> = {}
      const nextEdited: Record<number, Record<number, Record<string, string>>> = {}

      for (const item of res.results) {
        if (item.status === 'ready' && item.items) {
          const hasChanges = (item.summary?.matched_with_changes ?? 0) > 0
          nextSelectedCompanies[item.file_index] = hasChanges
          nextExpanded[item.file_index] = hasChanges || item.items.length <= 10
          const empSel: Record<number, boolean> = {}
          const empEdits: Record<number, Record<string, string>> = {}
          for (const row of item.items) {
            empSel[row.employee_id] = row.has_changes
            empEdits[row.employee_id] = { ...row.after }
          }
          nextSelectedEmps[item.file_index] = empSel
          nextEdited[item.file_index] = empEdits
        } else {
          nextExpanded[item.file_index] = true
        }
      }

      if (res.tenants?.length) {
        setAvailableTenants(res.tenants)
      }
      setResults(res.results)
      setExpandedCompanies(nextExpanded)
      setSelectedCompanies(nextSelectedCompanies)
      setSelectedEmployees(nextSelectedEmps)
      setEditedValues(nextEdited)
      setApprovedCompanies({})
      setStep('review')
    } catch (err: unknown) {
      setErrorMessage(getApiErrorMessage(err, 'Erro ao analisar os ficheiros em lote.'))
    } finally {
      setLoading(false)
    }
  }

  const handleRetryWithTenant = async (fileIndex: number) => {
    const chosenTenantId = manualTenantSelection[fileIndex]
    const qf = queuedFiles[fileIndex]
    if (!chosenTenantId || !qf) {
      toast.error('Selecione a empresa para este ficheiro.')
      return
    }

    setRetryingFileIdx(fileIndex)
    try {
      const formData = new FormData()
      formData.append('file', qf.file)
      const preview = await api.upload<{
        tenant: { id: number; name: string }
        summary: BatchCompanyPreviewResult['summary']
        items: ReconciliationItem[]
        unmatched_document_rows: UnmatchedDocumentRow[]
        field_labels: Record<string, string>
      }>(`superadmin/tenants/${chosenTenantId}/employees/reconciliation/preview`, formData)

      const updated: BatchCompanyPreviewResult = {
        file_index: fileIndex,
        filename: qf.file.name,
        status: 'ready',
        auto_detected: false,
        tenant: preview.tenant,
        summary: preview.summary,
        items: preview.items,
        unmatched_document_rows: preview.unmatched_document_rows,
        field_labels: preview.field_labels,
      }

      setResults((prev) => prev.map((r) => (r.file_index === fileIndex ? updated : r)))

      const empSel: Record<number, boolean> = {}
      const empEdits: Record<number, Record<string, string>> = {}
      for (const row of preview.items) {
        empSel[row.employee_id] = row.has_changes
        empEdits[row.employee_id] = { ...row.after }
      }
      setSelectedEmployees((prev) => ({ ...prev, [fileIndex]: empSel }))
      setEditedValues((prev) => ({ ...prev, [fileIndex]: empEdits }))
      setSelectedCompanies((prev) => ({
        ...prev,
        [fileIndex]: (preview.summary?.matched_with_changes ?? 0) > 0,
      }))
      toast.success(`"${qf.file.name}" analisado para ${preview.tenant.name}.`)
    } catch (err: unknown) {
      toast.error(getApiErrorMessage(err, 'Erro ao analisar o ficheiro para a empresa selecionada.'))
    } finally {
      setRetryingFileIdx(null)
    }
  }

  const handleFieldEdit = (fileIndex: number, employeeId: number, field: string, value: string) => {
    setEditedValues((prev) => {
      const companyEdits = { ...(prev[fileIndex] ?? {}) }
      const nextEmp = { ...(companyEdits[employeeId] ?? {}), [field]: value }
      if (field === 'base_salary' && value.trim() !== '' && !Number.isNaN(Number(value))) {
        nextEmp.status = Number(value) <= 0 ? 'inactive' : 'active'
      }
      companyEdits[employeeId] = nextEmp
      return { ...prev, [fileIndex]: companyEdits }
    })
    setSelectedEmployees((prev) => ({
      ...prev,
      [fileIndex]: { ...(prev[fileIndex] ?? {}), [employeeId]: true },
    }))
    setSelectedCompanies((prev) => ({ ...prev, [fileIndex]: true }))
  }

  const buildCompanyUpdates = (res: BatchCompanyPreviewResult) => {
    if (!res.tenant || !res.items) return null
    const empSel = selectedEmployees[res.file_index] ?? {}
    const compEdits = editedValues[res.file_index] ?? {}
    const updates = res.items
      .filter((item) => empSel[item.employee_id])
      .map((item) => ({
        employee_id: item.employee_id,
        fields: compEdits[item.employee_id] ?? item.after,
      }))
    if (updates.length === 0) return null
    return { tenant_id: res.tenant.id, updates }
  }

  const selectedReadyCount = useMemo(() => {
    return results.filter((r) => {
      if (r.status !== 'ready' || approvedCompanies[r.file_index]) return false
      if (!selectedCompanies[r.file_index]) return false
      return buildCompanyUpdates(r) !== null
    }).length
  }, [results, selectedCompanies, selectedEmployees, editedValues, approvedCompanies])

  const handleApproveSingleCompany = async (res: BatchCompanyPreviewResult) => {
    const payload = buildCompanyUpdates(res)
    if (!payload) {
      toast.error('Selecione pelo menos um funcionário com alterações nesta empresa.')
      return
    }

    setApprovingSingleIdx(res.file_index)
    try {
      const applyRes = await api.post<BatchApplyResponse>(
        'superadmin/employees/reconciliation/batch-apply',
        { companies: [payload] },
      )
      const companyRes = applyRes.results[0]
      if (companyRes) {
        setApprovedCompanies((prev) => ({ ...prev, [res.file_index]: companyRes }))
        toast.success(`${companyRes.tenant_name}: ${companyRes.updated_count} funcionário(s) atualizado(s).`)
        onSuccess?.()
      }
    } catch (err: unknown) {
      toast.error(getApiErrorMessage(err, 'Erro ao aprovar conciliação desta empresa.'))
    } finally {
      setApprovingSingleIdx(null)
    }
  }

  const handleApproveAllSelected = async () => {
    const companiesPayload = results
      .filter((r) => r.status === 'ready' && !approvedCompanies[r.file_index] && selectedCompanies[r.file_index])
      .map((r) => buildCompanyUpdates(r))
      .filter((p): p is { tenant_id: number; updates: Array<{ employee_id: number; fields: Record<string, string> }> } => p !== null)

    if (companiesPayload.length === 0) {
      toast.error('Selecione pelo menos uma empresa com funcionários marcados para aprovar.')
      return
    }

    setStep('saving')
    setErrorMessage(null)
    try {
      const applyRes = await api.post<BatchApplyResponse>(
        'superadmin/employees/reconciliation/batch-apply',
        { companies: companiesPayload },
      )
      setApplySummary(applyRes)
      setStep('success')
      if (applyRes.total_updated_count > 0) {
        toast.success(
          `${applyRes.total_companies} empresa(s) processada(s) — ${applyRes.total_updated_count} funcionário(s) atualizado(s).`,
        )
        onSuccess?.()
      }
    } catch (err: unknown) {
      setErrorMessage(getApiErrorMessage(err, 'Erro ao aprovar as conciliações em lote.'))
      setStep('review')
    }
  }

  const tenantListForSelect = (availableTenants?.length ?? 0) > 0 ? availableTenants : (tenants ?? [])

  return (
    <Dialog open={open} onOpenChange={handleOpenChange}>
      <DialogContent className="flex max-h-[92vh] w-[96vw] max-w-[96vw] flex-col overflow-hidden p-0 sm:max-w-[96vw] xl:max-w-[1400px]">
        <DialogHeader className="border-b px-6 py-4">
          <DialogTitle className="flex items-center gap-2 text-lg">
            <GitCompareArrows className="h-5 w-5 text-primary" />
            Conciliação em Lote por Empresa
          </DialogTitle>
          <DialogDescription>
            Carregue vários ficheiros (PDF ou Excel/CSV) de diferentes empresas de uma só vez. O sistema identifica cada
            empresa, compara os funcionários (com o documento enviado como fonte mandatória) e permite aprovar empresa a
            empresa ou todas de uma só vez.
          </DialogDescription>
        </DialogHeader>

        <div className="flex-1 overflow-y-auto px-6 py-4">
          {errorMessage && (
            <div className="mb-4 flex items-start gap-2 rounded-md border border-destructive/40 bg-destructive/10 p-3 text-sm text-destructive">
              <AlertTriangle className="mt-0.5 h-4 w-4 shrink-0" />
              <span>{errorMessage}</span>
            </div>
          )}

          {step === 'upload' && (
            <div className="space-y-4">
              <div
                className="flex cursor-pointer flex-col items-center justify-center rounded-xl border-2 border-dashed border-muted-foreground/30 bg-muted/20 p-8 text-center transition-colors hover:border-primary/60 hover:bg-muted/40"
                onClick={() => fileInputRef.current?.click()}
                onDragOver={(e) => e.preventDefault()}
                onDrop={(e) => {
                  e.preventDefault()
                  addFiles(e.dataTransfer.files)
                }}
              >
                <Upload className="mb-3 h-10 w-10 text-primary/70" />
                <p className="text-sm font-medium">
                  Clique para selecionar ou arraste os ficheiros de várias empresas
                </p>
                <p className="mt-1 text-xs text-muted-foreground">
                  Suporta múltiplos ficheiros PDF (ex.: Folhas do INSS Virtual), Excel (.xlsx, .xls) e CSV.
                </p>
                <input
                  ref={fileInputRef}
                  type="file"
                  multiple
                  accept=".xlsx,.xls,.csv,.pdf"
                  className="hidden"
                  onChange={(e) => {
                    addFiles(e.target.files)
                    e.target.value = ''
                  }}
                />
              </div>

              {queuedFiles.length > 0 && (
                <div className="space-y-2">
                  <div className="flex items-center justify-between">
                    <h3 className="text-sm font-semibold">
                      Ficheiros selecionados ({queuedFiles.length})
                    </h3>
                    <Button
                      size="sm"
                      variant="ghost"
                      className="h-7 text-xs text-muted-foreground"
                      onClick={() => setQueuedFiles([])}
                    >
                      Limpar lista
                    </Button>
                  </div>

                  <div className="divide-y rounded-lg border">
                    {queuedFiles.map((qf, idx) => {
                      const isPdf = qf.file.name.toLowerCase().endsWith('.pdf')
                      return (
                        <div key={qf.id} className="flex flex-wrap items-center justify-between gap-3 p-3">
                          <div className="flex min-w-0 items-center gap-2.5">
                            {isPdf ? (
                              <FileText className="h-4 w-4 shrink-0 text-red-500" />
                            ) : (
                              <FileSpreadsheet className="h-4 w-4 shrink-0 text-emerald-600" />
                            )}
                            <span className="truncate text-sm font-medium">{qf.file.name}</span>
                            <span className="text-xs text-muted-foreground">
                              ({Math.max(1, Math.round(qf.file.size / 1024))} KB)
                            </span>
                          </div>

                          <div className="flex items-center gap-2">
                            <TenantSearchSelect
                              value={qf.tenantId}
                              onChange={(val) =>
                                setQueuedFiles((prev) =>
                                  prev.map((item, i) => (i === idx ? { ...item, tenantId: val } : item)),
                                )
                              }
                              tenants={tenantListForSelect}
                              allowAuto={true}
                              className="w-80 sm:w-96"
                            />

                            <Button
                              size="icon"
                              variant="ghost"
                              className="h-8 w-8 text-muted-foreground hover:text-destructive"
                              onClick={() =>
                                setQueuedFiles((prev) => prev.filter((_, i) => i !== idx))
                              }
                            >
                              <Trash2 className="h-4 w-4" />
                            </Button>
                          </div>
                        </div>
                      )
                    })}
                  </div>
                </div>
              )}
            </div>
          )}

          {step === 'review' && (
            <div className="space-y-4">
              <div className="flex flex-wrap items-center justify-between gap-2 rounded-lg border bg-muted/30 p-3">
                <div className="flex flex-wrap items-center gap-3 text-sm">
                  <span>
                    <strong>{results.length}</strong> ficheiro(s) analisado(s)
                  </span>
                  <span className="text-muted-foreground">•</span>
                  <span>
                    <strong>{results.filter((r) => r.status === 'ready').length}</strong> empresa(s) pronta(s)
                  </span>
                  <span className="text-muted-foreground">•</span>
                  <span className="text-primary">
                    <strong>{selectedReadyCount}</strong> selecionada(s) para aprovar em lote
                  </span>
                </div>

                <div className="flex flex-wrap items-center gap-2">
                  <Button
                    size="sm"
                    variant="ghost"
                    onClick={() => {
                      const allExpanded = results.every((r) => expandedCompanies[r.file_index])
                      const next: Record<number, boolean> = {}
                      for (const r of results) {
                        next[r.file_index] = !allExpanded
                      }
                      setExpandedCompanies(next)
                    }}
                  >
                    {results.every((r) => expandedCompanies[r.file_index]) ? 'Recolher todas' : 'Expandir todas'}
                  </Button>
                  <Button
                    size="sm"
                    variant="outline"
                    onClick={() => {
                      setStep('upload')
                      setResults([])
                    }}
                  >
                    Carregar outros ficheiros
                  </Button>
                </div>
              </div>

              <div className="space-y-3">
                {results.map((res) => {
                  const isExpanded = Boolean(expandedCompanies[res.file_index])
                  const approved = approvedCompanies[res.file_index]
                  const empSel = selectedEmployees[res.file_index] ?? {}
                  const compEdits = editedValues[res.file_index] ?? {}
                  const selectedEmpCount = (res.items ?? []).filter((it) => empSel[it.employee_id]).length

                  return (
                    <div key={res.file_index} className="rounded-lg border bg-card">
                      <div className="flex flex-wrap items-center justify-between gap-3 p-3.5">
                        <div className="flex items-center gap-2.5">
                          {res.status === 'ready' && !approved && (
                            <Checkbox
                              checked={Boolean(selectedCompanies[res.file_index])}
                              onCheckedChange={(checked) =>
                                setSelectedCompanies((prev) => ({
                                  ...prev,
                                  [res.file_index]: Boolean(checked),
                                }))
                              }
                            />
                          )}
                          <button
                            type="button"
                            className="flex items-center gap-2 text-left"
                            onClick={() =>
                              setExpandedCompanies((prev) => ({
                                ...prev,
                                [res.file_index]: !prev[res.file_index],
                              }))
                            }
                          >
                            {isExpanded ? (
                              <ChevronDown className="h-4 w-4 text-muted-foreground" />
                            ) : (
                              <ChevronRight className="h-4 w-4 text-muted-foreground" />
                            )}
                            <Building2 className="h-4 w-4 text-primary" />
                            <div>
                              <div className="flex flex-wrap items-center gap-2">
                                <span className="font-semibold text-sm">
                                  {res.tenant?.name ?? res.filename}
                                </span>
                                {res.tenant && (
                                  <span className="text-xs text-muted-foreground">({res.filename})</span>
                                )}
                                {res.auto_detected && (
                                  <Badge variant="secondary" className="text-[10px]">
                                    Detetada automaticamente
                                  </Badge>
                                )}
                                {approved && (
                                  <Badge className="bg-emerald-600 text-[10px] text-white">
                                    Aprovada ({approved.updated_count} atualizados)
                                  </Badge>
                                )}
                              </div>
                              {res.summary && (
                                <div className="mt-0.5 flex flex-wrap items-center gap-2 text-xs text-muted-foreground">
                                  <span>{res.summary.total_document_rows} no documento</span>
                                  <span>•</span>
                                  <span className={res.summary.matched_with_changes > 0 ? 'font-medium text-amber-600' : ''}>
                                    {res.summary.matched_with_changes} com alterações
                                  </span>
                                  <span>•</span>
                                  <span>{res.summary.matched_without_changes} alinhados</span>
                                  {res.summary.unmatched_document_rows > 0 && (
                                    <>
                                      <span>•</span>
                                      <span className="text-destructive">
                                        {res.summary.unmatched_document_rows} não encontrados
                                      </span>
                                    </>
                                  )}
                                </div>
                              )}
                            </div>
                          </button>
                        </div>

                        {res.status === 'ready' && !approved && (
                          <Button
                            size="sm"
                            variant="outline"
                            disabled={approvingSingleIdx === res.file_index || selectedEmpCount === 0}
                            onClick={() => void handleApproveSingleCompany(res)}
                          >
                            {approvingSingleIdx === res.file_index ? (
                              <Loader2 className="mr-1.5 h-3.5 w-3.5 animate-spin" />
                            ) : (
                              <CheckCircle2 className="mr-1.5 h-3.5 w-3.5 text-emerald-600" />
                            )}
                            Aprovar esta empresa ({selectedEmpCount})
                          </Button>
                        )}
                      </div>

                      {isExpanded && res.status !== 'ready' && (
                        <div className="border-t bg-muted/20 p-4">
                          <div className="flex flex-wrap items-center justify-between gap-3">
                            <div className="flex items-start gap-2 text-sm text-amber-700">
                              <AlertTriangle className="mt-0.5 h-4 w-4 shrink-0" />
                              <span>{res.error}</span>
                            </div>

                            <div className="flex flex-wrap items-center gap-2">
                              <TenantSearchSelect
                                value={manualTenantSelection[res.file_index] ?? ''}
                                onChange={(val) =>
                                  setManualTenantSelection((prev) => ({ ...prev, [res.file_index]: val }))
                                }
                                tenants={tenantListForSelect}
                                allowAuto={false}
                                placeholder="Pesquisar e selecionar empresa..."
                                className="w-80 sm:w-96"
                              />
                              <Button
                                size="sm"
                                disabled={!manualTenantSelection[res.file_index] || retryingFileIdx === res.file_index}
                                onClick={() => void handleRetryWithTenant(res.file_index)}
                              >
                                {retryingFileIdx === res.file_index ? (
                                  <Loader2 className="mr-1.5 h-3.5 w-3.5 animate-spin" />
                                ) : (
                                  <RefreshCw className="mr-1.5 h-3.5 w-3.5" />
                                )}
                                Comparar
                              </Button>
                            </div>
                          </div>
                        </div>
                      )}

                      {isExpanded && res.status === 'ready' && res.items && (
                        <div className="space-y-3 border-t p-4">
                          {res.items.length === 0 ? (
                            <p className="text-xs text-muted-foreground">
                              Nenhum funcionário do sistema correspondeu às linhas deste documento.
                            </p>
                          ) : (
                            <div className="space-y-2.5">
                              {res.items.map((item) => {
                                const currentEdits = compEdits[item.employee_id] ?? item.after
                                const visibleChanges = item.changes.filter(
                                  (c) =>
                                    c.changed ||
                                    (item.before[c.field] ?? '').trim() !== (currentEdits[c.field] ?? '').trim(),
                                )

                                return (
                                  <div
                                    key={item.employee_id}
                                    className={`rounded-md border p-3 ${
                                      empSel[item.employee_id] ? 'border-primary/40 bg-primary/[0.02]' : ''
                                    }`}
                                  >
                                    <div className="flex flex-wrap items-center justify-between gap-2">
                                      <div className="flex items-center gap-2">
                                        <Checkbox
                                          disabled={Boolean(approved)}
                                          checked={Boolean(empSel[item.employee_id])}
                                          onCheckedChange={(checked) =>
                                            setSelectedEmployees((prev) => ({
                                              ...prev,
                                              [res.file_index]: {
                                                ...(prev[res.file_index] ?? {}),
                                                [item.employee_id]: Boolean(checked),
                                              },
                                            }))
                                          }
                                        />
                                        <span className="text-sm font-medium">{item.system_full_name}</span>
                                        <ArrowRight className="h-3.5 w-3.5 text-muted-foreground" />
                                        <span className="text-sm font-medium text-primary">
                                          {item.document_full_name}
                                        </span>
                                      </div>

                                      <div className="flex flex-wrap items-center gap-1">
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
                                      </div>
                                    </div>

                                    {visibleChanges.length > 0 && (
                                      <div className="mt-2 overflow-x-auto rounded border">
                                        <table className="w-full text-xs">
                                          <thead className="bg-muted/50 text-left text-[11px] text-muted-foreground">
                                            <tr>
                                              <th className="w-48 px-2.5 py-1.5 font-medium">Campo</th>
                                              <th className="w-1/3 px-2.5 py-1.5 font-medium">Antes (Sistema)</th>
                                              <th className="px-2.5 py-1.5 font-medium">
                                                Depois (Documento — mandatório, editável)
                                              </th>
                                            </tr>
                                          </thead>
                                          <tbody className="divide-y">
                                            {visibleChanges.map((change) => {
                                              const beforeVal = item.before[change.field] ?? ''
                                              const afterVal = currentEdits[change.field] ?? ''
                                              return (
                                                <tr key={change.field}>
                                                  <td className="px-2.5 py-1.5 font-medium">{change.label}</td>
                                                  <td className="px-2.5 py-1.5 text-muted-foreground">
                                                    {beforeVal || '—'}
                                                  </td>
                                                  <td className="px-2.5 py-1.5">
                                                    <Input
                                                      disabled={Boolean(approved)}
                                                      value={afterVal}
                                                      onChange={(e) =>
                                                        handleFieldEdit(
                                                          res.file_index,
                                                          item.employee_id,
                                                          change.field,
                                                          e.target.value,
                                                        )
                                                      }
                                                      className="h-7 text-xs"
                                                    />
                                                  </td>
                                                </tr>
                                              )
                                            })}
                                          </tbody>
                                        </table>
                                      </div>
                                    )}
                                  </div>
                                )
                              })}
                            </div>
                          )}
                        </div>
                      )}
                    </div>
                  )
                })}
              </div>
            </div>
          )}

          {step === 'saving' && (
            <div className="flex flex-col items-center justify-center py-12 text-center">
              <Loader2 className="mb-3 h-8 w-8 animate-spin text-primary" />
              <p className="text-sm font-medium">A aprovar e aplicar atualizações por empresa...</p>
            </div>
          )}

          {step === 'success' && applySummary && (
            <div className="space-y-4">
              <div className="flex items-center gap-3 rounded-lg border border-emerald-500/30 bg-emerald-500/10 p-4 text-emerald-700">
                <CheckCircle2 className="h-6 w-6 shrink-0" />
                <div>
                  <p className="font-semibold">
                    Conciliação em lote concluída ({applySummary.total_companies} empresa(s))
                  </p>
                  <p className="text-xs">
                    {applySummary.total_updated_count} funcionário(s) atualizado(s), {applySummary.total_skipped_count}{' '}
                    ignorado(s), {applySummary.total_errors} erro(s).
                  </p>
                </div>
              </div>

              <div className="divide-y rounded-lg border">
                {applySummary.results.map((cr) => (
                  <div key={cr.tenant_id} className="flex flex-wrap items-center justify-between gap-2 p-3 text-sm">
                    <span className="font-medium">{cr.tenant_name}</span>
                    <div className="flex items-center gap-2 text-xs">
                      <Badge variant="secondary">{cr.updated_count} atualizados</Badge>
                      {cr.errors.length > 0 && (
                        <Badge variant="destructive">{cr.errors.length} erro(s)</Badge>
                      )}
                    </div>
                  </div>
                ))}
              </div>
            </div>
          )}
        </div>

        <DialogFooter className="border-t px-6 py-3">
          {step === 'upload' && (
            <>
              <Button variant="outline" onClick={() => handleOpenChange(false)}>
                Cancelar
              </Button>
              <Button disabled={loading || queuedFiles.length === 0} onClick={() => void handleAnalyzeBatch()}>
                {loading && <Loader2 className="mr-2 h-4 w-4 animate-spin" />}
                Analisar e Comparar Tudo ({queuedFiles.length})
              </Button>
            </>
          )}

          {step === 'review' && (
            <>
              <Button variant="outline" onClick={() => handleOpenChange(false)}>
                Fechar
              </Button>
              <Button
                disabled={selectedReadyCount === 0}
                onClick={() => void handleApproveAllSelected()}
              >
                <CheckCircle2 className="mr-2 h-4 w-4" />
                Aprovar Todas Selecionadas ({selectedReadyCount})
              </Button>
            </>
          )}

          {step === 'success' && (
            <Button onClick={() => handleOpenChange(false)}>
              Concluir
            </Button>
          )}
        </DialogFooter>
      </DialogContent>
    </Dialog>
  )
}
