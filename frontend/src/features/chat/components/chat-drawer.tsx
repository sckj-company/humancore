import { useTranslation } from 'react-i18next'
import { useChatStore } from '@/stores/chat-store'
import { Sheet, SheetContent, SheetHeader, SheetTitle } from '@/components/ui/sheet'
import { ChatWorkspace } from './chat-workspace'

export function ChatDrawer() {
  const { t } = useTranslation()
  const drawerOpen = useChatStore((s) => s.drawerOpen)
  const closeDrawer = useChatStore((s) => s.closeDrawer)

  return (
    <Sheet open={drawerOpen} onOpenChange={(open) => (!open ? closeDrawer() : undefined)}>
      <SheetContent side="right" className="flex w-full flex-col gap-0 p-0 sm:max-w-3xl lg:max-w-4xl">
        <SheetHeader className="sr-only">
          <SheetTitle>{t('chat.teamChat')}</SheetTitle>
        </SheetHeader>
        <div className="min-h-0 flex-1 pt-8 sm:pt-0">
          <ChatWorkspace mode="drawer" active={drawerOpen} onCloseDrawer={closeDrawer} />
        </div>
      </SheetContent>
    </Sheet>
  )
}
