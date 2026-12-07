<script setup lang="ts">
import { useLocale } from '@/composables/useLocale'
import type { Severity } from '@/types'

defineProps<{ severity: Severity }>()
const { t } = useLocale()
</script>

<template>
  <span class="badge" :class="{ 'badge--strong': severity === 'critical' }" :style="{ '--c': `var(--sev-${severity})` }">
    {{ t(`sev.${severity}`) }}
  </span>
</template>

<style scoped>
.badge {
  display: inline-flex;
  align-items: center;
  padding: 0 0.5rem;
  min-height: 1.35rem;
  border-radius: 0.3rem;
  font-size: 0.75rem;
  font-weight: 700;
  line-height: 1;
  white-space: nowrap;
  color: var(--c);
  background: color-mix(in srgb, var(--c) 13%, transparent);
}
.badge--strong {
  color: #fff;
  background: var(--c);
}
</style>
