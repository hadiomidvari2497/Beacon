<script setup lang="ts">
import { computed } from 'vue'
import { useLocale } from '@/composables/useLocale'
import type { DeviceStatus } from '@/mock/data'

const props = defineProps<{ status: DeviceStatus }>()
const { t } = useLocale()

const color = computed(
  () =>
    ({
      online: 'light-dark(#16a34a, #4ade80)',
      offline: 'light-dark(#dc2626, #f87171)',
      pending: 'light-dark(#d97706, #fbbf24)',
      disabled: 'light-dark(#64748b, #94a3b8)',
    })[props.status],
)
</script>

<template>
  <span class="pill" :style="{ '--c': color }">
    <span class="dot" :class="{ 'pulse-dot': status === 'online' }" />
    {{ t(`status.${status}`) }}
  </span>
</template>

<style scoped>
.pill {
  display: inline-flex;
  align-items: center;
  gap: 0.4rem;
  padding: 0.15rem 0.6rem;
  border-radius: 999px;
  font-size: 0.8125rem;
  font-weight: 500;
  color: var(--c);
  background: color-mix(in srgb, var(--c) 13%, transparent);
  border: 1px solid color-mix(in srgb, var(--c) 28%, transparent);
}
.dot {
  width: 0.5rem;
  height: 0.5rem;
  border-radius: 999px;
  background: var(--c);
}
</style>
