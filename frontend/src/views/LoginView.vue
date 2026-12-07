<script setup lang="ts">
import { computed, ref } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import BeaconLogo from '@/components/BeaconLogo.vue'
import { ApiError, login } from '@/composables/useAuth'
import { useLocale } from '@/composables/useLocale'
import { useTheme } from '@/composables/useTheme'

const router = useRouter()
const route = useRoute()
const { t, toggle: toggleLocale } = useLocale()
const { isDark, setMode } = useTheme()

const email = ref('')
const password = ref('')
const reveal = ref(false)
const loading = ref(false)
const error = ref('')

const canSubmit = computed(() => !loading.value && email.value.trim() !== '' && password.value !== '')

async function submit() {
  if (!canSubmit.value) return
  error.value = ''
  loading.value = true
  try {
    await login(email.value.trim(), password.value)
    const target = typeof route.query.redirect === 'string' && route.query.redirect.startsWith('/') ? route.query.redirect : '/'
    await router.replace(target)
  } catch (cause) {
    if (cause instanceof ApiError && cause.status === 429) error.value = t('login.throttled')
    else if (cause instanceof ApiError && (cause.status === 422 || cause.status === 401)) error.value = t('login.invalid')
    else error.value = t('login.failed')
  } finally {
    loading.value = false
  }
}
</script>

<template>
  <main class="grid min-h-screen lg:grid-cols-[minmax(0,1.1fr)_minmax(0,1fr)]">
    <!-- Brand side: always the dark harbor, in both themes -->
    <section class="brand relative hidden overflow-hidden lg:flex lg:flex-col lg:justify-between lg:p-12" aria-hidden="false">
      <BeaconLogo :size="34" class="relative z-10 text-white" />

      <svg class="radar" viewBox="0 0 600 600" aria-hidden="true">
        <defs>
          <linearGradient id="login-sweep" x1="0" y1="0" x2="1" y2="1">
            <stop offset="0%" stop-color="#ffb627" stop-opacity="0" />
            <stop offset="100%" stop-color="#ffb627" stop-opacity=".38" />
          </linearGradient>
        </defs>
        <g fill="none" stroke="#7fe3d8" stroke-opacity=".16" stroke-width="1.5">
          <circle cx="300" cy="300" r="90" />
          <circle cx="300" cy="300" r="170" />
          <circle cx="300" cy="300" r="250" />
          <circle cx="300" cy="300" r="330" />
          <path d="M300 -30V630M-30 300H630" stroke-opacity=".08" />
        </g>
        <g class="beacon-sweep">
          <path d="M300 300 L300 -30 A330 330 0 0 1 585 135 Z" fill="url(#login-sweep)" />
        </g>
        <circle cx="300" cy="300" r="9" fill="#ffb627" />
        <circle cx="300" cy="300" r="22" fill="none" stroke="#ffb627" stroke-opacity=".5" stroke-width="2" />
      </svg>

      <div class="relative z-10 max-w-lg">
        <h2 class="text-[2rem] font-extrabold leading-snug text-white">{{ t('login.headline') }}</h2>
        <p class="mt-4 text-[1.0625rem] leading-8 text-[#a9c5c4]">{{ t('login.lede') }}</p>
      </div>
    </section>

    <section class="flex flex-col bg-(--app-bg) px-6 py-6 sm:px-12">
      <div class="flex items-center justify-between">
        <BeaconLogo :size="28" class="lg:invisible" />
        <div class="flex items-center gap-1">
          <button type="button" class="tool" :aria-label="isDark ? t('top.theme.light') : t('top.theme.dark')" @click="setMode(isDark ? 'light' : 'dark')">
            <i class="pi" :class="isDark ? 'pi-sun' : 'pi-moon'" aria-hidden="true" />
          </button>
          <button type="button" class="tool px-3" @click="toggleLocale">
            <i class="pi pi-globe me-2" aria-hidden="true" />{{ t('top.langSwitch') }}
          </button>
        </div>
      </div>

      <div class="flex flex-1 items-center justify-center">
        <form class="w-full max-w-sm" novalidate @submit.prevent="submit">
          <h1 class="text-[1.75rem] font-extrabold tracking-tight">{{ t('login.title') }}</h1>
          <p class="mt-1.5 text-(--app-muted)">{{ t('login.subtitle') }}</p>

          <div class="mt-8 space-y-5">
            <div>
              <label for="email" class="mb-1.5 block text-sm font-semibold">{{ t('login.email') }}</label>
              <input
                id="email"
                v-model="email"
                type="email"
                inputmode="email"
                autocomplete="username"
                required
                autofocus
                dir="ltr"
                class="field"
              >
            </div>

            <div>
              <label for="password" class="mb-1.5 block text-sm font-semibold">{{ t('login.password') }}</label>
              <div class="relative">
                <input
                  id="password"
                  v-model="password"
                  :type="reveal ? 'text' : 'password'"
                  autocomplete="current-password"
                  required
                  dir="ltr"
                  class="field pe-11"
                >
                <button
                  type="button"
                  class="absolute inset-y-0 end-0 flex w-11 items-center justify-center text-(--app-muted) hover:text-(--p-text-color)"
                  :aria-label="reveal ? t('login.hide') : t('login.show')"
                  :aria-pressed="reveal"
                  @click="reveal = !reveal"
                >
                  <i class="pi" :class="reveal ? 'pi-eye-slash' : 'pi-eye'" aria-hidden="true" />
                </button>
              </div>
            </div>

            <p v-if="error" role="alert" class="flex items-start gap-2 rounded-lg border border-(--bad)/35 bg-(--bad)/10 px-3 py-2.5 text-sm text-(--bad)">
              <i class="pi pi-exclamation-circle mt-1" aria-hidden="true" />
              <span>{{ error }}</span>
            </p>

            <button type="submit" :disabled="!canSubmit" class="submit">
              <i v-if="loading" class="pi pi-spin pi-spinner" aria-hidden="true" />
              {{ loading ? t('login.submitting') : t('login.submit') }}
            </button>
          </div>
        </form>
      </div>

      <p class="text-center text-xs text-(--app-muted)">{{ t('app.tagline') }}</p>
    </section>
  </main>
</template>

<style scoped>
.brand {
  background:
    radial-gradient(120% 90% at 20% 0%, #0f2b30 0%, transparent 60%),
    #07161a;
}
.radar {
  position: absolute;
  width: 46rem;
  max-width: none;
  overflow: visible;
  inset-inline-end: -14rem;
  top: 50%;
  transform: translateY(-46%);
}

.field {
  width: 100%;
  border: 1px solid var(--app-border);
  border-radius: var(--p-border-radius-md);
  background: var(--app-panel);
  padding: 0.7rem 0.9rem;
  color: var(--p-text-color);
  transition: border-color 0.15s, box-shadow 0.15s;
}
.field:hover { border-color: var(--p-surface-400); }
.field:focus {
  outline: none;
  border-color: var(--p-primary-color);
  box-shadow: 0 0 0 3px color-mix(in srgb, var(--p-primary-color) 22%, transparent);
}

.submit {
  display: flex;
  width: 100%;
  align-items: center;
  justify-content: center;
  gap: 0.5rem;
  border-radius: var(--p-border-radius-md);
  background: var(--p-primary-color);
  padding: 0.75rem 1rem;
  font-weight: 700;
  color: var(--p-primary-contrast-color);
  transition: background-color 0.15s, opacity 0.15s;
}
.submit:hover:not(:disabled) { background: var(--p-primary-hover-color); }
.submit:disabled { opacity: 0.5; cursor: not-allowed; }

.tool {
  display: inline-flex;
  height: 2.25rem;
  min-width: 2.25rem;
  align-items: center;
  justify-content: center;
  border-radius: var(--p-border-radius-md);
  font-size: 0.875rem;
  color: var(--p-text-muted-color);
}
.tool:hover { background: var(--app-raised); color: var(--p-text-color); }
</style>
