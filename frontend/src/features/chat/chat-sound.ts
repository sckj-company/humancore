const SOUND_STORAGE_KEY = 'humancore_chat_sound_enabled'

let sharedAudioCtx: AudioContext | null = null
let unlockInitialized = false
let lastPlayedAt = 0

function getAudioContext(): AudioContext | null {
  if (typeof window === 'undefined') return null
  const Ctx =
    window.AudioContext ||
    (window as unknown as { webkitAudioContext?: typeof AudioContext }).webkitAudioContext
  if (!Ctx) return null
  if (!sharedAudioCtx) {
    sharedAudioCtx = new Ctx()
  }
  return sharedAudioCtx
}

export function isChatSoundEnabled(): boolean {
  if (typeof localStorage === 'undefined') return true
  const raw = localStorage.getItem(SOUND_STORAGE_KEY)
  return raw === null ? true : raw === 'true'
}

export function setChatSoundEnabled(enabled: boolean): void {
  if (typeof localStorage === 'undefined') return
  localStorage.setItem(SOUND_STORAGE_KEY, enabled ? 'true' : 'false')
}

export function initChatSoundUnlock(): void {
  if (typeof window === 'undefined' || unlockInitialized) return
  unlockInitialized = true

  const unlock = () => {
    const ctx = getAudioContext()
    if (ctx && ctx.state === 'suspended') {
      void ctx.resume().catch(() => {})
    }
    window.removeEventListener('pointerdown', unlock)
    window.removeEventListener('keydown', unlock)
  }

  window.addEventListener('pointerdown', unlock, { passive: true })
  window.addEventListener('keydown', unlock, { passive: true })
}

export function playChatNotificationSound(force = false): void {
  if (!force && !isChatSoundEnabled()) return

  const nowMs = Date.now()
  if (!force && nowMs - lastPlayedAt < 1500) {
    return
  }

  const ctx = getAudioContext()
  if (!ctx) return

  const play = () => {
    lastPlayedAt = Date.now()
    const t = ctx.currentTime

    const playTone = (freq: number, startOffset: number, duration: number, peakGain: number) => {
      const osc = ctx.createOscillator()
      const gain = ctx.createGain()
      osc.type = 'sine'
      osc.frequency.setValueAtTime(freq, t + startOffset)

      gain.gain.setValueAtTime(0.0001, t + startOffset)
      gain.gain.exponentialRampToValueAtTime(peakGain, t + startOffset + 0.015)
      gain.gain.exponentialRampToValueAtTime(0.0001, t + startOffset + duration)

      osc.connect(gain)
      gain.connect(ctx.destination)

      osc.start(t + startOffset)
      osc.stop(t + startOffset + duration + 0.02)
    }

    // Two-note soft chime (A5 -> D6)
    playTone(880, 0, 0.14, 0.12)
    playTone(1174.66, 0.09, 0.22, 0.14)
  }

  if (ctx.state === 'suspended') {
    void ctx.resume().then(play).catch(() => {})
  } else {
    play()
  }
}
