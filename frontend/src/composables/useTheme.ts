import { computed, ref, watchEffect } from 'vue'

export type ThemeMode = 'light' | 'dark' | 'system'

const STORAGE_KEY = 'beacon.theme'
const ORDER: ThemeMode[] = ['light', 'dark', 'system']

function readStored(): ThemeMode {
  try {
    const v = localStorage.getItem(STORAGE_KEY)
    if (v === 'light' || v === 'dark' || v === 'system') return v
  } catch {
    /* storage unavailable */
  }
  return 'system'
}

const media = window.matchMedia('(prefers-color-scheme: dark)')
const mode = ref<ThemeMode>(readStored())
const systemDark = ref(media.matches)
media.addEventListener('change', (e) => (systemDark.value = e.matches))

const isDark = computed(() => mode.value === 'dark' || (mode.value === 'system' && systemDark.value))

watchEffect(() => {
  document.documentElement.classList.toggle('app-dark', isDark.value)
})

export function useTheme() {
  function setMode(next: ThemeMode) {
    mode.value = next
    try {
      localStorage.setItem(STORAGE_KEY, next)
    } catch {
      /* ignore */
    }
  }
  function cycle() {
    setMode(ORDER[(ORDER.indexOf(mode.value) + 1) % ORDER.length]!)
  }
  return { mode, isDark, setMode, cycle }
}
