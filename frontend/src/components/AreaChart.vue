<script setup lang="ts">
import { computed, useId } from 'vue'

const props = withDefaults(
  defineProps<{ values: number[]; height?: number; grid?: boolean; color?: string }>(),
  { height: 160, grid: false, color: 'var(--p-primary-color)' },
)

const uid = useId()
const W = 600
const PAD = 8

const points = computed(() => {
  const v = props.values
  const max = Math.max(...v, 1)
  const min = Math.min(...v, 0)
  const span = max - min || 1
  const H = props.height
  return v.map((val, i) => ({
    x: v.length === 1 ? W / 2 : (i / (v.length - 1)) * W,
    y: H - PAD - ((val - min) / span) * (H - PAD * 2),
  }))
})

const line = computed(() => {
  const p = points.value
  if (!p.length) return ''
  let d = `M${p[0]!.x},${p[0]!.y}`
  for (let i = 1; i < p.length; i++) {
    const a = p[i - 1]!
    const b = p[i]!
    const mx = (a.x + b.x) / 2
    d += ` C${mx},${a.y} ${mx},${b.y} ${b.x},${b.y}`
  }
  return d
})

const area = computed(() => {
  const p = points.value
  if (!p.length) return ''
  return `${line.value} L${p[p.length - 1]!.x},${props.height} L${p[0]!.x},${props.height} Z`
})

const gridY = computed(() => [0.25, 0.5, 0.75].map((f) => Math.round(props.height * f)))
</script>

<template>
  <svg
    dir="ltr"
    class="block w-full"
    :style="{ height: `${height}px`, color }"
    :viewBox="`0 0 ${W} ${height}`"
    preserveAspectRatio="none"
    role="img"
    aria-hidden="true"
  >
    <defs>
      <linearGradient :id="`g${uid}`" x1="0" y1="0" x2="0" y2="1">
        <stop offset="0%" stop-color="currentColor" stop-opacity="0.32" />
        <stop offset="100%" stop-color="currentColor" stop-opacity="0" />
      </linearGradient>
    </defs>
    <template v-if="grid">
      <line v-for="y in gridY" :key="y" x1="0" :x2="W" :y1="y" :y2="y" stroke="var(--app-grid-line)" stroke-width="1" vector-effect="non-scaling-stroke" />
    </template>
    <path :d="area" :fill="`url(#g${uid})`" />
    <path :d="line" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" vector-effect="non-scaling-stroke" />
  </svg>
</template>
