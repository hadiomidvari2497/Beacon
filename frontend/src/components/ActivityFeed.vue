<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import Button from 'primevue/button'
import InputText from 'primevue/inputtext'
import Select from 'primevue/select'
import EmptyState from '@/components/EmptyState.vue'
import { apiRequest } from '@/composables/useAuth'
import { formatDateTime } from '@/composables/useFormat'
import { useLocale } from '@/composables/useLocale'
import type { MessageKey } from '@/i18n/messages'
import type { EventRow } from '@/types'

interface Page {
  data: EventRow[]
  meta: { next_cursor: string | null }
}

const props = defineProps<{ hours: number }>()
const { t } = useLocale()

const SERVICES = ['ssh', 'telnet', 'rdp', 'web', 'winbox', 'vpn', 'dns', 'sip', 'firewall'] as const
const PORTS: Record<number, string> = { 21: 'FTP', 22: 'SSH', 23: 'Telnet', 25: 'SMTP', 53: 'DNS', 80: 'HTTP', 443: 'HTTPS', 445: 'SMB', 3389: 'RDP', 5900: 'VNC', 8080: 'HTTP', 8291: 'Winbox', 8443: 'HTTPS', 8728: 'API', 8729: 'API-SSL' }

const service = ref('all')
const scope = ref<'network' | 'all'>('network')
const search = ref('')
const rows = ref<EventRow[]>([])
const cursor = ref<string | null>(null)
const loading = ref(false)
const error = ref('')
const open = ref<EventRow['id'] | null>(null)
let paged = false
let request = 0
let timer: ReturnType<typeof setInterval> | undefined

const serviceOptions = computed(() => [
  { label: t('net.feed.allServices'), value: 'all' },
  ...SERVICES.map((value) => ({ label: t(`net.service.${value}` as MessageKey), value })),
])
const scopeOptions = computed(() => [
  { label: t('net.feed.scope.network'), value: 'network' },
  { label: t('net.feed.scope.all'), value: 'all' },
])

async function load(more = false) {
  const mine = ++request
  loading.value = true
  const params = new URLSearchParams({
    feed: scope.value,
    per_page: '100',
    from: new Date(Date.now() - props.hours * 3_600_000).toISOString(),
  })
  if (service.value !== 'all') params.set('service', service.value)
  if (search.value.trim()) params.set('q', search.value.trim())
  if (more && cursor.value) params.set('cursor', cursor.value)
  try {
    const page = await apiRequest<Page>(`/api/events?${params}`)
    if (mine !== request) return
    rows.value = more ? [...rows.value, ...page.data] : page.data
    cursor.value = page.meta.next_cursor
    paged = more
    error.value = ''
  } catch (cause) {
    if (mine === request) error.value = cause instanceof Error && cause.message ? cause.message : t('net.error')
  } finally {
    if (mine === request) loading.value = false
  }
}

const OUTBOUND = ['net_out', 'dns_query', 'rdp_client']
const field = (row: EventRow, key: string) => row.vendor_data?.[key]
const device = (row: EventRow) => row.device?.name || row.hostname || row.source_ip

function source(row: EventRow) {
  return field(row, 'srcip') ?? (OUTBOUND.includes(row.activity ?? '') ? device(row) : row.peer_ip) ?? '—'
}

function destination(row: EventRow) {
  const site = field(row, 'hostname') ?? field(row, 'url')
  const target = field(row, 'dstip') ?? (OUTBOUND.includes(row.activity ?? '') ? row.peer_ip : device(row))
  if (!site) return target ?? '—'
  return target ? `${target} (${site})` : site
}

function serviceName(row: EventRow) {
  const port = Number(field(row, 'dstport') ?? row.port)
  if (row.activity?.startsWith('ssh_')) return 'SSH'
  if (row.activity?.startsWith('rdp_')) return 'RDP'
  if (row.activity?.startsWith('sip_')) return 'SIP'
  if (!port) return '—'
  return PORTS[port] ? `${PORTS[port]} (${port})` : String(port)
}

function activityName(row: EventRow) {
  if (!row.activity) return row.app_name || '—'
  const key = `ev.activity.${row.activity}` as MessageKey
  const label = t(key)
  return label === key ? row.activity : label
}

watch([() => props.hours, service, scope], () => void load())
onMounted(() => {
  void load()
  // Do not collapse older pages the person has loaded.
  timer = setInterval(() => { if (!paged && !loading.value) void load() }, 15_000)
})
onBeforeUnmount(() => clearInterval(timer))
</script>

<template>
  <section class="panel overflow-hidden">
    <div class="flex flex-wrap items-end justify-between gap-3 px-5 pb-3 pt-5">
      <div>
        <h2 class="font-bold">{{ t('net.feed.title') }}</h2>
        <p class="mt-0.5 text-sm text-(--app-muted)">{{ t('net.feed.note') }}</p>
      </div>
      <div class="flex flex-wrap gap-2">
        <InputText v-model="search" :placeholder="t('net.feed.search')" :aria-label="t('net.feed.search')" @keyup.enter="load()" />
        <Select v-model="service" :options="serviceOptions" option-label="label" option-value="value" :aria-label="t('net.col.service')" class="w-44" />
        <Select v-model="scope" :options="scopeOptions" option-label="label" option-value="value" :aria-label="t('net.feed.scope.network')" class="w-44" />
      </div>
    </div>
    <p v-if="error" role="alert" class="px-5 pb-3 text-sm text-(--bad)">{{ error }}</p>
    <EmptyState v-if="!loading && rows.length === 0" icon="pi-list" :title="t('net.feed.empty')" />
    <div v-else class="max-h-[36rem] overflow-auto">
      <table class="w-full text-sm">
        <thead class="text-(--app-muted)">
          <tr>
            <th class="px-5 py-2 text-start font-medium">{{ t('net.col.time') }}</th>
            <th class="px-3 py-2 text-start font-medium">{{ t('net.col.source') }}</th>
            <th class="px-3 py-2 text-start font-medium">{{ t('net.col.host') }}</th>
            <th class="px-3 py-2 text-start font-medium">{{ t('net.col.service') }}</th>
            <th class="px-3 py-2 text-start font-medium">{{ t('net.col.user') }}</th>
            <th class="px-5 py-2 text-start font-medium">{{ t('net.col.kind') }}</th>
          </tr>
        </thead>
        <tbody class="hairlines">
          <template v-for="row in rows" :key="row.id">
            <tr class="cursor-pointer" tabindex="0" :aria-expanded="open === row.id" @click="open = open === row.id ? null : row.id" @keyup.enter="open = open === row.id ? null : row.id">
              <td class="num whitespace-nowrap px-5 py-2" dir="ltr">{{ formatDateTime(row.received_at) }}</td>
              <td class="mono px-3 py-2" dir="ltr">{{ source(row) }}</td>
              <td class="mono px-3 py-2" dir="ltr">{{ destination(row) }}</td>
              <td class="mono px-3 py-2" dir="ltr">{{ serviceName(row) }}</td>
              <td class="px-3 py-2">{{ row.actor || '—' }}<span v-if="field(row, 'process')" class="block text-xs text-(--app-muted)" dir="ltr">{{ field(row, 'process') }}</span></td>
              <td class="px-5 py-2">{{ activityName(row) }}</td>
            </tr>
            <tr v-if="open === row.id">
              <td colspan="6" class="mono break-all px-5 py-2 text-(--app-muted)" dir="ltr">{{ row.message }}</td>
            </tr>
          </template>
        </tbody>
      </table>
    </div>
    <div v-if="cursor" class="flex justify-center p-3">
      <Button :label="t('net.feed.more')" severity="secondary" variant="text" :loading="loading" @click="load(true)" />
    </div>
  </section>
</template>
