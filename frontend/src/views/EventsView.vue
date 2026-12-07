<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import Button from 'primevue/button'
import Column from 'primevue/column'
import DataTable from 'primevue/datatable'
import Dialog from 'primevue/dialog'
import InputText from 'primevue/inputtext'
import Select from 'primevue/select'
import { apiRequest } from '@/composables/useAuth'
import { useLocale } from '@/composables/useLocale'

interface DeviceOption { uuid: string; name: string; ip_address: string | null }
interface EventRow {
  id: number
  received_at: string
  occurred_at: string | null
  source_ip: string
  hostname: string | null
  facility: number | null
  severity: number | null
  severity_label: string | null
  app_name: string | null
  protocol: string | null
  message: string
  device: { uuid: string; name: string } | null
  raw?: string
  format?: string | null
}
interface EventResponse { data: EventRow[]; meta: { next_cursor: string | null; prev_cursor: string | null } }
interface DeviceResponse { data: { data: Array<{ uuid: string; name: string; ip_address: string | null }> } }

const { t, n, locale } = useLocale()
const events = ref<EventRow[]>([])
const devices = ref<DeviceOption[]>([])
const loading = ref(false)
const loadingMore = ref(false)
const pageError = ref('')
const nextCursor = ref<string | null>(null)
const query = ref('')
const selectedDevice = ref<string | null>(null)
const severityMax = ref<number | null>(null)
const fromDate = ref('')
const toDate = ref('')
const selectedEvent = ref<EventRow | null>(null)
const detailVisible = ref(false)
const detailLoading = ref(false)

const severityOptions = computed(() => [
  { label: t('events.severity'), value: null },
  { label: t('events.critical'), value: 2 },
  { label: t('events.errorLevel'), value: 3 },
  { label: t('events.warning'), value: 4 },
  { label: t('events.notice'), value: 5 },
  { label: t('events.info'), value: 6 },
])
const deviceOptions = computed(() => [
  { label: t('events.device'), value: null },
  ...devices.value.map((device) => ({ label: device.name + (device.ip_address ? ' · ' + device.ip_address : ''), value: device.uuid })),
])

function severityKey(value: number | null): string {
  if (value === null) return 'debug'
  if (value <= 2) return 'critical'
  if (value === 3) return 'error'
  if (value === 4) return 'warning'
  if (value === 5) return 'notice'
  if (value === 6) return 'info'
  return 'debug'
}
function severityText(value: number | null): string {
  const key = severityKey(value)
  const labels: Record<string, string> = {
    critical: 'sev.critical', error: 'sev.error', warning: 'sev.warning',
    notice: 'sev.notice', info: 'sev.info', debug: 'sev.debug',
  }
  return t(labels[key] as never)
}
function formatDate(value: string | null): string {
  if (!value) return '—'
  return new Date(value).toLocaleString(locale.value === 'fa' ? 'fa-IR' : 'en-US')
}
function dateToIso(value: string, end = false): string | null {
  if (!value) return null
  const date = new Date(value)
  if (end) date.setSeconds(59, 999)
  return date.toISOString()
}
function buildParams(cursor?: string | null): string {
  const params = new URLSearchParams({ per_page: '50' })
  if (query.value.trim()) params.set('q', query.value.trim())
  if (selectedDevice.value) params.set('device', selectedDevice.value)
  if (severityMax.value !== null) params.set('severity_max', String(severityMax.value))
  const from = dateToIso(fromDate.value)
  const to = dateToIso(toDate.value, true)
  if (from) params.set('from', from)
  if (to) params.set('to', to)
  if (cursor) params.set('cursor', cursor)
  return params.toString()
}
async function loadDevices() {
  try {
    const response = await apiRequest<DeviceResponse>('/api/devices?per_page=100')
    devices.value = response.data.data
  } catch {
    // Device filtering remains optional if the device list cannot be loaded.
  }
}
async function loadEvents(append = false) {
  if (append ? loadingMore.value : loading.value) return
  if (append) loadingMore.value = true
  else {
    loading.value = true
    pageError.value = ''
  }
  try {
    const params = buildParams(append ? nextCursor.value : null)
    const response = await apiRequest<EventResponse>('/api/events?' + params)
    events.value = append ? [...events.value, ...response.data] : response.data
    nextCursor.value = response.meta.next_cursor
  } catch (error) {
    pageError.value = error instanceof Error ? error.message : t('events.error')
  } finally {
    loading.value = false
    loadingMore.value = false
  }
}
function applyFilters() {
  nextCursor.value = null
  void loadEvents()
}
function clearFilters() {
  query.value = ''
  selectedDevice.value = null
  severityMax.value = null
  fromDate.value = ''
  toDate.value = ''
  nextCursor.value = null
  void loadEvents()
}
async function openDetails(event: EventRow) {
  selectedEvent.value = event
  detailVisible.value = true
  detailLoading.value = true
  try {
    const response = await apiRequest<{ data: EventRow }>('/api/events/' + event.id)
    selectedEvent.value = response.data
  } catch {
    // The row still contains enough information to inspect the event.
  } finally {
    detailLoading.value = false
  }
}
onMounted(() => {
  void loadDevices()
  void loadEvents()
})
</script>

<template>
  <div class="space-y-5">
    <div class="flex flex-wrap items-end justify-between gap-3">
      <div>
        <h2 class="text-2xl font-bold">{{ t('events.title') }}</h2>
        <p class="mt-1 text-sm text-(--app-muted)">{{ t('events.subtitle') }}</p>
      </div>
      <Button :label="t('events.refresh')" icon="pi pi-refresh" severity="secondary" outlined :loading="loading" @click="applyFilters" />
    </div>

    <section class="panel space-y-3 p-4">
      <div class="grid gap-3 sm:grid-cols-2 xl:grid-cols-3">
        <InputText v-model="query" :placeholder="t('events.search')" class="w-full" @keydown.enter="applyFilters" />
        <Select v-model="selectedDevice" :options="deviceOptions" option-label="label" option-value="value" class="w-full" />
        <Select v-model="severityMax" :options="severityOptions" option-label="label" option-value="value" class="w-full" />
        <label class="space-y-1 text-xs text-(--app-muted)">
          <span>{{ t('events.from') }}</span>
          <input v-model="fromDate" type="datetime-local" class="w-full rounded-lg border border-(--app-border) bg-(--app-bg) px-3 py-2 text-sm text-(--p-text-color)" />
        </label>
        <label class="space-y-1 text-xs text-(--app-muted)">
          <span>{{ t('events.to') }}</span>
          <input v-model="toDate" type="datetime-local" class="w-full rounded-lg border border-(--app-border) bg-(--app-bg) px-3 py-2 text-sm text-(--p-text-color)" />
        </label>
        <div class="flex flex-wrap items-end gap-2">
          <Button :label="t('events.apply')" icon="pi pi-filter" @click="applyFilters" />
          <Button :label="t('events.clear')" severity="secondary" text @click="clearFilters" />
        </div>
      </div>
    </section>

    <div v-if="pageError" class="rounded-lg border border-red-500/30 bg-red-500/10 px-4 py-3 text-sm text-red-600 dark:text-red-300" role="alert">
      <div class="flex flex-wrap items-center justify-between gap-3">
        <span>{{ pageError }}</span>
        <Button :label="t('events.refresh')" icon="pi pi-refresh" severity="secondary" text size="small" @click="applyFilters" />
      </div>
    </div>

    <section class="panel overflow-hidden">
      <DataTable :value="events" :loading="loading" data-key="id" row-hover striped-rows scrollable table-style="min-width: 62rem" @row-click="({ data }) => openDetails(data)">
        <template #empty>{{ loading ? t('events.loading') : t('events.empty') }}</template>
        <Column field="received_at" :header="t('col.time')" style="width: 13rem">
          <template #body="{ data }"><span class="text-xs text-(--app-muted)">{{ formatDate(data.received_at) }}</span></template>
        </Column>
        <Column field="hostname" :header="t('col.source')" style="width: 12rem">
          <template #body="{ data }">
            <div class="ltr-text">
              <div class="mono text-sm">{{ data.hostname || data.source_ip }}</div>
              <div class="mono text-xs text-(--app-muted)">{{ data.source_ip }}</div>
            </div>
          </template>
        </Column>
        <Column field="device.name" :header="t('events.deviceLabel')" style="width: 11rem">
          <template #body="{ data }">{{ data.device?.name || '—' }}</template>
        </Column>
        <Column field="severity" :header="t('col.severity')" style="width: 8rem">
          <template #body="{ data }">
            <span class="rounded-md border px-2 py-1 text-xs font-semibold" :style="{ color: 'var(--sev-' + severityKey(data.severity) + ')', borderColor: 'color-mix(in srgb, var(--sev-' + severityKey(data.severity) + ') 35%, transparent)', background: 'color-mix(in srgb, var(--sev-' + severityKey(data.severity) + ') 12%, transparent)' }">{{ severityText(data.severity) }}</span>
          </template>
        </Column>
        <Column field="message" :header="t('col.message')">
          <template #body="{ data }"><span class="mono ltr-text block max-w-2xl truncate text-xs">{{ data.message }}</span></template>
        </Column>
        <Column :header="''" style="width: 3rem">
          <template #body><i class="pi pi-chevron-left text-(--app-muted)" /></template>
        </Column>
      </DataTable>
      <div v-if="!loading && events.length === 0 && !pageError" class="px-4 pb-4 text-center text-sm text-(--app-muted)">{{ t('events.empty') }}</div>
      <div v-if="nextCursor" class="flex justify-center border-t border-(--app-border) p-4">
        <Button :label="t('events.loadMore')" icon="pi pi-chevron-down" severity="secondary" outlined :loading="loadingMore" @click="loadEvents(true)" />
      </div>
      <div class="border-t border-(--app-border) px-4 py-2 text-xs text-(--app-muted)">{{ n(events.length) }} {{ locale === 'fa' ? 'رویداد بارگذاری‌شده' : 'events loaded' }}</div>
    </section>

    <Dialog v-model:visible="detailVisible" modal :header="t('events.details')" :style="{ width: 'min(94vw, 52rem)' }">
      <div v-if="selectedEvent" class="space-y-4">
        <div v-if="detailLoading" class="text-sm text-(--app-muted)">{{ t('events.loading') }}</div>
        <div class="grid gap-3 sm:grid-cols-2">
          <div><div class="text-xs text-(--app-muted)">{{ t('col.time') }}</div><div class="mt-1 text-sm">{{ formatDate(selectedEvent.received_at) }}</div></div>
          <div><div class="text-xs text-(--app-muted)">{{ t('events.deviceLabel') }}</div><div class="mt-1 text-sm">{{ selectedEvent.device?.name || '—' }}</div></div>
          <div><div class="text-xs text-(--app-muted)">{{ t('events.hostname') }}</div><div class="mono ltr-text mt-1 text-sm">{{ selectedEvent.hostname || '—' }}</div></div>
          <div><div class="text-xs text-(--app-muted)">{{ t('events.sourceIp') }}</div><div class="mono ltr-text mt-1 text-sm">{{ selectedEvent.source_ip }}</div></div>
          <div><div class="text-xs text-(--app-muted)">{{ t('events.protocol') }}</div><div class="mt-1 text-sm">{{ selectedEvent.protocol || '—' }}</div></div>
          <div><div class="text-xs text-(--app-muted)">{{ t('events.facility') }}</div><div class="mt-1 text-sm">{{ selectedEvent.facility ?? '—' }}</div></div>
        </div>
        <div>
          <div class="mb-1 text-xs text-(--app-muted)">{{ t('col.message') }}</div>
          <pre class="ltr-text mono max-h-48 overflow-auto whitespace-pre-wrap break-all rounded-lg bg-(--app-bg) p-3 text-xs">{{ selectedEvent.message }}</pre>
        </div>
        <div v-if="selectedEvent.raw">
          <div class="mb-1 text-xs text-(--app-muted)">{{ t('events.raw') }}</div>
          <pre class="ltr-text mono max-h-48 overflow-auto whitespace-pre-wrap break-all rounded-lg bg-(--app-bg) p-3 text-xs">{{ selectedEvent.raw }}</pre>
        </div>
      </div>
    </Dialog>
  </div>
</template>
