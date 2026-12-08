import { useState } from 'react'
import { useMutation, useQuery } from '@tanstack/react-query'
import { Check, Loader2, MessageSquarePlus, Search, Users } from 'lucide-react'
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
import { Tabs, TabsContent, TabsList, TabsTrigger } from '@/components/ui/tabs'
import { Textarea } from '@/components/ui/textarea'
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

interface NewConversationDialogProps {
  open: boolean
  onOpenChange: (open: boolean) => void
  onCreated: (conversation: ChatConversation) => void
}

export function NewConversationDialog({ open, onOpenChange, onCreated }: NewConversationDialogProps) {
  const [tab, setTab] = useState<'direct' | 'group'>('direct')
  const [search, setSearch] = useState('')
  const [groupTitle, setGroupTitle] = useState('')
  const [groupDescription, setGroupDescription] = useState('')
  const [selectedIds, setSelectedIds] = useState<number[]>([])

  const { data: colleagues = [], isLoading } = useQuery({
    queryKey: ['chat', 'colleagues', search],
    queryFn: () => chatApi.getColleagues(search),
    enabled: open,
  })

  const createDirect = useMutation({
    mutationFn: (userId: number) => chatApi.createDirectConversation(userId),
    onSuccess: (conv) => {
      onCreated(conv)
      onOpenChange(false)
      resetForm()
    },
    onError: (err) => toast.error(getApiErrorMessage(err, 'Não foi possível iniciar a conversa.')),
  })

  const createGroup = useMutation({
    mutationFn: () =>
      chatApi.createGroupConversation({
        title: groupTitle.trim(),
        description: groupDescription.trim() || undefined,
        participant_ids: selectedIds,
      }),
    onSuccess: (conv) => {
      toast.success('Grupo criado com sucesso.')
      onCreated(conv)
      onOpenChange(false)
      resetForm()
    },
    onError: (err) => toast.error(getApiErrorMessage(err, 'Não foi possível criar o grupo.')),
  })

  const resetForm = () => {
    setSearch('')
    setGroupTitle('')
    setGroupDescription('')
    setSelectedIds([])
  }

  const toggleParticipant = (id: number) => {
    setSelectedIds((prev) => (prev.includes(id) ? prev.filter((x) => x !== id) : [...prev, id]))
  }

  return (
    <Dialog open={open} onOpenChange={onOpenChange}>
      <DialogContent className="flex max-h-[85vh] flex-col sm:max-w-lg">
        <DialogHeader>
          <DialogTitle className="flex items-center gap-2">
            <MessageSquarePlus className="h-5 w-5 text-primary" />
            Nova conversa
          </DialogTitle>
          <DialogDescription>
            Inicie uma conversa direta com um colega ou crie um grupo de trabalho.
          </DialogDescription>
        </DialogHeader>

        <Tabs value={tab} onValueChange={(v) => setTab(v as 'direct' | 'group')} className="flex min-h-0 flex-1 flex-col">
          <TabsList className="grid w-full grid-cols-2">
            <TabsTrigger value="direct">Conversa direta</TabsTrigger>
            <TabsTrigger value="group">Grupo</TabsTrigger>
          </TabsList>

          <div className="relative mt-3">
            <Search className="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-muted-foreground" />
            <Input
              value={search}
              onChange={(e) => setSearch(e.target.value)}
              placeholder="Pesquisar colega por nome ou e-mail..."
              className="pl-9"
            />
          </div>

          <TabsContent value="direct" className="mt-3 min-h-0 flex-1 overflow-y-auto">
            {isLoading ? (
              <div className="flex items-center justify-center py-8">
                <Loader2 className="h-5 w-5 animate-spin text-muted-foreground" />
              </div>
            ) : colleagues.length === 0 ? (
              <p className="py-8 text-center text-sm text-muted-foreground">Nenhum colega encontrado.</p>
            ) : (
              <div className="divide-y divide-border rounded-md border border-border">
                {colleagues.map((c) => (
                  <button
                    key={c.id}
                    type="button"
                    disabled={createDirect.isPending}
                    onClick={() => createDirect.mutate(c.id)}
                    className="flex w-full items-center gap-3 px-3 py-2.5 text-left transition-colors hover:bg-accent"
                  >
                    <Avatar className="h-9 w-9">
                      <AvatarImage src={c.avatar ?? undefined} />
                      <AvatarFallback>{getInitials(c.name)}</AvatarFallback>
                    </Avatar>
                    <div className="min-w-0 flex-1">
                      <p className="truncate text-sm font-medium">{c.name}</p>
                      <p className="truncate text-xs text-muted-foreground">
                        {[c.position, c.department, c.email].filter(Boolean).join(' · ')}
                      </p>
                    </div>
                  </button>
                ))}
              </div>
            )}
          </TabsContent>

          <TabsContent value="group" className="mt-3 flex min-h-0 flex-1 flex-col space-y-3">
            <div className="space-y-2">
              <div>
                <Label htmlFor="group-title">Nome do grupo</Label>
                <Input
                  id="group-title"
                  value={groupTitle}
                  onChange={(e) => setGroupTitle(e.target.value)}
                  placeholder="Ex: Equipa de Processamento Salarial"
                  className="mt-1"
                />
              </div>
              <div>
                <Label htmlFor="group-desc">Descrição (opcional)</Label>
                <Textarea
                  id="group-desc"
                  value={groupDescription}
                  onChange={(e) => setGroupDescription(e.target.value)}
                  placeholder="Objetivo do grupo..."
                  rows={2}
                  className="mt-1 resize-none"
                />
              </div>
            </div>

            <div className="flex items-center justify-between text-xs text-muted-foreground">
              <span className="flex items-center gap-1">
                <Users className="h-3.5 w-3.5" />
                Selecionar colegas
              </span>
              <span>{selectedIds.length} selecionado(s)</span>
            </div>

            <div className="min-h-0 max-h-52 flex-1 overflow-y-auto divide-y divide-border rounded-md border border-border">
              {isLoading ? (
                <div className="flex items-center justify-center py-6">
                  <Loader2 className="h-5 w-5 animate-spin text-muted-foreground" />
                </div>
              ) : colleagues.length === 0 ? (
                <p className="py-6 text-center text-sm text-muted-foreground">Nenhum colega encontrado.</p>
              ) : (
                colleagues.map((c) => {
                  const checked = selectedIds.includes(c.id)
                  return (
                    <label
                      key={c.id}
                      className="flex cursor-pointer items-center gap-3 px-3 py-2 transition-colors hover:bg-accent"
                    >
                      <Checkbox checked={checked} onCheckedChange={() => toggleParticipant(c.id)} />
                      <Avatar className="h-8 w-8">
                        <AvatarImage src={c.avatar ?? undefined} />
                        <AvatarFallback className="text-xs">{getInitials(c.name)}</AvatarFallback>
                      </Avatar>
                      <div className="min-w-0 flex-1">
                        <p className="truncate text-sm font-medium">{c.name}</p>
                        <p className="truncate text-xs text-muted-foreground">{c.position || c.email}</p>
                      </div>
                      {checked && <Check className="h-4 w-4 text-primary" />}
                    </label>
                  )
                })
              )}
            </div>

            <DialogFooter>
              <Button type="button" variant="outline" onClick={() => onOpenChange(false)}>
                Cancelar
              </Button>
              <Button
                type="button"
                disabled={createGroup.isPending || groupTitle.trim() === '' || selectedIds.length === 0}
                onClick={() => createGroup.mutate()}
              >
                {createGroup.isPending && <Loader2 className="mr-2 h-4 w-4 animate-spin" />}
                Criar grupo
              </Button>
            </DialogFooter>
          </TabsContent>
        </Tabs>
      </DialogContent>
    </Dialog>
  )
}
