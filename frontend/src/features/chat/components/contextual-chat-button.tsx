import type { ComponentProps } from 'react'
import { MessageSquare } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { Button } from '@/components/ui/button'
import { useChatStore } from '@/stores/chat-store'
import type { ChatContextType } from '@/types/chat'

interface ContextualChatButtonProps extends Omit<ComponentProps<typeof Button>, 'onClick'> {
  contextType: ChatContextType
  contextId: number
  contextLabel?: string
  contextUrl?: string
  participantIds?: number[]
  label?: string
}

export function ContextualChatButton({
  contextType,
  contextId,
  contextLabel,
  contextUrl,
  participantIds,
  label,
  variant = 'outline',
  size = 'sm',
  ...props
}: ContextualChatButtonProps) {
  const { t } = useTranslation()
  const openContextualChat = useChatStore((s) => s.openContextualChat)
  const resolvedLabel = label === undefined ? t('chat.defaultButtonLabel') : label

  return (
    <Button
      type="button"
      variant={variant}
      size={size}
      onClick={() =>
        openContextualChat({
          context_type: contextType,
          context_id: contextId,
          context_label: contextLabel,
          context_url: contextUrl,
          participant_ids: participantIds,
        })
      }
      {...props}
    >
      <MessageSquare className={resolvedLabel ? 'mr-1.5 h-4 w-4' : 'h-4 w-4'} />
      {resolvedLabel || null}
    </Button>
  )
}
