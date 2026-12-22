import { useRef, useState } from 'react'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { CheckCircle2, Download, Eye, FileText, Loader2, Trash2, Upload } from 'lucide-react'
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
import type { EmployeeDocument, Paginated } from '@/types'

function isImageDoc(doc: EmployeeDocument): boolean {
  const mime = (doc.mime_type ?? '').toLowerCase()
  const target = (doc.original_name ?? doc.file_url ?? '').toLowerCase()
  return mime.startsWith('image/') || /\.(png|jpe?g|webp|gif|bmp)(\?|$)/.test(target)
}

function isPdfDoc(doc: EmployeeDocument): boolean {
  const mime = (doc.mime_type ?? '').toLowerCase()
  const target = (doc.original_name ?? doc.file_url ?? '').toLowerCase()
  return mime === 'application/pdf' || /\.pdf(\?|$)/.test(target)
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
  const [docType, setDocType] = useState('other')
  const [expiryDate, setExpiryDate] = useState('')
  const [file, setFile] = useState<File | null>(null)
  const fileRef = useRef<HTMLInputElement>(null)

  const query = useQuery({
    queryKey: ['documents', 'employee', employeeId],
    queryFn: () => api.get<Paginated<EmployeeDocument>>('documents', { employee_id: employeeId, per_page: 100 }),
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
    <div className="space-y-5">
      <div className="flex flex-wrap items-center justify-between gap-3">
        <div className="rounded-lg border border-border bg-muted/20 px-4 py-2.5">
          <p className="text-[11px] uppercase text-muted-foreground">Documentos do Funcionário</p>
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
          <CardContent className="py-10 text-center space-y-2">
            <FileText className="mx-auto h-8 w-8 text-muted-foreground/50" />
            <p className="text-sm font-medium">Nenhum documento registado para este funcionário</p>
          </CardContent>
        </Card>
      ) : (
        <div className="space-y-2.5">
          {docs.map((doc) => {
            const img = isImageDoc(doc)
            const pdf = isPdfDoc(doc)
            return (
              <Card key={doc.id}>
                <CardContent className="flex flex-wrap items-center justify-between gap-3 p-3.5">
                  <div className="flex items-center gap-3 min-w-0 flex-1">
                    <button
                      type="button"
                      onClick={() => doc.file_url && setPreviewDoc(doc)}
                      className="h-14 w-14 shrink-0 overflow-hidden rounded-md border bg-muted/30 flex items-center justify-center hover:border-primary transition-colors"
                      title="Pré-visualizar documento"
                    >
                      {img && doc.file_url ? (
                        <img
                          src={doc.file_url}
                          alt={doc.name}
                          className="h-full w-full object-cover"
                        />
                      ) : pdf ? (
                        <div className="flex flex-col items-center justify-center text-red-600">
                          <FileText className="h-5 w-5" />
                          <span className="text-[9px] font-bold">PDF</span>
                        </div>
                      ) : (
                        <FileText className="h-5 w-5 text-muted-foreground" />
                      )}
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
            )
          })}
        </div>
      )}

      <Dialog open={previewDoc !== null} onOpenChange={(open) => { if (!open) setPreviewDoc(null) }}>
        <DialogContent className="sm:max-w-4xl max-h-[90vh] flex flex-col">
          <DialogHeader>
            <DialogTitle className="truncate">{previewDoc?.name ?? 'Pré-visualização'}</DialogTitle>
            <DialogDescription>
              {previewDoc?.document_type}
              {previewDoc?.expiry_date ? ` · Validade: ${previewDoc.expiry_date}` : ''}
            </DialogDescription>
          </DialogHeader>
          <div className="flex-1 min-h-[420px] max-h-[65vh] overflow-auto rounded-md border bg-muted/20 flex items-center justify-center p-2">
            {previewDoc?.file_url && isImageDoc(previewDoc) ? (
              <img
                src={previewDoc.file_url}
                alt={previewDoc.name}
                className="max-h-[62vh] w-auto object-contain rounded"
              />
            ) : previewDoc?.file_url && isPdfDoc(previewDoc) ? (
              <iframe
                src={previewDoc.file_url}
                title={previewDoc.name}
                className="w-full h-[62vh] rounded border-0 bg-white"
              />
            ) : (
              <div className="text-center space-y-3 py-8">
                <FileText className="mx-auto h-10 w-10 text-muted-foreground" />
                <p className="text-sm text-muted-foreground">
                  Pré-visualização direta indisponível para este formato de ficheiro.
                </p>
                {previewDoc?.file_url && (
                  <Button asChild variant="outline" size="sm">
                    <a href={previewDoc.file_url} target="_blank" rel="noreferrer">
                      <Download className="mr-1.5 h-4 w-4" />
                      Abrir / Transferir
                    </a>
                  </Button>
                )}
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
        <DialogContent className="sm:max-w-md">
          <DialogHeader>
            <DialogTitle>Adicionar Documento</DialogTitle>
            <DialogDescription>Carregue um documento diretamente para a ficha deste funcionário.</DialogDescription>
          </DialogHeader>
          <div className="space-y-4">
            <div className="space-y-1.5">
              <Label>Nome *</Label>
              <Input value={name} onChange={(e) => setName(e.target.value)} placeholder="Ex: Bilhete de Identidade" />
            </div>
            <div className="space-y-1.5">
              <Label>Tipo</Label>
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
              <Label>Data de Validade (opcional)</Label>
              <Input type="date" value={expiryDate} onChange={(e) => setExpiryDate(e.target.value)} />
            </div>
            <div className="space-y-1.5">
              <Label>Ficheiro *</Label>
              <Input
                ref={fileRef}
                type="file"
                onChange={(e) => {
                  const f = e.target.files?.[0] ?? null
                  setFile(f)
                  if (f && !name.trim()) setName(f.name.replace(/\.[^/.]+$/, ''))
                }}
              />
            </div>
          </div>
          <DialogFooter>
            <Button type="button" variant="outline" onClick={() => setUploadOpen(false)}>Cancelar</Button>
            <Button type="button" disabled={!file || uploadMutation.isPending} onClick={() => uploadMutation.mutate()}>
              {uploadMutation.isPending && <Loader2 className="mr-2 h-4 w-4 animate-spin" />}
              Carregar
            </Button>
          </DialogFooter>
        </DialogContent>
      </Dialog>
    </div>
  )
}
