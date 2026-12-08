import { useCallback, useEffect, useRef, useState } from 'react'
import { useQuery, useQueryClient } from '@tanstack/react-query'
import { chatApi } from './chat-api'
import { initChatSoundUnlock, playChatNotificationSound } from './chat-sound'
import { useAuthStore } from '@/stores/auth-store'
import type { ChatConversation, ChatMessage, ChatMessagesResponse } from '@/types/chat'

const CHAT_BROADCAST_CHANNEL = 'humancore-chat'

type ChatBroadcastEvent =
  | { type: 'message-sent'; conversationId: number }
  | { type: 'conversation-read'; conversationId: number }
  | { type: 'conversation-updated'; conversationId: number }

export function usePageVisibility() {
  const [visible, setVisible] = useState(() => (typeof document === 'undefined' ? true : document.visibilityState === 'visible'))

  useEffect(() => {
    const onVisibilityChange = () => setVisible(document.visibilityState === 'visible')
    document.addEventListener('visibilitychange', onVisibilityChange)
    window.addEventListener('focus', onVisibilityChange)
    return () => {
      document.removeEventListener('visibilitychange', onVisibilityChange)
      window.removeEventListener('focus', onVisibilityChange)
    }
  }, [])

  return visible
}

export function useGlobalChatUnreadCount(isChatOpen: boolean) {
  const user = useAuthStore((s) => s.user)
  const visible = usePageVisibility()
  const prevUnreadRef = useRef<number | null>(null)

  useEffect(() => {
    if (user) {
      initChatSoundUnlock()
    }
  }, [user])

  const query = useQuery({
    queryKey: ['chat', 'unread-count'],
    queryFn: () => chatApi.getUnreadCount(),
    enabled: Boolean(user),
    refetchInterval: !visible ? false : isChatOpen ? 5_000 : 15_000,
    refetchOnWindowFocus: true,
  })

  useEffect(() => {
    const current = query.data?.unread
    if (typeof current !== 'number') return
    if (prevUnreadRef.current !== null && current > prevUnreadRef.current) {
      playChatNotificationSound()
    }
    prevUnreadRef.current = current
  }, [query.data?.unread])

  return query
}

export function broadcastChatEvent(event: ChatBroadcastEvent) {
  if (typeof BroadcastChannel === 'undefined') return
  try {
    const channel = new BroadcastChannel(CHAT_BROADCAST_CHANNEL)
    channel.postMessage(event)
    channel.close()
  } catch {
    // Ignore environments where BroadcastChannel is restricted
  }
}

export function useChatRealtime(options: {
  enabled: boolean
  activeConversationId: number | null
  onNewIncomingMessage?: (messages: ChatMessage[]) => void
}) {
  const { enabled, activeConversationId, onNewIncomingMessage } = options
  const user = useAuthStore((s) => s.user)
  const queryClient = useQueryClient()
  const visible = usePageVisibility()
  const latestCallbackRef = useRef(onNewIncomingMessage)
  latestCallbackRef.current = onNewIncomingMessage

  const syncDelta = useCallback(async () => {
    if (!enabled || !activeConversationId) return
    const cached = queryClient.getQueryData<ChatMessagesResponse>(['chat', 'messages', activeConversationId])
    const realMessages = (cached?.messages ?? []).filter((m) => !m.optimistic)
    const lastId = realMessages.length > 0 ? realMessages[realMessages.length - 1].id : 0

    try {
      const delta = await chatApi.getMessages(
        activeConversationId,
        lastId > 0 ? { after_id: lastId, limit: 100 } : { limit: 50 },
      )

      queryClient.setQueryData<ChatMessagesResponse>(['chat', 'messages', activeConversationId], (prev) => {
        if (!prev) return delta
        const existingMap = new Map<number, ChatMessage>()
        prev.messages.filter((m) => !m.optimistic).forEach((m) => existingMap.set(m.id, m))
        delta.messages.forEach((m) => existingMap.set(m.id, m))
        const optimisticTail = prev.messages.filter((m) => m.optimistic)
        const merged = [...Array.from(existingMap.values()).sort((a, b) => a.id - b.id), ...optimisticTail]

        return {
          messages: merged,
          has_more: prev.has_more,
          participants: delta.participants,
        }
      })

      // Update participants read state on conversation list cache too
      queryClient.setQueriesData<ChatConversation[]>({ queryKey: ['chat', 'conversations'] }, (list) => {
        if (!list) return list
        return list.map((conv) =>
          conv.id === activeConversationId
            ? {
                ...conv,
                participants: delta.participants,
                latest_message:
                  delta.messages.length > 0 ? delta.messages[delta.messages.length - 1] : conv.latest_message,
              }
            : conv,
        )
      })

      if (delta.messages.length > 0) {
        const hasOtherUserMessage = delta.messages.some(
          (m) => m.type !== 'system' && Number(m.sender_id) !== Number(user?.id),
        )
        if (hasOtherUserMessage) {
          playChatNotificationSound()
        }
        latestCallbackRef.current?.(delta.messages)
        queryClient.invalidateQueries({ queryKey: ['chat', 'conversations'] })
        queryClient.invalidateQueries({ queryKey: ['chat', 'unread-count'] })
      }
    } catch {
      // Transient polling errors should not interrupt user typing
    }
  }, [activeConversationId, enabled, queryClient, user?.id])

  useEffect(() => {
    if (!enabled || !activeConversationId || !visible) return

    const timer = window.setInterval(() => {
      void syncDelta()
    }, 2_000)

    return () => window.clearInterval(timer)
  }, [activeConversationId, enabled, syncDelta, visible])

  useEffect(() => {
    if (!enabled) return

    const handleResume = () => {
      if (document.visibilityState === 'visible') {
        void syncDelta()
        queryClient.invalidateQueries({ queryKey: ['chat', 'conversations'] })
        queryClient.invalidateQueries({ queryKey: ['chat', 'unread-count'] })
      }
    }

    document.addEventListener('visibilitychange', handleResume)
    window.addEventListener('focus', handleResume)

    let channel: BroadcastChannel | null = null
    if (typeof BroadcastChannel !== 'undefined') {
      try {
        channel = new BroadcastChannel(CHAT_BROADCAST_CHANNEL)
        channel.onmessage = (e: MessageEvent<ChatBroadcastEvent>) => {
          const data = e.data
          if (!data) return
          if (data.conversationId === activeConversationId) {
            void syncDelta()
          }
          queryClient.invalidateQueries({ queryKey: ['chat', 'conversations'] })
          queryClient.invalidateQueries({ queryKey: ['chat', 'unread-count'] })
        }
      } catch {
        channel = null
      }
    }

    return () => {
      document.removeEventListener('visibilitychange', handleResume)
      window.removeEventListener('focus', handleResume)
      channel?.close()
    }
  }, [activeConversationId, enabled, queryClient, syncDelta])

  return { syncNow: syncDelta }
}
