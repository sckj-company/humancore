import { ChevronLeft, ChevronRight, ChevronsLeft, ChevronsRight } from 'lucide-react'
import { Button } from '@/components/ui/button'
import {
  Select,
  SelectContent,
  SelectItem,
  SelectTrigger,
  SelectValue,
} from '@/components/ui/select'
import type { PaginationMeta } from '@/lib/api'

interface PaginationBarProps {
  meta?: PaginationMeta
  page: number
  onPageChange: (page: number) => void
  perPage?: number
  onPerPageChange?: (perPage: number) => void
  perPageOptions?: number[]
  className?: string
}

export function PaginationBar({
  meta,
  page,
  onPageChange,
  perPage,
  onPerPageChange,
  perPageOptions = [15, 30, 50, 100],
  className = '',
}: PaginationBarProps) {
  if (!meta) return null

  const currentPage = meta.current_page || page
  const lastPage = Math.max(1, meta.last_page || 1)
  const total = meta.total ?? 0
  const effectivePerPage = perPage ?? meta.per_page ?? 20

  // Hide only when there is a single page AND no perPage selector to change
  if (lastPage <= 1 && !onPerPageChange) {
    if (total === 0) return null
    return (
      <div
        className={`flex items-center justify-between border-t border-border bg-muted/20 px-4 py-2.5 text-xs text-muted-foreground ${className}`}
      >
        <span>
          <span className="font-medium text-foreground">{total}</span>{' '}
          {total === 1 ? 'registo' : 'registos'}
        </span>
      </div>
    )
  }

  const from = total === 0 ? 0 : (currentPage - 1) * effectivePerPage + 1
  const to = Math.min(total, currentPage * effectivePerPage)

  const pageNumbers = buildPageNumbers(currentPage, lastPage)

  return (
    <div
      className={`flex flex-col gap-3 border-t border-border bg-muted/20 px-4 py-3 text-xs sm:flex-row sm:items-center sm:justify-between ${className}`}
    >
      <div className="flex flex-wrap items-center gap-3 text-muted-foreground">
        <span>
          {total > 0 ? (
            <>
              A mostrar <span className="font-medium text-foreground">{from}</span>–
              <span className="font-medium text-foreground">{to}</span> de{' '}
              <span className="font-medium text-foreground">{total}</span> registos
            </>
          ) : (
            '0 registos'
          )}
        </span>
        {lastPage > 1 && (
          <>
            <span className="hidden sm:inline">·</span>
            <span>
              Página <span className="font-medium text-foreground">{currentPage}</span> de{' '}
              <span className="font-medium text-foreground">{lastPage}</span>
            </span>
          </>
        )}
        {onPerPageChange && (
          <div className="flex items-center gap-1.5">
            <span>Por página:</span>
            <Select
              value={String(effectivePerPage)}
              onValueChange={(v) => {
                onPerPageChange(Number(v))
                onPageChange(1)
              }}
            >
              <SelectTrigger className="h-7 w-[72px] text-xs">
                <SelectValue />
              </SelectTrigger>
              <SelectContent>
                {perPageOptions.map((opt) => (
                  <SelectItem key={opt} value={String(opt)}>
                    {opt}
                  </SelectItem>
                ))}
              </SelectContent>
            </Select>
          </div>
        )}
      </div>

      {lastPage > 1 && (
        <div className="flex items-center gap-1">
          <Button
            variant="outline"
            size="icon-sm"
            disabled={currentPage <= 1}
            onClick={() => onPageChange(1)}
            aria-label="Primeira página"
          >
            <ChevronsLeft className="h-3.5 w-3.5" />
          </Button>
          <Button
            variant="outline"
            size="icon-sm"
            disabled={currentPage <= 1}
            onClick={() => onPageChange(Math.max(1, currentPage - 1))}
            aria-label="Página anterior"
          >
            <ChevronLeft className="h-3.5 w-3.5" />
          </Button>

          <div className="hidden items-center gap-1 sm:flex">
            {pageNumbers.map((item, idx) =>
              item === '...' ? (
                <span key={`ellipsis-${idx}`} className="px-1.5 text-muted-foreground">
                  …
                </span>
              ) : (
                <Button
                  key={item}
                  variant={item === currentPage ? 'default' : 'outline'}
                  size="sm"
                  className="h-7 min-w-7 px-2 text-xs"
                  onClick={() => onPageChange(item)}
                >
                  {item}
                </Button>
              ),
            )}
          </div>

          <Button
            variant="outline"
            size="icon-sm"
            disabled={currentPage >= lastPage}
            onClick={() => onPageChange(Math.min(lastPage, currentPage + 1))}
            aria-label="Próxima página"
          >
            <ChevronRight className="h-3.5 w-3.5" />
          </Button>
          <Button
            variant="outline"
            size="icon-sm"
            disabled={currentPage >= lastPage}
            onClick={() => onPageChange(lastPage)}
            aria-label="Última página"
          >
            <ChevronsRight className="h-3.5 w-3.5" />
          </Button>
        </div>
      )}
    </div>
  )
}

function buildPageNumbers(current: number, last: number): Array<number | '...'> {
  if (last <= 7) {
    return Array.from({ length: last }, (_, i) => i + 1)
  }

  const pages: Array<number | '...'> = [1]
  const start = Math.max(2, current - 1)
  const end = Math.min(last - 1, current + 1)

  if (start > 2) pages.push('...')
  for (let i = start; i <= end; i++) pages.push(i)
  if (end < last - 1) pages.push('...')

  pages.push(last)
  return pages
}
