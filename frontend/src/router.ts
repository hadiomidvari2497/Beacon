import { createRouter, createWebHistory } from 'vue-router'
import type { MessageKey } from '@/i18n/messages'
import DashboardView from '@/views/DashboardView.vue'
import DevicesView from '@/views/DevicesView.vue'

declare module 'vue-router' {
  interface RouteMeta {
    titleKey?: MessageKey
  }
}

export const router = createRouter({
  history: createWebHistory(),
  routes: [
    { path: '/', name: 'dashboard', component: DashboardView, meta: { titleKey: 'nav.dashboard' } },
    { path: '/devices', name: 'devices', component: DevicesView, meta: { titleKey: 'nav.devices' } },
    { path: '/:pathMatch(.*)*', redirect: '/' },
  ],
})
