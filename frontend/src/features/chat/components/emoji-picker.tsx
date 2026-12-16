import { useMemo, useState } from 'react'
import { Smile, Search } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { Button } from '@/components/ui/button'
import { Input } from '@/components/ui/input'
import { Popover, PopoverContent, PopoverTrigger } from '@/components/ui/popover'

interface EmojiEntry {
  emoji: string
  keywords: string
}

interface EmojiCategory {
  id: string
  label: string
  icon: string
  emojis: EmojiEntry[]
}

const RECENT_STORAGE_KEY = 'humancore_chat_recent_emojis'

const EMOJI_CATEGORIES: EmojiCategory[] = [
  {
    id: 'faces',
    label: 'Rostos',
    icon: '😀',
    emojis: [
      { emoji: '😀', keywords: 'sorriso feliz alegre' },
      { emoji: '😃', keywords: 'sorriso grande' },
      { emoji: '😄', keywords: 'riso feliz' },
      { emoji: '😁', keywords: 'sorridente' },
      { emoji: '😅', keywords: 'alivio suor' },
      { emoji: '😂', keywords: 'rindo gargalhada' },
      { emoji: '🤣', keywords: 'rolando rir' },
      { emoji: '😊', keywords: 'simpatico corado' },
      { emoji: '😇', keywords: 'anjo' },
      { emoji: '🙂', keywords: 'leve sorriso' },
      { emoji: '😉', keywords: 'piscadela' },
      { emoji: '😍', keywords: 'apaixonado coracoes' },
      { emoji: '🤩', keywords: 'uau estrelas' },
      { emoji: '😘', keywords: 'beijo' },
      { emoji: '🤔', keywords: 'pensando duvida' },
      { emoji: '🤨', keywords: 'desconfiado' },
      { emoji: '😐', keywords: 'neutro' },
      { emoji: '😑', keywords: 'sem expressao' },
      { emoji: '🙄', keywords: 'revirando olhos' },
      { emoji: '😬', keywords: 'tenso' },
      { emoji: '😌', keywords: 'aliviado calma' },
      { emoji: '😔', keywords: 'triste' },
      { emoji: '😴', keywords: 'sono cansado' },
      { emoji: '🤯', keywords: 'mente explodindo choque' },
      { emoji: '🥳', keywords: 'festa aniversario comemoracao' },
      { emoji: '😎', keywords: 'oculos legal top' },
      { emoji: '🤓', keywords: 'nerd estudo' },
      { emoji: '😟', keywords: 'preocupado' },
      { emoji: '😢', keywords: 'chorando' },
      { emoji: '😭', keywords: 'muito triste' },
      { emoji: '😡', keywords: 'bravo raiva' },
      { emoji: '🙏', keywords: 'obrigado por favor' },
    ],
  },
  {
    id: 'gestures',
    label: 'Gestos',
    icon: '👍',
    emojis: [
      { emoji: '👍', keywords: 'ok joinha concordo aprovo' },
      { emoji: '👎', keywords: 'nao desaprovo' },
      { emoji: '👏', keywords: 'palmas parabens' },
      { emoji: '🙌', keywords: 'celebrar viva' },
      { emoji: '🤝', keywords: 'acordo parceria fechado' },
      { emoji: '👌', keywords: 'perfeito ok' },
      { emoji: '✌️', keywords: 'paz vitoria' },
      { emoji: '🤞', keywords: 'dedos cruzados sorte' },
      { emoji: '💪', keywords: 'forca vamos' },
      { emoji: '👋', keywords: 'oi tchau acenar' },
      { emoji: '🫡', keywords: 'continencia entendido' },
      { emoji: '🫶', keywords: 'coracao maos carinho' },
      { emoji: '✍️', keywords: 'escrever assinar' },
      { emoji: '👀', keywords: 'olhos verificando' },
      { emoji: '☝️', keywords: 'atencao um' },
      { emoji: '👇', keywords: 'abaixo' },
    ],
  },
  {
    id: 'work',
    label: 'Trabalho',
    icon: '💼',
    emojis: [
      { emoji: '💼', keywords: 'trabalho pasta escritorio' },
      { emoji: '📁', keywords: 'pasta arquivo' },
      { emoji: '📄', keywords: 'documento folha' },
      { emoji: '📑', keywords: 'relatorio paginas' },
      { emoji: '📊', keywords: 'grafico dados' },
      { emoji: '📈', keywords: 'crescimento alta' },
      { emoji: '📉', keywords: 'queda' },
      { emoji: '📅', keywords: 'calendario data' },
      { emoji: '⏰', keywords: 'relogio prazo hora' },
      { emoji: '📌', keywords: 'alfinete importante fixar' },
      { emoji: '📎', keywords: 'clipe anexo' },
      { emoji: '📝', keywords: 'nota observacao' },
      { emoji: '💻', keywords: 'computador laptop' },
      { emoji: '📞', keywords: 'telefone chamada' },
      { emoji: '📧', keywords: 'email mensagem' },
      { emoji: '💰', keywords: 'dinheiro salario folha' },
      { emoji: '🧾', keywords: 'recibo fatura' },
      { emoji: '🏢', keywords: 'empresa predio' },
      { emoji: '👥', keywords: 'equipa pessoas colegas' },
      { emoji: '🎓', keywords: 'formacao certificado' },
    ],
  },
  {
    id: 'symbols',
    label: 'Símbolos',
    icon: '✅',
    emojis: [
      { emoji: '✅', keywords: 'concluido aprovado certo' },
      { emoji: '❌', keywords: 'erro cancelado rejeitado' },
      { emoji: '⚠️', keywords: 'atencao alerta aviso' },
      { emoji: '❗', keywords: 'urgente importante' },
      { emoji: '❓', keywords: 'pergunta duvida' },
      { emoji: '💡', keywords: 'ideia dica' },
      { emoji: '🔥', keywords: 'fogo otimo urgente' },
      { emoji: '⭐', keywords: 'estrela favorito' },
      { emoji: '❤️', keywords: 'coracao amor' },
      { emoji: '💙', keywords: 'coracao azul' },
      { emoji: '💚', keywords: 'coracao verde' },
      { emoji: '🚀', keywords: 'foguete lancamento rapido' },
      { emoji: '🎉', keywords: 'festa parabens sucesso' },
      { emoji: '🏆', keywords: 'trofeu premio meta' },
      { emoji: '🔒', keywords: 'seguro privado bloqueado' },
      { emoji: '🔓', keywords: 'aberto desbloqueado' },
    ],
  },
]

function loadRecentEmojis(): string[] {
  try {
    const raw = localStorage.getItem(RECENT_STORAGE_KEY)
    if (!raw) return []
    const parsed = JSON.parse(raw)
    return Array.isArray(parsed) ? parsed.slice(0, 16) : []
  } catch {
    return []
  }
}

function saveRecentEmoji(emoji: string) {
  try {
    const current = loadRecentEmojis().filter((e) => e !== emoji)
    localStorage.setItem(RECENT_STORAGE_KEY, JSON.stringify([emoji, ...current].slice(0, 16)))
  } catch {
    // Ignore storage quota errors
  }
}

interface EmojiPickerProps {
  onSelect: (emoji: string) => void
  disabled?: boolean
}

export function EmojiPicker({ onSelect, disabled }: EmojiPickerProps) {
  const { t } = useTranslation()
  const [open, setOpen] = useState(false)
  const [search, setSearch] = useState('')
  const [activeCat, setActiveCat] = useState<string>('faces')
  const [recents, setRecents] = useState<string[]>(() => loadRecentEmojis())

  const filtered = useMemo(() => {
    const q = search.trim().toLowerCase()
    if (!q) return null
    const all = EMOJI_CATEGORIES.flatMap((c) => c.emojis)
    return all.filter((item) => item.keywords.includes(q) || item.emoji === q)
  }, [search])

  const handlePick = (emoji: string) => {
    saveRecentEmoji(emoji)
    setRecents(loadRecentEmojis())
    onSelect(emoji)
  }

  return (
    <Popover open={open} onOpenChange={setOpen}>
      <PopoverTrigger asChild>
        <Button
          type="button"
          variant="ghost"
          size="icon-sm"
          disabled={disabled}
          title={t('chat.emoji.insertTitle')}
          aria-label={t('chat.emoji.insertTitle')}
        >
          <Smile className="h-4 w-4 text-muted-foreground" />
        </Button>
      </PopoverTrigger>
      <PopoverContent align="start" side="top" className="w-72 p-2">
        <div className="relative mb-2">
          <Search className="pointer-events-none absolute left-2.5 top-1/2 h-3.5 w-3.5 -translate-y-1/2 text-muted-foreground" />
          <Input
            value={search}
            onChange={(e) => setSearch(e.target.value)}
            placeholder={t('chat.emoji.searchPlaceholder')}
            className="h-8 pl-8 text-xs"
          />
        </div>

        {!filtered && (
          <div className="mb-2 flex items-center gap-1 border-b border-border pb-1.5">
            {recents.length > 0 && (
              <button
                type="button"
                onClick={() => setActiveCat('recent')}
                className={`rounded px-2 py-1 text-xs transition-colors ${
                  activeCat === 'recent' ? 'bg-accent text-accent-foreground' : 'hover:bg-muted'
                }`}
                title={t('chat.emoji.recentTitle')}
              >
                🕒
              </button>
            )}
            {EMOJI_CATEGORIES.map((cat) => (
              <button
                key={cat.id}
                type="button"
                onClick={() => setActiveCat(cat.id)}
                className={`rounded px-2 py-1 text-xs transition-colors ${
                  activeCat === cat.id ? 'bg-accent text-accent-foreground' : 'hover:bg-muted'
                }`}
                title={t(`chat.emoji.categories.${cat.id}`, { defaultValue: cat.label })}
              >
                {cat.icon}
              </button>
            ))}
          </div>
        )}

        <div className="grid max-h-48 grid-cols-8 gap-1 overflow-y-auto p-0.5">
          {filtered ? (
            filtered.length > 0 ? (
              filtered.map((item) => (
                <button
                  key={item.emoji}
                  type="button"
                  onClick={() => handlePick(item.emoji)}
                  className="flex h-8 w-8 items-center justify-center rounded text-lg transition-colors hover:bg-accent"
                >
                  {item.emoji}
                </button>
              ))
            ) : (
              <div className="col-span-8 py-4 text-center text-xs text-muted-foreground">
                {t('chat.emoji.empty')}
              </div>
            )
          ) : activeCat === 'recent' && recents.length > 0 ? (
            recents.map((emoji) => (
              <button
                key={emoji}
                type="button"
                onClick={() => handlePick(emoji)}
                className="flex h-8 w-8 items-center justify-center rounded text-lg transition-colors hover:bg-accent"
              >
                {emoji}
              </button>
            ))
          ) : (
            (EMOJI_CATEGORIES.find((c) => c.id === activeCat) ?? EMOJI_CATEGORIES[0]).emojis.map((item) => (
              <button
                key={item.emoji}
                type="button"
                onClick={() => handlePick(item.emoji)}
                className="flex h-8 w-8 items-center justify-center rounded text-lg transition-colors hover:bg-accent"
              >
                {item.emoji}
              </button>
            ))
          )}
        </div>
      </PopoverContent>
    </Popover>
  )
}
