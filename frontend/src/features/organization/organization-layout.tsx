import { Outlet } from 'react-router-dom'

export function OrganizationLayout() {
  return (
    <div className="min-w-0">
      <Outlet />
    </div>
  )
}
