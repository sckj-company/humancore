import { useEffect, useState, type ChangeEvent } from 'react'
import { useSearchParams } from 'react-router-dom'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { useTranslation } from 'react-i18next'
import { FileText, Upload, Download, Trash2, Loader2, Paperclip, Eye, ZoomIn, ZoomOut, RotateCcw, ExternalLink } from 'lucide-react'
import { toast } from 'sonner'
import { api, getApiErrorMessage, type ApiResponse } from '@/lib/api'
import { cloudinaryAttachmentUrl } from '@/lib/cloudinary'
import { compressImageIfNeeded } from '@/lib/file-upload'
import { useAuthStore, hasAnyRole } from '@/stores/auth-store'
import { Card, CardContent } from '@/components/ui/card'
import { Button } from '@/components/ui/button'
import { Badge } from '@/components/ui/badge'
import { Input } from '@/components/ui/input'
import { Label } from '@/components/ui/label'
import { Textarea } from '@/components/ui/textarea'
import { Progress } from '@/components/ui/progress'
import {
  Dialog,
  DialogContent,
  DialogDescription,
  DialogFooter,
  DialogHeader,
  DialogTitle,
  DialogTrigger,
} from '@/components/ui/dialog'
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select'
import { Checkbox } from '@/components/ui/checkbox'
import { PageHeader, LoadingState, EmptyState, ErrorState } from '@/components/shared/page-header'
import { PaginationBar } from '@/components/shared/pagination-bar'
import { EmployeeCombobox } from '@/components/shared/employee-combobox'
import { ReportExportBar } from '@/components/shared/report-export-bar'
import { DocumentSignaturesButton } from '@/features/signatures/mobile-signature-dialog'
import type { EmployeeDocument, Paginated } from '@/types'

const DOC_TYPES = ['id_card_front', 'id_card_back', 'id', 'contract', 'certification', 'medical', 'tax', 'bank', 'education', 'other']

export function DocumentsPage({ embeddedEmployee }: { embeddedEmployee?: { id: number; full_name: string } } = {}) {
  const { t } = useTranslation()
  const [searchParams, setSearchParams] = useSearchParams()
  const user = useAuthStore((s) => s.user)
  const isHr = hasAnyRole(user, ['super-admin', 'admin', 'hr-manager'])
  const [employeeFilter, setEmployeeFilter] = useState(() => embeddedEmployee ? String(embeddedEmployee.id) : (searchParams.get('employee_id') ?? ''))
  const [docTypeFilter, setDocTypeFilter] = useState('all')
  const [selectedIds, setSelectedIds] = useState<number[]>([])
  const [previewDoc, setPreviewDoc] = useState<EmployeeDocument | null>(null)

  const [page, setPage] = useState(1)
  const [perPage, setPerPage] = useState(30)

  useEffect(() => {
    setEmployeeFilter(embeddedEmployee ? String(embeddedEmployee.id) : (searchParams.get('employee_id') ?? ''))
    setPage(1)
  }, [embeddedEmployee, searchParams])

  useEffect(() => {
    setPage(1)
  }, [employeeFilter, docTypeFilter])

  const params: Record<string, string | number> = { page, per_page: perPage }
  if (employeeFilter) params.employee_id = Number(employeeFilter)
  if (docTypeFilter !== 'all') params.document_type = docTypeFilter

  const { data, isLoading, isError, refetch } = useQuery({
    queryKey: ['documents', params],
    queryFn: () => api.get<Paginated<EmployeeDocument>>('documents', params),
  })

  const rows = data?.data ?? []
  const allIds = rows.map((r) => r.id)
  const allSelected = allIds.length > 0 && allIds.every((id) => selectedIds.includes(id))
  const toggleAll = () => {
    setSelectedIds((prev) => (allSelected ? prev.filter((id) => !allIds.includes(id)) : [...new Set([...prev, ...allIds])]))
  }
  const toggleOne = (id: number) => {
    setSelectedIds((prev) => (prev.includes(id) ? prev.filter((x) => x !== id) : [...prev, id]))
  }

  return (
    <div className="space-y-6">
      {!embeddedEmployee ? (
        <PageHeader
          title={t('documents.title')}
          description={t('documents.description')}
          actions={
            <div className="flex flex-wrap items-center gap-2">
              <ReportExportBar
                endpoint="documents/report.pdf"
                filenamePrefix="relatorio-documentos"
                selectedIds={selectedIds}
                onClearSelection={() => setSelectedIds([])}
                filters={{
                  employee_id: employeeFilter ? Number(employeeFilter) : undefined,
                  document_type: docTypeFilter !== 'all' ? docTypeFilter : undefined,
                }}
              />
              {isHr ? <UploadDialog refetch={refetch} defaultEmployeeId={employeeFilter ? Number(employeeFilter) : undefined} /> : undefined}
            </div>
          }
        />
      ) : (
        <div className="flex flex-wrap items-center justify-end gap-2">
          <ReportExportBar
            endpoint="documents/report.pdf"
            filenamePrefix="relatorio-documentos"
            selectedIds={selectedIds}
            onClearSelection={() => setSelectedIds([])}
            filters={{
              employee_id: embeddedEmployee.id,
              document_type: docTypeFilter !== 'all' ? docTypeFilter : undefined,
            }}
          />
          {isHr ? <UploadDialog refetch={refetch} /> : undefined}
        </div>
      )}

      {isHr && (
        <Card>
          <CardContent className="flex flex-wrap items-end gap-3 pt-6">
            {!embeddedEmployee && (
              <div className="w-[260px] space-y-1.5">
                <Label className="text-xs">{t('documents.employee')}</Label>
                <EmployeeCombobox
                  allowAll
                  value={employeeFilter}
                  onChange={(v) => {
                    setEmployeeFilter(v)
                    const next = new URLSearchParams(searchParams)
                    if (v) next.set('employee_id', v)
                    else next.delete('employee_id')
                    setSearchParams(next, { replace: true })
                  }}
                />
              </div>
            )}
            <div className="space-y-1.5">
              <Label className="text-xs">{t('documents.type')}</Label>
              <Select value={docTypeFilter} onValueChange={setDocTypeFilter}>
                <SelectTrigger className="w-[190px]"><SelectValue /></SelectTrigger>
                <SelectContent>
                  <SelectItem value="all">{t('common.all')}</SelectItem>
                  {DOC_TYPES.map((dt) => (
                    <SelectItem key={dt} value={dt}>{t(`documents.types.${dt}`, { defaultValue: dt })}</SelectItem>
                  ))}
                </SelectContent>
              </Select>
            </div>
          </CardContent>
        </Card>
      )}

      {isLoading && <LoadingState />}
      {isError && <ErrorState message={t('documents.loadError')} onRetry={refetch} />}

      {data && data.data.length === 0 && (
        <EmptyState
          title={t('documents.emptyTitle')}
          description={t('documents.emptyDescription')}
          action={
            isHr ? (
              <UploadDialog refetch={refetch}>
                <Button><Upload className="mr-2 h-4 w-4" /> {t('documents.upload')}</Button>
              </UploadDialog>
            ) : undefined
          }
        />
      )}

      {data && data.data.length > 0 && (
        <Card>
          <CardContent className="p-0">
            <div className="overflow-x-auto">
              <table className="w-full">
                <thead className="border-b border-border bg-muted/30 text-left text-xs uppercase text-muted-foreground">
                  <tr>
                    <th className="w-10 px-4 py-3">
                      <Checkbox checked={allSelected} onCheckedChange={toggleAll} aria-label="Selecionar todos" />
                    </th>
                    <th className="px-6 py-3 font-medium">{t('documents.document')}</th>
                    {isHr && <th className="px-6 py-3 font-medium">{t('documents.employee')}</th>}
                    <th className="px-6 py-3 font-medium">{t('documents.type')}</th>
                    <th className="px-6 py-3 font-medium text-right">{t('documents.size')}</th>
                    <th className="px-6 py-3 font-medium text-right">{t('documents.expiry')}</th>
                    <th className="px-6 py-3 font-medium text-right">{t('common.actions')}</th>
                  </tr>
                </thead>
                <tbody className="divide-y divide-border text-sm">
                  {data.data.map((d) => (
                    <tr key={d.id} className="transition-colors hover:bg-muted/30">
                      <td className="px-4 py-3">
                        <Checkbox
                          checked={selectedIds.includes(d.id)}
                          onCheckedChange={() => toggleOne(d.id)}
                          aria-label={`Selecionar ${d.name}`}
                        />
                      </td>
                      <td className="px-6 py-3">
                        <div className="flex items-center gap-3">
                          <div className="flex h-9 w-9 items-center justify-center rounded-md bg-primary/10">
                            <FileText className="h-4 w-4 text-primary" />
                          </div>
                          <div>
                            <p className="font-medium">{d.name}</p>
                            {d.is_confidential && (
                              <Badge variant="secondary" className="mt-0.5">{t('documents.confidential')}</Badge>
                            )}
                          </div>
                        </div>
                      </td>
                      {isHr && (
                        <td className="px-6 py-3">
                          <p className="font-medium">{d.employee?.full_name ?? `#${d.employee_id}`}</p>
                          <p className="text-xs text-muted-foreground">{d.employee?.employee_code}</p>
                        </td>
                      )}
                      <td className="px-6 py-3 text-muted-foreground">{t(`documents.types.${d.document_type}`, { defaultValue: d.document_type })}</td>
                      <td className="px-6 py-3 text-right font-mono text-muted-foreground">{d.size_label ?? '—'}</td>
                      <td className="px-6 py-3 text-right">
                        {d.is_expired ? (
                          <Badge className="bg-destructive/10 text-destructive" variant="secondary">{t('documents.expired')}</Badge>
                        ) : d.is_expiring ? (
                          <Badge className="bg-warning/10 text-warning" variant="secondary">{d.expiry_date}</Badge>
                        ) : d.expiry_date ? (
                          <span className="text-xs text-muted-foreground">{d.expiry_date}</span>
                        ) : (
                          <span className="text-xs text-muted-foreground">—</span>
                        )}
                      </td>
                      <td className="px-6 py-3">
                        <div className="flex items-center justify-end gap-1">
                          <Button
                            variant="ghost"
                            size="icon-sm"
                            title="Visualizar documento"
                            onClick={() => setPreviewDoc(d)}
                          >
                            <Eye className="h-4 w-4 text-primary" />
                          </Button>
                          <DocumentSignaturesButton
                            signableType="employee_document"
                            signableId={d.id}
                            documentTitle={d.name}
                            compact
                          />
                          <DownloadButton doc={d} />
                          {isHr && <DeleteButton doc={d} />}
                        </div>
                      </td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
            <PaginationBar
              meta={data.meta}
              page={page}
              onPageChange={setPage}
              perPage={perPage}
              onPerPageChange={setPerPage}
            />
          </CardContent>
        </Card>
      )}

      <DocumentPreviewDialog doc={previewDoc} onClose={() => setPreviewDoc(null)} />
    </div>
  )
}

function getPreviewKind(doc: EmployeeDocument | null): 'docx' | 'image' | 'pdf' | 'other' {
  if (!doc) return 'other'
  const name = (doc.original_name ?? doc.name ?? '').toLowerCase()
  const path = ((doc as { file_path?: string | null; file_url?: string | null }).file_path ?? doc.file_url ?? '')
    .split('?')[0]
    .toLowerCase()
  const mime = (doc.mime_type ?? '').toLowerCase()
  if (name.endsWith('.docx') || path.endsWith('.docx') || mime.includes('wordprocessingml')) return 'docx'
  if (
    mime.startsWith('image/') ||
    /\.(png|jpe?g|webp|gif|bmp|svg|jfif)$/.test(name) ||
    /\.(png|jpe?g|webp|gif|bmp|svg|jfif)$/.test(path)
  ) {
    return 'image'
  }
  if (mime === 'application/pdf' || name.endsWith('.pdf') || path.endsWith('.pdf')) return 'pdf'
  return 'other'
}

function DocumentPreviewDialog({
  doc,
  onClose,
}: {
  doc: EmployeeDocument | null
  onClose: () => void
}) {
  const [zoom, setZoom] = useState(100)
  const [blobUrl, setBlobUrl] = useState<string | null>(null)
  const [blobError, setBlobError] = useState<string | null>(null)
  const [blobLoading, setBlobLoading] = useState(false)

  const kind = getPreviewKind(doc)

  useEffect(() => {
    setZoom(100)
  }, [doc?.id])

  const docxQuery = useQuery({
    queryKey: ['document-preview-docx', doc?.id],
    queryFn: () => api.get<{ html: string; format: string }>(`documents/${doc!.id}/preview`),
    enabled: Boolean(doc && kind === 'docx'),
    retry: false,
  })

  useEffect(() => {
    if (!doc || (kind !== 'image' && kind !== 'pdf')) {
      setBlobUrl(null)
      setBlobError(null)
      setBlobLoading(false)
      return
    }

    let cancelled = false
    let activeObjectUrl: string | null = null
    setBlobLoading(true)
    setBlobError(null)
    setBlobUrl(null)

    api
      .fetchBlob(`documents/${doc.id}/download`, { inline: 1 })
      .then((blob) => {
        if (cancelled) return
        activeObjectUrl = URL.createObjectURL(blob)
        setBlobUrl(activeObjectUrl)
      })
      .catch((err) => {
        if (cancelled) return
        setBlobError(getApiErrorMessage(err, 'Não foi possível pré-visualizar o documento.'))
      })
      .finally(() => {
        if (!cancelled) setBlobLoading(false)
      })

    return () => {
      cancelled = true
      if (activeObjectUrl) {
        URL.revokeObjectURL(activeObjectUrl)
      }
    }
  }, [doc, kind])

  return (
    <Dialog open={Boolean(doc)} onOpenChange={(open) => { if (!open) onClose() }}>
      <DialogContent className="sm:max-w-5xl w-[95vw] max-h-[92vh] flex flex-col gap-0 p-0 overflow-hidden">
        <DialogHeader className="px-6 py-4 border-b shrink-0 min-w-0">
          <div className="flex flex-wrap items-center justify-between gap-2 pr-8 min-w-0">
            <div className="min-w-0 flex-1">
              <DialogTitle className="truncate">{doc?.name ?? 'Documento'}</DialogTitle>
              <DialogDescription className="truncate">
                {doc?.original_name ?? ''} {doc?.mime_type ? `· ${doc.mime_type}` : ''}
              </DialogDescription>
            </div>
            <div className="flex items-center gap-1 rounded-md border bg-muted/30 p-1 shrink-0">
              <Button
                type="button"
                variant="ghost"
                size="icon-sm"
                title="Diminuir zoom"
                disabled={zoom <= 50}
                onClick={() => setZoom((z) => Math.max(50, z - 25))}
              >
                <ZoomOut className="h-4 w-4" />
              </Button>
              <span className="w-12 text-center text-xs font-mono font-medium">{zoom}%</span>
              <Button
                type="button"
                variant="ghost"
                size="icon-sm"
                title="Aumentar zoom"
                disabled={zoom >= 250}
                onClick={() => setZoom((z) => Math.min(250, z + 25))}
              >
                <ZoomIn className="h-4 w-4" />
              </Button>
              <Button
                type="button"
                variant="ghost"
                size="icon-sm"
                title="Repor zoom (100%)"
                onClick={() => setZoom(100)}
              >
                <RotateCcw className="h-3.5 w-3.5" />
              </Button>
            </div>
          </div>
        </DialogHeader>

        <div className="flex-1 min-h-0 min-w-0 h-[70vh] overflow-auto bg-slate-100 p-4 dark:bg-slate-900/60">
          {kind === 'docx' && (
            docxQuery.isLoading ? (
              <div className="flex h-full items-center justify-center">
                <Loader2 className="h-6 w-6 animate-spin text-primary" />
              </div>
            ) : docxQuery.isError || !docxQuery.data?.html ? (
              <div className="flex h-full flex-col items-center justify-center gap-3 text-center text-sm text-muted-foreground">
                <p>Não foi possível pré-visualizar este ficheiro DOCX.</p>
              </div>
            ) : (
              <div
                className="mx-auto w-full max-w-4xl min-w-0 overflow-x-auto break-words rounded bg-white p-6 text-slate-900 shadow-sm prose prose-sm [&_table]:w-full [&_table]:max-w-full [&_table]:border-collapse [&_td]:break-words [&_th]:break-words [&_img]:max-w-full [&_img]:h-auto [&_pre]:overflow-x-auto"
                style={{ fontSize: `${Math.round((14 * zoom) / 100)}px` }}
                dangerouslySetInnerHTML={{ __html: docxQuery.data.html }}
              />
            )
          )}

          {(kind === 'image' || kind === 'pdf') && (
            blobLoading ? (
              <div className="flex h-full items-center justify-center">
                <Loader2 className="h-6 w-6 animate-spin text-primary" />
              </div>
            ) : blobError || !blobUrl ? (
              <div className="flex h-full flex-col items-center justify-center gap-3 text-center text-sm text-destructive">
                <p>{blobError ?? 'Pré-visualização indisponível.'}</p>
              </div>
            ) : kind === 'image' ? (
              <div className="flex min-h-full items-center justify-center">
                <img
                  src={blobUrl}
                  alt={doc?.name ?? 'Documento'}
                  style={zoom === 100 ? undefined : { width: `${zoom}%`, maxWidth: 'none' }}
                  className={
                    zoom === 100
                      ? 'max-h-full max-w-full object-contain rounded shadow-sm transition-all'
                      : 'rounded shadow-sm transition-all'
                  }
                />
              </div>
            ) : (
              <iframe
                key={`${doc?.id}-${zoom}`}
                src={`${blobUrl}#zoom=${zoom}`}
                title={doc?.name ?? 'PDF'}
                className="h-full w-full rounded border bg-white"
              />
            )
          )}

          {kind === 'other' && (
            <div className="flex h-full flex-col items-center justify-center gap-3 text-center text-sm text-muted-foreground">
              <FileText className="h-10 w-10 text-muted-foreground/60" />
              <p>Pré-visualização direta não suportada para este formato ({doc?.original_name ?? doc?.mime_type}).</p>
            </div>
          )}
        </div>

        <DialogFooter className="px-6 py-3.5 border-t bg-muted/20 shrink-0 gap-2 sm:justify-between">
          {blobUrl ? (
            <Button type="button" variant="outline" size="sm" asChild>
              <a href={blobUrl} target="_blank" rel="noreferrer">
                <ExternalLink className="mr-1.5 h-3.5 w-3.5" />
                Abrir em nova aba
              </a>
            </Button>
          ) : (
            <div />
          )}
          <div className="flex items-center gap-2">
            {doc && <DownloadButton doc={doc} />}
            <Button type="button" variant="outline" onClick={onClose}>
              Fechar
            </Button>
          </div>
        </DialogFooter>
      </DialogContent>
    </Dialog>
  )
}

function DownloadButton({ doc }: { doc: EmployeeDocument }) {
  const { t } = useTranslation()
  const downloadMutation = useMutation({
    mutationFn: () => api.downloadFile(`documents/${doc.id}/download`, doc.original_name ?? doc.name),
    onError: (e) => toast.error(getApiErrorMessage(e, t('documents.downloadError'))),
  })
  const handleDownload = () => {
    if (doc.file_url?.includes('res.cloudinary.com')) {
      window.open(cloudinaryAttachmentUrl(doc.file_url, doc.original_name ?? doc.name), '_blank', 'noopener,noreferrer')
      return
    }
    downloadMutation.mutate()
  }

  return (
    <Button
      variant="ghost"
      size="icon-sm"
      title={t('documents.download')}
      onClick={handleDownload}
    >
      {downloadMutation.isPending ? (
        <Loader2 className="h-4 w-4 animate-spin" />
      ) : (
        <Download className="h-4 w-4 text-primary" />
      )}
    </Button>
  )
}

function DeleteButton({ doc }: { doc: EmployeeDocument }) {
  const { t } = useTranslation()
  const queryClient = useQueryClient()
  const mutation = useMutation({
    mutationFn: () => api.delete(`documents/${doc.id}`),
    onSuccess: () => {
      toast.success(t('documents.deleted'))
      queryClient.invalidateQueries({ queryKey: ['documents'] })
    },
    onError: (e) => toast.error(getApiErrorMessage(e, t('documents.deleteError'))),
  })

  return (
    <Button
      variant="ghost"
      size="icon-sm"
      title={t('common.delete')}
      onClick={() => mutation.mutate()}
    >
      {mutation.isPending ? <Loader2 className="h-4 w-4 animate-spin" /> : <Trash2 className="h-4 w-4 text-destructive" />}
    </Button>
  )
}

function UploadDialog({
  refetch,
  defaultEmployeeId,
  children,
}: {
  refetch?: () => void
  defaultEmployeeId?: number
  children?: React.ReactNode
}) {
  const { t } = useTranslation()
  const queryClient = useQueryClient()
  const [open, setOpen] = useState(false)
  const [employeeId, setEmployeeId] = useState(defaultEmployeeId ? String(defaultEmployeeId) : '')

  useEffect(() => {
    if (defaultEmployeeId) {
      setEmployeeId(String(defaultEmployeeId))
    }
  }, [defaultEmployeeId, open])
  const [name, setName] = useState('')
  const [docType, setDocType] = useState('certification')
  const [expiryDate, setExpiryDate] = useState('')
  const [notes, setNotes] = useState('')
  const [isConfidential, setIsConfidential] = useState(false)
  const [file, setFile] = useState<File | null>(null)
  const [progress, setProgress] = useState(0)

  const mutation = useMutation({
    mutationFn: async () => {
      const form = new FormData()
      form.append('employee_id', employeeId)
      form.append('name', name)
      form.append('document_type', docType)
      if (expiryDate) form.append('expiry_date', expiryDate)
      if (notes) form.append('notes', notes)
      form.append('is_confidential', isConfidential ? '1' : '0')
      if (file) {
        form.append('file', await compressImageIfNeeded(file))
      }
      return api.upload<ApiResponse<EmployeeDocument>>('documents', form, setProgress)
    },
    onSuccess: () => {
      toast.success(t('documents.uploaded'))
      setOpen(false)
      reset()
      queryClient.invalidateQueries({ queryKey: ['employee-documents'] })
      refetch?.()
    },
    onError: (e) => toast.error(getApiErrorMessage(e, t('documents.uploadError'))),
  })

  const reset = () => {
    setEmployeeId('')
    setName('')
    setDocType('certification')
    setExpiryDate('')
    setNotes('')
    setIsConfidential(false)
    setFile(null)
    setProgress(0)
  }

  const onFileChange = (e: ChangeEvent<HTMLInputElement>) => {
    setFile(e.target.files?.[0] ?? null)
    if (e.target.files?.[0] && !name) {
      setName(e.target.files[0].name.replace(/\.[^.]+$/, ''))
    }
  }

  const submit = () => {
    if (!file) {
      toast.warning(t('documents.selectFile'))
      return
    }
    if (!employeeId) {
      toast.warning(t('documents.selectEmployee'))
      return
    }
    mutation.mutate()
  }

  return (
    <Dialog open={open} onOpenChange={setOpen}>
      <DialogTrigger asChild>
        {children ?? (
          <Button>
          <Upload className="mr-2 h-4 w-4" /> {t('documents.upload')}
          </Button>
        )}
      </DialogTrigger>
      <DialogContent>
        <DialogHeader>
          <DialogTitle>{t('documents.upload')}</DialogTitle>
          <DialogDescription>{t('documents.uploadDescription')}</DialogDescription>
        </DialogHeader>
        <div className="space-y-4 min-w-0 [&>*]:min-w-0">
          <div className="space-y-2">
            <Label>{t('documents.employee')}</Label>
            <EmployeeCombobox value={employeeId} onChange={setEmployeeId} />
          </div>
          <div className="grid gap-4 sm:grid-cols-2">
            <div className="space-y-2">
              <Label>{t('documents.documentName')}</Label>
              <Input value={name} onChange={(e) => setName(e.target.value)} placeholder={t('documents.documentNameExample')} />
            </div>
            <div className="space-y-2">
              <Label>{t('documents.type')}</Label>
              <Select value={docType} onValueChange={setDocType}>
                <SelectTrigger>
                  <SelectValue />
                </SelectTrigger>
                <SelectContent>
                  {DOC_TYPES.map((dt) => (
                    <SelectItem key={dt} value={dt}>{t(`documents.types.${dt}`)}</SelectItem>
                  ))}
                </SelectContent>
              </Select>
            </div>
          </div>
          <div className="space-y-2">
            <Label>{t('documents.file')}</Label>
            <label className="flex cursor-pointer flex-col items-center gap-2 rounded-lg border border-dashed border-border p-6 text-center transition-colors hover:bg-muted/30">
              <Paperclip className="h-6 w-6 text-muted-foreground" />
              {file ? (
                <span className="text-sm font-medium">{file.name}</span>
              ) : (
                <span className="text-sm text-muted-foreground">{t('documents.chooseFileDescription')}</span>
              )}
              <input type="file" className="hidden" onChange={onFileChange} />
            </label>
          </div>
          <div className="grid gap-4 sm:grid-cols-2">
            <div className="space-y-2">
              <Label>{t('documents.expiry')}</Label>
              <Input type="date" value={expiryDate} onChange={(e) => setExpiryDate(e.target.value)} />
            </div>
            <div className="flex items-end pb-1">
              <label className="flex items-center gap-2 text-sm">
                <input
                  type="checkbox"
                  className="h-4 w-4 rounded border-border accent-primary"
                  checked={isConfidential}
                  onChange={(e) => setIsConfidential(e.target.checked)}
                />
                {t('documents.confidential')}
              </label>
            </div>
          </div>
          {notes && (
            <div className="space-y-2">
              <Label>{t('common.notes')}</Label>
              <Textarea value={notes} onChange={(e) => setNotes(e.target.value)} rows={2} />
            </div>
          )}
          {mutation.isPending && <Progress value={progress} className="w-full" />}
        </div>
        <DialogFooter>
          <Button variant="outline" onClick={() => setOpen(false)}>{t('common.cancel')}</Button>
          <Button onClick={submit} disabled={mutation.isPending}>
            {mutation.isPending ? <Loader2 className="mr-2 h-4 w-4 animate-spin" /> : <Upload className="mr-2 h-4 w-4" />}
            {t('documents.upload')}
          </Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>
  )
}
