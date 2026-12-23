import { useEffect, useState } from 'react'
import { useSearchParams } from 'react-router-dom'
import { useQuery } from '@tanstack/react-query'
import { useTranslation } from 'react-i18next'
import { ChevronRight, Search, User } from 'lucide-react'
import { api } from '@/lib/api'
import { useAuthStore, hasAnyRole, hasFieldPermission, hasPermission } from '@/stores/auth-store'
import { Card, CardContent } from '@/components/ui/card'
import { Input } from '@/components/ui/input'
import { Label } from '@/components/ui/label'
import { Button } from '@/components/ui/button'
import { PageHeader, LoadingState, ErrorState } from '@/components/shared/page-header'
import { PaginationBar } from '@/components/shared/pagination-bar'
import { EmployeeCombobox } from '@/components/shared/employee-combobox'
import { EmployeePayrollTab } from '@/features/employees/employee-payroll-tab'
import type { Employee, EmployeeSummary, Paginated } from '@/types'

export function EmployeePayrollPage() {
  const { t } = useTranslation()
  const [searchParams, setSearchParams] = useSearchParams()
  const user = useAuthStore((s) => s.user)
  const [selectedEmployeeId, setSelectedEmployeeId] = useState(() => searchParams.get('employee_id') ?? '')
  const [quickSearch, setQuickSearch] = useState('')

  useEffect(() => {
    setSelectedEmployeeId(searchParams.get('employee_id') ?? '')
  }, [searchParams])

  const selectEmployee = (id: string) => {
    setSelectedEmployeeId(id)
    const next = new URLSearchParams(searchParams)
    if (id) next.set('employee_id', id)
    else next.delete('employee_id')
    setSearchParams(next, { replace: true })
  }

  const employeeQuery = useQuery({
    queryKey: ['employee-payroll-detail', selectedEmployeeId],
    queryFn: () => api.get<Employee>(`employees/${selectedEmployeeId}`),
    enabled: Boolean(selectedEmployeeId),
  })

  const [page, setPage] = useState(1)
  const [perPage, setPerPage] = useState(30)

  const directoryQuery = useQuery({
    queryKey: ['employee-payroll-directory', quickSearch, page, perPage],
    queryFn: () =>
      api.get<Paginated<EmployeeSummary>>('employees', {
        search: quickSearch || undefined,
        page,
        per_page: perPage,
      }),
    enabled: !selectedEmployeeId,
  })

  const canManageAllowances =
    hasAnyRole(user, ['super-admin', 'admin', 'hr-manager']) ||
    (hasPermission(user, 'update_employee') && hasFieldPermission(user, 'employee', 'salary', 'edit'))

  const canManageDeductions =
    hasAnyRole(user, ['super-admin', 'admin', 'hr-manager']) ||
    hasPermission(user, 'create_deduction') ||
    hasPermission(user, 'update_deduction')

  const canViewDeductions =
    canManageDeductions || hasPermission(user, 'view_any_deduction') || hasPermission(user, 'view_deduction')

  return (
    <div className="space-y-6">
      <PageHeader
        eyebrow={t('employeePayrollPage.eyebrow')}
        title={t('employeePayrollPage.title')}
        description={t('employeePayrollPage.description')}
        actions={
          selectedEmployeeId ? (
            <Button variant="outline" size="sm" onClick={() => selectEmployee('')}>
              {t('employeePayrollPage.viewEmployeeList')}
            </Button>
          ) : undefined
        }
      />

      <Card>
        <CardContent className="flex flex-wrap items-end gap-4 pt-6">
          <div className="w-full sm:w-[320px] space-y-1.5">
            <Label className="text-xs">{t('employeePayrollPage.searchSelectLabel')}</Label>
            <EmployeeCombobox
              value={selectedEmployeeId}
              onChange={selectEmployee}
              placeholder={t('employeePayrollPage.searchSelectPlaceholder')}
            />
          </div>
          {!selectedEmployeeId && (
            <div className="flex-1 min-w-[220px] space-y-1.5">
              <Label className="text-xs">{t('employeePayrollPage.quickFilterLabel')}</Label>
              <div className="relative">
                <Search className="absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-muted-foreground" />
                <Input
                  value={quickSearch}
                  onChange={(e) => { setQuickSearch(e.target.value); setPage(1) }}
                  placeholder={t('employeePayrollPage.quickFilterPlaceholder')}
                  className="pl-9"
                />
              </div>
            </div>
          )}
        </CardContent>
      </Card>

      {selectedEmployeeId ? (
        employeeQuery.isLoading ? (
          <LoadingState />
        ) : employeeQuery.isError || !employeeQuery.data ? (
          <ErrorState message={t('employeePayrollPage.loadEmployeeError')} onRetry={employeeQuery.refetch} />
        ) : (
          <EmployeePayrollTab
            employee={employeeQuery.data}
            employeeId={employeeQuery.data.id}
            canManageAllowances={canManageAllowances}
            canManageDeductions={canManageDeductions}
            canViewDeductions={canViewDeductions}
          />
        )
      ) : directoryQuery.isLoading ? (
        <LoadingState />
      ) : directoryQuery.isError ? (
        <ErrorState message={t('employeePayrollPage.loadDirectoryError')} onRetry={directoryQuery.refetch} />
      ) : (
        <Card>
          <CardContent className="p-0">
            <div className="divide-y divide-border">
              {(directoryQuery.data?.data ?? []).map((emp) => (
                <button
                  key={emp.id}
                  type="button"
                  onClick={() => selectEmployee(String(emp.id))}
                  className="flex w-full items-center justify-between px-5 py-3.5 text-left transition-colors hover:bg-muted/40"
                >
                  <div className="flex items-center gap-3 min-w-0">
                    <div className="flex h-9 w-9 shrink-0 items-center justify-center rounded-full bg-primary/10 text-primary">
                      <User className="h-4 w-4" />
                    </div>
                    <div className="min-w-0">
                      <p className="truncate text-sm font-medium">{emp.full_name}</p>
                      <p className="text-xs text-muted-foreground">{emp.employee_code}</p>
                    </div>
                  </div>
                  <ChevronRight className="h-4 w-4 shrink-0 text-muted-foreground" />
                </button>
              ))}
            </div>
            <PaginationBar
              meta={directoryQuery.data?.meta}
              page={page}
              onPageChange={setPage}
              perPage={perPage}
              onPerPageChange={setPerPage}
            />
          </CardContent>
        </Card>
      )}
    </div>
  )
}
