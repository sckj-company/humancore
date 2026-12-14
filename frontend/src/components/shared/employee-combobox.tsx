import { useEffect, useMemo, useState } from 'react'
import { useQuery } from '@tanstack/react-query'
import { Check, ChevronsUpDown, Loader2, User } from 'lucide-react'
import { api } from '@/lib/api'
import { cn } from '@/lib/utils'
import { Button } from '@/components/ui/button'
import {
  Command,
  CommandEmpty,
  CommandGroup,
  CommandInput,
  CommandItem,
  CommandList,
} from '@/components/ui/command'
import { Popover, PopoverContent, PopoverTrigger } from '@/components/ui/popover'
import type { EmployeeSummary, Paginated } from '@/types'

interface EmployeeComboboxProps {
  value: string
  onChange: (value: string) => void
  allowAll?: boolean
  allLabel?: string
  placeholder?: string
  disabled?: boolean
  className?: string
}

export function EmployeeCombobox({
  value,
  onChange,
  allowAll = false,
  allLabel = 'Todos os funcionários',
  placeholder = 'Pesquisar e escolher funcionário...',
  disabled = false,
  className,
}: EmployeeComboboxProps) {
  const [open, setOpen] = useState(false)
  const [searchTerm, setSearchTerm] = useState('')
  const [debouncedSearch, setDebouncedSearch] = useState('')

  useEffect(() => {
    const timer = window.setTimeout(() => setDebouncedSearch(searchTerm.trim()), 220)
    return () => window.clearTimeout(timer)
  }, [searchTerm])

  const { data: listData, isLoading } = useQuery({
    queryKey: ['employees-combobox', debouncedSearch],
    queryFn: () =>
      api.get<Paginated<EmployeeSummary>>('employees', {
        search: debouncedSearch || undefined,
        per_page: 50,
      }),
    staleTime: 30_000,
  })

  const { data: selectedEmployee } = useQuery({
    queryKey: ['employee-combobox-selected', value],
    queryFn: () => api.get<EmployeeSummary>(`employees/${value}`),
    enabled: Boolean(value) && value !== 'all' && !listData?.data.some((e) => String(e.id) === String(value)),
    staleTime: 60_000,
  })

  const employees = listData?.data ?? []

  const selectedLabel = useMemo(() => {
    if (!value || value === 'all') {
      return allowAll ? allLabel : placeholder
    }
    const found = employees.find((e) => String(e.id) === String(value)) ?? selectedEmployee
    if (!found) return `Funcionário #${value}`
    return `${found.full_name} (${found.employee_code})`
  }, [value, employees, selectedEmployee, allowAll, allLabel, placeholder])

  return (
    <Popover modal open={open} onOpenChange={setOpen}>
      <PopoverTrigger asChild>
        <Button
          type="button"
          variant="outline"
          role="combobox"
          aria-expanded={open}
          disabled={disabled}
          className={cn(
            'flex w-full min-w-0 max-w-full shrink overflow-hidden justify-between font-normal',
            (!value || value === 'all') && !allowAll && 'text-muted-foreground',
            className,
          )}
        >
          <span className="flex min-w-0 flex-1 items-center gap-2 overflow-hidden">
            <User className="h-3.5 w-3.5 shrink-0 opacity-60" />
            <span className="min-w-0 flex-1 truncate text-left">{selectedLabel}</span>
          </span>
          <ChevronsUpDown className="ml-2 h-4 w-4 shrink-0 opacity-50" />
        </Button>
      </PopoverTrigger>
      <PopoverContent className="w-[var(--radix-popover-trigger-width)] min-w-[260px] max-w-[calc(100vw-2rem)] p-0" align="start">
        <Command shouldFilter={false}>
          <CommandInput
            placeholder="Escreva nome ou código..."
            value={searchTerm}
            onValueChange={setSearchTerm}
          />
          <CommandList>
            {isLoading && (
              <div className="flex items-center justify-center py-4 text-xs text-muted-foreground">
                <Loader2 className="mr-2 h-3.5 w-3.5 animate-spin" />
                A pesquisar...
              </div>
            )}
            {!isLoading && employees.length === 0 && !allowAll && (
              <CommandEmpty>Nenhum funcionário encontrado.</CommandEmpty>
            )}
            <CommandGroup>
              {allowAll && (
                <CommandItem
                  value="all"
                  onSelect={() => {
                    onChange('')
                    setOpen(false)
                  }}
                >
                  <Check className={cn('mr-2 h-4 w-4', (!value || value === 'all') ? 'opacity-100' : 'opacity-0')} />
                  <span>{allLabel}</span>
                </CommandItem>
              )}
              {employees.map((emp) => {
                const isSelected = String(emp.id) === String(value)
                return (
                  <CommandItem
                    key={emp.id}
                    value={String(emp.id)}
                    onSelect={() => {
                      onChange(String(emp.id))
                      setOpen(false)
                    }}
                  >
                    <Check className={cn('mr-2 h-4 w-4 shrink-0', isSelected ? 'opacity-100' : 'opacity-0')} />
                    <div className="min-w-0 flex-1">
                      <p className="truncate text-sm font-medium">{emp.full_name}</p>
                      <p className="truncate text-[11px] text-muted-foreground">{emp.employee_code}</p>
                    </div>
                  </CommandItem>
                )
              })}
            </CommandGroup>
          </CommandList>
        </Command>
      </PopoverContent>
    </Popover>
  )
}
