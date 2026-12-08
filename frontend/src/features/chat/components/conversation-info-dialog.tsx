import { useMutation } from '@tanstack/react-query'
import { ExternalLink, LogOut, Trash2, UserPlus, Users } from 'lucide-react'
import { useNavigate } from 'react-router-dom'
import { toast } from 'sonner'
import { chatApi } from '../chat-api'
import { getApiErrorMessage } from '@/lib/api'
import { useAuthStore, hasAnyRole } from '@/stores/auth-store'
import { Avatar, AvatarFallback, AvatarImage } from '@/components/ui/avatar'
import { Badge } from '@/components/ui/badge'
import { Button } from '@/components/ui/button'
import {
  Dialog,
  DialogContent,
  DialogDescription,
  DialogHeader,
  DialogTitle,
} from '@/components/ui/dialog'
import type { ChatConversation } from '@/types/chat'

function getInitials(name?: string | null): string {
  if (!name) return '?'
  return name
    .split(' ')
    .filter(Boolean)
    .slice(0, 2)
    .map((p) => p[0]?.toUpperCase() ?? '')
    .join('')
}

function formatReadTime(iso?: string | null): string {
  if (!iso) return 'Ainda não visualizou'
  try {
    return `Visto ${new Intl.DateTimeFormat('pt-PT', {
      day: '2-digit',
      month: '2-digit',
      hour: '2-digit',
      minute: '2-digit',
    }).format(new Date(iso))}`
  } catch {
    return 'Visualizado'
  }
}

interface ConversationInfoDialogProps {
  open: boolean
  onOpenChange: (open: boolean) => void
  conversation: ChatConversation
  onOpenAddParticipants: () => void
  onUpdated: (conversation: ChatConversation) => void
  onLeftConversation: () => void
}

export function ConversationInfoDialog({
  open,
  onOpenChange,
  conversation,
  onOpenAddParticipants,
  onUpdated,
  onLeftConversation,
}: ConversationInfoDialogProps) {
  const navigate = useNavigate()
  const user = useAuthStore((s) => s.user)
  const myParticipant = conversation.participants.find((p) => Number(p.user_id) === Number(user?.id))
  const canManage =
    myParticipant?.role === 'owner' || hasAnyRole(user, ['admin', 'super-admin'])

  const removeMutation = useMutation({
    mutationFn: (userId: number) => chatApi.removeParticipant(conversation.id, userId),
    onSuccess: (updated, userId) => {
      if (Number(userId) === Number(user?.id)) {
        toast.success('Saiu da conversa.')
        onOpenChange(false)
        onLeftConversation()
      } else {
        toast.success('Participante removido.')
        onUpdated(updated)
      }
    },
    onError: (err) => toast.error(getApiErrorMessage(err, 'Não foi possível atualizar os participantes.')),
  })

  return (
    <Dialog open={open} onOpenChange={onOpenChange}>
      <DialogContent className="flex max-h-[85vh] flex-col sm:max-w-md">
        <DialogHeader>
          <DialogTitle className="flex items-center gap-2">
            <Users className="h-5 w-5 text-primary" />
            <span className="truncate">{conversation.display_title}</span>
          </DialogTitle>
          <DialogDescription>
            {conversation.description || `${conversation.participants.length} participante(s) na conversa`}
          </DialogDescription>
        </DialogHeader>

        {conversation.type === 'contextual' && conversation.context_url && (
          <Button
            type="button"
            variant="outline"
            size="sm"
            className="w-full justify-between"
            onClick={() => {
              onOpenChange(false)
              navigate(conversation.context_url!)
            }}
          >
            <span className="truncate">Abrir {conversation.context_label || 'registo associado'}</span>
            <ExternalLink className="h-3.5 w-3.5 shrink-0" />
          </Button>
        )}

        <div className="flex items-center justify-between pt-1">
          <span className="text-xs font-medium text-muted-foreground">
            Participantes ({conversation.participants.length})
          </span>
          <Button
            type="button"
            variant="outline"
            size="sm"
            onClick={() => {
              onOpenChange(false)
              onOpenAddParticipants()
            }}
          >
            <UserPlus className="mr-1.5 h-3.5 w-3.5" />
            Adicionar colegas
          </Button>
        </div>

        <div className="min-h-0 max-h-64 flex-1 overflow-y-auto divide-y divide-border rounded-md border border-border">
          {conversation.participants.map((p) => {
            const isSelf = Number(p.user_id) === Number(user?.id)
            return (
              <div key={p.id} className="flex items-center gap-3 px-3 py-2.5">
                <Avatar className="h-8 w-8">
                  <AvatarImage src={p.avatar ?? undefined} />
                  <AvatarFallback className="text-xs">{getInitials(p.name)}</AvatarFallback>
                </Avatar>
                <div className="min-w-0 flex-1">
                  <div className="flex items-center gap-1.5">
                    <p className="truncate text-sm font-medium">
                      {p.name} {isSelf ? '(Você)' : ''}
                    </p>
                    {p.role === 'owner' && (
                      <Badge variant="secondary" className="text-[10px]">
                        Criador
                      </Badge>
                    )}
                  </div>
                  <p className="truncate text-[11px] text-muted-foreground">{formatReadTime(p.last_read_at)}</p>
                </div>
                {conversation.type !== 'direct' && !isSelf && canManage && (
                  <Button
                    type="button"
                    variant="ghost"
                    size="icon-sm"
                    disabled={removeMutation.isPending}
                    onClick={() => removeMutation.mutate(p.user_id)}
                    title="Remover da conversa"
                  >
                    <Trash2 className="h-3.5 w-3.5 text-destructive" />
                  </Button>
                )}
              </div>
            )
          })}
        </div>

        {conversation.type !== 'direct' && user && (
          <Button
            type="button"
            variant="outline"
            className="w-full text-destructive hover:text-destructive"
            disabled={removeMutation.isPending}
            onClick={() => removeMutation.mutate(user.id)}
          >
            <LogOut className="mr-2 h-4 w-4" />
            Sair da conversa
          </Button>
        )}
      </DialogContent>
    </Dialog>
  )
}
