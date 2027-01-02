import { useCallback, useEffect, useRef, useState, type ReactNode } from 'react'
import {
  API_BASE_URL,
  AuthContext,
  apiFetch,
  clearStoredSession,
  redirectToLogin,
  type AuthStatus,
  type LoginOutcome,
  type User,
} from './auth'
import { createLogoutCoordinator, type LogoutResult } from './logoutFlow'

/** A failed verification, carrying what the UI needs to react correctly. */
export type MfaError = Error & {
  status?: number
  /** The server's Retry-After header, in seconds, or null when absent. */
  retryAfter?: number | null
  /** The challenge is gone: the person has to sign in again. */
  challengeEnded?: boolean
}

function mfaError(message: string, status?: number, retryAfter?: number | null, challengeEnded = false): MfaError {
  const error = new Error(message) as MfaError
  error.status = status
  error.retryAfter = retryAfter ?? null
  error.challengeEnded = challengeEnded
  return error
}

/**
 * The signed-in account, its token and the exact stage of the sign-in.
 *
 * Merges Canonical's MFA two-step state machine with Track A's single-flight
 * `logoutFlow` coordinator (`createLogoutCoordinator`, synchronous `/me` and
 * `/mfa/status` abort via `sessionEpochRef` / `meAbortRef`, and deduplication).
 *
 *   signedOut -> challengePending -> authenticated   (enrolled administrator)
 *   signedOut -> restricted -> (enrollment) -> signedOut
 *
 * The MFA challenge lives strictly in `challengeRef` (memory only) and is never
 * written to storage, the URL, or logs.
 */
export function AuthProvider({ children }: { children: ReactNode }) {
  const [token, setToken] = useState<string | null>(localStorage.getItem('token'))
  const [user, setUser] = useState<User | null>(() => {
    const saved = localStorage.getItem('user')
    return saved ? JSON.parse(saved) : null
  })
  const [status, setStatus] = useState<AuthStatus>(() =>
    localStorage.getItem('token') ? 'authResolving' : 'signedOut',
  )
  const [restricted, setRestricted] = useState(false)

  // Memory-only pending MFA challenge token.
  const challengeRef = useRef<string | null>(null)
  const sessionEpochRef = useRef(0)
  const meAbortRef = useRef<AbortController | null>(null)
  const logoutCoordinatorRef = useRef<((activeToken: string | null) => Promise<LogoutResult>) | null>(null)

  const clearSessionState = useCallback(() => {
    clearStoredSession()
    challengeRef.current = null
    setToken(null)
    setUser(null)
    setRestricted(false)
    setStatus('signedOut')
  }, [])

  const clearSessionAndRedirect = useCallback(() => {
    clearSessionState()
    redirectToLogin()
  }, [clearSessionState])

  // Reload path: a stored token says nothing about whether the second factor is
  // enrolled, so ask the server. Any error fails closed to signedOut.
  useEffect(() => {
    if (status !== 'authResolving') return

    const stored = token
    let cancelled = false
    if (!stored) {
      queueMicrotask(() => {
        if (!cancelled) setStatus('signedOut')
      })
      return () => {
        cancelled = true
      }
    }

    const epoch = sessionEpochRef.current
    const controller = new AbortController()
    meAbortRef.current = controller

    ;(async () => {
      try {
        const meResponse = await apiFetch(`${API_BASE_URL}/me`, {
          headers: { Authorization: `Bearer ${stored}`, Accept: 'application/json' },
          signal: controller.signal,
        })

        if (cancelled || sessionEpochRef.current !== epoch) return

        if (!meResponse.ok) {
          clearSessionState()
          return
        }

        const me = await meResponse.json()
        if (cancelled || sessionEpochRef.current !== epoch) return
        setUser(me)
        localStorage.setItem('user', JSON.stringify(me))

        const mfaResponse = await apiFetch(`${API_BASE_URL}/mfa/status`, {
          headers: { Authorization: `Bearer ${stored}`, Accept: 'application/json' },
          signal: controller.signal,
        })

        if (cancelled || sessionEpochRef.current !== epoch) return

        if (!mfaResponse.ok) {
          clearSessionState()
          return
        }

        const mfa = await mfaResponse.json()
        if (cancelled || sessionEpochRef.current !== epoch) return
        const enrolled = mfa?.mfa_enabled === true
        setRestricted(!enrolled)
        setStatus(enrolled ? 'authenticated' : 'restricted')
      } catch {
        if (!cancelled && sessionEpochRef.current === epoch) {
          clearSessionState()
        }
      } finally {
        if (meAbortRef.current === controller) {
          meAbortRef.current = null
        }
      }
    })()

    return () => {
      cancelled = true
      controller.abort()
      if (meAbortRef.current === controller) {
        meAbortRef.current = null
      }
    }
  }, [status, token, clearSessionState])

  const login = useCallback(async (email: string, password: string): Promise<LoginOutcome> => {
    const epoch = ++sessionEpochRef.current
    const response = await apiFetch(`${API_BASE_URL}/login`, {
      method: 'POST',
      headers: {
        'Content-Type': 'application/json',
        Accept: 'application/json',
      },
      body: JSON.stringify({ email, password }),
    })

    const data = await response.json().catch(() => ({}))

    if (!response.ok) {
      const message =
        response.status === 419
          ? 'Your security token could not be established. Please try signing in again.'
          : data?.message || 'Login failed'
      throw mfaError(message, response.status)
    }

    if (sessionEpochRef.current !== epoch) {
      throw mfaError('Sign-in was superseded. Please try again.', 409)
    }

    // A 200 without a token is a challenge, never a session.
    if (data?.mfa_required === true && typeof data?.challenge === 'string') {
      challengeRef.current = data.challenge
      setRestricted(false)
      setToken(null)
      setUser(null)
      setStatus('challengePending')
      return { kind: 'challenge', expiresIn: typeof data.expires_in === 'number' ? data.expires_in : 300 }
    }

    if (typeof data?.token !== 'string' || !data?.user) {
      throw mfaError('The server did not return a usable session. Please try again.')
    }

    localStorage.setItem('token', data.token)
    localStorage.setItem('user', JSON.stringify(data.user))
    setToken(data.token)
    setUser(data.user)

    // Unenrolled administrators get a token accepted only for enrollment.
    const isRestricted = data.restricted === true || data.mfa_enrolled === false
    setRestricted(isRestricted)
    setStatus(isRestricted ? 'restricted' : 'authenticated')

    return { kind: isRestricted ? 'restricted' : 'authenticated' }
  }, [])

  const verifyMfa = useCallback(
    async (code: string, useRecoveryCode = false): Promise<void> => {
      const challenge = challengeRef.current

      if (!challenge) {
        setStatus('signedOut')
        throw mfaError('Your sign-in challenge has expired. Please sign in again.', 422, null, true)
      }

      const epoch = sessionEpochRef.current
      const response = await apiFetch(`${API_BASE_URL}/mfa/verify`, {
        method: 'POST',
        headers: {
          'Content-Type': 'application/json',
          Accept: 'application/json',
        },
        body: JSON.stringify({
          challenge,
          code,
          ...(useRecoveryCode ? { use_recovery_code: true } : {}),
        }),
      })

      const data = await response.json().catch(() => ({}))

      if (sessionEpochRef.current !== epoch) {
        return
      }

      if (!response.ok) {
        const message: string =
          response.status === 419
            ? 'Your security token expired. The code was not submitted — please try again.'
            : data?.message || 'Verification failed.'
        const retryAfterHeader = response.headers.get('Retry-After')
        const retryAfter = retryAfterHeader ? Number(retryAfterHeader) : null

        const challengeEnded =
          (response.status === 422 && /expired|please log in again|invalid challenge/i.test(message)) ||
          (response.status === 429 && /too many attempts/i.test(message))

        if (challengeEnded) {
          challengeRef.current = null
          setStatus('signedOut')
        }

        throw mfaError(message, response.status, Number.isFinite(retryAfter) ? retryAfter : null, challengeEnded)
      }

      if (typeof data?.token !== 'string' || !data?.user) {
        challengeRef.current = null
        setStatus('signedOut')
        throw mfaError('The server did not return a usable session. Please sign in again.', 500, null, true)
      }

      challengeRef.current = null
      localStorage.setItem('token', data.token)
      localStorage.setItem('user', JSON.stringify(data.user))
      setToken(data.token)
      setUser(data.user)
      setRestricted(false)
      setStatus('authenticated')
    },
    [],
  )

  const cancelChallenge = useCallback(() => {
    sessionEpochRef.current += 1
    challengeRef.current = null
    setStatus('signedOut')
  }, [])

  const logout = useCallback((): Promise<void> => {
    if (!logoutCoordinatorRef.current) {
      logoutCoordinatorRef.current = createLogoutCoordinator({
        apiBaseUrl: API_BASE_URL,
        fetchImpl: (input, init) => apiFetch(input, init),
        onLogoutStart: () => {
          sessionEpochRef.current += 1
          challengeRef.current = null
          meAbortRef.current?.abort()
          meAbortRef.current = null
        },
        clearSession: clearSessionAndRedirect,
        onRevocationError: (result) => {
          if (result.status !== null) {
            console.warn(
              'Server logout revocation did not complete; local session cleared.',
              { status: result.status },
            )
          } else {
            console.warn(
              'Server logout revocation did not complete; local session cleared.',
            )
          }
        },
      })
    }

    const activeToken = token ?? localStorage.getItem('token')
    return logoutCoordinatorRef.current(activeToken).then(() => undefined)
  }, [token, clearSessionAndRedirect])

  // For sessions already revoked server-side (completed enrollment, disabled MFA).
  const endRevokedSession = useCallback(() => {
    sessionEpochRef.current += 1
    meAbortRef.current?.abort()
    meAbortRef.current = null
    clearSessionState()
  }, [clearSessionState])

  return (
    <AuthContext.Provider
      value={{
        user,
        token,
        status,
        restricted,
        login,
        verifyMfa,
        cancelChallenge,
        logout,
        endRevokedSession,
      }}
    >
      {children}
    </AuthContext.Provider>
  )
}
