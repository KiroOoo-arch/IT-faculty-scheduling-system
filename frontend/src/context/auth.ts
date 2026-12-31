import { createContext, useContext } from 'react'
import { shouldInterceptUnauthorized } from './logoutFlow'

/**
 * The shared session module: the context object, its hook, the API base URL,
 * the CSRF-aware HTTP client (`apiFetch`), and the fetch interceptor that
 * centralizes token expiry. The provider component itself lives in
 * `AuthProvider.tsx` so Vite Fast Refresh stays clean.
 *
 * Same-origin by default: the dev server proxies `/api` and `/sanctum` to the
 * Laravel host (see `vite.config.ts`), keeping Sanctum's session and XSRF
 * cookies first-party. Deployments serving the SPA from another host set
 * `VITE_API_BASE_URL` at build time.
 */
export const API_BASE_URL = import.meta.env.VITE_API_BASE_URL ?? '/api'

/**
 * Sanctum's CSRF bootstrap endpoint, next to the API base.
 * `http://host/api` → `http://host/sanctum/csrf-cookie`; `/api` → `/sanctum/csrf-cookie`.
 */
export const CSRF_COOKIE_URL = API_BASE_URL.startsWith('http')
  ? `${API_BASE_URL.replace(/\/api\/?$/, '')}/sanctum/csrf-cookie`
  : '/sanctum/csrf-cookie'

export type User = {
  id: number
  name: string
  email: string
  role: string
}

/**
 * Where the sign-in actually stands.
 *
 * `challengePending` is a real state, not a loading flag: the password was
 * accepted but the account's second factor has not been presented yet, so there
 * is no token and no session. `restricted` means the account holds a token the
 * server accepts only for MFA enrollment — business routes answer 403 to it.
 * `authResolving` is the reload case: a stored token exists and the provider
 * is asking the server what state it is in.
 */
export type AuthStatus =
  | 'authResolving'
  | 'signedOut'
  | 'challengePending'
  | 'restricted'
  | 'authenticated'

/**
 * What `login()` produced. A 200 is not proof of a session: an MFA-enrolled
 * account gets a challenge instead of a token.
 */
export type LoginOutcome =
  | { kind: 'challenge'; expiresIn: number }
  | { kind: 'restricted' }
  | { kind: 'authenticated' }

type AuthContextType = {
  user: User | null
  token: string | null
  status: AuthStatus
  /** True while the account holds only the enrollment-scoped token. */
  restricted: boolean
  login: (email: string, password: string) => Promise<LoginOutcome>
  /** Exchanges the pending challenge plus a code for a real session. */
  verifyMfa: (code: string, useRecoveryCode?: boolean) => Promise<void>
  /** Abandon a pending challenge ("start over" on the verification step). */
  cancelChallenge: () => void
  /** Deduplicated server logout with abort of in-flight profile checks. */
  logout: () => Promise<void>
  /**
   * Drop a session the server has already revoked (completed enrollment or a
   * disabled second factor) without calling logout against a dead token.
   */
  endRevokedSession: () => void
}

export const AuthContext = createContext<AuthContextType | null>(null)

// Clear the persisted session; on an expired token a hard redirect to /login
// follows, so no page lingers showing empty tables as though the database were
// empty.
export function clearStoredSession() {
  localStorage.removeItem('token')
  localStorage.removeItem('user')
}

export function redirectToLogin() {
  if (window.location.pathname !== '/login') {
    window.location.assign('/login')
  }
}

/** One cookie, by name. The XSRF-TOKEN cookie is deliberately readable by JS. */
function readCookie(name: string): string | null {
  if (typeof document === 'undefined') return null
  const match = document.cookie.match(new RegExp('(^|;\\s*)' + name + '=([^;]*)'))
  return match ? decodeURIComponent(match[2]) : null
}

let csrfPrimed: Promise<void> | null = null

/**
 * Ask Sanctum for a fresh XSRF-TOKEN cookie.
 *
 * The response body is empty; the cookie is the point. A cached promise keeps a
 * burst of parallel mutations from firing several bootstraps, and any failure or
 * 419 clears it so the next attempt really re-initialises.
 */
export function ensureCsrfCookie(force = false): Promise<void> {
  if (force) csrfPrimed = null

  if (!csrfPrimed) {
    csrfPrimed = window
      .fetch(CSRF_COOKIE_URL, { credentials: 'include', headers: { Accept: 'application/json' } })
      .then((response) => {
        if (!response.ok) throw new Error('csrf-unavailable')
      })
      .catch((error: unknown) => {
        csrfPrimed = null
        throw error
      })
  }

  return csrfPrimed
}

const SAFE_METHODS = ['GET', 'HEAD', 'OPTIONS']

/**
 * The app's HTTP client.
 *
 * Every call is credentialed, and every state-changing call carries Sanctum's
 * XSRF token header. A 419 means the token was missing or stale — the cookie is
 * re-initialised once and the request replayed (bounded to one retry, never a
 * loop). The replay keeps the caller's payload, so a pending MFA challenge/code
 * is retried rather than discarded.
 */
export async function apiFetch(input: RequestInfo | URL, init: RequestInit = {}): Promise<Response> {
  const method = (init.method ?? 'GET').toUpperCase()
  const unsafe = !SAFE_METHODS.includes(method)

  async function send(): Promise<Response> {
    const headers = new Headers(init.headers)

    if (!headers.has('Accept')) headers.set('Accept', 'application/json')

    if (unsafe) {
      const xsrfToken = readCookie('XSRF-TOKEN')
      if (xsrfToken) headers.set('X-XSRF-TOKEN', xsrfToken)
    }

    return window.fetch(input, { ...init, headers, credentials: 'include' })
  }

  if (unsafe && !readCookie('XSRF-TOKEN')) {
    await ensureCsrfCookie()
  }

  let response = await send()

  if (unsafe && response.status === 419) {
    await ensureCsrfCookie(true)
    response = await send()
  }

  return response
}

// Centralized token-expiry handling. Every API call goes through `window.fetch`,
// so one interceptor covers all of them. Installed at module load so child page
// effects after a hard reload are covered too.
//
// 403 is deliberately left alone: EnsureUserIsAdmin answers 403 for a
// restricted account, and that token is needed to reach MFA enrollment.
// Both `/login` and `/logout` are excluded via Track A's
// `shouldInterceptUnauthorized(url)`.
function installSessionExpiryInterceptor() {
  if (typeof window === 'undefined') return

  const global = window as typeof window & { __authInterceptorInstalled?: boolean }
  if (global.__authInterceptorInstalled) return
  global.__authInterceptorInstalled = true

  const originalFetch = window.fetch.bind(window)

  window.fetch = async (input: RequestInfo | URL, init?: RequestInit) => {
    const response = await originalFetch(input, init)

    if (response.status === 401) {
      const url =
        typeof input === 'string'
          ? input
          : input instanceof Request
            ? input.url
            : String(input)

      if (shouldInterceptUnauthorized(url)) {
        clearStoredSession()
        redirectToLogin()
      }
    }

    return response
  }
}

installSessionExpiryInterceptor()

export function useAuth() {
  const ctx = useContext(AuthContext)
  if (!ctx) throw new Error('useAuth must be used within AuthProvider')
  return ctx
}

export { API_BASE_URL as default }
