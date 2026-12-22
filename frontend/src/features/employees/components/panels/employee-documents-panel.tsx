import { useRef, useState } from 'react'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import {
  CheckCircle2,
  Download,
  Eye,
  FileAudio,
  FileText,
  Loader2,
  Trash2,
  Upload,
  UploadCloud,
  X,
} from 'lucide-react'
import { toast } from 'sonner'
import { api, getApiErrorMessage } from '@/lib/api'
import { Badge } from '@/components/ui/badge'
import { Button } from '@/components/ui/button'
import { Card, CardContent } from '@/components/ui/card'
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog'
import { Input } from '@/components/ui/input'
import { Label } from '@/components/ui/label'
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select'
import { ErrorState, LoadingState } from '@/components/shared/page-header'
import type { DocxPreviewResponse, EmployeeDocument, Paginated } from '@/types'

type PreviewKind = 'image' | 'pdf' | 'docx' | 'office' | 'video' | 'audio' | 'text' | 'other'

function getDocPreviewKind(doc: EmployeeDocument): PreviewKind {
  const mime = (doc.mime_type ?? '').toLowerCase()
  const target = (doc.original_name ?? doc.file_url ?? '').toLowerCase().split('?')[0]
  if (mime.startsWith('image/') || /\.(png|jpe?g|webp|gif|bmp|svg|jfif)$/.test(target)) return 'image'
  if (mime === 'application/pdf' || target.endsWith('.pdf')) return 'pdf'
  if (
    mime === 'application/vnd.openxmlformats-officedocument.wordprocessingml.document'
    || target.endsWith('.docx')
  ) return 'docx'
  if (/\.(doc|xlsx?|xls|pptx?|ppt|odt|ods|odp)$/.test(target)) return 'office'
  if (mime.startsWith('video/') || /\.(mp4|webm|mov|ogg)$/.test(target)) return 'video'
  if (mime.startsWith('audio/') || /\.(mp3|wav|m4a|aac|flac)$/.test(target)) return 'audio'
  if (mime.startsWith('text/') || /\.(txt|csv|json|xml|md)$/.test(target)) return 'text'
  return 'other'
}

function formatBytes(bytes: number): string {
  if (!bytes) return '0 B'
  if (bytes < 1024) return `${bytes} B`
  if (bytes < 1024 * 1024) return `${(bytes / 1024).toFixed(1)} KB`
  return `${(bytes / (1024 * 1024)).toFixed(2)} MB`
}

function DocThumbBadge({ doc }: { doc: EmployeeDocument }) {
  const kind = getDocPreviewKind(doc)
  const docxThumb = useQuery({
    queryKey: ['document-preview-docx', doc.id],
    queryFn: () => api.get<DocxPreviewResponse>(`documents/${doc.id}/preview`),
    enabled: Boolean(doc.file_url && kind === 'docx'),
    retry: false,
    staleTime: 5 * 60 * 1000,
  })

  if (kind === 'image' && doc.file_url) {
    return <img src={doc.file_url} alt={doc.name} className="h-full w-full object-cover" />
  }
  if (kind === 'pdf' && doc.file_url) {
    return (
      <div className="relative h-full w-full overflow-hidden bg-white">
        <iframe
          src={`${doc.file_url}#toolbar=0&navpanes=0&scrollbar=0&view=FitH`}
          title={doc.name}
          tabIndex={-1}
          loading="lazy"
          className="pointer-events-none absolute left-0 top-0 h-[420px] w-[320px] origin-top-left scale-[0.25] border-0 bg-white"
        />
        <span className="pointer-events-none absolute bottom-1 right-1 rounded bg-red-600/90 px-1 py-0.5 text-[8px] font-bold text-white shadow-xs">
          PDF
        </span>
      </div>
    )
  }
  if (kind === 'docx' && doc.file_url) {
    return (
      <div className="relative h-full w-full overflow-hidden bg-white">
        {docxThumb.data?.html ? (
          <div
            className="pointer-events-none absolute left-0 top-0 h-[420px] w-[320px] origin-top-left scale-[0.25] overflow-hidden bg-white p-3 text-[11px] leading-snug text-slate-900"
            dangerouslySetInnerHTML={{ __html: docxThumb.data.html }}
          />
        ) : (
          <iframe
            src={`https://docs.google.com/gview?embedded=true&url=${encodeURIComponent(doc.file_url)}`}
            title={doc.name}
            tabIndex={-1}
            loading="lazy"
            className="pointer-events-none absolute left-0 top-0 h-[420px] w-[320px] origin-top-left scale-[0.25] border-0 bg-white"
          />
        )}
        <span className="pointer-events-none absolute bottom-1 right-1 rounded bg-blue-600/90 px-1 py-0.5 text-[8px] font-bold text-white shadow-xs">
          DOC
        </span>
      </div>
    )
  }
  if (kind === 'office' && doc.file_url) {
    return (
      <div className="relative h-full w-full overflow-hidden bg-white">
        <iframe
          src={`https://docs.google.com/gview?embedded=true&url=${encodeURIComponent(doc.file_url)}`}
          title={doc.name}
          tabIndex={-1}
          loading="lazy"
          className="pointer-events-none absolute left-0 top-0 h-[420px] w-[320px] origin-top-left scale-[0.25] border-0 bg-white"
        />
        <span className="pointer-events-none absolute bottom-1 right-1 rounded bg-emerald-600/90 px-1 py-0.5 text-[8px] font-bold text-white shadow-xs">
          DOC
        </span>
      </div>
    )
  }
  if (kind === 'text' && doc.file_url) {
    return (
      <div className="relative h-full w-full overflow-hidden bg-white">
        <iframe
          src={doc.file_url}
          title={doc.name}
          tabIndex={-1}
          loading="lazy"
          className="pointer-events-none absolute left-0 top-0 h-[420px] w-[320px] origin-top-left scale-[0.25] border-0 bg-white"
        />
        <span className="pointer-events-none absolute bottom-1 right-1 rounded bg-slate-700/90 px-1 py-0.5 text-[8px] font-bold text-white shadow-xs">
          TXT
        </span>
      </div>
    )
  }
  if (kind === 'video' && doc.file_url) {
    return <video src={doc.file_url} muted preload="metadata" className="h-full w-full object-cover" />
  }
  if (kind === 'audio') return <FileAudio className="h-6 w-6 text-amber-600" />
  return <FileText className="h-6 w-6 text-muted-foreground" />
}

export function EmployeeDocumentsPanel({
  employeeId,
  canManage = true,
}: {
  employeeId: number
  canManage?: boolean
}) {
  const qc = useQueryClient()
  const [uploadOpen, setUploadOpen] = useState(false)
  const [previewDoc, setPreviewDoc] = useState<EmployeeDocument | null>(null)
  const [name, setName] = useState('')
  const [docType, setDocType] = useState('id_document')
  const [expiryDate, setExpiryDate] = useState('')
  const [file, setFile] = useState<File | null>(null)
  const fileRef = useRef<HTMLInputElement>(null)

  const query = useQuery({
    queryKey: ['documents', 'employee', employeeId],
    queryFn: () => api.get<Paginated<EmployeeDocument>>('documents', { employee_id: employeeId, per_page: 100 }),
  })

  const previewKind = previewDoc ? getDocPreviewKind(previewDoc) : 'other'
  const docxQuery = useQuery({
    queryKey: ['document-preview-docx', previewDoc?.id],
    queryFn: () => api.get<DocxPreviewResponse>(`documents/${previewDoc!.id}/preview`),
    enabled: Boolean(previewDoc && previewKind === 'docx'),
    retry: false,
  })

  const docs = query.data?.data ?? []

  const uploadMutation = useMutation({
    mutationFn: () => {
      if (!file) throw new Error('Selecione um ficheiro.')
      const fd = new FormData()
      fd.append('file', file)
      fd.append('name', name.trim() || file.name)
      fd.append('document_type', docType)
      if (expiryDate) fd.append('expiry_date', expiryDate)
      return api.upload(`employees/${employeeId}/documents`, fd)
    },
    onSuccess: () => {
      toast.success('Documento carregado com sucesso.')
      setUploadOpen(false)
      setName('')
      setFile(null)
      setExpiryDate('')
      if (fileRef.current) fileRef.current.value = ''
      qc.invalidateQueries({ queryKey: ['documents'] })
      qc.invalidateQueries({ queryKey: ['employee-documents', String(employeeId)] })
      qc.invalidateQueries({ queryKey: ['employees', String(employeeId)] })
    },
    onError: (e) => toast.error(getApiErrorMessage(e, 'Erro ao carregar documento.')),
  })

  const deleteMutation = useMutation({
    mutationFn: (docId: number) => api.delete(`documents/${docId}`),
    onSuccess: () => {
      toast.success('Documento removido.')
      qc.invalidateQueries({ queryKey: ['documents'] })
      qc.invalidateQueries({ queryKey: ['employee-documents', String(employeeId)] })
    },
    onError: (e) => toast.error(getApiErrorMessage(e, 'Erro ao remover documento.')),
  })

  if (query.isLoading) return <LoadingState />
  if (query.isError) return <ErrorState message="Não foi possível carregar os documentos deste funcionário." onRetry={() => query.refetch()} />

  return (
    <div className="space-y-4">
      <div className="flex flex-wrap items-center justify-between gap-3">
        <div className="rounded-lg border border-border bg-muted/20 px-4 py-2">
          <p className="text-[11px] uppercase text-muted-foreground">Total de Documentos</p>
          <p className="text-lg font-bold">{docs.length}</p>
        </div>
        {canManage && (
          <Button size="sm" className="gap-1.5" onClick={() => setUploadOpen(true)}>
            <Upload className="h-4 w-4" />
            Adicionar Documento
          </Button>
        )}
      </div>

      {docs.length === 0 ? (
        <Card className="border-dashed">
          <CardContent className="py-8 text-center space-y-2">
            <FileText className="mx-auto h-8 w-8 text-muted-foreground/50" />
            <p className="text-sm font-medium">Nenhum documento registado para este funcionário</p>
          </CardContent>
        </Card>
      ) : (
        <div className="space-y-2.5">
          {docs.map((doc) => (
            <Card key={doc.id}>
              <CardContent className="flex flex-wrap items-center justify-between gap-3 p-3.5">
                <div className="flex items-center gap-3 min-w-0 flex-1">
                  <button
                    type="button"
                    onClick={() => doc.file_url && setPreviewDoc(doc)}
                    className="h-24 w-20 shrink-0 overflow-hidden rounded-lg border bg-white shadow-xs flex items-center justify-center hover:border-primary hover:shadow transition-all"
                    title="Clique para ampliar a pré-visualização"
                  >
                    <DocThumbBadge doc={doc} />
                  </button>
                  <div className="space-y-1 min-w-0">
                    <div className="flex flex-wrap items-center gap-2">
                      <span className="font-medium text-sm truncate">{doc.name}</span>
                      <Badge variant="outline" className="text-[11px]">{doc.document_type}</Badge>
                      {doc.is_verified && (
                        <Badge className="bg-emerald-600 text-white text-[11px] gap-1">
                          <CheckCircle2 className="h-3 w-3" />
                          Verificado
                        </Badge>
                      )}
                    </div>
                    <p className="text-xs text-muted-foreground">
                      {doc.expiry_date ? `Validade: ${doc.expiry_date}` : 'Sem data de validade'}
                    </p>
                  </div>
                </div>
                <div className="flex items-center gap-1.5">
                  {doc.file_url && (
                    <>
                      <Button
                        type="button"
                        variant="outline"
                        size="sm"
                        className="h-8 gap-1"
                        onClick={() => setPreviewDoc(doc)}
                      >
                        <Eye className="h-3.5 w-3.5" />
                        Preview
                      </Button>
                      <Button asChild variant="outline" size="sm" className="h-8 gap-1">
                        <a href={doc.file_url} target="_blank" rel="noreferrer">
                          <Download className="h-3.5 w-3.5" />
                          Abrir
                        </a>
                      </Button>
                    </>
                  )}
                  {canManage && (
                    <Button
                      type="button"
                      variant="ghost"
                      size="icon-sm"
                      disabled={deleteMutation.isPending}
                      onClick={() => deleteMutation.mutate(doc.id)}
                    >
                      <Trash2 className="h-4 w-4 text-destructive" />
                    </Button>
                  )}
                </div>
              </CardContent>
            </Card>
          ))}
        </div>
      )}

      <Dialog open={previewDoc !== null} onOpenChange={(open) => { if (!open) setPreviewDoc(null) }}>
        <DialogContent className="sm:max-w-5xl max-h-[92vh] flex flex-col">
          <DialogHeader>
            <DialogTitle className="truncate">{previewDoc?.name ?? 'Pré-visualização'}</DialogTitle>
            <DialogDescription>
              {previewDoc?.document_type}
              {previewDoc?.original_name ? ` · ${previewDoc.original_name}` : ''}
              {previewDoc?.expiry_date ? ` · Validade: ${previewDoc.expiry_date}` : ''}
            </DialogDescription>
          </DialogHeader>
          <div className="flex-1 min-h-[460px] max-h-[68vh] overflow-auto rounded-lg border bg-muted/20 flex items-center justify-center p-2">
            {previewDoc?.file_url && previewKind === 'image' && (
              <img src={previewDoc.file_url} alt={previewDoc.name} className="max-h-[64vh] w-auto object-contain rounded" />
            )}
            {previewDoc?.file_url && previewKind === 'pdf' && (
              <iframe src={previewDoc.file_url} title={previewDoc.name} className="w-full h-[64vh] rounded border-0 bg-white" />
            )}
            {previewDoc?.file_url && previewKind === 'docx' && (
              docxQuery.isLoading ? (
                <div className="flex items-center gap-2 text-sm text-muted-foreground">
                  <Loader2 className="h-5 w-5 animate-spin" /> A carregar pré-visualização do documento...
                </div>
              ) : docxQuery.data?.html ? (
                <div
                  className="w-full h-[64vh] overflow-auto rounded bg-white p-6 text-slate-900 prose max-w-none"
                  dangerouslySetInnerHTML={{ __html: docxQuery.data.html }}
                />
              ) : (
                <iframe
                  src={`https://docs.google.com/gview?embedded=true&url=${encodeURIComponent(previewDoc.file_url)}`}
                  title={previewDoc.name}
                  className="w-full h-[64vh] rounded border-0 bg-white"
                />
              )
            )}
            {previewDoc?.file_url && previewKind === 'office' && (
              <iframe
                src={`https://docs.google.com/gview?embedded=true&url=${encodeURIComponent(previewDoc.file_url)}`}
                title={previewDoc.name}
                className="w-full h-[64vh] rounded border-0 bg-white"
              />
            )}
            {previewDoc?.file_url && previewKind === 'video' && (
              <video src={previewDoc.file_url} controls className="max-h-[64vh] w-full rounded bg-black" />
            )}
            {previewDoc?.file_url && previewKind === 'audio' && (
              <div className="w-full max-w-md p-6 text-center space-y-3">
                <FileAudio className="mx-auto h-12 w-12 text-amber-600" />
                <audio src={previewDoc.file_url} controls className="w-full" />
              </div>
            )}
            {previewDoc?.file_url && previewKind === 'text' && (
              <iframe src={previewDoc.file_url} title={previewDoc.name} className="w-full h-[64vh] rounded border-0 bg-white" />
            )}
            {previewDoc?.file_url && previewKind === 'other' && (
              <div className="text-center space-y-3 py-10">
                <FileText className="mx-auto h-12 w-12 text-muted-foreground" />
                <p className="text-sm font-medium">{previewDoc.original_name || previewDoc.name}</p>
                <p className="text-xs text-muted-foreground">
                  Utilize o botão abaixo para abrir ou transferir este ficheiro.
                </p>
                <Button asChild variant="outline" size="sm">
                  <a href={previewDoc.file_url} target="_blank" rel="noreferrer">
                    <Download className="mr-1.5 h-4 w-4" />
                    Abrir / Transferir
                  </a>
                </Button>
              </div>
            )}
          </div>
          <DialogFooter>
            {previewDoc?.file_url && (
              <Button asChild variant="outline">
                <a href={previewDoc.file_url} target="_blank" rel="noreferrer">
                  <Download className="mr-1.5 h-4 w-4" />
                  Abrir em nova aba
                </a>
              </Button>
            )}
            <Button onClick={() => setPreviewDoc(null)}>Fechar</Button>
          </DialogFooter>
        </DialogContent>
      </Dialog>

      <Dialog open={uploadOpen} onOpenChange={setUploadOpen}>
        <DialogContent className="sm:max-w-lg p-0 overflow-hidden gap-0">
          <DialogHeader className="px-6 py-4 border-b bg-muted/20">
            <DialogTitle className="flex items-center gap-2 text-base">
              <UploadCloud className="h-5 w-5 text-primary" />
              Adicionar Documento ao Funcionário
            </DialogTitle>
            <DialogDescription>
              Carregue um ficheiro (PDF, imagem, Word, Excel, etc.) diretamente para a ficha deste colaborador.
            </DialogDescription>
          </DialogHeader>
          <div className="p-6 space-y-4">
            <input
              ref={fileRef}
              type="file"
              className="hidden"
              onChange={(e) => {
                const f = e.target.files?.[0] ?? null
                setFile(f)
                if (f && !name.trim()) setName(f.name.replace(/\.[^/.]+$/, ''))
              }}
            />

            <button
              type="button"
              onClick={() => fileRef.current?.click()}
              className="w-full rounded-xl border-2 border-dashed border-border bg-muted/15 hover:bg-muted/30 hover:border-primary/60 transition-colors p-6 text-center"
            >
              {file ? (
                <div className="flex items-center justify-between gap-3 text-left">
                  <div className="flex items-center gap-3 min-w-0">
                    <div className="flex h-10 w-10 shrink-0 items-center justify-center rounded-lg bg-primary/10 text-primary">
                      <FileText className="h-5 w-5" />
                    </div>
                    <div className="min-w-0">
                      <p className="text-sm font-medium truncate">{file.name}</p>
                      <p className="text-xs text-muted-foreground">{formatBytes(file.size)}</p>
                    </div>
                  </div>
                  <span
                    role="button"
                    tabIndex={0}
                    onClick={(e) => {
                      e.stopPropagation()
                      setFile(null)
                      if (fileRef.current) fileRef.current.value = ''
                    }}
                    className="rounded-md p-1.5 text-muted-foreground hover:bg-destructive/10 hover:text-destructive"
                  >
                    <X className="h-4 w-4" />
                  </span>
                </div>
              ) : (
                <div className="space-y-1.5">
                  <UploadCloud className="mx-auto h-8 w-8 text-primary/70" />
                  <p className="text-sm font-medium">Clique para selecionar um ficheiro</p>
                  <p className="text-xs text-muted-foreground">PDF, JPG, PNG, DOCX, XLSX ou outros formatos</p>
                </div>
              )}
            </button>

            <div className="grid gap-4 sm:grid-cols-2">
              <div className="space-y-1.5 sm:col-span-2">
                <Label>Nome do Documento *</Label>
                <Input
                  value={name}
                  onChange={(e) => setName(e.target.value)}
                  placeholder="Ex: Bilhete de Identidade"
                />
              </div>
              <div className="space-y-1.5">
                <Label>Tipo de Documento</Label>
                <Select value={docType} onValueChange={setDocType}>
                  <SelectTrigger><SelectValue /></SelectTrigger>
                  <SelectContent>
                    <SelectItem value="id_document">BI / Identificação</SelectItem>
                    <SelectItem value="contract">Contrato</SelectItem>
                    <SelectItem value="certificate">Certificado</SelectItem>
                    <SelectItem value="criminal_record">Registo Criminal</SelectItem>
                    <SelectItem value="residence_certificate">Atestado de Residência</SelectItem>
                    <SelectItem value="medical">Atestado Médico</SelectItem>
                    <SelectItem value="other">Outro</SelectItem>
                  </SelectContent>
                </Select>
              </div>
              <div className="space-y-1.5">
                <Label>Validade (opcional)</Label>
                <Input type="date" value={expiryDate} onChange={(e) => setExpiryDate(e.target.value)} />
              </div>
            </div>
          </div>
          <DialogFooter className="px-6 py-4 border-t bg-muted/15">
            <Button type="button" variant="outline" onClick={() => setUploadOpen(false)}>Cancelar</Button>
            <Button
              type="button"
              disabled={!file || uploadMutation.isPending}
              onClick={() => uploadMutation.mutate()}
            >
              {uploadMutation.isPending && <Loader2 className="mr-2 h-4 w-4 animate-spin" />}
              Carregar Documento
            </Button>
          </DialogFooter>
        </DialogContent>
      </Dialog>
    </div>
  )
}
