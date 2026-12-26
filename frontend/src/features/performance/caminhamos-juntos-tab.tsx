import { useState } from 'react'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { useTranslation } from 'react-i18next'
import {
  Award,
  Ban,
  Check,
  CheckCircle2,
  CreditCard,
  FileDown,
  FileSignature,
  Loader2,
  Pencil,
  Send,
  Settings2,
  Trash2,
  Upload,
  UserCheck,
  UserPlus,
  X,
} from 'lucide-react'
import { toast } from 'sonner'
import { api, getApiErrorMessage } from '@/lib/api'
import { useAuthStore, hasPermission } from '@/stores/auth-store'
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card'
import { Button } from '@/components/ui/button'
import { Checkbox } from '@/components/ui/checkbox'
import { Input } from '@/components/ui/input'
import { Label } from '@/components/ui/label'
import { Badge } from '@/components/ui/badge'
import {
  Dialog,
  DialogContent,
  DialogDescription,
  DialogFooter,
  DialogHeader,
  DialogTitle,
} from '@/components/ui/dialog'
import {
  Select,
  SelectContent,
  SelectItem,
  SelectTrigger,
  SelectValue,
} from '@/components/ui/select'
import { LoadingState, EmptyState, ErrorState } from '@/components/shared/page-header'
import { EmployeeCombobox } from '@/components/shared/employee-combobox'
import { ReportExportBar } from '@/components/shared/report-export-bar'
import type { CaminhamosJuntosOverviewRow, LoyaltyBonusRegulation } from '@/types'

function fmtMoney(val: number) {
  return new Intl.NumberFormat('pt-AO', { minimumFractionDigits: 2, maximumFractionDigits: 2 }).format(val)
}

const STAGE_BADGES: Record<string, { label: string; variant: 'secondary' | 'info' | 'success' | 'destructive' | 'outline' }> = {
  pre_evaluated: { label: '1. Pré-avaliado (Finanças)', variant: 'info' },
  director_reviewed: { label: '2. Reavaliado (DG)', variant: 'info' },
  observation: { label: '3–4. Observação (Mai–Dez)', variant: 'secondary' },
  revoked: { label: 'Revogado', variant: 'destructive' },
  forfeited: { label: 'Perdido por Saída', variant: 'destructive' },
  paid: { label: '5. Pago (24/12)', variant: 'success' },
  paid_partial_50: { label: 'Pago 50% (Acordo Mútuo)', variant: 'success' },
}

function fmtEntryDate(iso?: string | null): string {
  if (!iso) return '—'
  const d = new Date(`${iso}T00:00:00`)
  if (Number.isNaN(d.getTime())) return iso
  return d.toLocaleDateString('pt-AO', { day: '2-digit', month: '2-digit', year: 'numeric' })
}

export function CaminhamosJuntosTab({
  year,
  onYearChange,
  search,
  embeddedEmployeeId,
}: {
  year: number
  onYearChange?: (year: number) => void
  search: string
  embeddedEmployeeId?: number
}) {
  const { t } = useTranslation()
  const qc = useQueryClient()
  const user = useAuthStore((s) => s.user)
  const canCreate = hasPermission(user, 'create_performance')
  const canManageRegulation = canCreate || hasPermission(user, 'manage_loyalty_regulation')

  const [showRegulation, setShowRegulation] = useState(false)
  const [configOpen, setConfigOpen] = useState(false)
  const [regForm, setRegForm] = useState({
    name: '',
    seniority_start_date: '2023-01-01',
    payment_mmdd: '12-24',
    mutual_agreement_cutoff_mmdd: '05-01',
    mutual_agreement_payout_rate: '0.50',
    tiers: {
      '1': '25000',
      '2': '50000',
      '3': '75000',
      '4': '100000',
      '5': '125000',
      '6': '145000',
      '7': '165000',
      '8': '185000',
      '9': '205000',
      '10': '225000',
    } as Record<string, string>,
    position_factors: {
      manager: '1.00',
      department_head: '0.90',
      team_lead: '0.80',
      other: '0.70',
      support_staff: '0.35',
    },
    monthly_weights: {
      attendance: '70',
      results: '10',
      quality: '10',
      attitude: '10',
    },
    evaluator_weights: {
      supervisor: '60',
      manager: '40',
    },
    grade_thresholds: {
      A: '85',
      B: '70',
    },
  })
  const [enrollFilter, setEnrollFilter] = useState<'all' | 'enrolled' | 'pending'>('all')
  const [selectedIds, setSelectedIds] = useState<number[]>([])
  const [enrollOpen, setEnrollOpen] = useState(false)
  const [enrollEmployeeId, setEnrollEmployeeId] = useState('')
  const [enrollingId, setEnrollingId] = useState<number | null>(null)
  const [editingEntryEmpId, setEditingEntryEmpId] = useState<number | null>(null)
  const [editingEntryDate, setEditingEntryDate] = useState('')
  const [uploadTargetEmpId, setUploadTargetEmpId] = useState<number | null>(null)
  const [dgTarget, setDgTarget] = useState<CaminhamosJuntosOverviewRow | null>(null)
  const [companyEff, setCompanyEff] = useState('1.0')
  const [employeeAnnual, setEmployeeAnnual] = useState('1.0')
  const [dgNotes, setDgNotes] = useState('')

  const [revokeTarget, setRevokeTarget] = useState<CaminhamosJuntosOverviewRow | null>(null)
  const [revokeReason, setRevokeReason] = useState('')

  const [payTarget, setPayTarget] = useState<CaminhamosJuntosOverviewRow | null>(null)
  const [paymentMethod, setPaymentMethod] = useState<'bank_transfer' | 'cash'>('bank_transfer')
  const [skipSigCheck, setSkipSigCheck] = useState(false)

  const overviewQuery = useQuery({
    queryKey: ['caminhamos-juntos-overview', year, search],
    queryFn: () =>
      api.get<{ regulation: LoyaltyBonusRegulation; employees: CaminhamosJuntosOverviewRow[] }>(
        'performance/caminhamos-juntos/overview',
        { year, search: search || undefined }
      ),
    refetchOnMount: 'always',
  })

  const invalidateAll = () => {
    qc.invalidateQueries({ queryKey: ['caminhamos-juntos-overview'] })
    qc.invalidateQueries({ queryKey: ['bonuses'] })
  }

  const enrollMutation = useMutation({
    mutationFn: (empId: number) => {
      setEnrollingId(empId)
      return api.post('performance/caminhamos-juntos/enroll', { employee_ids: [empId] })
    },
    onSuccess: () => {
      toast.success('Funcionário adicionado ao Bónus Caminhamos Juntos com dados da última atualização contratual.')
      setEnrollOpen(false)
      setEnrollEmployeeId('')
      setEnrollingId(null)
      invalidateAll()
    },
    onError: (e) => {
      setEnrollingId(null)
      toast.error(getApiErrorMessage(e, 'Erro ao adicionar funcionário.'))
    },
  })

  const updateEntryDateMutation = useMutation({
    mutationFn: ({ empId, entryDate }: { empId: number; entryDate: string }) =>
      api.patch(`performance/caminhamos-juntos/employees/${empId}/entry-date`, {
        entry_date: entryDate,
      }),
    onSuccess: () => {
      toast.success('Data de entrada atualizada com sucesso.')
      setEditingEntryEmpId(null)
      setEditingEntryDate('')
      invalidateAll()
    },
    onError: (e) => toast.error(getApiErrorMessage(e, 'Erro ao atualizar data de entrada.')),
  })

  const bulkEnrollMutation = useMutation({
    mutationFn: (employeeIds: number[]) =>
      api.post('performance/caminhamos-juntos/enroll', { employee_ids: employeeIds }),
    onSuccess: (_res, employeeIds) => {
      toast.success(`${employeeIds.length} funcionário(s) adicionado(s) ao Bónus Caminhamos Juntos.`)
      setSelectedIds([])
      invalidateAll()
    },
    onError: (e) => toast.error(getApiErrorMessage(e, 'Erro ao adicionar funcionários em lote.')),
  })

  const bulkRemoveMutation = useMutation({
    mutationFn: (employeeIds: number[]) =>
      api.post<{ removed_count: number }>('performance/caminhamos-juntos/bulk-remove', {
        employee_ids: employeeIds,
        year,
      }),
    onSuccess: (res) => {
      toast.success(`${res?.removed_count ?? 0} funcionário(s) removido(s) do Bónus Caminhamos Juntos.`)
      setSelectedIds([])
      invalidateAll()
    },
    onError: (e) => toast.error(getApiErrorMessage(e, 'Erro ao eliminar registos selecionados.')),
  })

  const unenrollMutation = useMutation({
    mutationFn: (empId: number) =>
      api.delete(`performance/caminhamos-juntos/enroll/${empId}?year=${year}`),
    onSuccess: (_res, empId) => {
      toast.success('Funcionário removido do Bónus Caminhamos Juntos.')
      setSelectedIds((prev) => prev.filter((id) => id !== empId))
      invalidateAll()
    },
    onError: (e) => toast.error(getApiErrorMessage(e, 'Erro ao remover funcionário.')),
  })

  const uploadEnrollmentDoc = useMutation({
    mutationFn: ({ empId, file }: { empId: number; file: File }) => {
      const fd = new FormData()
      fd.append('file', file)
      return api.upload(`performance/caminhamos-juntos/enroll/${empId}/signed-document`, fd)
    },
    onSuccess: () => {
      toast.success('Termo de adesão assinado carregado com sucesso.')
      setUploadTargetEmpId(null)
      invalidateAll()
    },
    onError: (e) => toast.error(getApiErrorMessage(e, 'Erro ao carregar documento assinado.')),
  })

  const preEvalMutation = useMutation({
    mutationFn: (employeeIds?: number[]) =>
      api.post('performance/caminhamos-juntos/pre-evaluate', {
        reference_year: year,
        employee_ids: employeeIds,
      }),
    onSuccess: () => {
      toast.success('Pré-avaliação registada com sucesso.')
      invalidateAll()
    },
    onError: (e) => toast.error(getApiErrorMessage(e, 'Erro na pré-avaliação.')),
  })

  const dgMutation = useMutation({
    mutationFn: () =>
      api.post(`performance/caminhamos-juntos/${dgTarget!.annual_bonus!.id}/director-review`, {
        company_efficiency_factor: Number(companyEff),
        employee_annual_factor: Number(employeeAnnual),
        notes: dgNotes || null,
      }),
    onSuccess: () => {
      toast.success('Avaliação do Diretor-Geral (B) guardada.')
      setDgTarget(null)
      invalidateAll()
    },
    onError: (e) => toast.error(getApiErrorMessage(e, 'Erro ao registar avaliação DG.')),
  })

  const publishMutation = useMutation({
    mutationFn: (bonusId: number) => api.post(`performance/caminhamos-juntos/${bonusId}/publish`),
    onSuccess: () => {
      toast.success('Prémio aprovado e publicado para o período de observação (Mai–Dez).')
      invalidateAll()
    },
    onError: (e) => toast.error(getApiErrorMessage(e, 'Erro ao publicar prémio.')),
  })

  const revokeMutation = useMutation({
    mutationFn: () =>
      api.post(`performance/caminhamos-juntos/${revokeTarget!.annual_bonus!.id}/revoke`, {
        reason: revokeReason,
      }),
    onSuccess: () => {
      toast.success('Prémio revogado.')
      setRevokeTarget(null)
      setRevokeReason('')
      invalidateAll()
    },
    onError: (e) => toast.error(getApiErrorMessage(e, 'Erro ao revogar prémio.')),
  })

  const sigMutation = useMutation({
    mutationFn: (bonusId: number) => api.post(`performance/caminhamos-juntos/${bonusId}/request-signature`),
    onSuccess: () => {
      toast.success('Pedido de assinatura de confirmação enviado.')
      invalidateAll()
    },
    onError: (e) => toast.error(getApiErrorMessage(e, 'Erro ao pedir assinatura.')),
  })

  const payMutation = useMutation({
    mutationFn: () =>
      api.post(`performance/caminhamos-juntos/${payTarget!.annual_bonus!.id}/pay`, {
        payment_method: paymentMethod,
        skip_signature_check: skipSigCheck,
      }),
    onSuccess: () => {
      toast.success('Pagamento registado e lançado em folha para retenção de IRT.')
      setPayTarget(null)
      invalidateAll()
    },
    onError: (e) => toast.error(getApiErrorMessage(e, 'Erro ao efetuar pagamento.')),
  })

  const publishRegMutation = useMutation({
    mutationFn: (regId: number) => api.post(`performance/loyalty-regulations/${regId}/publish`),
    onSuccess: () => {
      toast.success('Regulamento publicado.')
      invalidateAll()
    },
    onError: (e) => toast.error(getApiErrorMessage(e, 'Erro ao publicar regulamento.')),
  })

  const saveRegMutation = useMutation({
    mutationFn: () => {
      const tiersObj: Record<string, number> = {}
      Object.entries(regForm.tiers).forEach(([k, v]) => {
        tiersObj[k] = Number(v || 0)
      })
      const payload = {
        reference_year: year,
        name: regForm.name.trim() || `Prémio Caminhamos Juntos ${year}`,
        seniority_start_date: regForm.seniority_start_date || '2023-01-01',
        payment_mmdd: regForm.payment_mmdd || '12-24',
        mutual_agreement_cutoff_mmdd: regForm.mutual_agreement_cutoff_mmdd || '05-01',
        mutual_agreement_payout_rate: Number(regForm.mutual_agreement_payout_rate || 0.5),
        seniority_tiers: tiersObj,
        position_factors: {
          manager: Number(regForm.position_factors.manager || 1),
          department_head: Number(regForm.position_factors.department_head || 0.9),
          team_lead: Number(regForm.position_factors.team_lead || 0.8),
          other: Number(regForm.position_factors.other || 0.7),
          support_staff: Number(regForm.position_factors.support_staff || 0.35),
        },
        monthly_weights: {
          attendance: Number(regForm.monthly_weights.attendance || 70),
          results: Number(regForm.monthly_weights.results || 10),
          quality: Number(regForm.monthly_weights.quality || 10),
          attitude: Number(regForm.monthly_weights.attitude || 10),
        },
        evaluator_weights: {
          supervisor: Number(regForm.evaluator_weights.supervisor || 60),
          manager: Number(regForm.evaluator_weights.manager || 40),
        },
        grade_thresholds: {
          A: Number(regForm.grade_thresholds.A || 85),
          B: Number(regForm.grade_thresholds.B || 70),
        },
        is_active: true,
      }
      if (regulation?.id) {
        return api.put(`performance/loyalty-regulations/${regulation.id}`, payload)
      }
      return api.post('performance/loyalty-regulations', payload)
    },
    onSuccess: () => {
      toast.success(t('caminhamosJuntos.config.savedToast'))
      setConfigOpen(false)
      invalidateAll()
    },
    onError: (e) => toast.error(getApiErrorMessage(e, 'Erro ao guardar padrão do bónus anual.')),
  })

  const openConfigDialog = () => {
    const src = regulation
    const tiers: Record<string, string> = {}
    for (let i = 1; i <= 10; i++) {
      const k = String(i)
      const fallback = i <= 5 ? i * 25000 : 125000 + (i - 5) * 20000
      tiers[k] = String(src?.seniority_tiers?.[k] ?? fallback)
    }
    setRegForm({
      name: src?.name ?? `Prémio Caminhamos Juntos ${year}`,
      seniority_start_date: src?.seniority_start_date?.slice(0, 10) ?? '2023-01-01',
      payment_mmdd: src?.payment_mmdd ?? '12-24',
      mutual_agreement_cutoff_mmdd: src?.mutual_agreement_cutoff_mmdd ?? '05-01',
      mutual_agreement_payout_rate: String(src?.mutual_agreement_payout_rate ?? '0.50'),
      tiers,
      position_factors: {
        manager: String(src?.position_factors?.manager ?? 1.0),
        department_head: String(src?.position_factors?.department_head ?? 0.9),
        team_lead: String(src?.position_factors?.team_lead ?? 0.8),
        other: String(src?.position_factors?.other ?? 0.7),
        support_staff: String(src?.position_factors?.support_staff ?? 0.35),
      },
      monthly_weights: {
        attendance: String(src?.monthly_weights?.attendance ?? 70),
        results: String(src?.monthly_weights?.results ?? 10),
        quality: String(src?.monthly_weights?.quality ?? 10),
        attitude: String(src?.monthly_weights?.attitude ?? 10),
      },
      evaluator_weights: {
        supervisor: String(src?.evaluator_weights?.supervisor ?? 60),
        manager: String(src?.evaluator_weights?.manager ?? 40),
      },
      grade_thresholds: {
        A: String(src?.grade_thresholds?.A ?? 85),
        B: String(src?.grade_thresholds?.B ?? 70),
      },
    })
    setConfigOpen(true)
  }

  const resetToSystemFallback = () => {
    setRegForm({
      name: `Prémio Caminhamos Juntos ${year}`,
      seniority_start_date: '2023-01-01',
      payment_mmdd: '12-24',
      mutual_agreement_cutoff_mmdd: '05-01',
      mutual_agreement_payout_rate: '0.50',
      tiers: {
        '1': '25000',
        '2': '50000',
        '3': '75000',
        '4': '100000',
        '5': '125000',
        '6': '145000',
        '7': '165000',
        '8': '185000',
        '9': '205000',
        '10': '225000',
      },
      position_factors: {
        manager: '1.00',
        department_head: '0.90',
        team_lead: '0.80',
        other: '0.70',
        support_staff: '0.35',
      },
      monthly_weights: {
        attendance: '70',
        results: '10',
        quality: '10',
        attitude: '10',
      },
      evaluator_weights: {
        supervisor: '60',
        manager: '40',
      },
      grade_thresholds: {
        A: '85',
        B: '70',
      },
    })
  }

  const allRows = overviewQuery.data?.employees ?? []
  const scopedRows = embeddedEmployeeId
    ? allRows.filter((r) => r.employee_id === embeddedEmployeeId)
    : allRows
  const enrolledCount = scopedRows.filter((r) => r.is_enrolled).length
  const pendingCount = scopedRows.length - enrolledCount
  const rows = scopedRows.filter((r) => {
    if (enrollFilter === 'enrolled') return Boolean(r.is_enrolled)
    if (enrollFilter === 'pending') return !r.is_enrolled
    return true
  })
  const regulation = overviewQuery.data?.regulation

  const visibleIds = rows.map((r) => r.employee_id)
  const allSelected = visibleIds.length > 0 && visibleIds.every((id) => selectedIds.includes(id))
  const selectedNotEnrolledIds = selectedIds.filter(
    (id) => !scopedRows.find((r) => r.employee_id === id)?.is_enrolled,
  )
  const selectedEnrolledIds = selectedIds.filter(
    (id) => Boolean(scopedRows.find((r) => r.employee_id === id)?.is_enrolled),
  )

  const toggleAll = () => {
    setSelectedIds((prev) =>
      allSelected
        ? prev.filter((id) => !visibleIds.includes(id))
        : Array.from(new Set([...prev, ...visibleIds])),
    )
  }

  const toggleOne = (id: number) => {
    setSelectedIds((prev) => (prev.includes(id) ? prev.filter((x) => x !== id) : [...prev, id]))
  }

  return (
    <div className="space-y-4">
      <Card>
        <CardContent className="flex flex-wrap items-center justify-between gap-3 pt-6">
          <div className="space-y-1">
            <div className="flex flex-wrap items-center gap-2 text-sm font-semibold">
              <Award className="h-4 w-4 text-primary" />
              <span>{t('caminhamosJuntos.headerTitle')}</span>
              {onYearChange ? (
                <Input
                  type="number"
                  min={2020}
                  max={2100}
                  value={year}
                  onChange={(e) => {
                    const next = Number(e.target.value)
                    if (Number.isFinite(next) && next >= 2000 && next <= 2100) {
                      onYearChange(next)
                    }
                  }}
                  className="h-7 w-[88px] px-2 text-xs font-semibold tabular-nums"
                  aria-label={t('caminhamosJuntos.headerTitle')}
                />
              ) : (
                <span>{year}</span>
              )}
              {regulation?.published_at && <Badge variant="success">{t('caminhamosJuntos.regulationPublished')}</Badge>}
            </div>
            <p className="text-xs text-muted-foreground">
              {t('caminhamosJuntos.formulaHint', { payYear: year + 1 })}
            </p>
          </div>
          <div className="flex flex-wrap items-center gap-2">
            {!embeddedEmployeeId && (
              <div className="flex items-center rounded-md border bg-muted/30 p-0.5 text-xs">
                <button
                  type="button"
                  onClick={() => setEnrollFilter('all')}
                  className={`rounded px-2.5 py-1 transition-colors ${enrollFilter === 'all' ? 'bg-background font-semibold shadow-sm' : 'text-muted-foreground hover:text-foreground'}`}
                >
                  {t('caminhamosJuntos.filterAll', { count: scopedRows.length })}
                </button>
                <button
                  type="button"
                  onClick={() => setEnrollFilter('enrolled')}
                  className={`rounded px-2.5 py-1 transition-colors ${enrollFilter === 'enrolled' ? 'bg-background font-semibold shadow-sm' : 'text-muted-foreground hover:text-foreground'}`}
                >
                  {t('caminhamosJuntos.filterEnrolled', { count: enrolledCount })}
                </button>
                <button
                  type="button"
                  onClick={() => setEnrollFilter('pending')}
                  className={`rounded px-2.5 py-1 transition-colors ${enrollFilter === 'pending' ? 'bg-background font-semibold shadow-sm' : 'text-muted-foreground hover:text-foreground'}`}
                >
                  {t('caminhamosJuntos.filterPending', { count: pendingCount })}
                </button>
              </div>
            )}
            <ReportExportBar
              endpoint="performance/caminhamos-juntos/report.pdf"
              filenamePrefix={`relatorio-caminhamos-juntos-${year}`}
              selectedIds={selectedIds}
              onClearSelection={() => setSelectedIds([])}
              filters={{
                year,
                search: search || undefined,
                enrolled_filter: enrollFilter,
              }}
            />
            <Button variant="outline" size="sm" onClick={() => setShowRegulation((v) => !v)}>
              <Settings2 className="mr-1.5 h-4 w-4" />
              {showRegulation ? t('caminhamosJuntos.hideRegulation') : t('caminhamosJuntos.showRegulation')}
            </Button>
            {canManageRegulation && (
              <Button variant="outline" size="sm" onClick={openConfigDialog}>
                <Pencil className="mr-1.5 h-3.5 w-3.5" />
                {t('caminhamosJuntos.configurePattern')}
              </Button>
            )}
            {canCreate && (
              <Button
                size="sm"
                onClick={() => preEvalMutation.mutate(embeddedEmployeeId ? [embeddedEmployeeId] : undefined)}
                disabled={preEvalMutation.isPending || scopedRows.filter((r) => r.is_enrolled && r.is_eligible).length === 0}
              >
                {preEvalMutation.isPending && <Loader2 className="mr-1.5 h-4 w-4 animate-spin" />}
                <Send className="mr-1.5 h-4 w-4" />
                {embeddedEmployeeId ? t('caminhamosJuntos.preEvaluateOne') : t('caminhamosJuntos.preEvaluateBatch')}
              </Button>
            )}
          </div>
        </CardContent>
      </Card>

      {showRegulation && regulation && (
        <Card>
          <CardHeader className="flex flex-row items-center justify-between pb-2">
            <CardTitle className="text-sm">{regulation.name}</CardTitle>
            {canCreate && !regulation.published_at && (
              <Button size="sm" variant="outline" onClick={() => publishRegMutation.mutate(regulation.id)}>
                Publicar Versão 24/12
              </Button>
            )}
          </CardHeader>
          <CardContent className="grid gap-4 md:grid-cols-2 text-xs">
            <div>
              <div className="font-semibold mb-1.5">Escalões de Antiguidade (Kz/mês, início {regulation.seniority_start_date})</div>
              <div className="grid grid-cols-5 gap-1.5">
                {Object.entries(regulation.seniority_tiers).map(([yr, val]) => (
                  <div key={yr} className="rounded border p-1.5 text-center">
                    <div className="text-muted-foreground">{yr === '10' ? '10+ anos' : `${yr} ano(s)`}</div>
                    <div className="font-semibold">{Number(val).toLocaleString('pt-AO')}</div>
                  </div>
                ))}
              </div>
            </div>
            <div>
              <div className="font-semibold mb-1.5">Fatores de Cargo & Regras</div>
              <div className="space-y-1 text-muted-foreground">
                <div>Gerente: {regulation.position_factors.manager} · Chefe Depto: {regulation.position_factors.department_head} · Encarregado: {regulation.position_factors.team_lead} · Outros: {regulation.position_factors.other} · Apoio: {regulation.position_factors.support_staff}</div>
                <div>Pesos Mensais: Assiduidade {regulation.monthly_weights.attendance}% · Desempenho {regulation.monthly_weights.results}% · Qualidade {regulation.monthly_weights.quality}% · Atitude {regulation.monthly_weights.attitude}% (Sup {regulation.evaluator_weights.supervisor}% / Ger {regulation.evaluator_weights.manager}%)</div>
                <div>Saída por Acordo Mútuo: corte {regulation.mutual_agreement_cutoff_mmdd} ({Number(regulation.mutual_agreement_payout_rate) * 100}%)</div>
              </div>
            </div>
          </CardContent>
        </Card>
      )}

      {selectedIds.length > 0 && (
        <Card className="border-primary/40 bg-primary/5">
          <CardContent className="flex flex-wrap items-center justify-between gap-3 py-3">
            <span className="text-sm font-medium">
              {t('caminhamosJuntos.selectedCount', { count: selectedIds.length })}
            </span>
            <div className="flex flex-wrap items-center gap-2">
              {canCreate && selectedNotEnrolledIds.length > 0 && (
                <Button
                  size="sm"
                  onClick={() => bulkEnrollMutation.mutate(selectedNotEnrolledIds)}
                  disabled={bulkEnrollMutation.isPending}
                >
                  {bulkEnrollMutation.isPending ? (
                    <Loader2 className="mr-1.5 h-3.5 w-3.5 animate-spin" />
                  ) : (
                    <UserPlus className="mr-1.5 h-3.5 w-3.5" />
                  )}
                  {t('caminhamosJuntos.bulkEnrollBtn', { count: selectedNotEnrolledIds.length })}
                </Button>
              )}
              {canCreate && selectedEnrolledIds.length > 0 && (
                <Button
                  size="sm"
                  variant="destructive"
                  disabled={bulkRemoveMutation.isPending}
                  onClick={() => {
                    if (
                      window.confirm(
                        `Tem a certeza que deseja eliminar/remover ${selectedEnrolledIds.length} colaborador(es) do Bónus Caminhamos Juntos (${year})?`,
                      )
                    ) {
                      bulkRemoveMutation.mutate(selectedEnrolledIds)
                    }
                  }}
                >
                  {bulkRemoveMutation.isPending ? (
                    <Loader2 className="mr-1.5 h-3.5 w-3.5 animate-spin" />
                  ) : (
                    <Trash2 className="mr-1.5 h-3.5 w-3.5" />
                  )}
                  {t('caminhamosJuntos.bulkRemoveBtn', { count: selectedEnrolledIds.length })}
                </Button>
              )}
              <Button size="sm" variant="ghost" onClick={() => setSelectedIds([])}>
                {t('caminhamosJuntos.clearSelection')}
              </Button>
            </div>
          </CardContent>
        </Card>
      )}

      {overviewQuery.isLoading ? (
        <LoadingState />
      ) : overviewQuery.isError ? (
        <ErrorState message="Erro ao carregar dados do Prémio Caminhamos Juntos." onRetry={() => overviewQuery.refetch()} />
      ) : rows.length === 0 ? (
        <EmptyState
          icon={<Award className="h-8 w-8 text-muted-foreground" />}
          title="Nenhum funcionário adicionado ao Bónus Caminhamos Juntos"
          description="Nem todos os colaboradores participam neste bónus. Clique em 'Adicionar Funcionário' para incluir quem faz parte."
        />
      ) : (
        <Card>
          <CardContent className="p-0 overflow-x-auto">
            <table className="w-full text-sm">
              <thead className="border-b bg-muted/40 text-left text-xs uppercase text-muted-foreground">
                <tr>
                  <th className="w-10 px-3 py-3">
                    <Checkbox
                      checked={allSelected}
                      onCheckedChange={toggleAll}
                      aria-label="Selecionar todos"
                    />
                  </th>
                  <th className="px-3 py-3">{t('caminhamosJuntos.col.employee')}</th>
                  <th className="px-3 py-3">{t('caminhamosJuntos.col.entryDate')}</th>
                  <th className="px-3 py-3 text-right">{t('caminhamosJuntos.col.monthlyBase')}</th>
                  <th className="px-3 py-3 text-center">{t('caminhamosJuntos.col.positionFactor')}</th>
                  <th className="px-3 py-3 text-center">{t('caminhamosJuntos.col.scores')}</th>
                  <th className="px-3 py-3 text-right">{t('caminhamosJuntos.col.annualBonus')}</th>
                  <th className="px-3 py-3">{t('caminhamosJuntos.col.stage')}</th>
                  {canCreate && <th className="px-3 py-3 text-right">{t('caminhamosJuntos.col.actions')}</th>}
                </tr>
              </thead>
              <tbody>
                {rows.map((row) => {
                  const b = row.annual_bonus
                  const statusMeta = b ? STAGE_BADGES[b.status] : null
                  const annualVal = b ? b.calculated_amount : row.projected_annual_amount
                  const a1 = b ? b.a1_score : row.a1_score
                  const a2 = b ? b.a2_score : row.a2_score
                  const bScore = b ? b.b_score : row.b_score
                  const effectiveEntryDate = row.entry_date ?? row.hired_at ?? ''
                  const isEditingEntry = editingEntryEmpId === row.employee_id

                  return (
                    <tr
                      key={row.employee_id}
                      className={`border-b last:border-0 ${selectedIds.includes(row.employee_id) ? 'bg-primary/[0.04]' : (!row.is_enrolled ? 'bg-muted/15' : '')}`}
                    >
                      <td className="px-3 py-2.5">
                        <Checkbox
                          checked={selectedIds.includes(row.employee_id)}
                          onCheckedChange={() => toggleOne(row.employee_id)}
                          aria-label={`Selecionar ${row.full_name}`}
                        />
                      </td>
                      <td className="px-3 py-2.5">
                        <div className="flex items-center gap-1.5">
                          <span className="font-medium">{row.full_name}</span>
                          {row.is_enrolled ? (
                            <Badge variant="success" className="text-[10px] px-1.5 py-0">{t('caminhamosJuntos.badgeEnrolled')}</Badge>
                          ) : (
                            <Badge variant="outline" className="text-[10px] px-1.5 py-0 text-muted-foreground">{t('caminhamosJuntos.badgeNotEnrolled')}</Badge>
                          )}
                        </div>
                        <div className="text-xs text-muted-foreground">
                          {row.employee_code} {row.position ? `· ${row.position}` : ''}{row.department ? ` · ${row.department}` : ''}
                        </div>
                      </td>
                      <td className="px-3 py-2.5 text-xs whitespace-nowrap">
                        {isEditingEntry ? (
                          <div className="flex items-center gap-1">
                            <Input
                              type="date"
                              value={editingEntryDate}
                              onChange={(e) => setEditingEntryDate(e.target.value)}
                              className="h-7 w-[138px] px-1.5 text-xs"
                            />
                            <Button
                              size="icon-sm"
                              className="h-7 w-7"
                              disabled={!editingEntryDate || updateEntryDateMutation.isPending}
                              onClick={() => updateEntryDateMutation.mutate({ empId: row.employee_id, entryDate: editingEntryDate })}
                              title="Guardar data de entrada"
                            >
                              {updateEntryDateMutation.isPending ? <Loader2 className="h-3.5 w-3.5 animate-spin" /> : <Check className="h-3.5 w-3.5" />}
                            </Button>
                            <Button
                              size="icon-sm"
                              variant="ghost"
                              className="h-7 w-7"
                              onClick={() => { setEditingEntryEmpId(null); setEditingEntryDate('') }}
                              title="Cancelar"
                            >
                              <X className="h-3.5 w-3.5" />
                            </Button>
                          </div>
                        ) : (
                          <div className="flex items-center gap-1.5">
                            <span className="font-medium tabular-nums">{fmtEntryDate(effectiveEntryDate)}</span>
                            {canCreate && (
                              <Button
                                size="icon-sm"
                                variant="ghost"
                                className="h-6 w-6 text-muted-foreground hover:text-foreground"
                                title="Editar data/ano de entrada"
                                onClick={() => {
                                  setEditingEntryEmpId(row.employee_id)
                                  setEditingEntryDate(effectiveEntryDate || `${year}-01-01`)
                                }}
                              >
                                <Pencil className="h-3 w-3" />
                              </Button>
                            )}
                          </div>
                        )}
                      </td>
                      <td className="px-3 py-2.5 text-right tabular-nums">
                        {fmtMoney(row.seniority_base_amount)}
                      </td>
                      <td className="px-3 py-2.5 text-center tabular-nums">
                        {row.position_factor.toFixed(2)}
                      </td>
                      <td className="px-3 py-2.5 text-center text-xs tabular-nums">
                        <div>{a1.toFixed(2)} × {a2.toFixed(2)} × {bScore.toFixed(2)}</div>
                        <div className="text-muted-foreground">= {(a1 * a2 * bScore).toFixed(4)}</div>
                      </td>
                      <td className="px-3 py-2.5 text-right font-semibold tabular-nums">
                        {fmtMoney(annualVal)}
                      </td>
                      <td className="px-3 py-2.5">
                        {!row.is_enrolled ? (
                          <span className="text-xs text-muted-foreground">{t('caminhamosJuntos.stagePendingEnroll')}</span>
                        ) : statusMeta ? (
                          <div className="space-y-1">
                            <Badge variant={statusMeta.variant}>
                              {t(`caminhamosJuntos.stages.${b!.status}`, { defaultValue: statusMeta.label })}
                            </Badge>
                            {b?.signature_request && (
                              <div className="text-[11px] text-muted-foreground">
                                {t('caminhamosJuntos.signature')}: {b.signature_request.status === 'signed' ? t('caminhamosJuntos.signed') : t('workdaySwaps.statuses.pending')}
                              </div>
                            )}
                          </div>
                        ) : (
                          <span className="text-xs text-muted-foreground">{t('caminhamosJuntos.stageProjection')}</span>
                        )}
                      </td>
                      {canCreate && (
                        <td className="px-3 py-2.5 text-right space-x-1 whitespace-nowrap">
                          {!row.is_enrolled ? (
                            <Button
                              size="sm"
                              disabled={enrollMutation.isPending && enrollingId === row.employee_id}
                              onClick={() => enrollMutation.mutate(row.employee_id)}
                            >
                              {enrollMutation.isPending && enrollingId === row.employee_id ? (
                                <Loader2 className="mr-1 h-3.5 w-3.5 animate-spin" />
                              ) : (
                                <UserPlus className="mr-1 h-3.5 w-3.5" />
                              )}
                              {t('caminhamosJuntos.addToBonus')}
                            </Button>
                          ) : (
                            <>
                          <Button
                            size="sm"
                            variant="outline"
                            title={t('caminhamosJuntos.termPdf')}
                            onClick={() =>
                              void api.downloadFile(
                                `performance/caminhamos-juntos/enroll/${row.employee_id}/pdf?year=${year}`,
                                `termo-caminhamos-juntos-${row.employee_code || row.employee_id}-${year}.pdf`
                              )
                            }
                          >
                            <FileDown className="mr-1 h-3.5 w-3.5" />
                            {t('caminhamosJuntos.termPdf')}
                          </Button>
                          <Button
                            size="sm"
                            variant="outline"
                            disabled={uploadEnrollmentDoc.isPending && uploadTargetEmpId === row.employee_id}
                            title={t('caminhamosJuntos.uploadSigned')}
                            onClick={() => {
                              setUploadTargetEmpId(row.employee_id)
                              const input = document.getElementById(`cj-upload-${row.employee_id}`) as HTMLInputElement | null
                              input?.click()
                            }}
                          >
                            <Upload className="mr-1 h-3.5 w-3.5" />
                            {row.has_enrollment_document ? t('caminhamosJuntos.replaceSigned') : t('caminhamosJuntos.uploadSigned')}
                          </Button>
                          <input
                            id={`cj-upload-${row.employee_id}`}
                            type="file"
                            accept=".pdf,.jpg,.jpeg,.png,.webp"
                            className="hidden"
                            onChange={(e) => {
                              const file = e.target.files?.[0]
                              e.target.value = ''
                              if (file) {
                                uploadEnrollmentDoc.mutate({ empId: row.employee_id, file })
                              }
                            }}
                          />
                          {row.has_enrollment_document && (
                            <Button
                              size="sm"
                              variant="secondary"
                              className="text-emerald-700"
                              title="Baixar Termo assinado"
                              onClick={() =>
                                void api.downloadFile(
                                  `performance/caminhamos-juntos/enroll/${row.employee_id}/signed-document`,
                                  row.enrollment_document_name || `termo-assinado-${row.employee_id}.pdf`
                                )
                              }
                            >
                              <CheckCircle2 className="mr-1 h-3.5 w-3.5" />
                              Assinado
                            </Button>
                          )}
                          <Button
                            size="sm"
                            variant="ghost"
                            className="text-muted-foreground hover:text-destructive"
                            title="Eliminar / Remover do Bónus Caminhamos Juntos"
                            disabled={unenrollMutation.isPending}
                            onClick={() => {
                              if (window.confirm(`Remover ${row.full_name} do Bónus Caminhamos Juntos (${year})?`)) {
                                unenrollMutation.mutate(row.employee_id)
                              }
                            }}
                          >
                            <Trash2 className="h-3.5 w-3.5" />
                          </Button>
                          {row.is_eligible && !b && (
                            <Button size="sm" variant="outline" onClick={() => preEvalMutation.mutate([row.employee_id])}>
                              Pré-avaliar
                            </Button>
                          )}
                          {b && (b.status === 'pre_evaluated' || b.status === 'director_reviewed') && (
                            <Button
                              size="sm"
                              variant="outline"
                              onClick={() => {
                                setDgTarget(row)
                                setCompanyEff(String(b.company_efficiency_factor ?? 1))
                                setEmployeeAnnual(String(b.employee_annual_factor ?? 1))
                                setDgNotes('')
                              }}
                            >
                              <UserCheck className="mr-1 h-3.5 w-3.5" /> 2. Avaliar DG
                            </Button>
                          )}
                          {b?.status === 'director_reviewed' && (
                            <Button size="sm" onClick={() => publishMutation.mutate(b.id)}>
                              <CheckCircle2 className="mr-1 h-3.5 w-3.5" /> 3. Aprovar
                            </Button>
                          )}
                          {b?.status === 'observation' && (
                            <>
                              {(!b.signature_request || b.signature_request.status !== 'signed') && (
                                <Button size="sm" variant="outline" onClick={() => sigMutation.mutate(b.id)}>
                                  <FileSignature className="mr-1 h-3.5 w-3.5" /> Assinatura
                                </Button>
                              )}
                              <Button
                                size="sm"
                                onClick={() => {
                                  setPayTarget(row)
                                  setPaymentMethod('bank_transfer')
                                  setSkipSigCheck(false)
                                }}
                              >
                                <CreditCard className="mr-1 h-3.5 w-3.5" /> 5. Pagar
                              </Button>
                              <Button size="sm" variant="destructive" onClick={() => setRevokeTarget(row)}>
                                <Ban className="mr-1 h-3.5 w-3.5" /> Revogar
                              </Button>
                            </>
                          )}
                            </>
                          )}
                        </td>
                      )}
                    </tr>
                  )
                })}
              </tbody>
            </table>
          </CardContent>
        </Card>
      )}

      {/* DG Review Dialog */}
      <Dialog open={Boolean(dgTarget)} onOpenChange={(o) => !o && setDgTarget(null)}>
        <DialogContent>
          <DialogHeader>
            <DialogTitle>2. Reavaliação do Diretor-Geral (Fator B)</DialogTitle>
            <DialogDescription>{dgTarget?.full_name}</DialogDescription>
          </DialogHeader>
          <div className="space-y-3">
            <div className="grid grid-cols-2 gap-3">
              <div className="space-y-1.5">
                <Label>Eficiência da Empresa (0–1)</Label>
                <Input type="number" step="0.05" min={0} max={1} value={companyEff} onChange={(e) => setCompanyEff(e.target.value)} />
              </div>
              <div className="space-y-1.5">
                <Label>Desempenho Anual Colaborador (0–1)</Label>
                <Input type="number" step="0.05" min={0} max={1} value={employeeAnnual} onChange={(e) => setEmployeeAnnual(e.target.value)} />
              </div>
            </div>
            <div className="rounded-md bg-muted/40 p-2 text-xs">
              Fator B resultante: <strong>{(Number(companyEff || 0) * Number(employeeAnnual || 0)).toFixed(4)}</strong>
            </div>
            <div className="space-y-1.5">
              <Label>Notas</Label>
              <Input value={dgNotes} onChange={(e) => setDgNotes(e.target.value)} />
            </div>
          </div>
          <DialogFooter>
            <Button variant="outline" onClick={() => setDgTarget(null)}>Cancelar</Button>
            <Button onClick={() => dgMutation.mutate()} disabled={dgMutation.isPending}>Guardar Fator B</Button>
          </DialogFooter>
        </DialogContent>
      </Dialog>

      {/* Revoke Dialog */}
      <Dialog open={Boolean(revokeTarget)} onOpenChange={(o) => !o && setRevokeTarget(null)}>
        <DialogContent>
          <DialogHeader>
            <DialogTitle>Revogar Prémio em Observação</DialogTitle>
            <DialogDescription>{revokeTarget?.full_name}</DialogDescription>
          </DialogHeader>
          <div className="space-y-1.5">
            <Label>Motivo da Revogação (infração grave / prejuízo)</Label>
            <Input value={revokeReason} onChange={(e) => setRevokeReason(e.target.value)} placeholder="Descreva o motivo..." />
          </div>
          <DialogFooter>
            <Button variant="outline" onClick={() => setRevokeTarget(null)}>Cancelar</Button>
            <Button variant="destructive" onClick={() => revokeMutation.mutate()} disabled={revokeReason.trim().length < 3 || revokeMutation.isPending}>
              Confirmar Revogação
            </Button>
          </DialogFooter>
        </DialogContent>
      </Dialog>

      {/* Pay Dialog */}
      <Dialog open={Boolean(payTarget)} onOpenChange={(o) => !o && setPayTarget(null)}>
        <DialogContent>
          <DialogHeader>
            <DialogTitle>5. Efetuar Pagamento (24 de Dezembro)</DialogTitle>
            <DialogDescription>
              {payTarget?.full_name} — {payTarget?.annual_bonus ? fmtMoney(payTarget.annual_bonus.calculated_amount) : ''} Kz (tributável em IRT)
            </DialogDescription>
          </DialogHeader>
          <div className="space-y-3">
            <div className="space-y-1.5">
              <Label>Forma de Pagamento</Label>
              <Select value={paymentMethod} onValueChange={(v) => setPaymentMethod(v as 'bank_transfer' | 'cash')}>
                <SelectTrigger><SelectValue /></SelectTrigger>
                <SelectContent>
                  <SelectItem value="bank_transfer">Transferência Bancária (Conta Salarial)</SelectItem>
                  <SelectItem value="cash">Numerário</SelectItem>
                </SelectContent>
              </Select>
            </div>
            {payTarget?.annual_bonus?.signature_request?.status !== 'signed' && (
              <label className="flex items-center gap-2 text-xs text-amber-700 cursor-pointer">
                <input type="checkbox" checked={skipSigCheck} onChange={(e) => setSkipSigCheck(e.target.checked)} />
                Dispensar verificação de assinatura digital (assinatura física em arquivo)
              </label>
            )}
          </div>
          <DialogFooter>
            <Button variant="outline" onClick={() => setPayTarget(null)}>Cancelar</Button>
            <Button onClick={() => payMutation.mutate()} disabled={payMutation.isPending}>Confirmar Pagamento</Button>
          </DialogFooter>
        </DialogContent>
      </Dialog>

      <Dialog open={configOpen} onOpenChange={setConfigOpen}>
        <DialogContent className="sm:max-w-3xl max-h-[90vh] overflow-y-auto">
          <DialogHeader>
            <DialogTitle>{t('caminhamosJuntos.config.title', { year })}</DialogTitle>
            <DialogDescription>{t('caminhamosJuntos.config.description')}</DialogDescription>
          </DialogHeader>
          <div className="space-y-4 text-xs">
            <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
              <div className="space-y-1 sm:col-span-2">
                <Label className="text-xs">{t('caminhamosJuntos.config.name')}</Label>
                <Input value={regForm.name} onChange={(e) => setRegForm((p) => ({ ...p, name: e.target.value }))} />
              </div>
              <div className="space-y-1">
                <Label className="text-xs">{t('caminhamosJuntos.config.seniorityStart')}</Label>
                <Input type="date" value={regForm.seniority_start_date} onChange={(e) => setRegForm((p) => ({ ...p, seniority_start_date: e.target.value }))} />
              </div>
              <div className="space-y-1">
                <Label className="text-xs">{t('caminhamosJuntos.config.paymentDate')}</Label>
                <Input value={regForm.payment_mmdd} onChange={(e) => setRegForm((p) => ({ ...p, payment_mmdd: e.target.value }))} placeholder="12-24" />
              </div>
            </div>

            <div className="space-y-1.5">
              <Label className="text-xs font-semibold">{t('caminhamosJuntos.config.tiersTitle')}</Label>
              <div className="grid grid-cols-2 sm:grid-cols-5 gap-2">
                {Array.from({ length: 10 }, (_, idx) => String(idx + 1)).map((yr) => (
                  <div key={yr} className="space-y-1">
                    <Label className="text-[11px] text-muted-foreground">{yr === '10' ? '10+ anos' : `${yr} ano(s)`}</Label>
                    <Input
                      type="number"
                      min="0"
                      value={regForm.tiers[yr] ?? '0'}
                      onChange={(e) =>
                        setRegForm((p) => ({ ...p, tiers: { ...p.tiers, [yr]: e.target.value } }))
                      }
                      className="h-8 text-xs"
                    />
                  </div>
                ))}
              </div>
            </div>

            <div className="space-y-1.5">
              <Label className="text-xs font-semibold">Fatores de Cargo</Label>
              <div className="grid grid-cols-2 sm:grid-cols-5 gap-2">
                {(
                  [
                    ['manager', 'Gerente'],
                    ['department_head', 'Chefe Depto'],
                    ['team_lead', 'Encarregado'],
                    ['other', 'Outros'],
                    ['support_staff', 'Apoio'],
                  ] as const
                ).map(([key, label]) => (
                  <div key={key} className="space-y-1">
                    <Label className="text-[11px] text-muted-foreground">{label}</Label>
                    <Input
                      type="number"
                      step="0.05"
                      min="0"
                      max="2"
                      value={regForm.position_factors[key]}
                      onChange={(e) =>
                        setRegForm((p) => ({
                          ...p,
                          position_factors: { ...p.position_factors, [key]: e.target.value },
                        }))
                      }
                      className="h-8 text-xs"
                    />
                  </div>
                ))}
              </div>
            </div>

            <div className="grid gap-3 sm:grid-cols-2">
              <div className="space-y-1.5 rounded-md border p-3">
                <Label className="text-xs font-semibold">Pesos Mensais (%)</Label>
                <div className="grid grid-cols-2 gap-2">
                  {(
                    [
                      ['attendance', 'Assiduidade'],
                      ['results', 'Resultados'],
                      ['quality', 'Qualidade'],
                      ['attitude', 'Atitude'],
                    ] as const
                  ).map(([key, label]) => (
                    <div key={key} className="space-y-1">
                      <Label className="text-[11px] text-muted-foreground">{label}</Label>
                      <Input
                        type="number"
                        min="0"
                        max="100"
                        value={regForm.monthly_weights[key]}
                        onChange={(e) =>
                          setRegForm((p) => ({
                            ...p,
                            monthly_weights: { ...p.monthly_weights, [key]: e.target.value },
                          }))
                        }
                        className="h-8 text-xs"
                      />
                    </div>
                  ))}
                </div>
              </div>

              <div className="space-y-1.5 rounded-md border p-3">
                <Label className="text-xs font-semibold">Avaliadores (%) & Limiares de Nível</Label>
                <div className="grid grid-cols-2 gap-2">
                  <div className="space-y-1">
                    <Label className="text-[11px] text-muted-foreground">Chefe / Sup (%)</Label>
                    <Input
                      type="number"
                      min="0"
                      max="100"
                      value={regForm.evaluator_weights.supervisor}
                      onChange={(e) =>
                        setRegForm((p) => ({
                          ...p,
                          evaluator_weights: { ...p.evaluator_weights, supervisor: e.target.value },
                        }))
                      }
                      className="h-8 text-xs"
                    />
                  </div>
                  <div className="space-y-1">
                    <Label className="text-[11px] text-muted-foreground">Gerente (%)</Label>
                    <Input
                      type="number"
                      min="0"
                      max="100"
                      value={regForm.evaluator_weights.manager}
                      onChange={(e) =>
                        setRegForm((p) => ({
                          ...p,
                          evaluator_weights: { ...p.evaluator_weights, manager: e.target.value },
                        }))
                      }
                      className="h-8 text-xs"
                    />
                  </div>
                  <div className="space-y-1">
                    <Label className="text-[11px] text-muted-foreground">Nível A (≥ %)</Label>
                    <Input
                      type="number"
                      min="0"
                      max="100"
                      value={regForm.grade_thresholds.A}
                      onChange={(e) =>
                        setRegForm((p) => ({
                          ...p,
                          grade_thresholds: { ...p.grade_thresholds, A: e.target.value },
                        }))
                      }
                      className="h-8 text-xs"
                    />
                  </div>
                  <div className="space-y-1">
                    <Label className="text-[11px] text-muted-foreground">Nível B (≥ %)</Label>
                    <Input
                      type="number"
                      min="0"
                      max="100"
                      value={regForm.grade_thresholds.B}
                      onChange={(e) =>
                        setRegForm((p) => ({
                          ...p,
                          grade_thresholds: { ...p.grade_thresholds, B: e.target.value },
                        }))
                      }
                      className="h-8 text-xs"
                    />
                  </div>
                </div>
              </div>
            </div>
          </div>
          <DialogFooter className="flex flex-wrap items-center justify-between gap-2">
            <Button type="button" variant="ghost" size="sm" onClick={resetToSystemFallback}>
              {t('caminhamosJuntos.config.resetFallback')}
            </Button>
            <div className="flex items-center gap-2">
              <Button variant="outline" onClick={() => setConfigOpen(false)}>{t('common.cancel')}</Button>
              <Button onClick={() => saveRegMutation.mutate()} disabled={saveRegMutation.isPending}>
                {saveRegMutation.isPending && <Loader2 className="mr-2 h-4 w-4 animate-spin" />}
                {t('caminhamosJuntos.config.save')}
              </Button>
            </div>
          </DialogFooter>
        </DialogContent>
      </Dialog>

      <Dialog open={enrollOpen} onOpenChange={setEnrollOpen}>
        <DialogContent className="sm:max-w-md">
          <DialogHeader>
            <DialogTitle>Adicionar Funcionário ao Bónus Caminhamos Juntos</DialogTitle>
            <DialogDescription>
              Selecione o colaborador que deve participar neste programa de bónus anual.
            </DialogDescription>
          </DialogHeader>
          <div className="space-y-3 py-2">
            <div className="space-y-1.5">
              <Label>Funcionário *</Label>
              <EmployeeCombobox
                value={enrollEmployeeId}
                onChange={setEnrollEmployeeId}
                placeholder="Pesquisar funcionário..."
              />
            </div>
          </div>
          <DialogFooter>
            <Button variant="outline" onClick={() => setEnrollOpen(false)}>Cancelar</Button>
            <Button
              disabled={!enrollEmployeeId || enrollMutation.isPending}
              onClick={() => enrollMutation.mutate(Number(enrollEmployeeId))}
            >
              {enrollMutation.isPending && <Loader2 className="mr-2 h-4 w-4 animate-spin" />}
              Adicionar ao Programa
            </Button>
          </DialogFooter>
        </DialogContent>
      </Dialog>
    </div>
  )
}
