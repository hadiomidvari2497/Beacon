<script setup lang="ts">
import { computed } from 'vue'
import Column from 'primevue/column'
import DataTable from 'primevue/datatable'
import AreaChart from '@/components/AreaChart.vue'
import SeverityBadge from '@/components/SeverityBadge.vue'
import { useLocale } from '@/composables/useLocale'
import type { MessageKey } from '@/i18n/messages'
import { devices, events, severityShare, trend } from '@/mock/data'

const { t, n, ago } = useLocale()

const stats = computed(() => [
  { key: 'dash.stat.events' as MessageKey, value: n(1284530), icon: 'pi-database', spark: trend, color: 'var(--p-primary-color)' },
  {
    key: 'dash.stat.devices' as MessageKey,
    value: `${n(devices.filter((d) => d.status === 'online').length)} / ${n(devices.length)}`,
    icon: 'pi-server',
    spark: [5, 5, 6, 6, 5, 6, 6, 6, 5, 5, 5, 5],
    color: 'light-dark(#16a34a, #4ade80)',
  },
  { key: 'dash.stat.rate' as MessageKey, value: n(312), icon: 'pi-bolt', spark: [180, 220, 260, 310, 290, 340, 312], color: 'var(--beacon-amber)' },
  { key: 'dash.stat.errors' as MessageKey, value: n(87), icon: 'pi-exclamation-triangle', spark: [4, 9, 3, 12, 6, 8, 5, 3], color: 'var(--sev-error)' },
])

const maxShare = Math.max(...severityShare.map((s) => s.value))
</script>

<template>
  <div class="space-y-6">
    <div>
      <h2 class="text-2xl font-bold">{{ t('dash.title') }}</h2>
      <p class="mt-1 text-(--app-muted)">{{ t('dash.subtitle') }}</p>
    </div>

    <div
      class="flex items-start gap-2 rounded-lg border border-[color-mix(in_srgb,var(--beacon-amber)_40%,transparent)] bg-[color-mix(in_srgb,var(--beacon-amber)_10%,transparent)] px-4 py-2.5 text-sm"
      role="note"
    >
      <i class="pi pi-info-circle mt-0.5 text-(--beacon-amber)" />
      <span>{{ t('sample.notice') }}</span>
    </div>

    <!-- Stat cards -->
    <div class="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
      <div v-for="s in stats" :key="s.key" class="panel overflow-hidden">
        <div class="flex items-center justify-between px-5 pt-4">
          <span class="text-sm text-(--app-muted)">{{ t(s.key) }}</span>
          <i class="pi" :class="s.icon" :style="{ color: s.color }" />
        </div>
        <div class="px-5 pb-1 pt-1 text-2xl font-bold tabular-nums">{{ s.value }}</div>
        <AreaChart :values="s.spark" :height="48" :color="s.color" />
      </div>
    </div>

    <div class="grid gap-4 lg:grid-cols-3">
      <!-- Trend -->
      <section class="panel signal-grid p-5 lg:col-span-2">
        <h3 class="mb-4 font-semibold">{{ t('dash.chart.title') }}</h3>
        <AreaChart :values="trend" :height="220" grid />
      </section>

      <!-- Severity -->
      <section class="panel p-5">
        <h3 class="mb-4 font-semibold">{{ t('dash.sev.title') }}</h3>
        <ul class="space-y-3">
          <li v-for="s in severityShare" :key="s.key">
            <div class="mb-1 flex justify-between text-sm">
              <span>{{ t(`sev.${s.key}`) }}</span>
              <span class="text-(--app-muted) tabular-nums">{{ n(s.value) }}٪</span>
            </div>
            <div class="h-2 overflow-hidden rounded-full bg-(--p-surface-100) dark:bg-(--p-surface-800)">
              <div
                class="h-full rounded-full"
                :style="{ width: `${(s.value / maxShare) * 100}%`, background: `var(--sev-${s.key})` }"
              />
            </div>
          </li>
        </ul>
      </section>
    </div>

    <!-- Recent events -->
    <section class="panel overflow-hidden">
      <h3 class="px-5 pt-5 font-semibold">{{ t('dash.recent.title') }}</h3>
      <DataTable :value="events" class="mt-3" data-key="id" size="small">
        <Column field="time" :header="t('col.time')" style="width: 9rem">
          <template #body="{ data }">
            <span class="text-(--app-muted)">{{ ago(data.time) }}</span>
          </template>
        </Column>
        <Column field="source" :header="t('col.source')" style="width: 11rem">
          <template #body="{ data }"><span class="mono ltr-text">{{ data.source }}</span></template>
        </Column>
        <Column field="severity" :header="t('col.severity')" style="width: 8rem">
          <template #body="{ data }"><SeverityBadge :severity="data.severity" /></template>
        </Column>
        <Column field="message" :header="t('col.message')">
          <template #body="{ data }"><span class="mono ltr-text block text-[0.8125rem]">{{ data.message }}</span></template>
        </Column>
      </DataTable>
    </section>
  </div>
</template>
