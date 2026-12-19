import { useRef, useState } from 'react'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { BookOpen, Download, ExternalLink, FileText, Loader2, Trash2, UploadCloud } from 'lucide-react'
import { toast } from 'sonner'
import { api, getApiErrorMessage } from '@/lib/api'
import { Button } from '@/components/ui/button'
import {
  Dialog,
  DialogContent,
  DialogDescription,
  DialogFooter,
  DialogHeader,
  DialogTitle,
} from '@/components/ui/dialog'
import { Badge } from '@/components/ui/badge'

export interface InternalRegulationInfo {
  exists: boolean
  name?: string | null
  mime?: string | null
  size?: number | null
  uploaded_at?: string | null
  uploaded_by?: { id: number; name: string } | null
  url?: string | null
  download_path?: string | null
}

function formatBytes(bytes?: number | null): string {
  if (!bytes || bytes <= 0) return '—'
  if (bytes < 1024) return `${bytes} B`
  if (bytes < 1024 * 1024) return `${(bytes / 1024).toFixed(1)} KB`
  return `${(bytes / (1024 * 1024)).toFixed(2)} MB`
}

function formatDateTime(iso?: string | null): string {
  if (!iso) return '—'
  const d = new Date(iso)
  if (Number.isNaN(d.getTime())) return iso
  return d.toLocaleString('pt-PT', {
    day: '2-digit',
    month: '2-digit',
    year: 'numeric',
    hour: '2-digit',
    minute: '2-digit',
  })
}

export function InternalRegulationDialog({
  open,
  onOpenChange,
  canManage = true,
}: {
  open: boolean
  onOpenChange: (open: boolean) => void
  canManage?: boolean
}) {
  const qc = useQueryClient()
  const inputRef = useRef<HTMLInputElement>(null)
  const [selectedFile, setSelectedFile] = useState<File | null>(null)
  const [isDragging, setIsDragging] = useState(false)

  const query = useQuery({
    queryKey: ['company-internal-regulation'],
    queryFn: () => api.get<InternalRegulationInfo>('company/internal-regulation'),
    enabled: open,
  })

  const uploadMutation = useMutation({
    mutationFn: () => {
      if (!selectedFile) throw new Error('Selecione um ficheiro.')
      const fd = new FormData()
      fd.append('file', selectedFile)
      return api.upload<InternalRegulationInfo>('company/internal-regulation', fd)
    },
    onSuccess: () => {
      toast.success('Regulamento interno guardado com sucesso.')
      setSelectedFile(null)
      if (inputRef.current) inputRef.current.value = ''
      qc.invalidateQueries({ queryKey: ['company-internal-regulation'] })
    },
    onError: (err) => toast.error(getApiErrorMessage(err, 'Erro ao carregar o regulamento interno.')),
  })

  const deleteMutation = useMutation({
    mutationFn: () => api.delete('company/internal-regulation'),
    onSuccess: () => {
      toast.success('Regulamento interno removido.')
      qc.invalidateQueries({ queryKey: ['company-internal-regulation'] })
    },
    onError: (err) => toast.error(getApiErrorMessage(err, 'Erro ao remover o regulamento interno.')),
  })

  const info = query.data
  const acceptedMimeHint = 'PDF, DOCX, DOC ou Imagem (JPG, PNG, WEBP, GIF) — até 20 MB'

  const handleFilePick = (file: File | null) => {
    if (!file) return
    const okExt = /\.(pdf|docx?|jpe?g|png|webp|gif)$/i.test(file.name)
    if (!okExt) {
      toast.error('Formato inválido. Envie um ficheiro PDF, DOCX, DOC ou imagem.')
      return
    }
    if (file.size > 20 * 1024 * 1024) {
      toast.error('O ficheiro não pode ultrapassar 20 MB.')
      return
    }
    setSelectedFile(file)
  }

  return (
    <Dialog
      open={open}
      onOpenChange={(next) => {
        if (!next) setSelectedFile(null)
        onOpenChange(next)
      }}
    >
      <DialogContent className="sm:max-w-lg">
        <DialogHeader>
          <DialogTitle className="flex items-center gap-2">
            <BookOpen className="h-5 w-5 text-primary" />
            Regulamento Interno da Empresa
          </DialogTitle>
          <DialogDescription>
            Consulte ou carregue o documento oficial de regulamento interno da empresa ({acceptedMimeHint}).
          </DialogDescription>
        </DialogHeader>

        <div className="space-y-4 py-1">
          {query.isLoading ? (
            <div className="flex items-center justify-center py-6 text-sm text-muted-foreground">
              <Loader2 className="mr-2 h-4 w-4 animate-spin" />
              A carregar...
            </div>
          ) : info?.exists ? (
            <div className="rounded-lg border border-emerald-500/30 bg-emerald-500/5 p-3.5 space-y-2.5">
              <div className="flex items-start justify-between gap-2">
                <div className="flex items-start gap-2.5 min-w-0">
                  <FileText className="h-5 w-5 text-emerald-600 dark:text-emerald-400 shrink-0 mt-0.5" />
                  <div className="min-w-0">
                    <p className="text-sm font-medium truncate" title={info.name ?? undefined}>
                      {info.name || 'Regulamento Interno'}
                    </p>
                    <p className="text-[11px] text-muted-foreground">
                      {formatBytes(info.size)} · Enviado em {formatDateTime(info.uploaded_at)}
                      {info.uploaded_by?.name ? ` por ${info.uploaded_by.name}` : ''}
                    </p>
                  </div>
                </div>
                <Badge variant="secondary" className="bg-emerald-500/15 text-emerald-700 dark:text-emerald-300 text-[10px] shrink-0">
                  Ativo
                </Badge>
              </div>
              <div className="flex flex-wrap items-center gap-2 pt-1">
                {info.url ? (
                  <Button size="sm" variant="outline" asChild>
                    <a href={info.url} target="_blank" rel="noreferrer">
                      <ExternalLink className="mr-1.5 h-3.5 w-3.5" />
                      Abrir
                    </a>
                  </Button>
                ) : null}
                <Button
                  size="sm"
                  variant="outline"
                  onClick={() =>
                    void api.downloadFile(
                      'company/internal-regulation/download?inline=0',
                      info.name || 'regulamento-interno.pdf',
                    )
                  }
                >
                  <Download className="mr-1.5 h-3.5 w-3.5" />
                  Descarregar
                </Button>
                {canManage && (
                  <Button
                    size="sm"
                    variant="ghost"
                    className="text-destructive hover:text-destructive ml-auto"
                    disabled={deleteMutation.isPending}
                    onClick={() => deleteMutation.mutate()}
                  >
                    {deleteMutation.isPending ? (
                      <Loader2 className="mr-1.5 h-3.5 w-3.5 animate-spin" />
                    ) : (
                      <Trash2 className="mr-1.5 h-3.5 w-3.5" />
                    )}
                    Remover
                  </Button>
                )}
              </div>
            </div>
          ) : (
            <div className="rounded-lg border border-dashed border-border p-4 text-center text-xs text-muted-foreground">
              Nenhum regulamento interno foi carregado ainda para esta empresa.
            </div>
          )}

          {canManage && (
            <div className="space-y-2">
              <div
                onDragOver={(e) => {
                  e.preventDefault()
                  setIsDragging(true)
                }}
                onDragLeave={() => setIsDragging(false)}
                onDrop={(e) => {
                  e.preventDefault()
                  setIsDragging(false)
                  handleFilePick(e.dataTransfer.files?.[0] ?? null)
                }}
                onClick={() => inputRef.current?.click()}
                className={`flex cursor-pointer flex-col items-center justify-center rounded-lg border-2 border-dashed px-4 py-6 text-center transition-colors ${
                  isDragging
                    ? 'border-primary bg-primary/5'
                    : 'border-border bg-muted/20 hover:bg-muted/40'
                }`}
              >
                <UploadCloud className="h-7 w-7 text-muted-foreground mb-1.5" />
                <p className="text-xs font-medium text-foreground">
                  {selectedFile
                    ? selectedFile.name
                    : info?.exists
                      ? 'Clique ou arraste para substituir o regulamento interno'
                      : 'Clique ou arraste o regulamento interno aqui'}
                </p>
                <p className="text-[11px] text-muted-foreground mt-0.5">
                  {selectedFile ? formatBytes(selectedFile.size) : acceptedMimeHint}
                </p>
                <input
                  ref={inputRef}
                  type="file"
                  accept=".pdf,.doc,.docx,image/*"
                  className="hidden"
                  onChange={(e) => handleFilePick(e.target.files?.[0] ?? null)}
                />
              </div>
            </div>
          )}
        </div>

        <DialogFooter className="gap-2">
          <Button variant="outline" onClick={() => onOpenChange(false)}>
            Fechar
          </Button>
          {canManage && (
            <Button
              disabled={!selectedFile || uploadMutation.isPending}
              onClick={() => uploadMutation.mutate()}
            >
              {uploadMutation.isPending && <Loader2 className="mr-2 h-4 w-4 animate-spin" />}
              {info?.exists ? 'Substituir Documento' : 'Guardar Documento'}
            </Button>
          )}
        </DialogFooter>
      </DialogContent>
    </Dialog>
  )
}
