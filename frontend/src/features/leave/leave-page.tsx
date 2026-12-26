import { useEffect, useState } from 'react'
import { useForm } from 'react-hook-form'
import { zodResolver } from '@hookform/resolvers/zod'
import { z } from 'zod'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { useTranslation } from 'react-i18next'
import { Plus, Check, X, Loader2, Pencil, FileDown } from 'lucide-react'
import { toast } from 'sonner'
import { api, getApiErrorMessage } from '@/lib/api'
import { compressImageIfNeeded } from '@/lib/file-upload'
import { PdfLanguageDialog, usePdfLanguagePrompt, type PdfLanguage } from '@/components/shared/pdf-language-dialog'
import { useAuthStore, hasAnyRole, hasPermission } from '@/stores/auth-store'
import { Card, CardContent } from '@/components/ui/card'
import { Button } from '@/components/ui/button'
import { Badge } from '@/components/ui/badge'
import { Input } from '@/components/ui/input'
import { Label } from '@/components/ui/label'
import { Textarea } from '@/components/ui/textarea'
import {
  Dialog,
  DialogContent,
  DialogDescription,
  DialogFooter,
  DialogHeader,
  DialogTitle,
  DialogTrigger,
} from '@/components/ui/dialog'
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select'
import { PageHeader, LoadingState, EmptyState, ErrorState } from '@/components/shared/page-header'
import { PaginationBar } from '@/components/shared/pagination-bar'
import type { LeaveRequest, LeaveBalance, LeaveTypeSummary, Paginated } from '@/types'
import { LeaveDocumentActions } from '@/features/leave/leave-document-actions'
import { LeaveTypeCreateDialog } from '@/features/leave/leave-type-create-dialog'
import { ContextualChatButton } from '@/features/chat/components/contextual-chat-button'

const statusStyle: Record<string, string> = {
  pending: 'bg-warning/10 text-warning',
  approved: 'bg-success/10 text-success',
  rejected: 'bg-destructive/10 text-destructive',
  cancelled: 'bg-muted text-muted-foreground',
}

const schema = z.object({
  leave_type_id: z.string().min(1),
  occurrence_type: z.enum(['absence', 'day_off', 'vacation', 'medical', 'family', 'maternity', 'paternity', 'bereavement', 'unpaid', 'personal', 'training', 'public_duty', 'other']),
  start_date: z.string().min(1),
  end_date: z.string().min(1),
  reason: z.string().optional(),
})

type FormValues = z.infer<typeof schema>

export function LeavePage() {
  const { t, i18n } = useTranslation()
  const user = useAuthStore((s) => s.user)
  const isAdmin = hasAnyRole(user, ['super-admin', 'admin', 'hr-manager'])
  const canUpdateLeaves = isAdmin || hasPermission(user, 'update_leave')
  const canManageLeaveActions = isAdmin || canUpdateLeaves

  const { data: balance } = useQuery({
    queryKey: ['leave-balance'],
    queryFn: () => api.get<LeaveBalance>('leave/balance'),
  })

  const [page, setPage] = useState(1)
  const [perPage, setPerPage] = useState(30)
  const endpoint = isAdmin ? 'leave' : 'leave/my-requests'
  const { data: requests, isLoading, isError, refetch } = useQuery({
    queryKey: ['leave-requests', endpoint, page, perPage],
    queryFn: () => api.get<Paginated<LeaveRequest>>(endpoint, { page, per_page: perPage }),
  })

  return (
    <div className="space-y-6">
      <PageHeader
        title={t('leave.title')}
        description={isAdmin ? 'Gerir pedidos de férias e ausências' : 'Solicite as suas férias e ausências'}
        actions={<LeaveRequestDialog />}
      />
      {balance && (
        <div className="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
          <SummaryCard label={t('leave.summary.annualEntitlement')} value={balance.annual_entitlement} suffix={t('leave.table.days').toLowerCase()} />
          <SummaryCard label={t('leave.summary.used')} value={balance.days_used} suffix={t('leave.table.days').toLowerCase()} />
          <SummaryCard label={t('leave.summary.remaining')} value={balance.days_remaining} suffix={t('leave.table.days').toLowerCase()} highlight />
          <SummaryCard label={t('leave.summary.pending')} value={balance.days_pending} suffix={t('leave.table.days').toLowerCase()} />
        </div>
      )}

      {isLoading && <LoadingState />}
      {isError && <ErrorState message="Não foi possível carregar os pedidos." onRetry={refetch} />}

      {requests && requests.data.length === 0 && (
        <EmptyState title="Sem pedidos" description="Ainda não existem pedidos de férias para mostrar." />
      )}

      {requests && requests.data.length > 0 && (
        <Card>
          <CardContent className="p-0">
            <div className="overflow-x-auto">
              <table className="w-full min-w-[980px]">
                <thead className="border-b border-border bg-muted/30 text-left text-xs uppercase text-muted-foreground">
                  <tr>
                    {isAdmin && <th className="px-6 py-3 font-medium">{t('leave.table.employee')}</th>}
                    <th className="px-6 py-3 font-medium">{t('leave.table.type')}</th>
                    <th className="px-6 py-3 font-medium">{t('leave.table.period')}</th>
                    <th className="px-6 py-3 font-medium text-right">{t('leave.table.days')}</th>
                    <th className="px-6 py-3 font-medium">{t('leave.table.documents')}</th>
                    <th className="px-6 py-3 font-medium text-right">{t('common.status')}</th>
                    {canManageLeaveActions && <th className="px-6 py-3 font-medium text-right">{t('leave.table.actions')}</th>}
                  </tr>
                </thead>
                <tbody className="divide-y divide-border text-sm">
                  {requests.data.map((r) => (
                    <tr key={r.id} className="transition-colors hover:bg-muted/30">
                      {isAdmin && (
                        <td className="px-6 py-3">
                          <p className="font-medium">{r.employee?.full_name ?? `#${r.employee_id}`}</p>
                          <p className="text-xs text-muted-foreground">{r.employee?.employee_code}</p>
                        </td>
                      )}
                      <td className="px-6 py-3">{r.leave_type?.name ?? `#${r.leave_type_id}`}</td>
                      <td className="px-6 py-3 text-muted-foreground">
                        {formatDate(r.start_date, i18n.language)} – {formatDate(r.end_date, i18n.language)}
                      </td>
                      <td className="px-6 py-3 text-right font-mono">{r.total_days}</td>
                      <td className="px-6 py-3"><LeaveDocumentActions leave={r} /></td>
                      <td className="px-6 py-3 text-right">
                        <Badge className={statusStyle[r.status] ?? ''} variant="secondary">
                          {r.status}
                        </Badge>
                      </td>
                      {canManageLeaveActions && (
                        <td className="px-6 py-3 text-right">
                          <div className="flex items-center justify-end gap-1">
                            <ContextualChatButton
                              contextType="leave_request"
                              contextId={r.id}
                              contextLabel={`Pedido de Férias/Ausência #${r.id}${r.employee?.full_name ? ` — ${r.employee.full_name}` : ''}`}
                              contextUrl="/leave"
                              label=""
                              variant="ghost"
                              size="icon-sm"
                              title="Abrir chat deste pedido"
                            />
                            {canUpdateLeaves && <LeaveRequestDialog leave={r} />}
                            {isAdmin && r.status === 'pending' && (
                              <ApproveButton leave={r} />
                              )}
                            {isAdmin && r.status === 'pending' && <RejectButton leave={r} />}
                            {isAdmin && r.status !== 'pending' && (
                              <>
                            {r.status === 'approved' && r.approved_by && (
                              <span className="text-xs text-muted-foreground">{r.approved_by.name}</span>
                            )}
                            {r.status === 'rejected' && r.rejected_reason && (
                              <span className="text-xs text-muted-foreground" title={r.rejected_reason ?? ''}>
                                Rejeitado
                              </span>
                            )}
                              </>
                            )}
                          </div>
                        </td>
                      )}
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
            <PaginationBar
              meta={requests.meta}
              page={page}
              onPageChange={setPage}
              perPage={perPage}
              onPerPageChange={setPerPage}
            />
          </CardContent>
        </Card>
      )}
    </div>
  )
}

function ApproveButton({ leave }: { leave: LeaveRequest }) {
  const queryClient = useQueryClient()
  const mutation = useMutation({
    mutationFn: () => api.post(`leave/${leave.id}/approve`),
    onSuccess: () => {
      toast.success('Pedido aprovado')
      queryClient.invalidateQueries({ queryKey: ['leave-requests'] })
      queryClient.invalidateQueries({ queryKey: ['leave-balance'] })
      queryClient.invalidateQueries({ queryKey: ['payroll-period-validations'] })
      queryClient.invalidateQueries({ queryKey: ['payroll-period'] })
    },
    onError: (e) => toast.error(getApiErrorMessage(e, 'Erro ao aprovar')),
  })

  return (
    <Button variant="ghost" size="icon-sm" title="Aprovar" onClick={() => mutation.mutate()}>
      {mutation.isPending ? <Loader2 className="h-4 w-4 animate-spin" /> : <Check className="h-4 w-4 text-success" />}
    </Button>
  )
}

function RejectButton({ leave }: { leave: LeaveRequest }) {
  const queryClient = useQueryClient()
  const mutation = useMutation({
    mutationFn: () => api.post(`leave/${leave.id}/reject`, { reason: '' }),
    onSuccess: () => {
      toast.success('Pedido rejeitado')
      queryClient.invalidateQueries({ queryKey: ['leave-requests'] })
      queryClient.invalidateQueries({ queryKey: ['payroll-period-validations'] })
      queryClient.invalidateQueries({ queryKey: ['payroll-period'] })
    },
    onError: (e) => toast.error(getApiErrorMessage(e, 'Erro ao rejeitar')),
  })

  return (
    <Button variant="ghost" size="icon-sm" title="Rejeitar" onClick={() => mutation.mutate()}>
      {mutation.isPending ? <Loader2 className="h-4 w-4 animate-spin" /> : <X className="h-4 w-4 text-destructive" />}
    </Button>
  )
}

function LeaveRequestDialog({ leave }: { leave?: LeaveRequest }) {
  const { t } = useTranslation()
  const user = useAuthStore((s) => s.user)
  const [open, setOpen] = useState(false)
  const [signedFile, setSignedFile] = useState<File | null>(null)
  const [isDownloadingPdf, setIsDownloadingPdf] = useState(false)
  const pdfPrompt = usePdfLanguagePrompt()
  const canRequest = hasPermission(user, 'create_leave') || hasAnyRole(user, ['employee'])
  const canUpdate = hasAnyRole(user, ['super-admin', 'admin', 'hr-manager']) || hasPermission(user, 'update_leave')
  const canOpen = leave ? canUpdate : canRequest
  const canManageTypes = hasAnyRole(user, ['super-admin', 'admin', 'hr-manager'])
    || hasPermission(user, 'manage_leave_types')
    || hasPermission(user, 'configure_leave')
    || hasPermission(user, 'create_leave')
  const queryClient = useQueryClient()

  const {
    register,
    handleSubmit,
    setValue,
    reset,
    watch,
    formState: { errors, isSubmitting },
  } = useForm<FormValues>({ resolver: zodResolver(schema) as never, defaultValues: formDefaults(leave) })

  useEffect(() => {
    if (open) {
      reset(formDefaults(leave))
      setSignedFile(null)
    }
  }, [leave, open, reset])

  const { data: types } = useQuery({
    queryKey: ['leave-types'],
    queryFn: () => api.get<LeaveTypeSummary[]>('leave/types'),
    enabled: canOpen && open,
  })

  const mutation = useMutation({
    mutationFn: async (values: FormValues) => {
      if (leave) {
        const res = await api.put(`leaves/${leave.id}`, {
          leave_type_id: Number(values.leave_type_id),
          occurrence_type: values.occurrence_type,
          start_date: values.start_date,
          end_date: values.end_date,
          reason: values.reason || null,
        })
        if (signedFile) {
          const fd = new FormData()
          fd.append('document', await compressImageIfNeeded(signedFile))
          await api.upload(`leave/${leave.id}/documents/signed`, fd)
        }
        return res
      }

      if (signedFile) {
        const fd = new FormData()
        fd.append('leave_type_id', String(values.leave_type_id))
        fd.append('occurrence_type', values.occurrence_type)
        fd.append('start_date', values.start_date)
        fd.append('end_date', values.end_date)
        if (values.reason) fd.append('reason', values.reason)
        fd.append('signed_document', await compressImageIfNeeded(signedFile))
        return api.upload('leave', fd)
      }

      return api.post('leave', {
        leave_type_id: Number(values.leave_type_id),
        occurrence_type: values.occurrence_type,
        start_date: values.start_date,
        end_date: values.end_date,
        reason: values.reason || null,
      })
    },
    onSuccess: () => {
      toast.success(t(leave ? 'leave.updated' : 'leave.requestCreated'))
      setOpen(false)
      setSignedFile(null)
      queryClient.invalidateQueries({ queryKey: ['leave-requests'] })
      queryClient.invalidateQueries({ queryKey: ['leave-balance'] })
      queryClient.invalidateQueries({ queryKey: ['payroll-period-validations'] })
      queryClient.invalidateQueries({ queryKey: ['payroll-period'] })
    },
    onError: (e) => toast.error(getApiErrorMessage(e, t(leave ? 'leave.updateError' : 'leave.createError'))),
  })

  const handleDownloadPreviewPdf = () => {
    const startDate = watch('start_date')
    const endDate = watch('end_date')
    if (!startDate || !endDate) return
    pdfPrompt.requestPdf(async (lang: PdfLanguage) => {
      setIsDownloadingPdf(true)
      try {
        await api.downloadFilePost(
          'leave/receipt-preview.pdf',
          {
            employee_id: leave?.employee_id ?? user?.employee?.id ?? null,
            leave_type_id: watch('leave_type_id') ? Number(watch('leave_type_id')) : null,
            occurrence_type: watch('occurrence_type'),
            start_date: startDate,
            end_date: endDate,
            reason: watch('reason') || null,
            status: leave?.status ?? 'pending',
            lang,
          },
          `comprovativo-ausencia-${leave?.id ?? 'novo'}.pdf`,
        )
      } catch (error) {
        toast.error(getApiErrorMessage(error, t('leave.receiptDownloadError', { defaultValue: 'Erro ao gerar comprovativo PDF.' })))
      } finally {
        setIsDownloadingPdf(false)
      }
    })
  }

  const onSubmit = (values: FormValues) => mutation.mutate(values)

  return (
    <Dialog open={open} onOpenChange={setOpen}>
      {leave ? (
        <Button variant="ghost" size="icon-sm" title={t('common.edit')} aria-label={t('common.edit')} disabled={!canUpdate} onClick={() => setOpen(true)}>
          <Pencil className="h-4 w-4" />
        </Button>
      ) : (
        <DialogTrigger asChild>
          <Button disabled={!canRequest}>
            <Plus className="mr-2 h-4 w-4" /> {t('leave.newRequest')}
          </Button>
        </DialogTrigger>
      )}
      <DialogContent>
        <DialogHeader>
          <DialogTitle>{t(leave ? 'leave.editRequest' : 'leave.newRequest')}</DialogTitle>
          <DialogDescription>Solicite férias ou uma ausência justificada.</DialogDescription>
        </DialogHeader>
        <form onSubmit={handleSubmit(onSubmit)} className="space-y-4">
          <div className="space-y-2">
            <Label>Tipo de ausência</Label>
            <div className="flex items-end gap-2">
              <Select value={watch('leave_type_id')} onValueChange={(v) => setValue('leave_type_id', v)}>
                <SelectTrigger className="min-w-0 flex-1">
                  <SelectValue placeholder="Selecione o tipo" />
                </SelectTrigger>
                <SelectContent>
                  {types?.map((tp) => (
                    <SelectItem key={tp.id} value={String(tp.id)}>
                      {tp.name} {tp.days_per_year ? `(${tp.days_per_year} dias)` : ''}
                    </SelectItem>
                  ))}
                </SelectContent>
              </Select>
              {canManageTypes && <LeaveTypeCreateDialog onCreated={(type) => setValue('leave_type_id', String(type.id))} />}
            </div>
            {errors.leave_type_id && <p className="text-xs text-destructive">Selecione o tipo</p>}
          </div>
          <div className="space-y-2">
            <Label>Natureza</Label>
            <Select value={watch('occurrence_type')} onValueChange={(v) => setValue('occurrence_type', v as FormValues['occurrence_type'])}>
              <SelectTrigger><SelectValue /></SelectTrigger>
              <SelectContent>
                <SelectItem value="absence">Ausência geral</SelectItem>
                <SelectItem value="day_off">Folga</SelectItem>
                <SelectItem value="vacation">Férias</SelectItem>
                <SelectItem value="medical">Consulta ou tratamento médico</SelectItem>
                <SelectItem value="family">Assistência familiar</SelectItem>
                <SelectItem value="maternity">Licença de maternidade</SelectItem>
                <SelectItem value="paternity">Licença de paternidade</SelectItem>
                <SelectItem value="bereavement">Luto</SelectItem>
                <SelectItem value="unpaid">Licença sem vencimento</SelectItem>
                <SelectItem value="personal">Assunto pessoal</SelectItem>
                <SelectItem value="training">Formação</SelectItem>
                <SelectItem value="public_duty">Dever público</SelectItem>
                <SelectItem value="other">Outro</SelectItem>
              </SelectContent>
            </Select>
          </div>
          <div className="grid gap-4 sm:grid-cols-2">
            <div className="space-y-2">
              <Label>Início</Label>
              <Input type="date" {...register('start_date')} />
              {errors.start_date && <p className="text-xs text-destructive">Obrigatório</p>}
            </div>
            <div className="space-y-2">
              <Label>Fim</Label>
              <Input type="date" {...register('end_date')} />
              {errors.end_date && <p className="text-xs text-destructive">Obrigatório</p>}
            </div>
          </div>
          <div className="space-y-2">
            <Label>Motivo</Label>
            <Textarea {...register('reason')} placeholder="Opcional" rows={3} />
          </div>
          <div className="grid gap-4 sm:grid-cols-2">
            <div className="space-y-2">
              <Label>{t('employeeDetail.text.receiptForSignatureLabel', { defaultValue: 'Comprovativo para Assinatura (PDF)' })}</Label>
              <Button
                type="button"
                variant="outline"
                className="w-full justify-start gap-2"
                disabled={isDownloadingPdf || !watch('start_date') || !watch('end_date')}
                onClick={handleDownloadPreviewPdf}
              >
                {isDownloadingPdf ? <Loader2 className="h-4 w-4 animate-spin" /> : <FileDown className="h-4 w-4" />}
                {t('employeeDetail.text.generateReceiptForSignature', { defaultValue: 'Gerar Comprovativo para Assinar (PDF)' })}
              </Button>
            </div>
            <div className="space-y-2">
              <Label>{t('employeeDetail.text.signedEmployeeDocumentOptional')}</Label>
              <Input
                type="file"
                accept=".pdf,.jpg,.jpeg,.png,.webp"
                onChange={(e) => setSignedFile(e.target.files?.[0] ?? null)}
              />
            </div>
          </div>
          <DialogFooter>
            <Button type="button" variant="outline" onClick={() => setOpen(false)}>
              Cancelar
            </Button>
            <Button type="submit" disabled={isSubmitting || mutation.isPending}>
              {isSubmitting || mutation.isPending ? <Loader2 className="mr-2 h-4 w-4 animate-spin" /> : null}
              {t(leave ? 'leave.saveChanges' : 'leave.submitRequest')}
            </Button>
          </DialogFooter>
        </form>
      </DialogContent>

      <PdfLanguageDialog
        open={pdfPrompt.open}
        onOpenChange={pdfPrompt.onOpenChange}
        onSelect={pdfPrompt.handleSelect}
      />
    </Dialog>
  )
}

function formDefaults(leave?: LeaveRequest): FormValues {
  return {
    leave_type_id: leave ? String(leave.leave_type_id) : '',
    occurrence_type: leave?.occurrence_type ?? 'absence',
    start_date: leave?.start_date ?? '',
    end_date: leave?.end_date ?? '',
    reason: leave?.reason ?? '',
  }
}

function SummaryCard({ label, value, suffix, highlight }: { label: string; value: number | string; suffix?: string; highlight?: boolean }) {
  return (
    <Card className={highlight ? 'border-primary/40 bg-primary/5' : ''}>
      <CardContent className="pt-6">
        <p className="text-xs uppercase text-muted-foreground">{label}</p>
        <p className="mt-1 text-2xl font-semibold">
          {value} {suffix && <span className="text-sm font-normal text-muted-foreground">{suffix}</span>}
        </p>
      </CardContent>
    </Card>
  )
}

function formatDate(date: string, locale: string): string {
  if (!date) return '—'
  return new Intl.DateTimeFormat(locale).format(new Date(date))
}
