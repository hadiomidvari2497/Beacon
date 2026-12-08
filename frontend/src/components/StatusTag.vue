<script setup lang="ts">
import { computed } from 'vue'
import { useLocale } from '@/composables/useLocale'
import type { DeviceStatus } from '@/types'

const props = defineProps<{ status: DeviceStatus }>()
const { t } = useLocale()

const color = computed(
  () =>
    ({
      online: 'var(--ok)',
      offline: 'var(--bad)',
      pending: 'var(--sev-warning)',
      disabled: 'var(--sev-debug)',
      unapproved: 'var(--beacon-amber)',
    })[props.status],
)
</script>

<template>
  <span class="inline-flex items-center gap-2 text-sm font-medium" :style="{ '--c': color }">
    <span class="size-2 rounded-full" :class="{ 'pulse-dot': status === 'online' || status === 'unapproved' }" :style="{ background: color }" />
    {{ t(`status.${status}`) }}
  </span>
</template>
