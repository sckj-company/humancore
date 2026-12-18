import { useRef, useState } from 'react'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { CheckCircle2, Download, FileText, Loader2, Trash2, Upload } from 'lucide-react'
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

export function EmployeeDocumentsPanel({
  employeeId,
  canManage = true,
}: {
  employeeId: number
  canManage?: boolean
}) {
  const qc = useQueryClient()
  const [uploadOpen, setUploadOpen] = useState(false)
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
      qc.invalidateQueries({ queryKey: ['employees', String(employeeId)] })
    },
    onError: (e) => toast.error(getApiErrorMessage(e, 'Erro ao carregar documento.')),
  })

  const deleteMutation = useMutation({
    mutationFn: (docId: number) => api.delete(`documents/${docId}`),
    onSuccess: () => {
      toast.success('Documento removido.')
      qc.invalidateQueries({ queryKey: ['documents'] })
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
          {docs.map((doc) => (
            <Card key={doc.id}>
              <CardContent className="flex flex-wrap items-center justify-between gap-3 p-4">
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
                <div className="flex items-center gap-1.5">
                  {doc.file_url && (
                    <Button asChild variant="outline" size="sm" className="h-8 gap-1">
                      <a href={doc.file_url} target="_blank" rel="noreferrer">
                        <Download className="h-3.5 w-3.5" />
                        Abrir
                      </a>
                    </Button>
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
