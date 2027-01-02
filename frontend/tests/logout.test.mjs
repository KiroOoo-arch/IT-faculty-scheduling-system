import test from 'node:test'
import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import { dirname, resolve } from 'node:path'
import { fileURLToPath } from 'node:url'
import {
  createLogoutCoordinator,
  revokeAndClearSession,
  shouldInterceptUnauthorized,
} from '../src/context/logoutFlow.ts'

const __dirname = dirname(fileURLToPath(import.meta.url))
const frontendRoot = resolve(__dirname, '..')

test('calls POST /logout with active bearer token before clearing local session', async () => {
  const events = []
  let storedToken = 'sanctum-token-123'
  let storedUser = '{"id":1}'
  let redirectedTo = null
  const warnings = []

  const result = await revokeAndClearSession({
    apiBaseUrl: 'https://api.example.test/api',
    token: storedToken,
    onLogoutStart: () => {
      events.push('start')
      assert.equal(storedToken, 'sanctum-token-123')
    },
    fetchImpl: async (url, init) => {
      events.push({ url, method: init?.method, headers: init?.headers, tokenDuringFetch: storedToken })
      return { ok: true, status: 200 }
    },
    clearSession: () => {
      events.push('clear')
      storedToken = null
      storedUser = null
      redirectedTo = '/login'
    },
    onRevocationError: (errResult) => warnings.push(errResult),
  })

  assert.deepEqual(result, { attempted: true, revoked: true, status: 200 })
  assert.equal(warnings.length, 0)
  assert.equal(storedToken, null)
  assert.equal(storedUser, null)
  assert.equal(redirectedTo, '/login')

  assert.equal(events[0], 'start')
  assert.deepEqual(events[1], {
    url: 'https://api.example.test/api/logout',
    method: 'POST',
    headers: {
      Authorization: 'Bearer sanctum-token-123',
      Accept: 'application/json',
    },
    tokenDuringFetch: 'sanctum-token-123',
  })
  assert.equal(events[2], 'clear')
})

test('clears local session and reports non-revoked outcome when network request fails', async () => {
  const events = []
  const warnings = []
  let cleared = false

  const result = await revokeAndClearSession({
    apiBaseUrl: 'https://api.example.test/api',
    token: 'secret-token-value',
    onLogoutStart: () => events.push('start'),
    fetchImpl: async () => {
      events.push('fetch-reject')
      throw new TypeError('Failed to fetch using secret-token-value')
    },
    clearSession: () => {
      events.push('clear')
      cleared = true
    },
    onRevocationError: (r) => warnings.push(r),
  })

  assert.equal(cleared, true)
  assert.equal(result.attempted, true)
  assert.equal(result.revoked, false)
  assert.equal(result.status, null)
  assert.equal(warnings.length, 1)
  assert.equal(warnings[0].revoked, false)
  // Error string must never echo the bearer token.
  assert.equal(result.error?.includes('secret-token-value'), false)
  assert.deepEqual(events, ['start', 'fetch-reject', 'clear'])
})

test('clears local session and reports failure when server returns 500', async () => {
  const warnings = []
  let cleared = false

  const result = await revokeAndClearSession({
    apiBaseUrl: 'https://api.example.test/api',
    token: 'active-token',
    fetchImpl: async () => ({ ok: false, status: 500 }),
    clearSession: () => {
      cleared = true
    },
    onRevocationError: (r) => warnings.push(r),
  })

  assert.equal(cleared, true)
  assert.deepEqual(result, { attempted: true, revoked: false, status: 500 })
  assert.equal(warnings.length, 1)
  assert.equal(warnings[0].status, 500)
})

test('handles 401 from /logout cleanly and clears local session without falsely reporting 2xx', async () => {
  const warnings = []
  let cleared = false

  const result = await revokeAndClearSession({
    apiBaseUrl: 'https://api.example.test/api',
    token: 'expired-token',
    fetchImpl: async () => ({ ok: false, status: 401 }),
    clearSession: () => {
      cleared = true
    },
    onRevocationError: (r) => warnings.push(r),
  })

  assert.equal(cleared, true)
  assert.deepEqual(result, { attempted: true, revoked: false, status: 401 })
  assert.equal(warnings.length, 1)
})

test('skips network call when token is null, empty, or whitespace, while still starting and clearing session', async () => {
  for (const emptyToken of [null, '', '   ']) {
    let fetchCalls = 0
    let startCalls = 0
    let cleared = false

    const result = await revokeAndClearSession({
      apiBaseUrl: 'https://api.example.test/api',
      token: emptyToken,
      onLogoutStart: () => {
        startCalls += 1
      },
      fetchImpl: async () => {
        fetchCalls += 1
        return { ok: true, status: 200 }
      },
      clearSession: () => {
        cleared = true
      },
    })

    assert.equal(fetchCalls, 0)
    assert.equal(startCalls, 1)
    assert.equal(cleared, true)
    assert.deepEqual(result, { attempted: false, revoked: false, status: null })
  }
})

test('deduplicates overlapping logout calls into a single server revocation and cleanup', async () => {
  let fetchCalls = 0
  let startCalls = 0
  let clearCalls = 0
  let resolveFetch

  const coordinator = createLogoutCoordinator({
    apiBaseUrl: 'https://api.example.test/api',
    onLogoutStart: () => {
      startCalls += 1
    },
    fetchImpl: () => {
      fetchCalls += 1
      return new Promise((resolve) => {
        resolveFetch = resolve
      })
    },
    clearSession: () => {
      clearCalls += 1
    },
  })

  const first = coordinator('token-a')
  const second = coordinator('token-a')
  const third = coordinator('token-a')

  assert.equal(first, second)
  assert.equal(second, third)
  assert.equal(fetchCalls, 1)
  assert.equal(startCalls, 1)
  assert.equal(clearCalls, 0)

  resolveFetch({ ok: true, status: 200 })
  const [r1, r2, r3] = await Promise.all([first, second, third])

  assert.deepEqual(r1, { attempted: true, revoked: true, status: 200 })
  assert.deepEqual(r2, r1)
  assert.deepEqual(r3, r1)
  assert.equal(fetchCalls, 1)
  assert.equal(clearCalls, 1)

  // After completion, a subsequent sign-in/logout cycle can run again,
  // including recovering cleanly after a failed revocation request.
  let shouldReject = true
  const failingCoordinator = createLogoutCoordinator({
    apiBaseUrl: 'https://api.example.test/api',
    fetchImpl: async () => {
      if (shouldReject) {
        shouldReject = false
        throw new Error('network down')
      }
      return { ok: true, status: 200 }
    },
    clearSession: () => {
      clearCalls += 1
    },
  })

  const failed = await failingCoordinator('token-b')
  assert.equal(failed.revoked, false)
  assert.equal(failed.attempted, true)

  const recovered = await failingCoordinator('token-c')
  assert.deepEqual(recovered, { attempted: true, revoked: true, status: 200 })
  assert.equal(clearCalls, 3)
})

test('invalidates and aborts in-flight /me request synchronously before logout fetch resolves', async () => {
  let sessionEpoch = 1
  const meController = new AbortController()
  let userState = { id: 1, name: 'Admin' }
  let storedUser = JSON.stringify(userState)

  let resolveMe
  const meEpoch = sessionEpoch
  const mePromise = new Promise((resolve) => {
    resolveMe = resolve
  }).then((me) => {
    if (meController.signal.aborted || sessionEpoch !== meEpoch) return
    userState = me
    storedUser = JSON.stringify(me)
  })

  let resolveLogout
  const logoutPromise = revokeAndClearSession({
    apiBaseUrl: 'https://api.example.test/api',
    token: 'live-token',
    onLogoutStart: () => {
      sessionEpoch += 1
      meController.abort()
    },
    fetchImpl: () =>
      new Promise((resolve) => {
        resolveLogout = resolve
      }),
    clearSession: () => {
      userState = null
      storedUser = null
    },
  })

  // /me resolves while POST /logout is still in flight — must NOT write user state.
  assert.equal(meController.signal.aborted, true)
  resolveMe({ id: 1, name: 'Stale Name' })
  await mePromise

  resolveLogout({ ok: true, status: 200 })
  await logoutPromise

  assert.equal(userState, null)
  assert.equal(storedUser, null)
})

test('401 interceptor ignores /login and /logout paths while intercepting protected routes', () => {
  assert.equal(shouldInterceptUnauthorized('http://127.0.0.1:8000/api/login'), false)
  assert.equal(shouldInterceptUnauthorized('http://127.0.0.1:8000/api/logout'), false)
  assert.equal(shouldInterceptUnauthorized('https://sched.example.edu/api/logout?reason=manual'), false)
  assert.equal(shouldInterceptUnauthorized('/api/login'), false)
  assert.equal(shouldInterceptUnauthorized('/api/logout'), false)

  assert.equal(shouldInterceptUnauthorized('http://127.0.0.1:8000/api/me'), true)
  assert.equal(shouldInterceptUnauthorized('http://127.0.0.1:8000/api/sections'), true)
  assert.equal(shouldInterceptUnauthorized('http://127.0.0.1:8000/api/sections?next=/login'), true)
  assert.equal(shouldInterceptUnauthorized('http://127.0.0.1:8000/api/reports/conflicts?from=/logout'), true)
  assert.equal(shouldInterceptUnauthorized('http://127.0.0.1:8000/api/sections#/logout'), true)
  assert.equal(shouldInterceptUnauthorized('http://127.0.0.1:8000/api/sections#/login'), true)
  assert.equal(shouldInterceptUnauthorized('http://127.0.0.1:8000/api/login-history'), true)
  assert.equal(shouldInterceptUnauthorized('http://127.0.0.1:8000/api/relogin'), true)
})

test('all frontend logout callers and AuthProvider remain properly wired with MFA state support', () => {
  const provider = readFileSync(resolve(frontendRoot, 'src/context/AuthProvider.tsx'), 'utf8')
  const authMod = readFileSync(resolve(frontendRoot, 'src/context/auth.ts'), 'utf8')
  const dashboard = readFileSync(resolve(frontendRoot, 'src/pages/AdminDashboard.tsx'), 'utf8')
  const reports = readFileSync(resolve(frontendRoot, 'src/pages/admin/ReportsPage.tsx'), 'utf8')
  const termsGate = readFileSync(resolve(frontendRoot, 'src/components/TermsAcceptanceGate.tsx'), 'utf8')
  const mfaEnroll = readFileSync(resolve(frontendRoot, 'src/pages/MfaEnrollPage.tsx'), 'utf8')

  assert.match(provider, /createLogoutCoordinator/)
  assert.match(provider, /apiBaseUrl:\s*API_BASE_URL/)
  assert.match(provider, /fetchImpl:\s*\(input,\s*init\)\s*=>\s*apiFetch\(input,\s*init\)/)
  assert.match(provider, /challengeRef\.current\s*=\s*null/)
  assert.doesNotMatch(provider, /http:\/\/127\.0\.0\.1/)
  assert.match(authMod, /shouldInterceptUnauthorized\(url\)/)
  assert.match(authMod, /export async function apiFetch/)

  assert.match(dashboard, /onClick=\{logout\}/)
  assert.match(reports, /onClick=\{logout\}/)
  assert.match(termsGate, /onClick=\{logout\}/)
  assert.match(mfaEnroll, /onClick=\{logout\}/)
})
