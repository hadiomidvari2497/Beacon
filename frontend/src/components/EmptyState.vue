<script setup lang="ts">
defineProps<{ icon?: string; title: string; body?: string }>()
</script>

<template>
  <div class="mx-auto flex max-w-md flex-col items-center px-6 py-14 text-center">
    <span class="mb-4 flex size-12 items-center justify-center rounded-full border border-(--app-border) text-(--app-muted)">
      <i class="pi text-lg" :class="icon ?? 'pi-inbox'" aria-hidden="true" />
    </span>
    <h2 class="text-lg font-bold">{{ title }}</h2>
    <p v-if="body" class="mt-1.5 text-(--app-muted)">{{ body }}</p>
    <div v-if="$slots.default" class="mt-5"><slot /></div>
  </div>
</template>
