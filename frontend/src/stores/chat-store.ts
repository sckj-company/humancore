import { create } from 'zustand'
import type { OpenContextualChatPayload } from '@/types/chat'

interface ChatUiState {
  drawerOpen: boolean
  activeConversationId: number | null
  pendingContext: OpenContextualChatPayload | null
  openDrawer: (conversationId?: number | null) => void
  closeDrawer: () => void
  setActiveConversationId: (conversationId: number | null) => void
  openContextualChat: (payload: OpenContextualChatPayload) => void
  clearPendingContext: () => void
}

export const useChatStore = create<ChatUiState>((set) => ({
  drawerOpen: false,
  activeConversationId: null,
  pendingContext: null,
  openDrawer: (conversationId) =>
    set((state) => ({
      drawerOpen: true,
      activeConversationId: conversationId !== undefined ? conversationId : state.activeConversationId,
    })),
  closeDrawer: () => set({ drawerOpen: false }),
  setActiveConversationId: (conversationId) => set({ activeConversationId: conversationId }),
  openContextualChat: (payload) =>
    set({
      drawerOpen: true,
      pendingContext: payload,
    }),
  clearPendingContext: () => set({ pendingContext: null }),
}))
