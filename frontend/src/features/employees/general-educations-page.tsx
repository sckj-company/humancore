import { useEffect, useState } from 'react'
import { useTranslation } from 'react-i18next'
import { Link, useSearchParams } from 'react-router-dom'
import { ArrowLeft } from 'lucide-react'
import { PageHeader } from '@/components/shared/page-header'
import { Button } from '@/components/ui/button'
import { EmployeeCombobox } from '@/components/shared/employee-combobox'
import { ReportExportBar } from '@/components/shared/report-export-bar'
import { Label } from '@/components/ui/label'
import { Card, CardContent } from '@/components/ui/card'
import { EmployeeEducationTab } from '@/features/employees/components/employee-education-tab'
import { hasAnyRole, hasPermission, useAuthStore } from '@/stores/auth-store'

export function GeneralEducationsPage() {
  const { t } = useTranslation()
  const [searchParams, setSearchParams] = useSearchParams()
  const user = useAuthStore((s) => s.user)
  const [employeeId, setEmployeeId] = useState(() => searchParams.get('employee_id') ?? '')
  const canManage =
    hasAnyRole(user, ['super-admin', 'admin', 'hr-manager'])
    || hasPermission(user, 'update_employee')
    || hasPermission(user, 'create_employee')

  useEffect(() => {
    setEmployeeId(searchParams.get('employee_id') ?? '')
  }, [searchParams])

  return (
    <div className="space-y-6">
      <PageHeader
        title={t('employeeEducation.generalPageTitle', { defaultValue: 'Educação & Advertências' })}
        description={t('employeeEducation.generalPageDescription', {
          defaultValue:
            'Termos de educação, advertências disciplinares e avisos gerais ou por funcionário.',
        })}
        actions={
          <div className="flex flex-wrap items-center gap-2">
            <ReportExportBar
              endpoint="educations/report.pdf"
              filenamePrefix="relatorio-educacao"
              selectedIds={[]}
              filters={{
                employee_id: employeeId ? Number(employeeId) : undefined,
                include_employees: true,
              }}
            />
            <Button variant="outline" size="sm" asChild>
              <Link to="/employees">
                <ArrowLeft className="mr-1.5 h-4 w-4" />
                {t('employeesPage.title')}
              </Link>
            </Button>
          </div>
        }
      />

      <Card>
        <CardContent className="flex flex-wrap items-end gap-3 pt-6">
          <div className="w-[280px] space-y-1.5">
            <Label className="text-xs">Filtrar por Funcionário (opcional)</Label>
            <EmployeeCombobox
              allowAll
              allLabel="Registos Gerais (Equipa)"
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
        </CardContent>
      </Card>

      <EmployeeEducationTab
        employeeId={employeeId ? Number(employeeId) : undefined}
        canManage={canManage}
      />
    </div>
  )
}
