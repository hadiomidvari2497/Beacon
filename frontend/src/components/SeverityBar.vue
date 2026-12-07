<script setup lang="ts">
import { computed } from 'vue'
import { useLocale } from '@/composables/useLocale'
import { SEVERITY_ORDER, type Severity } from '@/types'

const props = defineProps<{ counts: Record<Severity, number> }>()
const { t, n } = useLocale()

const total = computed(() => SEVERITY_ORDER.reduce((sum, key) => sum + props.counts[key], 0))
const rows = computed(() =>
  SEVERITY_ORDER.map((key) => ({
    key,
    count: props.counts[key],
    share: total.value ? props.counts[key] / total.value : 0,
  })),
)

function percent(share: number): string {
  return n(share, { style: 'percent', maximumFractionDigits: share > 0 && share < 0.01 ? 1 : 0 })
}
</script>

<template>
  <div>
    <div class="flex h-3 gap-0.5 overflow-hidden rounded-full bg-(--app-raised)" role="img" :aria-label="t('dash.sev.title')">
      <div
        v-for="row in rows.filter((r) => r.count > 0)"
        :key="row.key"
        class="h-full first:rounded-s-full last:rounded-e-full"
        :style="{ width: `${row.share * 100}%`, background: `var(--sev-${row.key})`, minWidth: '4px' }"
      />
    </div>
    <ul class="mt-4 space-y-2">
      <li v-for="row in rows" :key="row.key" class="flex items-center gap-3 text-sm" :class="{ 'opacity-45': row.count === 0 }">
        <span class="size-2.5 shrink-0 rounded-sm" :style="{ background: `var(--sev-${row.key})` }" />
        <span class="flex-1">{{ t(`sev.${row.key}`) }}</span>
        <span class="num text-(--app-muted)">{{ percent(row.share) }}</span>
        <span class="num w-14 text-end font-semibold">{{ n(row.count) }}</span>
      </li>
    </ul>
  </div>
</template>
