import { useTranslation } from 'react-i18next'
import { PageHeader } from '@/components/shared/page-header'
import { PayrollInssTab } from '@/features/payroll/payroll-inss-tab'

export function PayrollInssPage() {
  const { t } = useTranslation()

  return (
    <div className="space-y-6">
      <PageHeader
        eyebrow={t('payrollInssPage.eyebrow')}
        title={t('payrollInssPage.title')}
        description={t('payrollInssPage.description')}
      />
      <PayrollInssTab />
    </div>
  )
}
