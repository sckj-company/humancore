import { PageHeader } from '@/components/shared/page-header'
import { PayrollInssTab } from '@/features/payroll/payroll-inss-tab'

export function PayrollInssPage() {
  return (
    <div className="space-y-6">
      <PageHeader
        eyebrow="Folha Salarial"
        title="Comparação & Mapa INSS"
        description="Conferência mensal, comparação com o portal INSS e exportação de mapas"
      />
      <PayrollInssTab />
    </div>
  )
}
