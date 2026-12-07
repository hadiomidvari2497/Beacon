<script setup lang="ts">
import { ref } from 'vue'
import { useRouter } from 'vue-router'
import BeaconLogo from '@/components/BeaconLogo.vue'
import { useLocale } from '@/composables/useLocale'
import { login } from '@/composables/useAuth'

const router = useRouter()
const { locale, toggle: toggleLocale } = useLocale()
const email = ref('')
const password = ref('')
const loading = ref(false)
const error = ref('')

const copy = {
  fa: {
    title: 'ورود به Beacon',
    subtitle: 'برای ادامه، وارد حساب کاربری خود شوید.',
    email: 'ایمیل',
    password: 'رمز عبور',
    submit: 'ورود',
    submitting: 'در حال ورود…',
    invalid: 'ایمیل یا رمز عبور صحیح نیست.',
    failed: 'ورود انجام نشد. اتصال سرور را بررسی کنید.',
    language: 'English',
    footer: 'سامانه مدیریت و پایش لاگ',
  },
  en: {
    title: 'Sign in to Beacon',
    subtitle: 'Sign in to continue to your workspace.',
    email: 'Email address',
    password: 'Password',
    submit: 'Sign in',
    submitting: 'Signing in…',
    invalid: 'The email or password is incorrect.',
    failed: 'Sign-in failed. Check the server connection.',
    language: 'فارسی',
    footer: 'Log management and monitoring',
  },
}

async function submit() {
  error.value = ''
  loading.value = true
  try {
    await login(email.value.trim(), password.value)
    await router.replace('/')
  } catch (cause) {
    const message = cause instanceof Error ? cause.message : ''
    error.value = message.includes('credentials') || message.includes('422')
      ? copy[locale.value].invalid
      : copy[locale.value].failed
  } finally {
    loading.value = false
  }
}
</script>

<template>
  <main class="flex min-h-screen items-center justify-center bg-(--app-bg) px-4 py-10">
    <section class="w-full max-w-md">
      <div class="mb-8 flex items-center justify-between">
        <BeaconLogo />
        <button
          type="button"
          class="rounded-lg px-3 py-2 text-sm font-medium text-(--app-muted) hover:bg-(--app-border)"
          @click="toggleLocale"
        >
          <i class="pi pi-globe me-2" />{{ copy[locale].language }}
        </button>
      </div>

      <div class="panel p-6 shadow-sm sm:p-8">
        <div class="mb-7">
          <div class="mb-4 flex size-12 items-center justify-center rounded-2xl bg-amber-500/10 text-amber-500">
            <i class="pi pi-shield text-xl" />
          </div>
          <h1 class="text-2xl font-bold tracking-tight">{{ copy[locale].title }}</h1>
          <p class="mt-2 text-sm text-(--app-muted)">{{ copy[locale].subtitle }}</p>
        </div>

        <form class="space-y-5" @submit.prevent="submit">
          <div>
            <label for="email" class="mb-2 block text-sm font-medium">{{ copy[locale].email }}</label>
            <input
              id="email"
              v-model="email"
              type="email"
              autocomplete="username"
              required
              autofocus
              class="w-full rounded-xl border border-(--app-border) bg-(--app-bg) px-4 py-3 outline-none transition focus:border-amber-500 focus:ring-2 focus:ring-amber-500/20"
              dir="ltr"
            >
          </div>

          <div>
            <label for="password" class="mb-2 block text-sm font-medium">{{ copy[locale].password }}</label>
            <input
              id="password"
              v-model="password"
              type="password"
              autocomplete="current-password"
              required
              class="w-full rounded-xl border border-(--app-border) bg-(--app-bg) px-4 py-3 outline-none transition focus:border-amber-500 focus:ring-2 focus:ring-amber-500/20"
              dir="ltr"
            >
          </div>

          <p v-if="error" role="alert" class="rounded-lg border border-red-500/30 bg-red-500/10 px-3 py-2 text-sm text-red-500">
            {{ error }}
          </p>

          <button
            type="submit"
            :disabled="loading || !email || !password"
            class="flex w-full items-center justify-center gap-2 rounded-xl bg-amber-500 px-4 py-3 font-semibold text-slate-950 transition hover:bg-amber-400 disabled:cursor-not-allowed disabled:opacity-60"
          >
            <i v-if="loading" class="pi pi-spin pi-spinner" />
            {{ loading ? copy[locale].submitting : copy[locale].submit }}
          </button>
        </form>
      </div>

      <p class="mt-6 text-center text-xs text-(--app-muted)">{{ copy[locale].footer }}</p>
    </section>
  </main>
</template>
