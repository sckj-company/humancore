import { useMemo, useState } from 'react'
import { useMutation, useQuery } from '@tanstack/react-query'
import { useTranslation } from 'react-i18next'
import { Loader2, Search, UserPlus } from 'lucide-react'
import { toast } from 'sonner'
import { chatApi } from '../chat-api'
import { getApiErrorMessage } from '@/lib/api'
import { Avatar, AvatarFallback, AvatarImage } from '@/components/ui/avatar'
import { Button } from '@/components/ui/button'
import { Checkbox } from '@/components/ui/checkbox'
import {
  Dialog,
  DialogContent,
  DialogDescription,
  DialogFooter,
  DialogHeader,
  DialogTitle,
} from '@/components/ui/dialog'
import { Input } from '@/components/ui/input'
import { Label } from '@/components/ui/label'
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

interface AddParticipantsDialogProps {
  open: boolean
  onOpenChange: (open: boolean) => void
  conversation: ChatConversation
  onUpdated: (conversation: ChatConversation) => void
}

export function AddParticipantsDialog({ open, onOpenChange, conversation, onUpdated }: AddParticipantsDialogProps) {
  const { t } = useTranslation()
  const [search, setSearch] = useState('')
  const [selectedIds, setSelectedIds] = useState<number[]>([])
  const [groupTitle, setGroupTitle] = useState('')

  const { data: colleagues = [], isLoading } = useQuery({
    queryKey: ['chat', 'colleagues', search],
    queryFn: () => chatApi.getColleagues(search),
    enabled: open,
  })

  const existingIds = useMemo(
    () => new Set(conversation.participants.map((p) => Number(p.user_id))),
    [conversation.participants],
  )

  const availableColleagues = useMemo(
    () => colleagues.filter((c) => !existingIds.has(Number(c.id))),
    [colleagues, existingIds],
  )

  const mutation = useMutation({
    mutationFn: () =>
      chatApi.addParticipants(conversation.id, {
        user_ids: selectedIds,
        group_title: conversation.type === 'direct' && groupTitle.trim() ? groupTitle.trim() : undefined,
      }),
    onSuccess: (updated) => {
      toast.success(t('chat.addParticipants.addedToast'))
      onUpdated(updated)
      setSelectedIds([])
      setGroupTitle('')
      setSearch('')
      onOpenChange(false)
    },
    onError: (err) => toast.error(getApiErrorMessage(err, t('chat.addParticipants.addError'))),
  })

  const toggle = (id: number) => {
    setSelectedIds((prev) => (prev.includes(id) ? prev.filter((x) => x !== id) : [...prev, id]))
  }

  return (
    <Dialog open={open} onOpenChange={onOpenChange}>
      <DialogContent className="flex max-h-[85vh] flex-col sm:max-w-md">
        <DialogHeader>
          <DialogTitle className="flex items-center gap-2">
            <UserPlus className="h-5 w-5 text-primary" />
            {t('chat.addParticipants.title')}
          </DialogTitle>
          <DialogDescription>
            {conversation.type === 'direct'
              ? t('chat.addParticipants.directDesc')
              : t('chat.addParticipants.groupDesc')}
          </DialogDescription>
        </DialogHeader>

        {conversation.type === 'direct' && (
          <div>
            <Label htmlFor="new-group-name">{t('chat.addParticipants.groupNameOptional')}</Label>
            <Input
              id="new-group-name"
              value={groupTitle}
              onChange={(e) => setGroupTitle(e.target.value)}
              placeholder={t('chat.addParticipants.groupNamePlaceholder')}
              className="mt-1"
            />
          </div>
        )}

        <div className="relative">
          <Search className="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-muted-foreground" />
          <Input
            value={search}
            onChange={(e) => setSearch(e.target.value)}
            placeholder={t('chat.addParticipants.searchPlaceholder')}
            className="pl-9"
          />
        </div>

        <div className="min-h-0 max-h-60 flex-1 overflow-y-auto divide-y divide-border rounded-md border border-border">
          {isLoading ? (
            <div className="flex items-center justify-center py-8">
              <Loader2 className="h-5 w-5 animate-spin text-muted-foreground" />
            </div>
          ) : availableColleagues.length === 0 ? (
            <p className="py-8 text-center text-sm text-muted-foreground">
              {t('chat.addParticipants.allIncluded')}
            </p>
          ) : (
            availableColleagues.map((c) => {
              const checked = selectedIds.includes(c.id)
              return (
                <label
                  key={c.id}
                  className="flex cursor-pointer items-center gap-3 px-3 py-2.5 transition-colors hover:bg-accent"
                >
                  <Checkbox checked={checked} onCheckedChange={() => toggle(c.id)} />
                  <Avatar className="h-8 w-8">
                    <AvatarImage src={c.avatar ?? undefined} />
                    <AvatarFallback className="text-xs">{getInitials(c.name)}</AvatarFallback>
                  </Avatar>
                  <div className="min-w-0 flex-1">
                    <p className="truncate text-sm font-medium">{c.name}</p>
                    <p className="truncate text-xs text-muted-foreground">{c.position || c.email}</p>
                  </div>
                </label>
              )
            })
          )}
        </div>

        <DialogFooter>
          <Button type="button" variant="outline" onClick={() => onOpenChange(false)}>
            {t('chat.addParticipants.cancel')}
          </Button>
          <Button
            type="button"
            disabled={mutation.isPending || selectedIds.length === 0}
            onClick={() => mutation.mutate()}
          >
            {mutation.isPending && <Loader2 className="mr-2 h-4 w-4 animate-spin" />}
            {t('chat.addParticipants.addBtn', { count: selectedIds.length })}
          </Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>
  )
}
