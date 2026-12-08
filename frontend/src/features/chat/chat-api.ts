import { api } from '@/lib/api'
import type { DocxPreviewResponse } from '@/types'
import type {
  ChatColleague,
  ChatConversation,
  ChatConversationType,
  ChatMessage,
  ChatMessagesResponse,
  ChatSyncResponse,
  OpenContextualChatPayload,
} from '@/types/chat'

export const chatApi = {
  getColleagues: (search?: string) =>
    api.get<ChatColleague[]>('chat/colleagues', search ? { search } : undefined),

  getUnreadCount: () =>
    api.get<{ unread: number }>('chat/unread-count'),

  sync: () =>
    api.get<ChatSyncResponse>('chat/sync'),

  listConversations: (params?: { type?: ChatConversationType | 'all'; search?: string }) =>
    api.get<ChatConversation[]>('chat/conversations', {
      type: params?.type && params.type !== 'all' ? params.type : undefined,
      search: params?.search || undefined,
    }),

  getConversation: (conversationId: number) =>
    api.get<ChatConversation>(`chat/conversations/${conversationId}`),

  createDirectConversation: (userId: number) =>
    api.post<ChatConversation>('chat/conversations', {
      type: 'direct',
      user_id: userId,
    }),

  createGroupConversation: (payload: {
    title: string
    description?: string
    participant_ids: number[]
  }) =>
    api.post<ChatConversation>('chat/conversations', {
      type: 'group',
      title: payload.title,
      description: payload.description,
      participant_ids: payload.participant_ids,
    }),

  openContextualConversation: (payload: OpenContextualChatPayload) =>
    api.post<ChatConversation>('chat/conversations/contextual', payload),

  updateConversation: (conversationId: number, payload: { title?: string; description?: string | null }) =>
    api.patch<ChatConversation>(`chat/conversations/${conversationId}`, payload),

  getMessages: (conversationId: number, params?: { after_id?: number; before_id?: number; limit?: number }) =>
    api.get<ChatMessagesResponse>(`chat/conversations/${conversationId}/messages`, params),

  sendMessage: (
    conversationId: number,
    payload: { body?: string; files?: File[] },
    onUploadProgress?: (percent: number) => void,
  ) => {
    const formData = new FormData()
    if (payload.body && payload.body.trim() !== '') {
      formData.append('body', payload.body)
    }
    if (payload.files && payload.files.length > 0) {
      payload.files.forEach((file) => {
        formData.append('files[]', file)
      })
    }
    return api.upload<ChatMessage>(`chat/conversations/${conversationId}/messages`, formData, onUploadProgress)
  },

  markAsRead: (conversationId: number, messageId?: number) =>
    api.post<{ conversation_id: number; last_read_message_id: number | null; last_read_at: string | null }>(
      `chat/conversations/${conversationId}/read`,
      messageId ? { message_id: messageId } : undefined,
    ),

  addParticipants: (conversationId: number, payload: { user_ids: number[]; group_title?: string }) =>
    api.post<ChatConversation>(`chat/conversations/${conversationId}/participants`, payload),

  removeParticipant: (conversationId: number, userId: number) =>
    api.delete<ChatConversation>(`chat/conversations/${conversationId}/participants/${userId}`),

  fetchAttachmentBlob: (downloadUrl: string) =>
    api.fetchBlob(downloadUrl),

  downloadAttachment: (downloadUrl: string, filename: string) =>
    api.downloadFile(downloadUrl, filename),

  previewDocxAttachment: (attachmentId: number) =>
    api.get<DocxPreviewResponse>(`chat/attachments/${attachmentId}/preview`),
}
