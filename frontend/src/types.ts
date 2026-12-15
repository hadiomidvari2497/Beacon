export type DeviceStatus = 'online' | 'offline' | 'pending' | 'disabled' | 'unapproved'
export type Severity = 'critical' | 'error' | 'warning' | 'notice' | 'info' | 'debug'

/** Syslog numeric severity (0 = emergency … 7 = debug) to the six UI levels. */
export function severityKey(level: number | null | undefined): Severity {
  if (level === null || level === undefined) return 'info'
  if (level <= 2) return 'critical'
  if (level === 3) return 'error'
  if (level === 4) return 'warning'
  if (level === 5) return 'notice'
  if (level === 6) return 'info'
  return 'debug'
}

export const SEVERITY_ORDER: Severity[] = ['critical', 'error', 'warning', 'notice', 'info', 'debug']

export interface SourceRow {
  id: number
  device_id: number
  name: string
  type: string
  status: 'active' | 'paused'
  config: Record<string, unknown> | null
  last_event_at: string | null
}

export interface DeviceRow {
  id: number
  uuid: string
  name: string
  hostname: string | null
  platform: string
  ip_address: string | null
  availability_method?: 'agent' | 'icmp'
  enrollment_status?: 'pending' | 'approved'
  agent_version: string | null
  agent_health?: Record<string, unknown> | null
  agent_health_at?: string | null
  health_issues?: string[]
  status: DeviceStatus
  last_seen_at: string | null
  disabled_at: string | null
  sources_count?: number
  sources?: SourceRow[]
}

export interface EventRow {
  id: number
  received_at: string
  occurred_at: string | null
  source_ip: string
  hostname: string | null
  facility: number | null
  severity: number | null
  severity_label: string | null
  app_name: string | null
  protocol: string
  message: string
  activity?: string | null
  actor?: string | null
  peer_ip?: string | null
  port?: number | null
  vendor_data?: Record<string, string | number> | null
  explanation?: { summary: string; meaning: string; action: string | null; category: string; matched: boolean }
  device: { uuid: string; name: string } | null
  raw?: string
  format?: string
}

export interface Paginated<T> {
  data: T[]
  current_page: number
  last_page: number
  total: number
}

export interface IngestStatus {
  receiver: { alive: boolean; last_seen_at: string | null }
  worker: { alive: boolean; last_seen_at: string | null }
  queue_length: number
  counters: Record<string, number>
}

export interface Bucket {
  start: number
  counts: Record<Severity, number>
}

export type AlertSeverity = 'info' | 'warning' | 'critical'

export interface AlertRow {
  id: number
  rule_name: string
  severity: AlertSeverity
  status: 'fired' | 'firing' | 'resolved'
  group_key: string | null
  title: string
  body: string
  count: number
  fired_at: string
  resolved_at: string | null
  notified: boolean
  notify_error: string | null
}

export interface AlertRuleRow {
  id: number
  name: string
  type: 'event_threshold' | 'device_offline'
  enabled: boolean
  severity: AlertSeverity
  conditions: { activity?: string; severity_max?: number; q?: string } | null
  group_by: string | null
  threshold: number
  window_minutes: number
  cooldown_minutes: number
  channel_ids: number[] | null
}

export interface ChannelRow {
  id: number
  name: string
  type: 'telegram' | 'email' | 'webhook'
  enabled: boolean
  config: Record<string, unknown>
}
