import { Check, CheckCheck } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { Avatar, AvatarFallback, AvatarImage } from '@/components/ui/avatar'
import { Tooltip, TooltipContent, TooltipProvider, TooltipTrigger } from '@/components/ui/tooltip'
import { AttachmentPreview } from './attachment-preview'
import type { ChatConversationType, ChatMessage, ChatParticipant } from '@/types/chat'

function getInitials(name?: string | null): string {
  if (!name) return '?'
  return name
    .split(' ')
    .filter(Boolean)
    .slice(0, 2)
    .map((p) => p[0]?.toUpperCase() ?? '')
    .join('')
}

function formatMessageTime(iso: string | undefined, locale: string): string {
  if (!iso) return ''
  try {
    return new Intl.DateTimeFormat(locale, { hour: '2-digit', minute: '2-digit' }).format(new Date(iso))
  } catch {
    return ''
  }
}

function isEmojiOnly(text?: string | null): boolean {
  if (!text) return false
  const trimmed = text.trim()
  if (!trimmed || trimmed.length > 24) return false
  // Checks if string has no alphanumeric/punctuation characters outside emoji ranges
  const stripped = trimmed.replace(/[\p{Extended_Pictographic}\u200d\ufe0f\s]/gu, '')
  return stripped.length === 0
}

interface MessageBubbleProps {
  message: ChatMessage
  currentUserId: number
  conversationType: ChatConversationType
  participants: ChatParticipant[]
  showSenderName: boolean
}

export function MessageBubble({
  message,
  currentUserId,
  conversationType,
  participants,
  showSenderName,
}: MessageBubbleProps) {
  const { t, i18n } = useTranslation()
  const dateLocale = i18n.language === 'zh' ? 'zh-CN' : i18n.language === 'en' ? 'en-US' : 'pt-PT'

  if (message.type === 'system') {
    return (
      <div className="my-2 flex justify-center">
        <span className="rounded-full bg-muted/80 px-3 py-1 text-center text-[11px] text-muted-foreground">
          {message.body}
        </span>
      </div>
    )
  }

  const isOwn = Number(message.sender_id) === Number(currentUserId)
  const emojiOnly = isEmojiOnly(message.body)

  const seenBy = isOwn
    ? participants.filter(
        (p) =>
          Number(p.user_id) !== Number(currentUserId) &&
          p.last_read_message_id != null &&
          Number(p.last_read_message_id) >= Number(message.id),
      )
    : []

  const isSeen = seenBy.length > 0
  const seenTooltip = isSeen
    ? t('chat.bubble.seenBy', { names: seenBy.map((p) => p.name).join(', ') })
    : message.optimistic
      ? t('chat.bubble.sending')
      : t('chat.bubble.sent')

  return (
    <div className={`flex items-end gap-2 ${isOwn ? 'justify-end' : 'justify-start'}`}>
      {!isOwn && (
        <Avatar className="h-7 w-7 shrink-0">
          <AvatarImage src={message.sender?.avatar ?? undefined} />
          <AvatarFallback className="text-[10px]">{getInitials(message.sender?.name)}</AvatarFallback>
        </Avatar>
      )}

      <div className={`flex max-w-[78%] flex-col ${isOwn ? 'items-end' : 'items-start'}`}>
        {!isOwn && showSenderName && conversationType !== 'direct' && (
          <span className="mb-0.5 px-1 text-[11px] font-medium text-muted-foreground">
            {message.sender?.name ?? t('chat.bubble.colleagueFallback')}
          </span>
        )}

        <div
          className={`rounded-2xl px-3.5 py-2 shadow-xs ${
            isOwn
              ? 'rounded-br-sm bg-primary text-primary-foreground'
              : 'rounded-bl-sm border border-border bg-card text-card-foreground'
          }`}
        >
          {message.body && (
            <p
              className={`whitespace-pre-wrap break-words ${
                emojiOnly ? 'text-2xl leading-snug' : 'text-sm leading-relaxed'
              }`}
            >
              {message.body}
            </p>
          )}

          {message.attachments && message.attachments.length > 0 && (
            <div className="space-y-1">
              {message.attachments.map((att) => (
                <AttachmentPreview key={att.id} attachment={att} isOwn={isOwn} />
              ))}
            </div>
          )}

          <div
            className={`mt-1 flex items-center justify-end gap-1 text-[10px] ${
              isOwn ? 'text-primary-foreground/75' : 'text-muted-foreground'
            }`}
          >
            <span>{formatMessageTime(message.created_at, dateLocale)}</span>
            {isOwn && (
              <TooltipProvider delayDuration={150}>
                <Tooltip>
                  <TooltipTrigger asChild>
                    <span className="inline-flex items-center">
                      {isSeen ? (
                        <CheckCheck className="h-3.5 w-3.5 text-sky-200 dark:text-sky-300" />
                      ) : (
                        <Check className="h-3 w-3 opacity-80" />
                      )}
                    </span>
                  </TooltipTrigger>
                  <TooltipContent side="left" className="text-xs">
                    {seenTooltip}
                  </TooltipContent>
                </Tooltip>
              </TooltipProvider>
            )}
          </div>
        </div>
      </div>
    </div>
  )
}
