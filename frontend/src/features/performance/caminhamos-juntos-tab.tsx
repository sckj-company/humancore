import { useState } from 'react'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import {
  Award,
  Ban,
  CheckCircle2,
  CreditCard,
  FileDown,
  FileSignature,
  Loader2,
  Send,
  Settings2,
  Upload,
  UserCheck,
  UserPlus,
  UserMinus,
} from 'lucide-react'
import { toast } from 'sonner'
import { api, getApiErrorMessage } from '@/lib/api'
import { useAuthStore, hasPermission } from '@/stores/auth-store'
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card'
import { Button } from '@/components/ui/button'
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

export function CaminhamosJuntosTab({ year, search, embeddedEmployeeId }: { year: number; search: string; embeddedEmployeeId?: number }) {
  const qc = useQueryClient()
  const user = useAuthStore((s) => s.user)
  const canCreate = hasPermission(user, 'create_performance')

  const [showRegulation, setShowRegulation] = useState(false)
  const [enrollOpen, setEnrollOpen] = useState(false)
  const [enrollEmployeeId, setEnrollEmployeeId] = useState('')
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
    mutationFn: (empId: number) =>
      api.post('performance/caminhamos-juntos/enroll', { employee_ids: [empId] }),
    onSuccess: () => {
      toast.success('Funcionário adicionado ao Bónus Caminhamos Juntos.')
      setEnrollOpen(false)
      setEnrollEmployeeId('')
      invalidateAll()
    },
    onError: (e) => toast.error(getApiErrorMessage(e, 'Erro ao adicionar funcionário.')),
  })

  const unenrollMutation = useMutation({
    mutationFn: (empId: number) =>
      api.delete(`performance/caminhamos-juntos/enroll/${empId}`),
    onSuccess: () => {
      toast.success('Funcionário removido do Bónus Caminhamos Juntos.')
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

  const allRows = overviewQuery.data?.employees ?? []
  const rows = embeddedEmployeeId
    ? allRows.filter((r) => r.employee_id === embeddedEmployeeId)
    : allRows
  const regulation = overviewQuery.data?.regulation

  return (
    <div className="space-y-4">
      <Card>
        <CardContent className="flex flex-wrap items-center justify-between gap-3 pt-6">
          <div className="space-y-1">
            <div className="flex items-center gap-2 text-sm font-semibold">
              <Award className="h-4 w-4 text-primary" />
              <span>Prémio Caminhamos Juntos (并肩前行奖) — Exercício {year}</span>
              {regulation?.published_at && <Badge variant="success">Regulamento Publicado</Badge>}
            </div>
            <p className="text-xs text-muted-foreground">
              Fórmula: Base do Escalão (desde 2023-01-01) × Fator de Cargo × (A1 × A2 × B) × 12 · Pagamento: 24/12/{year + 1}
            </p>
          </div>
          <div className="flex flex-wrap gap-2">
            <Button variant="outline" size="sm" onClick={() => setShowRegulation((v) => !v)}>
              <Settings2 className="mr-1.5 h-4 w-4" />
              {showRegulation ? 'Ocultar Regulamento' : 'Ver Regulamento'}
            </Button>
            {canCreate && (
              <>
                <Button size="sm" variant="outline" onClick={() => setEnrollOpen(true)}>
                  <UserPlus className="mr-1.5 h-4 w-4" />
                  Adicionar Funcionário
                </Button>
                <Button
                  size="sm"
                  onClick={() => preEvalMutation.mutate(embeddedEmployeeId ? [embeddedEmployeeId] : undefined)}
                  disabled={preEvalMutation.isPending || rows.filter((r) => r.is_eligible).length === 0}
                >
                  {preEvalMutation.isPending && <Loader2 className="mr-1.5 h-4 w-4 animate-spin" />}
                  <Send className="mr-1.5 h-4 w-4" />
                  {embeddedEmployeeId ? '1. Pré-avaliar Funcionário' : '1. Pré-avaliar Elegíveis (Lote)'}
                </Button>
              </>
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
                  <th className="px-3 py-3">Colaborador</th>
                  <th className="px-3 py-3">Antiguidade</th>
                  <th className="px-3 py-3 text-right">Base Mensal</th>
                  <th className="px-3 py-3 text-center">Fator Cargo</th>
                  <th className="px-3 py-3 text-center">A1 / A2 / B</th>
                  <th className="px-3 py-3 text-right">Prémio Anual</th>
                  <th className="px-3 py-3">Etapa</th>
                  {canCreate && <th className="px-3 py-3 text-right">Ações</th>}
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

                  return (
                    <tr key={row.employee_id} className="border-b last:border-0">
                      <td className="px-3 py-2.5">
                        <div className="font-medium">{row.full_name}</div>
                        <div className="text-xs text-muted-foreground">
                          {row.employee_code} {row.position ? `· ${row.position}` : ''}
                        </div>
                      </td>
                      <td className="px-3 py-2.5 text-xs">
                        {row.is_eligible ? (
                          <Badge variant="outline">{row.seniority_years} ano(s)</Badge>
                        ) : (
                          <Badge variant="destructive" title={row.ineligibility_reason ?? ''}>
                            Inelegível (&lt; 1 ano)
                          </Badge>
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
                        {statusMeta ? (
                          <div className="space-y-1">
                            <Badge variant={statusMeta.variant}>{statusMeta.label}</Badge>
                            {b?.signature_request && (
                              <div className="text-[11px] text-muted-foreground">
                                Assinatura: {b.signature_request.status === 'signed' ? 'Assinada' : 'Pendente'}
                              </div>
                            )}
                          </div>
                        ) : (
                          <span className="text-xs text-muted-foreground">Projeção</span>
                        )}
                      </td>
                      {canCreate && (
                        <td className="px-3 py-2.5 text-right space-x-1 whitespace-nowrap">
                          <Button
                            size="sm"
                            variant="outline"
                            title="Baixar Termo de Adesão (PDF para assinatura)"
                            onClick={() =>
                              void api.downloadFile(
                                `performance/caminhamos-juntos/enroll/${row.employee_id}/pdf?year=${year}`,
                                `termo-caminhamos-juntos-${row.employee_code || row.employee_id}-${year}.pdf`
                              )
                            }
                          >
                            <FileDown className="mr-1 h-3.5 w-3.5" />
                            Termo PDF
                          </Button>
                          <Button
                            size="sm"
                            variant="outline"
                            disabled={uploadEnrollmentDoc.isPending && uploadTargetEmpId === row.employee_id}
                            title="Carregar Termo de Adesão assinado"
                            onClick={() => {
                              setUploadTargetEmpId(row.employee_id)
                              const input = document.getElementById(`cj-upload-${row.employee_id}`) as HTMLInputElement | null
                              input?.click()
                            }}
                          >
                            <Upload className="mr-1 h-3.5 w-3.5" />
                            {(row as unknown as { has_enrollment_document?: boolean }).has_enrollment_document ? 'Substituir Assinado' : 'Enviar Assinado'}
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
                          {(row as unknown as { has_enrollment_document?: boolean }).has_enrollment_document && (
                            <Button
                              size="sm"
                              variant="secondary"
                              className="text-emerald-700"
                              title="Baixar Termo assinado"
                              onClick={() =>
                                void api.downloadFile(
                                  `performance/caminhamos-juntos/enroll/${row.employee_id}/signed-document`,
                                  (row as unknown as { enrollment_document_name?: string | null }).enrollment_document_name || `termo-assinado-${row.employee_id}.pdf`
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
                            title="Remover do Bónus Caminhamos Juntos"
                            disabled={unenrollMutation.isPending}
                            onClick={() => unenrollMutation.mutate(row.employee_id)}
                          >
                            <UserMinus className="h-3.5 w-3.5" />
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
