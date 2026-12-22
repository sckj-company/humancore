import { useEffect, useRef, useState } from 'react'
import { Link, useSearchParams } from 'react-router-dom'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { useTranslation } from 'react-i18next'
import { AlertTriangle, CheckCircle2, ExternalLink, FileCheck, FileDown, FileText, FileUp, History, Loader2, MoreHorizontal, Pencil, Plus, Scale, X } from 'lucide-react'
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
import {
  DropdownMenu,
  DropdownMenuContent,
  DropdownMenuItem,
  DropdownMenuSeparator,
  DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu'
import { PageHeader, LoadingState, EmptyState, ErrorState } from '@/components/shared/page-header'
import { EmployeeCombobox } from '@/components/shared/employee-combobox'
import { ReportExportBar } from '@/components/shared/report-export-bar'
import { DocumentSignaturesButton } from '@/features/signatures/mobile-signature-dialog'
import { ContractTerminationDialog } from '@/features/employees/components/contract-termination-dialog'
import { ContractHistoryDialog } from '@/features/contracts/contract-history-dialog'
import type { ContractListSummary, Department, EmployeeContract, Paginated } from '@/types'

interface ContractRow {
  id: number
  employee_id: number
  contract_type: string
  base_salary: number
  annual_bonus_target?: number | null
  meal_allowance?: number | null
  transport_allowance?: number | null
  service_allowance?: number | null
  attendance_bonus?: number | null
  salary_frequency: string
  work_hours_per_week: number
  start_date: string
  end_date?: string | null
  notes?: string | null
  current_version?: number
  latest_update_reason?: string | null
  is_active: boolean
  is_homologated?: boolean
  homologated_at?: string | null
  homologation_document_path?: string | null
  homologation_document_url?: string | null
  terminated_at?: string | null
  termination_document_url?: string | null
  termination_document_name?: string | null
  employee?: { id: number; full_name: string; employee_code: string; nationality?: string | null; is_foreign?: boolean; status?: string | null } | null
  position?: { id: number; title: string } | null
  department?: { id: number; name: string } | null
}

const CONTRACT_TYPE_KEYS: Record<string, string> = {
  permanent: 'contractsPage.types.permanent',
  fixed_term: 'contractsPage.types.fixed_term',
  temporary: 'contractsPage.types.temporary',
  internship: 'contractsPage.types.internship',
  probation: 'contractsPage.types.probation',
  freelance: 'contractsPage.types.freelance',
}

export function ContractsPage({ embeddedEmployee }: { embeddedEmployee?: { id: number; full_name: string } } = {}) {
  const { t } = useTranslation()
  const [searchParams, setSearchParams] = useSearchParams()
  const qc = useQueryClient()
  const user = useAuthStore((s) => s.user)
  const canManage = hasAnyRole(user, ['super-admin', 'admin', 'hr-manager'])

  const [search, setSearch] = useState('')
  const [employeeId, setEmployeeId] = useState(() => embeddedEmployee ? String(embeddedEmployee.id) : (searchParams.get('employee_id') ?? ''))
  const [departmentId, setDepartmentId] = useState('all')
  const [statusFilter, setStatusFilter] = useState('active')
  const [typeFilter, setTypeFilter] = useState('all')
  const [homologationFilter, setHomologationFilter] = useState('all')
  const [nationalityFilter, setNationalityFilter] = useState('all')
  const [page, setPage] = useState(1)
  const [selectedIds, setSelectedIds] = useState<number[]>([])

  const departmentsQuery = useQuery({
    queryKey: ['departments-list'],
    queryFn: () => api.get<Paginated<Department>>('departments', { per_page: 100 }),
  })
  const departments = departmentsQuery.data?.data ?? []
  const [dialogOpen, setDialogOpen] = useState(false)
  const [editingContract, setEditingContract] = useState<ContractRow | null>(null)
  const [homologateTarget, setHomologateTarget] = useState<ContractRow | null>(null)
  const [homologateForm, setHomologateForm] = useState({
    is_homologated: true,
    homologated_at: new Date().toISOString().slice(0, 10),
  })
  const [homologateFile, setHomologateFile] = useState<File | null>(null)
  const [terminateTarget, setTerminateTarget] = useState<ContractRow | null>(null)
  const [historyTarget, setHistoryTarget] = useState<ContractRow | null>(null)
  const updateReasonRef = useRef<HTMLTextAreaElement | null>(null)
  const [closureUploadTarget, setClosureUploadTarget] = useState<ContractRow | null>(null)
  const [closureFile, setClosureFile] = useState<File | null>(null)

  const [form, setForm] = useState({
    employee_id: '',
    contract_type: 'permanent',
    base_salary: '',
    annual_bonus_target: '',
    meal_allowance: '',
    transport_allowance: '',
    service_allowance: '',
    attendance_bonus: '',
    salary_frequency: 'monthly',
    work_hours_per_week: '40',
    start_date: new Date().toISOString().slice(0, 10),
    end_date: '',
    notes: '',
    update_reason: '',
  })

  useEffect(() => {
    const paramEmp = embeddedEmployee ? String(embeddedEmployee.id) : (searchParams.get('employee_id') ?? '')
    setEmployeeId(paramEmp)
    setForm((p) => ({ ...p, employee_id: paramEmp }))
  }, [searchParams])

  const query = useQuery({
    queryKey: ['contracts-global', search, employeeId, departmentId, statusFilter, typeFilter, homologationFilter, nationalityFilter, page],
    queryFn: () =>
      api.get<Paginated<ContractRow> & { summary?: ContractListSummary }>('contracts', {
        search: search || undefined,
        employee_id: employeeId ? Number(employeeId) : undefined,
        department_id: departmentId !== 'all' ? Number(departmentId) : undefined,
        status: statusFilter !== 'all' ? statusFilter : undefined,
        type: typeFilter !== 'all' ? typeFilter : undefined,
        homologation: homologationFilter !== 'all' ? homologationFilter : undefined,
        nationality_scope: nationalityFilter !== 'all' ? nationalityFilter : undefined,
        page,
        per_page: 20,
      }),
  })

  const hasActiveFilters =
    search.trim() !== ''
    || employeeId !== ''
    || departmentId !== 'all'
    || statusFilter !== 'all'
    || typeFilter !== 'all'
    || homologationFilter !== 'all'
    || nationalityFilter !== 'all'

  const resetAllFilters = () => {
    setSearch('')
    setEmployeeId('')
    setDepartmentId('all')
    setStatusFilter('all')
    setTypeFilter('all')
    setHomologationFilter('all')
    setNationalityFilter('all')
    setPage(1)
    if (searchParams.has('employee_id')) {
      const next = new URLSearchParams(searchParams)
      next.delete('employee_id')
      setSearchParams(next, { replace: true })
    }
  }

  const openCreate = () => {
    setEditingContract(null)
    setForm({
      employee_id: employeeId || '',
      contract_type: 'permanent',
      base_salary: '',
      annual_bonus_target: '',
      meal_allowance: '',
      transport_allowance: '',
      service_allowance: '',
      attendance_bonus: '',
      salary_frequency: 'monthly',
      work_hours_per_week: '40',
      start_date: new Date().toISOString().slice(0, 10),
      end_date: '',
      notes: '',
      update_reason: '',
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
      meal_allowance: contract.meal_allowance != null ? String(contract.meal_allowance) : '',
      transport_allowance: contract.transport_allowance != null ? String(contract.transport_allowance) : '',
      service_allowance: contract.service_allowance != null ? String(contract.service_allowance) : '',
      attendance_bonus: contract.attendance_bonus != null ? String(contract.attendance_bonus) : '',
      salary_frequency: contract.salary_frequency ?? 'monthly',
      work_hours_per_week: contract.work_hours_per_week != null ? String(contract.work_hours_per_week) : '40',
      start_date: contract.start_date ? String(contract.start_date).slice(0, 10) : '',
      end_date: contract.end_date ? String(contract.end_date).slice(0, 10) : '',
      notes: contract.notes ?? '',
      update_reason: '',
    })
    setDialogOpen(true)
  }

  const saveMutation = useMutation({
    mutationFn: () => {
      const payload: Record<string, unknown> = {
        contract_type: form.contract_type,
        base_salary: Number(form.base_salary),
        annual_bonus_target: form.annual_bonus_target !== '' ? Number(form.annual_bonus_target) : null,
        meal_allowance: Number(form.meal_allowance),
        transport_allowance: Number(form.transport_allowance),
        service_allowance: Number(form.service_allowance),
        attendance_bonus: Number(form.attendance_bonus),
        salary_frequency: form.salary_frequency,
        work_hours_per_week: Number(form.work_hours_per_week || 40),
        start_date: form.start_date,
        end_date: form.end_date || null,
        notes: form.notes || null,
      }
      if (editingContract) {
        payload.update_reason = form.update_reason.trim()
        return api.put(`contracts/${editingContract.id}`, payload)
      }
      return api.post(`employees/${form.employee_id}/contracts`, payload)
    },
    onSuccess: () => {
      toast.success(editingContract ? t('contractsPage.updatedToast') : t('contractsPage.createdToast'))
      const editedId = editingContract?.id
      setDialogOpen(false)
      setEditingContract(null)
      qc.invalidateQueries({ queryKey: ['contracts-global'] })
      qc.invalidateQueries({ queryKey: ['employee-contracts'] })
      qc.invalidateQueries({ queryKey: ['employees'] })
      qc.invalidateQueries({ queryKey: ['employee-payroll-settings'] })
      qc.invalidateQueries({ queryKey: ['payroll-period-validations'] })
      qc.invalidateQueries({ queryKey: ['payroll-period'] })
      qc.invalidateQueries({ queryKey: ['hr-dashboard'] })
      if (editedId) {
        qc.invalidateQueries({ queryKey: ['contract-versions', editedId] })
      }
    },
    onError: (e) => toast.error(getApiErrorMessage(e, editingContract ? t('contractsPage.updateError') : t('contractsPage.createError'))),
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
      if (!homologateTarget) throw new Error(t('contractsPage.noContractSelectedError'))
      if (
        homologateForm.is_homologated
        && homologateTarget.employee?.is_foreign
        && !homologateFile
        && !homologateTarget.homologation_document_path
      ) {
        throw new Error(t('contractsPage.foreignProofError'))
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
          ? t('contractsPage.homologatedToast')
          : t('contractsPage.homologationRemovedToast'),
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
    onError: (e) => toast.error(getApiErrorMessage(e, t('contractsPage.homologationError'))),
  })

  const uploadClosureMutation = useMutation({
    mutationFn: () => {
      if (!closureUploadTarget || !closureFile) throw new Error('Selecione o ficheiro assinado.')
      const fd = new FormData()
      fd.append('file', closureFile)
      return api.upload(`contracts/${closureUploadTarget.id}/termination-document`, fd)
    },
    onSuccess: () => {
      toast.success(t('contractsPage.closureUploadedToast', { defaultValue: 'Documento de fecho assinado carregado com sucesso.' }))
      setClosureUploadTarget(null)
      setClosureFile(null)
      qc.invalidateQueries({ queryKey: ['contracts-global'] })
      qc.invalidateQueries({ queryKey: ['employees'] })
    },
    onError: (e) => toast.error(getApiErrorMessage(e, t('contractsPage.closureUploadError', { defaultValue: 'Erro ao carregar documento de fecho.' }))),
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
      {!embeddedEmployee ? (
        <PageHeader
        eyebrow={t('contractsPage.eyebrow')}
        title={t('contractsPage.title')}
        description={t('contractsPage.description')}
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
                department_id: departmentId !== 'all' ? Number(departmentId) : undefined,
                status: statusFilter !== 'all' ? statusFilter : undefined,
                type: typeFilter !== 'all' ? typeFilter : undefined,
                homologation: homologationFilter !== 'all' ? homologationFilter : undefined,
                nationality_scope: nationalityFilter !== 'all' ? nationalityFilter : undefined,
              }}
            />
            <DropdownMenu>
              <DropdownMenuTrigger asChild>
                <Button variant="outline">
                  <FileText className="mr-2 h-4 w-4" />
                  Gerar Modelo de Contrato
                </Button>
              </DropdownMenuTrigger>
              <DropdownMenuContent align="end" className="w-64">
                <DropdownMenuItem
                  onClick={() => {
                    void api.downloadFile(
                      'contracts/template.pdf?type=fixed_term',
                      'modelo-contrato-tempo-determinado.pdf'
                    )
                  }}
                >
                  <FileDown className="mr-2 h-4 w-4 text-primary" />
                  Tempo Determinado (PDF)
                </DropdownMenuItem>
                <DropdownMenuItem
                  onClick={() => {
                    void api.downloadFile(
                      'contracts/template.pdf?type=permanent',
                      'modelo-contrato-tempo-indeterminado.pdf'
                    )
                  }}
                >
                  <FileDown className="mr-2 h-4 w-4 text-primary" />
                  Tempo Indeterminado (PDF)
                </DropdownMenuItem>
              </DropdownMenuContent>
            </DropdownMenu>
            {canManage && (
              <Button onClick={openCreate}>
                <Plus className="mr-2 h-4 w-4" />
                {t('contractsPage.newContract')}
              </Button>
            )}
          </div>
        }
      />
      ) : (
        <div className="flex flex-wrap items-center justify-end gap-2">
          {canManage && (
            <Button size="sm" onClick={openCreate}>
              <Plus className="mr-1.5 h-4 w-4" />
              {t('contractsPage.newContract')}
            </Button>
          )}
        </div>
      )}

      {!embeddedEmployee && query.data?.summary && (
        <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-6">
          <Card
            role="button"
            tabIndex={0}
            onClick={() => {
              setStatusFilter('all')
              setHomologationFilter('all')
              setPage(1)
            }}
            className={`cursor-pointer p-4 transition-all hover:bg-muted/40 ${
              statusFilter === 'all' && homologationFilter === 'all' ? 'ring-2 ring-primary' : ''
            }`}
          >
            <p className="text-xs font-medium text-muted-foreground">{t('contractsPage.dashboard.total', { defaultValue: 'Total Contratos' })}</p>
            <p className="mt-1 text-2xl font-bold">{query.data.summary.total}</p>
          </Card>
          <Card
            role="button"
            tabIndex={0}
            onClick={() => {
              setStatusFilter(statusFilter === 'active' ? 'all' : 'active')
              setPage(1)
            }}
            className={`cursor-pointer p-4 transition-all hover:bg-muted/40 ${
              statusFilter === 'active' ? 'ring-2 ring-primary' : ''
            }`}
          >
            <p className="text-xs font-medium text-muted-foreground">{t('contractsPage.dashboard.active', { defaultValue: 'Ativos' })}</p>
            <p className="mt-1 text-2xl font-bold text-emerald-600 dark:text-emerald-400">{query.data.summary.active}</p>
          </Card>
          <Card
            role="button"
            tabIndex={0}
            onClick={() => {
              setHomologationFilter(homologationFilter === 'homologated' ? 'all' : 'homologated')
              setPage(1)
            }}
            className={`cursor-pointer p-4 transition-all hover:bg-muted/40 ${
              homologationFilter === 'homologated' ? 'ring-2 ring-primary' : ''
            }`}
          >
            <p className="text-xs font-medium text-muted-foreground">{t('contractsPage.dashboard.homologated', { defaultValue: 'Homologados' })}</p>
            <p className="mt-1 text-2xl font-bold text-emerald-600 dark:text-emerald-400">{query.data.summary.homologated}</p>
          </Card>
          <Card
            role="button"
            tabIndex={0}
            onClick={() => {
              setHomologationFilter(homologationFilter === 'non_homologated' ? 'all' : 'non_homologated')
              setPage(1)
            }}
            className={`cursor-pointer p-4 transition-all hover:bg-muted/40 ${
              homologationFilter === 'non_homologated' ? 'ring-2 ring-primary' : ''
            }`}
          >
            <p className="text-xs font-medium text-muted-foreground">{t('contractsPage.dashboard.nonHomologated', { defaultValue: 'Não Homologados' })}</p>
            <p className="mt-1 text-2xl font-bold text-rose-600 dark:text-rose-400">{query.data.summary.non_homologated}</p>
          </Card>
          <Card
            role="button"
            tabIndex={0}
            onClick={() => {
              setStatusFilter(statusFilter === 'expiring_soon' ? 'all' : 'expiring_soon')
              setPage(1)
            }}
            className={`cursor-pointer p-4 transition-all hover:bg-muted/40 ${
              statusFilter === 'expiring_soon' ? 'ring-2 ring-primary' : ''
            }`}
          >
            <p className="text-xs font-medium text-muted-foreground">{t('contractsPage.dashboard.expiringSoon', { defaultValue: 'A Expirar (60d)' })}</p>
            <p className="mt-1 text-2xl font-bold text-amber-600 dark:text-amber-400">{query.data.summary.expiring_soon}</p>
          </Card>
          <Card
            role="button"
            tabIndex={0}
            onClick={() => {
              setStatusFilter(statusFilter === 'expired' ? 'all' : 'expired')
              setPage(1)
            }}
            className={`cursor-pointer p-4 transition-all hover:bg-muted/40 ${
              statusFilter === 'expired' ? 'ring-2 ring-primary' : ''
            }`}
          >
            <p className="text-xs font-medium text-muted-foreground">{t('contractsPage.dashboard.expired', { defaultValue: 'Caducados' })}</p>
            <p className="mt-1 text-2xl font-bold text-destructive">{query.data.summary.expired}</p>
          </Card>
        </div>
      )}

      {!embeddedEmployee && query.data?.summary && (query.data.summary.expired > 0 || query.data.summary.terminated > 0 || query.data.summary.inactive > 0) && (
        <div className="flex flex-wrap items-center justify-between gap-3 rounded-lg border border-amber-500/40 bg-amber-500/10 px-4 py-3 text-sm">
          <div className="flex items-center gap-2 text-amber-800 dark:text-amber-300">
            <AlertTriangle className="h-4 w-4 shrink-0" />
            <span className="font-medium">
              {t('contractsPage.alertsBannerTitle', { defaultValue: 'Alertas de contratos:' })}
            </span>
          </div>
          <div className="flex flex-wrap items-center gap-2">
            {query.data.summary.expired > 0 && (
              <button
                type="button"
                onClick={() => {
                  setStatusFilter(statusFilter === 'expired' ? 'all' : 'expired')
                  setPage(1)
                }}
                className={`inline-flex items-center gap-1.5 rounded-full border px-2.5 py-1 text-xs font-medium transition-colors ${
                  statusFilter === 'expired'
                    ? 'border-amber-600 bg-amber-600 text-white'
                    : 'border-amber-500/40 bg-background text-amber-700 hover:bg-amber-500/20 dark:text-amber-300'
                }`}
              >
                <span>{t('contractsPage.dashboard.expired', { defaultValue: 'Caducados' })}:</span>
                <span className="font-bold">{query.data.summary.expired}</span>
              </button>
            )}
            {query.data.summary.terminated > 0 && (
              <button
                type="button"
                onClick={() => {
                  setStatusFilter(statusFilter === 'terminated' ? 'all' : 'terminated')
                  setPage(1)
                }}
                className={`inline-flex items-center gap-1.5 rounded-full border px-2.5 py-1 text-xs font-medium transition-colors ${
                  statusFilter === 'terminated'
                    ? 'border-destructive bg-destructive text-destructive-foreground'
                    : 'border-destructive/40 bg-background text-destructive hover:bg-destructive/15'
                }`}
              >
                <span>{t('contractsPage.dashboard.terminated', { defaultValue: 'Rescindidos / Desligados' })}:</span>
                <span className="font-bold">{query.data.summary.terminated}</span>
              </button>
            )}
            {query.data.summary.inactive > 0 && (
              <button
                type="button"
                onClick={() => {
                  setStatusFilter(statusFilter === 'inactive' ? 'all' : 'inactive')
                  setPage(1)
                }}
                className={`inline-flex items-center gap-1.5 rounded-full border px-2.5 py-1 text-xs font-medium transition-colors ${
                  statusFilter === 'inactive'
                    ? 'border-foreground bg-foreground text-background'
                    : 'border-border bg-background text-muted-foreground hover:bg-muted'
                }`}
              >
                <span>{t('contractsPage.inactive')}:</span>
                <span className="font-bold">{query.data.summary.inactive}</span>
              </button>
            )}
          </div>
        </div>
      )}

      <Card>
        <CardContent className="flex flex-wrap items-end gap-3 pt-6">
          <div className="flex-1 min-w-[200px] space-y-1.5">
            <Label className="text-xs">{t('contractsPage.searchLabel')}</Label>
            <Input
              value={search}
              onChange={(e) => {
                setSearch(e.target.value)
                setPage(1)
              }}
              placeholder={t('contractsPage.searchPlaceholder')}
            />
          </div>
          {!embeddedEmployee && (
            <>
              <div className="w-[220px] space-y-1.5">
                <Label className="text-xs">{t('contractsPage.employee')}</Label>
                <EmployeeCombobox
                  allowAll
                  value={employeeId}
                  onChange={(v) => {
                    setEmployeeId(v)
                    setPage(1)
                    const next = new URLSearchParams(searchParams)
                    if (v) next.set('employee_id', v)
                    else next.delete('employee_id')
                    setSearchParams(next, { replace: true })
                  }}
                />
              </div>
              <div className="w-[180px] space-y-1.5">
                <Label className="text-xs">{t('employeesPage.department', { defaultValue: 'Departamento' })}</Label>
                <Select
                  value={departmentId}
                  onValueChange={(v) => {
                    setDepartmentId(v)
                    setPage(1)
                  }}
                >
                  <SelectTrigger><SelectValue /></SelectTrigger>
                  <SelectContent>
                    <SelectItem value="all">{t('contractsPage.all')}</SelectItem>
                    {departments.map((d) => (
                      <SelectItem key={d.id} value={String(d.id)}>{d.name}</SelectItem>
                    ))}
                  </SelectContent>
                </Select>
              </div>
            </>
          )}
          <div className="space-y-1.5">
            <Label className="text-xs">{t('contractsPage.type')}</Label>
            <Select
              value={typeFilter}
              onValueChange={(v) => {
                setTypeFilter(v)
                setPage(1)
              }}
            >
              <SelectTrigger className="w-[160px]"><SelectValue /></SelectTrigger>
              <SelectContent>
                <SelectItem value="all">{t('contractsPage.all')}</SelectItem>
                {Object.entries(CONTRACT_TYPE_KEYS).map(([k, key]) => (
                  <SelectItem key={k} value={k}>{t(key)}</SelectItem>
                ))}
              </SelectContent>
            </Select>
          </div>
          <div className="space-y-1.5">
            <Label className="text-xs">{t('contractsPage.status')}</Label>
            <Select
              value={statusFilter}
              onValueChange={(v) => {
                setStatusFilter(v)
                setPage(1)
              }}
            >
              <SelectTrigger className="w-[165px]"><SelectValue /></SelectTrigger>
              <SelectContent>
                <SelectItem value="all">{t('contractsPage.all')}</SelectItem>
                <SelectItem value="active">{t('contractsPage.active')}</SelectItem>
                <SelectItem value="expiring_soon">{t('contractsPage.dashboard.expiringSoon', { defaultValue: 'A Expirar (60d)' })}</SelectItem>
                <SelectItem value="expired">{t('contractsPage.dashboard.expired', { defaultValue: 'Caducados' })}</SelectItem>
                <SelectItem value="terminated">{t('contractsPage.dashboard.terminated', { defaultValue: 'Rescindidos' })}</SelectItem>
                <SelectItem value="inactive">{t('contractsPage.inactive')}</SelectItem>
              </SelectContent>
            </Select>
          </div>
          <div className="space-y-1.5">
            <Label className="text-xs opacity-0 select-none">Filtro rápido</Label>
            <div>
              <Button
                type="button"
                size="sm"
                variant={statusFilter === 'active' ? 'default' : 'outline'}
                onClick={() => {
                  setStatusFilter(statusFilter === 'active' ? 'all' : 'active')
                  setPage(1)
                }}
              >
                {statusFilter === 'active' ? 'A mostrar: Apenas Ativos' : 'Apenas Ativos'}
              </Button>
            </div>
          </div>
          <div className="space-y-1.5">
            <Label className="text-xs">{t('contractsPage.homologation')}</Label>
            <Select
              value={homologationFilter}
              onValueChange={(v) => {
                setHomologationFilter(v)
                setPage(1)
              }}
            >
              <SelectTrigger className="w-[170px]"><SelectValue /></SelectTrigger>
              <SelectContent>
                <SelectItem value="all">{t('contractsPage.allFem')}</SelectItem>
                <SelectItem value="homologated">{t('contractsPage.homologated')}</SelectItem>
                <SelectItem value="non_homologated">{t('contractsPage.nonHomologated')}</SelectItem>
              </SelectContent>
            </Select>
          </div>
          <div className="space-y-1.5">
            <Label className="text-xs">{t('contractsPage.nationalityLabel', { defaultValue: 'Nacionalidade' })}</Label>
            <Select
              value={nationalityFilter}
              onValueChange={(v) => {
                setNationalityFilter(v)
                setPage(1)
              }}
            >
              <SelectTrigger className="w-[140px]"><SelectValue /></SelectTrigger>
              <SelectContent>
                <SelectItem value="all">{t('contractsPage.all')}</SelectItem>
                <SelectItem value="national">{t('employeesPage.summary.nationalsLabel', { defaultValue: 'Nacionais' })}</SelectItem>
                <SelectItem value="foreign">{t('employeesPage.summary.foreignersLabel', { defaultValue: 'Estrangeiros' })}</SelectItem>
              </SelectContent>
            </Select>
          </div>
          {hasActiveFilters && (
            <Button variant="outline" onClick={resetAllFilters} className="shrink-0">
              <X className="mr-1.5 h-4 w-4" />
              {t('employeesPage.clearFilters', { defaultValue: 'Limpar filtros' })}
            </Button>
          )}
        </CardContent>
      </Card>

      {query.isLoading && <LoadingState />}
      {query.isError && <ErrorState message={t('contractsPage.loadError')} onRetry={query.refetch} />}
      {!query.isLoading && rows.length === 0 && (
        <EmptyState title={t('contractsPage.emptyTitle')} description={t('contractsPage.emptyDescription')} />
      )}

      {rows.length > 0 && (
        <Card>
          <CardContent className="p-0">
            <div className="overflow-x-auto">
              <table className="w-full min-w-[900px]">
                <thead className="border-b border-border bg-muted/30 text-left text-xs uppercase text-muted-foreground">
                  <tr>
                    <th className="w-10 px-4 py-3">
                      <Checkbox checked={allSelected} onCheckedChange={toggleAll} aria-label={t('contractsPage.selectAll')} />
                    </th>
                    <th className="px-4 py-3 font-medium">{t('contractsPage.colEmployee')}</th>
                    <th className="px-4 py-3 font-medium">{t('contractsPage.colType')}</th>
                    <th className="px-4 py-3 font-medium">{t('contractsPage.colPositionDept')}</th>
                    <th className="px-4 py-3 font-medium">{t('contractsPage.colTerm')}</th>
                    <th className="px-4 py-3 font-medium text-right">{t('contractsPage.colBaseSalary')}</th>
                    <th className="px-4 py-3 font-medium text-right">{t('contractsPage.colAnnualBonus')}</th>
                    <th className="px-4 py-3 font-medium">{t('contractsPage.colStatus')}</th>
                    <th className="px-4 py-3 font-medium">{t('contractsPage.colHomologation')}</th>
                    <th className="px-4 py-3 font-medium text-right">{t('contractsPage.colActions')}</th>
                  </tr>
                </thead>
                <tbody className="divide-y divide-border text-sm">
                  {rows.map((r) => (
                    <tr key={r.id} className="hover:bg-muted/30">
                      <td className="px-4 py-3">
                        <Checkbox
                          checked={selectedIds.includes(r.id)}
                          onCheckedChange={() => toggleOne(r.id)}
                          aria-label={t('contractsPage.selectOne', { id: r.id })}
                        />
                      </td>
                      <td className="px-4 py-3">
                        <div className="flex flex-wrap items-center gap-1.5">
                          <p className="font-medium">{r.employee?.full_name ?? `#${r.employee_id}`}</p>
                          {r.employee?.status === 'terminated' && (
                            <Badge variant="destructive" className="text-[10px]">{t('employeesPage.status.terminated', { defaultValue: 'Desligado' })}</Badge>
                          )}
                          {r.employee?.status === 'inactive' && (
                            <Badge variant="secondary" className="text-[10px]">{t('employeesPage.status.inactive', { defaultValue: 'Inativo' })}</Badge>
                          )}
                        </div>
                        <p className="text-xs text-muted-foreground">{r.employee?.employee_code}</p>
                      </td>
                      <td className="px-4 py-3">
                        <div className="flex items-center gap-1.5">
                          <span>{CONTRACT_TYPE_KEYS[r.contract_type] ? t(CONTRACT_TYPE_KEYS[r.contract_type]) : r.contract_type}</span>
                          <Badge variant="outline" className="font-mono text-[10px]">
                            v{r.current_version ?? 1}
                          </Badge>
                        </div>
                      </td>
                      <td className="px-4 py-3 text-muted-foreground">
                        {r.position?.title ?? '—'} {r.department?.name ? `· ${r.department.name}` : ''}
                      </td>
                      <td className="px-4 py-3 text-muted-foreground">
                        {r.start_date} – {r.end_date ?? t('contractsPage.noEndDate')}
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
                        {(() => {
                          const isExpired = !r.terminated_at && Boolean(r.end_date) && r.end_date! < new Date().toISOString().slice(0, 10)
                          if (r.terminated_at) {
                            return (
                              <div className="space-y-1">
                                <Badge className="bg-destructive/10 text-destructive">
                                  {t('contractsPage.terminatedBadge', { defaultValue: 'Rescindido' })}
                                </Badge>
                                {r.termination_document_url && (
                                  <a
                                    href={r.termination_document_url}
                                    target="_blank"
                                    rel="noreferrer"
                                    className="flex items-center gap-1 text-[11px] font-medium text-emerald-600 hover:underline dark:text-emerald-400"
                                  >
                                    <CheckCircle2 className="h-3 w-3" />
                                    {t('contractsPage.signedClosureLink', { defaultValue: 'Fecho assinado' })}
                                  </a>
                                )}
                              </div>
                            )
                          }
                          if (isExpired) {
                            return (
                              <Badge className="bg-amber-500/15 text-amber-700 dark:text-amber-400">
                                {t('contractsPage.expiredBadge', { defaultValue: 'Caducado' })}
                              </Badge>
                            )
                          }
                          return (
                            <Badge className={r.is_active ? 'bg-success/10 text-success' : 'bg-muted text-muted-foreground'}>
                              {r.is_active ? t('contractsPage.active') : t('contractsPage.inactive')}
                            </Badge>
                          )
                        })()}
                      </td>
                      <td className="px-4 py-3">
                        {r.is_homologated ? (
                          <div className="space-y-0.5">
                            <Badge className="bg-emerald-500/15 text-emerald-700 dark:text-emerald-300" variant="secondary">
                              {t('contractsPage.homologatedBadge')}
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
                                  {t('contractsPage.proofShort')}
                                </a>
                              )}
                            </div>
                          </div>
                        ) : (
                          <div className="space-y-0.5">
                            <Badge className="bg-rose-500/10 text-rose-700 dark:text-rose-400" variant="secondary">
                              {t('contractsPage.notHomologatedBadge')}
                            </Badge>
                            {r.employee?.is_foreign && (
                              <p className="text-[11px] text-amber-600 dark:text-amber-400">{t('contractsPage.foreignRequiredHint')}</p>
                            )}
                          </div>
                        )}
                      </td>
                      <td className="px-4 py-3 text-right">
                        <div className="flex items-center justify-end gap-1 whitespace-nowrap">
                          <DocumentSignaturesButton
                            signableType="contract"
                            signableId={r.id}
                            documentTitle={t('contractsPage.contractNumberTitle', { id: r.id })}
                            compact
                          />
                          <DropdownMenu>
                            <DropdownMenuTrigger asChild>
                              <Button variant="ghost" size="icon-sm" aria-label={t('contractsPage.colActions')}>
                                <MoreHorizontal className="h-4 w-4" />
                              </Button>
                            </DropdownMenuTrigger>
                            <DropdownMenuContent align="end" className="w-52">
                              <DropdownMenuItem asChild>
                                <Link to={`/employees/${r.employee_id}`}>
                                  <ExternalLink className="mr-2 h-3.5 w-3.5" />
                                  {t('contractsPage.profileBtn')}
                                </Link>
                              </DropdownMenuItem>
                              <DropdownMenuItem
                                onClick={() => {
                                  void api.downloadFile(
                                    `contracts/${r.id}/contract.pdf`,
                                    `contrato-${r.employee?.employee_code ?? r.id}.pdf`
                                  )
                                }}
                              >
                                <FileDown className="mr-2 h-3.5 w-3.5 text-primary" />
                                Imprimir Contrato (PDF)
                              </DropdownMenuItem>
                              {canManage && (
                                <DropdownMenuItem onClick={() => openEdit(r)}>
                                  <Pencil className="mr-2 h-3.5 w-3.5" />
                                  {t('contractsPage.editBtn')}
                                </DropdownMenuItem>
                              )}
                              <DropdownMenuItem onClick={() => setHistoryTarget(r)}>
                                <History className="mr-2 h-3.5 w-3.5" />
                                Histórico e Restauro
                              </DropdownMenuItem>
                              {canManage && (
                                <DropdownMenuItem onClick={() => openHomologate(r)}>
                                  <FileCheck className="mr-2 h-3.5 w-3.5" />
                                  {t('contractsPage.homologateBtn')}
                                </DropdownMenuItem>
                              )}
                              {(canManage || r.terminated_at) && <DropdownMenuSeparator />}
                              {canManage && !r.terminated_at && (
                                <DropdownMenuItem
                                  className="text-destructive focus:text-destructive"
                                  onClick={() => setTerminateTarget(r)}
                                >
                                  <Scale className="mr-2 h-3.5 w-3.5" />
                                  {t('contractsPage.terminateBtn', { defaultValue: 'Rescindir Contrato' })}
                                </DropdownMenuItem>
                              )}
                              {r.terminated_at && (
                                <>
                                  <DropdownMenuItem
                                    onClick={() => {
                                      void api.downloadFile(
                                        `contracts/${r.id}/termination.pdf`,
                                        `termo-rescisao-${r.employee?.employee_code ?? r.id}.pdf`,
                                      )
                                    }}
                                  >
                                    <FileDown className="mr-2 h-3.5 w-3.5 text-primary" />
                                    {t('contractsPage.downloadClosurePdf', { defaultValue: 'Baixar Termo de Fecho (PDF)' })}
                                  </DropdownMenuItem>
                                  {canManage && (
                                    <DropdownMenuItem
                                      onClick={() => {
                                        setClosureFile(null)
                                        setClosureUploadTarget(r)
                                      }}
                                    >
                                      <FileUp className="mr-2 h-3.5 w-3.5" />
                                      {t('contractsPage.uploadClosureSigned', { defaultValue: 'Subir Fecho Assinado' })}
                                    </DropdownMenuItem>
                                  )}
                                  {r.termination_document_url && (
                                    <DropdownMenuItem asChild>
                                      <a href={r.termination_document_url} target="_blank" rel="noreferrer">
                                        <ExternalLink className="mr-2 h-3.5 w-3.5 text-emerald-600" />
                                        {t('contractsPage.viewClosureShort', { defaultValue: 'Ver Fecho Assinado' })}
                                      </a>
                                    </DropdownMenuItem>
                                  )}
                                </>
                              )}
                            </DropdownMenuContent>
                          </DropdownMenu>
                        </div>
                      </td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
            {query.data?.meta && query.data.meta.last_page > 1 && (
              <div className="flex items-center justify-between border-t px-4 py-3 text-xs text-muted-foreground">
                <span>
                  {t('common.pageOf', {
                    current: query.data.meta.current_page,
                    total: query.data.meta.last_page,
                    defaultValue: `Página ${query.data.meta.current_page} de ${query.data.meta.last_page}`,
                  })}
                </span>
                <div className="flex items-center gap-2">
                  <Button
                    variant="outline"
                    size="sm"
                    disabled={page <= 1}
                    onClick={() => setPage((p) => Math.max(1, p - 1))}
                  >
                    {t('common.previous', { defaultValue: 'Anterior' })}
                  </Button>
                  <Button
                    variant="outline"
                    size="sm"
                    disabled={page >= query.data.meta.last_page}
                    onClick={() => setPage((p) => p + 1)}
                  >
                    {t('common.next', { defaultValue: 'Seguinte' })}
                  </Button>
                </div>
              </div>
            )}
          </CardContent>
        </Card>
      )}

      <Dialog open={dialogOpen} onOpenChange={setDialogOpen}>
        <DialogContent className="sm:max-w-lg max-h-[90vh] overflow-y-auto">
          <DialogHeader>
            <DialogTitle>{editingContract ? t('contractsPage.editTitle') : t('contractsPage.createTitle')}</DialogTitle>
            <DialogDescription>
              {editingContract
                ? t('contractsPage.editDesc', { name: editingContract.employee?.full_name ?? `#${editingContract.employee_id}` })
                : t('contractsPage.createDesc')}
            </DialogDescription>
          </DialogHeader>
          <div className="grid gap-4 py-2 min-w-0 [&>*]:min-w-0">
            {!editingContract && (
              <div className="space-y-1.5">
                <Label>{t('contractsPage.employeeRequired')}</Label>
                <EmployeeCombobox
                  value={form.employee_id}
                  onChange={(v) => setForm((p) => ({ ...p, employee_id: v }))}
                />
              </div>
            )}
            <div className="grid grid-cols-2 gap-3">
              <div className="space-y-1.5">
                <Label>{t('contractsPage.contractTypeLabel')}</Label>
                <Select value={form.contract_type} onValueChange={(v) => setForm((p) => ({ ...p, contract_type: v }))}>
                  <SelectTrigger><SelectValue /></SelectTrigger>
                  <SelectContent>
                    {Object.entries(CONTRACT_TYPE_KEYS).map(([k, key]) => (
                      <SelectItem key={k} value={k}>{t(key)}</SelectItem>
                    ))}
                  </SelectContent>
                </Select>
              </div>
              <div className="space-y-1.5">
                <Label>{t('contractsPage.baseSalaryRequired')}</Label>
                <Input
                  type="number"
                  min="0"
                  step="0.01"
                  value={form.base_salary}
                  onChange={(e) => setForm((p) => ({ ...p, base_salary: e.target.value }))}
                />
              </div>
            </div>
            <div className="grid grid-cols-2 gap-3">
              <div className="space-y-1.5">
                <Label>{t('contractsPage.annualBonusLabel')}</Label>
                <Input
                  type="number"
                  min="0"
                  step="0.01"
                  placeholder={t('contractsPage.annualBonusPlaceholder')}
                  value={form.annual_bonus_target}
                  onChange={(e) => setForm((p) => ({ ...p, annual_bonus_target: e.target.value }))}
                />
              </div>
              <div className="space-y-1.5">
                <Label>Horas / Semana</Label>
                <Input
                  type="number"
                  min="1"
                  max="168"
                  step="0.01"
                  value={form.work_hours_per_week}
                  onChange={(e) => setForm((p) => ({ ...p, work_hours_per_week: e.target.value }))}
                />
              </div>
            </div>
            <div className="grid grid-cols-2 gap-3">
              <div className="space-y-1.5">
                <Label>Subsídio de Alimentação (AOA) *</Label>
                <Input
                  type="number"
                  min="0"
                  step="0.01"
                  required
                  placeholder="0.00"
                  value={form.meal_allowance}
                  onChange={(e) => setForm((p) => ({ ...p, meal_allowance: e.target.value }))}
                />
              </div>
              <div className="space-y-1.5">
                <Label>Subsídio de Transporte (AOA) *</Label>
                <Input
                  type="number"
                  min="0"
                  step="0.01"
                  required
                  placeholder="0.00"
                  value={form.transport_allowance}
                  onChange={(e) => setForm((p) => ({ ...p, transport_allowance: e.target.value }))}
                />
              </div>
              <div className="space-y-1.5">
                <Label>Subsídio de Atendimento (AOA) *</Label>
                <Input
                  type="number"
                  min="0"
                  step="0.01"
                  required
                  placeholder="0.00"
                  value={form.service_allowance}
                  onChange={(e) => setForm((p) => ({ ...p, service_allowance: e.target.value }))}
                />
              </div>
              <div className="space-y-1.5">
                <Label>Bónus de Presença (AOA) *</Label>
                <Input
                  type="number"
                  min="0"
                  step="0.01"
                  required
                  placeholder="0.00"
                  value={form.attendance_bonus}
                  onChange={(e) => setForm((p) => ({ ...p, attendance_bonus: e.target.value }))}
                />
              </div>
            </div>
            <p className="text-[11px] text-muted-foreground">
              Os subsídios de alimentação, transporte, atendimento e o bónus de presença são obrigatórios e contabilizados automaticamente na folha de salário.
            </p>
            <div className="grid grid-cols-2 gap-3">
              <div className="space-y-1.5">
                <Label>{t('contractsPage.startDateRequired')}</Label>
                <Input
                  type="date"
                  value={form.start_date}
                  onChange={(e) => setForm((p) => ({ ...p, start_date: e.target.value }))}
                />
              </div>
              <div className="space-y-1.5">
                <Label>{t('contractsPage.endDateOptional')}</Label>
                <Input
                  type="date"
                  min={form.start_date}
                  value={form.end_date}
                  onChange={(e) => setForm((p) => ({ ...p, end_date: e.target.value }))}
                />
              </div>
            </div>
            <div className="space-y-1.5">
              <Label>{t('contractsPage.notesLabel')}</Label>
              <Textarea
                rows={2}
                value={form.notes}
                onChange={(e) => setForm((p) => ({ ...p, notes: e.target.value }))}
              />
            </div>
            {editingContract && (
              <div className="space-y-1.5">
                <Label>Motivo da Atualização *</Label>
                <Textarea
                  ref={updateReasonRef}
                  rows={2}
                  placeholder="Explique obrigatoriamente o motivo desta atualização contratual..."
                  value={form.update_reason}
                  onChange={(e) => setForm((p) => ({ ...p, update_reason: e.target.value }))}
                />
                {form.update_reason.trim().length > 0 && form.update_reason.trim().length < 3 && (
                  <p className="text-[11px] text-destructive">O motivo deve ter pelo menos 3 caracteres.</p>
                )}
              </div>
            )}
          </div>
          <DialogFooter>
            <Button variant="outline" onClick={() => setDialogOpen(false)}>{t('contractsPage.cancel')}</Button>
            <Button
              disabled={
                (!editingContract && !form.employee_id)
                || (!editingContract && !form.base_salary)
                || (Boolean(editingContract) && editingContract?.base_salary != null && form.base_salary === '')
                || form.meal_allowance === ''
                || form.transport_allowance === ''
                || form.service_allowance === ''
                || form.attendance_bonus === ''
                || !form.start_date
                || saveMutation.isPending
              }
              onClick={() => {
                if (
                  form.meal_allowance === ''
                  || form.transport_allowance === ''
                  || form.service_allowance === ''
                  || form.attendance_bonus === ''
                ) {
                  toast.error('Preencha obrigatoriamente os subsídios de alimentação, transporte, atendimento e bónus de presença.')
                  return
                }
                if (editingContract && form.update_reason.trim().length < 3) {
                  toast.error('Explique obrigatoriamente o motivo da atualização (mínimo 3 caracteres).')
                  updateReasonRef.current?.focus()
                  return
                }
                saveMutation.mutate()
              }}
            >
              {saveMutation.isPending && <Loader2 className="mr-2 h-4 w-4 animate-spin" />}
              {editingContract ? t('contractsPage.update') : t('contractsPage.save')}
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
            <DialogTitle>{t('contractsPage.homologateModalTitle')}</DialogTitle>
            <DialogDescription>
              {homologateTarget?.employee?.full_name
                ? t('contractsPage.homologateModalDescName', { name: homologateTarget.employee.full_name })
                : t('contractsPage.homologateModalDescDefault')}
            </DialogDescription>
          </DialogHeader>
          <div className="space-y-4 py-2">
            {homologateTarget?.employee?.is_foreign && (
              <div className="rounded-md border border-amber-200 bg-amber-50 p-3 text-xs text-amber-800 dark:border-amber-900/50 dark:bg-amber-950/40 dark:text-amber-200">
                {t('contractsPage.foreignAlert')}
              </div>
            )}

            <label className="flex items-center gap-2 text-sm font-medium cursor-pointer">
              <input
                type="checkbox"
                checked={homologateForm.is_homologated}
                onChange={(e) => setHomologateForm((f) => ({ ...f, is_homologated: e.target.checked }))}
                className="h-4 w-4 rounded border-input"
              />
              {t('contractsPage.homologateCheckbox')}
            </label>

            {homologateForm.is_homologated && (
              <div className="space-y-3">
                <div className="space-y-1.5">
                  <Label>{t('contractsPage.homologatedAtLabel')}</Label>
                  <Input
                    type="date"
                    value={homologateForm.homologated_at}
                    onChange={(e) => setHomologateForm((f) => ({ ...f, homologated_at: e.target.value }))}
                  />
                </div>
                <div className="space-y-1.5">
                  <Label>
                    {t('contractsPage.homologationDocLabel')}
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
                      {t('contractsPage.viewCurrentDoc')}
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
              {t('contractsPage.cancel')}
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
              {t('contractsPage.saveHomologation')}
            </Button>
          </DialogFooter>
        </DialogContent>
      </Dialog>

      <ContractTerminationDialog
        contract={terminateTarget as unknown as EmployeeContract | null}
        employeeId={terminateTarget?.employee_id ?? 0}
        employeeName={terminateTarget?.employee?.full_name ?? ''}
        currency="AOA"
        locale="pt-AO"
        open={Boolean(terminateTarget)}
        onOpenChange={(open) => {
          if (!open) setTerminateTarget(null)
        }}
      />

      <Dialog open={Boolean(closureUploadTarget)} onOpenChange={(open) => { if (!open) setClosureUploadTarget(null) }}>
        <DialogContent className="sm:max-w-md">
          <DialogHeader>
            <DialogTitle>{t('contractsPage.uploadClosureTitle', { defaultValue: 'Documento de Fecho de Contrato Assinado' })}</DialogTitle>
            <DialogDescription>
              {t('contractsPage.uploadClosureDesc', {
                name: closureUploadTarget?.employee?.full_name ?? '',
                defaultValue: `Carregue o termo de fecho/rescisão assinado para ${closureUploadTarget?.employee?.full_name ?? ''}. Será guardado no Cloudinary.`,
              })}
            </DialogDescription>
          </DialogHeader>
          <div className="space-y-3 py-2">
            <div className="space-y-1.5">
              <Label>{t('documents.file', { defaultValue: 'Ficheiro Assinado (PDF ou Imagem)' })}</Label>
              <Input
                type="file"
                accept=".pdf,.jpg,.jpeg,.png,.webp,.doc,.docx"
                onChange={(e) => setClosureFile(e.target.files?.[0] ?? null)}
              />
            </div>
            {closureUploadTarget?.termination_document_url && (
              <a
                href={closureUploadTarget.termination_document_url}
                target="_blank"
                rel="noreferrer"
                className="inline-flex items-center gap-1 text-xs text-primary hover:underline"
              >
                <ExternalLink className="h-3.5 w-3.5" />
                {closureUploadTarget.termination_document_name || 'Ver documento atual'}
              </a>
            )}
          </div>
          <DialogFooter>
            <Button variant="outline" onClick={() => setClosureUploadTarget(null)}>{t('contractsPage.cancel')}</Button>
            <Button disabled={!closureFile || uploadClosureMutation.isPending} onClick={() => uploadClosureMutation.mutate()}>
              {uploadClosureMutation.isPending && <Loader2 className="mr-2 h-4 w-4 animate-spin" />}
              {t('common.save', { defaultValue: 'Guardar' })}
            </Button>
          </DialogFooter>
        </DialogContent>
      </Dialog>
      <ContractHistoryDialog
        contractId={historyTarget?.id ?? null}
        employeeId={historyTarget?.employee_id}
        employeeName={historyTarget?.employee?.full_name}
        open={Boolean(historyTarget)}
        canManage={canManage}
        onOpenChange={(open) => {
          if (!open) setHistoryTarget(null)
        }}
      />
    </div>
  )
}
