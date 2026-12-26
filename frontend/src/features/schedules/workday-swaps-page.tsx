import { useState } from 'react'
import { Link } from 'react-router-dom'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { useTranslation } from 'react-i18next'
import {
  AlertTriangle,
  ArrowLeftRight,
  CalendarDays,
  Check,
  CheckCircle2,
  Clock,
  FileCheck2,
  FileDown,
  Loader2,
  Plus,
  Trash2,
  Upload,
  X,
} from 'lucide-react'
import { toast } from 'sonner'
import { api, getApiErrorMessage } from '@/lib/api'
import { useAuthStore, hasAnyRole, hasPermission } from '@/stores/auth-store'
import { Card, CardContent } from '@/components/ui/card'
import { Button } from '@/components/ui/button'
import { Badge } from '@/components/ui/badge'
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
import { KpiCard } from '@/components/shared/kpi-card'
import { EmployeeCombobox } from '@/components/shared/employee-combobox'
import { PaginationBar } from '@/components/shared/pagination-bar'
import type { Paginated, WorkdaySwapRequest } from '@/types'

interface WorkdaySwapListResponse extends Omit<Paginated<WorkdaySwapRequest>, 'summary'> {
  allow_workday_swap?: boolean
  summary?: {
    total_records: number
    pending_count: number
    approved_count: number
    rejected_count: number
    signed_count: number
  }
}

const STATUS_STYLE: Record<string, string> = {
  pending: 'bg-warning/10 text-warning',
  approved: 'bg-success/10 text-success',
  rejected: 'bg-destructive/10 text-destructive',
  cancelled: 'bg-muted text-muted-foreground',
}

function formatDateLocale(iso: string | null | undefined, lang: string): string {
  if (!iso) return '—'
  const d = new Date(`${iso}T00:00:00`)
  if (Number.isNaN(d.getTime())) return iso
  const locale = lang === 'en' ? 'en-GB' : lang === 'zh' ? 'zh-CN' : 'pt-AO'
  return d.toLocaleDateString(locale, { weekday: 'short', day: '2-digit', month: '2-digit', year: 'numeric' })
}

export function WorkdaySwapsPage() {
  const { t, i18n } = useTranslation()
  const qc = useQueryClient()
  const user = useAuthStore((s) => s.user)
  const isManager = hasAnyRole(user, ['super-admin', 'admin', 'hr-manager', 'manager'])
  const canApprove = isManager || hasPermission(user, 'approve_leave') || hasPermission(user, 'approve_attendance')
  const canConfigure = hasAnyRole(user, ['super-admin', 'admin', 'hr-manager']) || hasPermission(user, 'view_any_setting')

  const [search, setSearch] = useState('')
  const [employeeId, setEmployeeId] = useState('')
  const [statusFilter, setStatusFilter] = useState('all')
  const [page, setPage] = useState(1)
  const [perPage, setPerPage] = useState(20)
  const [dialogOpen, setDialogOpen] = useState(false)
  const [uploadingId, setUploadingId] = useState<number | null>(null)

  const today = new Date().toISOString().slice(0, 10)
  const [form, setForm] = useState({
    employee_id: user?.employee?.id ? String(user.employee.id) : '',
    original_work_date: today,
    compensation_date: '',
    reason: '',
  })

  const query = useQuery({
    queryKey: ['workday-swaps', search, employeeId, statusFilter, page, perPage],
    queryFn: () =>
      api.get<WorkdaySwapListResponse>('workday-swaps', {
        search: search || undefined,
        employee_id: employeeId ? Number(employeeId) : undefined,
        status: statusFilter !== 'all' ? statusFilter : undefined,
        page,
        per_page: perPage,
      }),
  })

  const allowWorkdaySwap = query.data?.allow_workday_swap ?? false
  const rows = query.data?.data ?? []
  const summary = query.data?.summary

  const invalidate = () => {
    qc.invalidateQueries({ queryKey: ['workday-swaps'] })
  }

  const createMutation = useMutation({
    mutationFn: () =>
      api.post('workday-swaps', {
        employee_id: isManager && form.employee_id ? Number(form.employee_id) : undefined,
        original_work_date: form.original_work_date,
        compensation_date: form.compensation_date,
        reason: form.reason.trim() || null,
      }),
    onSuccess: () => {
      toast.success(t('workdaySwaps.toasts.created'))
      setDialogOpen(false)
      setForm((p) => ({ ...p, compensation_date: '', reason: '' }))
      invalidate()
    },
    onError: (e) => toast.error(getApiErrorMessage(e, t('workdaySwaps.toasts.createError'))),
  })

  const approveMutation = useMutation({
    mutationFn: (id: number) => api.post(`workday-swaps/${id}/approve`, {}),
    onSuccess: () => {
      toast.success(t('workdaySwaps.toasts.approved'))
      invalidate()
    },
    onError: (e) => toast.error(getApiErrorMessage(e, t('workdaySwaps.toasts.approveError'))),
  })

  const rejectMutation = useMutation({
    mutationFn: (id: number) => api.post(`workday-swaps/${id}/reject`, {}),
    onSuccess: () => {
      toast.success(t('workdaySwaps.toasts.rejected'))
      invalidate()
    },
    onError: (e) => toast.error(getApiErrorMessage(e, t('workdaySwaps.toasts.rejectError'))),
  })

  const deleteMutation = useMutation({
    mutationFn: (id: number) => api.delete(`workday-swaps/${id}`),
    onSuccess: () => {
      toast.success(t('workdaySwaps.toasts.deleted'))
      invalidate()
    },
    onError: (e) => toast.error(getApiErrorMessage(e, t('workdaySwaps.toasts.deleteError'))),
  })

  const uploadSignedMutation = useMutation({
    mutationFn: ({ id, file }: { id: number; file: File }) => {
      const fd = new FormData()
      fd.append('file', file)
      return api.upload(`workday-swaps/${id}/signed-document`, fd)
    },
    onSuccess: () => {
      toast.success(t('workdaySwaps.toasts.uploaded'))
      setUploadingId(null)
      invalidate()
    },
    onError: (e) => {
      setUploadingId(null)
      toast.error(getApiErrorMessage(e, t('workdaySwaps.toasts.uploadError')))
    },
  })

  return (
    <div className="space-y-6">
      <PageHeader
        eyebrow={t('workdaySwaps.eyebrow')}
        title={t('workdaySwaps.title')}
        description={t('workdaySwaps.description')}
        actions={
          <Button onClick={() => setDialogOpen(true)} disabled={!allowWorkdaySwap}>
            <Plus className="mr-2 h-4 w-4" />
            {t('workdaySwaps.newRequest')}
          </Button>
        }
      />

      {!query.isLoading && !allowWorkdaySwap && (
        <div className="flex flex-wrap items-center justify-between gap-3 rounded-lg border border-amber-500/40 bg-amber-500/10 p-4 text-sm">
          <div className="flex items-start gap-2.5">
            <AlertTriangle className="mt-0.5 h-4 w-4 shrink-0 text-amber-600" />
            <div>
              <p className="font-semibold text-foreground">{t('workdaySwaps.disabledTitle')}</p>
              <p className="text-xs text-muted-foreground">{t('workdaySwaps.disabledDesc')}</p>
            </div>
          </div>
          {canConfigure && (
            <Button asChild size="sm" variant="outline">
              <Link to="/settings/leave-rules">{t('workdaySwaps.enableInSettings')}</Link>
            </Button>
          )}
        </div>
      )}

      <Card>
        <CardContent className="flex flex-wrap items-end gap-3 pt-6">
          <div className="flex-1 min-w-[200px] space-y-1.5">
            <Label className="text-xs">{t('workdaySwaps.search')}</Label>
            <Input
              value={search}
              onChange={(e) => { setSearch(e.target.value); setPage(1) }}
              placeholder={t('workdaySwaps.searchPlaceholder')}
            />
          </div>
          {isManager && (
            <div className="w-[240px] space-y-1.5">
              <Label className="text-xs">{t('workdaySwaps.employee')}</Label>
              <EmployeeCombobox
                allowAll
                value={employeeId}
                onChange={(v) => { setEmployeeId(v); setPage(1) }}
              />
            </div>
          )}
          <div className="space-y-1.5">
            <Label className="text-xs">{t('workdaySwaps.status')}</Label>
            <Select value={statusFilter} onValueChange={(v) => { setStatusFilter(v); setPage(1) }}>
              <SelectTrigger className="w-[150px]"><SelectValue /></SelectTrigger>
              <SelectContent>
                <SelectItem value="all">{t('workdaySwaps.all')}</SelectItem>
                <SelectItem value="pending">{t('workdaySwaps.statuses.pending')}</SelectItem>
                <SelectItem value="approved">{t('workdaySwaps.statuses.approved')}</SelectItem>
                <SelectItem value="rejected">{t('workdaySwaps.statuses.rejected')}</SelectItem>
              </SelectContent>
            </Select>
          </div>
        </CardContent>
      </Card>

      {summary && (
        <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
          <KpiCard label={t('workdaySwaps.kpi.total')} value={summary.total_records} icon={ArrowLeftRight} accent="primary" />
          <KpiCard label={t('workdaySwaps.kpi.pending')} value={summary.pending_count} icon={Clock} accent="warning" />
          <KpiCard label={t('workdaySwaps.kpi.approved')} value={summary.approved_count} icon={CheckCircle2} accent="success" />
          <KpiCard label={t('workdaySwaps.kpi.signed')} value={summary.signed_count} icon={FileCheck2} accent="info" />
        </div>
      )}

      {query.isLoading && <LoadingState />}
      {query.isError && <ErrorState message={t('workdaySwaps.loadError')} onRetry={query.refetch} />}
      {!query.isLoading && rows.length === 0 && (
        <EmptyState
          title={t('workdaySwaps.emptyTitle')}
          description={t('workdaySwaps.emptyDesc')}
        />
      )}

      {rows.length > 0 && (
        <Card>
          <CardContent className="p-0">
            <div className="overflow-x-auto">
              <table className="w-full min-w-[960px]">
                <thead className="border-b border-border bg-muted/30 text-left text-xs uppercase text-muted-foreground">
                  <tr>
                    <th className="px-4 py-3 font-medium">{t('workdaySwaps.col.employee')}</th>
                    <th className="px-4 py-3 font-medium">{t('workdaySwaps.col.originalDate')}</th>
                    <th className="px-4 py-3 font-medium">{t('workdaySwaps.col.compensationDate')}</th>
                    <th className="px-4 py-3 font-medium">{t('workdaySwaps.col.reason')}</th>
                    <th className="px-4 py-3 font-medium">{t('workdaySwaps.col.document')}</th>
                    <th className="px-4 py-3 font-medium">{t('workdaySwaps.col.status')}</th>
                    <th className="px-4 py-3 font-medium text-right">{t('workdaySwaps.col.actions')}</th>
                  </tr>
                </thead>
                <tbody className="divide-y divide-border text-sm">
                  {rows.map((swap) => (
                    <tr key={swap.id} className="hover:bg-muted/30">
                      <td className="px-4 py-3">
                        <p className="font-medium">{swap.employee?.full_name ?? `#${swap.employee_id}`}</p>
                        <p className="text-xs text-muted-foreground">{swap.employee?.employee_code}</p>
                      </td>
                      <td className="px-4 py-3">
                        <div className="flex items-center gap-1.5 font-medium">
                          <CalendarDays className="h-3.5 w-3.5 text-muted-foreground" />
                          {formatDateLocale(swap.original_work_date, i18n.language)}
                        </div>
                        <p className="text-[11px] text-muted-foreground">{t('workdaySwaps.noAbsenceHint')}</p>
                      </td>
                      <td className="px-4 py-3">
                        <div className="flex items-center gap-1.5 font-medium text-primary">
                          <CalendarDays className="h-3.5 w-3.5" />
                          {formatDateLocale(swap.compensation_date, i18n.language)}
                        </div>
                        <p className="text-[11px] text-muted-foreground">{t('workdaySwaps.countsAsWorkdayHint')}</p>
                      </td>
                      <td className="px-4 py-3 max-w-[220px] truncate text-xs text-muted-foreground" title={swap.reason ?? ''}>
                        {swap.reason || '—'}
                      </td>
                      <td className="px-4 py-3">
                        <div className="flex flex-wrap items-center gap-1.5">
                          <Button
                            size="sm"
                            variant="outline"
                            className="h-7 px-2 text-xs"
                            title={t('workdaySwaps.generatePdfTitle')}
                            onClick={() =>
                              void api.downloadFile(
                                `workday-swaps/${swap.id}/document.pdf`,
                                `acordo-mudanca-dia-${swap.id}.pdf`,
                              )
                            }
                          >
                            <FileDown className="mr-1 h-3.5 w-3.5" />
                            {t('workdaySwaps.generatePdf')}
                          </Button>
                          <Button
                            size="sm"
                            variant="outline"
                            className="h-7 px-2 text-xs"
                            disabled={uploadSignedMutation.isPending && uploadingId === swap.id}
                            onClick={() => {
                              setUploadingId(swap.id)
                              const el = document.getElementById(`swap-upload-${swap.id}`) as HTMLInputElement | null
                              el?.click()
                            }}
                          >
                            {uploadSignedMutation.isPending && uploadingId === swap.id ? (
                              <Loader2 className="mr-1 h-3.5 w-3.5 animate-spin" />
                            ) : (
                              <Upload className="mr-1 h-3.5 w-3.5" />
                            )}
                            {swap.has_signed_document ? t('workdaySwaps.replaceSigned') : t('workdaySwaps.uploadSigned')}
                          </Button>
                          <input
                            id={`swap-upload-${swap.id}`}
                            type="file"
                            accept=".pdf,.jpg,.jpeg,.png,.webp"
                            className="hidden"
                            onChange={(e) => {
                              const file = e.target.files?.[0]
                              e.target.value = ''
                              if (file) {
                                uploadSignedMutation.mutate({ id: swap.id, file })
                              }
                            }}
                          />
                          {swap.has_signed_document && (
                            <Button
                              size="sm"
                              variant="secondary"
                              className="h-7 px-2 text-xs text-emerald-700"
                              onClick={() =>
                                void api.downloadFile(
                                  `workday-swaps/${swap.id}/signed-document`,
                                  swap.signed_document_name || `acordo-assinado-${swap.id}.pdf`,
                                )
                              }
                            >
                              <CheckCircle2 className="mr-1 h-3.5 w-3.5" />
                              {t('workdaySwaps.signedBadge')}
                            </Button>
                          )}
                        </div>
                      </td>
                      <td className="px-4 py-3">
                        <Badge className={STATUS_STYLE[swap.status] ?? ''}>
                          {t(`workdaySwaps.statuses.${swap.status}`, { defaultValue: swap.status })}
                        </Badge>
                      </td>
                      <td className="px-4 py-3 text-right">
                        <div className="flex items-center justify-end gap-1">
                          {canApprove && swap.status === 'pending' && (
                            <>
                              <Button
                                size="icon-sm"
                                variant="ghost"
                                className="text-success"
                                title={t('workdaySwaps.approveTitle')}
                                disabled={approveMutation.isPending}
                                onClick={() => approveMutation.mutate(swap.id)}
                              >
                                <Check className="h-4 w-4" />
                              </Button>
                              <Button
                                size="icon-sm"
                                variant="ghost"
                                className="text-destructive"
                                title={t('workdaySwaps.rejectTitle')}
                                disabled={rejectMutation.isPending}
                                onClick={() => rejectMutation.mutate(swap.id)}
                              >
                                <X className="h-4 w-4" />
                              </Button>
                            </>
                          )}
                          {(canApprove || swap.status === 'pending') && (
                            <Button
                              size="icon-sm"
                              variant="ghost"
                              className="text-destructive"
                              title={t('workdaySwaps.deleteTitle')}
                              disabled={deleteMutation.isPending}
                              onClick={() => {
                                if (window.confirm(t('workdaySwaps.confirmDelete'))) {
                                  deleteMutation.mutate(swap.id)
                                }
                              }}
                            >
                              <Trash2 className="h-3.5 w-3.5" />
                            </Button>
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
            <DialogTitle>{t('workdaySwaps.modal.title')}</DialogTitle>
            <DialogDescription>{t('workdaySwaps.modal.description')}</DialogDescription>
          </DialogHeader>
          <div className="grid gap-4 py-2">
            {isManager && (
              <div className="space-y-1.5">
                <Label>{t('workdaySwaps.modal.employeeRequired')}</Label>
                <EmployeeCombobox
                  value={form.employee_id}
                  onChange={(v) => setForm((p) => ({ ...p, employee_id: v }))}
                />
              </div>
            )}
            <div className="grid grid-cols-2 gap-3">
              <div className="space-y-1.5">
                <Label>{t('workdaySwaps.modal.originalRequired')}</Label>
                <Input
                  type="date"
                  value={form.original_work_date}
                  onChange={(e) => setForm((p) => ({ ...p, original_work_date: e.target.value }))}
                />
              </div>
              <div className="space-y-1.5">
                <Label>{t('workdaySwaps.modal.compensationRequired')}</Label>
                <Input
                  type="date"
                  value={form.compensation_date}
                  onChange={(e) => setForm((p) => ({ ...p, compensation_date: e.target.value }))}
                />
              </div>
            </div>
            <div className="space-y-1.5">
              <Label>{t('workdaySwaps.modal.reasonLabel')}</Label>
              <Textarea
                rows={3}
                value={form.reason}
                onChange={(e) => setForm((p) => ({ ...p, reason: e.target.value }))}
                placeholder={t('workdaySwaps.modal.reasonPlaceholder')}
              />
            </div>
          </div>
          <DialogFooter>
            <Button variant="outline" onClick={() => setDialogOpen(false)}>{t('common.cancel')}</Button>
            <Button
              disabled={
                !form.original_work_date
                || !form.compensation_date
                || form.original_work_date === form.compensation_date
                || (isManager && !form.employee_id)
                || createMutation.isPending
              }
              onClick={() => createMutation.mutate()}
            >
              {createMutation.isPending && <Loader2 className="mr-2 h-4 w-4 animate-spin" />}
              {t('workdaySwaps.modal.submit')}
            </Button>
          </DialogFooter>
        </DialogContent>
      </Dialog>
    </div>
  )
}
