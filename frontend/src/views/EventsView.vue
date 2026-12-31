<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, reactive, ref, watch } from 'vue'
import Button from 'primevue/button'
import Drawer from 'primevue/drawer'
import IconField from 'primevue/iconfield'
import InputIcon from 'primevue/inputicon'
import InputText from 'primevue/inputtext'
import Select from 'primevue/select'
import ToggleSwitch from 'primevue/toggleswitch'
import { useToast } from 'primevue/usetoast'
import EmptyState from '@/components/EmptyState.vue'
import PageHeader from '@/components/PageHeader.vue'
import SeverityBadge from '@/components/SeverityBadge.vue'
import { apiRequest, hasRole } from '@/composables/useAuth'
import { formatDateTime, formatDay, formatTime } from '@/composables/useFormat'
import { useLocale } from '@/composables/useLocale'
import { fetchAllDevices } from '@/lib/devices'
import type { MessageKey } from '@/i18n/messages'
import { severityKey, type DeviceRow, type EventRow } from '@/types'

type Range = '15m' | '1h' | '24h' | '7d' | 'all' | 'custom'
interface SavedSearch {
  id: number
  name: string
  filters: Record<string, string | number>
}
interface EventPage {
  data: EventRow[]
  meta: { per_page: number; next_cursor: string | null }
}

const PAGE_SIZE = 50
const LIVE_MS = 5000
const RANGE_MS: Record<Exclude<Range, 'all' | 'custom'>, number> = { '15m': 15 * 60_000, '1h': 3_600_000, '24h': 86_400_000, '7d': 604_800_000 }

const { t, n, dir, ago } = useLocale()
const toast = useToast()

/** -1 and 'all' mean "no filter": PrimeVue Select only shows a label for a real option value. */
const ACTIVITIES = ['logon_failed', 'logon_ok', 'logoff', 'link_down', 'link_up', 'config_change', 'neighbor_change', 'acl_denied', 'fw_drop', 'fw_log', 'sip_auth_failed', 'sip_registered', 'sip_unreachable', 'radius_reject', 'radius_accept', 'ssh_logon', 'ssh_failed', 'ssh_logoff', 'ssh_lockout', 'rdp_auth', 'rdp_connect', 'rdp_session', 'rdp_logon', 'rdp_failed', 'rdp_reconnect', 'rdp_disconnect', 'rdp_logoff', 'net_in', 'net_out', 'net_listen', 'logon', 'logon_network', 'logon_explicit', 'sudo', 'sudo_failed', 'su', 'su_failed', 'sip_reachable', 'vpn_event', 'vpn_down', 'security_alert', 'web_access', 'rdp_client', 'dns_query', 'vpn_failed', 'net_connected', 'net_disconnected', 'wifi_connected', 'wifi_disconnected', 'share_access'] as const

const filters = reactive<{ q: string; severity: number; device: string; activity: string; range: Range; from: string; to: string; src_ip: string; dst_ip: string; src_port: string; dst_port: string; action: string; policy_id: string }>({
  q: '',
  activity: 'all',
  from: '',
  to: '',
  severity: -1,
  device: 'all',
  range: '24h',
  src_ip: '', dst_ip: '', src_port: '', dst_port: '', action: '', policy_id: '',
})
const live = ref(false)
const rows = ref<EventRow[]>([])
const cursor = ref<string | null>(null)
const loading = ref(true)
const loadingMore = ref(false)
const error = ref('')
const devices = ref<DeviceRow[]>([])
const savedSearches = ref<SavedSearch[]>([])
const selectedSavedSearch = ref('')
const saveName = ref('')
const savedSearchOptions = computed(() => savedSearches.value.map((item) => ({ label: item.name, value: String(item.id) })))

const canListDevices = hasRole('admin', 'operator')

const severityOptions = computed(() => [
  { label: t('ev.sev.all'), value: -1 },
  ...([3, 4, 5, 6] as const).map((level) => ({ label: t(`ev.sev.${level}` as MessageKey), value: level as number })),
])
const deviceOptions = computed(() => [
  { label: t('ev.device.all'), value: 'all' },
  ...devices.value.map((d) => ({ label: d.ip_address ? `${d.name} · ${d.ip_address}` : d.name, value: d.uuid })),
])
const activityOptions = computed(() => [
  { label: t('ev.activity.all'), value: 'all' },
  ...ACTIVITIES.map((value) => ({ label: t(`ev.activity.${value}` as MessageKey), value })),
])
const rangeOptions = computed(() =>
  (['15m', '1h', '24h', '7d', 'all', 'custom'] as Range[]).map((value) => ({ label: t(`ev.range.${value}` as MessageKey), value })),
)

const filtersActive = computed(() => filters.q !== '' || filters.severity !== -1 || filters.device !== 'all' || filters.activity !== 'all' || filters.range !== '24h' || [filters.src_ip, filters.dst_ip, filters.src_port, filters.dst_port, filters.action, filters.policy_id].some(Boolean))

function toIso(local: string): string | null {
  const d = new Date(local)
  return local && !Number.isNaN(d.getTime()) ? d.toISOString() : null
}

function query(after?: string | null): string {
  const params = new URLSearchParams({ per_page: String(PAGE_SIZE) })
  const q = filters.q.trim()
  if (q) params.set('q', q)
  if (filters.severity !== -1) params.set('severity_max', String(filters.severity))
  if (filters.device !== 'all') params.set('device', filters.device)
  if (filters.activity !== 'all') params.set('activity', filters.activity)
  for (const key of ['src_ip', 'dst_ip', 'src_port', 'dst_port', 'action', 'policy_id'] as const) {
    if (filters[key].trim()) params.set(key, filters[key].trim())
  }
  if (filters.range === 'custom') {
    const from = toIso(filters.from)
    const to = toIso(filters.to)
    if (from) params.set('from', from)
    if (to) params.set('to', to)
  } else if (filters.range !== 'all') {
    params.set('from', new Date(Date.now() - RANGE_MS[filters.range]).toISOString())
  }
  if (after) params.set('cursor', after)
  return params.toString()
}

async function loadSavedSearches() {
  try {
    const response = await apiRequest<{ data: SavedSearch[] }>('/api/saved-searches')
    savedSearches.value = response.data
  } catch {
    /* Saved searches are optional; event search remains available. */
  }
}

function currentSearchFilters(): Record<string, string | number> {
  const result: Record<string, string | number> = { range: filters.range }
  if (filters.q.trim()) result.q = filters.q.trim()
  if (filters.severity !== -1) result.severity_max = filters.severity
  if (filters.device !== 'all') result.device = filters.device
  if (filters.activity !== 'all') result.activity = filters.activity
  if (filters.range === 'custom') {
    if (toIso(filters.from)) result.from = toIso(filters.from)!
    if (toIso(filters.to)) result.to = toIso(filters.to)!
  }
  for (const key of ['src_ip', 'dst_ip', 'src_port', 'dst_port', 'action', 'policy_id'] as const) {
    if (filters[key].trim()) result[key] = filters[key].trim()
  }
  return result
}

async function saveSearch() {
  const name = saveName.value.trim()
  if (!name) return
  try {
    const response = await apiRequest<{ data: SavedSearch }>('/api/saved-searches', {
      method: 'POST', body: JSON.stringify({ name, filters: currentSearchFilters() }),
    })
    savedSearches.value = [...savedSearches.value.filter((item) => item.id !== response.data.id), response.data]
      .sort((a, b) => a.name.localeCompare(b.name))
    selectedSavedSearch.value = String(response.data.id)
    saveName.value = ''
    toast.add({ severity: 'success', summary: t('common.save'), detail: t('ev.saved'), life: 3000 })
  } catch {
    toast.add({ severity: 'error', summary: t('common.error'), detail: t('ev.saveError'), life: 5000 })
  }
}

function applySavedSearch() {
  const saved = savedSearches.value.find((item) => String(item.id) === selectedSavedSearch.value)
  if (!saved) return
  const value = saved.filters
  Object.assign(filters, {
    q: String(value.q ?? ''),
    severity: Number(value.severity_max ?? -1),
    device: String(value.device ?? 'all'),
    activity: String(value.activity ?? 'all'),
    range: (value.range ?? '24h') as Range,
    from: value.from ? new Date(String(value.from)).toISOString().slice(0, 16) : '',
    to: value.to ? new Date(String(value.to)).toISOString().slice(0, 16) : '',
    src_ip: String(value.src_ip ?? ''), dst_ip: String(value.dst_ip ?? ''),
    src_port: String(value.src_port ?? ''), dst_port: String(value.dst_port ?? ''),
    action: String(value.action ?? ''), policy_id: String(value.policy_id ?? ''),
  })
}

async function deleteSavedSearch() {
  const id = Number(selectedSavedSearch.value)
  if (!id) return
  try {
    await apiRequest<void>(`/api/saved-searches/${id}`, { method: 'DELETE' })
    savedSearches.value = savedSearches.value.filter((item) => item.id !== id)
    selectedSavedSearch.value = ''
    toast.add({ severity: 'success', summary: t('common.delete'), detail: t('ev.deleted'), life: 3000 })
  } catch {
    toast.add({ severity: 'error', summary: t('common.error'), detail: t('ev.saveError'), life: 5000 })
  }
}

let generation = 0
async function reload() {
  const mine = ++generation
  loading.value = true
  error.value = ''
  try {
    const page = await apiRequest<EventPage>(`/api/events?${query()}`)
    if (mine !== generation) return
    rows.value = page.data
    cursor.value = page.meta.next_cursor
  } catch (cause) {
    if (mine !== generation) return
    error.value = cause instanceof Error && cause.message ? cause.message : t('ev.error')
  } finally {
    if (mine === generation) loading.value = false
  }
}

async function loadMore() {
  if (!cursor.value || loadingMore.value) return
  loadingMore.value = true
  try {
    const page = await apiRequest<EventPage>(`/api/events?${query(cursor.value)}`)
    rows.value = [...rows.value, ...page.data]
    cursor.value = page.meta.next_cursor
  } catch {
    toast.add({ severity: 'error', summary: t('common.error'), detail: t('ev.error'), life: 5000 })
  } finally {
    loadingMore.value = false
  }
}

/** Live tail: fetch the newest page and prepend whatever is newer than the top row. */
async function tick() {
  if (loading.value || loadingMore.value) return
  try {
    const page = await apiRequest<EventPage>(`/api/events?${query()}`)
    const topId = rows.value[0]?.id ?? 0
    const fresh = page.data.filter((event) => event.id > topId)
    if (fresh.length === 0) return
    if (fresh.length === page.data.length && rows.value.length > 0) {
      rows.value = page.data
      cursor.value = page.meta.next_cursor
    } else {
      rows.value = [...fresh, ...rows.value].slice(0, 1000)
    }
  } catch {
    /* the next tick retries; a toast every 5 seconds would be noise */
  }
}

let liveTimer: ReturnType<typeof setInterval> | undefined
watch(live, (on) => {
  clearInterval(liveTimer)
  if (on) {
    void reload()
    liveTimer = setInterval(tick, LIVE_MS)
  }
})

let debounce: ReturnType<typeof setTimeout> | undefined
watch(
  () => [filters.q, filters.severity, filters.device, filters.activity, filters.range, filters.from, filters.to, filters.src_ip, filters.dst_ip, filters.src_port, filters.dst_port, filters.action, filters.policy_id],
  () => {
    clearTimeout(debounce)
    debounce = setTimeout(reload, 350)
  },
)

function clearFilters() {
  Object.assign(filters, { q: '', severity: -1, device: 'all', activity: 'all', range: '24h', from: '', to: '', src_ip: '', dst_ip: '', src_port: '', dst_port: '', action: '', policy_id: '' })
}

onMounted(() => {
  void reload()
  void loadSavedSearches()
  if (canListDevices) fetchAllDevices().then((list) => (devices.value = list)).catch(() => undefined)
})
onBeforeUnmount(() => {
  clearInterval(liveTimer)
  clearTimeout(debounce)
})

// ----- detail drawer -----
const drawerOpen = ref(false)
const selected = ref<EventRow | null>(null)
const detail = ref<EventRow | null>(null)
const detailLoading = ref(false)
const copied = ref('')

async function open(event: EventRow) {
  selected.value = event
  detail.value = null
  drawerOpen.value = true
  detailLoading.value = true
  try {
    const response = await apiRequest<{ data: EventRow }>(`/api/events/${event.id}`)
    if (selected.value?.id === event.id) detail.value = response.data
  } catch {
    /* the list row already shows everything except the raw text */
  } finally {
    detailLoading.value = false
  }
}

async function copy(label: string, text: string) {
  try {
    await navigator.clipboard.writeText(text)
    copied.value = label
    setTimeout(() => (copied.value = ''), 1800)
  } catch {
    toast.add({ severity: 'warn', summary: t('common.copy'), detail: text.slice(0, 80), life: 4000 })
  }
}

const shown = computed(() => detail.value ?? selected.value)
const fields = computed(() => {
  const e = shown.value
  if (!e) return []
  const structured = [
    e.activity ? { key: 'ev.f.activity' as MessageKey, value: t(`ev.activity.${e.activity}` as MessageKey), plain: true } : null,
    e.actor ? { key: 'ev.f.actor' as MessageKey, value: e.actor } : null,
    e.peer_ip ? { key: 'ev.f.peer' as MessageKey, value: e.peer_ip } : null,
    e.port ? { key: 'ev.f.port' as MessageKey, value: String(e.port) } : null,
  ].filter((field) => field !== null)
  return [
    ...structured,
    { key: 'ev.f.received' as MessageKey, value: formatDateTime(e.received_at) },
    { key: 'ev.f.occurred' as MessageKey, value: e.occurred_at ? formatDateTime(e.occurred_at) : '—' },
    { key: 'ev.f.device' as MessageKey, value: e.device?.name ?? t('ev.unknownDevice'), plain: true },
    { key: 'ev.f.host' as MessageKey, value: e.hostname ?? '—' },
    { key: 'ev.f.ip' as MessageKey, value: e.source_ip },
    { key: 'ev.f.app' as MessageKey, value: e.app_name ?? '—' },
    { key: 'ev.f.facility' as MessageKey, value: e.facility === null ? '—' : String(e.facility) },
    { key: 'ev.f.protocol' as MessageKey, value: e.protocol.toUpperCase() },
    { key: 'ev.f.format' as MessageKey, value: e.format ?? '—' },
  ]
})
</script>

<template>
  <div class="space-y-5">
    <PageHeader :title="t('ev.title')" :subtitle="t('ev.subtitle')" />

    <!-- Filters -->
    <section class="panel flex flex-wrap items-center gap-3 p-3">
      <IconField class="min-w-56 flex-1">
        <InputIcon class="pi pi-search" />
        <InputText v-model="filters.q" :placeholder="t('ev.search')" class="w-full" maxlength="200" :aria-label="t('ev.search')" />
      </IconField>
      <Select v-model="filters.severity" :options="severityOptions" option-label="label" option-value="value" class="w-full sm:w-44" :aria-label="t('ev.col.severity')" />
      <Select
        v-if="canListDevices"
        v-model="filters.device"
        :options="deviceOptions"
        option-label="label"
        option-value="value"
        filter
        class="w-full sm:w-48"
        :aria-label="t('ev.f.device')"
      />
      <Select v-model="filters.activity" :options="activityOptions" option-label="label" option-value="value" class="w-full sm:w-48" :aria-label="t('ev.f.activity')" />
      <Select v-model="filters.range" :options="rangeOptions" option-label="label" option-value="value" class="w-full sm:w-44" :aria-label="t('ev.col.time')" />
      <template v-if="filters.range === 'custom'">
        <input v-model="filters.from" type="datetime-local" dir="ltr" class="custom-date" :aria-label="t('ev.range.from')">
        <input v-model="filters.to" type="datetime-local" dir="ltr" class="custom-date" :aria-label="t('ev.range.to')">
      </template>
      <label class="flex cursor-pointer items-center gap-2 text-sm font-medium">
        <ToggleSwitch v-model="live" />
        {{ t('ev.live') }}
      </label>
      <Button icon="pi pi-refresh" :aria-label="t('common.refresh')" severity="secondary" variant="outlined" :loading="loading" @click="reload" />
      <div class="grid w-full grid-cols-2 gap-2 border-t border-(--app-border-soft) pt-3 sm:grid-cols-3 lg:grid-cols-6">
        <InputText v-model="filters.src_ip" :placeholder="t('ev.filter.srcIp')" class="w-full" />
        <InputText v-model="filters.dst_ip" :placeholder="t('ev.filter.dstIp')" class="w-full" />
        <InputText v-model="filters.src_port" type="number" min="0" max="65535" :placeholder="t('ev.filter.srcPort')" class="w-full" />
        <InputText v-model="filters.dst_port" type="number" min="0" max="65535" :placeholder="t('ev.filter.dstPort')" class="w-full" />
        <InputText v-model="filters.action" :placeholder="t('ev.filter.action')" class="w-full" />
        <InputText v-model="filters.policy_id" type="number" min="0" :placeholder="t('ev.filter.policy')" class="w-full" />
      </div>
      <div class="flex w-full flex-wrap items-center gap-2 border-t border-(--app-border-soft) pt-3">
        <Select v-model="selectedSavedSearch" :options="savedSearchOptions" option-label="label" option-value="value" :placeholder="t('ev.savedSelect')" class="min-w-48 flex-1" @change="applySavedSearch" />
        <InputText v-model="saveName" :placeholder="t('ev.saveName')" maxlength="80" class="min-w-40 flex-1" />
        <Button :label="t('ev.save')" icon="pi pi-bookmark" size="small" severity="secondary" variant="outlined" :disabled="!saveName.trim()" @click="saveSearch" />
        <Button v-if="selectedSavedSearch" icon="pi pi-trash" size="small" severity="danger" variant="text" :aria-label="t('ev.deleteSaved')" @click="deleteSavedSearch" />
      </div>
    </section>

    <div class="flex min-h-6 flex-wrap items-center justify-between gap-3 text-sm text-(--app-muted)">
      <span class="num">{{ t('ev.count', { count: n(rows.length) + (cursor ? '+' : '') }) }}</span>
      <span class="flex items-center gap-3">
        <span>{{ live ? t('ev.live.on') : t('ev.live.off') }}</span>
        <button v-if="filtersActive" type="button" class="font-medium text-(--p-primary-color) hover:underline" @click="clearFilters">{{ t('ev.clear') }}</button>
      </span>
    </div>

    <div v-if="error" role="alert" class="flex flex-wrap items-center justify-between gap-3 rounded-lg border border-(--bad)/35 bg-(--bad)/10 px-4 py-3 text-sm text-(--bad)">
      <span>{{ error }}</span>
      <Button :label="t('common.retry')" size="small" severity="secondary" variant="text" @click="reload" />
    </div>

    <section class="panel overflow-hidden">
      <div v-if="loading && rows.length === 0" class="space-y-px p-1" aria-busy="true">
        <div v-for="i in 8" :key="i" class="h-11 animate-pulse bg-(--app-raised)/60" />
      </div>

      <EmptyState
        v-else-if="rows.length === 0"
        icon="pi-search"
        :title="t('ev.empty.title')"
        :body="filtersActive ? t('ev.empty.filtered') : t('ev.empty.fresh')"
      >
        <Button v-if="filtersActive" :label="t('ev.clear')" severity="secondary" variant="outlined" @click="clearFilters" />
      </EmptyState>

      <div v-else class="overflow-x-auto">
        <table class="w-full table-fixed border-collapse text-sm">
          <thead>
            <tr class="border-b border-(--app-border) bg-(--p-surface-50) text-xs text-(--app-muted) dark:bg-(--p-surface-800)">
              <th class="w-32 px-4 py-2.5 text-start font-semibold">{{ t('ev.col.time') }}</th>
              <th class="w-28 px-2 py-2.5 text-start font-semibold">{{ t('ev.col.severity') }}</th>
              <th class="hidden w-40 px-2 py-2.5 text-start font-semibold md:table-cell">{{ t('ev.col.host') }}</th>
              <th class="hidden w-32 px-2 py-2.5 text-start font-semibold xl:table-cell">{{ t('ev.col.app') }}</th>
              <th class="px-2 py-2.5 text-left font-semibold">{{ t('ev.col.message') }}</th>
            </tr>
          </thead>
          <tbody>
            <tr
              v-for="event in rows"
              :key="event.id"
              class="log-row cursor-pointer border-b border-(--app-border-soft) last:border-0"
              :style="{ '--c': `var(--sev-${severityKey(event.severity)})` }"
              tabindex="0"
              role="button"
              :aria-label="`${formatTime(event.received_at)} ${event.message.slice(0, 80)}`"
              @click="open(event)"
              @keydown.enter.prevent="open(event)"
              @keydown.space.prevent="open(event)"
            >
              <td class="px-4 py-2 align-top" dir="ltr">
                <span class="num mono block text-[0.8125rem]">{{ formatTime(event.received_at) }}</span>
                <span class="num mono block text-[0.6875rem] text-(--app-muted)">{{ formatDay(event.received_at) }}</span>
              </td>
              <td class="px-2 py-2 align-top"><SeverityBadge :severity="severityKey(event.severity)" /></td>
              <td class="mono hidden px-2 py-2 align-top text-[0.8125rem] md:table-cell">
                <span class="log-text block truncate">{{ event.hostname || event.device?.name || event.source_ip }}</span>
              </td>
              <td class="mono hidden px-2 py-2 align-top text-[0.8125rem] text-(--app-muted) xl:table-cell">
                <span class="log-text block truncate">{{ event.app_name || '—' }}</span>
              </td>
              <td class="mono px-2 py-2 align-top text-[0.8125rem]">
                <span class="log-text block line-clamp-2 break-words">{{ event.message }}</span>
              </td>
            </tr>
          </tbody>
        </table>
      </div>

      <div v-if="rows.length > 0" class="flex justify-center border-t border-(--app-border-soft) p-3">
        <Button v-if="cursor" :label="t('ev.loadMore')" icon="pi pi-angle-down" severity="secondary" variant="text" :loading="loadingMore" @click="loadMore" />
        <span v-else class="py-1.5 text-sm text-(--app-muted)">{{ t('ev.end') }}</span>
      </div>
    </section>

    <Drawer v-model:visible="drawerOpen" :position="dir === 'rtl' ? 'left' : 'right'" :header="t('ev.detail.title')" :style="{ width: 'min(100vw, 40rem)' }">
      <div v-if="shown" class="space-y-6">
        <div class="flex flex-wrap items-center gap-3">
          <SeverityBadge :severity="severityKey(shown.severity)" />
          <span class="num mono text-sm" dir="ltr">{{ formatDateTime(shown.received_at) }}</span>
          <span class="text-sm text-(--app-muted)">{{ ago(shown.received_at) }}</span>
        </div>

        <section v-if="shown.explanation" class="rounded-xl border border-(--p-primary-color)/25 bg-(--p-primary-color)/5 p-4">
          <h3 class="mb-2 text-sm font-bold">{{ t('ev.explain.title') }}</h3>
          <p class="font-semibold leading-relaxed">{{ shown.explanation.summary }}</p>
          <p class="mt-2 text-sm leading-relaxed text-(--app-muted)">{{ shown.explanation.meaning }}</p>
          <div v-if="shown.explanation.action" class="mt-3 border-t border-(--app-border-soft) pt-3">
            <p class="text-xs font-semibold text-(--app-muted)">{{ t('ev.explain.action') }}</p>
            <p class="mt-1 text-sm leading-relaxed">{{ shown.explanation.action }}</p>
          </div>
          <p v-if="!shown.explanation.matched" class="mt-3 text-xs text-(--app-muted)">{{ t('ev.explain.notMatched') }}</p>
        </section>

        <section v-if="shown.vendor_data && Object.keys(shown.vendor_data).length > 0">
          <h3 class="mb-3 text-sm font-bold">{{ t('ev.fortigate.title') }}</h3>
          <dl class="grid grid-cols-1 gap-x-6 gap-y-3 sm:grid-cols-2">
            <div v-for="(value, key) in shown.vendor_data" :key="key" class="min-w-0">
              <dt class="text-xs uppercase text-(--app-muted)">{{ String(key).replaceAll('_', ' ') }}</dt>
              <dd class="mono break-all text-sm font-medium">{{ value }}</dd>
            </div>
          </dl>
        </section>

        <section>
          <div class="mb-1.5 flex items-center justify-between">
            <h3 class="text-sm font-bold">{{ t('ev.f.message') }}</h3>
            <Button
              :label="copied === 'message' ? t('common.copied') : t('common.copy')"
              :icon="copied === 'message' ? 'pi pi-check' : 'pi pi-copy'"
              size="small"
              severity="secondary"
              variant="text"
              @click="copy('message', shown.message)"
            />
          </div>
          <pre class="mono log-text max-h-64 overflow-auto whitespace-pre-wrap break-words rounded-lg border border-(--app-border) bg-(--app-bg) p-3 text-[0.8125rem] leading-relaxed">{{ shown.message }}</pre>
        </section>

        <dl class="grid grid-cols-1 gap-x-6 gap-y-3 sm:grid-cols-2">
          <div v-for="field in fields" :key="field.key" class="min-w-0">
            <dt class="text-xs text-(--app-muted)">{{ t(field.key) }}</dt>
            <dd class="truncate font-medium" :class="field.plain ? '' : 'mono ltr-text text-[0.8125rem]'">{{ field.value }}</dd>
          </div>
        </dl>

        <section>
          <div class="mb-1.5 flex items-center justify-between">
            <h3 class="text-sm font-bold">{{ t('ev.f.raw') }}</h3>
            <Button
              v-if="detail?.raw"
              :label="copied === 'raw' ? t('common.copied') : t('common.copy')"
              :icon="copied === 'raw' ? 'pi pi-check' : 'pi pi-copy'"
              size="small"
              severity="secondary"
              variant="text"
              @click="copy('raw', detail.raw ?? '')"
            />
          </div>
          <p v-if="detailLoading" class="text-sm text-(--app-muted)">{{ t('ev.detail.loadingRaw') }}</p>
          <pre v-else-if="detail?.raw" class="mono log-text max-h-72 overflow-auto whitespace-pre-wrap break-all rounded-lg border border-(--app-border) bg-(--app-bg) p-3 text-xs leading-relaxed text-(--app-muted)">{{ detail.raw }}</pre>
        </section>
      </div>
    </Drawer>
  </div>
</template>

<style scoped>
.custom-date {
  height: 2.5rem;
  border: 1px solid var(--app-border);
  border-radius: var(--p-border-radius-md);
  background: var(--app-panel);
  padding: 0 0.7rem;
  color: var(--p-text-color);
  font-size: 0.875rem;
}
.custom-date:focus {
  outline: none;
  border-color: var(--p-primary-color);
}
</style>
