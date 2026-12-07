<script setup lang="ts">
withDefaults(defineProps<{ size?: number; wordmark?: boolean }>(), { size: 30, wordmark: true })
</script>

<template>
  <span class="inline-flex items-center gap-2.5">
    <svg :width="size" :height="size" viewBox="0 0 32 32" aria-hidden="true">
      <circle cx="16" cy="16" r="13" fill="none" stroke="var(--p-primary-color)" stroke-opacity=".28" stroke-width="2" />
      <circle cx="16" cy="16" r="8" fill="none" stroke="var(--p-primary-color)" stroke-opacity=".7" stroke-width="2" />
      <circle cx="16" cy="16" r="3.6" fill="var(--beacon-amber)" />
    </svg>
    <span v-if="wordmark" class="text-[1.2rem] font-extrabold tracking-tight" dir="ltr">Beacon</span>
  </span>
</template>
