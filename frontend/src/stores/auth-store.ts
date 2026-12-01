import { create } from 'zustand'
import { persist } from 'zustand/middleware'
import type { User } from '@/types'

interface AuthState {
  user: User | null
  token: string | null
  impersonator: { user: User; token: string } | null
  originalTenantId: string | null
  setAuth: (user: User, token: string) => void
  setUser: (user: User) => void
  startImpersonation: (targetUser: User, targetToken: string, targetTenantId?: number | null) => void
  stopImpersonation: () => void
  clear: () => void
}

export const useAuthStore = create<AuthState>()(
  persist(
    (set, get) => ({
      user: null,
      token: null,
      impersonator: null,
      originalTenantId: null,
      setAuth: (user, token) => {
        localStorage.setItem('hrms_token', token)
        set({ user, token, impersonator: null, originalTenantId: null })
      },
      setUser: (user) => set({ user }),
      startImpersonation: (targetUser, targetToken, targetTenantId) => {
        const state = get()
        const currentImpersonator =
          state.impersonator ?? (state.user && state.token ? { user: state.user, token: state.token } : null)
        const savedTenant =
          state.impersonator !== null ? state.originalTenantId : localStorage.getItem('hrms_selected_tenant')

        localStorage.setItem('hrms_token', targetToken)
        if (targetTenantId) {
          localStorage.setItem('hrms_selected_tenant', String(targetTenantId))
        } else {
          localStorage.removeItem('hrms_selected_tenant')
        }

        set({
          user: targetUser,
          token: targetToken,
          impersonator: currentImpersonator,
          originalTenantId: savedTenant ?? null,
        })
      },
      stopImpersonation: () => {
        const state = get()
        if (!state.impersonator) return
        localStorage.setItem('hrms_token', state.impersonator.token)
        if (state.originalTenantId) {
          localStorage.setItem('hrms_selected_tenant', state.originalTenantId)
        } else {
          localStorage.removeItem('hrms_selected_tenant')
        }
        set({
          user: state.impersonator.user,
          token: state.impersonator.token,
          impersonator: null,
          originalTenantId: null,
        })
      },
      clear: () => {
        localStorage.removeItem('hrms_token')
        set({ user: null, token: null, impersonator: null, originalTenantId: null })
      },
    }),
    {
      name: 'hrms_auth',
      partialize: (state) => ({
        user: state.user,
        token: state.token,
        impersonator: state.impersonator,
        originalTenantId: state.originalTenantId,
      }),
    },
  ),
)

export function hasPermission(user: User | null, permission: string): boolean {
  if (!user) return false
  if (user.roles?.includes('super-admin')) return true
  return user.permissions?.includes(permission) ?? false
}

export function hasFieldPermission(
  user: User | null,
  resource: string,
  field: string,
  mode: 'view' | 'edit' = 'view',
): boolean {
  if (!user) return false
  if (user.roles?.includes('super-admin')) return true
  return user.permissions?.includes(`field.${resource}.${field}.${mode}`) ?? false
}

export function isPlatformAdmin(user: User | null): boolean {
  return user?.roles?.some((role) => role === 'super-admin' || role === 'super-admin-limited') ?? false
}

export function hasAnyRole(user: User | null, roles: string[]): boolean {
  if (!user) return false
  return user.roles?.some((r) => roles.includes(r)) ?? false
}

export function hasPlanFeature(user: User | null, feature?: string): boolean {
  if (!user) return false
  if (!feature) return true
  if (isPlatformAdmin(user)) return true
  if (!user.entitlements?.features) return true
  return user.entitlements.features[feature] !== false
}

export function canManageOtherTenants(user: User | null): boolean {
  if (!user) return false
  return Boolean(user.entitlements?.agency?.can_manage_other_tenants)
}

export function canSwitchUsers(user: User | null, impersonator?: { user: User; token: string } | null): boolean {
  if (impersonator) return true
  if (!user) return false
  return isPlatformAdmin(user) || hasAnyRole(user, ['admin'])
}

export function isSubscriptionOperational(user: User | null): boolean {
  if (!user) return false
  if (isPlatformAdmin(user)) return true
  if (!user.entitlements) return true
  return user.entitlements.is_operational !== false
}
