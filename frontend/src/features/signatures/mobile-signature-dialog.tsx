import { useEffect, useState } from 'react'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { QRCodeSVG } from 'qrcode.react'
import { CheckCircle2, Copy, ExternalLink, Loader2, PenTool, QrCode, RefreshCw, Smartphone, Trash2 } from 'lucide-react'
import { toast } from 'sonner'
import { api, getApiErrorMessage } from '@/lib/api'
import { useAuthStore } from '@/stores/auth-store'
import { Button } from '@/components/ui/button'
import { Badge } from '@/components/ui/badge'
import { Input } from '@/components/ui/input'
import { Label } from '@/components/ui/label'
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select'
import {
  Dialog,
  DialogContent,
  DialogDescription,
  DialogFooter,
  DialogHeader,
  DialogTitle,
} from '@/components/ui/dialog'

export type SignableType =
  | 'employee_document'
  | 'contract'
  | 'leave_request'
  | 'deduction'
  | 'payroll_period'
  | 'payroll_period_report'
  | 'company_monthly_report'
  | 'employee_education'
  | 'employee_asset'
  | 'performance_evaluation'
  | 'employee_bonus'
  | 'attendance_record'
  | 'tenant_report'

export type SignatureSlot = 'hr' | 'manager' | 'employer' | 'employee' | 'other'

export interface SignatureRequestItem {
  uuid: string
  signable_type: SignableType | string
  signable_id: number
  document_title: string
  document_summary: Array<{ label: string; value: string }>
  document_hash: string
  signer_name: string
  signer_role: string | null
  signature_slot?: SignatureSlot | null
  status: 'pending' | 'signed' | 'expired' | 'cancelled'
  signature_data_url: string | null
  signed_ip: string | null
  signed_at: string | null
  expires_at: string | null
  created_at: string | null
  sign_token?: string
  sign_path?: string
}

interface MobileSignatureDialogProps {
  open: boolean
  onOpenChange: (open: boolean) => void
  signableType: SignableType
  signableId: number
  documentTitle?: string
  defaultSignerName?: string
  defaultSignerRole?: string
  onSigned?: (signature: SignatureRequestItem) => void
}

function getSlotOptions(signableType: SignableType): Array<{ value: SignatureSlot; label: string }> {
  switch (signableType) {
    case 'tenant_report':
    case 'payroll_period':
    case 'payroll_period_report':
    case 'company_monthly_report':
      return [
        { value: 'hr', label: 'RH' },
        { value: 'manager', label: 'Gerente' },
        { value: 'employer', label: 'Responsável da empresa' },
      ]
    case 'leave_request':
    case 'deduction':
    case 'employee_bonus':
    case 'attendance_record':
    case 'employee_education':
      return [
        { value: 'hr', label: 'RH' },
        { value: 'manager', label: 'Gerente' },
        { value: 'employer', label: 'Responsável da empresa' },
        { value: 'employee', label: 'O Trabalhador' },
      ]
    case 'contract':
      return [
        { value: 'employer', label: 'Responsável da empresa' },
        { value: 'employee', label: 'O Trabalhador' },
        { value: 'manager', label: 'Gerente' },
        { value: 'hr', label: 'RH' },
      ]
    default:
      return [
        { value: 'hr', label: 'RH' },
        { value: 'manager', label: 'Gerente' },
        { value: 'employer', label: 'Responsável da empresa' },
        { value: 'employee', label: 'O Trabalhador' },
      ]
  }
}

function formatSlotLabel(slot: SignatureSlot | null | undefined, signableType: SignableType): string | null {
  if (!slot) return null
  const found = getSlotOptions(signableType).find((opt) => opt.value === slot)
  if (found) return found.label
  switch (slot) {
    case 'hr':
      return 'RH'
    case 'manager':
      return 'Gerente'
    case 'employer':
      return 'Responsável da empresa'
    case 'employee':
      return 'O Trabalhador'
    case 'other':
      return 'Outro Responsável'
    default:
      return null
  }
}

export function MobileSignatureDialog({
  open,
  onOpenChange,
  signableType,
  signableId,
  documentTitle,
  defaultSignerName,
  defaultSignerRole,
  onSigned,
}: MobileSignatureDialogProps) {
  const user = useAuthStore((s) => s.user)
  const qc = useQueryClient()

  const slotOptions = getSlotOptions(signableType)
  const [signatureSlot, setSignatureSlot] = useState<SignatureSlot>(slotOptions[0].value)
  const [signerName, setSignerName] = useState(defaultSignerName ?? user?.name ?? '')
  const [signerRole, setSignerRole] = useState(defaultSignerRole ?? '')
  const [activeRequest, setActiveRequest] = useState<{ uuid: string; signUrl: string } | null>(null)
  const [notifiedUuid, setNotifiedUuid] = useState<string | null>(null)

  useEffect(() => {
    if (open) {
      setSignatureSlot(getSlotOptions(signableType)[0].value)
      setSignerName(defaultSignerName ?? user?.name ?? '')
      setSignerRole(defaultSignerRole ?? '')
    } else {
      setActiveRequest(null)
      setNotifiedUuid(null)
    }
  }, [open, signableType, defaultSignerName, defaultSignerRole, user?.name])

  const historyQuery = useQuery({
    queryKey: ['signatures', signableType, signableId],
    queryFn: () =>
      api.get<SignatureRequestItem[]>('signatures', {
        signable_type: signableType,
        signable_id: signableId,
      }),
    enabled: open && signableId > 0,
  })

  const savedQuery = useQuery({
    queryKey: ['signatures-saved'],
    queryFn: () => api.get<SignatureRequestItem[]>('signatures/saved'),
    enabled: open,
  })

  const pollQuery = useQuery({
    queryKey: ['signature-status', activeRequest?.uuid],
    queryFn: () => api.get<SignatureRequestItem>(`signatures/${activeRequest!.uuid}`),
    enabled: open && Boolean(activeRequest?.uuid),
    refetchInterval: (query) => {
      const status = query.state.data?.status
      return status === 'pending' || !status ? 2000 : false
    },
  })

  useEffect(() => {
    const item = pollQuery.data
    if (item && item.status === 'signed' && notifiedUuid !== item.uuid) {
      setNotifiedUuid(item.uuid)
      toast.success(`Assinatura de ${item.signer_name} recebida com sucesso!`)
      qc.invalidateQueries({ queryKey: ['signatures', signableType, signableId] })
      qc.invalidateQueries({ queryKey: ['signatures-saved'] })
      onSigned?.(item)
    }
  }, [pollQuery.data, notifiedUuid, qc, signableType, signableId, onSigned])

  const createMutation = useMutation({
    mutationFn: () =>
      api.post<SignatureRequestItem>('signatures', {
        signable_type: signableType,
        signable_id: signableId,
        signer_name: signerName.trim(),
        signer_role: signerRole.trim() || null,
        signature_slot: signatureSlot,
        expires_in_minutes: 15,
      }),
    onSuccess: (res) => {
      const path = res.sign_path ?? `/hrms/sign/${res.sign_token ?? ''}`
      const fullUrl = `${window.location.origin}${path}`
      setActiveRequest({ uuid: res.uuid, signUrl: fullUrl })
      setNotifiedUuid(null)
      qc.invalidateQueries({ queryKey: ['signatures', signableType, signableId] })
    },
    onError: (err) => {
      toast.error(getApiErrorMessage(err, 'Erro ao gerar QR Code de assinatura.'))
    },
  })

  const cancelMutation = useMutation({
    mutationFn: (uuid: string) => api.delete(`signatures/${uuid}`),
    onSuccess: () => {
      setActiveRequest(null)
      qc.invalidateQueries({ queryKey: ['signatures', signableType, signableId] })
      toast.success('Pedido de assinatura cancelado.')
    },
  })

  const deleteSignedMutation = useMutation({
    mutationFn: (uuid: string) => api.delete(`signatures/${uuid}`),
    onSuccess: () => {
      qc.invalidateQueries({ queryKey: ['signatures', signableType, signableId] })
      qc.invalidateQueries({ queryKey: ['signatures-saved'] })
      toast.success('Assinatura eliminada com sucesso.')
    },
    onError: (err) => {
      toast.error(getApiErrorMessage(err, 'Erro ao eliminar assinatura.'))
    },
  })

  const reuseMutation = useMutation({
    mutationFn: (sourceUuid: string) =>
      api.post<SignatureRequestItem>('signatures/reuse', {
        source_uuid: sourceUuid,
        signable_type: signableType,
        signable_id: signableId,
        signature_slot: signatureSlot,
      }),
    onSuccess: (res) => {
      qc.invalidateQueries({ queryKey: ['signatures', signableType, signableId] })
      qc.invalidateQueries({ queryKey: ['signatures-saved'] })
      toast.success(`Assinatura de ${res.signer_name} aplicada ao documento!`)
      onSigned?.(res)
    },
    onError: (err) => {
      toast.error(getApiErrorMessage(err, 'Erro ao reutilizar assinatura.'))
    },
  })

  const signedHistory = (historyQuery.data ?? []).filter((item) => item.status === 'signed')
  const savedSignatures = savedQuery.data ?? []
  const currentStatus = pollQuery.data?.status ?? 'pending'

  const copyLink = async () => {
    if (!activeRequest?.signUrl) return
    try {
      await navigator.clipboard.writeText(activeRequest.signUrl)
      toast.success('Link copiado para a área de transferência.')
    } catch {
      toast.error('Não foi possível copiar o link.')
    }
  }

  return (
    <Dialog open={open} onOpenChange={onOpenChange}>
      <DialogContent className="max-w-lg">
        <DialogHeader>
          <DialogTitle className="flex items-center gap-2">
            <QrCode className="h-5 w-5 text-primary" />
            Assinatura Digital via Telemóvel
          </DialogTitle>
          <DialogDescription>
            {documentTitle
              ? `Documento: ${documentTitle}`
              : 'Leia o QR Code com a câmara do telemóvel para assinar diretamente no ecrã.'}
          </DialogDescription>
        </DialogHeader>

        {!activeRequest ? (
          <div className="space-y-4">
            <div className="space-y-1.5">
              <Label htmlFor="sig-slot">Assinar como / Posição no documento</Label>
              <Select value={signatureSlot} onValueChange={(v) => setSignatureSlot(v as SignatureSlot)}>
                <SelectTrigger id="sig-slot">
                  <SelectValue />
                </SelectTrigger>
                <SelectContent>
                  {slotOptions.map((opt) => (
                    <SelectItem key={opt.value} value={opt.value}>
                      {opt.label}
                    </SelectItem>
                  ))}
                </SelectContent>
              </Select>
            </div>

            <div className="grid gap-3 sm:grid-cols-2">
              <div className="space-y-1.5">
                <Label htmlFor="sig-signer-name">Nome do Responsável</Label>
                <Input
                  id="sig-signer-name"
                  value={signerName}
                  onChange={(e) => setSignerName(e.target.value)}
                  placeholder="Ex.: João Silva"
                />
              </div>
              <div className="space-y-1.5">
                <Label htmlFor="sig-signer-role">Cargo / Função (opcional)</Label>
                <Input
                  id="sig-signer-role"
                  value={signerRole}
                  onChange={(e) => setSignerRole(e.target.value)}
                  placeholder="Ex.: Diretor de RH"
                />
              </div>
            </div>

            <Button
              type="button"
              className="w-full"
              disabled={signerName.trim().length < 2 || createMutation.isPending}
              onClick={() => createMutation.mutate()}
            >
              {createMutation.isPending ? (
                <>
                  <Loader2 className="mr-2 h-4 w-4 animate-spin" />
                  A gerar QR Code...
                </>
              ) : (
                <>
                  <QrCode className="mr-2 h-4 w-4" />
                  Gerar QR Code para Assinar
                </>
              )}
            </Button>

            {signedHistory.length > 0 && (
              <div className="space-y-2 border-t pt-3">
                <p className="text-xs font-semibold uppercase tracking-wide text-muted-foreground">
                  Assinaturas Registadas ({signedHistory.length})
                </p>
                <div className="max-h-44 space-y-2 overflow-y-auto pr-1">
                  {signedHistory.map((item) => (
                    <div
                      key={item.uuid}
                      className="flex items-center justify-between gap-2 rounded-md border bg-muted/30 p-2.5"
                    >
                      <div className="min-w-0 flex-1">
                        <div className="flex flex-wrap items-center gap-1.5">
                          <p className="truncate text-sm font-medium">{item.signer_name}</p>
                          {formatSlotLabel(item.signature_slot, signableType) && (
                            <Badge variant="outline" className="text-[10px] font-normal">
                              {formatSlotLabel(item.signature_slot, signableType)}
                            </Badge>
                          )}
                        </div>
                        <p className="text-xs text-muted-foreground">
                          {item.signer_role ? `${item.signer_role} · ` : ''}
                          {item.signed_at ? new Date(item.signed_at).toLocaleString('pt-PT') : ''}
                        </p>
                      </div>
                      {item.signature_data_url && (
                        <img
                          src={item.signature_data_url}
                          alt={`Assinatura de ${item.signer_name}`}
                          className="h-10 w-24 shrink-0 rounded border bg-white object-contain p-0.5"
                        />
                      )}
                      <Button
                        type="button"
                        variant="ghost"
                        size="icon"
                        className="h-8 w-8 shrink-0 text-destructive hover:bg-destructive/10 hover:text-destructive"
                        title="Eliminar assinatura"
                        disabled={deleteSignedMutation.isPending}
                        onClick={() => deleteSignedMutation.mutate(item.uuid)}
                      >
                        {deleteSignedMutation.isPending && deleteSignedMutation.variables === item.uuid ? (
                          <Loader2 className="h-4 w-4 animate-spin" />
                        ) : (
                          <Trash2 className="h-4 w-4" />
                        )}
                      </Button>
                    </div>
                  ))}
                </div>
              </div>
            )}

            {savedSignatures.length > 0 && (
              <div className="space-y-2 border-t pt-3">
                <p className="text-xs font-semibold uppercase tracking-wide text-muted-foreground">
                  Reutilizar Assinatura Guardada
                </p>
                <div className="max-h-44 space-y-2 overflow-y-auto pr-1">
                  {savedSignatures.map((item) => (
                    <div
                      key={item.uuid}
                      className="flex items-center justify-between gap-2 rounded-md border bg-background p-2"
                    >
                      <div className="min-w-0 flex-1">
                        <p className="truncate text-sm font-medium">{item.signer_name}</p>
                        {item.signer_role && (
                          <p className="truncate text-xs text-muted-foreground">{item.signer_role}</p>
                        )}
                      </div>
                      {item.signature_data_url && (
                        <img
                          src={item.signature_data_url}
                          alt={`Assinatura guardada de ${item.signer_name}`}
                          className="h-9 w-20 shrink-0 rounded border bg-white object-contain p-0.5"
                        />
                      )}
                      <div className="flex shrink-0 items-center gap-1">
                        <Button
                          type="button"
                          variant="secondary"
                          size="sm"
                          disabled={reuseMutation.isPending || deleteSignedMutation.isPending}
                          onClick={() => reuseMutation.mutate(item.uuid)}
                        >
                          {reuseMutation.isPending && reuseMutation.variables === item.uuid ? (
                            <Loader2 className="mr-1.5 h-3.5 w-3.5 animate-spin" />
                          ) : (
                            <PenTool className="mr-1.5 h-3.5 w-3.5" />
                          )}
                          Reutilizar
                        </Button>
                        <Button
                          type="button"
                          variant="ghost"
                          size="icon"
                          className="h-8 w-8 text-destructive hover:bg-destructive/10 hover:text-destructive"
                          title="Eliminar assinatura guardada"
                          disabled={deleteSignedMutation.isPending}
                          onClick={() => deleteSignedMutation.mutate(item.uuid)}
                        >
                          {deleteSignedMutation.isPending && deleteSignedMutation.variables === item.uuid ? (
                            <Loader2 className="h-4 w-4 animate-spin" />
                          ) : (
                            <Trash2 className="h-4 w-4" />
                          )}
                        </Button>
                      </div>
                    </div>
                  ))}
                </div>
              </div>
            )}
          </div>
        ) : (
          <div className="space-y-4">
            {currentStatus === 'signed' && pollQuery.data ? (
              <div className="flex flex-col items-center gap-3 rounded-lg border border-emerald-200 bg-emerald-50/60 p-5 text-center">
                <CheckCircle2 className="h-10 w-10 text-emerald-600" />
                <div>
                  <p className="font-semibold text-emerald-900">Assinatura Recebida!</p>
                  <p className="text-xs text-emerald-700">
                    Assinado por {pollQuery.data.signer_name}
                    {pollQuery.data.signed_at ? ` em ${new Date(pollQuery.data.signed_at).toLocaleString('pt-PT')}` : ''}
                  </p>
                </div>
                {pollQuery.data.signature_data_url && (
                  <img
                    src={pollQuery.data.signature_data_url}
                    alt="Assinatura capturada"
                    className="h-24 w-56 rounded-md border bg-white object-contain p-2"
                  />
                )}
                <Button type="button" variant="outline" size="sm" onClick={() => setActiveRequest(null)}>
                  Nova Assinatura
                </Button>
              </div>
            ) : (
              <div className="flex flex-col items-center gap-4 rounded-lg border bg-muted/20 p-5 text-center">
                <div className="rounded-xl border bg-white p-4 shadow-xs">
                  <QRCodeSVG value={activeRequest.signUrl} size={200} level="M" />
                </div>

                <div className="space-y-1">
                  <Badge variant="secondary" className="gap-1.5">
                    {currentStatus === 'expired' ? (
                      'QR Code Expirado'
                    ) : (
                      <>
                        <Loader2 className="h-3.5 w-3.5 animate-spin" />
                        A aguardar assinatura no telemóvel...
                      </>
                    )}
                  </Badge>
                  <p className="text-xs text-muted-foreground">
                    Aponte a câmara do telemóvel para o QR Code acima. O sistema atualiza automaticamente.
                  </p>
                </div>

                <div className="flex flex-wrap items-center justify-center gap-2">
                  <Button type="button" variant="outline" size="sm" onClick={copyLink}>
                    <Copy className="mr-1.5 h-3.5 w-3.5" />
                    Copiar Link
                  </Button>
                  <Button type="button" variant="outline" size="sm" asChild>
                    <a href={activeRequest.signUrl} target="_blank" rel="noreferrer">
                      <ExternalLink className="mr-1.5 h-3.5 w-3.5" />
                      Abrir aqui
                    </a>
                  </Button>
                  {currentStatus === 'expired' ? (
                    <Button type="button" size="sm" onClick={() => createMutation.mutate()}>
                      <RefreshCw className="mr-1.5 h-3.5 w-3.5" />
                      Gerar Novo
                    </Button>
                  ) : (
                    <Button
                      type="button"
                      variant="ghost"
                      size="sm"
                      className="text-destructive"
                      disabled={cancelMutation.isPending}
                      onClick={() => cancelMutation.mutate(activeRequest.uuid)}
                    >
                      <Trash2 className="mr-1.5 h-3.5 w-3.5" />
                      Cancelar
                    </Button>
                  )}
                </div>
              </div>
            )}
          </div>
        )}

        <DialogFooter>
          <Button type="button" variant="outline" onClick={() => onOpenChange(false)}>
            Fechar
          </Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>
  )
}

interface DocumentSignaturesButtonProps {
  signableType: SignableType
  signableId: number
  documentTitle?: string
  defaultSignerName?: string
  defaultSignerRole?: string
  compact?: boolean
  onSigned?: (signature: SignatureRequestItem) => void
}

export function DocumentSignaturesButton({
  signableType,
  signableId,
  documentTitle,
  defaultSignerName,
  defaultSignerRole,
  compact = false,
  onSigned,
}: DocumentSignaturesButtonProps) {
  const [open, setOpen] = useState(false)

  return (
    <>
      <Button
        type="button"
        variant="outline"
        size={compact ? 'sm' : 'default'}
        onClick={() => setOpen(true)}
        title="Assinar via QR Code no telemóvel"
      >
        {compact ? <Smartphone className="h-4 w-4" /> : <PenTool className="mr-2 h-4 w-4" />}
        {!compact && <span>Assinar (QR)</span>}
      </Button>

      <MobileSignatureDialog
        open={open}
        onOpenChange={setOpen}
        signableType={signableType}
        signableId={signableId}
        documentTitle={documentTitle}
        defaultSignerName={defaultSignerName}
        defaultSignerRole={defaultSignerRole}
        onSigned={onSigned}
      />
    </>
  )
}
