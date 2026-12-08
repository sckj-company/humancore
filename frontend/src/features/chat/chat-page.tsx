import { ChatWorkspace } from './components/chat-workspace'

export function ChatPage() {
  return (
    <div className="space-y-4">
      <ChatWorkspace mode="page" active />
    </div>
  )
}
