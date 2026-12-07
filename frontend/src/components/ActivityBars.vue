<script setup lang="ts">
import { computed } from 'vue'
import { useLocale } from '@/composables/useLocale'
import { formatTime } from '@/composables/useFormat'
import { SEVERITY_ORDER, type Bucket } from '@/types'

const props = withDefaults(defineProps<{ buckets: Bucket[]; height?: number }>(), { height: 168 })
const { t, n } = useLocale()

const totals = computed(() => props.buckets.map((b) => SEVERITY_ORDER.reduce((sum, key) => sum + b.counts[key], 0)))
const max = computed(() => Math.max(1, ...totals.value))

function label(bucket: Bucket, index: number): string {
  return `${formatTime(new Date(bucket.start))}: ${t('dash.activity.tip', { count: n(totals.value[index] ?? 0) })}`
}
</script>

<template>
  <div dir="ltr">
    <div class="flex items-end gap-[3px] border-b border-(--app-border)" :style="{ height: `${height}px` }" role="img" :aria-label="t('dash.activity.title')">
      <div
        v-for="(bucket, index) in buckets"
        :key="bucket.start"
        class="group flex h-full min-w-0 flex-1 flex-col-reverse"
        :title="label(bucket, index)"
      >
        <template v-for="key in SEVERITY_ORDER" :key="key">
          <div
            v-if="bucket.counts[key] > 0"
            class="w-full transition-opacity group-hover:opacity-80"
            :style="{
              height: `${(bucket.counts[key] / max) * 100}%`,
              minHeight: '2px',
              background: `var(--sev-${key})`,
              opacity: key === 'info' || key === 'debug' || key === 'notice' ? 0.55 : 1,
            }"
          />
        </template>
        <div v-if="totals[index] === 0" class="h-px w-full bg-(--app-border)" />
      </div>
    </div>
    <div class="num mt-1.5 flex justify-between text-xs text-(--app-muted)">
      <span>{{ formatTime(new Date(buckets[0]?.start ?? 0)) }}</span>
      <span>{{ formatTime(new Date(buckets[buckets.length - 1]?.start ?? 0)) }}</span>
    </div>
  </div>
</template>
