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
  summary: {
    total_events: number
    rdp_connections: number
    rdp_failed: number
    ssh_connections: number
    ssh_failed: number
    failed_logons: number
    hosts: number
    activity_events: number
  }
  rdp: { host: string | null; source_ip: string | null; user: string | null; connections: number; failed: number; last_at: string }[]
  ssh: { host: string | null; source_ip: string | null; user: string | null; connections: number; failed: number; last_at: string }[]
  failed_logons: { host: string | null; source_ip: string | null; user: string | null; kind: string; attempts: number; last_at: string }[]
  talkers: { host: string | null; direction: 'in' | 'out'; peer_ip: string | null; port: number | null; connections: number; last_at: string }[]
}

type TabId = 'rdp' | 'ssh' | 'failed' | 'talkers'

const { t, n } = useLocale()
const hours = ref(24)
const data = ref<Analytics | null>(null)
const loading = ref(true)
const error = ref('')
const tab = ref<TabId>('rdp')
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

const hint = computed<MessageKey | null>(() => {
  const d = data.value
  if (!d) return null
  if (d.summary.total_events === 0) return 'net.hint.noEvents'
  if (d.summary.activity_events === 0) return 'net.hint.noActivity'
  if (d.rdp.length === 0 && d.ssh.length === 0 && d.failed_logons.length === 0) return 'net.hint.noConnections'
  return null
})

const tabs = computed(() => {
  const d = data.value
  return [
    { id: 'rdp' as const, label: t('net.rdp.title'), icon: 'pi-desktop', count: d?.rdp.length ?? 0 },
    { id: 'ssh' as const, label: t('net.ssh.title'), icon: 'pi-server', count: d?.ssh.length ?? 0 },
    { id: 'failed' as const, label: t('net.failed.title'), icon: 'pi-exclamation-triangle', count: d?.failed_logons.length ?? 0, warn: true },
    { id: 'talkers' as const, label: t('net.talkers.title'), icon: 'pi-sitemap', count: d?.talkers.length ?? 0 },
  ]
})

const maxTalker = computed(() => {
  const list = data.value?.talkers ?? []
  return Math.max(1, ...list.map((r) => r.connections))
})

function failClass(count: number) {
  return count > 0 ? 'text-(--sev-warning)' : ''
}
</script>

<template>
  <div class="flex flex-col gap-5">
    <PageHeader :title="t('net.title')" :subtitle="t('net.subtitle')">
      <Select
        v-model="hours"
        :options="rangeOptions"
        option-label="label"
        option-value="value"
        :aria-label="t('net.range')"
        class="w-44"
      />
      <Button
        icon="pi pi-refresh"
        :aria-label="t('common.refresh')"
        severity="secondary"
        variant="outlined"
        :loading="loading"
        @click="load"
      />
    </PageHeader>

    <div
      v-if="error"
      role="alert"
      class="flex flex-wrap items-center justify-between gap-3 rounded-lg border border-(--bad)/35 bg-(--bad)/10 px-4 py-3 text-sm text-(--bad)"
    >
      <span>{{ error }}</span>
      <Button :label="t('common.retry')" size="small" severity="secondary" variant="text" @click="load" />
    </div>

    <div v-if="loading && !data" class="panel h-64 animate-pulse" aria-busy="true" />

    <template v-else-if="data">
      <!-- KPI strip -->
      <section class="grid grid-cols-2 gap-3 lg:grid-cols-5">
        <div class="kpi">
          <div class="kpi-icon" aria-hidden="true"><i class="pi pi-desktop" /></div>
          <div class="min-w-0">
            <p class="kpi-value num">{{ n(data.summary.rdp_connections) }}</p>
            <p class="kpi-label">{{ t('net.kpi.rdp') }}</p>
            <p class="kpi-hint">{{ t('net.kpi.rdp.hint') }}</p>
          </div>
        </div>

        <div class="kpi">
          <div class="kpi-icon" aria-hidden="true"><i class="pi pi-server" /></div>
          <div class="min-w-0">
            <p class="kpi-value num">{{ n(data.summary.ssh_connections) }}</p>
            <p class="kpi-label">{{ t('net.kpi.ssh') }}</p>
            <p class="kpi-hint">{{ t('net.kpi.ssh.hint') }}</p>
          </div>
        </div>

        <div class="kpi" :class="{ 'kpi--warn': data.summary.rdp_failed > 0 }">
          <div class="kpi-icon" aria-hidden="true"><i class="pi pi-times-circle" /></div>
          <div class="min-w-0">
            <p class="kpi-value num" :class="failClass(data.summary.rdp_failed)">{{ n(data.summary.rdp_failed) }}</p>
            <p class="kpi-label">{{ t('net.kpi.rdpFailed') }}</p>
            <p class="kpi-hint">{{ t('net.kpi.rdpFailed.hint') }}</p>
          </div>
        </div>

        <div class="kpi" :class="{ 'kpi--warn': data.summary.failed_logons > 0 }">
          <div class="kpi-icon" aria-hidden="true"><i class="pi pi-exclamation-triangle" /></div>
          <div class="min-w-0">
            <p class="kpi-value num" :class="failClass(data.summary.failed_logons)">{{ n(data.summary.failed_logons) }}</p>
            <p class="kpi-label">{{ t('net.kpi.failed') }}</p>
            <p class="kpi-hint">{{ t('net.kpi.failed.hint') }}</p>
          </div>
        </div>

        <div class="kpi col-span-2 lg:col-span-1">
          <div class="kpi-icon" aria-hidden="true"><i class="pi pi-box" /></div>
          <div class="min-w-0">
            <p class="kpi-value num">{{ n(data.summary.hosts) }}</p>
            <p class="kpi-label">{{ t('net.kpi.hosts') }}</p>
            <p class="kpi-hint">{{ t('net.kpi.hosts.hint') }}</p>
          </div>
        </div>
      </section>

      <p
        v-if="hint"
        role="status"
        class="flex items-start gap-2 rounded-lg border border-(--sev-warning)/35 bg-(--sev-warning)/10 px-4 py-3 text-sm"
      >
        <i class="pi pi-info-circle mt-0.5 shrink-0 text-(--sev-warning)" aria-hidden="true" />
        <span>{{ t(hint) }}</span>
      </p>

      <!-- Connections console -->
      <section class="panel overflow-hidden">
        <div class="border-b border-(--app-border) px-2 pt-2 sm:px-3">
          <div class="flex gap-1 overflow-x-auto pb-px" role="tablist" :aria-label="t('net.title')">
            <button
              v-for="item in tabs"
              :key="item.id"
              type="button"
              role="tab"
              class="tab"
              :class="{ 'tab--active': tab === item.id, 'tab--warn': item.warn && item.count > 0 }"
              :aria-selected="tab === item.id"
              @click="tab = item.id"
            >
              <i class="pi text-sm" :class="item.icon" aria-hidden="true" />
              <span class="truncate">{{ item.label }}</span>
              <span class="tab-count num" :class="{ 'tab-count--warn': item.warn && item.count > 0 }">{{ n(item.count) }}</span>
            </button>
          </div>
        </div>

        <!-- RDP -->
        <div v-show="tab === 'rdp'" role="tabpanel">
          <div class="px-5 pb-2 pt-4">
            <p class="text-sm text-(--app-muted)">{{ t('net.rdp.note') }}</p>
          </div>
          <EmptyState v-if="data.rdp.length === 0" icon="pi-desktop" :title="t('net.rdp.empty')" />
          <div v-else class="overflow-x-auto">
            <table class="w-full text-start text-sm">
              <thead class="text-(--app-muted)">
                <tr>
                  <th class="px-5 py-2.5 text-start font-medium">{{ t('net.col.source') }}</th>
                  <th class="px-3 py-2.5 text-start font-medium">{{ t('net.col.host') }}</th>
                  <th class="px-3 py-2.5 text-start font-medium">{{ t('net.col.user') }}</th>
                  <th class="px-3 py-2.5 text-start font-medium">{{ t('net.col.connections') }}</th>
                  <th class="px-3 py-2.5 text-start font-medium">{{ t('net.col.failed') }}</th>
                  <th class="px-5 py-2.5 text-start font-medium">{{ t('net.col.last') }}</th>
                </tr>
              </thead>
              <tbody class="hairlines">
                <tr v-for="(row, i) in data.rdp" :key="i" class="row">
                  <td class="mono px-5 py-2.5" dir="ltr">{{ row.source_ip || local }}</td>
                  <td class="mono px-3 py-2.5" dir="ltr">{{ row.host || '—' }}</td>
                  <td class="px-3 py-2.5">{{ row.user || '—' }}</td>
                  <td class="num px-3 py-2.5 font-semibold">{{ n(row.connections) }}</td>
                  <td class="px-3 py-2.5">
                    <span v-if="row.failed > 0" class="fail-badge num">{{ n(row.failed) }}</span>
                    <span v-else class="num text-(--app-muted)">0</span>
                  </td>
                  <td class="num px-5 py-2.5 text-(--app-muted)">{{ formatDateTime(row.last_at) }}</td>
                </tr>
              </tbody>
            </table>
          </div>
        </div>

        <!-- SSH -->
        <div v-show="tab === 'ssh'" role="tabpanel">
          <div class="px-5 pb-2 pt-4">
            <p class="text-sm text-(--app-muted)">{{ t('net.ssh.note') }}</p>
          </div>
          <EmptyState v-if="data.ssh.length === 0" icon="pi-server" :title="t('net.ssh.empty')" />
          <div v-else class="overflow-x-auto">
            <table class="w-full text-start text-sm">
              <thead class="text-(--app-muted)">
                <tr>
                  <th class="px-5 py-2.5 text-start font-medium">{{ t('net.col.source') }}</th>
                  <th class="px-3 py-2.5 text-start font-medium">{{ t('net.col.host') }}</th>
                  <th class="px-3 py-2.5 text-start font-medium">{{ t('net.col.user') }}</th>
                  <th class="px-3 py-2.5 text-start font-medium">{{ t('net.col.connections') }}</th>
                  <th class="px-3 py-2.5 text-start font-medium">{{ t('net.col.failed') }}</th>
                  <th class="px-5 py-2.5 text-start font-medium">{{ t('net.col.last') }}</th>
                </tr>
              </thead>
              <tbody class="hairlines">
                <tr v-for="(row, i) in data.ssh" :key="i" class="row">
                  <td class="mono px-5 py-2.5" dir="ltr">{{ row.source_ip || local }}</td>
                  <td class="mono px-3 py-2.5" dir="ltr">{{ row.host || '—' }}</td>
                  <td class="px-3 py-2.5">{{ row.user || '—' }}</td>
                  <td class="num px-3 py-2.5 font-semibold">{{ n(row.connections) }}</td>
                  <td class="px-3 py-2.5">
                    <span v-if="row.failed > 0" class="fail-badge num">{{ n(row.failed) }}</span>
                    <span v-else class="num text-(--app-muted)">0</span>
                  </td>
                  <td class="num px-5 py-2.5 text-(--app-muted)">{{ formatDateTime(row.last_at) }}</td>
                </tr>
              </tbody>
            </table>
          </div>
        </div>

        <!-- Failed logons -->
        <div v-show="tab === 'failed'" role="tabpanel">
          <EmptyState v-if="data.failed_logons.length === 0" icon="pi-check-circle" :title="t('net.failed.empty')" />
          <div v-else class="overflow-x-auto">
            <table class="w-full text-sm">
              <thead class="text-(--app-muted)">
                <tr>
                  <th class="px-5 py-2.5 text-start font-medium">{{ t('net.col.user') }}</th>
                  <th class="px-3 py-2.5 text-start font-medium">{{ t('net.col.kind') }}</th>
                  <th class="px-3 py-2.5 text-start font-medium">{{ t('net.col.host') }}</th>
                  <th class="px-3 py-2.5 text-start font-medium">{{ t('net.col.source') }}</th>
                  <th class="px-3 py-2.5 text-start font-medium">{{ t('net.col.attempts') }}</th>
                  <th class="px-5 py-2.5 text-start font-medium">{{ t('net.col.last') }}</th>
                </tr>
              </thead>
              <tbody class="hairlines">
                <tr v-for="(row, i) in data.failed_logons" :key="i" class="row">
                  <td class="px-5 py-2.5 font-medium">{{ row.user || '—' }}</td>
                  <td class="px-3 py-2.5">
                    <span class="kind-pill">{{ t(`net.kind.${row.kind}` as MessageKey) }}</span>
                  </td>
                  <td class="mono px-3 py-2.5" dir="ltr">{{ row.host || '—' }}</td>
                  <td class="mono px-3 py-2.5" dir="ltr">{{ row.source_ip || local }}</td>
                  <td class="px-3 py-2.5">
                    <span class="fail-badge num">{{ n(row.attempts) }}</span>
                  </td>
                  <td class="num px-5 py-2.5 text-(--app-muted)">{{ formatDateTime(row.last_at) }}</td>
                </tr>
              </tbody>
            </table>
          </div>
        </div>

        <!-- Talkers -->
        <div v-show="tab === 'talkers'" role="tabpanel">
          <div class="px-5 pb-2 pt-4">
            <p class="text-sm text-(--app-muted)">{{ t('net.talkers.note') }}</p>
          </div>
          <EmptyState v-if="data.talkers.length === 0" icon="pi-sitemap" :title="t('net.talkers.empty')" />
          <div v-else class="overflow-x-auto">
            <table class="w-full text-sm">
              <thead class="text-(--app-muted)">
                <tr>
                  <th class="px-5 py-2.5 text-start font-medium">{{ t('net.col.host') }}</th>
                  <th class="px-3 py-2.5 text-start font-medium">{{ t('net.col.direction') }}</th>
                  <th class="px-3 py-2.5 text-start font-medium">{{ t('net.col.peer') }}</th>
                  <th class="px-3 py-2.5 text-start font-medium">{{ t('net.col.port') }}</th>
                  <th class="px-3 py-2.5 text-start font-medium">{{ t('net.col.connections') }}</th>
                  <th class="px-5 py-2.5 text-start font-medium">{{ t('net.col.last') }}</th>
                </tr>
              </thead>
              <tbody class="hairlines">
                <tr v-for="(row, i) in data.talkers" :key="i" class="row">
                  <td class="mono px-5 py-2.5" dir="ltr">{{ row.host || '—' }}</td>
                  <td class="px-3 py-2.5">
                    <span class="dir-pill" :class="row.direction === 'in' ? 'dir-pill--in' : 'dir-pill--out'">
                      <i class="pi text-[0.7rem]" :class="row.direction === 'in' ? 'pi-arrow-down' : 'pi-arrow-up'" aria-hidden="true" />
                      {{ t(row.direction === 'in' ? 'net.dir.in' : 'net.dir.out') }}
                    </span>
                  </td>
                  <td class="mono px-3 py-2.5" dir="ltr">{{ row.peer_ip || '—' }}</td>
                  <td class="num mono px-3 py-2.5" dir="ltr">{{ row.port ?? '—' }}</td>
                  <td class="px-3 py-2.5">
                    <div class="flex items-center gap-2">
                      <span class="num font-semibold">{{ n(row.connections) }}</span>
                      <span class="bar" aria-hidden="true">
                        <span class="bar-fill" :style="{ width: `${(row.connections / maxTalker) * 100}%` }" />
                      </span>
                    </div>
                  </td>
                  <td class="num px-5 py-2.5 text-(--app-muted)">{{ formatDateTime(row.last_at) }}</td>
                </tr>
              </tbody>
            </table>
          </div>
        </div>
      </section>

      <ActivityFeed :hours="hours" />
    </template>
  </div>
</template>

<style scoped>
.kpi {
  display: flex;
  gap: 0.85rem;
  align-items: flex-start;
  padding: 1rem 1.15rem;
  background: var(--app-panel);
  border: 1px solid var(--app-border);
  border-radius: var(--p-border-radius-lg);
}
.kpi--warn {
  border-color: color-mix(in srgb, var(--sev-warning) 35%, var(--app-border));
  background: color-mix(in srgb, var(--sev-warning) 7%, var(--app-panel));
}
.kpi-icon {
  display: flex;
  align-items: center;
  justify-content: center;
  width: 2.35rem;
  height: 2.35rem;
  flex-shrink: 0;
  border-radius: 0.55rem;
  background: color-mix(in srgb, var(--p-primary-color) 12%, transparent);
  color: var(--p-primary-color);
  font-size: 1rem;
}
.kpi--warn .kpi-icon {
  background: color-mix(in srgb, var(--sev-warning) 15%, transparent);
  color: var(--sev-warning);
}
.kpi-value {
  font-size: 1.55rem;
  font-weight: 800;
  line-height: 1.15;
  letter-spacing: -0.02em;
}
.kpi-label {
  margin-top: 0.1rem;
  font-size: 0.875rem;
  font-weight: 600;
}
.kpi-hint {
  font-size: 0.75rem;
  color: var(--app-muted);
  line-height: 1.35;
}

.tab {
  display: inline-flex;
  align-items: center;
  gap: 0.45rem;
  padding: 0.7rem 0.9rem;
  border: 0;
  border-bottom: 2px solid transparent;
  margin-bottom: -1px;
  background: transparent;
  color: var(--app-muted);
  font: inherit;
  font-weight: 600;
  font-size: 0.875rem;
  white-space: nowrap;
  cursor: pointer;
  transition: color 0.12s ease, border-color 0.12s ease;
}
.tab:hover {
  color: var(--p-text-color);
}
.tab--active {
  color: var(--p-primary-color);
  border-bottom-color: var(--p-primary-color);
}
.tab--warn.tab--active {
  color: var(--sev-warning);
  border-bottom-color: var(--sev-warning);
}
.tab-count {
  min-width: 1.4rem;
  padding: 0.1rem 0.4rem;
  border-radius: 999px;
  background: var(--app-raised);
  font-size: 0.72rem;
  font-weight: 700;
  text-align: center;
}
.tab--active .tab-count {
  background: color-mix(in srgb, var(--p-primary-color) 16%, transparent);
  color: var(--p-primary-color);
}
.tab-count--warn {
  background: color-mix(in srgb, var(--sev-warning) 18%, transparent) !important;
  color: var(--sev-warning) !important;
}

.row:hover {
  background: color-mix(in srgb, var(--p-primary-color) 5%, transparent);
}

.fail-badge {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  min-width: 1.5rem;
  padding: 0.15rem 0.45rem;
  border-radius: 0.35rem;
  font-size: 0.8rem;
  font-weight: 700;
  color: var(--sev-warning);
  background: color-mix(in srgb, var(--sev-warning) 14%, transparent);
}

.kind-pill {
  display: inline-block;
  padding: 0.15rem 0.5rem;
  border-radius: 0.35rem;
  font-size: 0.78rem;
  font-weight: 600;
  background: var(--app-raised);
  color: var(--p-text-color);
}

.dir-pill {
  display: inline-flex;
  align-items: center;
  gap: 0.3rem;
  padding: 0.15rem 0.5rem;
  border-radius: 999px;
  font-size: 0.75rem;
  font-weight: 700;
}
.dir-pill--in {
  color: var(--sev-notice);
  background: color-mix(in srgb, var(--sev-notice) 14%, transparent);
}
.dir-pill--out {
  color: var(--p-primary-color);
  background: color-mix(in srgb, var(--p-primary-color) 14%, transparent);
}

.bar {
  display: block;
  width: 4.5rem;
  height: 0.35rem;
  border-radius: 999px;
  background: var(--app-raised);
  overflow: hidden;
}
.bar-fill {
  display: block;
  height: 100%;
  border-radius: inherit;
  background: var(--p-primary-color);
  min-width: 2px;
}

@media (max-width: 640px) {
  .kpi-value {
    font-size: 1.3rem;
  }
  .bar {
    width: 2.75rem;
  }
}
</style>
