<script setup lang="ts">
import { computed, ref, watch, watchEffect } from 'vue'
import { RouterLink, useRoute, useRouter } from 'vue-router'
import Popover from 'primevue/popover'
import BeaconLogo from '@/components/BeaconLogo.vue'
import SignalBeacon from '@/components/SignalBeacon.vue'
import { currentUser, hasRole, logout } from '@/composables/useAuth'
import { useIngestStatus } from '@/composables/useIngestStatus'
import { useLocale } from '@/composables/useLocale'
import { useTheme, type ThemeMode } from '@/composables/useTheme'
import type { MessageKey } from '@/i18n/messages'

const route = useRoute()
const router = useRouter()
const { t, n, toggle: toggleLocale } = useLocale()
const { mode, setMode } = useTheme()
const { status, state, available } = useIngestStatus()

const menuOpen = ref(false)
watch(() => route.fullPath, () => (menuOpen.value = false))

watchEffect(() => {
  const key = route.meta.titleKey as MessageKey | undefined
  document.title = key ? `${t(key)} | Beacon` : 'Beacon'
})

interface NavItem {
  to?: string
  label: MessageKey
  icon: string
  roles?: string[]
}
interface NavGroup {
  label: MessageKey
  items: NavItem[]
}

const groups = computed<NavGroup[]>(() =>
  [
    {
      label: 'nav.group.monitor' as MessageKey,
      items: [
        { to: '/', label: 'nav.dashboard', icon: 'pi-th-large' },
        { to: '/events', label: 'nav.explorer', icon: 'pi-list' },
        { to: '/network', label: 'nav.network', icon: 'pi-sitemap' },
        { to: '/alerts', label: 'nav.alerts', icon: 'pi-bell' },
      ] as NavItem[],
    },
    {
      label: 'nav.group.manage' as MessageKey,
      items: [
        { to: '/devices', label: 'nav.devices', icon: 'pi-server', roles: ['admin', 'operator'] },
        { to: '/agents', label: 'nav.agents', icon: 'pi-microchip' },
        { label: 'nav.settings', icon: 'pi-cog' },
      ] as NavItem[],
    },
  ].map((group) => ({
    ...group,
    items: group.items.filter((item) => !item.roles || hasRole(...item.roles)),
  })),
)

const themes: { value: ThemeMode; icon: string; label: MessageKey }[] = [
  { value: 'light', icon: 'pi-sun', label: 'top.theme.light' },
  { value: 'dark', icon: 'pi-moon', label: 'top.theme.dark' },
  { value: 'system', icon: 'pi-desktop', label: 'top.theme.system' },
]

const initials = computed(() => {
  const name = currentUser.value?.name?.trim() ?? ''
  const parts = name.split(/\s+/).filter(Boolean)
  return ((parts[0]?.[0] ?? '') + (parts.length > 1 ? (parts[parts.length - 1]?.[0] ?? '') : '')).toUpperCase() || '?'
})
const roleLabel = computed(() => {
  const slug = currentUser.value?.roles?.[0]
  return slug === 'admin' || slug === 'operator' || slug === 'viewer' ? t(`role.${slug}`) : ''
})

const stateLabel = computed<MessageKey>(() => (state.value === 'live' ? 'live.live' : state.value === 'degraded' ? 'live.degraded' : 'live.down'))

const popover = ref<InstanceType<typeof Popover> | null>(null)
function toggleAccount(event: Event) {
  popover.value?.toggle(event)
}

async function signOut() {
  popover.value?.hide()
  await logout()
  await router.replace({ name: 'login' })
}
</script>

<template>
  <div class="min-h-screen">
    <!-- Mobile top bar -->
    <header class="sticky top-0 z-20 flex h-14 items-center gap-3 border-b border-(--app-border) bg-(--app-panel) px-4 lg:hidden">
      <button type="button" class="icon-btn" :aria-label="t('top.menu')" aria-haspopup="true" :aria-expanded="menuOpen" @click="menuOpen = true">
        <i class="pi pi-bars" />
      </button>
      <BeaconLogo :size="26" />
      <span class="flex-1" />
      <SignalBeacon v-if="available && state !== 'unknown'" :state="state" :size="28" />
    </header>

    <div v-if="menuOpen" class="fixed inset-0 z-30 bg-black/50 lg:hidden" @click="menuOpen = false" />

    <aside
      class="fixed inset-y-0 start-0 z-40 flex w-64 flex-col border-e border-(--app-border) bg-(--app-panel) transition-transform duration-200"
      :class="menuOpen ? 'translate-x-0' : '-translate-x-full rtl:translate-x-full lg:translate-x-0 lg:rtl:translate-x-0'"
    >
      <div class="flex h-16 items-center px-5">
        <BeaconLogo />
      </div>

      <nav class="flex-1 space-y-6 overflow-y-auto px-3 py-3" :aria-label="t('top.menu')">
        <div v-for="group in groups" :key="group.label">
          <p class="mb-1.5 px-3 text-xs font-semibold text-(--app-muted)">{{ t(group.label) }}</p>
          <ul class="space-y-0.5">
            <li v-for="item in group.items" :key="item.label">
              <RouterLink v-if="item.to" :to="item.to" class="nav-link" active-class="nav-link--active" exact-active-class="nav-link--active">
                <i class="pi" :class="item.icon" aria-hidden="true" />
                <span>{{ t(item.label) }}</span>
              </RouterLink>
              <span v-else class="nav-link nav-link--disabled" aria-disabled="true">
                <i class="pi" :class="item.icon" aria-hidden="true" />
                <span class="flex-1">{{ t(item.label) }}</span>
                <span class="text-[0.6875rem]">{{ t('nav.soon') }}</span>
              </span>
            </li>
          </ul>
        </div>
      </nav>

      <div class="space-y-3 border-t border-(--app-border) p-3">
        <div v-if="available && state !== 'unknown'" class="flex items-center gap-3 rounded-lg bg-(--app-raised) px-3 py-2.5" role="status">
          <SignalBeacon :state="state" :size="38" />
          <div class="min-w-0 text-sm leading-snug">
            <p class="font-semibold">{{ t(stateLabel) }}</p>
            <p v-if="status" class="num text-xs text-(--app-muted)">{{ t('live.queue') }}: {{ n(status.queue_length) }}</p>
          </div>
        </div>

        <button type="button" class="account" aria-haspopup="true" @click="toggleAccount">
          <span class="flex size-9 shrink-0 items-center justify-center rounded-full bg-(--p-primary-color) text-sm font-bold text-(--p-primary-contrast-color)" aria-hidden="true">
            {{ initials }}
          </span>
          <span class="min-w-0 flex-1 text-start leading-tight">
            <span class="block truncate text-sm font-semibold">{{ currentUser?.name }}</span>
            <span class="block truncate text-xs text-(--app-muted)">{{ roleLabel }}</span>
          </span>
          <i class="pi pi-ellipsis-v text-(--app-muted)" aria-hidden="true" />
          <span class="sr-only">{{ t('top.account') }}</span>
        </button>
      </div>
    </aside>

    <Popover ref="popover">
      <div class="w-64 space-y-4 p-1">
        <div>
          <p class="mb-2 text-xs font-semibold text-(--app-muted)">{{ t('top.theme') }}</p>
          <div class="grid grid-cols-3 gap-1 rounded-lg bg-(--app-raised) p-1" role="radiogroup" :aria-label="t('top.theme')">
            <button
              v-for="item in themes"
              :key="item.value"
              type="button"
              role="radio"
              :aria-checked="mode === item.value"
              class="seg"
              :class="{ 'seg--on': mode === item.value }"
              @click="setMode(item.value)"
            >
              <i class="pi" :class="item.icon" aria-hidden="true" />
              <span>{{ t(item.label) }}</span>
            </button>
          </div>
        </div>
        <button type="button" class="menu-row" @click="toggleLocale">
          <i class="pi pi-globe" aria-hidden="true" />
          <span class="flex-1 text-start">{{ t('top.lang') }}</span>
          <span class="text-(--app-muted)">{{ t('top.langSwitch') }}</span>
        </button>
        <button type="button" class="menu-row text-(--bad)" @click="signOut">
          <i class="pi pi-sign-out" aria-hidden="true" />
          <span class="flex-1 text-start">{{ t('top.logout') }}</span>
        </button>
      </div>
    </Popover>

    <div class="lg:ps-64">
      <main class="mx-auto w-full max-w-[84rem] px-4 py-7 md:px-8 md:py-9">
        <slot />
      </main>
    </div>
  </div>
</template>

<style scoped>
.nav-link {
  position: relative;
  display: flex;
  align-items: center;
  gap: 0.75rem;
  padding: 0.55rem 0.75rem;
  border-radius: var(--p-border-radius-md);
  color: var(--p-text-muted-color);
  font-weight: 500;
  text-decoration: none;
  transition: background-color 0.15s, color 0.15s;
}
.nav-link .pi { font-size: 1rem; }
.nav-link:hover:not(.nav-link--disabled) {
  background: var(--app-raised);
  color: var(--p-text-color);
}
.nav-link--active {
  background: var(--p-highlight-background);
  color: var(--p-highlight-color);
  font-weight: 700;
}
.nav-link--active::before {
  content: '';
  position: absolute;
  inset-block: 0.5rem;
  inset-inline-start: -0.75rem;
  width: 3px;
  border-radius: 0 3px 3px 0;
  background: var(--beacon-amber);
}
:global(html[dir='rtl']) .nav-link--active::before { border-radius: 3px 0 0 3px; }
.nav-link--disabled {
  opacity: 0.5;
  cursor: not-allowed;
}

.icon-btn {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  width: 2.25rem;
  height: 2.25rem;
  border-radius: var(--p-border-radius-md);
  color: var(--p-text-color);
}
.icon-btn:hover { background: var(--app-raised); }

.account {
  display: flex;
  width: 100%;
  align-items: center;
  gap: 0.75rem;
  padding: 0.4rem 0.5rem;
  border-radius: var(--p-border-radius-md);
  transition: background-color 0.15s;
}
.account:hover { background: var(--app-raised); }

.seg {
  display: flex;
  flex-direction: column;
  align-items: center;
  gap: 0.15rem;
  padding: 0.4rem 0.25rem;
  border-radius: var(--p-border-radius-sm);
  font-size: 0.75rem;
  color: var(--p-text-muted-color);
}
.seg--on {
  background: var(--app-panel);
  color: var(--p-text-color);
  font-weight: 700;
  box-shadow: 0 1px 2px rgb(0 0 0 / 0.12);
}

.menu-row {
  display: flex;
  width: 100%;
  align-items: center;
  gap: 0.75rem;
  padding: 0.5rem 0.6rem;
  border-radius: var(--p-border-radius-md);
}
.menu-row:hover { background: var(--app-raised); }
</style>
