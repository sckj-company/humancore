import { useEffect, useState } from 'react'
import { useSearchParams } from 'react-router-dom'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { useTranslation } from 'react-i18next'
import { Building2, FileDown, Loader2, Pencil, Plus, Trash2 } from 'lucide-react'
import { toast } from 'sonner'
import { api, getApiErrorMessage } from '@/lib/api'
import { useAuthStore, hasAnyRole, hasPermission } from '@/stores/auth-store'
import { Card, CardContent } from '@/components/ui/card'
import { Button } from '@/components/ui/button'
import { Badge } from '@/components/ui/badge'
import { Checkbox } from '@/components/ui/checkbox'
import { Input } from '@/components/ui/input'
import { Label } from '@/components/ui/label'
import { Textarea } from '@/components/ui/textarea'
import { Switch } from '@/components/ui/switch'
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
import { DocumentSignaturesButton } from '@/features/signatures/mobile-signature-dialog'
import type { AmountType, BonusStatus, BonusType, Department, EmployeeBonus, Paginated } from '@/types'

const statusStyle: Record<BonusStatus, string> = {
  active: 'bg-success/10 text-success',
  paid: 'bg-primary/10 text-primary',
  cancelled: 'bg-muted text-muted-foreground',
}

interface BonusesPageProps {
  bonusType: BonusType
  embeddedEmployee?: { id: number; full_name: string }
}

export function BonusesPage({ bonusType, embeddedEmployee }: BonusesPageProps) {
  const { t } = useTranslation()
  const [searchParams, setSearchParams] = useSearchParams()
  const qc = useQueryClient()
  const user = useAuthStore((s) => s.user)
  const canManage = hasAnyRole(user, ['super-admin', 'admin', 'hr-manager']) || hasPermission(user, 'create_benefit')

  const typeTitle = t(`bonusesPage.types.${bonusType}.title`)
  const typeDescription = t(`bonusesPage.types.${bonusType}.description`)

  const [search, setSearch] = useState('')
  const [employeeId, setEmployeeId] = useState(() => embeddedEmployee ? String(embeddedEmployee.id) : (searchParams.get('employee_id') ?? ''))
  const [departmentFilter, setDepartmentFilter] = useState('all')
  const [statusFilter, setStatusFilter] = useState('all')
  const [monthFilter, setMonthFilter] = useState('')
  const [selectedIds, setSelectedIds] = useState<number[]>([])
  const [dialogOpen, setDialogOpen] = useState(false)
  const [scopeMode, setScopeMode] = useState<'employee' | 'department'>('employee')
  const [editing, setEditing] = useState<EmployeeBonus | null>(null)

  const currentMonth = new Date().toISOString().slice(0, 7)
  const [form, setForm] = useState({
    employee_id: '',
    department_id: '',
    name: typeTitle,
    amount_type: 'fixed' as AmountType,
    amount: '',
    percentage: '',
    reference_month: currentMonth,
    effective_date: new Date().toISOString().slice(0, 10),
    is_recurring: false,
    is_taxable: true,
    status: 'active' as BonusStatus,
    notes: '',
  })

  const departmentsQuery = useQuery({
    queryKey: ['departments-list'],
    queryFn: () => api.get<Paginated<Department>>('departments', { per_page: 100 }),
  })
  const departments = departmentsQuery.data?.data ?? []

  useEffect(() => {
    const paramEmp = embeddedEmployee ? String(embeddedEmployee.id) : (searchParams.get('employee_id') ?? '')
    setEmployeeId(paramEmp)
    setSelectedIds([])
    setForm((prev) => ({
      ...prev,
      employee_id: paramEmp,
      name: t(`bonusesPage.types.${bonusType}.title`),
    }))
  }, [bonusType, embeddedEmployee, searchParams, t])

  const [page, setPage] = useState(1)
  const [perPage, setPerPage] = useState(30)

  useEffect(() => {
    setPage(1)
  }, [bonusType, search, employeeId, departmentFilter, statusFilter, monthFilter])

  const query = useQuery({
    queryKey: ['bonuses', bonusType, search, employeeId, departmentFilter, statusFilter, monthFilter, page, perPage],
    queryFn: () =>
      api.get<Paginated<EmployeeBonus>>('bonuses', {
        bonus_type: bonusType,
        search: search || undefined,
        employee_id: employeeId ? Number(employeeId) : undefined,
        department_id: departmentFilter !== 'all' ? Number(departmentFilter) : undefined,
        status: statusFilter !== 'all' ? statusFilter : undefined,
        reference_month: monthFilter || undefined,
        page,
        per_page: perPage,
      }),
  })

  const openCreate = (mode: 'employee' | 'department' = 'employee') => {
    setEditing(null)
    setScopeMode(mode)
    setForm({
      employee_id: employeeId || '',
      department_id: departmentFilter !== 'all' ? departmentFilter : '',
      name: typeTitle,
      amount_type: 'fixed',
      amount: '',
      percentage: '',
      reference_month: monthFilter || currentMonth,
      effective_date: new Date().toISOString().slice(0, 10),
      is_recurring: false,
      is_taxable: true,
      status: 'active',
      notes: '',
    })
    setDialogOpen(true)
  }

  const openEdit = (item: EmployeeBonus) => {
    setEditing(item)
    setScopeMode('employee')
    setForm({
      employee_id: String(item.employee_id),
      department_id: item.department_id ? String(item.department_id) : '',
      name: item.name,
      amount_type: item.amount_type ?? 'fixed',
      amount: item.amount_type === 'percentage' ? '' : String(item.amount),
      percentage: item.percentage != null ? String(item.percentage) : '',
      reference_month: item.reference_month ?? currentMonth,
      effective_date: item.effective_date ?? new Date().toISOString().slice(0, 10),
      is_recurring: item.is_recurring,
      is_taxable: item.is_taxable,
      status: item.status,
      notes: item.notes ?? '',
    })
    setDialogOpen(true)
  }

  const saveMutation = useMutation({
    mutationFn: () => {
      if (!editing && scopeMode === 'department') {
        return api.post('bonuses/department', {
          department_id: Number(form.department_id),
          bonus_type: bonusType,
          name: form.name,
          amount_type: form.amount_type,
          amount: form.amount_type === 'fixed' ? Number(form.amount) : null,
          percentage: form.amount_type === 'percentage' ? Number(form.percentage) : null,
          reference_month: form.is_recurring ? null : (form.reference_month || null),
          effective_date: form.effective_date || null,
          is_recurring: form.is_recurring,
          is_taxable: form.is_taxable,
          status: form.status,
          notes: form.notes || null,
        })
      }

      const payload = {
        employee_id: Number(form.employee_id),
        bonus_type: bonusType,
        name: form.name,
        amount_type: form.amount_type,
        amount: form.amount_type === 'fixed' ? Number(form.amount) : 0,
        percentage: form.amount_type === 'percentage' ? Number(form.percentage) : null,
        reference_month: form.is_recurring ? null : (form.reference_month || null),
        effective_date: form.effective_date || null,
        is_recurring: form.is_recurring,
        is_taxable: form.is_taxable,
        status: form.status,
        notes: form.notes || null,
      }
      return editing ? api.put(`bonuses/${editing.id}`, payload) : api.post('bonuses', payload)
    },
    onSuccess: () => {
      toast.success(
        editing
          ? t('bonusesPage.updatedToast')
          : scopeMode === 'department'
            ? t('bonusesPage.departmentCreatedToast', { defaultValue: 'Bónus distribuído pelo departamento com sucesso.' })
            : t('bonusesPage.createdToast'),
      )
      setDialogOpen(false)
      qc.invalidateQueries({ queryKey: ['bonuses'] })
    },
    onError: (e) => toast.error(getApiErrorMessage(e, t('bonusesPage.saveError'))),
  })

  const deleteMutation = useMutation({
    mutationFn: (id: number) => api.delete(`bonuses/${id}`),
    onSuccess: () => {
      toast.success(t('bonusesPage.deletedToast'))
      qc.invalidateQueries({ queryKey: ['bonuses'] })
    },
    onError: (e) => toast.error(getApiErrorMessage(e, t('bonusesPage.deleteError'))),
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

  return (
    <div className="space-y-6">
      {!embeddedEmployee ? (
        <PageHeader
          eyebrow={t('bonusesPage.eyebrow')}
          title={typeTitle}
          description={typeDescription}
          actions={
            <div className="flex flex-wrap items-center gap-2">
              <ReportExportBar
                endpoint="bonuses/report.pdf"
                filenamePrefix={`relatorio-bonus-${bonusType}`}
                selectedIds={selectedIds}
                onClearSelection={() => setSelectedIds([])}
                filters={{
                  bonus_type: bonusType,
                  employee_id: employeeId ? Number(employeeId) : undefined,
                  department_id: departmentFilter !== 'all' ? Number(departmentFilter) : undefined,
                  status: statusFilter !== 'all' ? statusFilter : undefined,
                  reference_month: monthFilter || undefined,
                  search: search || undefined,
                }}
              />
              {canManage && (
                <>
                  <Button variant="outline" onClick={() => openCreate('department')}>
                    <Building2 className="mr-2 h-4 w-4" />
                    {t('bonusesPage.newDepartmentBonus', { defaultValue: 'Bónus por Departamento' })}
                  </Button>
                  <Button onClick={() => openCreate('employee')}>
                    <Plus className="mr-2 h-4 w-4" />
                    {t('bonusesPage.newBonus')}
                  </Button>
                </>
              )}
            </div>
          }
        />
      ) : (
        <div className="flex flex-wrap items-center justify-end gap-2">
          <ReportExportBar
            endpoint="bonuses/report.pdf"
            filenamePrefix={`relatorio-bonus-${bonusType}`}
            selectedIds={selectedIds}
            onClearSelection={() => setSelectedIds([])}
            filters={{
              bonus_type: bonusType,
              employee_id: embeddedEmployee.id,
              status: statusFilter !== 'all' ? statusFilter : undefined,
              reference_month: monthFilter || undefined,
              search: search || undefined,
            }}
          />
          {canManage && (
            <Button size="sm" onClick={() => openCreate('employee')}>
              <Plus className="mr-1.5 h-4 w-4" />
              {t('bonusesPage.newBonus')}
            </Button>
          )}
        </div>
      )}

      <Card>
        <CardContent className="flex flex-wrap items-end gap-3 pt-6">
          <div className="flex-1 min-w-[200px] space-y-1.5">
            <Label className="text-xs">{t('bonusesPage.searchLabel')}</Label>
            <Input
              value={search}
              onChange={(e) => setSearch(e.target.value)}
              placeholder={t('bonusesPage.searchPlaceholder')}
            />
          </div>
          {!embeddedEmployee && (
            <>
              <div className="w-[240px] space-y-1.5">
                <Label className="text-xs">{t('bonusesPage.employee')}</Label>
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
              <div className="w-[200px] space-y-1.5">
                <Label className="text-xs">{t('employeesPage.department', { defaultValue: 'Departamento' })}</Label>
                <Select value={departmentFilter} onValueChange={setDepartmentFilter}>
                  <SelectTrigger><SelectValue /></SelectTrigger>
                  <SelectContent>
                    <SelectItem value="all">{t('bonusesPage.all')}</SelectItem>
                    {departments.map((d) => (
                      <SelectItem key={d.id} value={String(d.id)}>{d.name}</SelectItem>
                    ))}
                  </SelectContent>
                </Select>
              </div>
            </>
          )}
          <div className="space-y-1.5">
            <Label className="text-xs">{t('bonusesPage.refMonthShort')}</Label>
            <Input type="month" value={monthFilter} onChange={(e) => setMonthFilter(e.target.value)} className="w-[155px]" />
          </div>
          <div className="space-y-1.5">
            <Label className="text-xs">{t('bonusesPage.status')}</Label>
            <Select value={statusFilter} onValueChange={setStatusFilter}>
              <SelectTrigger className="w-[140px]"><SelectValue /></SelectTrigger>
              <SelectContent>
                <SelectItem value="all">{t('bonusesPage.all')}</SelectItem>
                <SelectItem value="active">{t('bonusesPage.statuses.active')}</SelectItem>
                <SelectItem value="paid">{t('bonusesPage.statuses.paid')}</SelectItem>
                <SelectItem value="cancelled">{t('bonusesPage.statuses.cancelled')}</SelectItem>
              </SelectContent>
            </Select>
          </div>
        </CardContent>
      </Card>

      {query.isLoading && <LoadingState />}
      {query.isError && <ErrorState message={t('bonusesPage.loadError')} onRetry={query.refetch} />}
      {!query.isLoading && rows.length === 0 && (
        <EmptyState title={t('bonusesPage.emptyTitle')} description={t('bonusesPage.emptyDescription')} />
      )}

      {rows.length > 0 && (
        <Card>
          <CardContent className="p-0">
            <div className="overflow-x-auto">
              <table className="w-full min-w-[820px]">
                <thead className="border-b border-border bg-muted/30 text-left text-xs uppercase text-muted-foreground">
                  <tr>
                    <th className="w-10 px-4 py-3">
                      <Checkbox checked={allSelected} onCheckedChange={toggleAll} aria-label={t('bonusesPage.selectAll')} />
                    </th>
                    <th className="px-4 py-3 font-medium">{t('bonusesPage.colEmployee')}</th>
                    <th className="px-4 py-3 font-medium">{t('bonusesPage.colDescription')}</th>
                    <th className="px-4 py-3 font-medium">{t('bonusesPage.colMonthRecurrence')}</th>
                    <th className="px-4 py-3 font-medium text-right">{t('bonusesPage.colAmount')}</th>
                    <th className="px-4 py-3 font-medium">{t('bonusesPage.colStatus')}</th>
                    <th className="px-4 py-3 font-medium text-right">{t('bonusesPage.colActions')}</th>
                  </tr>
                </thead>
                <tbody className="divide-y divide-border text-sm">
                  {rows.map((r) => (
                    <tr key={r.id} className="hover:bg-muted/30">
                      <td className="px-4 py-3">
                        <Checkbox
                          checked={selectedIds.includes(r.id)}
                          onCheckedChange={() => toggleOne(r.id)}
                          aria-label={t('bonusesPage.selectOne', { name: r.name })}
                        />
                      </td>
                      <td className="px-4 py-3">
                        <p className="font-medium">{r.employee?.full_name ?? `#${r.employee_id}`}</p>
                        <p className="text-xs text-muted-foreground">{r.employee?.employee_code}</p>
                      </td>
                      <td className="px-4 py-3">
                        <div className="flex flex-wrap items-center gap-1.5">
                          <p className="font-medium">{r.name}</p>
                          {r.department && (
                            <Badge variant="outline" className="text-[11px]">{r.department.name}</Badge>
                          )}
                        </div>
                        {r.notes && <p className="text-xs text-muted-foreground truncate max-w-[240px]">{r.notes}</p>}
                      </td>
                      <td className="px-4 py-3 text-muted-foreground">
                        {r.is_recurring ? (
                          <Badge variant="outline">{t('bonusesPage.recurringBadge')}</Badge>
                        ) : (
                          <span>{r.reference_month ?? '—'}</span>
                        )}
                      </td>
                      <td className="px-4 py-3 text-right font-mono font-medium">
                        {r.amount_type === 'percentage'
                          ? `${Number(r.percentage ?? 0).toLocaleString('pt-AO', { minimumFractionDigits: 2 })}%`
                          : `${r.amount.toLocaleString('pt-AO', { minimumFractionDigits: 2 })} AOA`}
                      </td>
                      <td className="px-4 py-3">
                        <Badge className={statusStyle[r.status]}>{t(`bonusesPage.statuses.${r.status}`, { defaultValue: r.status_label })}</Badge>
                      </td>
                      <td className="px-4 py-3 text-right">
                        <div className="flex justify-end gap-1">
                          <DocumentSignaturesButton
                            signableType="employee_bonus"
                            signableId={r.id}
                            documentTitle={r.name}
                            compact
                          />
                          <Button
                            variant="ghost"
                            size="icon-sm"
                            title={t('bonusesPage.downloadReceiptTitle')}
                            onClick={() => {
                              void api.downloadFile(`bonuses/${r.id}/receipt.pdf`, `comprovativo-bonus-${r.id}.pdf`)
                            }}
                          >
                            <FileDown className="h-3.5 w-3.5 text-primary" />
                          </Button>
                          {canManage && (
                            <>
                              <Button variant="ghost" size="icon-sm" onClick={() => openEdit(r)}>
                                <Pencil className="h-3.5 w-3.5" />
                              </Button>
                              <Button
                                variant="ghost"
                                size="icon-sm"
                                className="text-destructive"
                                onClick={() => deleteMutation.mutate(r.id)}
                              >
                                <Trash2 className="h-3.5 w-3.5" />
                              </Button>
                            </>
                          )}
                        </div>
                      </td>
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

      <Dialog open={dialogOpen} onOpenChange={setDialogOpen}>
        <DialogContent className="sm:max-w-lg">
          <DialogHeader>
            <DialogTitle>{editing ? t('bonusesPage.editModalTitle', { title: typeTitle }) : t('bonusesPage.createModalTitle', { title: typeTitle })}</DialogTitle>
            <DialogDescription>{t('bonusesPage.modalDesc')}</DialogDescription>
          </DialogHeader>
          <div className="grid gap-4 py-2 min-w-0 [&>*]:min-w-0">
            {!editing && scopeMode === 'department' ? (
              <div className="space-y-1.5">
                <Label>{t('employeesPage.department', { defaultValue: 'Departamento' })} *</Label>
                <Select value={form.department_id} onValueChange={(v) => setForm((p) => ({ ...p, department_id: v }))}>
                  <SelectTrigger><SelectValue placeholder={t('common.select', { defaultValue: 'Selecionar departamento' })} /></SelectTrigger>
                  <SelectContent>
                    {departments.map((d) => (
                      <SelectItem key={d.id} value={String(d.id)}>{d.name}</SelectItem>
                    ))}
                  </SelectContent>
                </Select>
                <p className="text-xs text-muted-foreground">
                  {t('bonusesPage.departmentHint', { defaultValue: 'Será atribuído a todos os funcionários ativos e aprovados deste departamento.' })}
                </p>
              </div>
            ) : (
              <div className="space-y-1.5">
                <Label>{t('bonusesPage.employeeRequired')}</Label>
                <EmployeeCombobox
                  value={form.employee_id}
                  onChange={(v) => setForm((p) => ({ ...p, employee_id: v }))}
                  disabled={Boolean(editing)}
                />
              </div>
            )}
            <div className="space-y-1.5">
              <Label>{t('bonusesPage.descriptionRequired')}</Label>
              <Input value={form.name} onChange={(e) => setForm((p) => ({ ...p, name: e.target.value }))} />
            </div>
            <div className="grid grid-cols-2 gap-3">
              <div className="space-y-1.5">
                <Label>{t('bonusesPage.amountTypeLabel', { defaultValue: 'Tipo de Cálculo' })}</Label>
                <Select
                  value={form.amount_type}
                  onValueChange={(v) => setForm((p) => ({ ...p, amount_type: v as AmountType }))}
                >
                  <SelectTrigger><SelectValue /></SelectTrigger>
                  <SelectContent>
                    <SelectItem value="fixed">{t('bonusesPage.amountTypeFixed', { defaultValue: 'Valor fixo (AOA)' })}</SelectItem>
                    <SelectItem value="percentage">{t('bonusesPage.amountTypePercentage', { defaultValue: 'Percentagem (%)' })}</SelectItem>
                  </SelectContent>
                </Select>
              </div>
              {form.amount_type === 'percentage' ? (
                <div className="space-y-1.5">
                  <Label>{t('bonusesPage.percentageRequired', { defaultValue: 'Percentagem (%) *' })}</Label>
                  <Input
                    type="number"
                    min="0.01"
                    max="100"
                    step="0.01"
                    value={form.percentage}
                    onChange={(e) => setForm((p) => ({ ...p, percentage: e.target.value }))}
                  />
                </div>
              ) : (
                <div className="space-y-1.5">
                  <Label>{t('bonusesPage.amountRequired')}</Label>
                  <Input
                    type="number"
                    min="0"
                    step="0.01"
                    value={form.amount}
                    onChange={(e) => setForm((p) => ({ ...p, amount: e.target.value }))}
                  />
                </div>
              )}
            </div>
            <div className="grid grid-cols-2 gap-3">
              <div className="space-y-1.5">
                <Label>{t('bonusesPage.refMonthLabel')}</Label>
                <Input
                  type="month"
                  disabled={form.is_recurring}
                  value={form.reference_month}
                  onChange={(e) => setForm((p) => ({ ...p, reference_month: e.target.value }))}
                />
              </div>
              <div className="space-y-1.5">
                <Label>{t('bonusesPage.status')}</Label>
                <Select value={form.status} onValueChange={(v) => setForm((p) => ({ ...p, status: v as BonusStatus }))}>
                  <SelectTrigger><SelectValue /></SelectTrigger>
                  <SelectContent>
                    <SelectItem value="active">{t('bonusesPage.statuses.active')}</SelectItem>
                    <SelectItem value="paid">{t('bonusesPage.statuses.paid')}</SelectItem>
                    <SelectItem value="cancelled">{t('bonusesPage.statuses.cancelled')}</SelectItem>
                  </SelectContent>
                </Select>
              </div>
            </div>
            <div className="flex items-center justify-between rounded-lg border border-border p-3">
              <div>
                <Label className="text-sm font-medium">{t('bonusesPage.recurringLabel')}</Label>
                <p className="text-xs text-muted-foreground">{t('bonusesPage.recurringDesc')}</p>
              </div>
              <Switch
                checked={form.is_recurring}
                onCheckedChange={(checked) => setForm((p) => ({ ...p, is_recurring: checked }))}
              />
            </div>
            <div className="flex items-center justify-between rounded-lg border border-border p-3">
              <div>
                <Label className="text-sm font-medium">{t('bonusesPage.taxableLabel')}</Label>
                <p className="text-xs text-muted-foreground">{t('bonusesPage.taxableDesc')}</p>
              </div>
              <Switch
                checked={form.is_taxable}
                onCheckedChange={(checked) => setForm((p) => ({ ...p, is_taxable: checked }))}
              />
            </div>
            <div className="space-y-1.5">
              <Label>{t('bonusesPage.notesLabel')}</Label>
              <Textarea
                rows={2}
                value={form.notes}
                onChange={(e) => setForm((p) => ({ ...p, notes: e.target.value }))}
              />
            </div>
          </div>
          <DialogFooter>
            <Button variant="outline" onClick={() => setDialogOpen(false)}>{t('bonusesPage.cancel')}</Button>
            <Button
              disabled={
                (scopeMode === 'department' && !editing ? !form.department_id : !form.employee_id)
                || !form.name
                || (form.amount_type === 'percentage' ? !form.percentage : !form.amount)
                || saveMutation.isPending
              }
              onClick={() => saveMutation.mutate()}
            >
              {saveMutation.isPending && <Loader2 className="mr-2 h-4 w-4 animate-spin" />}
              {t('bonusesPage.save')}
            </Button>
          </DialogFooter>
        </DialogContent>
      </Dialog>
    </div>
  )
}
