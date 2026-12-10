import { useMutation, useQuery } from '@tanstack/react-query'
import { api } from '@/lib/api'
import type { QrCodePayload, AttendanceRecord, Paginated } from '@/types'

export const useIssueQrCode = () =>
  useMutation({
    mutationFn: () => api.post<QrCodePayload>('attendance/qr/issue'),
  })

export const useCurrentAttendance = () =>
  useQuery({
    queryKey: ['attendance-today'],
    queryFn: () => api.get<AttendanceRecord | null>('attendance/today'),
    refetchInterval: 30000,
  })

export const useScanQrCode = () =>
  useMutation({
    mutationFn: (data: { hash: string; employee_id?: number }) =>
      api.post<AttendanceRecord>('attendance/qr/scan', data),
  })

export interface BiometricDeviceDTO {
  id: number
  tenant_id: number
  branch_id: number | null
  branch?: { id: number; name: string } | null
  name: string
  model: string
  device_uid: string | null
  ip: string
  port: number | null
  use_https: boolean
  verify_tls: boolean
  upload_token: string
  upload_url: string
  timezone: string
  upload_interval: number
  push_cursor: number | null
  pull_cursor: number | null
  last_seen_at: string | null
  last_sync_at: string | null
  last_error: string | null
  capabilities: Record<string, unknown> | null
  version_info: Record<string, unknown> | null
  is_active: boolean
  attend_logs_count?: number | null
  created_at: string | null
}

export interface BiometricAttendLogDTO {
  id: number
  biometric_device_id: number
  employee_id: number | null
  device_user_id: string
  punched_at: string
  punched_at_utc: string
  modes: string
  device_pos: number | null
  source: string
  ingest_status: string
  ingest_message: string | null
  employee?: {
    id: number
    first_name: string
    last_name: string
    employee_code: string
    biometric_code: string | null
  } | null
}

export const useBiometricDevices = () =>
  useQuery({
    queryKey: ['biometric-devices'],
    queryFn: () => api.get<BiometricDeviceDTO[]>('integrations/biometric/devices'),
  })

export const useBiometricDeviceLogs = (deviceId: number | null) =>
  useQuery({
    queryKey: ['biometric-device-logs', deviceId],
    queryFn: () => api.get<Paginated<BiometricAttendLogDTO>>(`integrations/biometric/devices/${deviceId}/logs`, { per_page: 30 }),
    enabled: deviceId !== null,
  })
