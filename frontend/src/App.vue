<script setup lang="ts">
import { RouterView, useRoute } from 'vue-router'
import ConfirmDialog from 'primevue/confirmdialog'
import Toast from 'primevue/toast'
import AppShell from '@/layouts/AppShell.vue'
import { currentUser } from '@/composables/useAuth'

const route = useRoute()
</script>

<template>
  <RouterView v-slot="{ Component }">
    <!-- route.name is empty until the first navigation (and its auth check) has finished -->
    <template v-if="route.name">
      <component :is="Component" v-if="route.name === 'login'" />
      <AppShell v-else-if="currentUser">
        <component :is="Component" />
      </AppShell>
    </template>
  </RouterView>
  <Toast position="top-center" />
  <ConfirmDialog />
</template>
