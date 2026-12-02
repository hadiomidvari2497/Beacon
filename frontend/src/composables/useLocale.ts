import { computed, ref, watchEffect } from 'vue'
import { messages, type MessageKey, type Locale } from '@/i18n/messages'

const STORAGE_KEY = 'beacon.locale'

function readStored(): Locale {
  try {
    return localStorage.getItem(STORAGE_KEY) === 'en' ? 'en' : 'fa'
  } catch {
    return 'fa'
  }
}

const locale = ref<Locale>(readStored())
const dir = computed(() => (locale.value === 'fa' ? 'rtl' : 'ltr'))

watchEffect(() => {
  const el = document.documentElement
  el.lang = locale.value
  el.dir = dir.value
})

export function useLocale() {
  function setLocale(next: Locale) {
    locale.value = next
    try {
      localStorage.setItem(STORAGE_KEY, next)
    } catch {
      /* ignore */
    }
  }
  function toggle() {
    setLocale(locale.value === 'fa' ? 'en' : 'fa')
  }
  function t(key: MessageKey): string {
    return messages[locale.value][key]
  }
  /** Locale-aware numbers (Persian digits in fa). */
  function n(value: number, opts?: Intl.NumberFormatOptions): string {
    return new Intl.NumberFormat(locale.value === 'fa' ? 'fa-IR' : 'en-US', opts).format(value)
  }
  /** Relative time like "۳ دقیقه پیش". */
  function ago(date: Date | string | null): string {
    if (!date) return '—'
    const diff = (new Date(date).getTime() - Date.now()) / 1000
    const rtf = new Intl.RelativeTimeFormat(locale.value === 'fa' ? 'fa' : 'en', { numeric: 'auto' })
    const abs = Math.abs(diff)
    if (abs < 60) return rtf.format(Math.round(diff), 'second')
    if (abs < 3600) return rtf.format(Math.round(diff / 60), 'minute')
    if (abs < 86400) return rtf.format(Math.round(diff / 3600), 'hour')
    return rtf.format(Math.round(diff / 86400), 'day')
  }
  return { locale, dir, setLocale, toggle, t, n, ago }
}
