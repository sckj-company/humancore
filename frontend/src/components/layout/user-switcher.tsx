import { useEffect, useState } from 'react'
import { useNavigate } from 'react-router-dom'
import { keepPreviousData, useQuery } from '@tanstack/react-query'
import { Building2, Check, ChevronsUpDown, Loader2, RotateCcw, Search, Shield, UserCheck } from 'lucide-react'
import { toast } from 'sonner'
import { api, getApiErrorMessage } from '@/lib/api'
import { queryClient } from '@/lib/query-client'
import { canSwitchUsers, useAuthStore } from '@/stores/auth-store'
import { Button } from '@/components/ui/button'
import { Badge } from '@/components/ui/badge'
import { Input } from '@/components/ui/input'
import {
  Dialog,
  DialogContent,
  DialogDescription,
  DialogHeader,
  DialogTitle,
} from '@/components/ui/dialog'
import { cn } from '@/lib/utils'
import type { User } from '@/types'

interface SwitchableUserOption {
  id: number
  name: string
  email: string
  tenant_id?: number | null
  tenant_name?: string | null
  roles: string[]
  permissions_count: number
  has_explicit_permissions?: boolean
  employee_code?: string | null
  department?: string | null
  position?: string | null
}

export function UserSwitcher() {
  const navigate = useNavigate()
  const user = useAuthStore((s) => s.user)
  const token = useAuthStore((s) => s.token)
  const impersonator = useAuthStore((s) => s.impersonator)
  const startImpersonation = useAuthStore((s) => s.startImpersonation)
  const stopImpersonation = useAuthStore((s) => s.stopImpersonation)

  const [open, setOpen] = useState(false)
  const [search, setSearch] = useState('')
  const [debouncedSearch, setDebouncedSearch] = useState('')
  const [switchingUserId, setSwitchingUserId] = useState<number | null>(null)

  const allowed = canSwitchUsers(user, impersonator)
  const actorToken = impersonator?.token ?? token

  useEffect(() => {
    if (!open) return
    const trimmed = search.trim()
    const timer = window.setTimeout(() => setDebouncedSearch(trimmed), 250)
    return () => window.clearTimeout(timer)
  }, [search, open])

  const handleOpenChange = (nextOpen: boolean) => {
    if (!nextOpen) {
      setSearch('')
      setDebouncedSearch('')
    }
    setOpen(nextOpen)
  }

  const { data: usersList = [], isFetching } = useQuery({
    queryKey: ['auth', 'switchable-users', debouncedSearch, impersonator?.user?.id ?? user?.id],
    queryFn: () =>
      api.get<SwitchableUserOption[]>(
        'auth/switchable-users',
        { search: debouncedSearch || undefined },
        actorToken ? { headers: { Authorization: `Bearer ${actorToken}` } } : undefined,
      ),
    enabled: open && allowed && Boolean(actorToken),
    placeholderData: keepPreviousData,
  })

  if (!allowed || !user) return null

  const primaryRole = user.roles?.[0] ?? 'utilizador'
  const isImpersonating = Boolean(impersonator)

  const handleSelectUser = async (target: SwitchableUserOption) => {
    if (!actorToken) return
    if (target.id === user.id && !isImpersonating) {
      setOpen(false)
      return
    }
    setSwitchingUserId(target.id)
    try {
      const res = await api.post<{ access_token: string; user: User }>(
        `auth/impersonate/${target.id}`,
        { tenant_id: target.tenant_id ?? undefined },
        {
          headers: {
            Authorization: `Bearer ${actorToken}`,
            ...(target.tenant_id ? { 'X-Tenant-ID': String(target.tenant_id) } : {}),
          },
        },
      )
      startImpersonation(res.user, res.access_token, res.user.tenant_id ?? target.tenant_id ?? null)
      queryClient.clear()
      setOpen(false)
      toast.success(`A visualizar o sistema como ${res.user.name} (${res.user.roles?.join(', ') || 'sem papel'})`)
      navigate('/dashboard')
    } catch (error) {
      toast.error(getApiErrorMessage(error, 'Não foi possível alternar para este utilizador.'))
    } finally {
      setSwitchingUserId(null)
    }
  }

  const handleStopImpersonation = () => {
    const adminName = impersonator?.user?.name ?? 'Administrador'
    stopImpersonation()
    queryClient.clear()
    setOpen(false)
    toast.success(`Sessão restaurada para ${adminName}`)
    navigate('/dashboard')
  }

  return (
    <>
      <div className="flex items-center gap-1.5">
        <Button
          type="button"
          variant={isImpersonating ? 'default' : 'outline'}
          size="sm"
          onClick={() => setOpen(true)}
          className={cn(
            'h-8 gap-2 px-2.5 text-xs',
            isImpersonating && 'bg-amber-600 text-white hover:bg-amber-700',
          )}
          title="Selecionar utilizador cadastrado para aplicar as suas permissões"
        >
          <UserCheck className="h-3.5 w-3.5 shrink-0" />
          <span className="max-w-[130px] truncate font-semibold">
            {user.name}
          </span>
          <Badge
            variant={isImpersonating ? 'secondary' : 'outline'}
            className={cn(
              'hidden h-5 px-1.5 text-[10px] sm:inline-flex',
              isImpersonating && 'bg-white/20 text-white border-0',
            )}
          >
            {primaryRole}
          </Badge>
          <ChevronsUpDown className="h-3 w-3 shrink-0 opacity-75" />
        </Button>

        {isImpersonating && (
          <Button
            type="button"
            variant="ghost"
            size="sm"
            onClick={handleStopImpersonation}
            className="h-8 px-2 text-xs text-amber-600 hover:bg-amber-50 hover:text-amber-700 dark:text-amber-400"
            title={`Voltar para ${impersonator?.user?.name ?? 'Administrador'}`}
          >
            <RotateCcw className="h-3.5 w-3.5" />
            <span className="ml-1 hidden md:inline">Sair vista</span>
          </Button>
        )}
      </div>

      <Dialog open={open} onOpenChange={handleOpenChange}>
        <DialogContent className="flex h-[75vh] max-h-[85vh] w-[calc(100vw-2rem)] flex-col overflow-hidden sm:max-w-lg">
          <DialogHeader className="shrink-0">
            <DialogTitle className="flex items-center gap-2">
              <Shield className="h-4 w-4 text-primary" />
              <span>Alternar Utilizador / Permissões</span>
            </DialogTitle>
            <DialogDescription>
              Selecione um utilizador cadastrado para abrir o sistema exactamente com as permissões, empresa e acessos dele.
            </DialogDescription>
          </DialogHeader>

          {isImpersonating && (
            <div className="flex shrink-0 items-center justify-between gap-2 rounded-md border border-amber-300 bg-amber-50 px-3 py-2 text-xs text-amber-900 dark:border-amber-800 dark:bg-amber-950/40 dark:text-amber-200">
              <div className="min-w-0">
                <span className="block font-semibold">A visualizar como: {user.name}</span>
                <span className="block truncate opacity-80">
                  Admin original: {impersonator?.user?.name} ({impersonator?.user?.email})
                </span>
              </div>
              <Button type="button" size="sm" variant="outline" className="h-7 shrink-0 text-xs" onClick={handleStopImpersonation}>
                <RotateCcw className="mr-1 h-3 w-3" /> Voltar
              </Button>
            </div>
          )}

          <div className="relative shrink-0">
            <Search className="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-muted-foreground" />
            <Input
              value={search}
              onChange={(event) => setSearch(event.target.value)}
              placeholder="Pesquisar utilizador (ex: Silva, email, cargo)..."
              className="pl-9 pr-9"
            />
            {isFetching && (
              <Loader2 className="pointer-events-none absolute right-3 top-1/2 h-4 w-4 -translate-y-1/2 animate-spin text-muted-foreground" />
            )}
          </div>

          <div className="min-h-0 flex-1 overflow-y-auto divide-y divide-border">
            {usersList.length > 0 ? (
              usersList.map((u) => {
                const isSelected = u.id === user.id
                const isBusy = switchingUserId === u.id
                return (
                  <button
                    key={u.id}
                    type="button"
                    disabled={switchingUserId !== null}
                    onClick={() => handleSelectUser(u)}
                    className={cn(
                      'flex w-full items-center gap-3 px-2.5 py-3 text-left transition-colors hover:bg-accent',
                      isSelected && 'bg-accent/60',
                    )}
                  >
                    <div className="flex h-9 w-9 shrink-0 items-center justify-center rounded-full bg-primary/10 text-xs font-bold text-primary">
                      {(u.name || 'U').charAt(0).toUpperCase()}
                    </div>
                    <div className="min-w-0 flex-1">
                      <div className="flex flex-wrap items-center gap-1.5">
                        <span className="truncate text-sm font-semibold text-foreground">{u.name}</span>
                        {u.roles.map((r) => (
                          <Badge key={r} variant="secondary" className="h-4 px-1.5 text-[10px]">
                            {r}
                          </Badge>
                        ))}
                      </div>
                      <div className="truncate text-xs text-muted-foreground">{u.email}</div>
                      <div className="mt-0.5 flex flex-wrap items-center gap-2 text-[11px] text-muted-foreground">
                        {u.tenant_name && (
                          <span className="inline-flex items-center gap-1">
                            <Building2 className="h-3 w-3" /> {u.tenant_name}
                          </span>
                        )}
                        {(u.department || u.position) && (
                          <span>
                            {[u.department, u.position].filter(Boolean).join(' · ')}
                          </span>
                        )}
                        <span className="font-mono text-[10px]">
                          {u.permissions_count} permissões
                        </span>
                      </div>
                    </div>
                    {isBusy ? (
                      <Loader2 className="h-4 w-4 shrink-0 animate-spin text-primary" />
                    ) : isSelected ? (
                      <Check className="h-4 w-4 shrink-0 text-primary" />
                    ) : null}
                  </button>
                )
              })
            ) : (
              <p className="py-8 text-center text-sm text-muted-foreground">
                {isFetching ? 'A carregar utilizadores...' : 'Nenhum utilizador encontrado.'}
              </p>
            )}
          </div>
        </DialogContent>
      </Dialog>
    </>
  )
}
