<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { RouterLink, useRoute, useRouter } from 'vue-router'
import Button from 'primevue/button'
import BeaconLogo from '@/components/BeaconLogo.vue'
import { useLocale } from '@/composables/useLocale'
import { useTheme } from '@/composables/useTheme'
import { currentUser, logout } from '@/composables/useAuth'
import type { MessageKey } from '@/i18n/messages'

const route = useRoute()
const router = useRouter()
const { t, toggle: toggleLocale } = useLocale()
const { mode, cycle } = useTheme()

const open = ref(false)
watch(() => route.fullPath, () => (open.value = false))

interface NavItem {
  to?: string
  label: MessageKey
  icon: string
}
const nav: NavItem[] = [
  { to: '/', label: 'nav.dashboard', icon: 'pi-chart-bar' },
  { to: '/devices', label: 'nav.devices', icon: 'pi-server' },
  { to: '/events', label: 'nav.explorer', icon: 'pi-search' },
  { to: '/agents', label: 'nav.agents', icon: 'pi-microchip' },
  { label: 'nav.settings', icon: 'pi-cog' },
]

const themeIcon = computed(() => ({ light: 'pi-sun', dark: 'pi-moon', system: 'pi-desktop' })[mode.value])
const themeLabel = computed(() => t(`top.theme.${mode.value}`))
const title = computed(() => t((route.meta.titleKey ?? 'app.name') as MessageKey))

async function signOut() {
  await logout()
  await router.replace({ name: 'login' })
}
</script>

<template>
  <div class="min-h-screen">
    <div v-if="open" class="fixed inset-0 z-30 bg-black/50 backdrop-blur-[1px] lg:hidden" @click="open = false" />

    <aside
      class="fixed inset-y-0 start-0 z-40 flex w-64 flex-col border-e border-(--app-border) bg-(--app-panel) transition-transform duration-200"
      :class="open ? 'translate-x-0' : '-translate-x-full rtl:translate-x-full lg:translate-x-0 lg:rtl:translate-x-0'"
    >
      <div class="flex h-16 items-center px-5">
        <BeaconLogo />
      </div>
      <nav class="flex-1 space-y-1 px-3 py-2">
        <template v-for="item in nav" :key="item.label">
          <RouterLink
            v-if="item.to"
            :to="item.to"
            class="nav-link"
            active-class="nav-link--active"
            exact-active-class="nav-link--active"
          >
            <i class="pi" :class="item.icon" />
            <span>{{ t(item.label) }}</span>
          </RouterLink>
          <span v-else class="nav-link nav-link--disabled" aria-disabled="true">
            <i class="pi" :class="item.icon" />
            <span class="flex-1">{{ t(item.label) }}</span>
            <span class="rounded-full bg-(--p-surface-100) px-2 py-0.5 text-[0.6875rem] text-(--app-muted) dark:bg-(--p-surface-700)">
              {{ t('nav.soon') }}
            </span>
          </span>
        </template>
      </nav>
      <div class="border-t border-(--app-border) px-5 py-4 text-xs text-(--app-muted)">
        {{ t('app.tagline') }}
      </div>
    </aside>

    <div class="lg:ps-64">
      <header class="sticky top-0 z-20 flex h-16 items-center gap-3 border-b border-(--app-border) bg-(--app-bg)/80 px-4 backdrop-blur md:px-8">
        <Button
          class="lg:hidden!"
          icon="pi pi-bars"
          severity="secondary"
          text
          rounded
          :aria-label="t('top.menu')"
          @click="open = true"
        />
        <h1 class="text-lg font-semibold">{{ title }}</h1>
        <div class="flex-1" />
        <span v-if="currentUser" class="hidden text-sm text-(--app-muted) sm:inline">
          {{ currentUser.name }}
        </span>
        <Button :label="t('top.lang')" icon="pi pi-globe" severity="secondary" text size="small" @click="toggleLocale" />
        <Button :icon="`pi ${themeIcon}`" :label="themeLabel" severity="secondary" text size="small" @click="cycle" />
        <Button icon="pi pi-sign-out" :label="t('top.logout')" severity="secondary" text size="small" @click="signOut" />
      </header>

      <main class="mx-auto w-full max-w-7xl px-4 py-6 md:px-8">
        <slot />
      </main>
    </div>
  </div>
</template>

<style scoped>
.nav-link {
  display: flex;
  align-items: center;
  gap: 0.75rem;
  padding: 0.6rem 0.75rem;
  border-radius: var(--p-border-radius-lg);
  color: var(--p-text-muted-color);
  font-weight: 500;
  text-decoration: none;
  transition: background-color 0.15s, color 0.15s;
}
.nav-link:hover:not(.nav-link--disabled) {
  background: var(--p-surface-100);
  color: var(--p-text-color);
}
:global(.app-dark) .nav-link:hover:not(.nav-link--disabled) {
  background: var(--p-surface-800);
}
.nav-link--active {
  background: var(--p-highlight-background);
  color: var(--p-highlight-color);
}
.nav-link--disabled {
  opacity: 0.6;
  cursor: not-allowed;
}
.nav-link:focus-visible {
  outline: 2px solid var(--p-primary-color);
  outline-offset: 2px;
}
</style>
