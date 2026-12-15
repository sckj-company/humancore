import { useState } from 'react'
import { FileDown, Loader2, X } from 'lucide-react'
import { toast } from 'sonner'
import { api, getApiErrorMessage } from '@/lib/api'
import { useAuthStore } from '@/stores/auth-store'
import { Button } from '@/components/ui/button'
import { DocumentSignaturesButton } from '@/features/signatures/mobile-signature-dialog'

interface ReportExportBarProps {
  endpoint: string
  filenamePrefix?: string
  selectedIds: number[]
  onClearSelection?: () => void
  filters?: Record<string, unknown>
}

export function ReportExportBar({
  endpoint,
  filenamePrefix = 'relatorio',
  selectedIds,
  onClearSelection,
  filters = {},
}: ReportExportBarProps) {
  const user = useAuthStore((s) => s.user)
  const [downloadingScope, setDownloadingScope] = useState<'selected' | 'general' | null>(null)
  const activeTenantId = Number(localStorage.getItem('hrms_selected_tenant') || user?.tenant?.id || 0)

  const handleDownload = async (scope: 'selected' | 'general') => {
    setDownloadingScope(scope)
    try {
      const payload =
        scope === 'selected'
          ? { ...filters, ids: selectedIds }
          : { ...filters }
      const suffix = scope === 'selected' ? 'selecionados' : 'geral'
      await api.downloadFilePost(endpoint, payload, `${filenamePrefix}-${suffix}.pdf`)
    } catch (error) {
      toast.error(getApiErrorMessage(error, 'Erro ao gerar relatório PDF.'))
    } finally {
      setDownloadingScope(null)
    }
  }

  return (
    <div className="flex flex-wrap items-center gap-2">
      {selectedIds.length > 0 && (
        <>
          <Button
            type="button"
            variant="secondary"
            size="sm"
            disabled={downloadingScope !== null}
            onClick={() => handleDownload('selected')}
          >
            {downloadingScope === 'selected' ? (
              <Loader2 className="mr-1.5 h-3.5 w-3.5 animate-spin" />
            ) : (
              <FileDown className="mr-1.5 h-3.5 w-3.5" />
            )}
            Relatório dos Selecionados ({selectedIds.length})
          </Button>
          {onClearSelection && (
            <Button
              type="button"
              variant="ghost"
              size="sm"
              onClick={onClearSelection}
              className="h-8 px-2 text-xs text-muted-foreground"
            >
              <X className="mr-1 h-3.5 w-3.5" />
              Limpar seleção
            </Button>
          )}
        </>
      )}
      <Button
        type="button"
        variant="outline"
        size="sm"
        disabled={downloadingScope !== null}
        onClick={() => handleDownload('general')}
      >
        {downloadingScope === 'general' ? (
          <Loader2 className="mr-1.5 h-3.5 w-3.5 animate-spin" />
        ) : (
          <FileDown className="mr-1.5 h-3.5 w-3.5" />
        )}
        Relatório Geral
      </Button>
      {activeTenantId > 0 && (
        <DocumentSignaturesButton
          signableType="tenant_report"
          signableId={activeTenantId}
          documentTitle={`Relatório (${filenamePrefix})`}
        />
      )}
    </div>
  )
}
