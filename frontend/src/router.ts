import { createRouter, createWebHistory } from 'vue-router'
import type { MessageKey } from '@/i18n/messages'
import { currentUser, initializeAuth } from '@/composables/useAuth'
import DashboardView from '@/views/DashboardView.vue'
import DevicesView from '@/views/DevicesView.vue'
import EventsView from '@/views/EventsView.vue'
import AgentDownloadsView from '@/views/AgentDownloadsView.vue'
import LoginView from '@/views/LoginView.vue'

declare module 'vue-router' {
  interface RouteMeta {
    titleKey?: MessageKey
    requiresAuth?: boolean
  }
}

export const router = createRouter({
  history: createWebHistory(),
  routes: [
    { path: '/login', name: 'login', component: LoginView, meta: { requiresAuth: false } },
    { path: '/', name: 'dashboard', component: DashboardView, meta: { titleKey: 'nav.dashboard', requiresAuth: true } },
    { path: '/devices', name: 'devices', component: DevicesView, meta: { titleKey: 'nav.devices', requiresAuth: true } },
    { path: '/events', name: 'events', component: EventsView, meta: { titleKey: 'nav.explorer', requiresAuth: true } },
    { path: '/agents', name: 'agents', component: AgentDownloadsView, meta: { titleKey: 'agents.title', requiresAuth: true } },
    { path: '/:pathMatch(.*)*', redirect: '/' },
  ],
})

router.beforeEach(async (to) => {
  await initializeAuth()

  if (to.meta.requiresAuth !== false && !currentUser.value) {
    return { name: 'login', query: { redirect: to.fullPath } }
  }

  if (to.name === 'login' && currentUser.value) {
    return { name: 'dashboard' }
  }

  return true
})
