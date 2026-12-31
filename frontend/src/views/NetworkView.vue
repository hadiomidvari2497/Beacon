<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import Button from 'primevue/button'
import Select from 'primevue/select'
import ActivityFeed from '@/components/ActivityFeed.vue'
import EmptyState from '@/components/EmptyState.vue'
import PageHeader from '@/components/PageHeader.vue'
import { apiRequest } from '@/composables/useAuth'
import { formatDateTime } from '@/composables/useFormat'
import { useLocale } from '@/composables/useLocale'
import type { MessageKey } from '@/i18n/messages'

interface Analytics {
  hours: number
  summary: { total_events: number; rdp_connections: number; rdp_failed: number; ssh_connections: number; ssh_failed: number; failed_logons: number; hosts: number; activity_events: number }
  rdp: { host: string | null; source_ip: string | null; user: string | null; connections: number; failed: number; last_at: string }[]
  ssh: { host: string | null; source_ip: string | null; user: string | null; connections: number; failed: number; last_at: string }[]
  failed_logons: { host: string | null; source_ip: string | null; user: string | null; kind: string; attempts: number; last_at: string }[]
  talkers: { host: string | null; direction: 'in' | 'out'; peer_ip: string | null; port: number | null; connections: number; last_at: string }[]
}

const { t, n } = useLocale()
const hours = ref(24)
const data = ref<Analytics | null>(null)
const loading = ref(true)
const error = ref('')
let timer: ReturnType<typeof setInterval> | undefined

const rangeOptions = computed(() =>
  [1, 24, 168, 720].map((value) => ({ label: t(`net.range.${value}` as MessageKey), value })),
)

async function load() {
  loading.value = true
  try {
    data.value = (await apiRequest<{ data: Analytics }>(`/api/analytics/network?hours=${hours.value}`)).data
    error.value = ''
  } catch (cause) {
    error.value = cause instanceof Error && cause.message ? cause.message : t('net.error')
  } finally {
    loading.value = false
  }
}

watch(hours, load)
onMounted(() => {
  void load()
  timer = setInterval(load, 30_000)
})
onBeforeUnmount(() => clearInterval(timer))

const local = computed(() => t('net.local'))

// Explains an empty page instead of leaving the person to guess why.
const hint = computed<MessageKey | null>(() => {
  const d = data.value
  if (!d) return null
  if (d.summary.total_events === 0) return 'net.hint.noEvents'
  if (d.summary.activity_events === 0) return 'net.hint.noActivity'
  if (d.rdp.length === 0 && d.ssh.length === 0 && d.failed_logons.length === 0) return 'net.hint.noConnections'
  return null
})
</script>

<template>
  <div class="flex flex-col gap-5">
    <PageHeader :title="t('net.title')" :subtitle="t('net.subtitle')">
      <Select v-model="hours" :options="rangeOptions" option-label="label" option-value="value" :aria-label="t('net.range')" class="w-44" />
      <Button icon="pi pi-refresh" :aria-label="t('common.refresh')" severity="secondary" variant="outlined" :loading="loading" @click="load" />
    </PageHeader>

    <div v-if="error" role="alert" class="flex flex-wrap items-center justify-between gap-3 rounded-lg border border-(--bad)/35 bg-(--bad)/10 px-4 py-3 text-sm text-(--bad)">
      <span>{{ error }}</span>
      <Button :label="t('common.retry')" size="small" severity="secondary" variant="text" @click="load" />
    </div>

    <div v-if="loading && !data" class="panel h-64 animate-pulse" aria-busy="true" />

    <template v-else-if="data">
      <section class="panel grid grid-cols-2 lg:grid-cols-5">
        <div class="stat">
          <p class="stat-value"><span class="num">{{ n(data.summary.rdp_connections) }}</span></p>
          <p class="stat-label">{{ t('net.kpi.rdp') }}</p>
          <p class="stat-hint">{{ t('net.kpi.rdp.hint') }}</p>
        </div>
        <div class="stat">
          <p class="stat-value"><span class="num">{{ n(data.summary.ssh_connections) }}</span></p>
          <p class="stat-label">{{ t('net.kpi.ssh') }}</p>
          <p class="stat-hint">{{ t('net.kpi.ssh.hint') }}</p>
        </div>
        <div class="stat">
          <p class="stat-value" :class="{ 'text-(--sev-warning)': data.summary.rdp_failed > 0 }"><span class="num">{{ n(data.summary.rdp_failed) }}</span></p>
          <p class="stat-label">{{ t('net.kpi.rdpFailed') }}</p>
          <p class="stat-hint">{{ t('net.kpi.rdpFailed.hint') }}</p>
        </div>
        <div class="stat">
          <p class="stat-value" :class="{ 'text-(--sev-warning)': data.summary.failed_logons > 0 }"><span class="num">{{ n(data.summary.failed_logons) }}</span></p>
          <p class="stat-label">{{ t('net.kpi.failed') }}</p>
          <p class="stat-hint">{{ t('net.kpi.failed.hint') }}</p>
        </div>
        <div class="stat">
          <p class="stat-value"><span class="num">{{ n(data.summary.hosts) }}</span></p>
          <p class="stat-label">{{ t('net.kpi.hosts') }}</p>
          <p class="stat-hint">{{ t('net.kpi.hosts.hint') }}</p>
        </div>
      </section>

      <p v-if="hint" role="status" class="flex items-start gap-2 rounded-lg border border-(--sev-warning)/35 bg-(--sev-warning)/10 px-4 py-3 text-sm">
        <i class="pi pi-info-circle mt-0.5 text-(--sev-warning)" aria-hidden="true" />
        <span>{{ t(hint) }}</span>
      </p>

      <ActivityFeed :hours="hours" />

      <section class="panel overflow-hidden">
        <div class="px-5 pb-3 pt-5">
          <h2 class="font-bold">{{ t('net.rdp.title') }}</h2>
          <p class="mt-0.5 text-sm text-(--app-muted)">{{ t('net.rdp.note') }}</p>
        </div>
        <EmptyState v-if="data.rdp.length === 0" icon="pi-desktop" :title="t('net.rdp.empty')" />
        <div v-else class="overflow-x-auto">
          <table class="w-full text-start text-sm">
            <thead class="text-(--app-muted)">
              <tr>
                <th class="px-5 py-2 text-start font-medium">{{ t('net.col.source') }}</th>
                <th class="px-3 py-2 text-start font-medium">{{ t('net.col.host') }}</th>
                <th class="px-3 py-2 text-start font-medium">{{ t('net.col.user') }}</th>
                <th class="px-3 py-2 text-start font-medium">{{ t('net.col.connections') }}</th>
                <th class="px-3 py-2 text-start font-medium">{{ t('net.col.failed') }}</th>
                <th class="px-5 py-2 text-start font-medium">{{ t('net.col.last') }}</th>
              </tr>
            </thead>
            <tbody class="hairlines">
              <tr v-for="(row, i) in data.rdp" :key="i">
                <td class="mono px-5 py-2.5" dir="ltr">{{ row.source_ip || local }}</td>
                <td class="mono px-3 py-2.5" dir="ltr">{{ row.host || '—' }}</td>
                <td class="px-3 py-2.5">{{ row.user || '—' }}</td>
                <td class="num px-3 py-2.5 font-semibold">{{ n(row.connections) }}</td>
                <td class="num px-3 py-2.5" :class="{ 'text-(--sev-warning)': row.failed > 0 }">{{ n(row.failed) }}</td>
                <td class="num px-5 py-2.5 text-(--app-muted)">{{ formatDateTime(row.last_at) }}</td>
              </tr>
            </tbody>
          </table>
        </div>
      </section>

      <section class="panel overflow-hidden">
        <div class="px-5 pb-3 pt-5">
          <h2 class="font-bold">{{ t('net.ssh.title') }}</h2>
          <p class="mt-0.5 text-sm text-(--app-muted)">{{ t('net.ssh.note') }}</p>
        </div>
        <EmptyState v-if="data.ssh.length === 0" icon="pi-server" :title="t('net.ssh.empty')" />
        <div v-else class="overflow-x-auto">
          <table class="w-full text-start text-sm">
            <thead class="text-(--app-muted)">
              <tr>
                <th class="px-5 py-2 text-start font-medium">{{ t('net.col.source') }}</th>
                <th class="px-3 py-2 text-start font-medium">{{ t('net.col.host') }}</th>
                <th class="px-3 py-2 text-start font-medium">{{ t('net.col.user') }}</th>
                <th class="px-3 py-2 text-start font-medium">{{ t('net.col.connections') }}</th>
                <th class="px-3 py-2 text-start font-medium">{{ t('net.col.failed') }}</th>
                <th class="px-5 py-2 text-start font-medium">{{ t('net.col.last') }}</th>
              </tr>
            </thead>
            <tbody class="hairlines">
              <tr v-for="(row, i) in data.ssh" :key="i">
                <td class="mono px-5 py-2.5" dir="ltr">{{ row.source_ip || local }}</td>
                <td class="mono px-3 py-2.5" dir="ltr">{{ row.host || '—' }}</td>
                <td class="px-3 py-2.5">{{ row.user || '—' }}</td>
                <td class="num px-3 py-2.5 font-semibold">{{ n(row.connections) }}</td>
                <td class="num px-3 py-2.5" :class="{ 'text-(--sev-warning)': row.failed > 0 }">{{ n(row.failed) }}</td>
                <td class="num px-5 py-2.5 text-(--app-muted)">{{ formatDateTime(row.last_at) }}</td>
              </tr>
            </tbody>
          </table>
        </div>
      </section>

      <section class="panel overflow-hidden">
        <div class="px-5 pb-3 pt-5">
          <h2 class="font-bold">{{ t('net.failed.title') }}</h2>
        </div>
        <EmptyState v-if="data.failed_logons.length === 0" icon="pi-check-circle" :title="t('net.failed.empty')" />
        <div v-else class="overflow-x-auto">
          <table class="w-full text-sm">
            <thead class="text-(--app-muted)">
              <tr>
                <th class="px-5 py-2 text-start font-medium">{{ t('net.col.user') }}</th>
                <th class="px-3 py-2 text-start font-medium">{{ t('net.col.kind') }}</th>
                <th class="px-3 py-2 text-start font-medium">{{ t('net.col.host') }}</th>
                <th class="px-3 py-2 text-start font-medium">{{ t('net.col.source') }}</th>
                <th class="px-3 py-2 text-start font-medium">{{ t('net.col.attempts') }}</th>
                <th class="px-5 py-2 text-start font-medium">{{ t('net.col.last') }}</th>
              </tr>
            </thead>
            <tbody class="hairlines">
              <tr v-for="(row, i) in data.failed_logons" :key="i">
                <td class="px-5 py-2.5">{{ row.user || '—' }}</td>
                <td class="px-3 py-2.5">{{ t(`net.kind.${row.kind}` as MessageKey) }}</td>
                <td class="mono px-3 py-2.5" dir="ltr">{{ row.host || '—' }}</td>
                <td class="mono px-3 py-2.5" dir="ltr">{{ row.source_ip || local }}</td>
                <td class="num px-3 py-2.5 font-semibold text-(--sev-warning)">{{ n(row.attempts) }}</td>
                <td class="num px-5 py-2.5 text-(--app-muted)">{{ formatDateTime(row.last_at) }}</td>
              </tr>
            </tbody>
          </table>
        </div>
      </section>

      <section class="panel overflow-hidden">
        <div class="px-5 pb-3 pt-5">
          <h2 class="font-bold">{{ t('net.talkers.title') }}</h2>
          <p class="mt-0.5 text-sm text-(--app-muted)">{{ t('net.talkers.note') }}</p>
        </div>
        <EmptyState v-if="data.talkers.length === 0" icon="pi-sitemap" :title="t('net.talkers.empty')" />
        <div v-else class="overflow-x-auto">
          <table class="w-full text-sm">
            <thead class="text-(--app-muted)">
              <tr>
                <th class="px-5 py-2 text-start font-medium">{{ t('net.col.host') }}</th>
                <th class="px-3 py-2 text-start font-medium">{{ t('net.col.direction') }}</th>
                <th class="px-3 py-2 text-start font-medium">{{ t('net.col.peer') }}</th>
                <th class="px-3 py-2 text-start font-medium">{{ t('net.col.port') }}</th>
                <th class="px-3 py-2 text-start font-medium">{{ t('net.col.connections') }}</th>
                <th class="px-5 py-2 text-start font-medium">{{ t('net.col.last') }}</th>
              </tr>
            </thead>
            <tbody class="hairlines">
              <tr v-for="(row, i) in data.talkers" :key="i">
                <td class="mono px-5 py-2.5" dir="ltr">{{ row.host || '—' }}</td>
                <td class="px-3 py-2.5">{{ t(row.direction === 'in' ? 'net.dir.in' : 'net.dir.out') }}</td>
                <td class="mono px-3 py-2.5" dir="ltr">{{ row.peer_ip || '—' }}</td>
                <td class="num mono px-3 py-2.5" dir="ltr">{{ row.port ?? '—' }}</td>
                <td class="num px-3 py-2.5 font-semibold">{{ n(row.connections) }}</td>
                <td class="num px-5 py-2.5 text-(--app-muted)">{{ formatDateTime(row.last_at) }}</td>
              </tr>
            </tbody>
          </table>
        </div>
      </section>
    </template>
  </div>
</template>
