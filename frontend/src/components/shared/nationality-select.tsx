import { useMemo, useState } from 'react'
import { Check, ChevronsUpDown } from 'lucide-react'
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

export const NATIONALITIES = [
  'Angolana',
  'Portuguesa',
  'Brasileira',
  'Chinesa',
  'Turca',
  'Sul-Africana',
  'Congolesa (RDC)',
  'Congolesa (República do Congo)',
  'Namibiana',
  'Moçambicana',
  'Cabo-Verdiana',
  'São-Tomense',
  'Guineense (Guiné-Bissau)',
  'Cubana',
  'Indiana',
  'Libanesa',
  'Vietnamita',
  'Filipina',
  'Francesa',
  'Espanhola',
  'Italiana',
  'Alemã',
  'Britânica',
  'Norte-Americana',
  'Russa',
  'Zambiana',
  'Zimbabuana',
  'Nigeriana',
  'Ganesa',
  'Queniana',
  'Etíope',
  'Egípcia',
  'Marroquina',
  'Argelina',
  'Tunisina',
  'Senegalesa',
  'Camaronesa',
  'Costa-Marfinense',
  'Ruandesa',
  'Ugandesa',
  'Tanzaniana',
  'Botsuanesa',
  'Malauiana',
  'Argentina',
  'Canadiana',
  'Mexicana',
  'Colombiana',
  'Chilena',
  'Peruana',
  'Venezuelana',
  'Japonesa',
  'Sul-Coreana',
  'Paquistanesa',
  'Bangladeshiana',
  'Indonésia',
  'Tailandesa',
  'Australiana',
  'Neozelandesa',
  'Holandesa',
  'Belga',
  'Suíça',
  'Austríaca',
  'Sueca',
  'Norueguesa',
  'Dinamarquesa',
  'Finlandesa',
  'Polaca',
  'Ucraniana',
  'Romena',
  'Grega',
  'Irlandesa',
  'Israelita',
  'Saudita',
  'Emiradense',
  'Catari',
] as const

interface NationalitySelectProps {
  id?: string
  value: string
  onChange: (value: string) => void
  placeholder?: string
  searchPlaceholder?: string
  disabled?: boolean
  className?: string
}

function normalizeSearch(str: string): string {
  return str
    .normalize('NFD')
    .replace(/[\u0300-\u036f]/g, '')
    .toLowerCase()
    .trim()
}

export function NationalitySelect({
  id,
  value,
  onChange,
  placeholder = 'Selecionar nacionalidade...',
  searchPlaceholder = 'Pesquisar nacionalidade...',
  disabled = false,
  className,
}: NationalitySelectProps) {
  const [open, setOpen] = useState(false)
  const [query, setQuery] = useState('')

  const options = useMemo(() => {
    const base = [...NATIONALITIES]
    const trimmed = value.trim()
    if (trimmed && !base.some((item) => normalizeSearch(item) === normalizeSearch(trimmed))) {
      base.unshift(trimmed as (typeof NATIONALITIES)[number])
    }
    return base
  }, [value])

  const filtered = useMemo(() => {
    const q = normalizeSearch(query)
    if (!q) return options
    return options.filter((item) => normalizeSearch(item).includes(q))
  }, [options, query])

  const trimmedQuery = query.trim()
  const hasExactMatch = options.some((item) => normalizeSearch(item) === normalizeSearch(trimmedQuery))

  const handleSelect = (nextValue: string) => {
    onChange(nextValue)
    setOpen(false)
    setQuery('')
  }

  return (
    <Popover
      open={open}
      onOpenChange={(nextOpen) => {
        setOpen(nextOpen)
        if (!nextOpen) setQuery('')
      }}
      modal={false}
    >
      <PopoverTrigger asChild>
        <Button
          id={id}
          type="button"
          variant="outline"
          role="combobox"
          aria-expanded={open}
          disabled={disabled}
          className={cn(
            'h-9 w-full justify-between px-3 font-normal',
            !value && 'text-muted-foreground',
            className,
          )}
        >
          <span className="truncate">{value || placeholder}</span>
          <ChevronsUpDown className="ml-2 h-4 w-4 shrink-0 opacity-50" />
        </Button>
      </PopoverTrigger>
      <PopoverContent className="w-[var(--radix-popover-trigger-width)] min-w-[240px] p-0" align="start">
        <Command shouldFilter={false}>
          <CommandInput
            placeholder={searchPlaceholder}
            value={query}
            onValueChange={setQuery}
          />
          <CommandList onWheel={(e) => e.stopPropagation()} className="max-h-60">
            {filtered.length === 0 && !trimmedQuery && (
              <CommandEmpty>Nenhuma nacionalidade encontrada.</CommandEmpty>
            )}
            <CommandGroup>
              {filtered.map((item) => {
                const isSelected = normalizeSearch(value) === normalizeSearch(item)
                return (
                  <CommandItem
                    key={item}
                    value={item}
                    onSelect={() => handleSelect(item)}
                  >
                    <Check className={cn('mr-2 h-4 w-4', isSelected ? 'opacity-100' : 'opacity-0')} />
                    {item}
                  </CommandItem>
                )
              })}
              {trimmedQuery && !hasExactMatch && (
                <CommandItem value={trimmedQuery} onSelect={() => handleSelect(trimmedQuery)}>
                  <Check className="mr-2 h-4 w-4 opacity-0" />
                  Usar &ldquo;{trimmedQuery}&rdquo;
                </CommandItem>
              )}
            </CommandGroup>
          </CommandList>
        </Command>
      </PopoverContent>
    </Popover>
  )
}

