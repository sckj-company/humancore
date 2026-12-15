import { useEffect, useState } from 'react'
import { useSearchParams } from 'react-router-dom'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { FileText, Loader2, Pencil, Plus, Trash2 } from 'lucide-react'
import { toast } from 'sonner'
import { api, getApiErrorMessage } from '@/lib/api'
import { useAuthStore, hasAnyRole } from '@/stores/auth-store'
import { Card, CardContent } from '@/components/ui/card'
import { Button } from '@/components/ui/button'
import { Badge } from '@/components/ui/badge'
import { Checkbox } from '@/components/ui/checkbox'
import { Input } from '@/components/ui/input'
import { Label } from '@/components/ui/label'
import { Textarea } from '@/components/ui/textarea'
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select'
import {
  Dialog,
  DialogContent,
  DialogDescription,
  DialogFooter,
  DialogHeader,
  DialogTitle,
} from '@/components/ui/dialog'
import { PageHeader, LoadingState, EmptyState, ErrorState } from '@/components/shared/page-header'
import { EmployeeCombobox } from '@/components/shared/employee-combobox'
import { ReportExportBar } from '@/components/shared/report-export-bar'
import { PdfLanguageDialog, usePdfLanguagePrompt, type PdfLanguage } from '@/components/shared/pdf-language-dialog'
import { AssetDocumentActions } from '@/features/assets/asset-document-actions'
import type { Paginated } from '@/types'

interface AssetRow {
  id: number
  employee_id: number
  receipt_batch_code?: string | null
  name: string
  category: string
  category_label: string
  asset_code?: string | null
  serial_number?: string | null
  brand_model?: string | null
  condition: string
  condition_label: string
  status: string
  status_label: string
  estimated_value: number
  chargeable_amount: number
  deduct_on_termination?: boolean
  assigned_at?: string | null
  notes?: string | null
  has_signed_document?: boolean
  signed_document_name?: string | null
  signed_document_url?: string | null
  employee?: { id: number; full_name: string; employee_code: string } | null
}

interface BatchAssignResponse {
  ids?: number[]
  receipt_batch_code?: string
  employee_id?: number
}

interface DraftAssetItem {
  name: string
  category: string
  brand_model: string
  asset_code: string
  serial_number: string
  condition: string
  estimated_value: string
  notes: string
}

const createEmptyItem = (): DraftAssetItem => ({
  name: '',
  category: 'computer',
  brand_model: '',
  asset_code: '',
  serial_number: '',
  condition: 'good',
  estimated_value: '',
  notes: '',
})

const categoryLabels: Record<string, string> = {
  computer: 'Computador / Portátil',
  phone: 'Telemóvel / Tablet',
  vehicle: 'Viatura / Motorizada',
  uniform: 'Fardamento / EPI',
  tool: 'Ferramenta / Equipamento Técnico',
  furniture: 'Mobiliário',
  access_card: 'Cartão de Acesso / Chaves',
  other: 'Outro Activo',
}

const conditionLabels: Record<string, string> = {
  new: 'Novo',
  good: 'Bom estado',
  fair: 'Uso normal / Razoável',
  damaged: 'Danificado / Avariado',
  lost: 'Extraviado / Perdido',
}

const statusLabels: Record<string, string> = {
  assigned: 'Atribuído / Em posse',
  returned: 'Devolvido',
  damaged_pending: 'Danificado (Pendente)',
  lost_unreturned: 'Extraviado / Não devolvido',
  maintenance: 'Em manutenção',
}

export function AssetsPage() {
  const [searchParams, setSearchParams] = useSearchParams()
  const qc = useQueryClient()
  const user = useAuthStore((s) => s.user)
  const canManage = hasAnyRole(user, ['super-admin', 'admin', 'hr-manager', 'manager'])

  const [search, setSearch] = useState('')
  const [employeeId, setEmployeeId] = useState(() => searchParams.get('employee_id') ?? '')
  const [statusFilter, setStatusFilter] = useState('all')
  const [categoryFilter, setCategoryFilter] = useState('all')
  const [selectedIds, setSelectedIds] = useState<number[]>([])
  const [dialogOpen, setDialogOpen] = useState(false)
  const [editing, setEditing] = useState<AssetRow | null>(null)
  const [downloadingBatchReceipt, setDownloadingBatchReceipt] = useState(false)
  const pdfPrompt = usePdfLanguagePrompt()

  const [form, setForm] = useState({
    employee_id: '',
    name: '',
    category: 'computer',
    brand_model: '',
    asset_code: '',
    serial_number: '',
    condition: 'good',
    status: 'assigned',
    estimated_value: '',
    assigned_at: new Date().toISOString().slice(0, 10),
    deduct_on_termination: true,
    notes: '',
  })

  const [items, setItems] = useState<DraftAssetItem[]>([createEmptyItem()])

  useEffect(() => {
    const paramEmp = searchParams.get('employee_id') ?? ''
    setEmployeeId(paramEmp)
    setForm((p) => ({ ...p, employee_id: paramEmp }))
  }, [searchParams])

  const query = useQuery({
    queryKey: ['assets-global', search, employeeId, statusFilter, categoryFilter],
    queryFn: () =>
      api.get<Paginated<AssetRow>>('assets', {
        search: search || undefined,
        employee_id: employeeId ? Number(employeeId) : undefined,
        status: statusFilter !== 'all' ? statusFilter : undefined,
        category: categoryFilter !== 'all' ? categoryFilter : undefined,
        per_page: 30,
      }),
  })

  const openCreate = () => {
    setEditing(null)
    setForm({
      employee_id: employeeId || '',
      name: '',
      category: 'computer',
      brand_model: '',
      asset_code: '',
      serial_number: '',
      condition: 'good',
      status: 'assigned',
      estimated_value: '',
      assigned_at: new Date().toISOString().slice(0, 10),
      deduct_on_termination: true,
      notes: '',
    })
    setItems([createEmptyItem()])
    setDialogOpen(true)
  }

  const openEdit = (item: AssetRow) => {
    setEditing(item)
    setForm({
      employee_id: String(item.employee_id),
      name: item.name,
      category: categoryLabels[item.category] ? item.category : 'other',
      brand_model: item.brand_model ?? '',
      asset_code: item.asset_code ?? '',
      serial_number: item.serial_number ?? '',
      condition: conditionLabels[item.condition] ? item.condition : 'good',
      status: item.status,
      estimated_value: String(item.estimated_value ?? ''),
      assigned_at: item.assigned_at ?? new Date().toISOString().slice(0, 10),
      deduct_on_termination: item.deduct_on_termination ?? true,
      notes: item.notes ?? '',
    })
    setDialogOpen(true)
  }

  const updateItem = (index: number, patch: Partial<DraftAssetItem>) => {
    setItems((prev) => prev.map((item, idx) => (idx === index ? { ...item, ...patch } : item)))
  }

  const addItem = () => {
    setItems((prev) => [...prev, createEmptyItem()])
  }

  const removeItem = (index: number) => {
    setItems((prev) => (prev.length > 1 ? prev.filter((_, idx) => idx !== index) : prev))
  }

  const saveMutation = useMutation({
    mutationFn: async () => {
      if (editing) {
        const payload = {
          employee_id: Number(form.employee_id),
          name: form.name.trim(),
          category: form.category,
          brand_model: form.brand_model.trim() || null,
          asset_code: form.asset_code.trim() || null,
          serial_number: form.serial_number.trim() || null,
          condition: form.condition,
          status: form.status,
          estimated_value: form.estimated_value ? Number(form.estimated_value) : 0,
          assigned_at: form.assigned_at || null,
          deduct_on_termination: form.deduct_on_termination,
          notes: form.notes.trim() || null,
        }
        return api.put(`assets/${editing.id}`, payload)
      }

      const payload = {
        employee_id: Number(form.employee_id),
        assigned_at: form.assigned_at || null,
        deduct_on_termination: form.deduct_on_termination,
        notes: form.notes.trim() || null,
        items: items.map((item) => ({
          name: item.name.trim(),
          category: item.category,
          brand_model: item.brand_model.trim() || null,
          asset_code: item.asset_code.trim() || null,
          serial_number: item.serial_number.trim() || null,
          condition: item.condition,
          status: 'assigned',
          estimated_value: item.estimated_value ? Number(item.estimated_value) : 0,
          notes: item.notes.trim() || null,
        })),
      }
      return api.post<BatchAssignResponse>('assets', payload)
    },
    onSuccess: () => {
      toast.success(
        editing
          ? 'Activo atualizado.'
          : items.length > 1
            ? `${items.length} activos atribuídos com sucesso.`
            : 'Activo atribuído com sucesso.',
      )
      setDialogOpen(false)
      qc.invalidateQueries({ queryKey: ['assets-global'] })
      qc.invalidateQueries({ queryKey: ['employee-assets'] })
    },
    onError: (e) => toast.error(getApiErrorMessage(e, 'Erro ao guardar activo.')),
  })

  const deleteMutation = useMutation({
    mutationFn: (id: number) => api.delete(`assets/${id}`),
    onSuccess: () => {
      toast.success('Activo removido.')
      qc.invalidateQueries({ queryKey: ['assets-global'] })
      qc.invalidateQueries({ queryKey: ['employee-assets'] })
    },
    onError: (e) => toast.error(getApiErrorMessage(e, 'Erro ao remover activo.')),
  })

  const rows = query.data?.data ?? []
  const allIds = rows.map((r) => r.id)
  const allSelected = allIds.length > 0 && allIds.every((id) => selectedIds.includes(id))
  const toggleAll = () => {
    setSelectedIds((prev) => (allSelected ? prev.filter((id) => !allIds.includes(id)) : [...new Set([...prev, ...allIds])]))
  }
  const toggleOne = (id: number) => {
    setSelectedIds((prev) => (prev.includes(id) ? prev.filter((x) => x !== id) : [...prev, id]))
  }

  const handleDownloadSelectedReceipt = () => {
    const selectedRows = rows.filter((r) => selectedIds.includes(r.id))
    const uniqueEmployees = new Set(selectedRows.map((r) => r.employee_id))
    if (uniqueEmployees.size > 1) {
      toast.error('Selecione apenas activos pertencentes ao mesmo funcionário para gerar o Termo de Recebimento.')
      return
    }

    pdfPrompt.requestPdf(async (lang: PdfLanguage) => {
      setDownloadingBatchReceipt(true)
      try {
        await api.downloadFilePost(
          'assets/receipt.pdf',
          { ids: selectedIds, lang },
          'termo-recebimento-activos.pdf',
        )
      } catch (e) {
        toast.error(getApiErrorMessage(e, 'Erro ao gerar Termo de Recebimento PDF.'))
      } finally {
        setDownloadingBatchReceipt(false)
      }
    })
  }

  const canSubmitCreate =
    Boolean(form.employee_id) &&
    items.length > 0 &&
    items.every((item) => item.name.trim().length > 0)

  const canSubmitEdit = Boolean(form.employee_id) && Boolean(form.name.trim())

  return (
    <div className="space-y-6">
      <PageHeader
        eyebrow="Pessoas"
        title="Activos & Bens"
        description="Inventário de equipamentos, fardamento e bens atribuídos aos funcionários"
        actions={
          <div className="flex flex-wrap items-center gap-2">
            {selectedIds.length > 0 && (
              <Button
                type="button"
                variant="secondary"
                size="sm"
                disabled={downloadingBatchReceipt}
                onClick={handleDownloadSelectedReceipt}
              >
                {downloadingBatchReceipt ? (
                  <Loader2 className="mr-1.5 h-3.5 w-3.5 animate-spin" />
                ) : (
                  <FileText className="mr-1.5 h-3.5 w-3.5" />
                )}
                Termo de Recebimento ({selectedIds.length})
              </Button>
            )}
            <ReportExportBar
              endpoint="assets/report.pdf"
              filenamePrefix="relatorio-activos"
              selectedIds={selectedIds}
              onClearSelection={() => setSelectedIds([])}
              filters={{
                search: search || undefined,
                employee_id: employeeId ? Number(employeeId) : undefined,
                status: statusFilter !== 'all' ? statusFilter : undefined,
                category: categoryFilter !== 'all' ? categoryFilter : undefined,
              }}
            />
            {canManage && (
              <Button onClick={openCreate}>
                <Plus className="mr-2 h-4 w-4" />
                Atribuir Activo
              </Button>
            )}
          </div>
        }
      />

      <Card>
        <CardContent className="flex flex-wrap items-end gap-3 pt-6">
          <div className="flex-1 min-w-[200px] space-y-1.5">
            <Label className="text-xs">Pesquisar</Label>
            <Input
              value={search}
              onChange={(e) => setSearch(e.target.value)}
              placeholder="Nome, código de activo ou funcionário..."
            />
          </div>
          <div className="w-[240px] space-y-1.5">
            <Label className="text-xs">Funcionário</Label>
            <EmployeeCombobox
              allowAll
              value={employeeId}
              onChange={(v) => {
                setEmployeeId(v)
                const next = new URLSearchParams(searchParams)
                if (v) next.set('employee_id', v)
                else next.delete('employee_id')
                setSearchParams(next, { replace: true })
              }}
            />
          </div>
          <div className="space-y-1.5">
            <Label className="text-xs">Categoria</Label>
            <Select value={categoryFilter} onValueChange={setCategoryFilter}>
              <SelectTrigger className="w-[170px]"><SelectValue /></SelectTrigger>
              <SelectContent>
                <SelectItem value="all">Todas</SelectItem>
                {Object.entries(categoryLabels).map(([k, label]) => (
                  <SelectItem key={k} value={k}>{label}</SelectItem>
                ))}
              </SelectContent>
            </Select>
          </div>
          <div className="space-y-1.5">
            <Label className="text-xs">Estado</Label>
            <Select value={statusFilter} onValueChange={setStatusFilter}>
              <SelectTrigger className="w-[160px]"><SelectValue /></SelectTrigger>
              <SelectContent>
                <SelectItem value="all">Todos</SelectItem>
                {Object.entries(statusLabels).map(([k, label]) => (
                  <SelectItem key={k} value={k}>{label}</SelectItem>
                ))}
              </SelectContent>
            </Select>
          </div>
        </CardContent>
      </Card>

      {query.isLoading && <LoadingState />}
      {query.isError && <ErrorState message="Não foi possível carregar os activos." onRetry={query.refetch} />}
      {!query.isLoading && rows.length === 0 && (
        <EmptyState title="Sem activos" description="Nenhum activo encontrado para os critérios selecionados." />
      )}

      {rows.length > 0 && (
        <Card>
          <CardContent className="p-0">
            <div className="overflow-x-auto">
              <table className="w-full min-w-[900px]">
                <thead className="border-b border-border bg-muted/30 text-left text-xs uppercase text-muted-foreground">
                  <tr>
                    <th className="w-10 px-4 py-3">
                      <Checkbox checked={allSelected} onCheckedChange={toggleAll} aria-label="Selecionar todos" />
                    </th>
                    <th className="px-4 py-3 font-medium">Funcionário</th>
                    <th className="px-4 py-3 font-medium">Activo</th>
                    <th className="px-4 py-3 font-medium">Categoria</th>
                    <th className="px-4 py-3 font-medium">Ref. / Série</th>
                    <th className="px-4 py-3 font-medium text-right">Valor Estimado</th>
                    <th className="px-4 py-3 font-medium">Estado</th>
                    <th className="px-4 py-3 font-medium">Termo / Assinatura</th>
                    {canManage && <th className="px-4 py-3 font-medium text-right">Ações</th>}
                  </tr>
                </thead>
                <tbody className="divide-y divide-border text-sm">
                  {rows.map((r) => (
                    <tr key={r.id} className="hover:bg-muted/30">
                      <td className="px-4 py-3">
                        <Checkbox
                          checked={selectedIds.includes(r.id)}
                          onCheckedChange={() => toggleOne(r.id)}
                          aria-label={`Selecionar ${r.name}`}
                        />
                      </td>
                      <td className="px-4 py-3">
                        <p className="font-medium">{r.employee?.full_name ?? `#${r.employee_id}`}</p>
                        <p className="text-xs text-muted-foreground">{r.employee?.employee_code}</p>
                      </td>
                      <td className="px-4 py-3">
                        <p className="font-medium">{r.name}</p>
                        {r.brand_model && (
                          <p className="text-xs text-muted-foreground">{r.brand_model}</p>
                        )}
                      </td>
                      <td className="px-4 py-3 text-muted-foreground">{r.category_label}</td>
                      <td className="px-4 py-3 text-muted-foreground font-mono text-xs">
                        <div>{r.asset_code ?? '—'}</div>
                        {r.serial_number && <div className="text-[11px]">S/N: {r.serial_number}</div>}
                      </td>
                      <td className="px-4 py-3 text-right font-mono">
                        {Number(r.estimated_value).toLocaleString('pt-AO', { minimumFractionDigits: 2 })} AOA
                      </td>
                      <td className="px-4 py-3">
                        <Badge variant="outline">{r.status_label}</Badge>
                      </td>
                      <td className="px-4 py-3">
                        <AssetDocumentActions
                          asset={r}
                          employeeName={r.employee?.full_name}
                          canUpload={canManage}
                          compact
                        />
                      </td>
                      {canManage && (
                        <td className="px-4 py-3 text-right">
                          <div className="flex justify-end gap-1">
                            <Button variant="ghost" size="icon-sm" onClick={() => openEdit(r)}>
                              <Pencil className="h-3.5 w-3.5" />
                            </Button>
                            <Button
                              variant="ghost"
                              size="icon-sm"
                              className="text-destructive"
                              onClick={() => {
                                if (window.confirm(`Remover o activo "${r.name}"?`)) {
                                  deleteMutation.mutate(r.id)
                                }
                              }}
                            >
                              <Trash2 className="h-3.5 w-3.5" />
                            </Button>
                          </div>
                        </td>
                      )}
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
          </CardContent>
        </Card>
      )}

      <Dialog open={dialogOpen} onOpenChange={setDialogOpen}>
        <DialogContent className="flex max-h-[92vh] w-[95vw] max-w-[95vw] sm:max-w-3xl flex-col overflow-hidden p-0">
          <DialogHeader className="shrink-0 border-b border-border bg-muted/20 px-6 py-4 pr-12">
            <DialogTitle>{editing ? 'Editar Activo' : 'Atribuir Activos ao Funcionário'}</DialogTitle>
            <DialogDescription>
              {editing
                ? 'Atualize os dados e estado do activo atribuído.'
                : 'Selecione o funcionário e adicione um ou mais artigos. O Termo de Recebimento pode ser gerado automaticamente.'}
            </DialogDescription>
          </DialogHeader>

          <div className="flex-1 min-h-0 overflow-y-auto px-6 py-5 space-y-4">
            <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
              <div className="space-y-1.5">
                <Label>Funcionário *</Label>
                <EmployeeCombobox
                  value={form.employee_id}
                  onChange={(v) => setForm((p) => ({ ...p, employee_id: v }))}
                  disabled={Boolean(editing)}
                />
              </div>
              <div className="space-y-1.5">
                <Label>Data de Atribuição</Label>
                <Input
                  type="date"
                  value={form.assigned_at}
                  onChange={(e) => setForm((p) => ({ ...p, assigned_at: e.target.value }))}
                />
              </div>
            </div>

            {editing ? (
              <div className="grid gap-4 py-1 min-w-0 [&>*]:min-w-0">
                <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
                  <div className="space-y-1.5">
                    <Label>Nome do Activo *</Label>
                    <Input value={form.name} onChange={(e) => setForm((p) => ({ ...p, name: e.target.value }))} />
                  </div>
                  <div className="space-y-1.5">
                    <Label>Categoria</Label>
                    <Select value={form.category} onValueChange={(v) => setForm((p) => ({ ...p, category: v }))}>
                      <SelectTrigger><SelectValue /></SelectTrigger>
                      <SelectContent>
                        {Object.entries(categoryLabels).map(([k, label]) => (
                          <SelectItem key={k} value={k}>{label}</SelectItem>
                        ))}
                      </SelectContent>
                    </Select>
                  </div>
                </div>

                <div className="grid grid-cols-1 gap-3 sm:grid-cols-3">
                  <div className="space-y-1.5">
                    <Label>Marca / Modelo</Label>
                    <Input value={form.brand_model} onChange={(e) => setForm((p) => ({ ...p, brand_model: e.target.value }))} />
                  </div>
                  <div className="space-y-1.5">
                    <Label>Código / Património</Label>
                    <Input value={form.asset_code} onChange={(e) => setForm((p) => ({ ...p, asset_code: e.target.value }))} />
                  </div>
                  <div className="space-y-1.5">
                    <Label>Nº de Série (S/N)</Label>
                    <Input value={form.serial_number} onChange={(e) => setForm((p) => ({ ...p, serial_number: e.target.value }))} />
                  </div>
                </div>

                <div className="grid grid-cols-1 gap-3 sm:grid-cols-3">
                  <div className="space-y-1.5">
                    <Label>Condição</Label>
                    <Select value={form.condition} onValueChange={(v) => setForm((p) => ({ ...p, condition: v }))}>
                      <SelectTrigger><SelectValue /></SelectTrigger>
                      <SelectContent>
                        {Object.entries(conditionLabels).map(([k, label]) => (
                          <SelectItem key={k} value={k}>{label}</SelectItem>
                        ))}
                      </SelectContent>
                    </Select>
                  </div>
                  <div className="space-y-1.5">
                    <Label>Estado</Label>
                    <Select value={form.status} onValueChange={(v) => setForm((p) => ({ ...p, status: v }))}>
                      <SelectTrigger><SelectValue /></SelectTrigger>
                      <SelectContent>
                        {Object.entries(statusLabels).map(([k, label]) => (
                          <SelectItem key={k} value={k}>{label}</SelectItem>
                        ))}
                      </SelectContent>
                    </Select>
                  </div>
                  <div className="space-y-1.5">
                    <Label>Valor Estimado (AOA)</Label>
                    <Input type="number" min="0" value={form.estimated_value} onChange={(e) => setForm((p) => ({ ...p, estimated_value: e.target.value }))} />
                  </div>
                </div>

                <div className="space-y-1.5">
                  <Label>Observações</Label>
                  <Textarea rows={2} value={form.notes} onChange={(e) => setForm((p) => ({ ...p, notes: e.target.value }))} />
                </div>
              </div>
            ) : (
              <div className="space-y-4">
                <div className="flex items-center justify-between">
                  <Label className="text-xs font-bold uppercase tracking-wide text-muted-foreground">
                    Artigos a Atribuir ({items.length})
                  </Label>
                  <Button type="button" variant="outline" size="sm" onClick={addItem}>
                    <Plus className="mr-1.5 h-3.5 w-3.5" />
                    Adicionar outro artigo
                  </Button>
                </div>

                <div className="space-y-3">
                  {items.map((item, idx) => (
                    <div key={idx} className="rounded-xl border border-border bg-muted/15 p-4 space-y-3">
                      <div className="flex items-center justify-between">
                        <span className="text-xs font-semibold text-muted-foreground">
                          Artigo #{idx + 1}
                        </span>
                        {items.length > 1 && (
                          <Button
                            type="button"
                            variant="ghost"
                            size="icon-sm"
                            className="text-destructive"
                            onClick={() => removeItem(idx)}
                            title="Remover artigo"
                          >
                            <Trash2 className="h-3.5 w-3.5" />
                          </Button>
                        )}
                      </div>

                      <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
                        <div className="space-y-1.5">
                          <Label className="text-xs">Nome do Activo *</Label>
                          <Input
                            value={item.name}
                            onChange={(e) => updateItem(idx, { name: e.target.value })}
                            placeholder="Ex: Portátil Dell Latitude / Farda"
                            className="bg-background"
                          />
                        </div>
                        <div className="space-y-1.5">
                          <Label className="text-xs">Categoria</Label>
                          <Select value={item.category} onValueChange={(v) => updateItem(idx, { category: v })}>
                            <SelectTrigger className="bg-background"><SelectValue /></SelectTrigger>
                            <SelectContent>
                              {Object.entries(categoryLabels).map(([k, label]) => (
                                <SelectItem key={k} value={k}>{label}</SelectItem>
                              ))}
                            </SelectContent>
                          </Select>
                        </div>
                      </div>

                      <div className="grid grid-cols-1 gap-3 sm:grid-cols-3">
                        <div className="space-y-1.5">
                          <Label className="text-xs">Marca / Modelo</Label>
                          <Input
                            value={item.brand_model}
                            onChange={(e) => updateItem(idx, { brand_model: e.target.value })}
                            className="bg-background"
                          />
                        </div>
                        <div className="space-y-1.5">
                          <Label className="text-xs">Código / Património</Label>
                          <Input
                            value={item.asset_code}
                            onChange={(e) => updateItem(idx, { asset_code: e.target.value })}
                            className="bg-background font-mono"
                          />
                        </div>
                        <div className="space-y-1.5">
                          <Label className="text-xs">Nº de Série (S/N)</Label>
                          <Input
                            value={item.serial_number}
                            onChange={(e) => updateItem(idx, { serial_number: e.target.value })}
                            className="bg-background font-mono"
                          />
                        </div>
                      </div>

                      <div className="grid grid-cols-1 gap-3 sm:grid-cols-3">
                        <div className="space-y-1.5">
                          <Label className="text-xs">Condição Física</Label>
                          <Select value={item.condition} onValueChange={(v) => updateItem(idx, { condition: v })}>
                            <SelectTrigger className="bg-background"><SelectValue /></SelectTrigger>
                            <SelectContent>
                              {Object.entries(conditionLabels).map(([k, label]) => (
                                <SelectItem key={k} value={k}>{label}</SelectItem>
                              ))}
                            </SelectContent>
                          </Select>
                        </div>
                        <div className="space-y-1.5">
                          <Label className="text-xs">Valor Estimado (AOA)</Label>
                          <Input
                            type="number"
                            min="0"
                            step="0.01"
                            value={item.estimated_value}
                            onChange={(e) => updateItem(idx, { estimated_value: e.target.value })}
                            placeholder="0.00"
                            className="bg-background font-mono"
                          />
                        </div>
                        <div className="space-y-1.5">
                          <Label className="text-xs">Observação do artigo</Label>
                          <Input
                            value={item.notes}
                            onChange={(e) => updateItem(idx, { notes: e.target.value })}
                            placeholder="Ex: Inclui carregador..."
                            className="bg-background"
                          />
                        </div>
                      </div>
                    </div>
                  ))}
                </div>

                <div className="space-y-1.5">
                  <Label className="text-xs">Observações Gerais da Entrega</Label>
                  <Textarea
                    rows={2}
                    value={form.notes}
                    onChange={(e) => setForm((p) => ({ ...p, notes: e.target.value }))}
                    placeholder="Notas gerais aplicáveis a todos os artigos desta entrega..."
                  />
                </div>
              </div>
            )}
          </div>

          <DialogFooter className="shrink-0 border-t border-border bg-muted/20 px-6 py-3.5 gap-2">
            <Button variant="outline" onClick={() => setDialogOpen(false)}>Cancelar</Button>
            <Button
              disabled={(editing ? !canSubmitEdit : !canSubmitCreate) || saveMutation.isPending}
              onClick={() => saveMutation.mutate()}
            >
              {saveMutation.isPending && <Loader2 className="mr-2 h-4 w-4 animate-spin" />}
              {editing ? 'Guardar Alterações' : items.length > 1 ? `Atribuir ${items.length} Activos` : 'Atribuir Activo'}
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
