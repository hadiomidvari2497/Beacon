<script setup lang="ts">
import { useLocale } from '@/composables/useLocale'
import type { Severity } from '@/mock/data'

defineProps<{ severity: Severity }>()
const { t } = useLocale()
</script>

<template>
  <span class="badge" :style="{ '--c': `var(--sev-${severity})` }">{{ t(`sev.${severity}`) }}</span>
</template>

<style scoped>
.badge {
  display: inline-block;
  padding: 0.1rem 0.55rem;
  border-radius: 0.375rem;
  font-size: 0.75rem;
  font-weight: 600;
  color: var(--c);
  background: color-mix(in srgb, var(--c) 14%, transparent);
  border: 1px solid color-mix(in srgb, var(--c) 30%, transparent);
}
</style>
