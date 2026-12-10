import { useState } from 'react'
import { useMutation, useQueryClient } from '@tanstack/react-query'
import {
  Activity,
  Clock,
  Copy,
  Download,
  Fingerprint,
  List,
  Loader2,
  Plus,
  RefreshCw,
  Trash2,
  Users,
  Wifi,
} from 'lucide-react'
import { toast } from 'sonner'
import { api, getApiErrorMessage } from '@/lib/api'
import { Card, CardContent } from '@/components/ui/card'
import { Button } from '@/components/ui/button'
import { Badge } from '@/components/ui/badge'
import { Input } from '@/components/ui/input'
import { Label } from '@/components/ui/label'
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog'
import { EmptyState, ErrorState, LoadingState } from '@/components/shared/page-header'
import {
  useBiometricDeviceLogs,
  useBiometricDevices,
  type BiometricDeviceDTO,
} from './api'

interface DeviceFormState {
  name: string
  ip: string
  port: string
  use_https: boolean
  verify_tls: boolean
  api_key: string
  timezone: string
  upload_interval: string
}

const emptyForm: DeviceFormState = {
  name: '',
  ip: '',
  port: '',
  use_https: false,
  verify_tls: true,
  api_key: '',
  timezone: 'Africa/Luanda',
  upload_interval: '60',
}

export function BiometricDevicesPanel() {
  const queryClient = useQueryClient()
  const { data: devices, isLoading, isError, refetch } = useBiometricDevices()

  const [formOpen, setFormOpen] = useState(false)
  const [editing, setEditing] = useState<BiometricDeviceDTO | null>(null)
  const [form, setForm] = useState<DeviceFormState>(emptyForm)
  const [publicBaseUrl, setPublicBaseUrl] = useState(() => {
    const origin = window.location.origin
    return /localhost|127\.0\.0\.1/.test(origin) ? '' : origin
  })

  const [logsDevice, setLogsDevice] = useState<BiometricDeviceDTO | null>(null)
  const { data: logsData, isLoading: isLoadingLogs } = useBiometricDeviceLogs(logsDevice?.id ?? null)

  const [statusModal, setStatusModal] = useState<{ device: BiometricDeviceDTO; data: Record<string, unknown> } | null>(null)

  const invalidate = () => {
    void queryClient.invalidateQueries({ queryKey: ['biometric-devices'] })
    if (logsDevice) {
      void queryClient.invalidateQueries({ queryKey: ['biometric-device-logs', logsDevice.id] })
    }
  }

  const saveMutation = useMutation({
    mutationFn: () => {
      const payload = {
        name: form.name.trim(),
        ip: form.ip.trim(),
        port: form.port.trim() ? Number(form.port) : null,
        use_https: form.use_https,
        verify_tls: form.verify_tls,
        api_key: form.api_key.trim() || undefined,
        timezone: form.timezone.trim() || 'Africa/Luanda',
        upload_interval: Number(form.upload_interval) || 60,
      }

      if (editing) {
        return api.put<BiometricDeviceDTO>(`integrations/biometric/devices/${editing.id}`, payload)
      }

      return api.post<BiometricDeviceDTO>('integrations/biometric/devices', payload)
    },
    onSuccess: () => {
      toast.success(editing ? 'Terminal atualizado com sucesso.' : 'Terminal registado com sucesso.')
      setFormOpen(false)
      setEditing(null)
      setForm(emptyForm)
      invalidate()
    },
    onError: (e) => toast.error(getApiErrorMessage(e, 'Erro ao guardar terminal biométrico.')),
  })

  const deleteMutation = useMutation({
    mutationFn: (id: number) => api.delete(`integrations/biometric/devices/${id}`),
    onSuccess: () => {
      toast.success('Terminal removido.')
      invalidate()
    },
    onError: (e) => toast.error(getApiErrorMessage(e, 'Erro ao remover terminal.')),
  })

  const provisionMutation = useMutation({
    mutationFn: (id: number) =>
      api.post(`integrations/biometric/devices/${id}/provision`, {
        public_base_url: publicBaseUrl.trim() || undefined,
      }),
    onSuccess: () => {
      toast.success('Terminal provisionado! Envio automático PUSH activado.')
      invalidate()
    },
    onError: (e) => toast.error(getApiErrorMessage(e, 'Erro ao provisionar terminal.')),
  })

  const pullMutation = useMutation({
    mutationFn: (id: number) =>
      api.post<{ received: number; inserted_raw: number; processed: number }>(`integrations/biometric/devices/${id}/pull`),
    onSuccess: (res) => {
      toast.success(`PULL concluído: ${res.received} recebidas, ${res.processed} processadas.`)
      invalidate()
      void queryClient.invalidateQueries({ queryKey: ['attendance'] })
    },
    onError: (e) => toast.error(getApiErrorMessage(e, 'Erro ao puxar marcações.')),
  })

  const syncEmployeesMutation = useMutation({
    mutationFn: (id: number) =>
      api.post<{ synced: number; failed: number }>(`integrations/biometric/devices/${id}/sync-employees`),
    onSuccess: (res) => {
      toast.success(`Funcionários sincronizados: ${res.synced} enviados, ${res.failed} falhas.`)
      invalidate()
    },
    onError: (e) => toast.error(getApiErrorMessage(e, 'Erro ao sincronizar funcionários.')),
  })

  const syncTimeMutation = useMutation({
    mutationFn: (id: number) =>
      api.post<{ device_time: string }>(`integrations/biometric/devices/${id}/sync-time`),
    onSuccess: (res) => {
      toast.success(`Hora acertada no terminal: ${res.device_time}`)
      invalidate()
    },
    onError: (e) => toast.error(getApiErrorMessage(e, 'Erro ao acertar hora.')),
  })

  const statusMutation = useMutation({
    mutationFn: async (device: BiometricDeviceDTO) => {
      const data = await api.get<Record<string, unknown>>(`integrations/biometric/devices/${device.id}/status`)
      return { device, data }
    },
    onSuccess: (res) => {
      setStatusModal(res)
      invalidate()
    },
    onError: (e) => toast.error(getApiErrorMessage(e, 'Não foi possível contactar o terminal.')),
  })

  const openCreate = () => {
    setEditing(null)
    setForm(emptyForm)
    setFormOpen(true)
  }

  const openEdit = (d: BiometricDeviceDTO) => {
    setEditing(d)
    setForm({
      name: d.name,
      ip: d.ip,
      port: d.port ? String(d.port) : '',
      use_https: d.use_https,
      verify_tls: d.verify_tls,
      api_key: '',
      timezone: d.timezone,
      upload_interval: String(d.upload_interval),
    })
    setFormOpen(true)
  }

  const copyUploadUrl = async (url: string) => {
    try {
      await navigator.clipboard.writeText(url)
      toast.success('URL de upload PUSH copiado.')
    } catch {
      toast.error('Não foi possível copiar o URL.')
    }
  }

  return (
    <div className="space-y-4">
      <div className="flex flex-wrap items-center justify-between gap-3">
        <div>
          <h3 className="text-base font-semibold">Terminais Biométricos (Deli ES172)</h3>
          <p className="text-xs text-muted-foreground">
            Comunicação bidireccional HTTP/JSON (PUSH automático + PULL de reconciliação + sincronização de utilizadores).
          </p>
        </div>
        <Button size="sm" onClick={openCreate}>
          <Plus className="mr-1.5 h-4 w-4" />
          Novo Terminal
        </Button>
      </div>

      <div className="flex flex-col gap-2 rounded-lg border border-border bg-muted/30 p-3 sm:flex-row sm:items-end">
        <div className="flex-1 space-y-1">
          <Label className="text-xs">URL Base do Servidor acessível pelo relógio (sem localhost)</Label>
          <Input
            className="h-8 text-xs font-mono"
            placeholder="Ex.: http://192.168.1.50:8000 ou https://rh.suaempresa.ao"
            value={publicBaseUrl}
            onChange={(e) => setPublicBaseUrl(e.target.value)}
          />
        </div>
        <p className="text-[11px] text-muted-foreground sm:max-w-xs">
          Usado ao clicar em <strong>Provisionar</strong> para configurar o <code>target_uri</code> no Deli ES172. Se vazio, usa o <code>APP_URL</code> do servidor.
        </p>
      </div>

      {isLoading ? (
        <LoadingState />
      ) : isError ? (
        <ErrorState message="Erro ao carregar terminais biométricos." onRetry={() => void refetch()} />
      ) : !devices || devices.length === 0 ? (
        <EmptyState
          title="Nenhum terminal registado"
          description="Adicione o seu relógio de ponto Deli ES172 com IP e API Key para iniciar a sincronização."
        />
      ) : (
        <div className="grid gap-4 md:grid-cols-2">
          {devices.map((device) => (
            <Card key={device.id}>
              <CardContent className="space-y-4 p-5">
                <div className="flex items-start justify-between gap-2">
                  <div className="flex items-center gap-2.5">
                    <div className="flex h-9 w-9 items-center justify-center rounded-lg bg-primary/10">
                      <Fingerprint className="h-5 w-5 text-primary" />
                    </div>
                    <div>
                      <div className="flex items-center gap-2">
                        <span className="font-semibold">{device.name}</span>
                        <Badge variant={device.is_active ? 'default' : 'secondary'}>
                          {device.is_active ? 'Ativo' : 'Inativo'}
                        </Badge>
                      </div>
                      <p className="text-xs text-muted-foreground">
                        {device.model} • {device.use_https ? 'https' : 'http'}://{device.ip}
                        {device.port ? `:${device.port}` : ''}
                        {device.device_uid ? ` • UID: ${device.device_uid}` : ''}
                      </p>
                    </div>
                  </div>
                  <div className="flex items-center gap-1">
                    <Button size="sm" variant="ghost" onClick={() => openEdit(device)}>
                      Editar
                    </Button>
                    <Button
                      size="icon-sm"
                      variant="ghost"
                      className="text-destructive"
                      onClick={() => {
                        if (window.confirm(`Remover terminal "${device.name}"?`)) {
                          deleteMutation.mutate(device.id)
                        }
                      }}
                    >
                      <Trash2 className="h-4 w-4" />
                    </Button>
                  </div>
                </div>

                <div className="grid grid-cols-3 gap-2 rounded-lg bg-muted/40 p-2.5 text-xs">
                  <div>
                    <span className="text-muted-foreground">Cursor PUSH</span>
                    <p className="font-mono font-medium">{device.push_cursor ?? '—'}</p>
                  </div>
                  <div>
                    <span className="text-muted-foreground">Cursor PULL</span>
                    <p className="font-mono font-medium">{device.pull_cursor ?? '—'}</p>
                  </div>
                  <div>
                    <span className="text-muted-foreground">Última actividade</span>
                    <p className="font-medium">
                      {device.last_seen_at ? new Date(device.last_seen_at).toLocaleString() : 'Nunca'}
                    </p>
                  </div>
                </div>

                <div className="flex items-center gap-1.5 rounded border border-border bg-background px-2.5 py-1.5 text-xs">
                  <span className="truncate font-mono text-muted-foreground" title={device.upload_url}>
                    PUSH: {device.upload_url}
                  </span>
                  <Button
                    type="button"
                    size="icon-sm"
                    variant="ghost"
                    className="ml-auto shrink-0"
                    onClick={() => void copyUploadUrl(device.upload_url)}
                    title="Copiar URL de upload"
                  >
                    <Copy className="h-3.5 w-3.5" />
                  </Button>
                </div>

                {device.last_error && (
                  <p className="rounded bg-destructive/10 px-2.5 py-1.5 text-xs text-destructive">
                    Último erro: {device.last_error}
                  </p>
                )}

                <div className="flex flex-wrap gap-1.5 pt-1">
                  <Button
                    size="sm"
                    variant="outline"
                    disabled={provisionMutation.isPending}
                    onClick={() => provisionMutation.mutate(device.id)}
                  >
                    {provisionMutation.isPending ? <Loader2 className="mr-1.5 h-3.5 w-3.5 animate-spin" /> : <Wifi className="mr-1.5 h-3.5 w-3.5" />}
                    Provisionar
                  </Button>
                  <Button
                    size="sm"
                    variant="outline"
                    disabled={statusMutation.isPending}
                    onClick={() => statusMutation.mutate(device)}
                  >
                    <Activity className="mr-1.5 h-3.5 w-3.5" />
                    Estado
                  </Button>
                  <Button
                    size="sm"
                    variant="outline"
                    disabled={pullMutation.isPending}
                    onClick={() => pullMutation.mutate(device.id)}
                  >
                    {pullMutation.isPending ? <Loader2 className="mr-1.5 h-3.5 w-3.5 animate-spin" /> : <Download className="mr-1.5 h-3.5 w-3.5" />}
                    Puxar (PULL)
                  </Button>
                  <Button
                    size="sm"
                    variant="outline"
                    disabled={syncEmployeesMutation.isPending}
                    onClick={() => syncEmployeesMutation.mutate(device.id)}
                  >
                    <Users className="mr-1.5 h-3.5 w-3.5" />
                    Enviar Funcionários
                  </Button>
                  <Button
                    size="sm"
                    variant="outline"
                    disabled={syncTimeMutation.isPending}
                    onClick={() => syncTimeMutation.mutate(device.id)}
                  >
                    <Clock className="mr-1.5 h-3.5 w-3.5" />
                    Acertar Hora
                  </Button>
                  <Button
                    size="sm"
                    variant="ghost"
                    onClick={() => setLogsDevice(device)}
                  >
                    <List className="mr-1.5 h-3.5 w-3.5" />
                    Logs ({device.attend_logs_count ?? 0})
                  </Button>
                </div>
              </CardContent>
            </Card>
          ))}
        </div>
      )}

      {/* Modal Criar / Editar */}
      <Dialog open={formOpen} onOpenChange={setFormOpen}>
        <DialogContent>
          <DialogHeader>
            <DialogTitle>{editing ? 'Editar Terminal Biométrico' : 'Novo Terminal Deli ES172'}</DialogTitle>
            <DialogDescription>
              Configure o endereço IP local e a API Key definida no menu do relógio ou via SDKDemoApp.
            </DialogDescription>
          </DialogHeader>
          <div className="space-y-3 py-2">
            <div className="space-y-1.5">
              <Label>Nome do Terminal</Label>
              <Input
                placeholder="Ex.: Portaria Principal"
                value={form.name}
                onChange={(e) => setForm((f) => ({ ...f, name: e.target.value }))}
              />
            </div>
            <div className="grid grid-cols-3 gap-3">
              <div className="col-span-2 space-y-1.5">
                <Label>IP ou Hostname</Label>
                <Input
                  placeholder="192.168.1.80"
                  value={form.ip}
                  onChange={(e) => setForm((f) => ({ ...f, ip: e.target.value }))}
                />
              </div>
              <div className="space-y-1.5">
                <Label>Porta (opcional)</Label>
                <Input
                  type="number"
                  placeholder="80"
                  value={form.port}
                  onChange={(e) => setForm((f) => ({ ...f, port: e.target.value }))}
                />
              </div>
            </div>
            <div className="space-y-1.5">
              <Label>{editing ? 'Nova API Key (deixe em branco para manter)' : 'API Key'}</Label>
              <Input
                type="password"
                placeholder="Chave configurada no aparelho"
                value={form.api_key}
                onChange={(e) => setForm((f) => ({ ...f, api_key: e.target.value }))}
              />
            </div>
            <div className="grid grid-cols-2 gap-3">
              <div className="space-y-1.5">
                <Label>Fuso Horário</Label>
                <Input
                  value={form.timezone}
                  onChange={(e) => setForm((f) => ({ ...f, timezone: e.target.value }))}
                />
              </div>
              <div className="space-y-1.5">
                <Label>Intervalo PUSH (5–3600 s)</Label>
                <Input
                  type="number"
                  min={5}
                  max={3600}
                  value={form.upload_interval}
                  onChange={(e) => setForm((f) => ({ ...f, upload_interval: e.target.value }))}
                />
              </div>
            </div>
            <div className="flex items-center gap-6 pt-1 text-sm">
              <label className="flex items-center gap-2">
                <input
                  type="checkbox"
                  checked={form.use_https}
                  onChange={(e) => setForm((f) => ({ ...f, use_https: e.target.checked }))}
                  className="h-4 w-4"
                />
                Usar HTTPS
              </label>
              {form.use_https && (
                <label className="flex items-center gap-2">
                  <input
                    type="checkbox"
                    checked={form.verify_tls}
                    onChange={(e) => setForm((f) => ({ ...f, verify_tls: e.target.checked }))}
                    className="h-4 w-4"
                  />
                  Validar certificado TLS
                </label>
              )}
            </div>
          </div>
          <DialogFooter>
            <Button variant="outline" onClick={() => setFormOpen(false)}>Cancelar</Button>
            <Button
              disabled={saveMutation.isPending || !form.name.trim() || !form.ip.trim() || (!editing && !form.api_key.trim())}
              onClick={() => saveMutation.mutate()}
            >
              {saveMutation.isPending && <Loader2 className="mr-2 h-4 w-4 animate-spin" />}
              Guardar
            </Button>
          </DialogFooter>
        </DialogContent>
      </Dialog>

      {/* Modal Estado ao Vivo */}
      <Dialog open={!!statusModal} onOpenChange={(o) => !o && setStatusModal(null)}>
        <DialogContent>
          <DialogHeader>
            <DialogTitle>Estado ao Vivo — {statusModal?.device.name}</DialogTitle>
          </DialogHeader>
          <pre className="max-h-80 overflow-auto rounded-lg bg-muted p-3 text-xs">
            {JSON.stringify(statusModal?.data, null, 2)}
          </pre>
        </DialogContent>
      </Dialog>

      {/* Modal Logs Brutos */}
      <Dialog open={!!logsDevice} onOpenChange={(o) => !o && setLogsDevice(null)}>
        <DialogContent className="max-w-3xl">
          <DialogHeader>
            <DialogTitle className="flex items-center gap-2">
              Registos Brutos — {logsDevice?.name}
              <Button
                size="icon-sm"
                variant="ghost"
                onClick={() => void queryClient.invalidateQueries({ queryKey: ['biometric-device-logs', logsDevice?.id] })}
              >
                <RefreshCw className="h-3.5 w-3.5" />
              </Button>
            </DialogTitle>
          </DialogHeader>
          {isLoadingLogs ? (
            <LoadingState />
          ) : !logsData || logsData.data.length === 0 ? (
            <EmptyState title="Sem registos" description="Ainda não foram recebidas marcações deste terminal." />
          ) : (
            <div className="max-h-96 overflow-auto">
              <table className="w-full text-xs">
                <thead className="border-b bg-muted/40 text-left uppercase text-muted-foreground">
                  <tr>
                    <th className="px-3 py-2">ID Relógio</th>
                    <th className="px-3 py-2">Funcionário</th>
                    <th className="px-3 py-2">Hora Local</th>
                    <th className="px-3 py-2">Modo</th>
                    <th className="px-3 py-2">Via</th>
                    <th className="px-3 py-2">Estado</th>
                  </tr>
                </thead>
                <tbody className="divide-y">
                  {logsData.data.map((log) => (
                    <tr key={log.id}>
                      <td className="px-3 py-2 font-mono">{log.device_user_id}</td>
                      <td className="px-3 py-2">
                        {log.employee
                          ? `${log.employee.first_name} ${log.employee.last_name} (${log.employee.employee_code})`
                          : <span className="text-muted-foreground">Não associado</span>}
                      </td>
                      <td className="px-3 py-2 font-mono">{new Date(log.punched_at).toLocaleString()}</td>
                      <td className="px-3 py-2">{log.modes || '—'}</td>
                      <td className="px-3 py-2 uppercase">{log.source}</td>
                      <td className="px-3 py-2">
                        <Badge variant={log.ingest_status === 'processed' ? 'default' : 'secondary'}>
                          {log.ingest_status}
                        </Badge>
                        {log.ingest_message && (
                          <p className="mt-0.5 text-[11px] text-muted-foreground">{log.ingest_message}</p>
                        )}
                      </td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
          )}
        </DialogContent>
      </Dialog>
    </div>
  )
}
