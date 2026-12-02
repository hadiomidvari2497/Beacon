// Sample data used only to preview the theme. Replace with API calls
// (GET /api/devices, ...) once the data layer is wired up.

export type DeviceStatus = 'online' | 'offline' | 'pending' | 'disabled'
export type Severity = 'critical' | 'error' | 'warning' | 'notice' | 'info' | 'debug'

export interface DeviceRow {
  id: number
  name: string
  hostname: string
  ip: string
  platform: string
  status: DeviceStatus
  lastSeen: string | null
  agentVersion: string | null
  sources: number
}

export interface EventRow {
  id: number
  time: string
  source: string
  severity: Severity
  message: string
}

const minutesAgo = (m: number) => new Date(Date.now() - m * 60_000).toISOString()
const secondsAgo = (s: number) => new Date(Date.now() - s * 1000).toISOString()

export const devices: DeviceRow[] = [
  { id: 1, name: 'Core Router 01', hostname: 'rtr-core-01', ip: '10.10.0.1', platform: 'Cisco IOS', status: 'online', lastSeen: secondsAgo(18), agentVersion: null, sources: 1 },
  { id: 2, name: 'Edge MikroTik', hostname: 'mt-edge-01', ip: '10.10.0.2', platform: 'MikroTik RouterOS', status: 'online', lastSeen: secondsAgo(42), agentVersion: null, sources: 1 },
  { id: 3, name: 'FortiGate HQ', hostname: 'fw-hq-01', ip: '10.10.1.1', platform: 'FortiGate', status: 'online', lastSeen: minutesAgo(1), agentVersion: null, sources: 2 },
  { id: 4, name: 'AD Server', hostname: 'dc-01', ip: '10.10.2.10', platform: 'Windows Server', status: 'online', lastSeen: secondsAgo(25), agentVersion: '0.4.1', sources: 3 },
  { id: 5, name: 'File Server', hostname: 'fs-01', ip: '10.10.2.20', platform: 'Windows Server', status: 'offline', lastSeen: minutesAgo(47), agentVersion: '0.4.0', sources: 2 },
  { id: 6, name: 'Issabel PBX', hostname: 'pbx-01', ip: '10.10.3.5', platform: 'Linux', status: 'online', lastSeen: minutesAgo(2), agentVersion: null, sources: 2 },
  { id: 7, name: 'RADIUS Server', hostname: 'radius-01', ip: '10.10.3.6', platform: 'Linux', status: 'offline', lastSeen: minutesAgo(190), agentVersion: null, sources: 1 },
  { id: 8, name: 'Branch Router', hostname: 'rtr-br-02', ip: '10.20.0.1', platform: 'Cisco IOS', status: 'pending', lastSeen: null, agentVersion: null, sources: 0 },
  { id: 9, name: 'Lab Switch', hostname: 'sw-lab-01', ip: '10.30.0.2', platform: 'Cisco IOS', status: 'disabled', lastSeen: minutesAgo(5760), agentVersion: null, sources: 1 },
]

export const trend: number[] = [
  210, 232, 198, 187, 176, 190, 244, 310, 420, 505, 548, 590, 576, 561, 598, 640, 612, 571, 498, 430, 380, 330, 290, 262,
]

export const severityShare: { key: Severity; value: number }[] = [
  { key: 'critical', value: 1 },
  { key: 'error', value: 6 },
  { key: 'warning', value: 14 },
  { key: 'notice', value: 11 },
  { key: 'info', value: 58 },
  { key: 'debug', value: 10 },
]

export const events: EventRow[] = [
  { id: 1, time: secondsAgo(6), source: 'fw-hq-01', severity: 'warning', message: 'deny tcp 185.220.101.4:51522 -> 10.10.1.20:3389 policy=Inbound-Block' },
  { id: 2, time: secondsAgo(14), source: 'dc-01', severity: 'info', message: 'EventID 4624 An account was successfully logged on. user=svc-backup' },
  { id: 3, time: secondsAgo(31), source: 'mt-edge-01', severity: 'error', message: 'interface ether2 link down' },
  { id: 4, time: secondsAgo(58), source: 'rtr-core-01', severity: 'notice', message: '%LINEPROTO-5-UPDOWN: Line protocol on Interface Gi0/1, changed state to up' },
  { id: 5, time: secondsAgo(95), source: 'dc-01', severity: 'critical', message: 'EventID 4740 A user account was locked out. user=admin01' },
  { id: 6, time: secondsAgo(140), source: 'pbx-01', severity: 'info', message: 'chan_sip: Registration from 1042@10.10.3.5 accepted' },
  { id: 7, time: secondsAgo(210), source: 'fw-hq-01', severity: 'debug', message: 'session closed tcp 10.10.5.17:44120 -> 10.10.2.20:445 duration=312s' },
]
