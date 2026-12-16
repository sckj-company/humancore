import { useMemo, useState } from 'react'
import { Link } from 'react-router-dom'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { useTranslation } from 'react-i18next'
import {
  Laptop,
  Smartphone,
  Car,
  ShieldCheck,
  Wrench,
  KeyRound,
  Package,
  Plus,
  Pencil,
  Trash2,
  CheckCircle2,
  AlertTriangle,
  RotateCcw,
  Loader2,
  Search,
  DollarSign,
  FileText,
} from 'lucide-react'
import { toast } from 'sonner'
import { api, getApiErrorMessage } from '@/lib/api'
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card'
import { Button } from '@/components/ui/button'
import { Badge } from '@/components/ui/badge'
import { Input } from '@/components/ui/input'
import { Label } from '@/components/ui/label'
import { Textarea } from '@/components/ui/textarea'
import {
  Select,
  SelectContent,
  SelectItem,
  SelectTrigger,
  SelectValue,
} from '@/components/ui/select'
import {
  Dialog,
  DialogContent,
  DialogDescription,
  DialogFooter,
  DialogHeader,
  DialogTitle,
} from '@/components/ui/dialog'
import { PdfLanguageDialog, usePdfLanguagePrompt, type PdfLanguage } from '@/components/shared/pdf-language-dialog'
import { AssetDocumentActions } from '@/features/assets/asset-document-actions'
import type {
  AssetCatalogItem,
  EmployeeAsset,
  EmployeeAssetCategory,
  EmployeeAssetCondition,
  EmployeeAssetsResponse,
  EmployeeAssetStatus,
  Paginated,
} from '@/types'

interface EmployeeAssetsTabProps {
  employeeId: number
  employeeName: string
  canManage: boolean
  currency: string
  locale: string
}

const CATEGORY_OPTIONS: Array<{ value: EmployeeAssetCategory; labelKey: string }> = [
  { value: 'computer', labelKey: 'assetsPage.categories.computer' },
  { value: 'phone', labelKey: 'assetsPage.categories.phone' },
  { value: 'vehicle', labelKey: 'assetsPage.categories.vehicle' },
  { value: 'uniform', labelKey: 'assetsPage.categories.uniform' },
  { value: 'tool', labelKey: 'assetsPage.categories.tool' },
  { value: 'furniture', labelKey: 'assetsPage.categories.furniture' },
  { value: 'access_card', labelKey: 'assetsPage.categories.access_card' },
  { value: 'other', labelKey: 'assetsPage.categories.other' },
]

const CONDITION_OPTIONS: Array<{ value: EmployeeAssetCondition; labelKey: string; color: string }> = [
  { value: 'new', labelKey: 'assetsPage.conditions.new', color: 'bg-emerald-500/10 text-emerald-700 border-emerald-500/30' },
  { value: 'good', labelKey: 'assetsPage.conditions.good', color: 'bg-sky-500/10 text-sky-700 border-sky-500/30' },
  { value: 'fair', labelKey: 'assetsPage.conditions.fair', color: 'bg-amber-500/10 text-amber-700 border-amber-500/30' },
  { value: 'damaged', labelKey: 'assetsPage.conditions.damaged', color: 'bg-orange-500/15 text-orange-700 border-orange-500/30' },
  { value: 'lost', labelKey: 'assetsPage.conditions.lost', color: 'bg-destructive/15 text-destructive border-destructive/30' },
]

const STATUS_OPTIONS: Array<{ value: EmployeeAssetStatus; labelKey: string; color: string }> = [
  { value: 'assigned', labelKey: 'assetsPage.statuses.assigned', color: 'bg-primary/10 text-primary border-primary/30' },
  { value: 'returned', labelKey: 'assetsPage.statuses.returned', color: 'bg-emerald-500/10 text-emerald-700 border-emerald-500/30' },
  { value: 'damaged_pending', labelKey: 'assetsPage.statuses.damaged_pending_full', color: 'bg-orange-500/15 text-orange-700 border-orange-500/30' },
  { value: 'lost_unreturned', labelKey: 'assetsPage.statuses.lost_unreturned', color: 'bg-destructive/15 text-destructive border-destructive/30' },
  { value: 'maintenance', labelKey: 'assetsPage.statuses.maintenance', color: 'bg-amber-500/10 text-amber-700 border-amber-500/30' },
]

function CategoryIcon({ category }: { category: EmployeeAssetCategory }) {
  switch (category) {
    case 'computer':
      return <Laptop className="h-4 w-4" />
    case 'phone':
      return <Smartphone className="h-4 w-4" />
    case 'vehicle':
      return <Car className="h-4 w-4" />
    case 'uniform':
      return <ShieldCheck className="h-4 w-4" />
    case 'tool':
      return <Wrench className="h-4 w-4" />
    case 'access_card':
      return <KeyRound className="h-4 w-4" />
    default:
      return <Package className="h-4 w-4" />
  }
}

interface DraftAssetItem {
  asset_catalog_item_id: string
  name: string
  category: EmployeeAssetCategory
  asset_code: string
  serial_number: string
  brand_model: string
  condition: EmployeeAssetCondition
  estimated_value: string
  image_url: string
  notes: string
}

const createEmptyDraftItem = (): DraftAssetItem => ({
  asset_catalog_item_id: '',
  name: '',
  category: 'computer',
  asset_code: '',
  serial_number: '',
  brand_model: '',
  condition: 'good',
  estimated_value: '',
  image_url: '',
  notes: '',
})

export function EmployeeAssetsTab({
  employeeId,
  employeeName,
  canManage,
  currency,
  locale,
}: EmployeeAssetsTabProps) {
  const { t } = useTranslation()
  const qc = useQueryClient()
  const todayStr = new Date().toISOString().slice(0, 10)

  const [search, setSearch] = useState('')
  const [statusFilter, setStatusFilter] = useState('all')
  const [dialogOpen, setDialogOpen] = useState(false)
  const [editingAsset, setEditingAsset] = useState<EmployeeAsset | null>(null)
  const [downloadingReceipt, setDownloadingReceipt] = useState(false)
  const [items, setItems] = useState<DraftAssetItem[]>([createEmptyDraftItem()])
  const pdfPrompt = usePdfLanguagePrompt()
  const [form, setForm] = useState({
    name: '',
    category: 'computer' as EmployeeAssetCategory,
    asset_code: '',
    serial_number: '',
    brand_model: '',
    condition: 'good' as EmployeeAssetCondition,
    status: 'assigned' as EmployeeAssetStatus,
    estimated_value: '',
    chargeable_amount: '',
    deduct_on_termination: true,
    assigned_at: todayStr,
    expected_return_at: '',
    returned_at: '',
    return_notes: '',
    notes: '',
  })

  const { data, isLoading } = useQuery<EmployeeAssetsResponse>({
    queryKey: ['employee-assets', employeeId],
    queryFn: () => api.get<EmployeeAssetsResponse>(`employees/${employeeId}/assets`),
  })

  const catalogQuery = useQuery({
    queryKey: ['asset-catalog'],
    queryFn: () => api.get<Paginated<AssetCatalogItem>>('asset-catalog', { per_page: 100 }),
  })
  const catalogItems = catalogQuery.data?.data ?? []

  const assets = data?.items ?? []
  const summary = data?.summary ?? {
    total_count: 0,
    assigned_count: 0,
    returned_count: 0,
    issue_count: 0,
    total_estimated_value: 0,
    active_assigned_value: 0,
    pending_liability_amount: 0,
  }

  const fmtCurrency = (val: number) =>
    new Intl.NumberFormat(locale, { style: 'currency', currency }).format(val || 0)

  const filteredAssets = useMemo(() => {
    const q = search.trim().toLowerCase()
    return assets.filter((item) => {
      if (statusFilter !== 'all' && item.status !== statusFilter) return false
      if (q) {
        const hay = `${item.name} ${item.asset_code ?? ''} ${item.serial_number ?? ''} ${item.brand_model ?? ''}`.toLowerCase()
        if (!hay.includes(q)) return false
      }
      return true
    })
  }, [assets, search, statusFilter])

  const openCreateDialog = () => {
    setEditingAsset(null)
    setItems([createEmptyDraftItem()])
    setForm({
      name: '',
      category: 'computer',
      asset_code: '',
      serial_number: '',
      brand_model: '',
      condition: 'good',
      status: 'assigned',
      estimated_value: '',
      chargeable_amount: '',
      deduct_on_termination: true,
      assigned_at: todayStr,
      expected_return_at: '',
      returned_at: '',
      return_notes: '',
      notes: '',
    })
    setDialogOpen(true)
  }

  const updateDraftItem = (index: number, patch: Partial<DraftAssetItem>) => {
    setItems((prev) => prev.map((item, idx) => (idx === index ? { ...item, ...patch } : item)))
  }

  const addDraftItem = () => {
    setItems((prev) => [...prev, createEmptyDraftItem()])
  }

  const removeDraftItem = (index: number) => {
    setItems((prev) => (prev.length > 1 ? prev.filter((_, idx) => idx !== index) : prev))
  }

  const handleDownloadEmployeeReceipt = () => {
    pdfPrompt.requestPdf(async (lang: PdfLanguage) => {
      setDownloadingReceipt(true)
      try {
        await api.downloadFilePost(
          `employees/${employeeId}/assets/receipt.pdf`,
          { lang },
          `termo-recebimento-${employeeId}.pdf`,
        )
      } catch (e) {
        toast.error(getApiErrorMessage(e, t('assetsPage.receiptPdfError')))
      } finally {
        setDownloadingReceipt(false)
      }
    })
  }

  const openEditDialog = (asset: EmployeeAsset, markAsReturned = false) => {
    setEditingAsset(asset)
    setForm({
      name: asset.name,
      category: asset.category,
      asset_code: asset.asset_code ?? '',
      serial_number: asset.serial_number ?? '',
      brand_model: asset.brand_model ?? '',
      condition: asset.condition,
      status: markAsReturned ? 'returned' : asset.status,
      estimated_value: String(asset.estimated_value ?? 0),
      chargeable_amount: String(asset.chargeable_amount ?? 0),
      deduct_on_termination: asset.deduct_on_termination,
      assigned_at: asset.assigned_at ?? todayStr,
      expected_return_at: asset.expected_return_at ?? '',
      returned_at: markAsReturned ? (asset.returned_at || todayStr) : (asset.returned_at ?? ''),
      return_notes: asset.return_notes ?? '',
      notes: asset.notes ?? '',
    })
    setDialogOpen(true)
  }

  const saveMutation = useMutation({
    mutationFn: () => {
      if (editingAsset) {
        const payload = {
          name: form.name.trim(),
          category: form.category,
          asset_code: form.asset_code.trim() || null,
          serial_number: form.serial_number.trim() || null,
          brand_model: form.brand_model.trim() || null,
          condition: form.condition,
          status: form.status,
          estimated_value: Number(form.estimated_value) || 0,
          chargeable_amount: Number(form.chargeable_amount) || 0,
          deduct_on_termination: form.deduct_on_termination,
          assigned_at: form.assigned_at || null,
          expected_return_at: form.expected_return_at || null,
          returned_at: form.returned_at || null,
          return_notes: form.return_notes.trim() || null,
          notes: form.notes.trim() || null,
        }
        return api.put(`employees/${employeeId}/assets/${editingAsset.id}`, payload)
      }

      const payload = {
        assigned_at: form.assigned_at || null,
        deduct_on_termination: form.deduct_on_termination,
        notes: form.notes.trim() || null,
        items: items.map((item) => ({
          asset_catalog_item_id: item.asset_catalog_item_id ? Number(item.asset_catalog_item_id) : null,
          name: item.name.trim(),
          category: item.category,
          asset_code: item.asset_code.trim() || null,
          serial_number: item.serial_number.trim() || null,
          brand_model: item.brand_model.trim() || null,
          image_url: item.image_url || null,
          condition: item.condition,
          status: 'assigned',
          estimated_value: Number(item.estimated_value) || 0,
          notes: item.notes.trim() || null,
        })),
      }
      return api.post<{ ids?: number[]; receipt_batch_code?: string }>(`employees/${employeeId}/assets`, payload)
    },
    onSuccess: () => {
      toast.success(
        editingAsset
          ? t('employeeDetail.assets.updated', { defaultValue: 'Activo atualizado com sucesso.' })
          : items.length > 1
            ? t('assetsPage.createdMultipleToast', { count: items.length })
            : t('employeeDetail.assets.created', { defaultValue: 'Activo atribuído ao funcionário.' }),
      )
      setDialogOpen(false)
      qc.invalidateQueries({ queryKey: ['employee-assets', employeeId] })
      qc.invalidateQueries({ queryKey: ['assets-global'] })
    },
    onError: (e) =>
      toast.error(getApiErrorMessage(e, t('employeeDetail.assets.saveError', { defaultValue: 'Não foi possível guardar o activo.' }))),
  })

  const deleteMutation = useMutation({
    mutationFn: (assetId: number) => api.delete(`employees/${employeeId}/assets/${assetId}`),
    onSuccess: () => {
      toast.success(t('employeeDetail.assets.deleted', { defaultValue: 'Activo removido.' }))
      qc.invalidateQueries({ queryKey: ['employee-assets', employeeId] })
    },
    onError: (e) =>
      toast.error(getApiErrorMessage(e, t('employeeDetail.assets.deleteError', { defaultValue: 'Erro ao eliminar activo.' }))),
  })

  return (
    <div className="mt-6 space-y-6">
      {/* KPI Summary Cards */}
      <div className="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
        <Card className="p-4 flex items-center gap-3">
          <div className="rounded-lg bg-primary/10 p-2.5 text-primary">
            <Package className="h-5 w-5" />
          </div>
          <div>
            <p className="text-xs text-muted-foreground font-medium">
              {t('employeeDetail.assets.inPossession', { defaultValue: 'Em Posse do Funcionário' })}
            </p>
            <p className="text-xl font-bold text-foreground">
              {summary.assigned_count}{' '}
              <span className="text-xs font-normal text-muted-foreground">{t('assetsPage.tab.totalSuffix', { total: summary.total_count })}</span>
            </p>
          </div>
        </Card>

        <Card className="p-4 flex items-center gap-3">
          <div className="rounded-lg bg-emerald-500/10 p-2.5 text-emerald-600">
            <CheckCircle2 className="h-5 w-5" />
          </div>
          <div>
            <p className="text-xs text-muted-foreground font-medium">
              {t('employeeDetail.assets.returned', { defaultValue: 'Activos Devolvidos' })}
            </p>
            <p className="text-xl font-bold text-foreground">{summary.returned_count}</p>
          </div>
        </Card>

        <Card className="p-4 flex items-center gap-3">
          <div className="rounded-lg bg-orange-500/10 p-2.5 text-orange-600">
            <AlertTriangle className="h-5 w-5" />
          </div>
          <div>
            <p className="text-xs text-muted-foreground font-medium">
              {t('employeeDetail.assets.damagedOrLost', { defaultValue: 'Com Dano ou Extravio' })}
            </p>
            <p className="text-xl font-bold text-foreground">{summary.issue_count}</p>
          </div>
        </Card>

        <Card className="p-4 flex items-center gap-3">
          <div className="rounded-lg bg-rose-500/10 p-2.5 text-rose-600">
            <DollarSign className="h-5 w-5" />
          </div>
          <div className="min-w-0">
            <p className="text-xs text-muted-foreground font-medium">
              {t('employeeDetail.assets.pendingLiability', { defaultValue: 'Valor Imputável / Em Risco' })}
            </p>
            <p className="text-sm font-bold font-mono truncate text-foreground">
              {fmtCurrency(summary.pending_liability_amount)}
            </p>
            <p className="text-[11px] text-muted-foreground">
              {t('employeeDetail.assets.deductibleOnTermination', { defaultValue: 'Abatível na rescisão se não devolvido' })}
            </p>
          </div>
        </Card>
      </div>

      {/* Main Assets Table Card */}
      <Card>
        <CardHeader className="pb-3">
          <div className="flex flex-col sm:flex-row sm:items-center justify-between gap-3">
            <div>
              <CardTitle className="text-base flex items-center gap-2">
                <Laptop className="h-4 w-4 text-primary" />
                {t('employeeDetail.assets.heading', { defaultValue: 'Controlo de Activos e Equipamentos Atribuídos' })}
              </CardTitle>
              <CardDescription>
                {t('employeeDetail.assets.description', {
                  defaultValue: 'Acompanhe o estado de conservação, devoluções e responsabilidades financeiras sobre equipamentos da empresa.',
                })}
              </CardDescription>
            </div>
            <div className="flex flex-wrap items-center gap-2">
              {assets.length > 0 && (
                <Button
                  size="sm"
                  variant="outline"
                  className="gap-1.5"
                  disabled={downloadingReceipt}
                  onClick={handleDownloadEmployeeReceipt}
                >
                  {downloadingReceipt ? (
                    <Loader2 className="h-4 w-4 animate-spin" />
                  ) : (
                    <FileText className="h-4 w-4" />
                  )}
                  {t('assetsPage.tab.receiptPdfBtn')}
                </Button>
              )}
              {canManage && (
                <Button size="sm" className="gap-1.5" onClick={openCreateDialog}>
                  <Plus className="h-4 w-4" />
                  {t('employeeDetail.assets.assignButton', { defaultValue: 'Atribuir Activo' })}
                </Button>
              )}
            </div>
          </div>
        </CardHeader>
        <CardContent className="space-y-4">
          <div className="flex flex-wrap items-center gap-3">
            <div className="relative min-w-[200px] flex-1">
              <Search className="absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-muted-foreground" />
              <Input
                value={search}
                onChange={(e) => setSearch(e.target.value)}
                placeholder={t('employeeDetail.assets.searchPlaceholder', {
                  defaultValue: 'Filtrar por nome, código de património ou nº de série...',
                })}
                className="h-9 pl-9"
              />
            </div>
            <Select value={statusFilter} onValueChange={setStatusFilter}>
              <SelectTrigger className="h-9 w-full sm:w-52">
                <SelectValue placeholder={t('assetsPage.statusPlaceholder')} />
              </SelectTrigger>
              <SelectContent>
                <SelectItem value="all">{t('assetsPage.allStatuses')}</SelectItem>
                {STATUS_OPTIONS.map((opt) => (
                  <SelectItem key={opt.value} value={opt.value}>
                    {t(opt.labelKey)}
                  </SelectItem>
                ))}
              </SelectContent>
            </Select>
          </div>

          {isLoading ? (
            <div className="flex items-center justify-center py-12 text-muted-foreground text-sm">
              <Loader2 className="mr-2 h-4 w-4 animate-spin" />
              {t('assetsPage.tab.loadingAssigned')}
            </div>
          ) : filteredAssets.length === 0 ? (
            <div className="flex flex-col items-center justify-center rounded-lg border border-dashed border-border py-12 text-center">
              <div className="rounded-full bg-primary/10 p-4 mb-3 text-primary">
                <Package className="h-8 w-8" />
              </div>
              <p className="text-sm font-semibold">
                {t('employeeDetail.assets.emptyTitle', { defaultValue: 'Nenhum activo registado' })}
              </p>
              <p className="text-xs text-muted-foreground mt-1 max-w-sm">
                {t('employeeDetail.assets.emptyDescription', {
                  defaultValue: 'Registe computadores, telemóveis, viaturas, EPIs ou ferramentas entregues a este funcionário.',
                })}
              </p>
              {canManage && (
                <Button size="sm" variant="outline" className="mt-4 gap-1.5" onClick={openCreateDialog}>
                  <Plus className="h-3.5 w-3.5" />
                  {t('employeeDetail.assets.assignButton', { defaultValue: 'Atribuir Activo' })}
                </Button>
              )}
            </div>
          ) : (
            <div className="rounded-lg border border-border overflow-x-auto">
              <table className="w-full min-w-[820px] text-sm">
                <thead>
                  <tr className="bg-muted/50 text-left text-xs uppercase text-muted-foreground">
                    <th className="px-4 py-3 font-semibold">{t('assetsPage.colAssetEquipment')}</th>
                    <th className="px-4 py-3 font-semibold">{t('assetsPage.colCodeSerial')}</th>
                    <th className="px-4 py-3 font-semibold">{t('assetsPage.colCondition')}</th>
                    <th className="px-4 py-3 font-semibold">{t('assetsPage.colCurrentStatus')}</th>
                    <th className="px-4 py-3 font-semibold text-right">{t('assetsPage.colEstimatedValue')}</th>
                    <th className="px-4 py-3 font-semibold text-right">{t('assetsPage.colChargeablePending')}</th>
                    <th className="px-4 py-3 font-semibold">{t('assetsPage.colDates')}</th>
                    <th className="px-4 py-3 font-semibold">{t('assetsPage.colReceiptSignature')}</th>
                    {canManage && <th className="px-4 py-3 font-semibold text-right">{t('assetsPage.colActions')}</th>}
                  </tr>
                </thead>
                <tbody className="divide-y divide-border">
                  {filteredAssets.map((asset) => {
                    const conditionOpt = CONDITION_OPTIONS.find((c) => c.value === asset.condition)
                    const statusOpt = STATUS_OPTIONS.find((s) => s.value === asset.status)

                    return (
                      <tr key={asset.id} className="hover:bg-muted/30 transition-colors">
                        <td className="px-4 py-3">
                          <div className="flex items-start gap-2.5">
                            <div className="rounded-lg bg-primary/10 p-2 text-primary shrink-0 mt-0.5">
                              <CategoryIcon category={asset.category} />
                            </div>
                            <div>
                              <p className="font-semibold text-foreground">{asset.name}</p>
                              <p className="text-xs text-muted-foreground">
                                {t(`assetsPage.categories.${asset.category}`, { defaultValue: asset.category_label })}
                                {asset.brand_model ? ` · ${asset.brand_model}` : ''}
                              </p>
                              {asset.notes && (
                                <p className="text-[11px] text-muted-foreground italic mt-0.5 line-clamp-1">
                                  {asset.notes}
                                </p>
                              )}
                            </div>
                          </div>
                        </td>
                        <td className="px-4 py-3 font-mono text-xs">
                          <div>{asset.asset_code || '—'}</div>
                          {asset.serial_number && (
                            <div className="text-[11px] text-muted-foreground">S/N: {asset.serial_number}</div>
                          )}
                        </td>
                        <td className="px-4 py-3">
                          <Badge variant="outline" className={`text-xs ${conditionOpt?.color ?? ''}`}>
                            {conditionOpt ? t(conditionOpt.labelKey) : (asset.condition_label ?? asset.condition)}
                          </Badge>
                        </td>
                        <td className="px-4 py-3">
                          <div className="flex flex-col items-start gap-1">
                            <Badge variant="outline" className={`text-xs ${statusOpt?.color ?? ''}`}>
                              {statusOpt ? t(statusOpt.labelKey) : (asset.status_label ?? asset.status)}
                            </Badge>
                            {asset.is_settled && (
                              <Badge variant="secondary" className="text-[10px] h-4 px-1.5">
                                {t('assetsPage.tab.settledBadge')}
                              </Badge>
                            )}
                          </div>
                        </td>
                        <td className="px-4 py-3 text-right font-mono text-xs">
                          {fmtCurrency(asset.estimated_value)}
                        </td>
                        <td className="px-4 py-3 text-right font-mono text-xs">
                          {asset.pending_liability_amount > 0 ? (
                            <span className="font-semibold text-destructive">
                              {fmtCurrency(asset.pending_liability_amount)}
                            </span>
                          ) : (
                            <span className="text-muted-foreground">—</span>
                          )}
                        </td>
                        <td className="px-4 py-3 text-xs text-muted-foreground">
                          <div>{t('assetsPage.tab.assignedPrefix')} <span className="font-mono">{asset.assigned_at ?? '—'}</span></div>
                          {asset.returned_at && (
                            <div className="text-emerald-600">
                              {t('assetsPage.tab.returnedPrefix')} <span className="font-mono">{asset.returned_at}</span>
                            </div>
                          )}
                        </td>
                        <td className="px-4 py-3">
                          <AssetDocumentActions
                            asset={asset}
                            employeeName={employeeName}
                            canUpload={canManage}
                            basePath={`employees/${employeeId}/assets`}
                            compact
                          />
                        </td>
                        {canManage && (
                          <td className="px-4 py-3 text-right">
                            <div className="flex items-center justify-end gap-1">
                              {asset.status !== 'returned' && (
                                <Button
                                  size="sm"
                                  variant="outline"
                                  className="h-7 px-2 text-xs gap-1"
                                  title={t('assetsPage.tab.returnTitle')}
                                  onClick={() => openEditDialog(asset, true)}
                                >
                                  <RotateCcw className="h-3 w-3" />
                                  {t('assetsPage.tab.returnBtn')}
                                </Button>
                              )}
                              <Button
                                size="icon-sm"
                                variant="ghost"
                                onClick={() => openEditDialog(asset, false)}
                              >
                                <Pencil className="h-3.5 w-3.5" />
                              </Button>
                              <Button
                                size="icon-sm"
                                variant="ghost"
                                className="text-destructive hover:text-destructive"
                                disabled={deleteMutation.isPending}
                                onClick={() => {
                                  if (window.confirm(t('assetsPage.confirmDelete', { name: asset.name }))) {
                                    deleteMutation.mutate(asset.id)
                                  }
                                }}
                              >
                                <Trash2 className="h-3.5 w-3.5" />
                              </Button>
                            </div>
                          </td>
                        )}
                      </tr>
                    )
                  })}
                </tbody>
              </table>
            </div>
          )}
        </CardContent>
      </Card>

      {/* Dialog: Criar / Editar Activo */}
      <Dialog open={dialogOpen} onOpenChange={setDialogOpen}>
        <DialogContent className="flex max-h-[92vh] w-[95vw] max-w-[95vw] sm:max-w-4xl flex-col overflow-hidden p-0">
          <DialogHeader className="shrink-0 border-b border-border bg-muted/20 px-6 py-4 pr-12">
            <DialogTitle className="flex items-center gap-2 text-lg">
              <Laptop className="h-5 w-5 text-primary" />
              {editingAsset ? t('assetsPage.tab.editModalTitle') : t('assetsPage.tab.createModalTitle')}
            </DialogTitle>
            <DialogDescription>
              {t('assetsPage.tab.modalDescPrefix')} <strong>{employeeName}</strong>. {t('assetsPage.tab.modalDescSuffix')}
            </DialogDescription>
          </DialogHeader>

          <div className="flex-1 min-h-0 overflow-y-auto px-6 py-5 space-y-5">
            {editingAsset ? (
              <>
                {/* Bloco 1: Identificação do Activo */}
            <div className="rounded-xl border border-border bg-muted/15 p-4 space-y-4">
              <p className="text-xs font-bold uppercase tracking-wide text-muted-foreground">
                {t('assetsPage.tab.section1Edit')}
              </p>
              <div className="grid grid-cols-1 gap-4 sm:grid-cols-3">
                <div className="sm:col-span-3">
                  <Label className="text-xs font-semibold">
                    {t('assetsPage.tab.assetFullNameLabel')} <span className="text-destructive">*</span>
                  </Label>
                  <Input
                    value={form.name}
                    onChange={(e) => setForm((p) => ({ ...p, name: e.target.value }))}
                    placeholder={t('assetsPage.tab.assetFullNamePlaceholder')}
                    className="mt-1.5 bg-background"
                  />
                </div>

                <div>
                  <Label className="text-xs font-semibold">{t('assetsPage.category')}</Label>
                  <Select
                    value={form.category}
                    onValueChange={(v) => setForm((p) => ({ ...p, category: v as EmployeeAssetCategory }))}
                  >
                    <SelectTrigger className="mt-1.5 bg-background">
                      <SelectValue />
                    </SelectTrigger>
                    <SelectContent>
                      {CATEGORY_OPTIONS.map((opt) => (
                        <SelectItem key={opt.value} value={opt.value}>
                          {t(opt.labelKey)}
                        </SelectItem>
                      ))}
                    </SelectContent>
                  </Select>
                </div>

                <div>
                  <Label className="text-xs font-semibold">{t('assetsPage.brandModelLabel')}</Label>
                  <Input
                    value={form.brand_model}
                    onChange={(e) => setForm((p) => ({ ...p, brand_model: e.target.value }))}
                    placeholder={t('assetsPage.tab.brandModelPlaceholder')}
                    className="mt-1.5 bg-background"
                  />
                </div>

                <div>
                  <Label className="text-xs font-semibold">{t('assetsPage.tab.assetCodeFullLabel')}</Label>
                  <Input
                    value={form.asset_code}
                    onChange={(e) => setForm((p) => ({ ...p, asset_code: e.target.value }))}
                    placeholder={t('assetsPage.tab.assetCodePlaceholder')}
                    className="mt-1.5 bg-background font-mono"
                  />
                </div>

                <div className="sm:col-span-3">
                  <Label className="text-xs font-semibold">{t('assetsPage.tab.serialNumberFullLabel')}</Label>
                  <Input
                    value={form.serial_number}
                    onChange={(e) => setForm((p) => ({ ...p, serial_number: e.target.value }))}
                    placeholder={t('assetsPage.tab.serialNumberPlaceholder')}
                    className="mt-1.5 bg-background font-mono"
                  />
                </div>
              </div>
            </div>

            {/* Bloco 2: Estado, Conservação e Valores */}
            <div className="rounded-xl border border-border bg-muted/15 p-4 space-y-4">
              <p className="text-xs font-bold uppercase tracking-wide text-muted-foreground">
                {t('assetsPage.tab.section2Edit')}
              </p>
              <div className="grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-4">
                <div>
                  <Label className="text-xs font-semibold">{t('assetsPage.physicalConditionLabel')}</Label>
                  <Select
                    value={form.condition}
                    onValueChange={(v) => setForm((p) => ({ ...p, condition: v as EmployeeAssetCondition }))}
                  >
                    <SelectTrigger className="mt-1.5 bg-background">
                      <SelectValue />
                    </SelectTrigger>
                    <SelectContent>
                      {CONDITION_OPTIONS.map((opt) => (
                        <SelectItem key={opt.value} value={opt.value}>
                          {t(opt.labelKey)}
                        </SelectItem>
                      ))}
                    </SelectContent>
                  </Select>
                </div>

                <div>
                  <Label className="text-xs font-semibold">{t('assetsPage.tab.possessionStatusLabel')}</Label>
                  <Select
                    value={form.status}
                    onValueChange={(v) =>
                      setForm((p) => ({
                        ...p,
                        status: v as EmployeeAssetStatus,
                        returned_at: v === 'returned' && !p.returned_at ? todayStr : p.returned_at,
                      }))
                    }
                  >
                    <SelectTrigger className="mt-1.5 bg-background">
                      <SelectValue />
                    </SelectTrigger>
                    <SelectContent>
                      {STATUS_OPTIONS.map((opt) => (
                        <SelectItem key={opt.value} value={opt.value}>
                          {t(opt.labelKey)}
                        </SelectItem>
                      ))}
                    </SelectContent>
                  </Select>
                </div>

                <div>
                  <Label className="text-xs font-semibold">{t('assetsPage.tab.estimatedValueCurrency', { currency })}</Label>
                  <Input
                    type="number"
                    min="0"
                    step="0.01"
                    value={form.estimated_value}
                    onChange={(e) => setForm((p) => ({ ...p, estimated_value: e.target.value }))}
                    placeholder="0.00"
                    className="mt-1.5 bg-background font-mono"
                  />
                </div>

                <div>
                  <Label className="text-xs font-semibold">{t('assetsPage.tab.chargeableValueCurrency', { currency })}</Label>
                  <Input
                    type="number"
                    min="0"
                    step="0.01"
                    value={form.chargeable_amount}
                    onChange={(e) => setForm((p) => ({ ...p, chargeable_amount: e.target.value }))}
                    placeholder={t('assetsPage.tab.chargeablePlaceholder')}
                    className="mt-1.5 bg-background font-mono"
                  />
                </div>
              </div>
            </div>

            {/* Bloco 3: Datas, Devolução e Termo */}
            <div className="rounded-xl border border-border bg-muted/15 p-4 space-y-4">
              <p className="text-xs font-bold uppercase tracking-wide text-muted-foreground">
                {t('assetsPage.tab.section3Edit')}
              </p>
              <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
                <div>
                  <Label className="text-xs font-semibold">{t('assetsPage.tab.deliveryDateLabel')}</Label>
                  <Input
                    type="date"
                    value={form.assigned_at}
                    onChange={(e) => setForm((p) => ({ ...p, assigned_at: e.target.value }))}
                    className="mt-1.5 bg-background"
                  />
                </div>

                <div>
                  <Label className="text-xs font-semibold">{t('assetsPage.tab.returnDateLabel')}</Label>
                  <Input
                    type="date"
                    value={form.returned_at}
                    onChange={(e) => setForm((p) => ({ ...p, returned_at: e.target.value }))}
                    className="mt-1.5 bg-background"
                  />
                </div>

                <label className="sm:col-span-2 flex cursor-pointer items-center justify-between gap-3 rounded-lg border border-border bg-background px-4 py-3">
                  <div>
                    <p className="text-sm font-medium">{t('assetsPage.tab.deductTerminationTitle')}</p>
                    <p className="text-xs text-muted-foreground">
                      {t('assetsPage.tab.deductTerminationDesc')}
                    </p>
                  </div>
                  <input
                    type="checkbox"
                    checked={form.deduct_on_termination}
                    onChange={(e) => setForm((p) => ({ ...p, deduct_on_termination: e.target.checked }))}
                    className="h-4 w-4 shrink-0"
                  />
                </label>

                <div className="sm:col-span-2">
                  <Label className="text-xs font-semibold">{t('assetsPage.tab.notesResponsibilityLabel')}</Label>
                  <Textarea
                    rows={2}
                    value={form.notes}
                    onChange={(e) => setForm((p) => ({ ...p, notes: e.target.value }))}
                    placeholder={t('assetsPage.tab.notesResponsibilityPlaceholder')}
                    className="mt-1.5 bg-background"
                  />
                </div>
              </div>
            </div>
              </>
            ) : (
              <div className="space-y-4">
                <div className="flex items-center justify-between">
                  <p className="text-xs font-bold uppercase tracking-wide text-muted-foreground">
                    {t('assetsPage.tab.section1Create', { count: items.length })}
                  </p>
                  <Button type="button" size="sm" variant="outline" className="gap-1.5" onClick={addDraftItem}>
                    <Plus className="h-3.5 w-3.5" />
                    {t('assetsPage.addAnotherItem')}
                  </Button>
                </div>

                <div className="space-y-3">
                  {items.map((item, idx) => (
                    <div key={idx} className="rounded-xl border border-border bg-muted/15 p-4 space-y-3">
                      <div className="flex items-center justify-between">
                        <span className="text-xs font-semibold text-muted-foreground">{t('assetsPage.itemNumber', { num: idx + 1 })}</span>
                        {items.length > 1 && (
                          <Button
                            type="button"
                            size="icon-sm"
                            variant="ghost"
                            className="text-destructive hover:text-destructive"
                            onClick={() => removeDraftItem(idx)}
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
                            {t('assetsPage.noCatalogItemsAssignDesc', { defaultValue: 'Cadastre primeiro os artigos/bens em Activos & Bens para poder selecioná-los na atribuição.' })}
                          </p>
                          <Button asChild size="sm" variant="outline">
                            <Link to="/assets">
                              {t('assetsPage.goToCatalog', { defaultValue: 'Ir para Catálogo de Artigos' })}
                            </Link>
                          </Button>
                        </div>
                      ) : (
                        <>
                          <div className="space-y-1">
                            <Label className="text-xs font-semibold">
                              {t('assetsPage.selectRegisteredAsset', { defaultValue: 'Artigo / Bem Cadastrado' })} <span className="text-destructive">*</span>
                            </Label>
                            <Select
                              value={item.asset_catalog_item_id || undefined}
                              onValueChange={(val) => {
                                const found = catalogItems.find((c) => String(c.id) === val)
                                if (found) {
                                  updateDraftItem(idx, {
                                    asset_catalog_item_id: String(found.id),
                                    name: found.name,
                                    category: found.category,
                                    asset_code: found.asset_code ?? '',
                                    serial_number: found.serial_number ?? '',
                                    brand_model: found.brand_model ?? '',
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
                                    {` · ${fmtCurrency(Number(c.estimated_value ?? 0))}`}
                                  </SelectItem>
                                ))}
                              </SelectContent>
                            </Select>
                          </div>

                          {item.asset_catalog_item_id && (
                            <div className="flex items-center gap-3 rounded-lg border border-border bg-background p-3">
                              {item.image_url ? (
                                <img src={item.image_url} alt={item.name} className="h-11 w-11 rounded-md border object-cover shrink-0" />
                              ) : (
                                <div className="flex h-11 w-11 items-center justify-center rounded-md border bg-muted/40 text-muted-foreground shrink-0">
                                  <Package className="h-5 w-5" />
                                </div>
                              )}
                              <div className="min-w-0 flex-1">
                                <p className="text-sm font-semibold truncate">{item.name}</p>
                                <p className="text-xs text-muted-foreground truncate">
                                  {[item.brand_model, item.asset_code, item.serial_number ? `S/N: ${item.serial_number}` : '']
                                    .filter(Boolean)
                                    .join(' · ') || '—'}
                                </p>
                              </div>
                              <div className="text-right shrink-0">
                                <p className="text-xs font-mono font-semibold">{fmtCurrency(Number(item.estimated_value || 0))}</p>
                              </div>
                            </div>
                          )}

                          <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
                            <div>
                              <Label className="text-xs font-semibold">{t('assetsPage.physicalConditionLabel')}</Label>
                              <Select
                                value={item.condition}
                                onValueChange={(v) => updateDraftItem(idx, { condition: v as EmployeeAssetCondition })}
                              >
                                <SelectTrigger className="mt-1.5 bg-background">
                                  <SelectValue />
                                </SelectTrigger>
                                <SelectContent>
                                  {CONDITION_OPTIONS.map((opt) => (
                                    <SelectItem key={opt.value} value={opt.value}>
                                      {t(opt.labelKey)}
                                    </SelectItem>
                                  ))}
                                </SelectContent>
                              </Select>
                            </div>
                            <div>
                              <Label className="text-xs font-semibold">{t('assetsPage.itemNotesLabel')}</Label>
                              <Input
                                value={item.notes}
                                onChange={(e) => updateDraftItem(idx, { notes: e.target.value })}
                                placeholder={t('assetsPage.itemNotesPlaceholder')}
                                className="mt-1.5 bg-background"
                              />
                            </div>
                          </div>
                        </>
                      )}
                    </div>
                  ))}
                </div>

                <div className="rounded-xl border border-border bg-muted/15 p-4 space-y-3">
                  <p className="text-xs font-bold uppercase tracking-wide text-muted-foreground">
                    {t('assetsPage.tab.section2Create')}
                  </p>
                  <div>
                    <Label className="text-xs font-semibold">{t('assetsPage.tab.deliveryDateLabel')}</Label>
                    <Input
                      type="date"
                      value={form.assigned_at}
                      onChange={(e) => setForm((p) => ({ ...p, assigned_at: e.target.value }))}
                      className="mt-1.5 bg-background"
                    />
                  </div>

                  <label className="flex cursor-pointer items-center justify-between gap-3 rounded-lg border border-border bg-background px-4 py-3">
                    <div>
                      <p className="text-sm font-medium">{t('assetsPage.tab.deductTerminationTitle')}</p>
                      <p className="text-xs text-muted-foreground">
                        {t('assetsPage.tab.deductTerminationDesc')}
                      </p>
                    </div>
                    <input
                      type="checkbox"
                      checked={form.deduct_on_termination}
                      onChange={(e) => setForm((p) => ({ ...p, deduct_on_termination: e.target.checked }))}
                      className="h-4 w-4 shrink-0"
                    />
                  </label>

                  <div>
                    <Label className="text-xs font-semibold">{t('assetsPage.generalNotesLabel')}</Label>
                    <Textarea
                      rows={2}
                      value={form.notes}
                      onChange={(e) => setForm((p) => ({ ...p, notes: e.target.value }))}
                      placeholder={t('assetsPage.generalNotesPlaceholder')}
                      className="mt-1.5 bg-background"
                    />
                  </div>
                </div>
              </div>
            )}
          </div>

          <DialogFooter className="shrink-0 border-t border-border bg-muted/20 px-6 py-3.5 gap-2">
            <Button variant="outline" size="sm" onClick={() => setDialogOpen(false)} disabled={saveMutation.isPending}>
              {t('assetsPage.cancel')}
            </Button>
            <Button
              size="sm"
              onClick={() => saveMutation.mutate()}
              disabled={
                saveMutation.isPending ||
                (editingAsset ? !form.name.trim() : items.length === 0 || items.some((i) => !i.asset_catalog_item_id))
              }
            >
              {saveMutation.isPending && <Loader2 className="mr-1.5 h-4 w-4 animate-spin" />}
              {editingAsset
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
