import { createRouter, createWebHistory } from 'vue-router'
import type { MessageKey } from '@/i18n/messages'
import { currentUser, hasRole, initializeAuth } from '@/composables/useAuth'

declare module 'vue-router' {
  interface RouteMeta {
    titleKey?: MessageKey
    requiresAuth?: boolean
    /** Roles allowed to open the page; omitted means any signed-in user. */
    roles?: string[]
  }
}

export const router = createRouter({
  history: createWebHistory(),
  routes: [
    { path: '/login', name: 'login', component: () => import('@/views/LoginView.vue'), meta: { requiresAuth: false } },
    { path: '/', name: 'dashboard', component: () => import('@/views/DashboardView.vue'), meta: { titleKey: 'nav.dashboard', requiresAuth: true } },
    {
      path: '/network',
      name: 'network',
      component: () => import('@/views/NetworkView.vue'),
      meta: { titleKey: 'nav.network', requiresAuth: true },
    },
    { path: '/alerts', name: 'alerts', component: () => import('@/views/AlertsView.vue'), meta: { titleKey: 'alerts.title', requiresAuth: true } },
    { path: '/agents', name: 'agents', component: () => import('@/views/AgentDownloadsView.vue'), meta: { titleKey: 'agents.title', requiresAuth: true } },
    { path: '/events', name: 'events', component: () => import('@/views/EventsView.vue'), meta: { titleKey: 'nav.explorer', requiresAuth: true } },
    {
      path: '/devices',
      name: 'devices',
      component: () => import('@/views/DevicesView.vue'),
      meta: { titleKey: 'nav.devices', requiresAuth: true, roles: ['admin', 'operator'] },
    },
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

  if (to.meta.roles && !hasRole(...to.meta.roles)) {
    return { name: 'dashboard' }
  }

  return true
})
