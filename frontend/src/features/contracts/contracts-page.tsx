import { useEffect, useState } from 'react'
import { Link, useSearchParams } from 'react-router-dom'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { ExternalLink, FileCheck, FileText, Loader2, Pencil, Plus } from 'lucide-react'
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
import { DocumentSignaturesButton } from '@/features/signatures/mobile-signature-dialog'
import type { Paginated } from '@/types'

interface ContractRow {
  id: number
  employee_id: number
  contract_type: string
  base_salary: number
  annual_bonus_target?: number | null
  salary_frequency: string
  work_hours_per_week: number
  start_date: string
  end_date?: string | null
  notes?: string | null
  is_active: boolean
  is_homologated?: boolean
  homologated_at?: string | null
  homologation_document_path?: string | null
  homologation_document_url?: string | null
  employee?: { id: number; full_name: string; employee_code: string; nationality?: string | null; is_foreign?: boolean } | null
  position?: { id: number; title: string } | null
  department?: { id: number; name: string } | null
}

const contractTypeLabels: Record<string, string> = {
  permanent: 'Tempo Indeterminado',
  fixed_term: 'Termo Certo',
  temporary: 'Temporário',
  internship: 'Estágio',
  probation: 'Período Experimental',
  freelance: 'Prestação de Serviços',
}

export function ContractsPage() {
  const [searchParams, setSearchParams] = useSearchParams()
  const qc = useQueryClient()
  const user = useAuthStore((s) => s.user)
  const canManage = hasAnyRole(user, ['super-admin', 'admin', 'hr-manager'])

  const [search, setSearch] = useState('')
  const [employeeId, setEmployeeId] = useState(() => searchParams.get('employee_id') ?? '')
  const [statusFilter, setStatusFilter] = useState('all')
  const [typeFilter, setTypeFilter] = useState('all')
  const [homologationFilter, setHomologationFilter] = useState('all')
  const [selectedIds, setSelectedIds] = useState<number[]>([])
  const [dialogOpen, setDialogOpen] = useState(false)
  const [editingContract, setEditingContract] = useState<ContractRow | null>(null)
  const [homologateTarget, setHomologateTarget] = useState<ContractRow | null>(null)
  const [homologateForm, setHomologateForm] = useState({
    is_homologated: true,
    homologated_at: new Date().toISOString().slice(0, 10),
  })
  const [homologateFile, setHomologateFile] = useState<File | null>(null)

  const [form, setForm] = useState({
    employee_id: '',
    contract_type: 'permanent',
    base_salary: '',
    annual_bonus_target: '',
    salary_frequency: 'monthly',
    work_hours_per_week: '40',
    start_date: new Date().toISOString().slice(0, 10),
    end_date: '',
    notes: '',
  })

  useEffect(() => {
    const paramEmp = searchParams.get('employee_id') ?? ''
    setEmployeeId(paramEmp)
    setForm((p) => ({ ...p, employee_id: paramEmp }))
  }, [searchParams])

  const query = useQuery({
    queryKey: ['contracts-global', search, employeeId, statusFilter, typeFilter, homologationFilter],
    queryFn: () =>
      api.get<Paginated<ContractRow>>('contracts', {
        search: search || undefined,
        employee_id: employeeId ? Number(employeeId) : undefined,
        status: statusFilter !== 'all' ? (statusFilter === 'active' ? 1 : 0) : undefined,
        type: typeFilter !== 'all' ? typeFilter : undefined,
        homologation: homologationFilter !== 'all' ? homologationFilter : undefined,
        per_page: 30,
      }),
  })

  const openCreate = () => {
    setEditingContract(null)
    setForm({
      employee_id: employeeId || '',
      contract_type: 'permanent',
      base_salary: '',
      annual_bonus_target: '',
      salary_frequency: 'monthly',
      work_hours_per_week: '40',
      start_date: new Date().toISOString().slice(0, 10),
      end_date: '',
      notes: '',
    })
    setDialogOpen(true)
  }

  const openEdit = (contract: ContractRow) => {
    setEditingContract(contract)
    setForm({
      employee_id: String(contract.employee_id),
      contract_type: contract.contract_type,
      base_salary: contract.base_salary != null ? String(contract.base_salary) : '',
      annual_bonus_target: contract.annual_bonus_target != null ? String(contract.annual_bonus_target) : '',
      salary_frequency: contract.salary_frequency ?? 'monthly',
      work_hours_per_week: contract.work_hours_per_week != null ? String(contract.work_hours_per_week) : '40',
      start_date: contract.start_date ? String(contract.start_date).slice(0, 10) : '',
      end_date: contract.end_date ? String(contract.end_date).slice(0, 10) : '',
      notes: contract.notes ?? '',
    })
    setDialogOpen(true)
  }

  const saveMutation = useMutation({
    mutationFn: () => {
      const payload = {
        contract_type: form.contract_type,
        base_salary: Number(form.base_salary),
        annual_bonus_target: form.annual_bonus_target !== '' ? Number(form.annual_bonus_target) : null,
        salary_frequency: form.salary_frequency,
        work_hours_per_week: Number(form.work_hours_per_week || 40),
        start_date: form.start_date,
        end_date: form.end_date || null,
        notes: form.notes || null,
      }
      if (editingContract) {
        return api.put(`contracts/${editingContract.id}`, payload)
      }
      return api.post(`employees/${form.employee_id}/contracts`, payload)
    },
    onSuccess: () => {
      toast.success(editingContract ? 'Contrato atualizado com sucesso.' : 'Contrato criado com sucesso.')
      setDialogOpen(false)
      setEditingContract(null)
      qc.invalidateQueries({ queryKey: ['contracts-global'] })
      qc.invalidateQueries({ queryKey: ['employees'] })
    },
    onError: (e) => toast.error(getApiErrorMessage(e, editingContract ? 'Erro ao atualizar contrato.' : 'Erro ao criar contrato.')),
  })

  const openHomologate = (contract: ContractRow) => {
    setHomologateTarget(contract)
    setHomologateFile(null)
    setHomologateForm({
      is_homologated: true,
      homologated_at: contract.homologated_at ? String(contract.homologated_at).slice(0, 10) : new Date().toISOString().slice(0, 10),
    })
  }

  const homologateMutation = useMutation({
    mutationFn: () => {
      if (!homologateTarget) throw new Error('Contrato não selecionado.')
      if (
        homologateForm.is_homologated
        && homologateTarget.employee?.is_foreign
        && !homologateFile
        && !homologateTarget.homologation_document_path
      ) {
        throw new Error('Para funcionários estrangeiros é obrigatório anexar o comprovativo de homologação do contrato.')
      }
      const fd = new FormData()
      fd.append('is_homologated', homologateForm.is_homologated ? '1' : '0')
      if (homologateForm.is_homologated && homologateForm.homologated_at) {
        fd.append('homologated_at', homologateForm.homologated_at)
      }
      if (homologateFile) {
        fd.append('homologation_document', homologateFile)
      }
      return api.upload(`contracts/${homologateTarget.id}/homologate`, fd)
    },
    onSuccess: () => {
      const empId = homologateTarget?.employee_id
      toast.success(
        homologateForm.is_homologated
          ? 'Contrato homologado com sucesso.'
          : 'Homologação do contrato removida.',
      )
      setHomologateTarget(null)
      setHomologateFile(null)
      qc.invalidateQueries({ queryKey: ['contracts-global'] })
      qc.invalidateQueries({ queryKey: ['employees'] })
      if (empId) {
        qc.invalidateQueries({ queryKey: ['employees', String(empId)] })
        qc.invalidateQueries({ queryKey: ['employee-contracts', String(empId)] })
        qc.invalidateQueries({ queryKey: ['employee-documents', String(empId)] })
      }
    },
    onError: (e) => toast.error(getApiErrorMessage(e, 'Erro ao atualizar homologação do contrato.')),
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
        title="Contratos"
        description="Listagem global de contratos de trabalho, vigência e salários base"
        actions={
          <div className="flex flex-wrap items-center gap-2">
            <ReportExportBar
              endpoint="contracts/report.pdf"
              filenamePrefix="relatorio-contratos"
              selectedIds={selectedIds}
              onClearSelection={() => setSelectedIds([])}
              filters={{
                search: search || undefined,
                employee_id: employeeId ? Number(employeeId) : undefined,
                status: statusFilter !== 'all' ? (statusFilter === 'active' ? 1 : 0) : undefined,
                type: typeFilter !== 'all' ? typeFilter : undefined,
              }}
            />
            {canManage && (
              <Button onClick={openCreate}>
                <Plus className="mr-2 h-4 w-4" />
                Novo Contrato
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
              placeholder="Nome ou código do funcionário..."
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
            <Label className="text-xs">Tipo</Label>
            <Select value={typeFilter} onValueChange={setTypeFilter}>
              <SelectTrigger className="w-[180px]"><SelectValue /></SelectTrigger>
              <SelectContent>
                <SelectItem value="all">Todos</SelectItem>
                {Object.entries(contractTypeLabels).map(([k, label]) => (
                  <SelectItem key={k} value={k}>{label}</SelectItem>
                ))}
              </SelectContent>
            </Select>
          </div>
          <div className="space-y-1.5">
            <Label className="text-xs">Estado</Label>
            <Select value={statusFilter} onValueChange={setStatusFilter}>
              <SelectTrigger className="w-[140px]"><SelectValue /></SelectTrigger>
              <SelectContent>
                <SelectItem value="all">Todos</SelectItem>
                <SelectItem value="active">Ativo</SelectItem>
                <SelectItem value="inactive">Inativo</SelectItem>
              </SelectContent>
            </Select>
          </div>
          <div className="space-y-1.5">
            <Label className="text-xs">Homologação</Label>
            <Select value={homologationFilter} onValueChange={setHomologationFilter}>
              <SelectTrigger className="w-[180px]"><SelectValue /></SelectTrigger>
              <SelectContent>
                <SelectItem value="all">Todas</SelectItem>
                <SelectItem value="homologated">Homologados</SelectItem>
                <SelectItem value="non_homologated">Não homologados</SelectItem>
              </SelectContent>
            </Select>
          </div>
        </CardContent>
      </Card>

      {query.isLoading && <LoadingState />}
      {query.isError && <ErrorState message="Não foi possível carregar os contratos." onRetry={query.refetch} />}
      {!query.isLoading && rows.length === 0 && (
        <EmptyState title="Sem contratos" description="Nenhum contrato encontrado para os filtros selecionados." />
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
                    <th className="px-4 py-3 font-medium">Tipo</th>
                    <th className="px-4 py-3 font-medium">Cargo / Depto.</th>
                    <th className="px-4 py-3 font-medium">Vigência</th>
                    <th className="px-4 py-3 font-medium text-right">Salário Base</th>
                    <th className="px-4 py-3 font-medium text-right">Bónus Anual</th>
                    <th className="px-4 py-3 font-medium">Estado</th>
                    <th className="px-4 py-3 font-medium">Homologação</th>
                    <th className="px-4 py-3 font-medium text-right">Ações</th>
                  </tr>
                </thead>
                <tbody className="divide-y divide-border text-sm">
                  {rows.map((r) => (
                    <tr key={r.id} className="hover:bg-muted/30">
                      <td className="px-4 py-3">
                        <Checkbox
                          checked={selectedIds.includes(r.id)}
                          onCheckedChange={() => toggleOne(r.id)}
                          aria-label={`Selecionar contrato ${r.id}`}
                        />
                      </td>
                      <td className="px-4 py-3">
                        <p className="font-medium">{r.employee?.full_name ?? `#${r.employee_id}`}</p>
                        <p className="text-xs text-muted-foreground">{r.employee?.employee_code}</p>
                      </td>
                      <td className="px-4 py-3">{contractTypeLabels[r.contract_type] ?? r.contract_type}</td>
                      <td className="px-4 py-3 text-muted-foreground">
                        {r.position?.title ?? '—'} {r.department?.name ? `· ${r.department.name}` : ''}
                      </td>
                      <td className="px-4 py-3 text-muted-foreground">
                        {r.start_date} – {r.end_date ?? 'Sem termo'}
                      </td>
                      <td className="px-4 py-3 text-right font-mono font-medium">
                        {Number(r.base_salary).toLocaleString('pt-AO', { minimumFractionDigits: 2 })} AOA
                      </td>
                      <td className="px-4 py-3 text-right font-mono text-muted-foreground">
                        {r.annual_bonus_target != null
                          ? `${Number(r.annual_bonus_target).toLocaleString('pt-AO', { minimumFractionDigits: 2 })} AOA`
                          : '—'}
                      </td>
                      <td className="px-4 py-3">
                        <Badge className={r.is_active ? 'bg-success/10 text-success' : 'bg-muted text-muted-foreground'}>
                          {r.is_active ? 'Ativo' : 'Inativo'}
                        </Badge>
                      </td>
                      <td className="px-4 py-3">
                        {r.is_homologated ? (
                          <div className="space-y-0.5">
                            <Badge className="bg-emerald-500/15 text-emerald-700 dark:text-emerald-300" variant="secondary">
                              Homologado
                            </Badge>
                            <div className="flex items-center gap-1.5 text-[11px] text-muted-foreground">
                              {r.homologated_at && <span>{r.homologated_at}</span>}
                              {r.homologation_document_url && (
                                <a
                                  href={r.homologation_document_url}
                                  target="_blank"
                                  rel="noreferrer"
                                  className="inline-flex items-center gap-0.5 text-primary hover:underline"
                                >
                                  <FileText className="h-3 w-3" />
                                  Comprov.
                                </a>
                              )}
                            </div>
                          </div>
                        ) : (
                          <div className="space-y-0.5">
                            <Badge className="bg-rose-500/10 text-rose-700 dark:text-rose-400" variant="secondary">
                              Não homologado
                            </Badge>
                            {r.employee?.is_foreign && (
                              <p className="text-[11px] text-amber-600 dark:text-amber-400">Estrangeiro (comprov. obrigatório)</p>
                            )}
                          </div>
                        )}
                      </td>
                      <td className="px-4 py-3 text-right">
                        <div className="flex justify-end gap-1">
                          <DocumentSignaturesButton
                            signableType="contract"
                            signableId={r.id}
                            documentTitle={`Contrato #${r.id}`}
                            compact
                          />
                          {canManage && (
                            <Button variant="ghost" size="sm" onClick={() => openHomologate(r)}>
                              <FileCheck className="h-3.5 w-3.5 mr-1" />
                              Homologar
                            </Button>
                          )}
                          {canManage && (
                            <Button variant="ghost" size="sm" onClick={() => openEdit(r)}>
                              <Pencil className="h-3.5 w-3.5 mr-1" />
                              Editar
                            </Button>
                          )}
                          <Button asChild variant="ghost" size="sm">
                            <Link to={`/employees/${r.employee_id}`}>
                              <ExternalLink className="h-3.5 w-3.5 mr-1" />
                              Perfil
                            </Link>
                          </Button>
                        </div>
                      </td>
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
            <DialogTitle>{editingContract ? 'Editar Contrato' : 'Novo Contrato'}</DialogTitle>
            <DialogDescription>
              {editingContract
                ? `Atualize os dados do contrato de ${editingContract.employee?.full_name ?? `#${editingContract.employee_id}`}.`
                : 'Pesquise e selecione o funcionário para registar um contrato.'}
            </DialogDescription>
          </DialogHeader>
          <div className="grid gap-4 py-2 min-w-0 [&>*]:min-w-0">
            {!editingContract && (
              <div className="space-y-1.5">
                <Label>Funcionário *</Label>
                <EmployeeCombobox
                  value={form.employee_id}
                  onChange={(v) => setForm((p) => ({ ...p, employee_id: v }))}
                />
              </div>
            )}
            <div className="grid grid-cols-2 gap-3">
              <div className="space-y-1.5">
                <Label>Tipo de Contrato</Label>
                <Select value={form.contract_type} onValueChange={(v) => setForm((p) => ({ ...p, contract_type: v }))}>
                  <SelectTrigger><SelectValue /></SelectTrigger>
                  <SelectContent>
                    {Object.entries(contractTypeLabels).map(([k, label]) => (
                      <SelectItem key={k} value={k}>{label}</SelectItem>
                    ))}
                  </SelectContent>
                </Select>
              </div>
              <div className="space-y-1.5">
                <Label>Salário Base (AOA) *</Label>
                <Input
                  type="number"
                  min="0"
                  step="0.01"
                  value={form.base_salary}
                  onChange={(e) => setForm((p) => ({ ...p, base_salary: e.target.value }))}
                />
              </div>
            </div>
            <div className="space-y-1.5">
              <Label>Bónus Anual de Referência (AOA)</Label>
              <Input
                type="number"
                min="0"
                step="0.01"
                placeholder="Ex: 500000"
                value={form.annual_bonus_target}
                onChange={(e) => setForm((p) => ({ ...p, annual_bonus_target: e.target.value }))}
              />
            </div>
            <div className="grid grid-cols-2 gap-3">
              <div className="space-y-1.5">
                <Label>Data de Início *</Label>
                <Input
                  type="date"
                  value={form.start_date}
                  onChange={(e) => setForm((p) => ({ ...p, start_date: e.target.value }))}
                />
              </div>
              <div className="space-y-1.5">
                <Label>Data de Fim (opcional)</Label>
                <Input
                  type="date"
                  min={form.start_date}
                  value={form.end_date}
                  onChange={(e) => setForm((p) => ({ ...p, end_date: e.target.value }))}
                />
              </div>
            </div>
            <div className="space-y-1.5">
              <Label>Observações</Label>
              <Textarea
                rows={2}
                value={form.notes}
                onChange={(e) => setForm((p) => ({ ...p, notes: e.target.value }))}
              />
            </div>
          </div>
          <DialogFooter>
            <Button variant="outline" onClick={() => setDialogOpen(false)}>Cancelar</Button>
            <Button
              disabled={!form.employee_id || !form.base_salary || !form.start_date || saveMutation.isPending}
              onClick={() => saveMutation.mutate()}
            >
              {saveMutation.isPending && <Loader2 className="mr-2 h-4 w-4 animate-spin" />}
              {editingContract ? 'Atualizar' : 'Guardar'}
            </Button>
          </DialogFooter>
        </DialogContent>
      </Dialog>

      <Dialog
        open={Boolean(homologateTarget)}
        onOpenChange={(open) => {
          if (!open) {
            setHomologateTarget(null)
            setHomologateFile(null)
          }
        }}
      >
        <DialogContent className="sm:max-w-md">
          <DialogHeader>
            <DialogTitle>Homologação do Contrato</DialogTitle>
            <DialogDescription>
              {homologateTarget?.employee?.full_name
                ? `Contrato de ${homologateTarget.employee.full_name}`
                : 'Atualize o estado de homologação do contrato.'}
            </DialogDescription>
          </DialogHeader>
          <div className="space-y-4 py-2">
            {homologateTarget?.employee?.is_foreign && (
              <div className="rounded-md border border-amber-200 bg-amber-50 p-3 text-xs text-amber-800 dark:border-amber-900/50 dark:bg-amber-950/40 dark:text-amber-200">
                Funcionário estrangeiro: é obrigatório anexar o comprovativo de homologação do contrato.
              </div>
            )}

            <label className="flex items-center gap-2 text-sm font-medium cursor-pointer">
              <input
                type="checkbox"
                checked={homologateForm.is_homologated}
                onChange={(e) => setHomologateForm((f) => ({ ...f, is_homologated: e.target.checked }))}
                className="h-4 w-4 rounded border-input"
              />
              Contrato homologado
            </label>

            {homologateForm.is_homologated && (
              <div className="space-y-3">
                <div className="space-y-1.5">
                  <Label>Data de homologação</Label>
                  <Input
                    type="date"
                    value={homologateForm.homologated_at}
                    onChange={(e) => setHomologateForm((f) => ({ ...f, homologated_at: e.target.value }))}
                  />
                </div>
                <div className="space-y-1.5">
                  <Label>
                    Comprovativo de Homologação
                    {homologateTarget?.employee?.is_foreign && !homologateTarget?.homologation_document_path ? ' *' : ''}
                  </Label>
                  <Input
                    type="file"
                    accept=".pdf,.doc,.docx,.jpg,.jpeg,.png,.webp"
                    onChange={(e) => setHomologateFile(e.target.files?.[0] ?? null)}
                  />
                  {homologateTarget?.homologation_document_url && (
                    <a
                      href={homologateTarget.homologation_document_url}
                      target="_blank"
                      rel="noreferrer"
                      className="inline-flex items-center gap-1 text-xs text-primary hover:underline"
                    >
                      <FileText className="h-3.5 w-3.5" />
                      Ver comprovativo atual
                    </a>
                  )}
                </div>
              </div>
            )}
          </div>
          <DialogFooter>
            <Button
              type="button"
              variant="outline"
              onClick={() => setHomologateTarget(null)}
              disabled={homologateMutation.isPending}
            >
              Cancelar
            </Button>
            <Button
              type="button"
              onClick={() => homologateMutation.mutate()}
              disabled={homologateMutation.isPending}
            >
              {homologateMutation.isPending ? (
                <Loader2 className="mr-1.5 h-4 w-4 animate-spin" />
              ) : (
                <FileCheck className="mr-1.5 h-4 w-4" />
              )}
              Guardar Homologação
            </Button>
          </DialogFooter>
        </DialogContent>
      </Dialog>
    </div>
  )
}
