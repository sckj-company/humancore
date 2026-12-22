import { useEffect, useId, useRef, useState } from 'react'
import { Building2, Trash2, Upload } from 'lucide-react'
import { toast } from 'sonner'
import { Button } from '@/components/ui/button'
import { Label } from '@/components/ui/label'

interface LogoUploadFieldProps {
  label?: string
  currentUrl?: string | null
  file: File | null
  removed?: boolean
  onFileChange: (file: File | null) => void
  onRemove?: () => void
  disabled?: boolean
  hint?: string
}

const MAX_BYTES = 4 * 1024 * 1024
const ACCEPTED_TYPES = ['image/png', 'image/jpeg', 'image/webp', 'image/gif']

export function LogoUploadField({
  label = 'Logo da Empresa',
  currentUrl,
  file,
  removed = false,
  onFileChange,
  onRemove,
  disabled = false,
  hint = 'PNG, JPG, WEBP ou GIF até 4 MB. Enviado para o Cloudinary.',
}: LogoUploadFieldProps) {
  const inputId = useId()
  const inputRef = useRef<HTMLInputElement | null>(null)
  const [previewUrl, setPreviewUrl] = useState<string | null>(null)

  useEffect(() => {
    if (!file) {
      setPreviewUrl(null)
      return
    }
    const objectUrl = URL.createObjectURL(file)
    setPreviewUrl(objectUrl)
    return () => {
      URL.revokeObjectURL(objectUrl)
    }
  }, [file])

  const displayUrl = previewUrl || (!removed ? currentUrl : null) || null

  const handleSelect = (e: React.ChangeEvent<HTMLInputElement>) => {
    const selected = e.target.files?.[0] ?? null
    e.target.value = ''
    if (!selected) return

    if (!ACCEPTED_TYPES.includes(selected.type)) {
      toast.error('Formato inválido. Selecione uma imagem PNG, JPG, WEBP ou GIF.')
      return
    }
    if (selected.size > MAX_BYTES) {
      toast.error('O logo deve ter no máximo 4 MB.')
      return
    }

    onFileChange(selected)
  }

  return (
    <div className="space-y-1.5">
      <Label htmlFor={inputId}>{label}</Label>
      <div className="flex items-center gap-3 rounded-lg border border-dashed border-border bg-muted/20 p-3">
        <div className="flex h-14 w-14 shrink-0 items-center justify-center overflow-hidden rounded-md border bg-background">
          {displayUrl ? (
            <img src={displayUrl} alt={label} className="h-full w-full object-contain p-1" />
          ) : (
            <Building2 className="h-6 w-6 text-muted-foreground" />
          )}
        </div>
        <div className="min-w-0 flex-1 space-y-1">
          <input
            ref={inputRef}
            id={inputId}
            type="file"
            accept="image/png,image/jpeg,image/webp,image/gif"
            className="hidden"
            onChange={handleSelect}
            disabled={disabled}
          />
          <div className="flex flex-wrap items-center gap-2">
            <Button
              type="button"
              variant="outline"
              size="sm"
              disabled={disabled}
              onClick={() => inputRef.current?.click()}
            >
              <Upload className="mr-1.5 h-3.5 w-3.5" />
              {displayUrl ? 'Alterar logo' : 'Carregar logo'}
            </Button>
            {displayUrl && (
              <Button
                type="button"
                variant="ghost"
                size="sm"
                className="text-destructive hover:text-destructive"
                disabled={disabled}
                onClick={() => {
                  onFileChange(null)
                  onRemove?.()
                }}
              >
                <Trash2 className="mr-1 h-3.5 w-3.5" />
                Remover
              </Button>
            )}
          </div>
          <p className="truncate text-[11px] text-muted-foreground">
            {file ? file.name : hint}
          </p>
        </div>
      </div>
    </div>
  )
}
