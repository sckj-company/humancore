export type ChatConversationType = 'direct' | 'group' | 'contextual'

export type ChatContextType =
  | 'employee'
  | 'payroll_period'
  | 'leave_request'
  | 'department'
  | 'job_opening'
  | 'candidate'
  | 'employee_document'

export interface ChatColleague {
  id: number
  name: string
  email: string
  avatar?: string | null
  position?: string | null
  department?: string | null
}

export interface ChatParticipant {
  id: number
  user_id: number
  name: string
  email?: string | null
  avatar?: string | null
  position?: string | null
  role: 'owner' | 'member'
  last_read_message_id?: number | null
  last_read_at?: string | null
  joined_at?: string | null
}

export interface ChatAttachment {
  id: number
  original_name: string
  mime_type: string
  size: number
  is_image: boolean
  url?: string | null
  download_url: string
}

export interface ChatMessageSender {
  id: number
  name: string
  email?: string | null
  avatar?: string | null
}

export interface ChatMessage {
  id: number
  conversation_id: number
  sender_id: number | null
  sender?: ChatMessageSender | null
  type: 'text' | 'system'
  body: string | null
  metadata?: Record<string, unknown> | null
  attachments?: ChatAttachment[]
  created_at: string
  optimistic?: boolean
}

export interface ChatConversation {
  id: number
  tenant_id?: number | null
  tenant_name?: string | null
  type: ChatConversationType
  title?: string | null
  display_title: string
  description?: string | null
  context_type?: ChatContextType | null
  context_id?: number | null
  context_label?: string | null
  context_url?: string | null
  created_by?: number | null
  last_message_at?: string | null
  unread_count: number
  latest_message?: ChatMessage | null
  participants: ChatParticipant[]
  created_at?: string
  updated_at?: string
}

export interface OpenContextualChatPayload {
  context_type: ChatContextType
  context_id: number
  context_label?: string
  context_url?: string
  participant_ids?: number[]
}

export interface ChatMessagesResponse {
  messages: ChatMessage[]
  has_more: boolean
  participants: ChatParticipant[]
}

export interface ChatSyncResponse {
  unread: number
  conversations: ChatConversation[]
  server_time: string
}
