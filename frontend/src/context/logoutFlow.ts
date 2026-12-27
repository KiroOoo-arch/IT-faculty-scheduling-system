export type LogoutFetch = (
  input: string,
  init?: RequestInit,
) => Promise<Pick<Response, 'ok' | 'status'>>

export type LogoutResult = {
  attempted: boolean
  revoked: boolean
  status: number | null
  error?: string
}

export type RevokeAndClearSessionOptions = {
  apiBaseUrl: string
  token: string | null
  fetchImpl: LogoutFetch
  onLogoutStart?: () => void
  clearSession: () => void
  onRevocationError?: (result: LogoutResult) => void
}

export type LogoutCoordinatorOptions = Omit<RevokeAndClearSessionOptions, 'token'>

/**
 * Exclude login and logout endpoints from the global 401 session-expiry
 * interceptor:
 * - `/login` returns 401 for bad credentials and must not redirect-loop.
 * - `/logout` is already clearing local state in its own `finally` block,
 *   so an already-expired token returning 401 must not trigger a duplicate
 *   session cleanup or redirect race.
 */
export function shouldInterceptUnauthorized(url: string): boolean {
  const path = url.split(/[?#]/, 1)[0]
  return !path.endsWith('/login') && !path.endsWith('/logout')
}

function sanitizeErrorMessage(err: unknown, activeToken: string): string {
  if (!(err instanceof Error)) {
    return 'Logout request failed'
  }
  if (activeToken !== '' && err.message.includes(activeToken)) {
    return err.name || 'Logout request failed'
  }
  return err.message || err.name || 'Logout request failed'
}

/**
 * Revoke the active Sanctum personal access token on the backend while it is
 * still available, then unconditionally complete local session cleanup.
 *
 * Ordering guarantees:
 * 1. `onLogoutStart()` runs synchronously before the network call so any
 *    in-flight authenticated requests (such as `/me`) are aborted/invalidated
 *    and cannot restore local state after logout begins.
 * 2. When a non-empty token is present, `POST ${apiBaseUrl}/logout` is called
 *    with `Authorization: Bearer <token>`.
 * 3. Non-OK HTTP statuses and network failures are reported via
 *    `onRevocationError` and returned with `revoked: false` (never silently
 *    misreported as successful server revocation).
 * 4. `clearSession()` always runs in `finally`, even if revocation fails, so a
 *    network or server error never traps the user in a logged-in UI.
 */
export async function revokeAndClearSession(
  options: RevokeAndClearSessionOptions,
): Promise<LogoutResult> {
  const activeToken = options.token?.trim() ?? ''
  let fetchAttempted = false
  let shouldNotifyError = false
  let result: LogoutResult = {
    attempted: false,
    revoked: false,
    status: null,
  }

  try {
    options.onLogoutStart?.()

    if (activeToken !== '') {
      fetchAttempted = true
      result = {
        attempted: true,
        revoked: false,
        status: null,
      }

      const response = await options.fetchImpl(`${options.apiBaseUrl}/logout`, {
        method: 'POST',
        headers: {
          Authorization: `Bearer ${activeToken}`,
          Accept: 'application/json',
        },
      })

      result = {
        attempted: true,
        revoked: response.ok,
        status: response.status,
      }

      shouldNotifyError = !response.ok
    }
  } catch (err) {
    result = {
      attempted: fetchAttempted,
      revoked: false,
      status: null,
      error: sanitizeErrorMessage(err, activeToken),
    }
    shouldNotifyError = true
  } finally {
    if (shouldNotifyError) {
      options.onRevocationError?.(result)
    }
    options.clearSession()
  }

  return result
}

/**
 * Single-flight logout coordinator shared across all logout triggers in
 * `AuthProvider`. Overlapping or double-clicked logout calls share the same
 * in-flight promise instead of sending duplicate `POST /api/logout` requests.
 */
export function createLogoutCoordinator(
  options: LogoutCoordinatorOptions,
): (token: string | null) => Promise<LogoutResult> {
  let inFlight: Promise<LogoutResult> | null = null

  return function runLogout(token: string | null): Promise<LogoutResult> {
    if (inFlight) {
      return inFlight
    }

    const pending = revokeAndClearSession({
      apiBaseUrl: options.apiBaseUrl,
      token,
      fetchImpl: options.fetchImpl,
      onLogoutStart: options.onLogoutStart,
      clearSession: options.clearSession,
      onRevocationError: options.onRevocationError,
    }).finally(() => {
      inFlight = null
    })

    inFlight = pending
    return pending
  }
}
