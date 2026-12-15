import { create } from 'zustand'

interface UiState {
  sidebarOpen: boolean
  commandPaletteOpen: boolean
  openMenuGroups: Record<string, boolean>
  toggleSidebar: () => void
  setSidebarOpen: (open: boolean) => void
  setCommandPaletteOpen: (open: boolean) => void
  toggleMenuGroup: (id: string) => void
  setMenuGroupOpen: (id: string, open: boolean) => void
}

export const useUiStore = create<UiState>((set) => ({
  sidebarOpen: true,
  commandPaletteOpen: false,
  openMenuGroups: {
    people: true,
    presence: true,
    deductions: true,
    bonuses: true,
    payroll: true,
    organization: true,
    development: true,
    reports: true,
    'company-summary': true,
    platform: true,
  },
  toggleSidebar: () => set((s) => ({ sidebarOpen: !s.sidebarOpen })),
  setSidebarOpen: (open) => set({ sidebarOpen: open }),
  setCommandPaletteOpen: (open) => set({ commandPaletteOpen: open }),
  toggleMenuGroup: (id) =>
    set((s) => ({
      openMenuGroups: { ...s.openMenuGroups, [id]: !(s.openMenuGroups[id] ?? true) },
    })),
  setMenuGroupOpen: (id, open) =>
    set((s) => {
      if (s.openMenuGroups[id] === open) return s
      return { openMenuGroups: { ...s.openMenuGroups, [id]: open } }
    }),
}))
