<script setup lang="ts">
import { RouterView, useRoute } from 'vue-router'
import AppShell from '@/layouts/AppShell.vue'

const route = useRoute()
</script>

<template>
  <RouterView v-slot="{ Component }">
    <component :is="Component" v-if="route.name === 'login'" />
    <AppShell v-else>
      <component :is="Component" />
    </AppShell>
  </RouterView>
</template>
