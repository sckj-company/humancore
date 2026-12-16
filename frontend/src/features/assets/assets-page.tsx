import { useEffect, useState } from 'react'
import { useSearchParams } from 'react-router-dom'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { useTranslation } from 'react-i18next'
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
  assigned: 'assetsPage.statuses.assigned',
  returned: 'assetsPage.statuses.returned',
  damaged_pending: 'assetsPage.statuses.damaged_pending',
  lost_unreturned: 'assetsPage.statuses.lost_unreturned',
  maintenance: 'assetsPage.statuses.maintenance',
}

export function AssetsPage() {
  const { t } = useTranslation()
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
    items.every((item) => item.name.trim().length > 0)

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
            {canManage && (
              <Button onClick={openCreate}>
                <Plus className="mr-2 h-4 w-4" />
                {t('assetsPage.assignAsset')}
              </Button>
            )}
          </div>
        }
      />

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
                  <SelectItem key={k} value={k}>{t(key)}</SelectItem>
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
                        <Badge variant="outline">{STATUS_KEYS[r.status] ? t(STATUS_KEYS[r.status]) : r.status_label}</Badge>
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
          </CardContent>
        </Card>
      )}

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

                      <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
                        <div className="space-y-1.5">
                          <Label className="text-xs">{t('assetsPage.assetNameRequired')}</Label>
                          <Input
                            value={item.name}
                            onChange={(e) => updateItem(idx, { name: e.target.value })}
                            placeholder={t('assetsPage.assetNamePlaceholder')}
                            className="bg-background"
                          />
                        </div>
                        <div className="space-y-1.5">
                          <Label className="text-xs">{t('assetsPage.category')}</Label>
                          <Select value={item.category} onValueChange={(v) => updateItem(idx, { category: v })}>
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
                          <Label className="text-xs">{t('assetsPage.brandModelLabel')}</Label>
                          <Input
                            value={item.brand_model}
                            onChange={(e) => updateItem(idx, { brand_model: e.target.value })}
                            className="bg-background"
                          />
                        </div>
                        <div className="space-y-1.5">
                          <Label className="text-xs">{t('assetsPage.assetCodeLabel')}</Label>
                          <Input
                            value={item.asset_code}
                            onChange={(e) => updateItem(idx, { asset_code: e.target.value })}
                            className="bg-background font-mono"
                          />
                        </div>
                        <div className="space-y-1.5">
                          <Label className="text-xs">{t('assetsPage.serialNumberLabel')}</Label>
                          <Input
                            value={item.serial_number}
                            onChange={(e) => updateItem(idx, { serial_number: e.target.value })}
                            className="bg-background font-mono"
                          />
                        </div>
                      </div>

                      <div className="grid grid-cols-1 gap-3 sm:grid-cols-3">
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
                          <Label className="text-xs">{t('assetsPage.estimatedValueLabel')}</Label>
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
                          <Label className="text-xs">{t('assetsPage.itemNotesLabel')}</Label>
                          <Input
                            value={item.notes}
                            onChange={(e) => updateItem(idx, { notes: e.target.value })}
                            placeholder={t('assetsPage.itemNotesPlaceholder')}
                            className="bg-background"
                          />
                        </div>
                      </div>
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
    </div>
  )
}
