import { useEffect, useState } from 'react'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { useTranslation } from 'react-i18next'
import { Plus, Percent, CheckCircle2, XCircle, Send, Loader2, Users, RefreshCw, Eye, FileDown, Trash2 } from 'lucide-react'
import { toast } from 'sonner'
import { api, getApiErrorMessage } from '@/lib/api'
import { useAuthStore, hasPermission } from '@/stores/auth-store'
import { Card, CardContent } from '@/components/ui/card'
import { Button } from '@/components/ui/button'
import { Checkbox } from '@/components/ui/checkbox'
import { Input } from '@/components/ui/input'
import { Label } from '@/components/ui/label'
import { Badge } from '@/components/ui/badge'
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
import {
  Sheet,
  SheetContent,
  SheetDescription,
  SheetFooter,
  SheetHeader,
  SheetTitle,
} from '@/components/ui/sheet'
import {
  Select,
  SelectContent,
  SelectItem,
  SelectTrigger,
  SelectValue,
} from '@/components/ui/select'
import { PageHeader, LoadingState, EmptyState, ErrorState } from '@/components/shared/page-header'
import { PaginationBar } from '@/components/shared/pagination-bar'
import { EmployeeCombobox } from '@/components/shared/employee-combobox'
import type { Department, Employee, MonthlyAttendanceScoreResult, PerformanceEvaluation, PerformanceStatus, PerformanceTargetType, Position, Paginated } from '@/types'

const MONTH_OPTIONS = [
  { value: '01', label: '01 - Janeiro' },
  { value: '02', label: '02 - Fevereiro' },
  { value: '03', label: '03 - Março' },
  { value: '04', label: '04 - Abril' },
  { value: '05', label: '05 - Maio' },
  { value: '06', label: '06 - Junho' },
  { value: '07', label: '07 - Julho' },
  { value: '08', label: '08 - Agosto' },
  { value: '09', label: '09 - Setembro' },
  { value: '10', label: '10 - Outubro' },
  { value: '11', label: '11 - Novembro' },
  { value: '12', label: '12 - Dezembro' },
]

export function PerformancePage({ embeddedEmployee }: { embeddedEmployee?: { id: number; full_name: string } } = {}) {
  const { t } = useTranslation()
  const qc = useQueryClient()
  const user = useAuthStore((s) => s.user)
  const canCreate = hasPermission(user, 'create_performance')
  const canUpdate = hasPermission(user, 'update_performance')
  const canApprove = hasPermission(user, 'approve_performance')
  const canDelete = hasPermission(user, 'delete_performance')

  const nowDate = new Date()
  const currentYearStr = String(nowDate.getFullYear())
  const currentMonthNum = String(nowDate.getMonth() + 1).padStart(2, '0')
  const [search, setSearch] = useState('')
  const [targetTypeFilter, setTargetTypeFilter] = useState<'all' | PerformanceTargetType>('all')
  const [statusFilter, setStatusFilter] = useState<string>('all')
  const [selectedMonth, setSelectedMonth] = useState<string>('all')
  const [selectedYear, setSelectedYear] = useState<string>(currentYearStr)
  const [selectedIds, setSelectedIds] = useState<number[]>([])
  const [detailEval, setDetailEval] = useState<PerformanceEvaluation | null>(null)
  const [bulkRejectOpen, setBulkRejectOpen] = useState(false)
  const [bulkRejectReason, setBulkRejectReason] = useState('')
  const [bulkDeleteOpen, setBulkDeleteOpen] = useState(false)
  const [isDownloadingPdf, setIsDownloadingPdf] = useState(false)

  const [page, setPage] = useState(1)
  const [perPage, setPerPage] = useState(30)

  const normalizedYear = /^\d{4}$/.test(selectedYear) ? selectedYear : currentYearStr
  const monthFilter = selectedMonth !== 'all' ? `${normalizedYear}-${selectedMonth}` : ''
  const targetLaunchMonth = monthFilter || `${normalizedYear}-${currentMonthNum}`

  useEffect(() => {
    setPage(1)
  }, [embeddedEmployee?.id, search, targetTypeFilter, statusFilter, monthFilter, normalizedYear])

  const evaluations = useQuery({
    queryKey: ['performance', 'monthly', embeddedEmployee?.id ?? null, search, targetTypeFilter, statusFilter, monthFilter, normalizedYear, page, perPage],
    queryFn: () =>
      api.get<Paginated<PerformanceEvaluation>>('performance', {
        cycle: 'monthly',
        employee_id: embeddedEmployee?.id || undefined,
        search: embeddedEmployee ? undefined : (search || undefined),
        target_type: embeddedEmployee ? 'employee' : (targetTypeFilter !== 'all' ? targetTypeFilter : undefined),
        status: statusFilter !== 'all' ? statusFilter : undefined,
        reference_month: monthFilter || undefined,
        reference_year: !monthFilter ? Number(normalizedYear) : undefined,
        page,
        per_page: perPage,
      }),
  })

  const rows = evaluations.data?.data ?? []
  const allSelected = rows.length > 0 && rows.every((ev) => selectedIds.includes(ev.id))
  const someSelected = selectedIds.length > 0

  const toggleSelectAll = (checked: boolean) => {
    setSelectedIds(checked ? rows.map((ev) => ev.id) : [])
  }

  const toggleSelect = (id: number, checked: boolean) => {
    setSelectedIds((prev) => (checked ? Array.from(new Set([...prev, id])) : prev.filter((x) => x !== id)))
  }

  const buildPdfParams = (ids?: number[]) => {
    const params: Record<string, string | number | undefined> = {
      cycle: 'monthly',
      employee_id: embeddedEmployee?.id || undefined,
      search: embeddedEmployee ? undefined : (search || undefined),
      target_type: embeddedEmployee ? 'employee' : (targetTypeFilter !== 'all' ? targetTypeFilter : undefined),
      status: statusFilter !== 'all' ? statusFilter : undefined,
      reference_month: monthFilter || undefined,
    }
    if (ids && ids.length > 0) {
      params.ids = ids.join(',')
    }
    const qs = new URLSearchParams()
    Object.entries(params).forEach(([k, v]) => {
      if (v !== undefined && v !== '') qs.set(k, String(v))
    })
    return qs.toString()
  }

  const downloadListPdf = async (ids?: number[]) => {
    setIsDownloadingPdf(true)
    try {
      const qs = buildPdfParams(ids)
      const url = qs ? `performance/report.pdf?${qs}` : 'performance/report.pdf'
      const filename = `avaliacoes-${monthFilter || new Date().toISOString().slice(0, 10)}.pdf`
      await api.downloadFile(url, filename)
    } catch (e) {
      toast.error(getApiErrorMessage(e, 'Erro ao baixar PDF das avaliações.'))
    } finally {
      setIsDownloadingPdf(false)
    }
  }

  const bulkApprove = useMutation({
    mutationFn: (ids: number[]) => api.post<{ updated_count: number }>('performance/bulk-approve', { ids }),
    onSuccess: (res) => {
      toast.success(`${res?.updated_count ?? 0} avaliação(ões) aprovada(s) com sucesso.`)
      setSelectedIds([])
      qc.invalidateQueries({ queryKey: ['performance'] })
      qc.invalidateQueries({ queryKey: ['performance-annual-summary'] })
      evaluations.refetch()
    },
    onError: (e) => toast.error(getApiErrorMessage(e, t('performance.error'))),
  })

  const bulkReject = useMutation({
    mutationFn: ({ ids, reason }: { ids: number[]; reason?: string }) =>
      api.post<{ updated_count: number }>('performance/bulk-reject', { ids, reason: reason || null }),
    onSuccess: (res) => {
      toast.success(`${res?.updated_count ?? 0} avaliação(ões) rejeitada(s).`)
      setSelectedIds([])
      setBulkRejectOpen(false)
      setBulkRejectReason('')
      qc.invalidateQueries({ queryKey: ['performance'] })
      qc.invalidateQueries({ queryKey: ['performance-annual-summary'] })
      evaluations.refetch()
    },
    onError: (e) => toast.error(getApiErrorMessage(e, t('performance.error'))),
  })

  const bulkDelete = useMutation({
    mutationFn: (ids: number[]) => api.post<{ deleted_count: number }>('performance/bulk-delete', { ids }),
    onSuccess: (res) => {
      toast.success(`${res?.deleted_count ?? 0} avaliação(ões) eliminada(s) com sucesso.`)
      setSelectedIds([])
      setBulkDeleteOpen(false)
      qc.invalidateQueries({ queryKey: ['performance'] })
      qc.invalidateQueries({ queryKey: ['performance-annual-summary'] })
      evaluations.refetch()
    },
    onError: (e) => toast.error(getApiErrorMessage(e, 'Erro ao eliminar avaliações.')),
  })

  const autoGenerate = useMutation({
    mutationFn: (refMonth: string) =>
      api.post<{ created_count: number; skipped_count: number }>('performance/monthly-auto-generate', {
        reference_month: refMonth,
      }),
    onSuccess: (res) => {
      toast.success(`${res?.created_count ?? 0} avaliação(ões) lançada(s) automaticamente (${res?.skipped_count ?? 0} já existente(s)).`)
      qc.invalidateQueries({ queryKey: ['performance'] })
      qc.invalidateQueries({ queryKey: ['performance-annual-summary'] })
      evaluations.refetch()
    },
    onError: (e) => toast.error(getApiErrorMessage(e, 'Erro ao lançar avaliações automaticamente.')),
  })

  return (
    <div className="space-y-6">
      {!embeddedEmployee ? (
        <PageHeader
          title={t('performance.monthlyTitle')}
          description={t('performance.monthlyDescription')}
          actions={
            <div className="flex flex-wrap gap-2">
              <Button variant="outline" onClick={() => downloadListPdf()} disabled={isDownloadingPdf || rows.length === 0}>
                {isDownloadingPdf ? <Loader2 className="mr-2 h-4 w-4 animate-spin" /> : <FileDown className="mr-2 h-4 w-4" />}
                PDF (Todas)
              </Button>
              {canCreate && (
                <>
                  <Button
                    variant="outline"
                    onClick={() => autoGenerate.mutate(targetLaunchMonth)}
                    disabled={autoGenerate.isPending}
                  >
                    {autoGenerate.isPending ? <Loader2 className="mr-2 h-4 w-4 animate-spin" /> : <RefreshCw className="mr-2 h-4 w-4" />}
                    Lançar ({targetLaunchMonth})
                  </Button>
                  <BulkMonthlyDialog defaultMonth={targetLaunchMonth} onCreated={() => evaluations.refetch()} />
                  <NewEvaluationDialog defaultMonth={targetLaunchMonth} onCreated={() => evaluations.refetch()} />
                </>
              )}
            </div>
          }
        />
      ) : (
        <div className="flex flex-wrap justify-end gap-2">
          <Button variant="outline" size="sm" onClick={() => downloadListPdf()} disabled={isDownloadingPdf || rows.length === 0}>
            {isDownloadingPdf ? <Loader2 className="mr-2 h-4 w-4 animate-spin" /> : <FileDown className="mr-2 h-4 w-4" />}
            PDF (Todas)
          </Button>
          {canCreate && (
            <NewEvaluationDialog
              defaultMonth={targetLaunchMonth}
              embeddedEmployee={embeddedEmployee}
              onCreated={() => evaluations.refetch()}
            />
          )}
        </div>
      )}

      <Card>
        <CardContent className="flex flex-wrap items-end gap-3 pt-6">
          {!embeddedEmployee && (
            <>
              <div className="flex-1 min-w-[200px] space-y-1.5">
                <Label className="text-xs">{t('common.search')}</Label>
                <Input
                  value={search}
                  onChange={(e) => setSearch(e.target.value)}
                  placeholder={t('performance.searchPlaceholder')}
                />
              </div>
              <div className="space-y-1.5">
                <Label className="text-xs">{t('performance.targetTypeLabel', { defaultValue: 'Avaliado' })}</Label>
                <Select value={targetTypeFilter} onValueChange={(v) => setTargetTypeFilter(v as 'all' | PerformanceTargetType)}>
                  <SelectTrigger className="w-[170px]"><SelectValue /></SelectTrigger>
                  <SelectContent>
                    <SelectItem value="all">{t('common.all')}</SelectItem>
                    <SelectItem value="employee">{t('performance.targets.employee', { defaultValue: 'Funcionário' })}</SelectItem>
                    <SelectItem value="department">{t('performance.targets.department', { defaultValue: 'Departamento' })}</SelectItem>
                    <SelectItem value="position">{t('performance.targets.position', { defaultValue: 'Cargo' })}</SelectItem>
                  </SelectContent>
                </Select>
              </div>
            </>
          )}
          <div className="space-y-1.5">
            <Label className="text-xs">Mês</Label>
            <Select value={selectedMonth} onValueChange={setSelectedMonth}>
              <SelectTrigger className="w-[165px]"><SelectValue placeholder="Todos os meses" /></SelectTrigger>
              <SelectContent>
                <SelectItem value="all">Todos os meses</SelectItem>
                {MONTH_OPTIONS.map((m) => (
                  <SelectItem key={m.value} value={m.value}>{m.label}</SelectItem>
                ))}
              </SelectContent>
            </Select>
          </div>
          <div className="space-y-1.5">
            <Label className="text-xs">Ano</Label>
            <Input
              type="number"
              min="2020"
              max="2100"
              className="w-[100px]"
              value={selectedYear}
              onChange={(e) => setSelectedYear(e.target.value)}
            />
          </div>
          <div className="space-y-1.5">
            <Label className="text-xs">{t('performance.statusLabel')}</Label>
            <Select value={statusFilter} onValueChange={setStatusFilter}>
              <SelectTrigger className="w-[165px]"><SelectValue /></SelectTrigger>
              <SelectContent>
                <SelectItem value="all">{t('common.all')}</SelectItem>
                <SelectItem value="draft">{t('performance.statuses.draft')}</SelectItem>
                <SelectItem value="submitted">{t('performance.statuses.submitted')}</SelectItem>
                <SelectItem value="approved">{t('performance.statuses.approved')}</SelectItem>
                <SelectItem value="rejected">{t('performance.statuses.rejected')}</SelectItem>
              </SelectContent>
            </Select>
          </div>
          {selectedMonth !== 'all' && (
            <Button variant="ghost" size="sm" onClick={() => setSelectedMonth('all')}>
              {t('performance.clearMonth')}
            </Button>
          )}
        </CardContent>
      </Card>

      {someSelected && (
        <Card className="border-primary/40 bg-primary/5">
          <CardContent className="flex flex-wrap items-center justify-between gap-3 py-3">
            <span className="text-sm font-medium">{selectedIds.length} avaliação(ões) selecionada(s)</span>
            <div className="flex flex-wrap items-center gap-2">
              <Button size="sm" variant="outline" onClick={() => downloadListPdf(selectedIds)} disabled={isDownloadingPdf}>
                <FileDown className="mr-1.5 h-3.5 w-3.5" />
                PDF Selecionadas
              </Button>
              {canApprove && (
                <>
                  <Button
                    size="sm"
                    onClick={() => bulkApprove.mutate(selectedIds)}
                    disabled={bulkApprove.isPending}
                  >
                    {bulkApprove.isPending ? <Loader2 className="mr-1.5 h-3.5 w-3.5 animate-spin" /> : <CheckCircle2 className="mr-1.5 h-3.5 w-3.5" />}
                    Aprovar em Massa
                  </Button>
                  <Button
                    size="sm"
                    variant="destructive"
                    onClick={() => setBulkRejectOpen(true)}
                    disabled={bulkReject.isPending}
                  >
                    <XCircle className="mr-1.5 h-3.5 w-3.5" />
                    Rejeitar em Massa
                  </Button>
                </>
              )}
              {canDelete && (
                <Button
                  size="sm"
                  variant="outline"
                  className="border-destructive/40 text-destructive hover:bg-destructive/10"
                  onClick={() => setBulkDeleteOpen(true)}
                  disabled={bulkDelete.isPending}
                >
                  <Trash2 className="mr-1.5 h-3.5 w-3.5" />
                  Eliminar em Massa
                </Button>
              )}
              <Button size="sm" variant="ghost" onClick={() => setSelectedIds([])}>
                Limpar seleção
              </Button>
            </div>
          </CardContent>
        </Card>
      )}

      {evaluations.isLoading ? (
        <LoadingState />
      ) : evaluations.isError ? (
        <ErrorState message={t('performance.error')} onRetry={evaluations.refetch} />
      ) : rows.length === 0 ? (
        <Card className="border-dashed">
          <CardContent className="py-10 text-center space-y-3">
            <EmptyState title={monthFilter ? `Nenhuma avaliação lançada para ${monthFilter}` : t('performance.empty')} />
            {canCreate && (
              <Button
                onClick={() => autoGenerate.mutate(targetLaunchMonth)}
                disabled={autoGenerate.isPending}
              >
                {autoGenerate.isPending ? <Loader2 className="mr-2 h-4 w-4 animate-spin" /> : <RefreshCw className="mr-2 h-4 w-4" />}
                Lançar Avaliações de {targetLaunchMonth}
              </Button>
            )}
          </CardContent>
        </Card>
      ) : (
        <div className="space-y-3">
          <div className="flex flex-wrap items-center justify-between gap-2 rounded-lg border bg-muted/25 px-4 py-2.5 text-xs">
            <label className="flex items-center gap-2 font-medium cursor-pointer">
              <Checkbox
                checked={allSelected}
                onCheckedChange={(v) => toggleSelectAll(Boolean(v))}
                aria-label="Selecionar todas"
              />
              Selecionar todas ({rows.length})
            </label>
            <span className="text-muted-foreground">
              Edite os campos qualitativos diretamente abaixo ou clique no cartão para abrir o resumo completo.
            </span>
          </div>
          {rows.map((ev) => (
            <EvaluationRow
              key={ev.id}
              ev={ev}
              selected={selectedIds.includes(ev.id)}
              onToggleSelect={(checked) => toggleSelect(ev.id, checked)}
              onViewDetails={() => setDetailEval(ev)}
              canUpdate={canUpdate}
              canApprove={canApprove}
              canDelete={canDelete}
              onChange={() => evaluations.refetch()}
            />
          ))}
          <PaginationBar
            meta={evaluations.data?.meta}
            page={page}
            onPageChange={setPage}
            perPage={perPage}
            onPerPageChange={setPerPage}
            className="rounded-lg border"
          />
        </div>
      )}

      <EvaluationDetailDialog
        evaluation={detailEval}
        open={detailEval !== null}
        canEdit={canUpdate}
        onOpenChange={(open) => { if (!open) setDetailEval(null) }}
        onSaved={() => {
          evaluations.refetch()
          qc.invalidateQueries({ queryKey: ['performance'] })
          qc.invalidateQueries({ queryKey: ['performance-annual-summary'] })
        }}
      />

      <Dialog open={bulkRejectOpen} onOpenChange={setBulkRejectOpen}>
        <DialogContent className="sm:max-w-md">
          <DialogHeader>
            <DialogTitle>Rejeitar avaliações selecionadas</DialogTitle>
            <DialogDescription>
              Serão rejeitadas as avaliações em rascunho ou submetidas entre as {selectedIds.length} selecionadas.
            </DialogDescription>
          </DialogHeader>
          <div className="space-y-2">
            <Label>Motivo da rejeição (opcional)</Label>
            <Textarea
              rows={3}
              value={bulkRejectReason}
              onChange={(e) => setBulkRejectReason(e.target.value)}
              placeholder="Indique o motivo da rejeição..."
            />
          </div>
          <DialogFooter>
            <Button variant="outline" onClick={() => setBulkRejectOpen(false)}>Cancelar</Button>
            <Button
              variant="destructive"
              disabled={bulkReject.isPending}
              onClick={() => bulkReject.mutate({ ids: selectedIds, reason: bulkRejectReason.trim() })}
            >
              {bulkReject.isPending && <Loader2 className="mr-2 h-4 w-4 animate-spin" />}
              Confirmar Rejeição
            </Button>
          </DialogFooter>
        </DialogContent>
      </Dialog>

      <Dialog open={bulkDeleteOpen} onOpenChange={setBulkDeleteOpen}>
        <DialogContent className="sm:max-w-md">
          <DialogHeader>
            <DialogTitle>Eliminar avaliações selecionadas</DialogTitle>
            <DialogDescription>
              Tem a certeza que deseja eliminar permanentemente as {selectedIds.length} avaliação(ões) selecionada(s)? Esta ação não pode ser desfeita.
            </DialogDescription>
          </DialogHeader>
          <DialogFooter>
            <Button variant="outline" onClick={() => setBulkDeleteOpen(false)}>Cancelar</Button>
            <Button
              variant="destructive"
              disabled={bulkDelete.isPending}
              onClick={() => bulkDelete.mutate(selectedIds)}
            >
              {bulkDelete.isPending && <Loader2 className="mr-2 h-4 w-4 animate-spin" />}
              Confirmar Eliminação
            </Button>
          </DialogFooter>
        </DialogContent>
      </Dialog>
    </div>
  )
}

function EvaluationDetailDialog({
  evaluation,
  open,
  canEdit,
  onOpenChange,
  onSaved,
}: {
  evaluation: PerformanceEvaluation | null
  open: boolean
  canEdit: boolean
  onOpenChange: (open: boolean) => void
  onSaved: () => void
}) {
  const [supResults, setSupResults] = useState('100')
  const [supQuality, setSupQuality] = useState('100')
  const [supAttitude, setSupAttitude] = useState('100')
  const [mgrResults, setMgrResults] = useState('100')
  const [mgrQuality, setMgrQuality] = useState('100')
  const [mgrAttitude, setMgrAttitude] = useState('100')
  const [strengths, setStrengths] = useState('')
  const [improvements, setImprovements] = useState('')
  const [comments, setComments] = useState('')

  useEffect(() => {
    if (!evaluation) return
    const sup = (evaluation as unknown as { supervisor_scores?: Record<string, number> | null }).supervisor_scores
    const mgr = (evaluation as unknown as { manager_scores?: Record<string, number> | null }).manager_scores
    setSupResults(String(sup?.results ?? 100))
    setSupQuality(String(sup?.quality ?? 100))
    setSupAttitude(String(sup?.attitude ?? 100))
    setMgrResults(String(mgr?.results ?? 100))
    setMgrQuality(String(mgr?.quality ?? 100))
    setMgrAttitude(String(mgr?.attitude ?? 100))
    setStrengths(evaluation.strengths ?? '')
    setImprovements(evaluation.improvements ?? '')
    setComments(evaluation.comments ?? '')
  }, [evaluation])

  const attScore = Number(evaluation?.attendance_score ?? 100)
  const hasVeto = Boolean(evaluation?.has_disciplinary_veto)
  const previewScore = hasVeto
    ? 0
    : Math.min(
        100,
        Math.max(
          0,
          attScore * 0.7
            + (Number(supResults || 0) * 0.6 + Number(mgrResults || 0) * 0.4) * 0.1
            + (Number(supQuality || 0) * 0.6 + Number(mgrQuality || 0) * 0.4) * 0.1
            + (Number(supAttitude || 0) * 0.6 + Number(mgrAttitude || 0) * 0.4) * 0.1
        )
      )
  const previewGrade = previewScore >= 85 ? 'A' : previewScore >= 70 ? 'B' : 'C'

  const saveQualitative = useMutation({
    mutationFn: () =>
      api.put<PerformanceEvaluation>(`performance/${evaluation!.id}`, {
        attendance_score: attScore,
        has_disciplinary_veto: hasVeto,
        supervisor_scores: {
          results: Number(supResults || 0),
          quality: Number(supQuality || 0),
          attitude: Number(supAttitude || 0),
        },
        manager_scores: {
          results: Number(mgrResults || 0),
          quality: Number(mgrQuality || 0),
          attitude: Number(mgrAttitude || 0),
        },
        strengths: strengths.trim() || null,
        improvements: improvements.trim() || null,
        comments: comments.trim() || null,
      }),
    onSuccess: () => {
      toast.success('Avaliação qualitativa atualizada e pontuação recalculada.')
      onSaved()
      onOpenChange(false)
    },
    onError: (e) => toast.error(getApiErrorMessage(e, 'Erro ao atualizar avaliação qualitativa.')),
  })

  if (!evaluation) return null
  const targetType = evaluation.target_type ?? 'employee'
  const targetName = targetType === 'department'
    ? (evaluation.department?.name ?? '—')
    : targetType === 'position'
      ? (evaluation.position?.title ?? '—')
      : (evaluation.employee?.full_name ?? '—')
  const breakdown = (evaluation as unknown as { attendance_breakdown?: Array<{ date?: string; label?: string; penalty?: number }> | null }).attendance_breakdown ?? []
  const canEditQual = canEdit && evaluation.status !== 'approved'

  return (
    <Sheet open={open} onOpenChange={onOpenChange}>
      <SheetContent side="right" className="flex w-[88vw] max-w-[88vw] flex-col gap-0 p-0 sm:max-w-[88vw]">
        <SheetHeader className="px-6 py-4 border-b shrink-0">
          <SheetTitle className="flex flex-wrap items-center gap-2 pr-6">
            <span>{targetName}</span>
            <Badge variant={evaluation.status_variant}>{evaluation.status_label}</Badge>
          </SheetTitle>
          <SheetDescription>
            Período: {evaluation.reference_month ?? evaluation.period}
            {evaluation.evaluator?.name ? ` · Avaliador: ${evaluation.evaluator.name}` : ''}
            {evaluation.approver?.name ? ` · Aprovador: ${evaluation.approver.name}` : ''}
          </SheetDescription>
        </SheetHeader>

        <div className="flex-1 overflow-y-auto px-6 py-5 space-y-4">
          {evaluation.has_disciplinary_veto && (
            <div className="rounded-md border border-destructive/40 bg-destructive/10 px-3 py-2 text-xs text-destructive">
              <strong>Veto disciplinar ativo:</strong> {evaluation.veto_reason || 'Aplicado conforme regulamento interno.'}
            </div>
          )}

          <div className="grid grid-cols-3 gap-2 text-center">
            <div className="rounded-md border bg-muted/20 p-2.5">
              <div className="text-[11px] uppercase text-muted-foreground">Pontuação Recalculada</div>
              <div className="text-lg font-bold text-primary">{previewScore.toFixed(2)}%</div>
            </div>
            <div className="rounded-md border bg-muted/20 p-2.5">
              <div className="text-[11px] uppercase text-muted-foreground">Nível</div>
              <div className="text-lg font-bold">Nível {previewGrade}</div>
            </div>
            <div className="rounded-md border bg-muted/20 p-2.5">
              <div className="text-[11px] uppercase text-muted-foreground">Assiduidade (70%)</div>
              <div className="text-lg font-bold">{attScore.toFixed(1)}%</div>
            </div>
          </div>

          <div className="space-y-2 rounded-md border p-3.5 bg-muted/10">
            <div className="flex items-center justify-between">
              <div className="text-xs font-semibold">Avaliação Qualitativa (30%)</div>
              {!canEditQual && (
                <span className="text-[11px] text-muted-foreground">Somente leitura</span>
              )}
            </div>
            <div className="grid grid-cols-3 gap-2 text-xs font-medium text-muted-foreground pt-1">
              <span>Dimensão</span>
              <span className="text-center">Supervisor (60%)</span>
              <span className="text-center">Gerente (40%)</span>
            </div>
            <div className="grid grid-cols-3 gap-2 items-center text-xs">
              <Label className="text-xs">Resultados</Label>
              <Input type="number" min="0" max="100" disabled={!canEditQual} value={supResults} onChange={(e) => setSupResults(e.target.value)} />
              <Input type="number" min="0" max="100" disabled={!canEditQual} value={mgrResults} onChange={(e) => setMgrResults(e.target.value)} />
            </div>
            <div className="grid grid-cols-3 gap-2 items-center text-xs">
              <Label className="text-xs">Qualidade</Label>
              <Input type="number" min="0" max="100" disabled={!canEditQual} value={supQuality} onChange={(e) => setSupQuality(e.target.value)} />
              <Input type="number" min="0" max="100" disabled={!canEditQual} value={mgrQuality} onChange={(e) => setMgrQuality(e.target.value)} />
            </div>
            <div className="grid grid-cols-3 gap-2 items-center text-xs">
              <Label className="text-xs">Atitude</Label>
              <Input type="number" min="0" max="100" disabled={!canEditQual} value={supAttitude} onChange={(e) => setSupAttitude(e.target.value)} />
              <Input type="number" min="0" max="100" disabled={!canEditQual} value={mgrAttitude} onChange={(e) => setMgrAttitude(e.target.value)} />
            </div>
          </div>

          {breakdown.length > 0 && (
            <div className="space-y-1.5">
              <div className="text-xs font-semibold">Ocorrências e Penalizações de Assiduidade</div>
              <div className="max-h-40 overflow-y-auto rounded-md border divide-y text-xs">
                {breakdown.map((b, i) => (
                  <div key={i} className="flex items-center justify-between gap-2 px-3 py-1.5">
                    <div className="min-w-0">
                      <span className="font-mono text-[11px] text-muted-foreground mr-2">{b.date ?? '—'}</span>
                      <span>{b.label ?? '—'}</span>
                    </div>
                    <Badge variant={(b.penalty ?? 0) < 0 ? 'destructive' : 'secondary'} className="shrink-0 text-[10px]">
                      {b.penalty ?? 0}%
                    </Badge>
                  </div>
                ))}
              </div>
            </div>
          )}

          <div className="space-y-2.5 text-xs">
            <div className="space-y-1">
              <Label className="text-xs">Pontos Fortes</Label>
              <Textarea rows={2} disabled={!canEditQual} value={strengths} onChange={(e) => setStrengths(e.target.value)} />
            </div>
            <div className="space-y-1">
              <Label className="text-xs">Pontos a Melhorar</Label>
              <Textarea rows={2} disabled={!canEditQual} value={improvements} onChange={(e) => setImprovements(e.target.value)} />
            </div>
            <div className="space-y-1">
              <Label className="text-xs">Comentários</Label>
              <Textarea rows={2} disabled={!canEditQual} value={comments} onChange={(e) => setComments(e.target.value)} />
            </div>
          </div>
        </div>

        <SheetFooter className="px-6 py-4 border-t shrink-0 flex flex-row flex-wrap items-center justify-between gap-2">
          <Button
            variant="outline"
            size="sm"
            onClick={() => api.downloadFile(`performance/${evaluation.id}/pdf`, `avaliacao-${evaluation.id}-${evaluation.reference_month ?? evaluation.period}.pdf`)}
          >
            <FileDown className="mr-1.5 h-4 w-4" />
            PDF
          </Button>
          <div className="flex items-center gap-2">
            <Button variant="outline" size="sm" onClick={() => onOpenChange(false)}>Fechar</Button>
            {canEditQual && (
              <Button size="sm" disabled={saveQualitative.isPending} onClick={() => saveQualitative.mutate()}>
                {saveQualitative.isPending && <Loader2 className="mr-1.5 h-4 w-4 animate-spin" />}
                Recalcular & Guardar
              </Button>
            )}
          </div>
        </SheetFooter>
      </SheetContent>
    </Sheet>
  )
}

function EvaluationRow({
  ev,
  selected,
  onToggleSelect,
  onViewDetails,
  canUpdate,
  canApprove,
  canDelete,
  onChange,
}: {
  ev: PerformanceEvaluation
  selected: boolean
  onToggleSelect: (checked: boolean) => void
  onViewDetails: () => void
  canUpdate: boolean
  canApprove: boolean
  canDelete: boolean
  onChange: () => void
}) {
  const { t } = useTranslation()
  const qc = useQueryClient()
  const supInit = (ev as unknown as { supervisor_scores?: Record<string, number> | null }).supervisor_scores
  const [qRes, setQRes] = useState(String(supInit?.results ?? 100))
  const [qQual, setQQual] = useState(String(supInit?.quality ?? 100))
  const [qAtit, setQAtit] = useState(String(supInit?.attitude ?? 100))
  const [deleteConfirmOpen, setDeleteConfirmOpen] = useState(false)

  useEffect(() => {
    const s = (ev as unknown as { supervisor_scores?: Record<string, number> | null }).supervisor_scores
    setQRes(String(s?.results ?? 100))
    setQQual(String(s?.quality ?? 100))
    setQAtit(String(s?.attitude ?? 100))
  }, [ev])

  const saveQuickQual = useMutation({
    mutationFn: () => {
      const qual = {
        results: Number(qRes || 0),
        quality: Number(qQual || 0),
        attitude: Number(qAtit || 0),
      }
      return api.put<PerformanceEvaluation>(`performance/${ev.id}`, {
        attendance_score: Number(ev.attendance_score ?? 100),
        has_disciplinary_veto: Boolean(ev.has_disciplinary_veto),
        supervisor_scores: qual,
        manager_scores: qual,
      })
    },
    onSuccess: () => {
      toast.success('Avaliação qualitativa recalculada e guardada.')
      qc.invalidateQueries({ queryKey: ['performance'] })
      qc.invalidateQueries({ queryKey: ['performance-annual-summary'] })
      onChange()
    },
    onError: (e) => toast.error(getApiErrorMessage(e, 'Erro ao guardar qualitativas.')),
  })

  const remove = useMutation({
    mutationFn: () => api.delete(`performance/${ev.id}`),
    onSuccess: () => {
      toast.success('Avaliação eliminada com sucesso.')
      setDeleteConfirmOpen(false)
      qc.invalidateQueries({ queryKey: ['performance'] })
      qc.invalidateQueries({ queryKey: ['performance-annual-summary'] })
      onChange()
    },
    onError: (e) => toast.error(getApiErrorMessage(e, 'Erro ao eliminar avaliação.')),
  })

  const canQuickEdit = canUpdate && ev.status !== 'approved'

  const submit = useMutation({
    mutationFn: () => api.put<PerformanceEvaluation>(`performance/${ev.id}`, { status: 'submitted' }),
    onSuccess: () => {
      toast.success(t('performance.submittedToast'))
      qc.invalidateQueries({ queryKey: ['performance'] })
      qc.invalidateQueries({ queryKey: ['performance-annual-summary'] })
      onChange()
    },
    onError: (e) => toast.error(getApiErrorMessage(e, t('performance.error'))),
  })
  const approve = useMutation({
    mutationFn: () => api.post<PerformanceEvaluation>(`performance/${ev.id}/approve`),
    onSuccess: () => {
      toast.success(t('performance.approvedToast'))
      qc.invalidateQueries({ queryKey: ['performance'] })
      qc.invalidateQueries({ queryKey: ['performance-annual-summary'] })
      onChange()
    },
    onError: (e) => toast.error(getApiErrorMessage(e, t('performance.error'))),
  })
  const reject = useMutation({
    mutationFn: () => api.post<PerformanceEvaluation>(`performance/${ev.id}/reject`),
    onSuccess: () => {
      toast.success(t('performance.rejectedToast'))
      qc.invalidateQueries({ queryKey: ['performance'] })
      qc.invalidateQueries({ queryKey: ['performance-annual-summary'] })
      onChange()
    },
    onError: (e) => toast.error(getApiErrorMessage(e, t('performance.error'))),
  })

  const attScore = Number(ev.attendance_score ?? 100)
  const liveScore = ev.has_disciplinary_veto
    ? 0
    : Math.min(100, Math.max(0, attScore * 0.7 + Number(qRes || 0) * 0.1 + Number(qQual || 0) * 0.1 + Number(qAtit || 0) * 0.1))
  const liveGrade = liveScore >= 85 ? 'A' : liveScore >= 70 ? 'B' : 'C'
  const isDirty =
    Number(qRes || 0) !== Number(supInit?.results ?? 100)
    || Number(qQual || 0) !== Number(supInit?.quality ?? 100)
    || Number(qAtit || 0) !== Number(supInit?.attitude ?? 100)

  const targetType = ev.target_type ?? 'employee'
  const targetName = targetType === 'department'
    ? (ev.department?.name ?? '—')
    : targetType === 'position'
      ? (ev.position?.title ?? '—')
      : (ev.employee?.full_name ?? '—')
  const targetSub = targetType === 'employee' ? ev.employee?.employee_code : (ev.target_type_label ?? targetType)

  return (
    <>
      <Card
        className={`transition-colors hover:border-primary/50 cursor-pointer ${selected ? 'border-primary bg-primary/[0.03]' : ''}`}
        onClick={onViewDetails}
      >
        <CardContent className="p-4 space-y-3">
          {/* Header Row */}
          <div className="flex flex-wrap items-center justify-between gap-3">
            <div className="flex items-center gap-3 min-w-0">
              <div onClick={(e) => e.stopPropagation()}>
                <Checkbox
                  checked={selected}
                  onCheckedChange={(v) => onToggleSelect(Boolean(v))}
                  aria-label={`Selecionar avaliação ${ev.id}`}
                />
              </div>
              <div className="min-w-0">
                <div className="flex flex-wrap items-center gap-2">
                  <span className="font-semibold text-sm truncate">{targetName}</span>
                  <Badge variant="outline" className="font-mono text-[11px]">{ev.reference_month ?? ev.period}</Badge>
                  <Badge variant={ev.status_variant}>{ev.status_label}</Badge>
                  {ev.has_disciplinary_veto && <Badge variant="destructive">Veto Disciplinar</Badge>}
                </div>
                <div className="text-xs text-muted-foreground mt-0.5">
                  {targetSub ? `${targetSub} · ` : ''}
                  Assiduidade (70%): <strong>{attScore.toFixed(0)}%</strong>
                  {ev.evaluator?.name ? ` · Avaliador: ${ev.evaluator.name}` : ''}
                </div>
              </div>
            </div>

            <div className="flex flex-wrap items-center gap-2" onClick={(e) => e.stopPropagation()}>
              <div className="flex items-center gap-1.5 rounded-md border bg-muted/30 px-2.5 py-1">
                <Percent className="h-3.5 w-3.5 text-primary" />
                <span className="font-bold text-sm tabular-nums">{liveScore.toFixed(2)}%</span>
                <Badge variant={liveGrade === 'A' ? 'success' : liveGrade === 'B' ? 'info' : 'destructive'} className="text-[11px]">
                  Nível {liveGrade}
                </Badge>
              </div>
              <Button size="sm" variant="outline" onClick={onViewDetails} title="Abrir resumo completo no slide-over">
                <Eye className="mr-1 h-3.5 w-3.5" /> Resumo
              </Button>
              <Button
                size="sm"
                variant="ghost"
                title="Baixar PDF"
                onClick={() => api.downloadFile(`performance/${ev.id}/pdf`, `avaliacao-${ev.id}-${ev.reference_month ?? ev.period}.pdf`)}
              >
                <FileDown className="h-4 w-4" />
              </Button>
              {canUpdate && ev.status === 'draft' && (
                <Button size="sm" variant="ghost" onClick={() => submit.mutate()} disabled={submit.isPending}>
                  <Send className="mr-1 h-3.5 w-3.5" /> {t('performance.actions.submit')}
                </Button>
              )}
              {canApprove && ev.status === 'submitted' && (
                <>
                  <Button size="sm" variant="ghost" className="text-emerald-700" onClick={() => approve.mutate()} disabled={approve.isPending}>
                    <CheckCircle2 className="mr-1 h-3.5 w-3.5" /> {t('performance.actions.approve')}
                  </Button>
                  <Button size="sm" variant="ghost" className="text-destructive" onClick={() => reject.mutate()} disabled={reject.isPending}>
                    <XCircle className="mr-1 h-3.5 w-3.5" /> {t('performance.actions.reject')}
                  </Button>
                </>
              )}
              {canDelete && (
                <Button
                  size="sm"
                  variant="ghost"
                  className="text-muted-foreground hover:text-destructive"
                  title="Eliminar avaliação"
                  onClick={() => setDeleteConfirmOpen(true)}
                >
                  <Trash2 className="h-4 w-4" />
                </Button>
              )}
            </div>
          </div>

          {/* Highlighted Qualitative Evaluation Strip */}
          <div
            className="rounded-lg border border-primary/20 bg-primary/[0.03] p-3"
            onClick={(e) => e.stopPropagation()}
          >
            <div className="flex flex-wrap items-end gap-3">
              <div className="min-w-[140px] flex-1 space-y-1">
                <Label className="text-xs font-semibold text-foreground">Resultados (10%)</Label>
                <Input
                  type="number"
                  min="0"
                  max="100"
                  disabled={!canQuickEdit}
                  value={qRes}
                  onChange={(e) => setQRes(e.target.value)}
                  className="h-9 bg-background font-semibold text-center"
                />
              </div>
              <div className="min-w-[140px] flex-1 space-y-1">
                <Label className="text-xs font-semibold text-foreground">Qualidade (10%)</Label>
                <Input
                  type="number"
                  min="0"
                  max="100"
                  disabled={!canQuickEdit}
                  value={qQual}
                  onChange={(e) => setQQual(e.target.value)}
                  className="h-9 bg-background font-semibold text-center"
                />
              </div>
              <div className="min-w-[140px] flex-1 space-y-1">
                <Label className="text-xs font-semibold text-foreground">Atitude (10%)</Label>
                <Input
                  type="number"
                  min="0"
                  max="100"
                  disabled={!canQuickEdit}
                  value={qAtit}
                  onChange={(e) => setQAtit(e.target.value)}
                  className="h-9 bg-background font-semibold text-center"
                />
              </div>
              {canQuickEdit && (
                <Button
                  size="sm"
                  variant={isDirty ? 'default' : 'outline'}
                  className="h-9 px-4 shrink-0"
                  disabled={saveQuickQual.isPending}
                  onClick={() => saveQuickQual.mutate()}
                >
                  {saveQuickQual.isPending ? <Loader2 className="mr-1.5 h-4 w-4 animate-spin" /> : <RefreshCw className="mr-1.5 h-4 w-4" />}
                  Recalcular & Guardar
                </Button>
              )}
            </div>
          </div>
        </CardContent>
      </Card>

      <Dialog open={deleteConfirmOpen} onOpenChange={setDeleteConfirmOpen}>
        <DialogContent className="sm:max-w-md">
          <DialogHeader>
            <DialogTitle>Eliminar avaliação</DialogTitle>
            <DialogDescription>
              Tem a certeza que deseja eliminar a avaliação de <strong>{targetName}</strong> ({ev.reference_month ?? ev.period})? Esta ação não pode ser desfeita.
            </DialogDescription>
          </DialogHeader>
          <DialogFooter>
            <Button variant="outline" onClick={() => setDeleteConfirmOpen(false)}>Cancelar</Button>
            <Button variant="destructive" disabled={remove.isPending} onClick={() => remove.mutate()}>
              {remove.isPending && <Loader2 className="mr-2 h-4 w-4 animate-spin" />}
              Eliminar
            </Button>
          </DialogFooter>
        </DialogContent>
      </Dialog>
    </>
  )
}

function NewEvaluationDialog({
  defaultMonth,
  embeddedEmployee,
  onCreated,
}: {
  defaultMonth: string
  embeddedEmployee?: { id: number; full_name: string }
  onCreated: () => void
}) {
  const { t } = useTranslation()
  const qc = useQueryClient()
  const [open, setOpen] = useState(false)
  const [structuredMode, setStructuredMode] = useState(true)
  const [lastSyncedKey, setLastSyncedKey] = useState('')
  const [form, setForm] = useState({
    target_type: 'employee' as PerformanceTargetType,
    employee_id: embeddedEmployee ? String(embeddedEmployee.id) : '',
    department_id: '',
    position_id: '',
    reference_month: defaultMonth,
    score: '',
    attendance_score: '100',
    has_disciplinary_veto: false,
    veto_reason: '',
    sup_results: '100',
    sup_quality: '100',
    sup_attitude: '100',
    mgr_results: '100',
    mgr_quality: '100',
    mgr_attitude: '100',
    strengths: '',
    improvements: '',
    status: 'submitted' as PerformanceStatus,
  })

  const journeyQuery = useQuery({
    queryKey: ['monthly-journey-summary', form.employee_id, form.reference_month],
    queryFn: () =>
      api.get<MonthlyAttendanceScoreResult>('performance/monthly-attendance-score', {
        employee_id: Number(form.employee_id),
        reference_month: form.reference_month,
      }),
    enabled: open && form.target_type === 'employee' && Boolean(form.employee_id) && Boolean(form.reference_month),
  })

  const attendanceResult = journeyQuery.data ?? null

  useEffect(() => {
    if (!journeyQuery.data || !form.employee_id || !form.reference_month) return
    const key = `${form.employee_id}|${form.reference_month}|${journeyQuery.dataUpdatedAt}`
    if (key === lastSyncedKey) return
    const res = journeyQuery.data
    const sug = res.suggested_scores
    setForm((prev) => ({
      ...prev,
      attendance_score: String(res.attendance_score),
      has_disciplinary_veto: res.has_disciplinary_veto,
      veto_reason: res.veto_reason ?? '',
      sup_results: String(sug?.results ?? 100),
      sup_quality: String(sug?.quality ?? 100),
      sup_attitude: String(sug?.attitude ?? 100),
      mgr_results: String(sug?.results ?? 100),
      mgr_quality: String(sug?.quality ?? 100),
      mgr_attitude: String(sug?.attitude ?? 100),
      score: String(sug?.overall_percentage ?? res.attendance_score),
    }))
    setLastSyncedKey(key)
  }, [journeyQuery.data, journeyQuery.dataUpdatedAt, form.employee_id, form.reference_month, lastSyncedKey])

  const departmentsQuery = useQuery({
    queryKey: ['departments-list'],
    queryFn: () => api.get<Paginated<Department>>('departments', { per_page: 100 }),
    enabled: open && form.target_type === 'department',
  })

  const positionsQuery = useQuery({
    queryKey: ['positions-list'],
    queryFn: () => api.get<Paginated<Position>>('positions', { per_page: 100 }),
    enabled: open && form.target_type === 'position',
  })

  const clampedPct = Math.min(100, Math.max(0, Number(form.score || 0)))
  const useStructured = structuredMode && form.target_type === 'employee'
  const computedStructuredScore = form.has_disciplinary_veto
    ? 0
    : Math.min(
        100,
        Math.max(
          0,
          Number(form.attendance_score || 0) * 0.7 +
            (Number(form.sup_results || 0) * 0.6 + Number(form.mgr_results || 0) * 0.4) * 0.1 +
            (Number(form.sup_quality || 0) * 0.6 + Number(form.mgr_quality || 0) * 0.4) * 0.1 +
            (Number(form.sup_attitude || 0) * 0.6 + Number(form.mgr_attitude || 0) * 0.4) * 0.1
        )
      )
  const computedGrade = computedStructuredScore >= 85 ? 'A' : computedStructuredScore >= 70 ? 'B' : 'C'

  const create = useMutation({
    mutationFn: () => {
      const payload: Record<string, unknown> = {
        target_type: form.target_type,
        employee_id: form.target_type === 'employee' ? Number(form.employee_id) : null,
        department_id: form.target_type === 'department' ? Number(form.department_id) : null,
        position_id: form.target_type === 'position' ? Number(form.position_id) : null,
        period: form.reference_month,
        reference_month: form.reference_month,
        reference_year: Number(form.reference_month.slice(0, 4)),
        cycle: 'monthly',
        max_score: 100,
        strengths: form.strengths || null,
        improvements: form.improvements || null,
        status: form.status === 'submitted' ? 'submitted' : 'draft',
      }

      if (useStructured) {
        payload.attendance_score = Number(form.attendance_score || 0)
        payload.attendance_breakdown = attendanceResult?.breakdown ?? []
        payload.has_disciplinary_veto = form.has_disciplinary_veto
        payload.veto_reason = form.has_disciplinary_veto ? form.veto_reason || 'Veto disciplinar' : null
        payload.supervisor_scores = {
          results: Number(form.sup_results || 0),
          quality: Number(form.sup_quality || 0),
          attitude: Number(form.sup_attitude || 0),
        }
        payload.manager_scores = {
          results: Number(form.mgr_results || 0),
          quality: Number(form.mgr_quality || 0),
          attitude: Number(form.mgr_attitude || 0),
        }
      } else {
        payload.score = form.score !== '' ? clampedPct : null
      }

      return api.post<PerformanceEvaluation>('performance', payload)
    },
    onSuccess: () => {
      toast.success(t('performance.monthlyCreatedToast'))
      setOpen(false)
      setLastSyncedKey('')
      setForm({ ...form, employee_id: embeddedEmployee ? String(embeddedEmployee.id) : '', department_id: '', position_id: '', score: '', strengths: '', improvements: '' })
      qc.invalidateQueries({ queryKey: ['performance-annual-summary'] })
      qc.invalidateQueries({ queryKey: ['caminhamos-juntos-overview'] })
      onCreated()
    },
    onError: (e) => toast.error(getApiErrorMessage(e, t('performance.error'))),
  })

  const hasTarget =
    (form.target_type === 'employee' && Boolean(form.employee_id))
    || (form.target_type === 'department' && Boolean(form.department_id))
    || (form.target_type === 'position' && Boolean(form.position_id))

  return (
    <Dialog open={open} onOpenChange={setOpen}>
      <DialogTrigger asChild>
        <Button>
          <Plus className="mr-2 h-4 w-4" />
          {t('performance.newMonthlyBtn')}
        </Button>
      </DialogTrigger>
      <DialogContent className="sm:max-w-5xl w-[95vw] max-h-[92vh] flex flex-col gap-0 p-0 overflow-hidden">
        <DialogHeader className="px-6 py-4 border-b shrink-0 flex flex-row items-center justify-between gap-4 pr-12">
          <DialogTitle>{t('performance.newMonthlyModalTitle')}</DialogTitle>
          {useStructured && form.employee_id && (
            <Badge variant={computedGrade === 'A' ? 'success' : computedGrade === 'B' ? 'info' : 'destructive'} className="text-xs px-2.5 py-1">
              Pontuação Final: {computedStructuredScore.toFixed(1)}% · Nível {computedGrade}
            </Badge>
          )}
        </DialogHeader>

        <div className="flex-1 overflow-y-auto px-6 py-5 space-y-5">
          {/* Secção 1: Identificação */}
          <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-3 rounded-lg border bg-muted/15 p-3.5">
            {!embeddedEmployee && (
              <div className="space-y-1.5">
                <Label className="text-xs">{t('performance.targetTypeLabel', { defaultValue: 'Tipo de Avaliado' })}</Label>
                <Select
                  value={form.target_type}
                  onValueChange={(v) => setForm({ ...form, target_type: v as PerformanceTargetType })}
                >
                  <SelectTrigger><SelectValue /></SelectTrigger>
                  <SelectContent>
                    <SelectItem value="employee">{t('performance.targets.employee', { defaultValue: 'Funcionário' })}</SelectItem>
                    <SelectItem value="department">{t('performance.targets.department', { defaultValue: 'Departamento' })}</SelectItem>
                    <SelectItem value="position">{t('performance.targets.position', { defaultValue: 'Cargo' })}</SelectItem>
                  </SelectContent>
                </Select>
              </div>
            )}

            {!embeddedEmployee && form.target_type === 'employee' && (
              <div className="space-y-1.5">
                <Label className="text-xs">{t('performance.employeeRequired')}</Label>
                <EmployeeCombobox
                  value={form.employee_id}
                  onChange={(val) => setForm({ ...form, employee_id: val })}
                  placeholder={t('performance.selectEmployeePlaceholder')}
                />
              </div>
            )}
            {form.target_type === 'department' && (
              <div className="space-y-1.5">
                <Label className="text-xs">{t('employeesPage.department', { defaultValue: 'Departamento' })} *</Label>
                <Select value={form.department_id} onValueChange={(val) => setForm({ ...form, department_id: val })}>
                  <SelectTrigger><SelectValue placeholder={t('common.select', { defaultValue: 'Selecionar departamento' })} /></SelectTrigger>
                  <SelectContent>
                    {(departmentsQuery.data?.data ?? []).map((d) => (
                      <SelectItem key={d.id} value={String(d.id)}>{d.name}</SelectItem>
                    ))}
                  </SelectContent>
                </Select>
              </div>
            )}
            {form.target_type === 'position' && (
              <div className="space-y-1.5">
                <Label className="text-xs">{t('employeesPage.position', { defaultValue: 'Cargo' })} *</Label>
                <Select value={form.position_id} onValueChange={(val) => setForm({ ...form, position_id: val })}>
                  <SelectTrigger><SelectValue placeholder={t('common.select', { defaultValue: 'Selecionar cargo' })} /></SelectTrigger>
                  <SelectContent>
                    {(positionsQuery.data?.data ?? []).map((p) => (
                      <SelectItem key={p.id} value={String(p.id)}>{p.title}</SelectItem>
                    ))}
                  </SelectContent>
                </Select>
              </div>
            )}

            <div className="space-y-1.5">
              <Label className="text-xs">{t('performance.refMonthRequired')}</Label>
              <Input
                type="month"
                value={form.reference_month}
                onChange={(e) => setForm({ ...form, reference_month: e.target.value })}
              />
            </div>

            <div className="space-y-1.5">
              <Label className="text-xs">{t('performance.initialStatusLabel')}</Label>
              <Select value={form.status} onValueChange={(v) => setForm({ ...form, status: v as PerformanceStatus })}>
                <SelectTrigger><SelectValue /></SelectTrigger>
                <SelectContent>
                  <SelectItem value="draft">{t('performance.statuses.draft')}</SelectItem>
                  <SelectItem value="submitted">{t('performance.statuses.submitted')}</SelectItem>
                </SelectContent>
              </Select>
            </div>
          </div>

          {/* Secção 2: Jornada do Mês + Pontuação em % */}
          <div className={form.target_type === 'employee' ? 'grid grid-cols-1 lg:grid-cols-12 gap-5 items-start' : 'space-y-4'}>
            {form.target_type === 'employee' && (
              <div className="lg:col-span-5 rounded-lg border bg-muted/15 p-4 space-y-3">
                <div className="flex items-start justify-between gap-2">
                  <div>
                    <div className="text-sm font-semibold">Resumo da Jornada ({form.reference_month})</div>
                    <div className="text-xs text-muted-foreground">
                      Ocorrências do mês e dedução automática em %
                    </div>
                  </div>
                  <Button
                    type="button"
                    size="sm"
                    variant="outline"
                    disabled={!form.employee_id || !form.reference_month || journeyQuery.isFetching}
                    onClick={() => {
                      setLastSyncedKey('')
                      journeyQuery.refetch()
                    }}
                  >
                    <RefreshCw className={`mr-1 h-3 w-3 ${journeyQuery.isFetching ? 'animate-spin' : ''}`} />
                    Recalcular
                  </Button>
                </div>

                {!form.employee_id ? (
                  <div className="rounded-md border border-dashed bg-background/60 p-4 text-center text-xs text-muted-foreground">
                    Selecione um colaborador para carregar o resumo da jornada e as ocorrências do mês.
                  </div>
                ) : journeyQuery.isLoading ? (
                  <div className="flex items-center gap-2 text-xs text-muted-foreground py-4">
                    <Loader2 className="h-4 w-4 animate-spin" /> A carregar resumo da jornada...
                  </div>
                ) : attendanceResult ? (
                  <>
                    {attendanceResult.suggested_scores && (
                      <div className="flex items-center justify-between rounded-md border bg-background px-3 py-2 text-xs">
                        <span className="text-muted-foreground">Deduzido pelo sistema:</span>
                        <Badge variant="outline" className="font-semibold">
                          {attendanceResult.suggested_scores.overall_percentage.toFixed(2)}% · Nível {attendanceResult.suggested_scores.grade}
                        </Badge>
                      </div>
                    )}

                    {attendanceResult.journey_summary && (
                      <div className="grid grid-cols-2 sm:grid-cols-3 gap-2 text-center text-xs">
                        <div className="rounded-md border bg-background p-2">
                          <div className="text-[11px] text-muted-foreground">Presenças</div>
                          <div className="font-semibold">{attendanceResult.journey_summary.present_days} d</div>
                        </div>
                        <div className="rounded-md border bg-background p-2">
                          <div className="text-[11px] text-muted-foreground">Atrasos</div>
                          <div className="font-semibold">
                            {attendanceResult.journey_summary.late_count} ({attendanceResult.journey_summary.late_minutes_total}m)
                          </div>
                        </div>
                        <div className="rounded-md border bg-background p-2">
                          <div className="text-[11px] text-muted-foreground">Faltas Inj.</div>
                          <div className={`font-semibold ${attendanceResult.journey_summary.unexcused_absences_count > 0 ? 'text-destructive' : ''}`}>
                            {attendanceResult.journey_summary.unexcused_absences_count}
                          </div>
                        </div>
                        <div className="rounded-md border bg-background p-2">
                          <div className="text-[11px] text-muted-foreground">Licenças</div>
                          <div className="font-semibold">
                            {attendanceResult.journey_summary.anticipated_leaves_count + attendanceResult.journey_summary.unanticipated_leaves_count}
                          </div>
                        </div>
                        <div className="rounded-md border bg-background p-2">
                          <div className="text-[11px] text-muted-foreground">Advertências</div>
                          <div className={`font-semibold ${attendanceResult.journey_summary.educations_count > 0 ? 'text-amber-600' : ''}`}>
                            {attendanceResult.journey_summary.educations_count}
                          </div>
                        </div>
                        <div className="rounded-md border bg-background p-2">
                          <div className="text-[11px] text-muted-foreground">Multas / Bónus</div>
                          <div className="font-semibold">
                            {attendanceResult.journey_summary.fines_count} / {attendanceResult.journey_summary.bonuses_count}
                          </div>
                        </div>
                      </div>
                    )}

                    <div className="space-y-1">
                      <div className="text-xs font-medium">Ocorrências Importantes</div>
                      {attendanceResult.occurrences && attendanceResult.occurrences.length > 0 ? (
                        <div className="max-h-56 overflow-y-auto rounded-md border bg-background divide-y text-xs">
                          {attendanceResult.occurrences.map((occ, idx) => (
                            <div key={idx} className="flex items-start justify-between gap-2 px-2.5 py-2">
                              <div className="min-w-0">
                                <div className="font-medium leading-snug">{occ.label}</div>
                                <div className="text-[11px] text-muted-foreground">
                                  <span className="font-mono mr-1.5">{occ.date}</span>
                                  {occ.details && <span>· {occ.details}</span>}
                                </div>
                              </div>
                              <Badge
                                variant={occ.impact_percentage < 0 ? 'destructive' : occ.severity === 'positive' ? 'success' : 'secondary'}
                                className="shrink-0 text-[11px]"
                              >
                                {occ.impact_percentage > 0 ? `+${occ.impact_percentage}%` : `${occ.impact_percentage}%`}
                              </Badge>
                            </div>
                          ))}
                        </div>
                      ) : (
                        <div className="rounded-md border bg-background px-3 py-2.5 text-xs text-emerald-700">
                          Nenhuma ocorrência negativa registada no mês (100% deduzido).
                        </div>
                      )}
                    </div>
                  </>
                ) : null}
              </div>
            )}

            <div className={form.target_type === 'employee' ? 'lg:col-span-7 space-y-4' : 'space-y-4'}>
              {form.target_type === 'employee' && (
                <div className="flex items-center justify-between rounded-lg border bg-muted/20 px-3.5 py-2.5 text-xs">
                  <span className="font-medium">Modelo Caminhamos Juntos (70% Assiduidade + 30% Sup/Ger)</span>
                  <Button
                    type="button"
                    size="sm"
                    variant={structuredMode ? 'default' : 'outline'}
                    onClick={() => setStructuredMode((v) => !v)}
                  >
                    {structuredMode ? 'Ativo' : 'Usar Simples (%)'}
                  </Button>
                </div>
              )}

              {useStructured ? (
                <div className="rounded-lg border p-4 space-y-4">
                  {/* Assiduidade 70% */}
                  <div className="space-y-2 pb-3 border-b">
                    <div className="flex items-center justify-between">
                      <Label className="text-sm font-semibold">1. Assiduidade & Disciplina (70%)</Label>
                      <span className="text-xs text-muted-foreground">Editável em %</span>
                    </div>
                    <div className="grid grid-cols-1 sm:grid-cols-2 gap-3 items-center">
                      <div className="space-y-1">
                        <Label className="text-xs">Pontuação Assiduidade (0–100%)</Label>
                        <Input
                          type="number"
                          min={0}
                          max={100}
                          step="0.5"
                          value={form.attendance_score}
                          onChange={(e) => setForm({ ...form, attendance_score: e.target.value })}
                        />
                      </div>
                      <label className="flex items-center gap-2 rounded-md border border-destructive/30 bg-destructive/5 px-3 py-2 text-xs text-destructive cursor-pointer sm:mt-5">
                        <input
                          type="checkbox"
                          checked={form.has_disciplinary_veto}
                          onChange={(e) => setForm({ ...form, has_disciplinary_veto: e.target.checked })}
                        />
                        Veto disciplinar / falta grave (-100%)
                      </label>
                    </div>
                  </div>

                  {/* Matriz Supervisor 60% vs Gerente 40% */}
                  <div className="space-y-2">
                    <div className="flex items-center justify-between">
                      <Label className="text-sm font-semibold">2. Avaliação Qualitativa (30%)</Label>
                      <span className="text-xs text-muted-foreground">Valores em % (0–100%)</span>
                    </div>
                    <div className="overflow-hidden rounded-md border">
                      <table className="w-full text-xs">
                        <thead className="bg-muted/40 border-b text-left">
                          <tr>
                            <th className="px-3 py-2 font-medium">Dimensão</th>
                            <th className="px-3 py-2 font-medium">Supervisor (60%)</th>
                            <th className="px-3 py-2 font-medium">Gerente (40%)</th>
                          </tr>
                        </thead>
                        <tbody className="divide-y">
                          <tr>
                            <td className="px-3 py-2 font-medium">Desempenho (10%)</td>
                            <td className="px-3 py-1.5">
                              <Input type="number" min={0} max={100} value={form.sup_results} onChange={(e) => setForm({ ...form, sup_results: e.target.value })} />
                            </td>
                            <td className="px-3 py-1.5">
                              <Input type="number" min={0} max={100} value={form.mgr_results} onChange={(e) => setForm({ ...form, mgr_results: e.target.value })} />
                            </td>
                          </tr>
                          <tr>
                            <td className="px-3 py-2 font-medium">Qualidade (10%)</td>
                            <td className="px-3 py-1.5">
                              <Input type="number" min={0} max={100} value={form.sup_quality} onChange={(e) => setForm({ ...form, sup_quality: e.target.value })} />
                            </td>
                            <td className="px-3 py-1.5">
                              <Input type="number" min={0} max={100} value={form.mgr_quality} onChange={(e) => setForm({ ...form, mgr_quality: e.target.value })} />
                            </td>
                          </tr>
                          <tr>
                            <td className="px-3 py-2 font-medium">Atitude (10%)</td>
                            <td className="px-3 py-1.5">
                              <Input type="number" min={0} max={100} value={form.sup_attitude} onChange={(e) => setForm({ ...form, sup_attitude: e.target.value })} />
                            </td>
                            <td className="px-3 py-1.5">
                              <Input type="number" min={0} max={100} value={form.mgr_attitude} onChange={(e) => setForm({ ...form, mgr_attitude: e.target.value })} />
                            </td>
                          </tr>
                        </tbody>
                      </table>
                    </div>
                  </div>
                </div>
              ) : (
                <div className="rounded-lg border p-4 space-y-2">
                  <div className="flex items-center justify-between">
                    <Label>{t('performance.scoreRangeRequired')}</Label>
                    {form.score !== '' && (
                      <Badge variant="secondary">{clampedPct.toFixed(2)}%</Badge>
                    )}
                  </div>
                  <Input
                    type="number"
                    step="0.5"
                    min={0}
                    max={100}
                    placeholder={t('performance.scorePlaceholder')}
                    value={form.score}
                    onChange={(e) => setForm({ ...form, score: e.target.value })}
                  />
                </div>
              )}
            </div>
          </div>

          {/* Secção 3: Observações */}
          <div className="grid grid-cols-1 md:grid-cols-2 gap-4">
            <div className="space-y-1.5">
              <Label className="text-xs">{t('performance.strengths')}</Label>
              <textarea
                className="flex min-h-[70px] w-full rounded-md border border-input bg-transparent px-3 py-2 text-sm shadow-sm"
                value={form.strengths}
                onChange={(e) => setForm({ ...form, strengths: e.target.value })}
              />
            </div>
            <div className="space-y-1.5">
              <Label className="text-xs">{t('performance.improvements')}</Label>
              <textarea
                className="flex min-h-[70px] w-full rounded-md border border-input bg-transparent px-3 py-2 text-sm shadow-sm"
                value={form.improvements}
                onChange={(e) => setForm({ ...form, improvements: e.target.value })}
              />
            </div>
          </div>
        </div>

        <DialogFooter className="px-6 py-3.5 border-t bg-muted/20 shrink-0 flex flex-row items-center justify-between sm:justify-between">
          <div className="text-xs text-muted-foreground">
            {useStructured
              ? `Pontuação final calculada: ${computedStructuredScore.toFixed(1)}% (Nível ${computedGrade})`
              : `Pontuação: ${clampedPct.toFixed(1)}%`}
          </div>
          <div className="flex items-center gap-2">
            <Button variant="outline" onClick={() => setOpen(false)}>{t('common.cancel')}</Button>
            <Button onClick={() => create.mutate()} disabled={!hasTarget || !form.reference_month || (!useStructured && form.score === '') || create.isPending}>
              {create.isPending && <Loader2 className="mr-2 h-4 w-4 animate-spin" />}
              {t('common.save')}
            </Button>
          </div>
        </DialogFooter>
      </DialogContent>
    </Dialog>
  )
}

function BulkMonthlyDialog({ defaultMonth, onCreated }: { defaultMonth: string; onCreated: () => void }) {
  const { t } = useTranslation()
  const qc = useQueryClient()
  const [open, setOpen] = useState(false)
  const [targetType, setTargetType] = useState<PerformanceTargetType>('employee')
  const [referenceMonth, setReferenceMonth] = useState(defaultMonth)
  const [status, setStatus] = useState<'submitted' | 'approved'>('approved')
  const [scores, setScores] = useState<Record<number, string>>({})

  const employeesQuery = useQuery({
    queryKey: ['employees-for-bulk-perf'],
    queryFn: () => api.get<Paginated<Employee>>('employees', { status: 'active', per_page: 100 }),
    enabled: open && targetType === 'employee',
  })

  const departmentsQuery = useQuery({
    queryKey: ['departments-for-bulk-perf'],
    queryFn: () => api.get<Paginated<Department>>('departments', { per_page: 100 }),
    enabled: open && targetType === 'department',
  })

  const positionsQuery = useQuery({
    queryKey: ['positions-for-bulk-perf'],
    queryFn: () => api.get<Paginated<Position>>('positions', { per_page: 100 }),
    enabled: open && targetType === 'position',
  })

  const bulkSave = useMutation({
    mutationFn: () => {
      const idKey = targetType === 'department' ? 'department_id' : targetType === 'position' ? 'position_id' : 'employee_id'
      const items = Object.entries(scores)
        .filter(([, val]) => val !== '' && !Number.isNaN(Number(val)))
        .map(([targetId, val]) => ({
          [idKey]: Number(targetId),
          score: Math.min(100, Math.max(0, Number(val))),
        }))

      return api.post('performance/monthly-bulk', {
        target_type: targetType,
        reference_month: referenceMonth,
        status,
        items,
      })
    },
    onSuccess: () => {
      toast.success(t('performance.bulkSuccessToast'))
      setOpen(false)
      setScores({})
      qc.invalidateQueries({ queryKey: ['performance-annual-summary'] })
      onCreated()
    },
    onError: (e) => toast.error(getApiErrorMessage(e, t('performance.bulkErrorToast'))),
  })

  const filledCount = Object.values(scores).filter((v) => v !== '').length

  const targetRows: { id: number; title: string; subtitle?: string }[] =
    targetType === 'department'
      ? (departmentsQuery.data?.data ?? []).map((d) => ({ id: d.id, title: d.name, subtitle: d.code ?? undefined }))
      : targetType === 'position'
        ? (positionsQuery.data?.data ?? []).map((p) => ({ id: p.id, title: p.title, subtitle: p.code ?? undefined }))
        : (employeesQuery.data?.data ?? []).map((e) => ({ id: e.id, title: e.full_name, subtitle: e.employee_code }))

  return (
    <Dialog open={open} onOpenChange={setOpen}>
      <DialogTrigger asChild>
        <Button variant="outline">
          <Users className="mr-2 h-4 w-4" />
          {t('performance.bulkBtn')}
        </Button>
      </DialogTrigger>
      <DialogContent className="max-w-2xl">
        <DialogHeader>
          <DialogTitle>{t('performance.bulkModalTitle')}</DialogTitle>
        </DialogHeader>
        <div className="grid grid-cols-3 gap-3">
          <div className="space-y-1.5">
            <Label>{t('performance.targetTypeLabel', { defaultValue: 'Tipo de Avaliado' })}</Label>
            <Select
              value={targetType}
              onValueChange={(v) => {
                setTargetType(v as PerformanceTargetType)
                setScores({})
              }}
            >
              <SelectTrigger><SelectValue /></SelectTrigger>
              <SelectContent>
                <SelectItem value="employee">{t('performance.targets.employeePlural', { defaultValue: 'Funcionários' })}</SelectItem>
                <SelectItem value="department">{t('performance.targets.departmentPlural', { defaultValue: 'Departamentos' })}</SelectItem>
                <SelectItem value="position">{t('performance.targets.positionPlural', { defaultValue: 'Cargos' })}</SelectItem>
              </SelectContent>
            </Select>
          </div>
          <div className="space-y-1.5">
            <Label>{t('performance.refMonthLabel')}</Label>
            <Input type="month" value={referenceMonth} onChange={(e) => setReferenceMonth(e.target.value)} />
          </div>
          <div className="space-y-1.5">
            <Label>{t('performance.saveStatusLabel')}</Label>
            <Select value={status} onValueChange={(v) => setStatus(v as 'submitted' | 'approved')}>
              <SelectTrigger><SelectValue /></SelectTrigger>
              <SelectContent>
                <SelectItem value="submitted">{t('performance.bulkStatusSubmitted')}</SelectItem>
                <SelectItem value="approved">{t('performance.bulkStatusApproved')}</SelectItem>
              </SelectContent>
            </Select>
          </div>
        </div>
        <div className="max-h-[340px] overflow-y-auto rounded-md border">
          <table className="w-full text-sm">
            <thead>
              <tr className="border-b bg-muted/40 text-left text-xs uppercase text-muted-foreground">
                <th className="px-3 py-2">{t('performance.colTarget', { defaultValue: 'Avaliado' })}</th>
                <th className="px-3 py-2 w-[150px]">{t('performance.colPerformancePct')}</th>
              </tr>
            </thead>
            <tbody>
              {targetRows.map((row) => (
                <tr key={row.id} className="border-b last:border-0">
                  <td className="px-3 py-2">
                    <div className="font-medium">{row.title}</div>
                    {row.subtitle && <div className="text-xs text-muted-foreground">{row.subtitle}</div>}
                  </td>
                  <td className="px-3 py-2">
                    <Input
                      type="number"
                      min={0}
                      max={100}
                      step="0.5"
                      placeholder="0 - 100"
                      value={scores[row.id] ?? ''}
                      onChange={(e) => setScores((prev) => ({ ...prev, [row.id]: e.target.value }))}
                    />
                  </td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
        <DialogFooter>
          <Button variant="outline" onClick={() => setOpen(false)}>{t('common.cancel')}</Button>
          <Button onClick={() => bulkSave.mutate()} disabled={filledCount === 0 || !referenceMonth || bulkSave.isPending}>
            {bulkSave.isPending && <Loader2 className="mr-2 h-4 w-4 animate-spin" />}
            {t('performance.saveCount', { count: filledCount })}
          </Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>
  )
}
