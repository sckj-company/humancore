import { create } from 'zustand'
import { persist } from 'zustand/middleware'

interface EmployeesFilterState {
  tenantKey: string
  search: string
  status: string
  departmentId: string
  contractStatus: string
  homologation: string
  page: number
  setSearch: (search: string) => void
  setStatus: (status: string) => void
  setDepartmentId: (departmentId: string) => void
  setContractStatus: (contractStatus: string) => void
  setHomologation: (homologation: string) => void
  setPage: (page: number | ((prev: number) => number)) => void
  syncTenant: (tenantKey: string) => void
  resetFilters: () => void
}

export const useEmployeesFilterStore = create<EmployeesFilterState>()(
  persist(
    (set, get) => ({
      tenantKey: '',
      search: '',
      status: 'all',
      departmentId: 'all',
      contractStatus: 'all',
      homologation: 'all',
      page: 1,
      setSearch: (search) => set({ search, page: 1 }),
      setStatus: (status) => set({ status, page: 1 }),
      setDepartmentId: (departmentId) => set({ departmentId, page: 1 }),
      setContractStatus: (contractStatus) => set({ contractStatus, page: 1 }),
      setHomologation: (homologation) => set({ homologation, page: 1 }),
      setPage: (page) =>
        set((state) => ({
          page: typeof page === 'function' ? page(state.page) : page,
        })),
      syncTenant: (tenantKey) => {
        if (get().tenantKey !== tenantKey) {
          set({
            tenantKey,
            search: '',
            status: 'all',
            departmentId: 'all',
            contractStatus: 'all',
            homologation: 'all',
            page: 1,
          })
        }
      },
      resetFilters: () =>
        set({
          search: '',
          status: 'all',
          departmentId: 'all',
          contractStatus: 'all',
          homologation: 'all',
          page: 1,
        }),
    }),
    {
      name: 'hrms_employees_filters',
    },
  ),
)
