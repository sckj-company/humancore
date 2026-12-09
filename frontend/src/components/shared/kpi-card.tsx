import type { ReactNode } from 'react'
import { useTranslation } from 'react-i18next'
import { Link } from 'react-router-dom'
import { Card, CardContent } from '@/components/ui/card'
import { cn } from '@/lib/utils'
import { type LucideIcon, TrendingUp, TrendingDown } from 'lucide-react'

interface KpiCardProps {
  label: string
  value: string | number
  subtitle?: ReactNode
  icon: LucideIcon
  trend?: { value: number; direction: 'up' | 'down' | 'flat' }
  currency?: string
  accent?: 'primary' | 'success' | 'warning' | 'info' | 'destructive' | 'neutral'
  sparkline?: number[]
  className?: string
  to?: string
  onClick?: () => void
}

const accentMap = {
  primary: 'bg-primary/10 text-primary',
  success: 'bg-success/10 text-success',
  warning: 'bg-warning/10 text-warning',
  info: 'bg-info/10 text-info',
  destructive: 'bg-destructive/10 text-destructive',
  neutral: 'bg-muted text-muted-foreground',
}

export function KpiCard({ label, value, subtitle, icon: Icon, trend, currency, accent = 'primary', sparkline, className, to, onClick }: KpiCardProps) {
  const { i18n } = useTranslation()
  const formatted = typeof value === 'number'
    ? new Intl.NumberFormat(i18n.language, {
        style: currency ? 'currency' : 'decimal',
        currency: currency,
        minimumFractionDigits: currency ? 0 : 0,
        maximumFractionDigits: 2,
      }).format(value)
    : value

  const trendColor = trend?.direction === 'down' ? 'text-destructive' : trend?.direction === 'up' ? 'text-success' : 'text-muted-foreground'
  const TrendIcon = trend?.direction === 'down' ? TrendingDown : TrendingUp
  const interactive = Boolean(to || onClick)

  const card = (
    <Card
      onClick={!to ? onClick : undefined}
      role={!to && onClick ? 'button' : undefined}
      tabIndex={!to && onClick ? 0 : undefined}
      onKeyDown={!to && onClick ? (e) => {
        if (e.key === 'Enter' || e.key === ' ') {
          e.preventDefault()
          onClick()
        }
      } : undefined}
      className={cn(
        'overflow-hidden border-border/50',
        interactive && 'cursor-pointer transition-all hover:border-primary/40 hover:shadow-sm',
        className,
      )}
    >
      <CardContent className="p-5">
        <div className="flex items-start justify-between gap-3">
          <div className="min-w-0 flex-1 space-y-1">
            <p className="truncate text-sm text-muted-foreground" title={label}>{label}</p>
            <p className="text-2xl font-semibold tracking-tight tabular-nums">{formatted}</p>
            {subtitle && (
              <div className="text-xs text-muted-foreground">{subtitle}</div>
            )}
            {trend && (
              <p className={cn('flex items-center gap-1 text-xs', trendColor)}>
                <TrendIcon className="h-3 w-3" />
                {trend.value}%
              </p>
            )}
          </div>
          <div className={cn('flex h-10 w-10 shrink-0 items-center justify-center rounded-lg', accentMap[accent])}>
            <Icon className="h-5 w-5" />
          </div>
        </div>
        {sparkline && sparkline.length > 1 && (
          <svg viewBox="0 0 100 24" preserveAspectRatio="none" className="mt-3 h-6 w-full">
            <polyline
              fill="none"
              stroke="currentColor"
              strokeWidth="2"
              strokeLinecap="round"
              strokeLinejoin="round"
              className="text-primary/60"
              points={sparkline
                .map((v, i) => {
                  const min = Math.min(...sparkline)
                  const max = Math.max(...sparkline)
                  const range = max - min || 1
                  const x = (i / (sparkline.length - 1)) * 100
                  const y = 22 - ((v - min) / range) * 20
                  return `${x},${y}`
                })
                .join(' ')}
            />
          </svg>
        )}
      </CardContent>
    </Card>
  )

  if (to) {
    return (
      <Link to={to} className="block rounded-xl focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring">
        {card}
      </Link>
    )
  }

  return card
}
