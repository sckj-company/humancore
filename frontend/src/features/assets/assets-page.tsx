import { useEffect, useState } from 'react'
import { useSearchParams } from 'react-router-dom'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { Loader2, Pencil, Plus, Trash2 } from 'lucide-react'
import { toast } from 'sonner'
import { api, getApiErrorMessage } from '@/lib/api'
import { useAuthStore, hasAnyRole } from '@/stores/auth-store'
import { Card, CardContent } from '@/components/ui/card'
import { Button } from '@/components/ui/button'
import { Badge } from '@/components/ui/badge'
import { Checkbox } from '@/components/ui/checkbox'
import { Input } from '@/components/ui/input'
import { Label } from '@/components/ui/label'
import { Textarea } from '@/components/ui/textarea'
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select'
import {
  Dialog,
  DialogContent,
  DialogDescription,
  DialogFooter,
  DialogHeader,
  DialogTitle,
} from '@/components/ui/dialog'
import { PageHeader, LoadingState, EmptyState, ErrorState } from '@/components/shared/page-header'
import { EmployeeCombobox } from '@/components/shared/employee-combobox'
import { ReportExportBar } from '@/components/shared/report-export-bar'
import type { Paginated } from '@/types'

interface AssetRow {
  id: number
  employee_id: number
  name: string
  category: string
  category_label: string
  asset_code?: string | null
  serial_number?: string | null
  brand_model?: string | null
  condition: string
  condition_label: string
  status: string
  status_label: string
  estimated_value: number
  chargeable_amount: number
  assigned_at?: string | null
  notes?: string | null
  employee?: { id: number; full_name: string; employee_code: string } | null
}

const categoryLabels: Record<string, string> = {
  equipment: 'Equipamento',
  vehicle: 'Viatura',
  uniform: 'Fardamento',
  phone: 'Telefone / Cartão',
  laptop: 'Computador',
  tool: 'Ferramenta',
  key_card: 'Chave / Cartão de Acesso',
  other: 'Outro',
}

const statusLabels: Record<string, string> = {
  assigned: 'Atribuído',
  returned: 'Devolvido',
  damaged_pending: 'Danificado (Pendente)',
  lost_unreturned: 'Extraviado',
  maintenance: 'Manutenção',
}

export function AssetsPage() {
  const [searchParams, setSearchParams] = useSearchParams()
  const qc = useQueryClient()
  const user = useAuthStore((s) => s.user)
  const canManage = hasAnyRole(user, ['super-admin', 'admin', 'hr-manager', 'manager'])

  const [search, setSearch] = useState('')
  const [employeeId, setEmployeeId] = useState(() => searchParams.get('employee_id') ?? '')
  const [statusFilter, setStatusFilter] = useState('all')
  const [categoryFilter, setCategoryFilter] = useState('all')
  const [selectedIds, setSelectedIds] = useState<number[]>([])
  const [dialogOpen, setDialogOpen] = useState(false)
  const [editing, setEditing] = useState<AssetRow | null>(null)

  const [form, setForm] = useState({
    employee_id: '',
    name: '',
    category: 'equipment',
    asset_code: '',
    serial_number: '',
    condition: 'good',
    status: 'assigned',
    estimated_value: '',
    assigned_at: new Date().toISOString().slice(0, 10),
    notes: '',
  })

  useEffect(() => {
    const paramEmp = searchParams.get('employee_id') ?? ''
    setEmployeeId(paramEmp)
    setForm((p) => ({ ...p, employee_id: paramEmp }))
  }, [searchParams])

  const query = useQuery({
    queryKey: ['assets-global', search, employeeId, statusFilter, categoryFilter],
    queryFn: () =>
      api.get<Paginated<AssetRow>>('assets', {
        search: search || undefined,
        employee_id: employeeId ? Number(employeeId) : undefined,
        status: statusFilter !== 'all' ? statusFilter : undefined,
        category: categoryFilter !== 'all' ? categoryFilter : undefined,
        per_page: 30,
      }),
  })

  const openCreate = () => {
    setEditing(null)
    setForm({
      employee_id: employeeId || '',
      name: '',
      category: 'equipment',
      asset_code: '',
      serial_number: '',
      condition: 'good',
      status: 'assigned',
      estimated_value: '',
      assigned_at: new Date().toISOString().slice(0, 10),
      notes: '',
    })
    setDialogOpen(true)
  }

  const openEdit = (item: AssetRow) => {
    setEditing(item)
    setForm({
      employee_id: String(item.employee_id),
      name: item.name,
      category: item.category,
      asset_code: item.asset_code ?? '',
      serial_number: item.serial_number ?? '',
      condition: item.condition,
      status: item.status,
      estimated_value: String(item.estimated_value ?? ''),
      assigned_at: item.assigned_at ?? new Date().toISOString().slice(0, 10),
      notes: item.notes ?? '',
    })
    setDialogOpen(true)
  }

  const saveMutation = useMutation({
    mutationFn: () => {
      const payload = {
        employee_id: Number(form.employee_id),
        name: form.name,
        category: form.category,
        asset_code: form.asset_code || null,
        serial_number: form.serial_number || null,
        condition: form.condition,
        status: form.status,
        estimated_value: form.estimated_value ? Number(form.estimated_value) : 0,
        assigned_at: form.assigned_at || null,
        notes: form.notes || null,
      }
      return editing ? api.put(`assets/${editing.id}`, payload) : api.post('assets', payload)
    },
    onSuccess: () => {
      toast.success(editing ? 'Activo atualizado.' : 'Activo atribuído com sucesso.')
      setDialogOpen(false)
      qc.invalidateQueries({ queryKey: ['assets-global'] })
    },
    onError: (e) => toast.error(getApiErrorMessage(e, 'Erro ao guardar activo.')),
  })

  const deleteMutation = useMutation({
    mutationFn: (id: number) => api.delete(`assets/${id}`),
    onSuccess: () => {
      toast.success('Activo removido.')
      qc.invalidateQueries({ queryKey: ['assets-global'] })
    },
    onError: (e) => toast.error(getApiErrorMessage(e, 'Erro ao remover activo.')),
  })

  const rows = query.data?.data ?? []
  const allIds = rows.map((r) => r.id)
  const allSelected = allIds.length > 0 && allIds.every((id) => selectedIds.includes(id))
  const toggleAll = () => {
    setSelectedIds((prev) => (allSelected ? prev.filter((id) => !allIds.includes(id)) : [...new Set([...prev, ...allIds])]))
  }
  const toggleOne = (id: number) => {
    setSelectedIds((prev) => (prev.includes(id) ? prev.filter((x) => x !== id) : [...prev, id]))
  }

  return (
    <div className="space-y-6">
      <PageHeader
        eyebrow="Pessoas"
        title="Activos & Bens"
        description="Inventário de equipamentos, fardamento e bens atribuídos aos funcionários"
        actions={
          <div className="flex flex-wrap items-center gap-2">
            <ReportExportBar
              endpoint="assets/report.pdf"
              filenamePrefix="relatorio-activos"
              selectedIds={selectedIds}
              onClearSelection={() => setSelectedIds([])}
              filters={{
                search: search || undefined,
                employee_id: employeeId ? Number(employeeId) : undefined,
                status: statusFilter !== 'all' ? statusFilter : undefined,
                category: categoryFilter !== 'all' ? categoryFilter : undefined,
              }}
            />
            {canManage && (
              <Button onClick={openCreate}>
                <Plus className="mr-2 h-4 w-4" />
                Atribuir Activo
              </Button>
            )}
          </div>
        }
      />

      <Card>
        <CardContent className="flex flex-wrap items-end gap-3 pt-6">
          <div className="flex-1 min-w-[200px] space-y-1.5">
            <Label className="text-xs">Pesquisar</Label>
            <Input
              value={search}
              onChange={(e) => setSearch(e.target.value)}
              placeholder="Nome, código de activo ou funcionário..."
            />
          </div>
          <div className="w-[240px] space-y-1.5">
            <Label className="text-xs">Funcionário</Label>
            <EmployeeCombobox
              allowAll
              value={employeeId}
              onChange={(v) => {
                setEmployeeId(v)
                const next = new URLSearchParams(searchParams)
                if (v) next.set('employee_id', v)
                else next.delete('employee_id')
                setSearchParams(next, { replace: true })
              }}
            />
          </div>
          <div className="space-y-1.5">
            <Label className="text-xs">Categoria</Label>
            <Select value={categoryFilter} onValueChange={setCategoryFilter}>
              <SelectTrigger className="w-[170px]"><SelectValue /></SelectTrigger>
              <SelectContent>
                <SelectItem value="all">Todas</SelectItem>
                {Object.entries(categoryLabels).map(([k, label]) => (
                  <SelectItem key={k} value={k}>{label}</SelectItem>
                ))}
              </SelectContent>
            </Select>
          </div>
          <div className="space-y-1.5">
            <Label className="text-xs">Estado</Label>
            <Select value={statusFilter} onValueChange={setStatusFilter}>
              <SelectTrigger className="w-[160px]"><SelectValue /></SelectTrigger>
              <SelectContent>
                <SelectItem value="all">Todos</SelectItem>
                {Object.entries(statusLabels).map(([k, label]) => (
                  <SelectItem key={k} value={k}>{label}</SelectItem>
                ))}
              </SelectContent>
            </Select>
          </div>
        </CardContent>
      </Card>

      {query.isLoading && <LoadingState />}
      {query.isError && <ErrorState message="Não foi possível carregar os activos." onRetry={query.refetch} />}
      {!query.isLoading && rows.length === 0 && (
        <EmptyState title="Sem activos" description="Nenhum activo encontrado para os critérios selecionados." />
      )}

      {rows.length > 0 && (
        <Card>
          <CardContent className="p-0">
            <div className="overflow-x-auto">
              <table className="w-full min-w-[900px]">
                <thead className="border-b border-border bg-muted/30 text-left text-xs uppercase text-muted-foreground">
                  <tr>
                    <th className="w-10 px-4 py-3">
                      <Checkbox checked={allSelected} onCheckedChange={toggleAll} aria-label="Selecionar todos" />
                    </th>
                    <th className="px-4 py-3 font-medium">Funcionário</th>
                    <th className="px-4 py-3 font-medium">Activo</th>
                    <th className="px-4 py-3 font-medium">Categoria</th>
                    <th className="px-4 py-3 font-medium">Ref. / Série</th>
                    <th className="px-4 py-3 font-medium text-right">Valor Estimado</th>
                    <th className="px-4 py-3 font-medium">Estado</th>
                    {canManage && <th className="px-4 py-3 font-medium text-right">Ações</th>}
                  </tr>
                </thead>
                <tbody className="divide-y divide-border text-sm">
                  {rows.map((r) => (
                    <tr key={r.id} className="hover:bg-muted/30">
                      <td className="px-4 py-3">
                        <Checkbox
                          checked={selectedIds.includes(r.id)}
                          onCheckedChange={() => toggleOne(r.id)}
                          aria-label={`Selecionar ${r.name}`}
                        />
                      </td>
                      <td className="px-4 py-3">
                        <p className="font-medium">{r.employee?.full_name ?? `#${r.employee_id}`}</p>
                        <p className="text-xs text-muted-foreground">{r.employee?.employee_code}</p>
                      </td>
                      <td className="px-4 py-3 font-medium">{r.name}</td>
                      <td className="px-4 py-3 text-muted-foreground">{r.category_label}</td>
                      <td className="px-4 py-3 text-muted-foreground">{r.asset_code ?? r.serial_number ?? '—'}</td>
                      <td className="px-4 py-3 text-right font-mono">
                        {Number(r.estimated_value).toLocaleString('pt-AO', { minimumFractionDigits: 2 })} AOA
                      </td>
                      <td className="px-4 py-3">
                        <Badge variant="outline">{r.status_label}</Badge>
                      </td>
                      {canManage && (
                        <td className="px-4 py-3 text-right">
                          <div className="flex justify-end gap-1">
                            <Button variant="ghost" size="icon-sm" onClick={() => openEdit(r)}>
                              <Pencil className="h-3.5 w-3.5" />
                            </Button>
                            <Button variant="ghost" size="icon-sm" className="text-destructive" onClick={() => deleteMutation.mutate(r.id)}>
                              <Trash2 className="h-3.5 w-3.5" />
                            </Button>
                          </div>
                        </td>
                      )}
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
          </CardContent>
        </Card>
      )}

      <Dialog open={dialogOpen} onOpenChange={setDialogOpen}>
        <DialogContent className="sm:max-w-lg">
          <DialogHeader>
            <DialogTitle>{editing ? 'Editar Activo' : 'Atribuir Activo'}</DialogTitle>
            <DialogDescription>Pesquise e selecione o funcionário responsável pelo bem.</DialogDescription>
          </DialogHeader>
          <div className="grid gap-4 py-2 min-w-0 [&>*]:min-w-0">
            <div className="space-y-1.5">
              <Label>Funcionário *</Label>
              <EmployeeCombobox
                value={form.employee_id}
                onChange={(v) => setForm((p) => ({ ...p, employee_id: v }))}
                disabled={Boolean(editing)}
              />
            </div>
            <div className="grid grid-cols-2 gap-3">
              <div className="space-y-1.5">
                <Label>Nome do Activo *</Label>
                <Input value={form.name} onChange={(e) => setForm((p) => ({ ...p, name: e.target.value }))} />
              </div>
              <div className="space-y-1.5">
                <Label>Categoria</Label>
                <Select value={form.category} onValueChange={(v) => setForm((p) => ({ ...p, category: v }))}>
                  <SelectTrigger><SelectValue /></SelectTrigger>
                  <SelectContent>
                    {Object.entries(categoryLabels).map(([k, label]) => (
                      <SelectItem key={k} value={k}>{label}</SelectItem>
                    ))}
                  </SelectContent>
                </Select>
              </div>
            </div>
            <div className="grid grid-cols-2 gap-3">
              <div className="space-y-1.5">
                <Label>Código / Património</Label>
                <Input value={form.asset_code} onChange={(e) => setForm((p) => ({ ...p, asset_code: e.target.value }))} />
              </div>
              <div className="space-y-1.5">
                <Label>Valor Estimado (AOA)</Label>
                <Input type="number" min="0" value={form.estimated_value} onChange={(e) => setForm((p) => ({ ...p, estimated_value: e.target.value }))} />
              </div>
            </div>
            <div className="grid grid-cols-2 gap-3">
              <div className="space-y-1.5">
                <Label>Estado</Label>
                <Select value={form.status} onValueChange={(v) => setForm((p) => ({ ...p, status: v }))}>
                  <SelectTrigger><SelectValue /></SelectTrigger>
                  <SelectContent>
                    {Object.entries(statusLabels).map(([k, label]) => (
                      <SelectItem key={k} value={k}>{label}</SelectItem>
                    ))}
                  </SelectContent>
                </Select>
              </div>
              <div className="space-y-1.5">
                <Label>Data de Atribuição</Label>
                <Input type="date" value={form.assigned_at} onChange={(e) => setForm((p) => ({ ...p, assigned_at: e.target.value }))} />
              </div>
            </div>
            <div className="space-y-1.5">
              <Label>Observações</Label>
              <Textarea rows={2} value={form.notes} onChange={(e) => setForm((p) => ({ ...p, notes: e.target.value }))} />
            </div>
          </div>
          <DialogFooter>
            <Button variant="outline" onClick={() => setDialogOpen(false)}>Cancelar</Button>
            <Button
              disabled={!form.employee_id || !form.name || saveMutation.isPending}
              onClick={() => saveMutation.mutate()}
            >
              {saveMutation.isPending && <Loader2 className="mr-2 h-4 w-4 animate-spin" />}
              Guardar
            </Button>
          </DialogFooter>
        </DialogContent>
      </Dialog>
    </div>
  )
}
