import { useRef, useState } from 'react'
import { useTranslation } from 'react-i18next'
import { Paperclip, Send, X, FileText, Loader2 } from 'lucide-react'
import { toast } from 'sonner'
import { Button } from '@/components/ui/button'
import { Textarea } from '@/components/ui/textarea'
import { Progress } from '@/components/ui/progress'
import { EmojiPicker } from './emoji-picker'

interface MessageComposerProps {
  onSend: (payload: { body: string; files: File[] }) => Promise<void>
  disabled?: boolean
  sending?: boolean
  uploadProgress?: number | null
}

const MAX_FILES = 5
const MAX_FILE_SIZE_BYTES = 15 * 1024 * 1024

export function MessageComposer({ onSend, disabled, sending, uploadProgress }: MessageComposerProps) {
  const { t } = useTranslation()
  const [body, setBody] = useState('')
  const [files, setFiles] = useState<File[]>([])
  const [isDragging, setIsDragging] = useState(false)
  const textareaRef = useRef<HTMLTextAreaElement | null>(null)
  const fileInputRef = useRef<HTMLInputElement | null>(null)

  const addFiles = (incoming: FileList | File[]) => {
    const list = Array.from(incoming)
    const next: File[] = [...files]
    for (const file of list) {
      if (next.length >= MAX_FILES) {
        toast.warning(t('chat.composer.maxFilesWarning', { max: MAX_FILES }))
        break
      }
      if (file.size > MAX_FILE_SIZE_BYTES) {
        toast.error(t('chat.composer.maxSizeError', { name: file.name }))
        continue
      }
      next.push(file)
    }
    setFiles(next)
  }

  const removeFile = (index: number) => {
    setFiles((prev) => prev.filter((_, idx) => idx !== index))
  }

  const insertEmoji = (emoji: string) => {
    const el = textareaRef.current
    if (!el) {
      setBody((prev) => prev + emoji)
      return
    }
    const start = el.selectionStart ?? body.length
    const end = el.selectionEnd ?? body.length
    const next = body.slice(0, start) + emoji + body.slice(end)
    setBody(next)
    requestAnimationFrame(() => {
      el.focus()
      const cursor = start + emoji.length
      el.setSelectionRange(cursor, cursor)
    })
  }

  const handleSubmit = async () => {
    const trimmed = body.trim()
    if ((!trimmed && files.length === 0) || sending || disabled) return
    const currentBody = body
    const currentFiles = files
    setBody('')
    setFiles([])
    try {
      await onSend({ body: currentBody, files: currentFiles })
    } catch {
      // Restore draft on failure
      setBody(currentBody)
      setFiles(currentFiles)
    }
  }

  const handleKeyDown = (e: React.KeyboardEvent<HTMLTextAreaElement>) => {
    if (e.key === 'Enter' && !e.shiftKey) {
      e.preventDefault()
      void handleSubmit()
    }
  }

  const handlePaste = (e: React.ClipboardEvent<HTMLTextAreaElement>) => {
    const pastedFiles = Array.from(e.clipboardData.files ?? [])
    if (pastedFiles.length > 0) {
      addFiles(pastedFiles)
    }
  }

  return (
    <div
      className={`border-t border-border bg-card p-3 transition-colors ${
        isDragging ? 'bg-primary/5 ring-2 ring-primary/40 ring-inset' : ''
      }`}
      onDragOver={(e) => {
        e.preventDefault()
        setIsDragging(true)
      }}
      onDragLeave={() => setIsDragging(false)}
      onDrop={(e) => {
        e.preventDefault()
        setIsDragging(false)
        if (e.dataTransfer.files?.length) {
          addFiles(e.dataTransfer.files)
        }
      }}
    >
      {files.length > 0 && (
        <div className="mb-2 flex flex-wrap gap-2">
          {files.map((file, idx) => (
            <div
              key={`${file.name}-${idx}`}
              className="flex max-w-[200px] items-center gap-1.5 rounded-md border border-border bg-muted/60 px-2 py-1 text-xs"
            >
              <FileText className="h-3.5 w-3.5 shrink-0 text-primary" />
              <span className="truncate">{file.name}</span>
              <button
                type="button"
                onClick={() => removeFile(idx)}
                className="ml-0.5 rounded-full p-0.5 text-muted-foreground hover:bg-background hover:text-foreground"
                aria-label={t('chat.composer.removeFileAria')}
              >
                <X className="h-3 w-3" />
              </button>
            </div>
          ))}
        </div>
      )}

      {uploadProgress != null && uploadProgress > 0 && uploadProgress < 100 && (
        <div className="mb-2">
          <Progress value={uploadProgress} className="h-1.5" />
        </div>
      )}

      <div className="flex items-end gap-1.5">
        <EmojiPicker onSelect={insertEmoji} disabled={disabled || sending} />

        <input
          ref={fileInputRef}
          type="file"
          multiple
          className="hidden"
          accept=".jpg,.jpeg,.png,.gif,.webp,.pdf,.doc,.docx,.xls,.xlsx,.ppt,.pptx,.csv,.txt,.zip"
          onChange={(e) => {
            if (e.target.files?.length) {
              addFiles(e.target.files)
              e.target.value = ''
            }
          }}
        />

        <Button
          type="button"
          variant="ghost"
          size="icon-sm"
          disabled={disabled || sending}
          onClick={() => fileInputRef.current?.click()}
          title={t('chat.composer.attachFilesTitle')}
          aria-label={t('chat.composer.attachFilesTitle')}
        >
          <Paperclip className="h-4 w-4 text-muted-foreground" />
        </Button>

        <Textarea
          ref={textareaRef}
          value={body}
          onChange={(e) => setBody(e.target.value)}
          onKeyDown={handleKeyDown}
          onPaste={handlePaste}
          placeholder={t('chat.composer.placeholder')}
          rows={1}
          disabled={disabled}
          className="max-h-32 min-h-[38px] flex-1 resize-none py-2 text-sm"
        />

        <Button
          type="button"
          size="icon-sm"
          disabled={disabled || sending || (body.trim() === '' && files.length === 0)}
          onClick={() => void handleSubmit()}
          title={t('chat.composer.sendTitle')}
          aria-label={t('chat.composer.sendTitle')}
        >
          {sending ? <Loader2 className="h-4 w-4 animate-spin" /> : <Send className="h-4 w-4" />}
        </Button>
      </div>
    </div>
  )
}
