import { useState } from 'react'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { ArrowRight, History, Loader2, RotateCcw, User } from 'lucide-react'
import { toast } from 'sonner'
import { api, getApiErrorMessage } from '@/lib/api'
import { Badge } from '@/components/ui/badge'
import { Button } from '@/components/ui/button'
import {
  Dialog,
  DialogContent,
  DialogDescription,
  DialogFooter,
  DialogHeader,
  DialogTitle,
} from '@/components/ui/dialog'
import { Input } from '@/components/ui/input'
import { Label } from '@/components/ui/label'
import { ErrorState, LoadingState } from '@/components/shared/page-header'
import type { ContractVersion, ContractVersionsResponse } from '@/types'

const FIELD_LABELS: Record<string, string> = {
  contract_type: 'Tipo de Contrato',
  position_id: 'Cargo',
  department_id: 'Departamento',
  manager_id: 'Gestor Direto',
  base_salary: 'Salário Base',
  annual_bonus_target: 'Bónus Anual',
  salary_frequency: 'Frequência Salarial',
  work_hours_per_week: 'Horas / Semana',
  start_date: 'Data de Início',
  end_date: 'Data de Fim',
  signed_at: 'Data de Assinatura',
  notes: 'Observações',
  is_active: 'Estado Ativo',
  is_homologated: 'Homologado',
  homologated_at: 'Data de Homologação',
  document_path: 'Documento do Contrato',
  homologation_document_path: 'Comprovativo de Homologação',
}

const CONTRACT_TYPE_LABELS: Record<string, string> = {
  permanent: 'Efetivo / Indeterminado',
  fixed_term: 'Prazo Determinado',
  temporary: 'Temporário',
  probation: 'Experiência',
  internship: 'Estágio',
  outsourced: 'Terceirizado',
}

const FREQUENCY_LABELS: Record<string, string> = {
  monthly: 'Mensal',
  biweekly: 'Quinzenal',
  weekly: 'Semanal',
  hourly: 'Horário',
}

const ACTION_CONFIG: Record<string, { label: string; className: string }> = {
  created: { label: 'Criado', className: 'bg-sky-500/10 text-sky-700 dark:text-sky-400' },
  updated: { label: 'Atualizado', className: 'bg-amber-500/10 text-amber-700 dark:text-amber-400' },
  restored: { label: 'Restaurado', className: 'bg-emerald-500/10 text-emerald-700 dark:text-emerald-400' },
}

function formatFieldValue(field: string, value: unknown): string {
  if (value === null || value === undefined || value === '') return '—'
  if (field === 'contract_type') return CONTRACT_TYPE_LABELS[String(value)] ?? String(value)
  if (field === 'salary_frequency') return FREQUENCY_LABELS[String(value)] ?? String(value)
  if (field === 'is_active' || field === 'is_homologated') return value ? 'Sim' : 'Não'
  if (field === 'base_salary' || field === 'annual_bonus_target') {
    const num = Number(value)
    return Number.isFinite(num)
      ? num.toLocaleString('pt-AO', { minimumFractionDigits: 2, maximumFractionDigits: 2 })
      : String(value)
  }
  return String(value)
}

function formatDateTime(iso?: string | null): string {
  if (!iso) return '—'
  const date = new Date(iso)
  if (Number.isNaN(date.getTime())) return iso
  return date.toLocaleString('pt-PT', {
    day: '2-digit',
    month: '2-digit',
    year: 'numeric',
    hour: '2-digit',
    minute: '2-digit',
  })
}

export function ContractHistoryDialog({
  contractId,
  employeeId,
  employeeName,
  open,
  canManage = true,
  onOpenChange,
}: {
  contractId: number | null
  employeeId?: number
  employeeName?: string
  open: boolean
  canManage?: boolean
  onOpenChange: (open: boolean) => void
}) {
  const qc = useQueryClient()
  const [restoreTarget, setRestoreTarget] = useState<ContractVersion | null>(null)
  const [restoreReason, setRestoreReason] = useState('')

  const query = useQuery({
    queryKey: ['contract-versions', contractId],
    queryFn: () => api.get<ContractVersionsResponse>(`contracts/${contractId}/versions`),
    enabled: open && contractId !== null,
  })

  const restoreMutation = useMutation({
    mutationFn: () => {
      if (!contractId || !restoreTarget) throw new Error('Versão não selecionada.')
      const trimmed = restoreReason.trim()
      return api.post(`contracts/${contractId}/versions/${restoreTarget.id}/restore`, {
        reason: trimmed.length >= 3 ? trimmed : undefined,
      })
    },
    onSuccess: () => {
      toast.success(`Contrato restaurado para a versão v${restoreTarget?.version_number}.`)
      setRestoreTarget(null)
      setRestoreReason('')
      qc.invalidateQueries({ queryKey: ['contract-versions', contractId] })
      qc.invalidateQueries({ queryKey: ['contracts-global'] })
      qc.invalidateQueries({ queryKey: ['employee-contracts'] })
      qc.invalidateQueries({ queryKey: ['employees'] })
      if (employeeId) {
        qc.invalidateQueries({ queryKey: ['employees', String(employeeId)] })
        qc.invalidateQueries({ queryKey: ['employee-payroll-settings', employeeId] })
      }
      qc.invalidateQueries({ queryKey: ['payroll-period-validations'] })
      qc.invalidateQueries({ queryKey: ['payroll-period'] })
      qc.invalidateQueries({ queryKey: ['hr-dashboard'] })
    },
    onError: (err) => toast.error(getApiErrorMessage(err, 'Erro ao restaurar versão do contrato.')),
  })

  const currentVersion = query.data?.current_version ?? 1
  const versions = query.data?.versions ?? []

  return (
    <Dialog
      open={open}
      onOpenChange={(next) => {
        if (!next) {
          setRestoreTarget(null)
          setRestoreReason('')
        }
        onOpenChange(next)
      }}
    >
      <DialogContent className="flex max-h-[88vh] w-[calc(100vw-2rem)] max-w-2xl flex-col overflow-hidden">
        <DialogHeader className="shrink-0">
          <DialogTitle className="flex items-center gap-2">
            <History className="h-5 w-5 text-primary" />
            Histórico de Atualizações do Contrato
          </DialogTitle>
          <DialogDescription>
            {employeeName
              ? `Histórico completo de versões e motivos de alteração do contrato de ${employeeName}.`
              : 'Consulte todas as versões anteriores deste contrato e restaure qualquer versão quando necessário.'}
          </DialogDescription>
        </DialogHeader>

        <div className="min-h-0 flex-1 overflow-y-auto pr-1 space-y-3 py-2">
          {query.isLoading && <LoadingState />}
          {query.isError && (
            <ErrorState
              message="Não foi possível carregar o histórico de versões deste contrato."
              onRetry={() => query.refetch()}
            />
          )}

          {!query.isLoading && !query.isError && versions.length === 0 && (
            <p className="py-8 text-center text-sm text-muted-foreground">
              Ainda não existem versões registadas para este contrato.
            </p>
          )}

          {versions.map((v) => {
            const actionCfg = ACTION_CONFIG[v.action] ?? {
              label: v.action,
              className: 'bg-muted text-muted-foreground',
            }
            const isCurrent = v.version_number === currentVersion
            const changeEntries = Object.entries(v.changes ?? {})

            return (
              <div
                key={v.id}
                className={`rounded-lg border p-3.5 space-y-2.5 ${
                  isCurrent ? 'border-primary/50 bg-primary/[0.03]' : 'border-border bg-card'
                }`}
              >
                <div className="flex flex-wrap items-center justify-between gap-2">
                  <div className="flex flex-wrap items-center gap-2">
                    <Badge variant="outline" className="font-mono text-xs">
                      v{v.version_number}
                    </Badge>
                    <Badge variant="secondary" className={actionCfg.className}>
                      {actionCfg.label}
                    </Badge>
                    {isCurrent && (
                      <Badge className="bg-emerald-600 text-white text-[11px]">
                        Versão Atual
                      </Badge>
                    )}
                    {v.restored_from_version_number && (
                      <span className="text-xs text-muted-foreground">
                        (a partir de v{v.restored_from_version_number})
                      </span>
                    )}
                  </div>
                  <span className="text-xs text-muted-foreground">
                    {formatDateTime(v.created_at)}
                  </span>
                </div>

                {v.reason && (
                  <div className="rounded-md bg-muted/40 px-3 py-2 text-xs">
                    <span className="font-semibold text-foreground">Motivo: </span>
                    <span className="text-muted-foreground">{v.reason}</span>
                  </div>
                )}

                {changeEntries.length > 0 && (
                  <div className="space-y-1 border-t border-border/60 pt-2">
                    <p className="text-[11px] font-semibold uppercase tracking-wide text-muted-foreground">
                      Alterações
                    </p>
                    <div className="grid gap-1 text-xs">
                      {changeEntries.map(([field, diff]) => (
                        <div key={field} className="flex flex-wrap items-center gap-1.5">
                          <span className="font-medium text-foreground">
                            {FIELD_LABELS[field] ?? field}:
                          </span>
                          <span className="text-muted-foreground line-through">
                            {formatFieldValue(field, diff.from)}
                          </span>
                          <ArrowRight className="h-3 w-3 text-muted-foreground" />
                          <span className="font-medium text-primary">
                            {formatFieldValue(field, diff.to)}
                          </span>
                        </div>
                      ))}
                    </div>
                  </div>
                )}

                <div className="flex flex-wrap items-center justify-between gap-2 pt-1 text-xs text-muted-foreground">
                  <span className="inline-flex items-center gap-1">
                    <User className="h-3.5 w-3.5" />
                    {v.changed_by?.name ?? 'Sistema'}
                  </span>
                  {canManage && !isCurrent && (
                    <Button
                      type="button"
                      variant="outline"
                      size="sm"
                      className="h-7 gap-1.5 text-xs"
                      onClick={() => {
                        setRestoreTarget(v)
                        setRestoreReason(`Restaurado para a versão v${v.version_number}`)
                      }}
                    >
                      <RotateCcw className="h-3.5 w-3.5" />
                      Restaurar v{v.version_number}
                    </Button>
                  )}
                </div>
              </div>
            )
          })}
        </div>

        {restoreTarget && (
          <div className="shrink-0 rounded-lg border border-amber-500/40 bg-amber-500/10 p-3 space-y-2.5">
            <div className="flex items-center justify-between gap-2">
              <p className="text-xs font-semibold text-amber-900 dark:text-amber-200">
                Confirmar restauro para a versão v{restoreTarget.version_number}
              </p>
              <Button
                type="button"
                variant="ghost"
                size="sm"
                className="h-6 px-2 text-xs"
                onClick={() => setRestoreTarget(null)}
              >
                Cancelar
              </Button>
            </div>
            <div className="space-y-1">
              <Label className="text-xs">Motivo do restauro</Label>
              <Input
                value={restoreReason}
                onChange={(e) => setRestoreReason(e.target.value)}
                placeholder={`Restaurado para a versão v${restoreTarget.version_number}`}
              />
            </div>
            <div className="flex justify-end">
              <Button
                type="button"
                size="sm"
                disabled={restoreMutation.isPending}
                onClick={() => restoreMutation.mutate()}
              >
                {restoreMutation.isPending && <Loader2 className="mr-2 h-3.5 w-3.5 animate-spin" />}
                Confirmar Restauro
              </Button>
            </div>
          </div>
        )}

        <DialogFooter className="shrink-0">
          <Button type="button" variant="outline" onClick={() => onOpenChange(false)}>
            Fechar
          </Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>
  )
}
