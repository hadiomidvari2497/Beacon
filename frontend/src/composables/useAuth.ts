import { ref } from 'vue'

export interface AuthUser {
  id: number
  name: string
  email: string
  roles: string[]
}

const TOKEN_KEY = 'beacon.access_token'

/** Error thrown for any non-2xx API response; `status` lets views react to 403/422 without string matching. */
export class ApiError extends Error {
  constructor(
    public readonly status: number,
    message: string,
    public readonly errors?: Record<string, string[]>,
  ) {
    super(message)
    this.name = 'ApiError'
  }
}

export function hasRole(...roles: string[]): boolean {
  const mine = currentUser.value?.roles ?? []
  return roles.some((role) => mine.includes(role))
}

export const currentUser = ref<AuthUser | null>(null)
export const authReady = ref(false)

function readToken(): string | null {
  try {
    return sessionStorage.getItem(TOKEN_KEY)
  } catch {
    return null
  }
}

function saveToken(token: string | null): void {
  try {
    if (token) sessionStorage.setItem(TOKEN_KEY, token)
    else sessionStorage.removeItem(TOKEN_KEY)
  } catch {
    // Authentication remains unavailable if browser storage is disabled.
  }
}

async function api<T>(path: string, init: RequestInit = {}, token = readToken()): Promise<T> {
  const headers = new Headers(init.headers)
  headers.set('Accept', 'application/json')
  if (init.body) headers.set('Content-Type', 'application/json')
  if (token) headers.set('Authorization', `Bearer ${token}`)

  const response = await fetch(path, { ...init, headers })
  const payload = await response.json().catch(() => ({}))

  if (!response.ok) {
    if (response.status === 401 && token) {
      saveToken(null)
      currentUser.value = null
    }
    throw new ApiError(response.status, payload.message || `Request failed (${response.status})`, payload.errors)
  }

  return payload as T
}

export { api as apiRequest }

export async function downloadApiFile(path: string, filename: string): Promise<void> {
  const headers = new Headers({ Accept: 'application/octet-stream' })
  const token = readToken()
  if (token) headers.set('Authorization', `Bearer ${token}`)

  const response = await fetch(path, { headers })
  if (!response.ok) {
    const payload = await response.json().catch(() => ({}))
    if (response.status === 401) {
      saveToken(null)
      currentUser.value = null
    }
    throw new Error(payload.message || `Download failed (${response.status})`)
  }

  const blob = await response.blob()
  const url = URL.createObjectURL(blob)
  const link = document.createElement('a')
  link.href = url
  link.download = filename
  document.body.appendChild(link)
  link.click()
  link.remove()
  window.setTimeout(() => URL.revokeObjectURL(url), 1000)
}

export async function login(email: string, password: string): Promise<void> {
  const result = await api<{ access_token: string; user: AuthUser }>(
    '/api/auth/login',
    {
      method: 'POST',
      body: JSON.stringify({ email, password, token_name: 'beacon-web' }),
    },
    null,
  )

  saveToken(result.access_token)
  currentUser.value = result.user
  authReady.value = true
}

let initialization: Promise<void> | null = null

export function initializeAuth(): Promise<void> {
  if (authReady.value) return Promise.resolve()
  if (initialization) return initialization

  initialization = (async () => {
    const token = readToken()
    if (!token) {
      currentUser.value = null
      authReady.value = true
      return
    }

    try {
      const result = await api<{ user: AuthUser }>('/api/auth/me')
      currentUser.value = result.user
    } catch {
      saveToken(null)
      currentUser.value = null
    } finally {
      authReady.value = true
      initialization = null
    }
  })()

  return initialization
}

export async function logout(): Promise<void> {
  try {
    if (readToken()) {
      await api<{ message: string }>('/api/auth/logout', { method: 'POST' })
    }
  } catch {
    // Always clear the local session, even when the API is unreachable.
  } finally {
    saveToken(null)
    currentUser.value = null
    authReady.value = true
  }
}
