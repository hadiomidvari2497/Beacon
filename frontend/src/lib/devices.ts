import { apiRequest } from '@/composables/useAuth'
import type { DeviceRow, Paginated } from '@/types'

/** GET /api/devices is paginated (25 per page); walk every page so tables and filters see all devices. */
export async function fetchAllDevices(): Promise<DeviceRow[]> {
  const rows: DeviceRow[] = []
  let page = 1
  let last = 1

  do {
    const response = await apiRequest<{ data: Paginated<DeviceRow> }>(`/api/devices?page=${page}`)
    rows.push(...response.data.data)
    last = response.data.last_page
    page += 1
  } while (page <= last && page <= 40)

  return rows
}
