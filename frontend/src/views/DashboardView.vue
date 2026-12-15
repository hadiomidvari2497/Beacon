<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref } from 'vue'
import { RouterLink } from 'vue-router'
import Button from 'primevue/button'
import ActivityBars from '@/components/ActivityBars.vue'
import EmptyState from '@/components/EmptyState.vue'
import PageHeader from '@/components/PageHeader.vue'
import SeverityBadge from '@/components/SeverityBadge.vue'
import SeverityBar from '@/components/SeverityBar.vue'
import StatusTag from '@/components/StatusTag.vue'
import { apiRequest, hasRole } from '@/composables/useAuth'
import { formatTime } from '@/composables/useFormat'
import { useIngestStatus } from '@/composables/useIngestStatus'
import { useLocale } from '@/composables/useLocale'
import { fetchAllDevices } from '@/lib/devices'
import { SEVERITY_ORDER, severityKey, type Bucket, type DeviceRow, type EventRow, type Severity } from '@/types'

const BUCKETS = 36
const SAMPLE = 200

const { t, n, ago, duration } = useLocale()
const { status, available } = useIngestStatus()

const events = ref<EventRow[]>([])
const devices = ref<DeviceRow[]>([])
const loading = ref(true)
const error = ref('')
const updatedAt = ref<Date | null>(null)
const canManage = computed(() => hasRole('admin', 'operator'))
let timer: ReturnType<typeof setInterval> | undefined

async function load() {
  try {
    const [eventResponse, deviceRows] = await Promise.all([
      apiRequest<{ data: EventRow[] }>(`/api/events?per_page=${SAMPLE}`),
      canManage.value ? fetchAllDevices() : Promise.resolve([] as DeviceRow[]),
    ])
    events.value = eventResponse.data
    devices.value = deviceRows
    updatedAt.value = new Date()
    error.value = ''
  } catch (cause) {
    error.value = cause instanceof Error && cause.message ? cause.message : t('dash.error')
  } finally {
    loading.value = false
  }
}

const online = computed(() => devices.value.filter((d) => d.status === 'online').length)
const attention = computed(() =>
  devices.value
    .filter((d) => d.status === 'offline' || d.status === 'pending')
    .sort((a, b) => (a.status === b.status ? 0 : a.status === 'offline' ? -1 : 1))
    .slice(0, 6),
)
const dropped = computed(() =>
  Object.entries(status.value?.counters ?? {})
    .filter(([name]) => name.startsWith('dropped'))
    .reduce((sum, [, value]) => sum + value, 0),
)
const important = computed(() => events.value.filter((e) => (e.severity ?? 6) <= 4).slice(0, 8))

const severityCounts = computed(() => {
  const counts = Object.fromEntries(SEVERITY_ORDER.map((key) => [key, 0])) as Record<Severity, number>
  for (const event of events.value) counts[severityKey(event.severity)] += 1
  return counts
})

const timeline = computed(() => {
  const times = events.value.map((e) => new Date(e.received_at).getTime()).filter((v) => !Number.isNaN(v))
  if (times.length === 0) return { buckets: [] as Bucket[], width: 0 }
  const min = Math.min(...times)
  const max = Math.max(...times)
  const width = Math.max(1000, Math.ceil((max - min + 1) / BUCKETS))
  const buckets: Bucket[] = Array.from({ length: BUCKETS }, (_, i) => ({
    start: min + i * width,
    counts: Object.fromEntries(SEVERITY_ORDER.map((key) => [key, 0])) as Record<Severity, number>,
  }))
  for (const event of events.value) {
    const at = new Date(event.received_at).getTime()
    const index = Math.min(BUCKETS - 1, Math.floor((at - min) / width))
    buckets[index]!.counts[severityKey(event.severity)] += 1
  }
  return { buckets, width }
})

const isEmpty = computed(() => !loading.value && !error.value && events.value.length === 0 && devices.value.length === 0)

onMounted(() => {
  void load()
  timer = setInterval(load, 30_000)
})
onBeforeUnmount(() => clearInterval(timer))
</script>

<template>
  <div class="space-y-7">
    <PageHeader :title="t('dash.title')" :subtitle="t('dash.subtitle')">
      <span v-if="updatedAt" class="num text-sm text-(--app-muted)">{{ t('dash.updated', { time: formatTime(updatedAt) }) }}</span>
      <Button icon="pi pi-refresh" :aria-label="t('common.refresh')" severity="secondary" variant="outlined" :loading="loading" @click="load" />
    </PageHeader>

    <div v-if="error" role="alert" class="flex flex-wrap items-center justify-between gap-3 rounded-lg border border-(--bad)/35 bg-(--bad)/10 px-4 py-3 text-sm text-(--bad)">
      <span>{{ error }}</span>
      <Button :label="t('common.retry')" size="small" severity="secondary" variant="text" @click="load" />
    </div>

    <div v-if="loading && !updatedAt" class="panel h-64 animate-pulse" aria-busy="true" />

    <section v-else-if="isEmpty" class="panel">
      <EmptyState icon="pi-wave-pulse" :title="t('dash.empty.title')" :body="t('dash.empty.body')">
        <RouterLink v-if="canManage" to="/devices">
          <Button :label="t('dash.empty.cta')" icon="pi pi-plus" />
        </RouterLink>
      </EmptyState>
    </section>

    <template v-else-if="!error || updatedAt">
      <!-- One strip, not four cards: these are four readings of the same pipeline. -->
      <section v-if="canManage" class="panel grid grid-cols-2 lg:grid-cols-4">
        <div class="stat">
          <p class="stat-value"><span class="num">{{ n(online) }}</span></p>
          <p class="stat-label">{{ t('dash.devices') }}</p>
          <p class="stat-hint">{{ t('dash.devices.of', { total: n(devices.length) }) }}</p>
        </div>
        <div class="stat">
          <p class="stat-value"><span class="num">{{ available && status ? n(status.counters.stored ?? 0) : '—' }}</span></p>
          <p class="stat-label">{{ t('dash.stored') }}</p>
          <p class="stat-hint">{{ t('dash.stored.hint') }}</p>
        </div>
        <div class="stat">
          <p class="stat-value"><span class="num">{{ available && status ? n(status.queue_length) : '—' }}</span></p>
          <p class="stat-label">{{ t('dash.queue') }}</p>
          <p class="stat-hint">{{ t('dash.queue.hint') }}</p>
        </div>
        <div class="stat">
          <p class="stat-value" :class="{ 'text-(--sev-warning)': dropped > 0 }"><span class="num">{{ available && status ? n(dropped) : '—' }}</span></p>
          <p class="stat-label">{{ t('dash.dropped') }}</p>
          <p class="stat-hint">{{ t('dash.dropped.hint') }}</p>
        </div>
      </section>
      <p v-else class="text-sm text-(--app-muted)">{{ t('dash.viewerNote') }}</p>

      <section v-if="canManage" class="panel p-5">
        <div class="mb-4 flex flex-wrap items-center justify-between gap-2">
          <h2 class="font-bold">{{ t('dash.ingest.title') }}</h2>
          <span class="text-xs text-(--app-muted)">{{ t('dash.ingest.note') }}</span>
        </div>
        <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
          <div>
            <p class="text-sm text-(--app-muted)">{{ t('dash.ingest.receiver') }}</p>
            <p class="mt-1 font-semibold" :class="status?.receiver.alive ? 'text-(--ok)' : 'text-(--bad)'">
              {{ status?.receiver.alive ? t('live.up') : t('live.stopped') }}
            </p>
            <p class="mt-1 text-xs text-(--app-muted)">{{ status?.receiver.last_seen_at ? ago(status.receiver.last_seen_at) : t('common.never') }}</p>
          </div>
          <div>
            <p class="text-sm text-(--app-muted)">{{ t('dash.ingest.worker') }}</p>
            <p class="mt-1 font-semibold" :class="status?.worker.alive ? 'text-(--ok)' : 'text-(--bad)'">
              {{ status?.worker.alive ? t('live.up') : t('live.stopped') }}
            </p>
            <p class="mt-1 text-xs text-(--app-muted)">{{ status?.worker.last_seen_at ? ago(status.worker.last_seen_at) : t('common.never') }}</p>
          </div>
          <div>
            <p class="text-sm text-(--app-muted)">{{ t('dash.ingest.udp') }}</p>
            <p class="num mt-1 text-xl font-semibold">{{ n(status?.counters.received_udp ?? 0) }}</p>
            <p class="mt-1 text-xs text-(--app-muted)">{{ t('dash.ingest.received') }}</p>
          </div>
          <div>
            <p class="text-sm text-(--app-muted)">{{ t('dash.ingest.tcp') }}</p>
            <p class="num mt-1 text-xl font-semibold">{{ n(status?.counters.received_tcp ?? 0) }}</p>
            <p class="mt-1 text-xs text-(--app-muted)">{{ t('dash.ingest.received') }}</p>
          </div>
        </div>
        <div class="mt-4 flex flex-wrap gap-x-6 gap-y-2 border-t border-(--app-border) pt-3 text-sm">
          <span>{{ t('dash.ingest.unknown') }}: <strong class="num">{{ n(status?.counters.dropped_unknown_source ?? 0) }}</strong></span>
          <span>{{ t('dash.ingest.queueError') }}: <strong class="num">{{ n(status?.counters.dropped_queue_error ?? 0) }}</strong></span>
          <span>{{ t('dash.ingest.backpressure') }}: <strong class="num">{{ n(status?.counters.dropped_backpressure ?? 0) }}</strong></span>
        </div>
      </section>

      <div class="grid gap-5 lg:grid-cols-3">
        <section class="panel p-5 lg:col-span-2">
          <h2 class="font-bold">{{ t('dash.activity.title') }}</h2>
          <p class="mb-5 mt-0.5 text-sm text-(--app-muted)">
            {{ t('dash.activity.note', { count: n(events.length), span: duration(timeline.width) }) }}
          </p>
          <ActivityBars v-if="timeline.buckets.length" :buckets="timeline.buckets" />
        </section>

        <section class="panel p-5">
          <h2 class="font-bold">{{ t('dash.sev.title') }}</h2>
          <p class="mb-5 mt-0.5 text-sm text-(--app-muted)">{{ t('dash.sev.note', { count: n(events.length) }) }}</p>
          <SeverityBar :counts="severityCounts" />
        </section>
      </div>

      <div class="grid gap-5 lg:grid-cols-3">
        <section v-if="canManage" class="panel p-5">
          <div class="mb-3 flex items-center justify-between">
            <h2 class="font-bold">{{ t('dash.attention.title') }}</h2>
            <RouterLink to="/devices" class="text-sm font-medium text-(--p-primary-color) hover:underline">{{ t('dash.attention.all') }}</RouterLink>
          </div>
          <p v-if="attention.length === 0" class="flex items-center gap-2 py-4 text-(--app-muted)">
            <i class="pi pi-check-circle text-(--ok)" aria-hidden="true" />{{ t('dash.attention.empty') }}
          </p>
          <ul v-else class="hairlines">
            <li v-for="device in attention" :key="device.id" class="flex items-center justify-between gap-3 py-3">
              <div class="min-w-0">
                <p class="truncate font-semibold">{{ device.name }}</p>
                <p class="text-xs text-(--app-muted)">
                  {{ device.last_seen_at ? t('dash.attention.seen', { when: ago(device.last_seen_at) }) : t('common.never') }}
                </p>
              </div>
              <StatusTag :status="device.status" />
            </li>
          </ul>
        </section>

        <section class="panel overflow-hidden" :class="canManage ? 'lg:col-span-2' : 'lg:col-span-3'">
          <div class="flex items-center justify-between px-5 pb-3 pt-5">
            <h2 class="font-bold">{{ t('dash.recent.title') }}</h2>
            <RouterLink to="/events" class="text-sm font-medium text-(--p-primary-color) hover:underline">{{ t('dash.recent.all') }}</RouterLink>
          </div>
          <p v-if="important.length === 0" class="px-5 pb-6 text-(--app-muted)">{{ t('dash.recent.empty') }}</p>
          <ul v-else class="hairlines">
            <li v-for="event in important" :key="event.id" class="log-row flex items-start gap-4 py-2.5 ps-5 pe-5" :style="{ '--c': `var(--sev-${severityKey(event.severity)})` }">
              <span class="num mono w-16 shrink-0 pt-0.5 text-xs text-(--app-muted)" dir="ltr">{{ formatTime(event.received_at) }}</span>
              <SeverityBadge :severity="severityKey(event.severity)" class="mt-0.5 shrink-0" />
              <div class="min-w-0 flex-1">
                <p class="mono log-text truncate text-[0.8125rem]">{{ event.message }}</p>
                <p class="mono log-text text-xs text-(--app-muted)">{{ event.hostname || event.device?.name || event.source_ip }}</p>
              </div>
            </li>
          </ul>
        </section>
      </div>
    </template>
  </div>
</template>

<style scoped>
.stat {
  padding: 1.25rem 1.5rem;
  border-inline-start: 1px solid var(--app-border);
}
.stat:nth-child(odd) { border-inline-start: 0; }
.stat:nth-child(n + 3) { border-top: 1px solid var(--app-border); }
@media (min-width: 1024px) {
  .stat { border-inline-start: 1px solid var(--app-border); border-top: 0 !important; }
  .stat:first-child { border-inline-start: 0; }
}
.stat-value { font-size: 1.6rem; font-weight: 800; line-height: 1.2; letter-spacing: -0.02em; }
@media (min-width: 640px) { .stat-value { font-size: 2rem; } }
.stat-label { margin-top: 0.15rem; font-weight: 600; }
.stat-hint { font-size: 0.8125rem; color: var(--app-muted); }
</style>
