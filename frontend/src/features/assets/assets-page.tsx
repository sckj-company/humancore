import { useEffect, useState } from 'react'
import { useSearchParams } from 'react-router-dom'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { useTranslation } from 'react-i18next'
import { Car, Download, FileDown, FileSearch, FileText, ImageIcon, Loader2, Package, PackagePlus, Pencil, Plus, Trash2, UploadCloud, X } from 'lucide-react'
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
import { PaginationBar } from '@/components/shared/pagination-bar'
import { PdfLanguageDialog, usePdfLanguagePrompt, type PdfLanguage } from '@/components/shared/pdf-language-dialog'
import { AssetDocumentActions } from '@/features/assets/asset-document-actions'
import { Tabs, TabsContent, TabsList, TabsTrigger } from '@/components/ui/tabs'
import type { AssetCatalogItem, Paginated, VehicleDetails } from '@/types'

interface AssetRow {
  id: number
  employee_id: number
  asset_catalog_item_id?: number | null
  receipt_batch_code?: string | null
  name: string
  category: string
  category_label: string
  asset_code?: string | null
  serial_number?: string | null
  brand_model?: string | null
  image_url?: string | null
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
  asset_catalog_item_id: string
  name: string
  category: string
  brand_model: string
  asset_code: string
  serial_number: string
  condition: string
  status?: string
  estimated_value: string
  image_url: string
  notes: string
}

const createEmptyItem = (): DraftAssetItem => ({
  asset_catalog_item_id: '',
  name: '',
  category: 'computer',
  brand_model: '',
  asset_code: '',
  serial_number: '',
  condition: 'good',
  estimated_value: '',
  image_url: '',
  notes: '',
})

const CATEGORY_KEYS: Record<string, string> = {
  computer: 'assetsPage.categories.computer',
  phone: 'assetsPage.categories.phone',
  vehicle: 'assetsPage.categories.vehicle',
  uniform: 'assetsPage.categories.uniform',
  tool: 'assetsPage.categories.tool',
  furniture: 'assetsPage.categories.furniture',
  access_card: 'assetsPage.categories.access_card',
  other: 'assetsPage.categories.other',
}

const CONDITION_KEYS: Record<string, string> = {
  new: 'assetsPage.conditions.new',
  good: 'assetsPage.conditions.good',
  fair: 'assetsPage.conditions.fair',
  damaged: 'assetsPage.conditions.damaged',
  lost: 'assetsPage.conditions.lost',
}

const STATUS_KEYS: Record<string, string> = {
  requested: 'assetsPage.statuses.requested',
  assigned: 'assetsPage.statuses.assigned',
  returned: 'assetsPage.statuses.returned',
  damaged_pending: 'assetsPage.statuses.damaged_pending',
  lost_unreturned: 'assetsPage.statuses.lost_unreturned',
  maintenance: 'assetsPage.statuses.maintenance',
}

const STATUS_FALLBACKS: Record<string, string> = {
  requested: 'Solicitado (Pendente assinatura)',
}

export function AssetsPage() {
  const { t } = useTranslation()
  const [searchParams, setSearchParams] = useSearchParams()
  const qc = useQueryClient()
  const user = useAuthStore((s) => s.user)
  const canManage = hasAnyRole(user, ['super-admin', 'admin', 'hr-manager', 'manager'])

  const [activeTab, setActiveTab] = useState<'assignments' | 'catalog'>('assignments')
  const [search, setSearch] = useState('')
  const [employeeId, setEmployeeId] = useState(() => searchParams.get('employee_id') ?? '')
  const [statusFilter, setStatusFilter] = useState('all')
  const [categoryFilter, setCategoryFilter] = useState('all')
  const [selectedIds, setSelectedIds] = useState<number[]>([])
  const [dialogOpen, setDialogOpen] = useState(false)
  const [editing, setEditing] = useState<AssetRow | null>(null)
  const [downloadingBatchReceipt, setDownloadingBatchReceipt] = useState(false)
  const [catalogDialogOpen, setCatalogDialogOpen] = useState(false)
  const [editingCatalog, setEditingCatalog] = useState<AssetCatalogItem | null>(null)
  const pdfPrompt = usePdfLanguagePrompt()

  const catalogQuery = useQuery({
    queryKey: ['asset-catalog'],
    queryFn: () => api.get<Paginated<AssetCatalogItem>>('asset-catalog', { per_page: 100 }),
  })
  const catalogItems = catalogQuery.data?.data ?? []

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

  const [page, setPage] = useState(1)
  const [perPage, setPerPage] = useState(30)

  useEffect(() => {
    setPage(1)
  }, [search, employeeId, statusFilter, categoryFilter])

  const query = useQuery({
    queryKey: ['assets-global', search, employeeId, statusFilter, categoryFilter, page, perPage],
    queryFn: () =>
      api.get<Paginated<AssetRow>>('assets', {
        search: search || undefined,
        employee_id: employeeId ? Number(employeeId) : undefined,
        status: statusFilter !== 'all' ? statusFilter : undefined,
        category: categoryFilter !== 'all' ? categoryFilter : undefined,
        page,
        per_page: perPage,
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

  const openRequest = () => {
    setEditing(null)
    setForm({
      employee_id: employeeId || '',
      name: '',
      category: 'computer',
      brand_model: '',
      asset_code: '',
      serial_number: '',
      condition: 'good',
      status: 'requested',
      estimated_value: '',
      assigned_at: new Date().toISOString().slice(0, 10),
      deduct_on_termination: true,
      notes: '',
    })
    setItems([{ ...createEmptyItem(), status: 'requested' }])
    setDialogOpen(true)
  }

  const openEdit = (item: AssetRow) => {
    setEditing(item)
    setForm({
      employee_id: String(item.employee_id),
      name: item.name,
      category: CATEGORY_KEYS[item.category] ? item.category : 'other',
      brand_model: item.brand_model ?? '',
      asset_code: item.asset_code ?? '',
      serial_number: item.serial_number ?? '',
      condition: CONDITION_KEYS[item.condition] ? item.condition : 'good',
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
    setItems((prev) => [...prev, { ...createEmptyItem(), status: form.status }])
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
          asset_catalog_item_id: item.asset_catalog_item_id ? Number(item.asset_catalog_item_id) : null,
          name: item.name.trim(),
          category: item.category,
          brand_model: item.brand_model.trim() || null,
          asset_code: item.asset_code.trim() || null,
          serial_number: item.serial_number.trim() || null,
          image_url: item.image_url || null,
          condition: item.condition,
          status: form.status === 'requested' ? 'requested' : (item.status || 'assigned'),
          estimated_value: item.estimated_value ? Number(item.estimated_value) : 0,
          notes: item.notes.trim() || null,
        })),
      }
      return api.post<BatchAssignResponse>('assets', payload)
    },
    onSuccess: () => {
      toast.success(
        editing
          ? t('assetsPage.updatedToast')
          : items.length > 1
            ? t('assetsPage.createdMultipleToast', { count: items.length })
            : t('assetsPage.createdToast'),
      )
      setDialogOpen(false)
      qc.invalidateQueries({ queryKey: ['assets-global'] })
      qc.invalidateQueries({ queryKey: ['employee-assets'] })
    },
    onError: (e) => toast.error(getApiErrorMessage(e, t('assetsPage.saveError'))),
  })

  const deleteMutation = useMutation({
    mutationFn: (id: number) => api.delete(`assets/${id}`),
    onSuccess: () => {
      toast.success(t('assetsPage.deletedToast'))
      qc.invalidateQueries({ queryKey: ['assets-global'] })
      qc.invalidateQueries({ queryKey: ['employee-assets'] })
    },
    onError: (e) => toast.error(getApiErrorMessage(e, t('assetsPage.deleteError'))),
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
      toast.error(t('assetsPage.sameEmployeeError'))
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
        toast.error(getApiErrorMessage(e, t('assetsPage.receiptPdfError')))
      } finally {
        setDownloadingBatchReceipt(false)
      }
    })
  }

  const canSubmitCreate =
    Boolean(form.employee_id) &&
    items.length > 0 &&
    items.every((item) => Boolean(item.asset_catalog_item_id))

  const canSubmitEdit = Boolean(form.employee_id) && Boolean(form.name.trim())

  return (
    <div className="space-y-6">
      <PageHeader
        eyebrow={t('assetsPage.eyebrow')}
        title={t('assetsPage.title')}
        description={t('assetsPage.description')}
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
                {t('assetsPage.receiptCount', { count: selectedIds.length })}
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
            <Button
              variant="outline"
              onClick={() =>
                void api.downloadFile(
                  'asset-catalog/vehicle-regulation-template.pdf',
                  'regulamento-veiculo-modelo.pdf',
                )
              }
            >
              <Car className="mr-2 h-4 w-4 text-primary" />
              Regulamento de Veículo (PDF)
            </Button>
            {canManage && (
              <>
                <Button
                  variant="outline"
                  onClick={() => {
                    setEditingCatalog(null)
                    setCatalogDialogOpen(true)
                  }}
                >
                  <PackagePlus className="mr-2 h-4 w-4" />
                  {t('assetsPage.newCatalogItem', { defaultValue: 'Cadastrar Artigo / Bem' })}
                </Button>
                <Button variant="outline" onClick={openRequest}>
                  <FileDown className="mr-2 h-4 w-4" />
                  {t('assetsPage.requestAsset', { defaultValue: 'Solicitar Artigo / Bem' })}
                </Button>
                <Button onClick={openCreate}>
                  <Plus className="mr-2 h-4 w-4" />
                  {t('assetsPage.assignAsset')}
                </Button>
              </>
            )}
          </div>
        }
      />

      <Tabs value={activeTab} onValueChange={(v) => setActiveTab(v as 'assignments' | 'catalog')}>
        <TabsList>
          <TabsTrigger value="assignments">{t('assetsPage.tabs.assignments', { defaultValue: 'Atribuições a Funcionários' })}</TabsTrigger>
          <TabsTrigger value="catalog">
            {t('assetsPage.tabs.catalog', { defaultValue: 'Catálogo de Artigos / Bens' })} ({catalogItems.length})
          </TabsTrigger>
        </TabsList>

        <TabsContent value="catalog" className="mt-4 space-y-4">
          {catalogQuery.isLoading ? (
            <LoadingState />
          ) : catalogItems.length === 0 ? (
            <EmptyState
              title={t('assetsPage.catalogEmptyTitle', { defaultValue: 'Sem artigos no catálogo' })}
              description={t('assetsPage.catalogEmptyDesc', { defaultValue: 'Cadastre os artigos/bens com imagens para poder selecioná-los rapidamente na atribuição.' })}
            />
          ) : (
            <div className="grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
              {catalogItems.map((c) => (
                <Card key={c.id} className="overflow-hidden">
                  {c.image_url ? (
                    <img src={c.image_url} alt={c.name} className="h-40 w-full object-cover bg-muted" />
                  ) : (
                    <div className="flex h-40 w-full items-center justify-center bg-muted/40 text-muted-foreground">
                      <ImageIcon className="h-8 w-8 opacity-40" />
                    </div>
                  )}
                  <CardContent className="p-4 space-y-2">
                    <div className="flex items-start justify-between gap-2">
                      <div>
                        <p className="font-semibold">{c.name}</p>
                        <p className="text-xs text-muted-foreground">
                          {c.category_label ?? c.category}
                          {c.brand_model ? ` · ${c.brand_model}` : ''}
                        </p>
                      </div>
                      <Badge variant={c.is_active ? 'default' : 'secondary'}>
                        {c.is_active ? t('common.active', { defaultValue: 'Ativo' }) : t('common.inactive', { defaultValue: 'Inativo' })}
                      </Badge>
                    </div>
                    <div className="flex items-center justify-between text-xs text-muted-foreground">
                      <span>{c.vehicle_details?.license_plate || c.asset_code || c.serial_number || '—'}</span>
                      <span className="font-mono font-medium text-foreground">
                        {Number(c.estimated_value ?? 0).toLocaleString('pt-AO', { minimumFractionDigits: 2 })} AOA
                      </span>
                    </div>
                    {c.category === 'vehicle' && (c.vehicle_details?.year || c.vehicle_details?.fuel_type || c.has_title_document) && (
                      <div className="flex flex-wrap items-center gap-1.5 pt-0.5 text-[11px]">
                        {c.vehicle_details?.year && (
                          <Badge variant="outline" className="text-[10px]">Ano {c.vehicle_details.year}</Badge>
                        )}
                        {c.vehicle_details?.fuel_type && (
                          <Badge variant="outline" className="text-[10px]">{c.vehicle_details.fuel_type}</Badge>
                        )}
                        {c.has_title_document && (
                          <button
                            type="button"
                            onClick={() =>
                              void api.downloadFile(
                                `asset-catalog/${c.id}/title-document?inline=0`,
                                c.title_document_name || `titulo-veiculo-${c.id}.pdf`,
                              )
                            }
                            className="inline-flex items-center gap-1 rounded border border-emerald-500/40 bg-emerald-500/10 px-1.5 py-0.5 text-[10px] font-medium text-emerald-700 hover:bg-emerald-500/20 dark:text-emerald-300"
                          >
                            <Download className="h-3 w-3" />
                            Título
                          </button>
                        )}
                      </div>
                    )}
                    {c.images && c.images.length > 1 && (
                      <div className="flex gap-1.5 pt-1 overflow-x-auto">
                        {c.images.map((img, i) => (
                          <img key={i} src={img} alt={`${c.name} ${i + 1}`} className="h-10 w-10 rounded border object-cover" />
                        ))}
                      </div>
                    )}
                    {canManage && (
                      <div className="flex flex-wrap items-center justify-end gap-1 pt-2 border-t">
                        {c.category === 'vehicle' && (
                          <Button
                            size="sm"
                            variant="outline"
                            className="mr-auto h-7 px-2 text-[11px] gap-1"
                            onClick={() =>
                              void api.downloadFile(
                                `asset-catalog/${c.id}/vehicle-regulation.pdf`,
                                `regulamento-veiculo-${(c.vehicle_details?.license_plate || String(c.id)).replace(/[^A-Za-z0-9_-]+/g, '-')}.pdf`,
                              )
                            }
                          >
                            <FileText className="h-3.5 w-3.5 text-primary" />
                            Regulamento (PDF)
                          </Button>
                        )}
                        <Button
                          size="sm"
                          variant="ghost"
                          onClick={() => {
                            setEditingCatalog(c)
                            setCatalogDialogOpen(true)
                          }}
                        >
                          <Pencil className="mr-1 h-3.5 w-3.5" />
                          {t('common.edit', { defaultValue: 'Editar' })}
                        </Button>
                        <Button
                          size="sm"
                          variant="ghost"
                          className="text-destructive"
                          onClick={async () => {
                            await api.delete(`asset-catalog/${c.id}`)
                            toast.success(t('assetsPage.catalogDeleted', { defaultValue: 'Artigo removido do catálogo.' }))
                            qc.invalidateQueries({ queryKey: ['asset-catalog'] })
                          }}
                        >
                          <Trash2 className="h-3.5 w-3.5" />
                        </Button>
                      </div>
                    )}
                  </CardContent>
                </Card>
              ))}
            </div>
          )}
        </TabsContent>

        <TabsContent value="assignments" className="mt-4 space-y-6">

      <Card>
        <CardContent className="flex flex-wrap items-end gap-3 pt-6">
          <div className="flex-1 min-w-[200px] space-y-1.5">
            <Label className="text-xs">{t('assetsPage.searchLabel')}</Label>
            <Input
              value={search}
              onChange={(e) => setSearch(e.target.value)}
              placeholder={t('assetsPage.searchPlaceholder')}
            />
          </div>
          <div className="w-[240px] space-y-1.5">
            <Label className="text-xs">{t('assetsPage.employee')}</Label>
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
            <Label className="text-xs">{t('assetsPage.category')}</Label>
            <Select value={categoryFilter} onValueChange={setCategoryFilter}>
              <SelectTrigger className="w-[170px]"><SelectValue /></SelectTrigger>
              <SelectContent>
                <SelectItem value="all">{t('assetsPage.allFem')}</SelectItem>
                {Object.entries(CATEGORY_KEYS).map(([k, key]) => (
                  <SelectItem key={k} value={k}>{t(key)}</SelectItem>
                ))}
              </SelectContent>
            </Select>
          </div>
          <div className="space-y-1.5">
            <Label className="text-xs">{t('assetsPage.status')}</Label>
            <Select value={statusFilter} onValueChange={setStatusFilter}>
              <SelectTrigger className="w-[160px]"><SelectValue /></SelectTrigger>
              <SelectContent>
                <SelectItem value="all">{t('assetsPage.all')}</SelectItem>
                {Object.entries(STATUS_KEYS).map(([k, key]) => (
                  <SelectItem key={k} value={k}>{t(key, { defaultValue: STATUS_FALLBACKS[k] ?? k })}</SelectItem>
                ))}
              </SelectContent>
            </Select>
          </div>
        </CardContent>
      </Card>

      {query.isLoading && <LoadingState />}
      {query.isError && <ErrorState message={t('assetsPage.loadError')} onRetry={query.refetch} />}
      {!query.isLoading && rows.length === 0 && (
        <EmptyState title={t('assetsPage.emptyTitle')} description={t('assetsPage.emptyDescription')} />
      )}

      {rows.length > 0 && (
        <Card>
          <CardContent className="p-0">
            <div className="overflow-x-auto">
              <table className="w-full min-w-[900px]">
                <thead className="border-b border-border bg-muted/30 text-left text-xs uppercase text-muted-foreground">
                  <tr>
                    <th className="w-10 px-4 py-3">
                      <Checkbox checked={allSelected} onCheckedChange={toggleAll} aria-label={t('assetsPage.selectAll')} />
                    </th>
                    <th className="px-4 py-3 font-medium">{t('assetsPage.colEmployee')}</th>
                    <th className="px-4 py-3 font-medium">{t('assetsPage.colAsset')}</th>
                    <th className="px-4 py-3 font-medium">{t('assetsPage.colCategory')}</th>
                    <th className="px-4 py-3 font-medium">{t('assetsPage.colRefSerial')}</th>
                    <th className="px-4 py-3 font-medium text-right">{t('assetsPage.colEstimatedValue')}</th>
                    <th className="px-4 py-3 font-medium">{t('assetsPage.colStatus')}</th>
                    <th className="px-4 py-3 font-medium">{t('assetsPage.colReceiptSignature')}</th>
                    {canManage && <th className="px-4 py-3 font-medium text-right">{t('assetsPage.colActions')}</th>}
                  </tr>
                </thead>
                <tbody className="divide-y divide-border text-sm">
                  {rows.map((r) => (
                    <tr key={r.id} className="hover:bg-muted/30">
                      <td className="px-4 py-3">
                        <Checkbox
                          checked={selectedIds.includes(r.id)}
                          onCheckedChange={() => toggleOne(r.id)}
                          aria-label={t('assetsPage.selectOne', { name: r.name })}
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
                      <td className="px-4 py-3 text-muted-foreground">{CATEGORY_KEYS[r.category] ? t(CATEGORY_KEYS[r.category]) : r.category_label}</td>
                      <td className="px-4 py-3 text-muted-foreground font-mono text-xs">
                        <div>{r.asset_code ?? '—'}</div>
                        {r.serial_number && <div className="text-[11px]">S/N: {r.serial_number}</div>}
                      </td>
                      <td className="px-4 py-3 text-right font-mono">
                        {Number(r.estimated_value).toLocaleString('pt-AO', { minimumFractionDigits: 2 })} AOA
                      </td>
                      <td className="px-4 py-3">
                        <Badge variant={r.status === 'requested' ? 'secondary' : 'outline'}>
                          {STATUS_KEYS[r.status] ? t(STATUS_KEYS[r.status], { defaultValue: STATUS_FALLBACKS[r.status] ?? r.status_label }) : r.status_label}
                        </Badge>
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
                                if (window.confirm(t('assetsPage.confirmDelete', { name: r.name }))) {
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
            <PaginationBar
              meta={query.data?.meta}
              page={page}
              onPageChange={setPage}
              perPage={perPage}
              onPerPageChange={setPerPage}
            />
          </CardContent>
        </Card>
      )}
        </TabsContent>
      </Tabs>

      <Dialog open={dialogOpen} onOpenChange={setDialogOpen}>
        <DialogContent className="flex max-h-[92vh] w-[95vw] max-w-[95vw] sm:max-w-3xl flex-col overflow-hidden p-0">
          <DialogHeader className="shrink-0 border-b border-border bg-muted/20 px-6 py-4 pr-12">
            <DialogTitle>{editing ? t('assetsPage.editTitle') : t('assetsPage.createTitle')}</DialogTitle>
            <DialogDescription>
              {editing ? t('assetsPage.editDesc') : t('assetsPage.createDesc')}
            </DialogDescription>
          </DialogHeader>

          <div className="flex-1 min-h-0 overflow-y-auto px-6 py-5 space-y-4">
            <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
              <div className="space-y-1.5">
                <Label>{t('assetsPage.employeeRequired')}</Label>
                <EmployeeCombobox
                  value={form.employee_id}
                  onChange={(v) => setForm((p) => ({ ...p, employee_id: v }))}
                  disabled={Boolean(editing)}
                />
              </div>
              <div className="space-y-1.5">
                <Label>{t('assetsPage.assignedAtLabel')}</Label>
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
                    <Label>{t('assetsPage.assetNameRequired')}</Label>
                    <Input value={form.name} onChange={(e) => setForm((p) => ({ ...p, name: e.target.value }))} />
                  </div>
                  <div className="space-y-1.5">
                    <Label>{t('assetsPage.category')}</Label>
                    <Select value={form.category} onValueChange={(v) => setForm((p) => ({ ...p, category: v }))}>
                      <SelectTrigger><SelectValue /></SelectTrigger>
                      <SelectContent>
                        {Object.entries(CATEGORY_KEYS).map(([k, key]) => (
                          <SelectItem key={k} value={k}>{t(key)}</SelectItem>
                        ))}
                      </SelectContent>
                    </Select>
                  </div>
                </div>

                <div className="grid grid-cols-1 gap-3 sm:grid-cols-3">
                  <div className="space-y-1.5">
                    <Label>{t('assetsPage.brandModelLabel')}</Label>
                    <Input value={form.brand_model} onChange={(e) => setForm((p) => ({ ...p, brand_model: e.target.value }))} />
                  </div>
                  <div className="space-y-1.5">
                    <Label>{t('assetsPage.assetCodeLabel')}</Label>
                    <Input value={form.asset_code} onChange={(e) => setForm((p) => ({ ...p, asset_code: e.target.value }))} />
                  </div>
                  <div className="space-y-1.5">
                    <Label>{t('assetsPage.serialNumberLabel')}</Label>
                    <Input value={form.serial_number} onChange={(e) => setForm((p) => ({ ...p, serial_number: e.target.value }))} />
                  </div>
                </div>

                <div className="grid grid-cols-1 gap-3 sm:grid-cols-3">
                  <div className="space-y-1.5">
                    <Label>{t('assetsPage.conditionLabel')}</Label>
                    <Select value={form.condition} onValueChange={(v) => setForm((p) => ({ ...p, condition: v }))}>
                      <SelectTrigger><SelectValue /></SelectTrigger>
                      <SelectContent>
                        {Object.entries(CONDITION_KEYS).map(([k, key]) => (
                          <SelectItem key={k} value={k}>{t(key)}</SelectItem>
                        ))}
                      </SelectContent>
                    </Select>
                  </div>
                  <div className="space-y-1.5">
                    <Label>{t('assetsPage.status')}</Label>
                    <Select value={form.status} onValueChange={(v) => setForm((p) => ({ ...p, status: v }))}>
                      <SelectTrigger><SelectValue /></SelectTrigger>
                      <SelectContent>
                        {Object.entries(STATUS_KEYS).map(([k, key]) => (
                          <SelectItem key={k} value={k}>{t(key)}</SelectItem>
                        ))}
                      </SelectContent>
                    </Select>
                  </div>
                  <div className="space-y-1.5">
                    <Label>{t('assetsPage.estimatedValueLabel')}</Label>
                    <Input type="number" min="0" value={form.estimated_value} onChange={(e) => setForm((p) => ({ ...p, estimated_value: e.target.value }))} />
                  </div>
                </div>

                <div className="space-y-1.5">
                  <Label>{t('assetsPage.notesLabel')}</Label>
                  <Textarea rows={2} value={form.notes} onChange={(e) => setForm((p) => ({ ...p, notes: e.target.value }))} />
                </div>
              </div>
            ) : (
              <div className="space-y-4">
                <div className="flex items-center justify-between">
                  <Label className="text-xs font-bold uppercase tracking-wide text-muted-foreground">
                    {t('assetsPage.itemsToAssign', { count: items.length })}
                  </Label>
                  <Button type="button" variant="outline" size="sm" onClick={addItem}>
                    <Plus className="mr-1.5 h-3.5 w-3.5" />
                    {t('assetsPage.addAnotherItem')}
                  </Button>
                </div>

                <div className="space-y-3">
                  {items.map((item, idx) => (
                    <div key={idx} className="rounded-xl border border-border bg-muted/15 p-4 space-y-3">
                      <div className="flex items-center justify-between">
                        <span className="text-xs font-semibold text-muted-foreground">
                          {t('assetsPage.itemNumber', { num: idx + 1 })}
                        </span>
                        {items.length > 1 && (
                          <Button
                            type="button"
                            variant="ghost"
                            size="icon-sm"
                            className="text-destructive"
                            onClick={() => removeItem(idx)}
                            title={t('assetsPage.removeItemTitle')}
                          >
                            <Trash2 className="h-3.5 w-3.5" />
                          </Button>
                        )}
                      </div>

                      {catalogItems.filter((c) => c.is_active).length === 0 ? (
                        <div className="rounded-lg border border-dashed border-border bg-background p-4 text-center space-y-2">
                          <Package className="mx-auto h-7 w-7 text-muted-foreground/50" />
                          <p className="text-sm font-medium">
                            {t('assetsPage.noCatalogItemsAssign', { defaultValue: 'Nenhum artigo cadastrado no catálogo.' })}
                          </p>
                          <p className="text-xs text-muted-foreground">
                            {t('assetsPage.noCatalogItemsAssignDesc', { defaultValue: 'Cadastre primeiro os artigos/bens para poder selecioná-los na atribuição.' })}
                          </p>
                          <Button
                            type="button"
                            size="sm"
                            variant="outline"
                            onClick={() => {
                              setDialogOpen(false)
                              setEditingCatalog(null)
                              setCatalogDialogOpen(true)
                            }}
                          >
                            <PackagePlus className="mr-1.5 h-3.5 w-3.5" />
                            {t('assetsPage.newCatalogItem', { defaultValue: 'Cadastrar Artigo / Bem' })}
                          </Button>
                        </div>
                      ) : (
                        <>
                          <div className="space-y-1.5">
                            <Label className="text-xs">
                              {t('assetsPage.selectRegisteredAsset', { defaultValue: 'Artigo / Bem Cadastrado' })} <span className="text-destructive">*</span>
                            </Label>
                            <Select
                              value={item.asset_catalog_item_id || undefined}
                              onValueChange={(val) => {
                                const found = catalogItems.find((c) => String(c.id) === val)
                                if (found) {
                                  updateItem(idx, {
                                    asset_catalog_item_id: String(found.id),
                                    name: found.name,
                                    category: found.category,
                                    brand_model: found.brand_model ?? '',
                                    asset_code: found.asset_code ?? '',
                                    serial_number: found.serial_number ?? '',
                                    condition: found.default_condition ?? 'good',
                                    estimated_value: String(found.estimated_value ?? ''),
                                    image_url: found.image_url ?? '',
                                  })
                                }
                              }}
                            >
                              <SelectTrigger className="bg-background">
                                <SelectValue placeholder={t('assetsPage.selectCatalogPlaceholder', { defaultValue: 'Selecionar artigo cadastrado...' })} />
                              </SelectTrigger>
                              <SelectContent>
                                {catalogItems.filter((c) => c.is_active).map((c) => (
                                  <SelectItem key={c.id} value={String(c.id)}>
                                    {c.name}
                                    {c.asset_code ? ` (${c.asset_code})` : ''}
                                    {` · ${Number(c.estimated_value ?? 0).toLocaleString('pt-AO', { minimumFractionDigits: 2 })} AOA`}
                                  </SelectItem>
                                ))}
                              </SelectContent>
                            </Select>
                          </div>

                          {item.asset_catalog_item_id && (
                            <div className="flex items-center gap-3 rounded-lg border border-border bg-background p-3">
                              {item.image_url ? (
                                <img src={item.image_url} alt={item.name} className="h-12 w-12 rounded-md border object-cover shrink-0" />
                              ) : (
                                <div className="flex h-12 w-12 items-center justify-center rounded-md border bg-muted/40 text-muted-foreground shrink-0">
                                  <Package className="h-5 w-5" />
                                </div>
                              )}
                              <div className="min-w-0 flex-1">
                                <div className="flex flex-wrap items-center gap-1.5">
                                  <p className="text-sm font-semibold truncate">{item.name}</p>
                                  <Badge variant="secondary" className="text-[10px]">
                                    {CATEGORY_KEYS[item.category] ? t(CATEGORY_KEYS[item.category]) : item.category}
                                  </Badge>
                                </div>
                                <p className="text-xs text-muted-foreground truncate">
                                  {[item.brand_model, item.asset_code, item.serial_number ? `S/N: ${item.serial_number}` : '']
                                    .filter(Boolean)
                                    .join(' · ') || '—'}
                                </p>
                              </div>
                              <div className="text-right shrink-0">
                                <p className="text-xs font-mono font-semibold">
                                  {Number(item.estimated_value || 0).toLocaleString('pt-AO', { minimumFractionDigits: 2 })} AOA
                                </p>
                              </div>
                            </div>
                          )}

                          <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
                            <div className="space-y-1.5">
                              <Label className="text-xs">{t('assetsPage.physicalConditionLabel')}</Label>
                              <Select value={item.condition} onValueChange={(v) => updateItem(idx, { condition: v })}>
                                <SelectTrigger className="bg-background"><SelectValue /></SelectTrigger>
                                <SelectContent>
                                  {Object.entries(CONDITION_KEYS).map(([k, key]) => (
                                    <SelectItem key={k} value={k}>{t(key)}</SelectItem>
                                  ))}
                                </SelectContent>
                              </Select>
                            </div>
                            <div className="space-y-1.5">
                              <Label className="text-xs">{t('assetsPage.itemNotesLabel')}</Label>
                              <Input
                                value={item.notes}
                                onChange={(e) => updateItem(idx, { notes: e.target.value })}
                                placeholder={t('assetsPage.itemNotesPlaceholder')}
                                className="bg-background"
                              />
                            </div>
                          </div>
                        </>
                      )}
                    </div>
                  ))}
                </div>

                <div className="space-y-1.5">
                  <Label className="text-xs">{t('assetsPage.generalNotesLabel')}</Label>
                  <Textarea
                    rows={2}
                    value={form.notes}
                    onChange={(e) => setForm((p) => ({ ...p, notes: e.target.value }))}
                    placeholder={t('assetsPage.generalNotesPlaceholder')}
                  />
                </div>
              </div>
            )}
          </div>

          <DialogFooter className="shrink-0 border-t border-border bg-muted/20 px-6 py-3.5 gap-2">
            <Button variant="outline" onClick={() => setDialogOpen(false)}>{t('assetsPage.cancel')}</Button>
            <Button
              disabled={(editing ? !canSubmitEdit : !canSubmitCreate) || saveMutation.isPending}
              onClick={() => saveMutation.mutate()}
            >
              {saveMutation.isPending && <Loader2 className="mr-2 h-4 w-4 animate-spin" />}
              {editing
                ? t('assetsPage.saveChanges')
                : items.length > 1
                  ? t('assetsPage.assignMultipleAssets', { count: items.length })
                  : t('assetsPage.assignAsset')}
            </Button>
          </DialogFooter>
        </DialogContent>
      </Dialog>

      <PdfLanguageDialog
        open={pdfPrompt.open}
        onOpenChange={pdfPrompt.onOpenChange}
        onSelect={pdfPrompt.handleSelect}
      />

      <CatalogItemDialog
        open={catalogDialogOpen}
        onOpenChange={setCatalogDialogOpen}
        editing={editingCatalog}
        onSaved={() => qc.invalidateQueries({ queryKey: ['asset-catalog'] })}
      />
    </div>
  )
}

function CatalogItemDialog({
  open,
  onOpenChange,
  editing,
  onSaved,
}: {
  open: boolean
  onOpenChange: (open: boolean) => void
  editing: AssetCatalogItem | null
  onSaved: () => void
}) {
  const { t } = useTranslation()
  const [name, setName] = useState('')
  const [category, setCategory] = useState('computer')
  const [brandModel, setBrandModel] = useState('')
  const [assetCode, setAssetCode] = useState('')
  const [serialNumber, setSerialNumber] = useState('')
  const [defaultCondition, setDefaultCondition] = useState('new')
  const [estimatedValue, setEstimatedValue] = useState('')
  const [notes, setNotes] = useState('')
  const [files, setFiles] = useState<File[]>([])
  const [previews, setPreviews] = useState<string[]>([])
  const [existingImages, setExistingImages] = useState<string[]>([])
  const [removeImages, setRemoveImages] = useState<string[]>([])
  const [isDragging, setIsDragging] = useState(false)
  const [titleDocFile, setTitleDocFile] = useState<File | null>(null)
  const [removeTitleDoc, setRemoveTitleDoc] = useState(false)
  const [isExtractingTitle, setIsExtractingTitle] = useState(false)
  const [isTitleDragging, setIsTitleDragging] = useState(false)
  const [vehicleDetails, setVehicleDetails] = useState<VehicleDetails>({})

  useEffect(() => {
    if (open) {
      setName(editing?.name ?? '')
      setCategory(editing?.category ?? 'computer')
      setBrandModel(editing?.brand_model ?? '')
      setAssetCode(editing?.asset_code ?? '')
      setSerialNumber(editing?.serial_number ?? '')
      setDefaultCondition(editing?.default_condition ?? 'new')
      setEstimatedValue(editing?.estimated_value != null ? String(editing.estimated_value) : '')
      setNotes(editing?.notes ?? '')
      setFiles([])
      setExistingImages(
        editing?.images && editing.images.length > 0
          ? editing.images
          : editing?.image_url
            ? [editing.image_url]
            : [],
      )
      setRemoveImages([])
      setTitleDocFile(null)
      setRemoveTitleDoc(false)
      setVehicleDetails(editing?.vehicle_details ? { ...editing.vehicle_details } : {})
    }
  }, [open, editing])

  const updateVehicleField = (key: keyof VehicleDetails, value: string) => {
    setVehicleDetails((prev) => ({ ...prev, [key]: value }))
  }

  const handleTitleDocPick = (file: File | null) => {
    if (!file) return
    const okExt = /\.(pdf|jpe?g|png|webp)$/i.test(file.name)
    if (!okExt) {
      toast.error('Formato inválido para o Título do Veículo. Envie PDF, JPG, PNG ou WEBP.')
      return
    }
    if (file.size > 15 * 1024 * 1024) {
      toast.error('O ficheiro do título não pode ultrapassar 15 MB.')
      return
    }
    setTitleDocFile(file)
    setRemoveTitleDoc(false)
  }

  const handleExtractVehicleTitle = async (fileToRead?: File | null) => {
    const targetFile = fileToRead ?? titleDocFile
    if (!targetFile) {
      toast.error('Selecione primeiro o documento do Título do Veículo (imagem ou PDF).')
      return
    }
    setIsExtractingTitle(true)
    try {
      const fd = new FormData()
      fd.append('file', targetFile)
      const extracted = await api.upload<{
        vehicle_details?: VehicleDetails
        name?: string | null
        brand_model?: string | null
        asset_code?: string | null
        serial_number?: string | null
      }>('asset-catalog/ocr-vehicle-title', fd)

      const details = extracted?.vehicle_details ?? {}
      setVehicleDetails((prev) => {
        const merged: VehicleDetails = { ...prev }
        ;(Object.entries(details) as [keyof VehicleDetails, string | undefined][]).forEach(([k, v]) => {
          if (v !== undefined && v !== null && String(v).trim() !== '') {
            merged[k] = String(v).trim()
          }
        })
        return merged
      })
      if (extracted?.name && !name.trim()) setName(extracted.name)
      if (extracted?.brand_model) setBrandModel(extracted.brand_model)
      if (extracted?.asset_code) setAssetCode(extracted.asset_code)
      if (extracted?.serial_number) setSerialNumber(extracted.serial_number)
      toast.success('Dados extraídos do Título do Veículo e aplicados ao formulário. Verifique antes de guardar.')
    } catch (err) {
      toast.error(getApiErrorMessage(err, 'Não foi possível extrair automaticamente os dados do título.'))
    } finally {
      setIsExtractingTitle(false)
    }
  }

  useEffect(() => {
    const urls = files.map((f) => URL.createObjectURL(f))
    setPreviews(urls)
    return () => {
      urls.forEach((u) => URL.revokeObjectURL(u))
    }
  }, [files])

  const appendImageFiles = (incoming: FileList | File[] | null) => {
    if (!incoming) return
    const imageFiles = Array.from(incoming).filter((f) => f.type.startsWith('image/'))
    if (imageFiles.length > 0) {
      setFiles((prev) => [...prev, ...imageFiles].slice(0, 10))
    }
  }

  const save = useMutation({
    mutationFn: () => {
      const fd = new FormData()
      fd.append('name', name.trim())
      fd.append('category', category)
      if (brandModel.trim()) fd.append('brand_model', brandModel.trim())
      if (assetCode.trim()) fd.append('asset_code', assetCode.trim())
      if (serialNumber.trim()) fd.append('serial_number', serialNumber.trim())
      fd.append('default_condition', defaultCondition)
      if (estimatedValue !== '') fd.append('estimated_value', estimatedValue)
      if (notes.trim()) fd.append('notes', notes.trim())
      if (category === 'vehicle') {
        const cleanedVehicle: Record<string, string> = {}
        Object.entries(vehicleDetails).forEach(([k, v]) => {
          if (v !== undefined && v !== null && String(v).trim() !== '') {
            cleanedVehicle[k] = String(v).trim()
          }
        })
        fd.append('vehicle_details', JSON.stringify(cleanedVehicle))
        if (titleDocFile) {
          fd.append('title_document', titleDocFile)
        }
        if (removeTitleDoc && !titleDocFile) {
          fd.append('remove_title_document', '1')
        }
      }
      removeImages.forEach((url) => fd.append('remove_images[]', url))
      files.forEach((f) => fd.append('images[]', f))

      return editing
        ? api.upload(`asset-catalog/${editing.id}`, fd)
        : api.upload('asset-catalog', fd)
    },
    onSuccess: () => {
      toast.success(
        editing
          ? t('assetsPage.catalogUpdated', { defaultValue: 'Artigo atualizado no catálogo.' })
          : t('assetsPage.catalogCreated', { defaultValue: 'Artigo cadastrado no catálogo com sucesso.' }),
      )
      onOpenChange(false)
      onSaved()
    },
    onError: (e) => toast.error(getApiErrorMessage(e, t('assetsPage.saveError'))),
  })

  return (
    <Dialog open={open} onOpenChange={onOpenChange}>
      <DialogContent className="flex max-h-[90vh] w-[95vw] sm:max-w-2xl flex-col overflow-hidden p-0">
        <DialogHeader className="shrink-0 border-b border-border bg-muted/25 px-6 py-4 pr-12">
          <div className="flex items-center gap-3">
            <div className="flex h-10 w-10 items-center justify-center rounded-lg bg-primary/10 text-primary shrink-0">
              <PackagePlus className="h-5 w-5" />
            </div>
            <div>
              <DialogTitle className="text-base">
                {editing
                  ? t('assetsPage.editCatalogTitle', { defaultValue: 'Editar Artigo / Bem' })
                  : t('assetsPage.newCatalogItem', { defaultValue: 'Cadastrar Artigo / Bem' })}
              </DialogTitle>
              <DialogDescription className="text-xs mt-0.5">
                {t('assetsPage.catalogModalDesc', { defaultValue: 'Registe o artigo com imagens para selecioná-lo rapidamente na atribuição aos funcionários.' })}
              </DialogDescription>
            </div>
          </div>
        </DialogHeader>

        <div className="flex-1 min-h-0 overflow-y-auto px-6 py-5 space-y-5">
          <div className="rounded-xl border border-border bg-muted/10 p-4 space-y-3">
            <p className="text-xs font-bold uppercase tracking-wide text-muted-foreground">
              {t('assetsPage.catalogSectionId', { defaultValue: 'Identificação do Artigo' })}
            </p>
            <div className="grid grid-cols-1 gap-3 sm:grid-cols-3">
              <div className="space-y-1.5 sm:col-span-2">
                <Label className="text-xs">{t('assetsPage.assetNameRequired')}</Label>
                <Input
                  value={name}
                  onChange={(e) => setName(e.target.value)}
                  placeholder={t('assetsPage.assetNamePlaceholder')}
                  className="bg-background"
                />
              </div>
              <div className="space-y-1.5">
                <Label className="text-xs">{t('assetsPage.category')}</Label>
                <Select value={category} onValueChange={setCategory}>
                  <SelectTrigger className="bg-background"><SelectValue /></SelectTrigger>
                  <SelectContent>
                    {Object.entries(CATEGORY_KEYS).map(([k, key]) => (
                      <SelectItem key={k} value={k}>{t(key)}</SelectItem>
                    ))}
                  </SelectContent>
                </Select>
              </div>
            </div>
            <div className="grid grid-cols-1 gap-3 sm:grid-cols-3">
              <div className="space-y-1.5">
                <Label className="text-xs">
                  {category === 'vehicle' ? 'Marca / Modelo' : t('assetsPage.brandModelLabel')}
                </Label>
                <Input
                  value={brandModel}
                  onChange={(e) => setBrandModel(e.target.value)}
                  className="bg-background"
                  placeholder={category === 'vehicle' ? 'Ex: Toyota Hilux' : 'Ex: Dell Latitude 5540'}
                />
              </div>
              <div className="space-y-1.5">
                <Label className="text-xs">
                  {category === 'vehicle' ? 'Matrícula / Código' : t('assetsPage.assetCodeLabel')}
                </Label>
                <Input
                  value={assetCode}
                  onChange={(e) => setAssetCode(e.target.value)}
                  className="bg-background font-mono"
                  placeholder={category === 'vehicle' ? 'Ex: LD-12-34-AB' : 'Ex: PAT-001'}
                />
              </div>
              <div className="space-y-1.5">
                <Label className="text-xs">
                  {category === 'vehicle' ? 'N.º Chassis / VIN' : t('assetsPage.serialNumberLabel')}
                </Label>
                <Input
                  value={serialNumber}
                  onChange={(e) => setSerialNumber(e.target.value)}
                  className="bg-background font-mono"
                  placeholder={category === 'vehicle' ? 'Ex: JTMHU09J...' : 'Ex: SN123456'}
                />
              </div>
            </div>
          </div>

          {category === 'vehicle' && (
            <div className="rounded-xl border border-primary/30 bg-primary/[0.03] p-4 space-y-4">
              <div className="flex flex-wrap items-center justify-between gap-2">
                <div className="flex items-center gap-2">
                  <Car className="h-4 w-4 text-primary" />
                  <p className="text-xs font-bold uppercase tracking-wide text-primary">
                    Título do Veículo & Dados da Viatura
                  </p>
                </div>
                {titleDocFile && (
                  <Button
                    type="button"
                    size="sm"
                    variant="secondary"
                    className="h-7 gap-1.5 text-xs"
                    disabled={isExtractingTitle}
                    onClick={() => void handleExtractVehicleTitle(titleDocFile)}
                  >
                    {isExtractingTitle ? (
                      <Loader2 className="h-3.5 w-3.5 animate-spin" />
                    ) : (
                      <FileSearch className="h-3.5 w-3.5" />
                    )}
                    {isExtractingTitle ? 'A extrair dados...' : 'Extrair Dados do Título'}
                  </Button>
                )}
              </div>

              <div className="space-y-2">
                <label
                  onDragOver={(e) => {
                    e.preventDefault()
                    setIsTitleDragging(true)
                  }}
                  onDragLeave={() => setIsTitleDragging(false)}
                  onDrop={(e) => {
                    e.preventDefault()
                    setIsTitleDragging(false)
                    handleTitleDocPick(e.dataTransfer.files?.[0] ?? null)
                  }}
                  className={`flex cursor-pointer flex-col items-center justify-center rounded-lg border-2 border-dashed px-4 py-4 text-center transition-colors ${
                    isTitleDragging ? 'border-primary bg-primary/10' : 'border-primary/30 bg-background hover:bg-muted/30'
                  }`}
                >
                  <UploadCloud className="h-6 w-6 text-primary mb-1" />
                  <p className="text-xs font-medium text-foreground">
                    {titleDocFile
                      ? `Selecionado: ${titleDocFile.name}`
                      : 'Subir Título do Veículo / Livrete (Imagem ou PDF)'}
                  </p>
                  <p className="text-[11px] text-muted-foreground mt-0.5">
                    O documento será guardado e pode extrair automaticamente os dados para preencher o formulário.
                  </p>
                  <input
                    type="file"
                    accept=".pdf,image/jpeg,image/png,image/webp"
                    className="hidden"
                    onChange={(e) => handleTitleDocPick(e.target.files?.[0] ?? null)}
                  />
                </label>

                {editing?.has_title_document && !removeTitleDoc && !titleDocFile && (
                  <div className="flex flex-wrap items-center justify-between gap-2 rounded-lg border border-emerald-500/30 bg-emerald-500/5 px-3 py-2 text-xs">
                    <span className="truncate font-medium text-emerald-700 dark:text-emerald-300">
                      <FileText className="inline mr-1.5 h-3.5 w-3.5" />
                      {editing.title_document_name || 'Título do Veículo guardado'}
                    </span>
                    <div className="flex items-center gap-1.5">
                      <Button
                        type="button"
                        size="sm"
                        variant="outline"
                        className="h-7 px-2 text-[11px]"
                        onClick={() =>
                          void api.downloadFile(
                            `asset-catalog/${editing.id}/title-document?inline=0`,
                            editing.title_document_name || `titulo-veiculo-${editing.id}.pdf`,
                          )
                        }
                      >
                        <Download className="mr-1 h-3 w-3" />
                        Descarregar
                      </Button>
                      <Button
                        type="button"
                        size="sm"
                        variant="ghost"
                        className="h-7 px-2 text-[11px] text-destructive"
                        onClick={() => setRemoveTitleDoc(true)}
                      >
                        Remover
                      </Button>
                    </div>
                  </div>
                )}
              </div>

              <div className="space-y-3 border-t border-border/60 pt-3">
                <p className="text-[11px] font-semibold uppercase tracking-wide text-muted-foreground">
                  Identificação do Veículo
                </p>
                <div className="grid grid-cols-1 gap-3 sm:grid-cols-3">
                  <div className="space-y-1">
                    <Label className="text-xs">Matrícula</Label>
                    <Input
                      value={vehicleDetails.license_plate ?? ''}
                      onChange={(e) => {
                        const val = e.target.value.toUpperCase()
                        updateVehicleField('license_plate', val)
                        setAssetCode(val)
                      }}
                      placeholder="LD-12-34-AB"
                      className="bg-background font-mono"
                    />
                  </div>
                  <div className="space-y-1">
                    <Label className="text-xs">Marca</Label>
                    <Input
                      value={vehicleDetails.brand ?? ''}
                      onChange={(e) => updateVehicleField('brand', e.target.value)}
                      placeholder="Ex: Toyota"
                      className="bg-background"
                    />
                  </div>
                  <div className="space-y-1">
                    <Label className="text-xs">Modelo</Label>
                    <Input
                      value={vehicleDetails.model ?? ''}
                      onChange={(e) => updateVehicleField('model', e.target.value)}
                      placeholder="Ex: Hilux 2.4"
                      className="bg-background"
                    />
                  </div>
                  <div className="space-y-1">
                    <Label className="text-xs">Ano de Fabrico</Label>
                    <Input
                      value={vehicleDetails.year ?? ''}
                      onChange={(e) => updateVehicleField('year', e.target.value)}
                      placeholder="Ex: 2024"
                      className="bg-background"
                    />
                  </div>
                  <div className="space-y-1">
                    <Label className="text-xs">Cor</Label>
                    <Input
                      value={vehicleDetails.color ?? ''}
                      onChange={(e) => updateVehicleField('color', e.target.value)}
                      placeholder="Ex: Branco"
                      className="bg-background"
                    />
                  </div>
                  <div className="space-y-1">
                    <Label className="text-xs">N.º do Título / Livrete</Label>
                    <Input
                      value={vehicleDetails.title_number ?? ''}
                      onChange={(e) => updateVehicleField('title_number', e.target.value)}
                      placeholder="N.º do documento"
                      className="bg-background font-mono"
                    />
                  </div>
                </div>
              </div>

              <div className="space-y-3 border-t border-border/60 pt-3">
                <p className="text-[11px] font-semibold uppercase tracking-wide text-muted-foreground">
                  Especificações Técnicas
                </p>
                <div className="grid grid-cols-1 gap-3 sm:grid-cols-3">
                  <div className="space-y-1">
                    <Label className="text-xs">N.º Quadro / Chassis (VIN)</Label>
                    <Input
                      value={vehicleDetails.chassis_number ?? ''}
                      onChange={(e) => {
                        const val = e.target.value.toUpperCase()
                        updateVehicleField('chassis_number', val)
                        setSerialNumber(val)
                      }}
                      className="bg-background font-mono"
                    />
                  </div>
                  <div className="space-y-1">
                    <Label className="text-xs">N.º do Motor</Label>
                    <Input
                      value={vehicleDetails.engine_number ?? ''}
                      onChange={(e) => updateVehicleField('engine_number', e.target.value.toUpperCase())}
                      className="bg-background font-mono"
                    />
                  </div>
                  <div className="space-y-1">
                    <Label className="text-xs">Combustível</Label>
                    <Select
                      value={vehicleDetails.fuel_type || '__none'}
                      onValueChange={(v) => updateVehicleField('fuel_type', v === '__none' ? '' : v)}
                    >
                      <SelectTrigger className="bg-background"><SelectValue placeholder="Selecionar" /></SelectTrigger>
                      <SelectContent>
                        <SelectItem value="__none">—</SelectItem>
                        <SelectItem value="Gasolina">Gasolina</SelectItem>
                        <SelectItem value="Gasóleo">Gasóleo (Diesel)</SelectItem>
                        <SelectItem value="Híbrido">Híbrido</SelectItem>
                        <SelectItem value="Eléctrico">Eléctrico</SelectItem>
                        <SelectItem value="GPL">GPL</SelectItem>
                      </SelectContent>
                    </Select>
                  </div>
                  <div className="space-y-1">
                    <Label className="text-xs">Cilindrada</Label>
                    <Input
                      value={vehicleDetails.engine_capacity ?? ''}
                      onChange={(e) => updateVehicleField('engine_capacity', e.target.value)}
                      placeholder="Ex: 2400 cc"
                      className="bg-background"
                    />
                  </div>
                  <div className="space-y-1">
                    <Label className="text-xs">Lotação (Lugares)</Label>
                    <Input
                      value={vehicleDetails.seats ?? ''}
                      onChange={(e) => updateVehicleField('seats', e.target.value)}
                      placeholder="Ex: 5"
                      className="bg-background"
                    />
                  </div>
                  <div className="space-y-1">
                    <Label className="text-xs">Peso Bruto</Label>
                    <Input
                      value={vehicleDetails.gross_weight ?? ''}
                      onChange={(e) => updateVehicleField('gross_weight', e.target.value)}
                      placeholder="Ex: 2800 kg"
                      className="bg-background"
                    />
                  </div>
                  <div className="space-y-1">
                    <Label className="text-xs">Espécie / Categoria</Label>
                    <Input
                      value={vehicleDetails.vehicle_category ?? ''}
                      onChange={(e) => updateVehicleField('vehicle_category', e.target.value)}
                      placeholder="Ex: Ligeiro Passageiros"
                      className="bg-background"
                    />
                  </div>
                  <div className="space-y-1">
                    <Label className="text-xs">Quilometragem (km)</Label>
                    <Input
                      value={vehicleDetails.mileage ?? ''}
                      onChange={(e) => updateVehicleField('mileage', e.target.value)}
                      placeholder="Ex: 45000"
                      className="bg-background font-mono"
                    />
                  </div>
                </div>
              </div>

              <div className="space-y-3 border-t border-border/60 pt-3">
                <p className="text-[11px] font-semibold uppercase tracking-wide text-muted-foreground">
                  Registo, Propriedade, Seguro & Inspeção
                </p>
                <div className="grid grid-cols-1 gap-3 sm:grid-cols-3">
                  <div className="space-y-1 sm:col-span-2">
                    <Label className="text-xs">Proprietário Registado</Label>
                    <Input
                      value={vehicleDetails.owner_name ?? ''}
                      onChange={(e) => updateVehicleField('owner_name', e.target.value)}
                      className="bg-background"
                    />
                  </div>
                  <div className="space-y-1">
                    <Label className="text-xs">NIF do Proprietário</Label>
                    <Input
                      value={vehicleDetails.owner_tax_id ?? ''}
                      onChange={(e) => updateVehicleField('owner_tax_id', e.target.value)}
                      className="bg-background font-mono"
                    />
                  </div>
                  <div className="space-y-1">
                    <Label className="text-xs">Data da 1.ª Matrícula</Label>
                    <Input
                      type="date"
                      value={vehicleDetails.first_registration_date ?? ''}
                      onChange={(e) => updateVehicleField('first_registration_date', e.target.value)}
                      className="bg-background"
                    />
                  </div>
                  <div className="space-y-1">
                    <Label className="text-xs">Data de Emissão do Título</Label>
                    <Input
                      type="date"
                      value={vehicleDetails.registration_date ?? ''}
                      onChange={(e) => updateVehicleField('registration_date', e.target.value)}
                      className="bg-background"
                    />
                  </div>
                  <div className="space-y-1">
                    <Label className="text-xs">Validade da Inspeção</Label>
                    <Input
                      type="date"
                      value={vehicleDetails.inspection_expiry ?? ''}
                      onChange={(e) => updateVehicleField('inspection_expiry', e.target.value)}
                      className="bg-background"
                    />
                  </div>
                  <div className="space-y-1">
                    <Label className="text-xs">Seguradora</Label>
                    <Input
                      value={vehicleDetails.insurance_company ?? ''}
                      onChange={(e) => updateVehicleField('insurance_company', e.target.value)}
                      className="bg-background"
                    />
                  </div>
                  <div className="space-y-1">
                    <Label className="text-xs">N.º Apólice</Label>
                    <Input
                      value={vehicleDetails.insurance_policy ?? ''}
                      onChange={(e) => updateVehicleField('insurance_policy', e.target.value)}
                      className="bg-background font-mono"
                    />
                  </div>
                  <div className="space-y-1">
                    <Label className="text-xs">Validade do Seguro</Label>
                    <Input
                      type="date"
                      value={vehicleDetails.insurance_expiry ?? ''}
                      onChange={(e) => updateVehicleField('insurance_expiry', e.target.value)}
                      className="bg-background"
                    />
                  </div>
                </div>
              </div>
            </div>
          )}

          <div className="rounded-xl border border-border bg-muted/10 p-4 space-y-3">
            <p className="text-xs font-bold uppercase tracking-wide text-muted-foreground">
              {t('assetsPage.catalogSectionValuation', { defaultValue: 'Condição & Avaliação' })}
            </p>
            <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
              <div className="space-y-1.5">
                <Label className="text-xs">{t('assetsPage.conditionLabel')}</Label>
                <Select value={defaultCondition} onValueChange={setDefaultCondition}>
                  <SelectTrigger className="bg-background"><SelectValue /></SelectTrigger>
                  <SelectContent>
                    {Object.entries(CONDITION_KEYS).map(([k, key]) => (
                      <SelectItem key={k} value={k}>{t(key)}</SelectItem>
                    ))}
                  </SelectContent>
                </Select>
              </div>
              <div className="space-y-1.5">
                <Label className="text-xs">{t('assetsPage.estimatedValueLabel')}</Label>
                <Input
                  type="number"
                  min="0"
                  step="0.01"
                  value={estimatedValue}
                  onChange={(e) => setEstimatedValue(e.target.value)}
                  className="bg-background font-mono"
                  placeholder="0.00"
                />
              </div>
            </div>
          </div>

          <div className="rounded-xl border border-border bg-muted/10 p-4 space-y-3">
            <div className="flex items-center justify-between">
              <p className="text-xs font-bold uppercase tracking-wide text-muted-foreground">
                {t('assetsPage.imagesUploadLabel', { defaultValue: 'Galeria de Imagens (Cloudinary)' })}
              </p>
              <span className="text-[11px] text-muted-foreground">
                {existingImages.length + files.length} / 10
              </span>
            </div>

            <label
              onDragOver={(e) => {
                e.preventDefault()
                setIsDragging(true)
              }}
              onDragLeave={() => setIsDragging(false)}
              onDrop={(e) => {
                e.preventDefault()
                setIsDragging(false)
                appendImageFiles(e.dataTransfer.files)
              }}
              className={`flex cursor-pointer flex-col items-center justify-center rounded-lg border-2 border-dashed px-4 py-5 text-center transition-colors ${
                isDragging ? 'border-primary bg-primary/5' : 'border-border bg-background hover:bg-muted/30'
              }`}
            >
              <UploadCloud className="h-7 w-7 text-muted-foreground mb-1.5" />
              <p className="text-xs font-medium text-foreground">
                {t('assetsPage.dropzoneTitle', { defaultValue: 'Clique ou arraste imagens aqui' })}
              </p>
              <p className="text-[11px] text-muted-foreground mt-0.5">
                JPG, PNG, WEBP, GIF — até 10 MB por imagem
              </p>
              <input
                type="file"
                accept="image/*"
                multiple
                className="hidden"
                onChange={(e) => appendImageFiles(e.target.files)}
              />
            </label>

            {(existingImages.length > 0 || previews.length > 0) && (
              <div className="grid grid-cols-3 gap-2.5 sm:grid-cols-5 pt-1">
                {existingImages.map((url) => (
                  <div key={url} className="group relative aspect-square overflow-hidden rounded-lg border border-border bg-background">
                    <img src={url} alt="" className="h-full w-full object-cover" />
                    <button
                      type="button"
                      onClick={() => {
                        setExistingImages((prev) => prev.filter((u) => u !== url))
                        setRemoveImages((prev) => [...prev, url])
                      }}
                      className="absolute right-1 top-1 rounded-full bg-black/70 p-1 text-white opacity-90 hover:bg-destructive"
                      title={t('common.remove', { defaultValue: 'Remover' })}
                    >
                      <X className="h-3 w-3" />
                    </button>
                  </div>
                ))}
                {previews.map((url, i) => (
                  <div key={url} className="group relative aspect-square overflow-hidden rounded-lg border border-primary/40 bg-background">
                    <img src={url} alt="" className="h-full w-full object-cover" />
                    <button
                      type="button"
                      onClick={() => setFiles((prev) => prev.filter((_, idx) => idx !== i))}
                      className="absolute right-1 top-1 rounded-full bg-black/70 p-1 text-white opacity-90 hover:bg-destructive"
                      title={t('common.remove', { defaultValue: 'Remover' })}
                    >
                      <X className="h-3 w-3" />
                    </button>
                  </div>
                ))}
              </div>
            )}
          </div>

          <div className="space-y-1.5">
            <Label className="text-xs">{t('assetsPage.notesLabel')}</Label>
            <Textarea
              rows={2}
              value={notes}
              onChange={(e) => setNotes(e.target.value)}
              placeholder={t('assetsPage.catalogNotesPlaceholder', { defaultValue: 'Especificações, garantia ou observações gerais do artigo...' })}
            />
          </div>
        </div>

        <DialogFooter className="shrink-0 border-t border-border bg-muted/20 px-6 py-3.5 gap-2">
          <Button variant="outline" onClick={() => onOpenChange(false)}>{t('assetsPage.cancel')}</Button>
          <Button disabled={!name.trim() || save.isPending} onClick={() => save.mutate()}>
            {save.isPending && <Loader2 className="mr-2 h-4 w-4 animate-spin" />}
            {t('common.save', { defaultValue: 'Guardar' })}
          </Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>
  )
}
