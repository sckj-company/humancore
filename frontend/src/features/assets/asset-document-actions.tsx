import { useRef, useState } from 'react'
import { useMutation, useQueryClient } from '@tanstack/react-query'
import { useTranslation } from 'react-i18next'
import { CheckCircle2, FileDown, Loader2, Upload } from 'lucide-react'
import { toast } from 'sonner'
import { Button } from '@/components/ui/button'
import { api, getApiErrorMessage } from '@/lib/api'
import { cloudinaryAttachmentUrl } from '@/lib/cloudinary'
import { compressImageIfNeeded, MAX_MULTIPART_SAFE_BYTES, readFileAsDataUrl } from '@/lib/file-upload'
import { PdfLanguageDialog, usePdfLanguagePrompt, type PdfLanguage } from '@/components/shared/pdf-language-dialog'
import { DocumentSignaturesButton } from '@/features/signatures/mobile-signature-dialog'

export interface AssetDocumentSubject {
  id: number
  employee_id: number
  name: string
  receipt_batch_code?: string | null
  has_signed_document?: boolean
  signed_document_name?: string | null
  signed_document_url?: string | null
}

export function AssetDocumentActions({
  asset,
  employeeName,
  canUpload = true,
  compact = false,
  basePath = 'assets',
}: {
  asset: AssetDocumentSubject
  employeeName?: string
  canUpload?: boolean
  compact?: boolean
  basePath?: string
}) {
  const { t } = useTranslation()
  const qc = useQueryClient()
  const inputRef = useRef<HTMLInputElement>(null)
  const [downloading, setDownloading] = useState<'receipt' | 'signed' | null>(null)
  const pdfPrompt = usePdfLanguagePrompt()

  const upload = useMutation({
    mutationFn: async (rawFile: File) => {
      const file = await compressImageIfNeeded(rawFile)

      if (file.size <= MAX_MULTIPART_SAFE_BYTES) {
        try {
          const formData = new FormData()
          formData.append('document', file)
          return await api.upload(`${basePath}/${asset.id}/signed-document`, formData)
        } catch (err) {
          if (file.size > 5 * 1024 * 1024) {
            throw err
          }
        }
      }

      const dataUrl = await readFileAsDataUrl(file)
      return api.post(`${basePath}/${asset.id}/signed-document`, {
        document_base64: dataUrl,
        document_name: file.name,
        document_mime: file.type,
      })
    },
    onSuccess: () => {
      toast.success(t('assetsPage.docActions.signedUploadedToast'))
      qc.invalidateQueries({ queryKey: ['assets-global'] })
      qc.invalidateQueries({ queryKey: ['employee-assets', asset.employee_id] })
      qc.invalidateQueries({ queryKey: ['employee-assets'] })
    },
    onError: (e) => toast.error(getApiErrorMessage(e, t('assetsPage.docActions.signedUploadError'))),
  })

  const handleDownloadReceipt = () => {
    pdfPrompt.requestPdf(async (lang: PdfLanguage) => {
      setDownloading('receipt')
      try {
        await api.downloadFile(
          `${basePath}/${asset.id}/receipt.pdf`,
          `termo-recebimento-${asset.receipt_batch_code ?? asset.id}.pdf`,
          { lang },
        )
      } catch (e) {
        toast.error(getApiErrorMessage(e, t('assetsPage.docActions.receiptDownloadError')))
      } finally {
        setDownloading(null)
      }
    })
  }

  const handleDownloadSigned = async () => {
    setDownloading('signed')
    try {
      await api.downloadFile(
        `${basePath}/${asset.id}/signed-document`,
        asset.signed_document_name || `termo-assinado-${asset.id}`,
      )
    } catch (e) {
      if (asset.signed_document_url?.startsWith('http')) {
        window.open(
          cloudinaryAttachmentUrl(asset.signed_document_url, `termo-assinado-${asset.id}`),
          '_blank',
          'noopener,noreferrer',
        )
        return
      }
      toast.error(getApiErrorMessage(e, t('assetsPage.docActions.signedDownloadError')))
    } finally {
      setDownloading(null)
    }
  }

  return (
    <div className="flex flex-wrap items-center gap-1.5" onClick={(e) => e.stopPropagation()}>
      <input
        ref={inputRef}
        type="file"
        accept=".pdf,.jpg,.jpeg,.png,.webp"
        className="hidden"
        onChange={(e) => {
          const file = e.target.files?.[0]
          e.target.value = ''
          if (file) upload.mutate(file)
        }}
      />

      <DocumentSignaturesButton
        signableType="employee_asset"
        signableId={asset.id}
        documentTitle={asset.name}
        defaultSignerName={employeeName}
        compact
      />

      <Button
        type="button"
        variant="outline"
        size="sm"
        className={compact ? 'h-7 px-2 text-xs' : 'h-8 px-2.5 text-xs'}
        disabled={downloading === 'receipt'}
        onClick={handleDownloadReceipt}
        title={t('assetsPage.docActions.downloadReceiptTitle')}
      >
        {downloading === 'receipt' ? <Loader2 className="mr-1 h-3.5 w-3.5 animate-spin" /> : <FileDown className="mr-1 h-3.5 w-3.5" />}
        {t('assetsPage.docActions.receiptPdfBtn')}
      </Button>

      {canUpload && !asset.has_signed_document && (
        <Button
          type="button"
          variant="outline"
          size="sm"
          className={compact ? 'h-7 px-2 text-xs' : 'h-8 px-2.5 text-xs'}
          disabled={upload.isPending}
          onClick={() => inputRef.current?.click()}
          title={t('assetsPage.docActions.uploadSignedTitle')}
        >
          {upload.isPending ? <Loader2 className="mr-1 h-3.5 w-3.5 animate-spin" /> : <Upload className="mr-1 h-3.5 w-3.5" />}
          {t('assetsPage.docActions.sendSignedBtn')}
        </Button>
      )}

      {asset.has_signed_document && (
        <div className="flex items-center gap-1">
          <Button
            type="button"
            variant="secondary"
            size="sm"
            className={compact ? 'h-7 px-2 text-xs text-emerald-700' : 'h-8 px-2.5 text-xs text-emerald-700'}
            disabled={downloading === 'signed'}
            onClick={handleDownloadSigned}
            title={asset.signed_document_name || t('assetsPage.docActions.downloadSignedTitle')}
          >
            {downloading === 'signed' ? <Loader2 className="mr-1 h-3.5 w-3.5 animate-spin" /> : <CheckCircle2 className="mr-1 h-3.5 w-3.5 text-emerald-600" />}
            {t('assetsPage.docActions.signedBtn')}
          </Button>
          {canUpload && (
            <Button
              type="button"
              variant="ghost"
              size="icon-sm"
              className="h-7 w-7"
              disabled={upload.isPending}
              onClick={() => inputRef.current?.click()}
              title={t('assetsPage.docActions.replaceSignedTitle')}
            >
              {upload.isPending ? <Loader2 className="h-3.5 w-3.5 animate-spin" /> : <Upload className="h-3.5 w-3.5" />}
            </Button>
          )}
        </div>
      )}

      <PdfLanguageDialog
        open={pdfPrompt.open}
        onOpenChange={pdfPrompt.onOpenChange}
        onSelect={pdfPrompt.handleSelect}
      />
    </div>
  )
}
