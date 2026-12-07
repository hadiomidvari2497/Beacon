import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import type { IngestStatus } from '@/types'
import { apiRequest, hasRole } from './useAuth'

const POLL_MS = 15_000

/**
 * Polls the ingest pipeline state. Only admins and operators may read it
 * (GET /api/ingest/status); for viewers `available` stays false and nothing is requested.
 */
export function useIngestStatus() {
  const status = ref<IngestStatus | null>(null)
  const failed = ref(false)
  const loaded = ref(false)
  const available = computed(() => hasRole('admin', 'operator'))
  let timer: ReturnType<typeof setInterval> | undefined

  async function refresh() {
    if (!available.value) return
    try {
      status.value = await apiRequest<IngestStatus>('/api/ingest/status')
      failed.value = false
    } catch {
      failed.value = true
    } finally {
      loaded.value = true
    }
  }

  /** 'live' = receiver and worker both alive, 'degraded' = one is down, 'down' = both down or API unreachable. */
  const state = computed<'unknown' | 'live' | 'degraded' | 'down'>(() => {
    if (!loaded.value || !available.value) return 'unknown'
    if (failed.value || !status.value) return 'down'
    const { receiver, worker } = status.value
    if (receiver.alive && worker.alive) return 'live'
    return receiver.alive || worker.alive ? 'degraded' : 'down'
  })

  watch(available, (value) => {
    if (value) void refresh()
  })

  onMounted(() => {
    void refresh()
    timer = setInterval(refresh, POLL_MS)
  })
  onBeforeUnmount(() => clearInterval(timer))

  return { status, state, available, refresh }
}
