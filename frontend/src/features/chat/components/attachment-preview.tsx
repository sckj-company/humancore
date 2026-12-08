import { useEffect, useState } from 'react'
import { useQuery } from '@tanstack/react-query'
import {
  AlertCircle,
  Download,
  ExternalLink,
  Eye,
  FileCheck,
  FileText,
  Image as ImageIcon,
  Loader2,
  Maximize2,
  ZoomIn,
  ZoomOut,
} from 'lucide-react'
import { toast } from 'sonner'
import { chatApi } from '../chat-api'
import { getApiErrorMessage } from '@/lib/api'
import { cloudinaryAttachmentUrl } from '@/lib/cloudinary'
import { Dialog, DialogContent, DialogHeader, DialogTitle } from '@/components/ui/dialog'
import { Button } from '@/components/ui/button'
import type { ChatAttachment } from '@/types/chat'

function formatBytes(bytes: number): string {
  if (bytes < 1024) return `${bytes} B`
  if (bytes < 1024 * 1024) return `${(bytes / 1024).toFixed(1)} KB`
  return `${(bytes / (1024 * 1024)).toFixed(1)} MB`
}

function isPdfAttachment(att: ChatAttachment): boolean {
  const mime = (att.mime_type || '').toLowerCase()
  const name = (att.original_name || '').toLowerCase()
  return mime === 'application/pdf' || name.endsWith('.pdf')
}

function isDocxAttachment(att: ChatAttachment): boolean {
  const mime = (att.mime_type || '').toLowerCase()
  const name = (att.original_name || '').toLowerCase()
  return name.endsWith('.docx') || mime.includes('officedocument.wordprocessingml.document')
}

interface AttachmentPreviewProps {
  attachment: ChatAttachment
  isOwn: boolean
}

export function AttachmentPreview({ attachment, isOwn }: AttachmentPreviewProps) {
  const directUrl = attachment.url || null
  const [blobUrl, setBlobUrl] = useState<string | null>(null)
  const [loadingBlob, setLoadingBlob] = useState(attachment.is_image && !directUrl)
  const [previewOpen, setPreviewOpen] = useState(false)
  const [previewZoom, setPreviewZoom] = useState(1)
  const [downloading, setDownloading] = useState(false)

  const isPdf = !attachment.is_image && isPdfAttachment(attachment)
  const isDocx = !attachment.is_image && isDocxAttachment(attachment)

  // Carrega blob autenticado apenas para anexos antigos sem URL pública (Cloudinary)
  useEffect(() => {
    const shouldFetchImage = attachment.is_image && !directUrl
    const shouldFetchPdf = isPdf && previewOpen && !directUrl
    if (!shouldFetchImage && !shouldFetchPdf) return

    let active = true
    let createdUrl: string | null = null

    if (shouldFetchImage) setLoadingBlob(true)
    chatApi
      .fetchAttachmentBlob(attachment.download_url)
      .then((blob) => {
        if (!active) return
        createdUrl = URL.createObjectURL(blob)
        setBlobUrl(createdUrl)
      })
      .catch(() => {
        if (active) setBlobUrl(null)
      })
      .finally(() => {
        if (active && shouldFetchImage) setLoadingBlob(false)
      })

    return () => {
      active = false
      if (createdUrl) {
        URL.revokeObjectURL(createdUrl)
      }
    }
  }, [attachment.download_url, attachment.is_image, directUrl, isPdf, previewOpen])

  const resolvedViewUrl = directUrl || blobUrl

  const {
    data: docxPreview,
    isLoading: isLoadingDocx,
    isError: isDocxError,
  } = useQuery({
    queryKey: ['chat', 'attachment-docx-preview', attachment.id],
    queryFn: () => chatApi.previewDocxAttachment(attachment.id),
    enabled: previewOpen && isDocx,
    staleTime: 5 * 60_000,
    retry: 1,
  })

  const handleDownload = async () => {
    if (directUrl && directUrl.includes('res.cloudinary.com')) {
      window.open(cloudinaryAttachmentUrl(directUrl, attachment.original_name), '_blank', 'noopener,noreferrer')
      return
    }
    try {
      setDownloading(true)
      await chatApi.downloadAttachment(attachment.download_url, attachment.original_name)
    } catch (error) {
      toast.error(getApiErrorMessage(error, 'Não foi possível descarregar o ficheiro.'))
    } finally {
      setDownloading(false)
    }
  }

  const openPreview = () => {
    setPreviewZoom(1)
    setPreviewOpen(true)
  }

  const previewModal = (
    <Dialog
      open={previewOpen}
      onOpenChange={(open) => {
        setPreviewOpen(open)
        if (!open) setPreviewZoom(1)
      }}
    >
      <DialogContent className="flex h-[85vh] max-h-[85vh] flex-col gap-0 overflow-hidden p-0 sm:max-w-4xl">
        <DialogHeader className="shrink-0 border-b border-border px-5 py-3.5 pr-12">
          <DialogTitle className="flex items-center justify-between gap-3 text-sm">
            <span className="truncate">{attachment.original_name}</span>
            <div className="flex shrink-0 items-center gap-1.5">
              {(attachment.is_image || isPdf || isDocx) && (
                <div className="hidden items-center gap-1 rounded-md border border-border px-1 py-0.5 sm:flex">
                  <Button
                    type="button"
                    size="icon-sm"
                    variant="ghost"
                    className="h-6 w-6"
                    onClick={() => setPreviewZoom((z) => Math.max(0.5, Number((z - 0.25).toFixed(2))))}
                    title="Reduzir zoom"
                  >
                    <ZoomOut className="h-3.5 w-3.5" />
                  </Button>
                  <span className="min-w-10 text-center text-[11px] font-medium tabular-nums">
                    {Math.round(previewZoom * 100)}%
                  </span>
                  <Button
                    type="button"
                    size="icon-sm"
                    variant="ghost"
                    className="h-6 w-6"
                    onClick={() => setPreviewZoom((z) => Math.min(2.5, Number((z + 0.25).toFixed(2))))}
                    title="Aumentar zoom"
                  >
                    <ZoomIn className="h-3.5 w-3.5" />
                  </Button>
                </div>
              )}
              {directUrl && (
                <Button type="button" size="sm" variant="outline" asChild className="h-8 text-xs">
                  <a href={directUrl} target="_blank" rel="noreferrer">
                    <ExternalLink className="mr-1.5 h-3.5 w-3.5" />
                    Abrir
                  </a>
                </Button>
              )}
              <Button
                type="button"
                size="sm"
                variant="default"
                className="h-8 text-xs"
                onClick={handleDownload}
                disabled={downloading}
              >
                {downloading ? (
                  <Loader2 className="mr-1.5 h-3.5 w-3.5 animate-spin" />
                ) : (
                  <Download className="mr-1.5 h-3.5 w-3.5" />
                )}
                Descarregar
              </Button>
            </div>
          </DialogTitle>
        </DialogHeader>

        <div className="flex min-h-0 flex-1 overflow-auto bg-muted/40 p-4">
          {attachment.is_image && resolvedViewUrl && (
            <img
              src={resolvedViewUrl}
              alt={attachment.original_name}
              style={{ zoom: previewZoom }}
              onClick={() => setPreviewZoom((z) => (z === 1 ? 1.5 : 1))}
              className={`m-auto rounded-md object-contain shadow-sm ${
                previewZoom === 1 ? 'max-h-full max-w-full cursor-zoom-in' : 'max-w-none cursor-zoom-out'
              }`}
            />
          )}

          {isPdf && resolvedViewUrl && (
            <iframe
              src={resolvedViewUrl}
              title={attachment.original_name}
              style={{ zoom: previewZoom }}
              className="m-auto h-full min-h-[320px] w-full rounded-md border border-border bg-white"
            />
          )}

          {isPdf && !resolvedViewUrl && (
            <div className="m-auto flex flex-col items-center gap-2 text-muted-foreground">
              <Loader2 className="h-7 w-7 animate-spin text-primary" />
              <p className="text-xs">A carregar PDF...</p>
            </div>
          )}

          {isDocx && (
            <div className="flex w-full justify-center">
              {isLoadingDocx ? (
                <div className="m-auto flex flex-col items-center gap-2 p-8 text-muted-foreground">
                  <Loader2 className="h-8 w-8 animate-spin text-primary" />
                  <p className="text-sm font-medium">A renderizar documento .docx…</p>
                </div>
              ) : isDocxError || !docxPreview ? (
                <div className="m-auto p-8 text-center">
                  <AlertCircle className="mx-auto mb-2 h-10 w-10 text-destructive" />
                  <p className="text-sm font-semibold">Não foi possível pré-visualizar este documento .docx</p>
                  <p className="mt-1 text-xs text-muted-foreground">Utilize o botão Descarregar acima.</p>
                </div>
              ) : (
                <div
                  style={{ zoom: previewZoom }}
                  className="w-full max-w-3xl overflow-x-auto rounded-xl border border-border bg-white p-8 text-slate-900 shadow-lg [&_h1]:mb-4 [&_h1]:text-2xl [&_h1]:font-bold [&_h2]:mb-2.5 [&_h2]:mt-5 [&_h2]:text-xl [&_h2]:font-bold [&_h3]:mb-2 [&_h3]:mt-4 [&_h3]:text-base [&_h3]:font-semibold [&_img]:my-3 [&_img]:h-auto [&_img]:max-w-full [&_img]:rounded [&_li]:mb-1 [&_li]:text-sm [&_p]:mb-3 [&_p]:text-sm [&_p]:leading-relaxed [&_table]:my-4 [&_table]:w-full [&_table]:border-collapse [&_td]:border [&_td]:border-slate-300 [&_td]:p-2 [&_td]:text-xs [&_th]:border [&_th]:border-slate-300 [&_th]:bg-slate-100 [&_th]:p-2 [&_th]:text-xs [&_th]:font-semibold [&_ul]:mb-3 [&_ul]:list-disc [&_ul]:pl-6"
                  dangerouslySetInnerHTML={{ __html: docxPreview.html }}
                />
              )}
            </div>
          )}

          {!attachment.is_image && !isPdf && !isDocx && (
            <div className="m-auto p-8 text-center">
              <FileCheck className="mx-auto mb-2 h-12 w-12 text-primary" />
              <p className="text-sm font-semibold">{attachment.original_name}</p>
              <p className="mt-1 text-xs text-muted-foreground">
                Pré-visualização direta indisponível para este formato ({formatBytes(attachment.size)}).
              </p>
              <div className="mt-4 flex justify-center gap-2">
                {directUrl && (
                  <Button type="button" size="sm" variant="outline" asChild>
                    <a href={directUrl} target="_blank" rel="noreferrer">
                      <ExternalLink className="mr-1.5 h-3.5 w-3.5" />
                      Abrir no navegador
                    </a>
                  </Button>
                )}
                <Button type="button" size="sm" onClick={handleDownload} disabled={downloading}>
                  <Download className="mr-1.5 h-3.5 w-3.5" />
                  Descarregar
                </Button>
              </div>
            </div>
          )}
        </div>
      </DialogContent>
    </Dialog>
  )

  if (attachment.is_image) {
    return (
      <>
        <div className="group relative mt-1.5 overflow-hidden rounded-lg border border-border/50 bg-background/40">
          {loadingBlob ? (
            <div className="flex h-36 w-52 items-center justify-center bg-muted/40">
              <Loader2 className="h-5 w-5 animate-spin text-muted-foreground" />
            </div>
          ) : resolvedViewUrl ? (
            <div className="relative">
              <img
                src={resolvedViewUrl}
                alt={attachment.original_name}
                onClick={openPreview}
                className="max-h-56 max-w-64 cursor-pointer rounded-lg object-cover transition-opacity hover:opacity-95"
              />
              <div className="absolute right-1.5 top-1.5 flex gap-1 opacity-0 transition-opacity group-hover:opacity-100">
                <Button
                  type="button"
                  size="icon-sm"
                  variant="secondary"
                  className="h-7 w-7 bg-background/85 shadow-sm"
                  onClick={openPreview}
                  title="Visualizar"
                >
                  <Maximize2 className="h-3.5 w-3.5" />
                </Button>
                <Button
                  type="button"
                  size="icon-sm"
                  variant="secondary"
                  className="h-7 w-7 bg-background/85 shadow-sm"
                  onClick={handleDownload}
                  disabled={downloading}
                  title="Descarregar"
                >
                  {downloading ? <Loader2 className="h-3.5 w-3.5 animate-spin" /> : <Download className="h-3.5 w-3.5" />}
                </Button>
              </div>
            </div>
          ) : (
            <button
              type="button"
              onClick={handleDownload}
              className="flex items-center gap-2 px-3 py-2 text-xs hover:underline"
            >
              <ImageIcon className="h-4 w-4 shrink-0" />
              <span className="truncate">{attachment.original_name}</span>
            </button>
          )}
        </div>
        {previewModal}
      </>
    )
  }

  return (
    <>
      <div
        className={`mt-1.5 flex w-full max-w-xs items-center gap-2 rounded-lg border px-2.5 py-2 ${
          isOwn
            ? 'border-primary-foreground/20 bg-primary-foreground/10 text-primary-foreground'
            : 'border-border bg-background/80 text-foreground'
        }`}
      >
        <div
          className={`flex h-8 w-8 shrink-0 items-center justify-center rounded-md ${
            isOwn ? 'bg-primary-foreground/15' : 'bg-primary/10 text-primary'
          }`}
        >
          <FileText className="h-4 w-4" />
        </div>
        <button
          type="button"
          onClick={openPreview}
          className="min-w-0 flex-1 text-left hover:underline"
          title="Visualizar ficheiro"
        >
          <p className="truncate text-xs font-medium">{attachment.original_name}</p>
          <p className={`text-[10px] ${isOwn ? 'text-primary-foreground/75' : 'text-muted-foreground'}`}>
            {formatBytes(attachment.size)}
          </p>
        </button>
        <div className="flex shrink-0 items-center gap-0.5">
          <Button
            type="button"
            variant="ghost"
            size="icon-sm"
            className={`h-7 w-7 ${isOwn ? 'text-primary-foreground hover:bg-primary-foreground/15 hover:text-primary-foreground' : ''}`}
            onClick={openPreview}
            title="Visualizar"
            aria-label="Visualizar anexo"
          >
            <Eye className="h-3.5 w-3.5" />
          </Button>
          <Button
            type="button"
            variant="ghost"
            size="icon-sm"
            className={`h-7 w-7 ${isOwn ? 'text-primary-foreground hover:bg-primary-foreground/15 hover:text-primary-foreground' : ''}`}
            onClick={handleDownload}
            disabled={downloading}
            title="Descarregar"
            aria-label="Descarregar anexo"
          >
            {downloading ? <Loader2 className="h-3.5 w-3.5 animate-spin" /> : <Download className="h-3.5 w-3.5" />}
          </Button>
        </div>
      </div>
      {previewModal}
    </>
  )
}
