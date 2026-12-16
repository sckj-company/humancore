import { MessageSquare } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { Button } from '@/components/ui/button'
import { useChatStore } from '@/stores/chat-store'
import { useGlobalChatUnreadCount } from '@/features/chat/use-chat-realtime'

export function ChatHeaderButton() {
  const { t } = useTranslation()
  const drawerOpen = useChatStore((s) => s.drawerOpen)
  const openDrawer = useChatStore((s) => s.openDrawer)
  const { data } = useGlobalChatUnreadCount(drawerOpen)
  const unread = data?.unread ?? 0

  return (
    <Button
      type="button"
      variant="ghost"
      size="icon-sm"
      className="relative"
      onClick={() => openDrawer()}
      title={t('chat.teamChat')}
      aria-label={t('chat.openChatAria')}
    >
      <MessageSquare className="h-4 w-4" />
      {unread > 0 && (
        <span className="absolute right-0.5 top-0.5 flex h-4 min-w-4 items-center justify-center rounded-full bg-primary px-1 text-[10px] font-semibold text-primary-foreground">
          {unread > 99 ? '99+' : unread}
        </span>
      )}
    </Button>
  )
}
