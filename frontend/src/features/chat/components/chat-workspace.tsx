import { useCallback, useEffect, useMemo, useRef, useState } from 'react'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { useTranslation } from 'react-i18next'
import {
  ArrowLeft,
  ExternalLink,
  Hash,
  Info,
  Loader2,
  MessageSquare,
  MessageSquarePlus,
  Search,
  UserPlus,
  Users,
  Volume2,
  VolumeX,
} from 'lucide-react'
import { useNavigate } from 'react-router-dom'
import { toast } from 'sonner'
import { chatApi } from '../chat-api'
import { isChatSoundEnabled, playChatNotificationSound, setChatSoundEnabled } from '../chat-sound'
import { broadcastChatEvent, useChatRealtime, usePageVisibility } from '../use-chat-realtime'
import { getApiErrorMessage } from '@/lib/api'
import { useAuthStore } from '@/stores/auth-store'
import { useChatStore } from '@/stores/chat-store'
import { Avatar, AvatarFallback, AvatarImage } from '@/components/ui/avatar'
import { Badge } from '@/components/ui/badge'
import { Button } from '@/components/ui/button'
import { Input } from '@/components/ui/input'
import { Skeleton } from '@/components/ui/skeleton'
import { MessageBubble } from './message-bubble'
import { MessageComposer } from './message-composer'
import { NewConversationDialog } from './new-conversation-dialog'
import { AddParticipantsDialog } from './add-participants-dialog'
import { ConversationInfoDialog } from './conversation-info-dialog'
import type { ChatConversation, ChatConversationType, ChatMessage, ChatMessagesResponse } from '@/types/chat'

function getInitials(name?: string | null): string {
  if (!name) return '?'
  return name
    .split(' ')
    .filter(Boolean)
    .slice(0, 2)
    .map((p) => p[0]?.toUpperCase() ?? '')
    .join('')
}

function formatListTime(iso: string | null | undefined, locale: string): string {
  if (!iso) return ''
  try {
    const date = new Date(iso)
    const now = new Date()
    const isToday = date.toDateString() === now.toDateString()
    if (isToday) {
      return new Intl.DateTimeFormat(locale, { hour: '2-digit', minute: '2-digit' }).format(date)
    }
    return new Intl.DateTimeFormat(locale, { day: '2-digit', month: '2-digit' }).format(date)
  } catch {
    return ''
  }
}

const CONTEXT_LABEL_KEYS: Record<string, string> = {
  employee: 'chat.contexts.employee',
  payroll_period: 'chat.contexts.payroll_period',
  leave_request: 'chat.contexts.leave_request',
  department: 'chat.contexts.department',
  job_opening: 'chat.contexts.job_opening',
  candidate: 'chat.contexts.candidate',
  employee_document: 'chat.contexts.employee_document',
}

interface ChatWorkspaceProps {
  mode: 'page' | 'drawer'
  active?: boolean
  onCloseDrawer?: () => void
}

export function ChatWorkspace({ mode, active = true, onCloseDrawer }: ChatWorkspaceProps) {
  const { t, i18n } = useTranslation()
  const dateLocale = i18n.language === 'zh' ? 'zh-CN' : i18n.language === 'en' ? 'en-US' : 'pt-PT'
  const navigate = useNavigate()
  const queryClient = useQueryClient()
  const user = useAuthStore((s) => s.user)
  const visible = usePageVisibility()

  const activeConversationId = useChatStore((s) => s.activeConversationId)
  const setActiveConversationId = useChatStore((s) => s.setActiveConversationId)
  const pendingContext = useChatStore((s) => s.pendingContext)
  const clearPendingContext = useChatStore((s) => s.clearPendingContext)

  const [typeFilter, setTypeFilter] = useState<ChatConversationType | 'all'>('all')
  const [search, setSearch] = useState('')
  const [newDialogOpen, setNewDialogOpen] = useState(false)
  const [addParticipantsOpen, setAddParticipantsOpen] = useState(false)
  const [infoOpen, setInfoOpen] = useState(false)
  const [uploadProgress, setUploadProgress] = useState<number | null>(null)
  const [loadingOlder, setLoadingOlder] = useState(false)
  const [soundEnabled, setSoundEnabled] = useState(() => isChatSoundEnabled())

  const messagesEndRef = useRef<HTMLDivElement | null>(null)
  const lastMarkedReadIdRef = useRef<number>(0)

  const { data: conversations = [], isLoading: loadingConversations } = useQuery({
    queryKey: ['chat', 'conversations', typeFilter, search],
    queryFn: () => chatApi.listConversations({ type: typeFilter, search }),
    enabled: active && Boolean(user),
    refetchInterval: active && visible ? 5_000 : false,
  })

  // Open pending contextual chat when triggered from any module
  useEffect(() => {
    if (!active || !pendingContext) return
    const payload = pendingContext
    clearPendingContext()

    chatApi
      .openContextualConversation(payload)
      .then((conv) => {
        setTypeFilter('all')
        setActiveConversationId(conv.id)
        queryClient.invalidateQueries({ queryKey: ['chat', 'conversations'] })
      })
      .catch((err) => {
        toast.error(getApiErrorMessage(err, t('chat.contextualOpenError')))
      })
  }, [active, clearPendingContext, pendingContext, queryClient, setActiveConversationId, t])

  // Select first conversation on desktop page mode if none selected
  useEffect(() => {
    if (mode === 'page' && !activeConversationId && conversations.length > 0) {
      setActiveConversationId(conversations[0].id)
    }
  }, [activeConversationId, conversations, mode, setActiveConversationId])

  const activeConversation = useMemo(
    () => conversations.find((c) => c.id === activeConversationId) ?? null,
    [activeConversationId, conversations],
  )

  const { data: conversationDetail } = useQuery({
    queryKey: ['chat', 'conversation', activeConversationId],
    queryFn: () => chatApi.getConversation(activeConversationId!),
    enabled: active && Boolean(activeConversationId) && !activeConversation,
  })

  const currentConversation = activeConversation ?? conversationDetail ?? null

  const { data: messagesData, isLoading: loadingMessages } = useQuery({
    queryKey: ['chat', 'messages', activeConversationId],
    queryFn: () => chatApi.getMessages(activeConversationId!, { limit: 50 }),
    enabled: active && Boolean(activeConversationId),
  })

  const messages = messagesData?.messages ?? []
  const participants = messagesData?.participants ?? currentConversation?.participants ?? []

  const markConversationRead = useCallback(
    async (convId: number, latestMsgId?: number) => {
      if (!convId || !latestMsgId || latestMsgId <= 0) return
      if (lastMarkedReadIdRef.current >= latestMsgId) return
      lastMarkedReadIdRef.current = latestMsgId

      try {
        const res = await chatApi.markAsRead(convId, latestMsgId)
        queryClient.setQueriesData<ChatConversation[]>({ queryKey: ['chat', 'conversations'] }, (list) => {
          if (!list) return list
          return list.map((c) =>
            c.id === convId
              ? {
                  ...c,
                  unread_count: 0,
                  participants: c.participants.map((p) =>
                    Number(p.user_id) === Number(user?.id)
                      ? { ...p, last_read_message_id: res.last_read_message_id, last_read_at: res.last_read_at }
                      : p,
                  ),
                }
              : c,
          )
        })
        queryClient.invalidateQueries({ queryKey: ['chat', 'unread-count'] })
        broadcastChatEvent({ type: 'conversation-read', conversationId: convId })
      } catch {
        lastMarkedReadIdRef.current = 0
      }
    },
    [queryClient, user?.id],
  )

  useEffect(() => {
    lastMarkedReadIdRef.current = 0
  }, [activeConversationId])

  useEffect(() => {
    if (!active || !visible || !activeConversationId || messages.length === 0) return
    const realMessages = messages.filter((m) => !m.optimistic)
    if (realMessages.length === 0) return
    const lastMsg = realMessages[realMessages.length - 1]
    void markConversationRead(activeConversationId, lastMsg.id)
  }, [active, activeConversationId, markConversationRead, messages, visible])

  const handleIncoming = useCallback(
    (incoming: ChatMessage[]) => {
      if (!active || !visible || !activeConversationId || incoming.length === 0) return
      const last = incoming[incoming.length - 1]
      void markConversationRead(activeConversationId, last.id)
    },
    [active, activeConversationId, markConversationRead, visible],
  )

  const { syncNow } = useChatRealtime({
    enabled: active && Boolean(user),
    activeConversationId,
    onNewIncomingMessage: handleIncoming,
  })

  useEffect(() => {
    messagesEndRef.current?.scrollIntoView({ behavior: 'smooth' })
  }, [activeConversationId, messages.length])

  const sendMutation = useMutation({
    mutationFn: async (payload: { body: string; files: File[] }) => {
      if (!activeConversationId) throw new Error(t('chat.noConversationSelectedError'))
      setUploadProgress(payload.files.length > 0 ? 10 : null)
      return chatApi.sendMessage(activeConversationId, payload, (pct) => setUploadProgress(pct))
    },
    onMutate: async (payload) => {
      if (!activeConversationId || !user) return
      const tempId = -Date.now()
      const optimisticMsg: ChatMessage = {
        id: tempId,
        conversation_id: activeConversationId,
        sender_id: user.id,
        sender: { id: user.id, name: user.name, email: user.email },
        type: 'text',
        body: payload.body.trim() || (payload.files.length > 0 ? t('chat.sendingFilesOptimistic', { count: payload.files.length }) : ''),
        attachments: [],
        created_at: new Date().toISOString(),
        optimistic: true,
      }

      queryClient.setQueryData<ChatMessagesResponse>(['chat', 'messages', activeConversationId], (prev) => {
        if (!prev) {
          return { messages: [optimisticMsg], has_more: false, participants }
        }
        return { ...prev, messages: [...prev.messages, optimisticMsg] }
      })
      return { tempId }
    },
    onSuccess: (created, _payload, context) => {
      setUploadProgress(null)
      if (!activeConversationId) return

      queryClient.setQueryData<ChatMessagesResponse>(['chat', 'messages', activeConversationId], (prev) => {
        if (!prev) return { messages: [created], has_more: false, participants }
        const withoutTemp = prev.messages.filter((m) => m.id !== context?.tempId && m.id !== created.id)
        return {
          ...prev,
          messages: [...withoutTemp, created].sort((a, b) => a.id - b.id),
        }
      })

      lastMarkedReadIdRef.current = created.id
      queryClient.invalidateQueries({ queryKey: ['chat', 'conversations'] })
      queryClient.invalidateQueries({ queryKey: ['chat', 'unread-count'] })
      broadcastChatEvent({ type: 'message-sent', conversationId: activeConversationId })
    },
    onError: (err, _payload, context) => {
      setUploadProgress(null)
      if (activeConversationId && context?.tempId) {
        queryClient.setQueryData<ChatMessagesResponse>(['chat', 'messages', activeConversationId], (prev) =>
          prev ? { ...prev, messages: prev.messages.filter((m) => m.id !== context.tempId) } : prev,
        )
      }
      toast.error(getApiErrorMessage(err, t('chat.sendMessageError')))
    },
  })

  const handleLoadOlder = async () => {
    if (!activeConversationId || loadingOlder || messages.length === 0) return
    const firstReal = messages.find((m) => !m.optimistic)
    if (!firstReal) return
    setLoadingOlder(true)
    try {
      const older = await chatApi.getMessages(activeConversationId, { before_id: firstReal.id, limit: 50 })
      queryClient.setQueryData<ChatMessagesResponse>(['chat', 'messages', activeConversationId], (prev) => {
        if (!prev) return older
        const existingIds = new Set(prev.messages.map((m) => m.id))
        const prepended = older.messages.filter((m) => !existingIds.has(m.id))
        return {
          ...prev,
          messages: [...prepended, ...prev.messages],
          has_more: older.messages.length >= 50,
        }
      })
    } finally {
      setLoadingOlder(false)
    }
  }

  const handleConversationUpdated = (updated: ChatConversation) => {
    queryClient.invalidateQueries({ queryKey: ['chat', 'conversations'] })
    queryClient.setQueryData(['chat', 'conversation', updated.id], updated)
    void syncNow()
    broadcastChatEvent({ type: 'conversation-updated', conversationId: updated.id })
  }

  const showListOnMobile = !activeConversationId
  const showChatOnMobile = Boolean(activeConversationId)

  return (
    <div
      className={`flex min-h-0 flex-1 overflow-hidden bg-background ${
        mode === 'page' ? 'h-[calc(100vh-8.5rem)] rounded-xl border border-border shadow-xs' : 'h-full'
      }`}
    >
      {/* Left pane: conversations list */}
      <aside
        className={`flex w-full shrink-0 flex-col border-r border-border bg-card md:w-72 lg:w-80 ${
          showListOnMobile ? 'flex' : 'hidden md:flex'
        }`}
      >
        <div className="flex items-center justify-between gap-2 border-b border-border px-3 py-3">
          <div className="flex items-center gap-2">
            <MessageSquare className="h-4 w-4 text-primary" />
            <h2 className="text-sm font-semibold">{t('chat.conversationsTitle')}</h2>
          </div>
          <div className="flex items-center gap-1.5">
            <Button
              type="button"
              variant="ghost"
              size="icon-sm"
              className="h-8 w-8"
              onClick={() => {
                const next = !soundEnabled
                setSoundEnabled(next)
                setChatSoundEnabled(next)
                if (next) {
                  playChatNotificationSound(true)
                }
              }}
              title={soundEnabled ? t('chat.muteSound') : t('chat.unmuteSound')}
              aria-label={soundEnabled ? t('chat.muteSound') : t('chat.unmuteSound')}
            >
              {soundEnabled ? (
                <Volume2 className="h-4 w-4 text-muted-foreground" />
              ) : (
                <VolumeX className="h-4 w-4 text-muted-foreground" />
              )}
            </Button>
            <Button type="button" size="sm" onClick={() => setNewDialogOpen(true)} className="h-8 gap-1 px-2.5 text-xs">
              <MessageSquarePlus className="h-3.5 w-3.5" />
              {t('chat.newConversationBtn')}
            </Button>
          </div>
        </div>

        <div className="space-y-2 border-b border-border p-2.5">
          <div className="relative">
            <Search className="pointer-events-none absolute left-2.5 top-1/2 h-3.5 w-3.5 -translate-y-1/2 text-muted-foreground" />
            <Input
              value={search}
              onChange={(e) => setSearch(e.target.value)}
              placeholder={t('chat.searchConversationsPlaceholder')}
              className="h-8 pl-8 text-xs"
            />
          </div>
          <div className="flex gap-1">
            {(
              [
                { id: 'all', labelKey: 'chat.filters.all' },
                { id: 'direct', labelKey: 'chat.filters.direct' },
                { id: 'group', labelKey: 'chat.filters.group' },
                { id: 'contextual', labelKey: 'chat.filters.contextual' },
              ] as const
            ).map((f) => (
              <button
                key={f.id}
                type="button"
                onClick={() => setTypeFilter(f.id)}
                className={`flex-1 rounded-md px-2 py-1 text-[11px] font-medium transition-colors ${
                  typeFilter === f.id
                    ? 'bg-primary text-primary-foreground'
                    : 'bg-muted/60 text-muted-foreground hover:bg-muted'
                }`}
              >
                {t(f.labelKey)}
              </button>
            ))}
          </div>
        </div>

        <div className="min-h-0 flex-1 overflow-y-auto divide-y divide-border/60">
          {loadingConversations ? (
            <div className="space-y-2 p-3">
              <Skeleton className="h-14 w-full" />
              <Skeleton className="h-14 w-full" />
              <Skeleton className="h-14 w-full" />
            </div>
          ) : conversations.length === 0 ? (
            <div className="flex flex-col items-center justify-center px-4 py-12 text-center">
              <MessageSquare className="mb-2 h-8 w-8 text-muted-foreground/50" />
              <p className="text-sm font-medium text-muted-foreground">{t('chat.emptyListTitle')}</p>
              <p className="mt-1 text-xs text-muted-foreground/80">
                {t('chat.emptyListDesc')}
              </p>
            </div>
          ) : (
            conversations.map((conv) => {
              const isSelected = conv.id === activeConversationId
              const other = conv.type === 'direct'
                ? conv.participants.find((p) => Number(p.user_id) !== Number(user?.id))
                : null
              const previewText = conv.latest_message
                ? conv.latest_message.body ||
                  (conv.latest_message.attachments?.length ? t('chat.attachmentSentPreview') : t('chat.messagePreviewFallback'))
                : t('chat.noMessagesYet')

              return (
                <button
                  key={conv.id}
                  type="button"
                  onClick={() => setActiveConversationId(conv.id)}
                  className={`flex w-full items-start gap-2.5 px-3 py-2.5 text-left transition-colors ${
                    isSelected ? 'bg-accent' : 'hover:bg-accent/50'
                  }`}
                >
                  <Avatar className="mt-0.5 h-9 w-9 shrink-0">
                    <AvatarImage src={other?.avatar ?? undefined} />
                    <AvatarFallback className="text-xs">
                      {conv.type === 'group' ? (
                        <Users className="h-4 w-4" />
                      ) : conv.type === 'contextual' ? (
                        <Hash className="h-4 w-4" />
                      ) : (
                        getInitials(conv.display_title)
                      )}
                    </AvatarFallback>
                  </Avatar>
                  <div className="min-w-0 flex-1">
                    <div className="flex items-center justify-between gap-1.5">
                      <span className="truncate text-sm font-medium">{conv.display_title}</span>
                      <span className="shrink-0 text-[10px] text-muted-foreground">
                        {formatListTime(conv.last_message_at ?? conv.updated_at, dateLocale)}
                      </span>
                    </div>
                    <div className="mt-0.5 flex items-center justify-between gap-1.5">
                      <p className="truncate text-xs text-muted-foreground">{previewText}</p>
                      {conv.unread_count > 0 && (
                        <Badge className="h-4 min-w-4 shrink-0 justify-center rounded-full px-1 text-[10px]">
                          {conv.unread_count > 99 ? '99+' : conv.unread_count}
                        </Badge>
                      )}
                    </div>
                    {conv.type === 'contextual' && conv.context_type && (
                      <div className="mt-1 flex flex-wrap items-center gap-1">
                        <Badge variant="outline" className="h-4 px-1.5 text-[10px]">
                          {CONTEXT_LABEL_KEYS[conv.context_type] ? t(CONTEXT_LABEL_KEYS[conv.context_type]) : conv.context_type}
                        </Badge>
                        {conv.tenant_name && (
                          <Badge variant="secondary" className="h-4 max-w-[130px] truncate px-1.5 text-[10px]">
                            {conv.tenant_name}
                          </Badge>
                        )}
                      </div>
                    )}
                  </div>
                </button>
              )
            })
          )}
        </div>
      </aside>

      {/* Right pane: active conversation */}
      <section className={`flex min-w-0 flex-1 flex-col bg-background ${showChatOnMobile ? 'flex' : 'hidden md:flex'}`}>
        {currentConversation ? (
          <>
            <header className="flex items-center justify-between gap-2 border-b border-border bg-card px-3 py-2.5">
              <div className="flex min-w-0 items-center gap-2">
                <Button
                  type="button"
                  variant="ghost"
                  size="icon-sm"
                  className="md:hidden"
                  onClick={() => setActiveConversationId(null)}
                  aria-label={t('chat.backToConversationsAria')}
                >
                  <ArrowLeft className="h-4 w-4" />
                </Button>
                <div className="min-w-0">
                  <div className="flex items-center gap-2">
                    <h3 className="truncate text-sm font-semibold">{currentConversation.display_title}</h3>
                    {currentConversation.type === 'contextual' && currentConversation.context_type && (
                      <>
                        <Badge variant="secondary" className="hidden text-[10px] sm:inline-flex">
                          {CONTEXT_LABEL_KEYS[currentConversation.context_type]
                            ? t(CONTEXT_LABEL_KEYS[currentConversation.context_type])
                            : currentConversation.context_type}
                        </Badge>
                        {currentConversation.tenant_name && (
                          <Badge variant="outline" className="hidden max-w-[150px] truncate text-[10px] md:inline-flex">
                            {currentConversation.tenant_name}
                          </Badge>
                        )}
                      </>
                    )}
                  </div>
                  <p className="truncate text-[11px] text-muted-foreground">
                    {t('chat.participantsCount', { count: participants.length })}
                  </p>
                </div>
              </div>

              <div className="flex shrink-0 items-center gap-1">
                {currentConversation.type === 'contextual' && currentConversation.context_url && (
                  <Button
                    type="button"
                    variant="ghost"
                    size="sm"
                    className="hidden h-8 gap-1 text-xs sm:inline-flex"
                    onClick={() => {
                      onCloseDrawer?.()
                      const currentSelected = localStorage.getItem('hrms_selected_tenant')
                      if (
                        currentConversation.tenant_id &&
                        String(currentConversation.tenant_id) !== currentSelected
                      ) {
                        localStorage.setItem('hrms_selected_tenant', String(currentConversation.tenant_id))
                        const base = import.meta.env.BASE_URL.replace(/\/$/, '')
                        window.location.href = `${base}${currentConversation.context_url!}`
                        return
                      }
                      navigate(currentConversation.context_url!)
                    }}
                  >
                    <ExternalLink className="h-3.5 w-3.5" />
                    {t('chat.openRecordBtn')}
                  </Button>
                )}
                <Button
                  type="button"
                  variant="outline"
                  size="sm"
                  className="h-8 gap-1 px-2.5 text-xs"
                  onClick={() => setAddParticipantsOpen(true)}
                  title={t('chat.addColleaguesTitle')}
                >
                  <UserPlus className="h-3.5 w-3.5" />
                  <span className="hidden sm:inline">{t('chat.addColleaguesBtn')}</span>
                </Button>
                <Button
                  type="button"
                  variant="ghost"
                  size="icon-sm"
                  onClick={() => setInfoOpen(true)}
                  title={t('chat.detailsTitle')}
                >
                  <Info className="h-4 w-4" />
                </Button>
              </div>
            </header>

            <div className="min-h-0 flex-1 overflow-y-auto p-4">
              {messagesData?.has_more && (
                <div className="mb-3 flex justify-center">
                  <Button
                    type="button"
                    variant="outline"
                    size="sm"
                    onClick={handleLoadOlder}
                    disabled={loadingOlder}
                    className="h-7 text-xs"
                  >
                    {loadingOlder && <Loader2 className="mr-1.5 h-3 w-3 animate-spin" />}
                    {t('chat.loadOlderBtn')}
                  </Button>
                </div>
              )}

              {loadingMessages ? (
                <div className="space-y-3">
                  <Skeleton className="h-12 w-2/3" />
                  <Skeleton className="ml-auto h-12 w-1/2" />
                  <Skeleton className="h-12 w-3/5" />
                </div>
              ) : messages.length === 0 ? (
                <div className="flex h-full flex-col items-center justify-center text-center">
                  <MessageSquare className="mb-2 h-8 w-8 text-muted-foreground/40" />
                  <p className="text-sm font-medium text-muted-foreground">{t('chat.noMessagesTitle')}</p>
                  <p className="mt-1 text-xs text-muted-foreground">
                    {t('chat.noMessagesDesc')}
                  </p>
                </div>
              ) : (
                <div className="space-y-2.5">
                  {messages.map((msg, idx) => {
                    const prev = idx > 0 ? messages[idx - 1] : null
                    const showSenderName = !prev || prev.sender_id !== msg.sender_id || prev.type === 'system'
                    return (
                      <MessageBubble
                        key={msg.id}
                        message={msg}
                        currentUserId={user?.id ?? 0}
                        conversationType={currentConversation.type}
                        participants={participants}
                        showSenderName={showSenderName}
                      />
                    )
                  })}
                  <div ref={messagesEndRef} />
                </div>
              )}
            </div>

            <MessageComposer
              onSend={async (payload) => {
                await sendMutation.mutateAsync(payload)
              }}
              sending={sendMutation.isPending}
              uploadProgress={uploadProgress}
            />
          </>
        ) : (
          <div className="flex flex-1 flex-col items-center justify-center p-8 text-center">
            <MessageSquare className="mb-3 h-10 w-10 text-muted-foreground/40" />
            <h3 className="text-sm font-semibold">{t('chat.selectConversationTitle')}</h3>
            <p className="mt-1 max-w-xs text-xs text-muted-foreground">
              {t('chat.selectConversationDesc')}
            </p>
            <Button type="button" size="sm" className="mt-4" onClick={() => setNewDialogOpen(true)}>
              <MessageSquarePlus className="mr-1.5 h-4 w-4" />
              {t('chat.startConversationBtn')}
            </Button>
          </div>
        )}
      </section>

      <NewConversationDialog
        open={newDialogOpen}
        onOpenChange={setNewDialogOpen}
        onCreated={(conv) => {
          setTypeFilter('all')
          setActiveConversationId(conv.id)
          queryClient.invalidateQueries({ queryKey: ['chat', 'conversations'] })
        }}
      />

      {currentConversation && (
        <>
          <AddParticipantsDialog
            open={addParticipantsOpen}
            onOpenChange={setAddParticipantsOpen}
            conversation={currentConversation}
            onUpdated={handleConversationUpdated}
          />
          <ConversationInfoDialog
            open={infoOpen}
            onOpenChange={setInfoOpen}
            conversation={currentConversation}
            onOpenAddParticipants={() => setAddParticipantsOpen(true)}
            onUpdated={handleConversationUpdated}
            onLeftConversation={() => {
              setActiveConversationId(null)
              queryClient.invalidateQueries({ queryKey: ['chat', 'conversations'] })
            }}
          />
        </>
      )}
    </div>
  )
}
