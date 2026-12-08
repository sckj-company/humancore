import type { ComponentProps } from 'react'
import { MessageSquare } from 'lucide-react'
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
  label = 'Chat',
  variant = 'outline',
  size = 'sm',
  ...props
}: ContextualChatButtonProps) {
  const openContextualChat = useChatStore((s) => s.openContextualChat)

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
      <MessageSquare className={label ? 'mr-1.5 h-4 w-4' : 'h-4 w-4'} />
      {label || null}
    </Button>
  )
}
