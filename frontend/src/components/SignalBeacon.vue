<script setup lang="ts">
import { computed, useId } from 'vue'

type State = 'unknown' | 'live' | 'degraded' | 'down'

const props = withDefaults(defineProps<{ state?: State; size?: number }>(), { state: 'live', size: 40 })

const uid = useId()
const color = computed(
  () =>
    ({
      live: 'var(--beacon-amber)',
      degraded: 'var(--sev-warning)',
      down: 'var(--bad)',
      unknown: 'var(--sev-debug)',
    })[props.state],
)
</script>

<template>
  <svg :width="size" :height="size" viewBox="0 0 32 32" aria-hidden="true" :style="{ color }">
    <defs>
      <linearGradient :id="`sweep-${uid}`" x1="0" y1="0" x2="1" y2="1">
        <stop offset="0%" stop-color="currentColor" stop-opacity="0" />
        <stop offset="100%" stop-color="currentColor" stop-opacity=".55" />
      </linearGradient>
    </defs>
    <circle cx="16" cy="16" r="14" fill="none" stroke="currentColor" stroke-opacity=".25" stroke-width="1.5" />
    <circle cx="16" cy="16" r="8.5" fill="none" stroke="currentColor" stroke-opacity=".4" stroke-width="1.5" />
    <g v-if="state === 'live'" class="beacon-sweep">
      <path d="M16 16 L16 2 A14 14 0 0 1 28.12 9 Z" :fill="`url(#sweep-${uid})`" />
    </g>
    <circle cx="16" cy="16" r="3.4" fill="currentColor" :class="{ 'pulse-dot': state === 'live' }" />
  </svg>
</template>
