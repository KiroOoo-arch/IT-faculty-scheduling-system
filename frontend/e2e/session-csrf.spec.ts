import { expect, test } from '@playwright/test'
import { E2E_ACCOUNTS, generateNextMonotonicTotp, readE2eCredentials } from './fixtures/totp'

/*
 * Serial Sanctum CSRF middleware contract, frontend `apiFetch` 419
 * refresh-and-retry contract, reload restoration, and logout revocation tests.
 *
 * Verified middleware pipeline (`backend/bootstrap/app.php` +
 * `vendor/laravel/sanctum` + `vendor/laravel/framework`):
 *   - `$middleware->statefulApi()` appends `EnsureFrontendRequestsAreStateful`.
 *   - When `Origin` or `Referer` matches `config('sanctum.stateful')`, Sanctum
 *     runs the session stack and `ValidateCsrfToken` (subclass of
 *     `PreventRequestForgery`).
 *   - Under `APP_ENV=e2e` (NOT `APP_ENV=testing`, which skips verification via
 *     `runningUnitTests()`), `PreventRequestForgery::handle()` allows an unsafe
 *     request if EITHER `hasValidOrigin()` sees `Sec-Fetch-Site: same-origin`
 *     OR `tokensMatch()` matches `X-XSRF-TOKEN` against the session CSRF token.
 *   - Therefore ordinary same-origin browser requests through Vite's proxy
 *     carry `Sec-Fetch-Site: same-origin`, so Test 1 and Test 2 deliberately
 *     separate backend middleware rejection from client retry behavior.
 *
 * Login request budget:
 *   - Total `POST /api/login` requests issued by this job: 2
 *     1. Test 1 (API middleware contract): rejected with 419 by
 *        `PreventRequestForgery` before `throttle:5,1`.
 *     2. Test 2 (real browser login): returns 200 MFA challenge.
 */
test.describe.serial('Browser session, Sanctum CSRF, and logout revocation', () => {
  test('API middleware contract: APP_ENV=e2e stateful request without Sec-Fetch-Site: same-origin rejects invalid X-XSRF-TOKEN with 419', async ({ request }) => {
    const { apiOrigin } = readE2eCredentials()

    // Uses Playwright APIRequestContext with explicit Origin/Referer headers to
    // exercise Sanctum's stateful CSRF middleware directly. This is NOT
    // ordinary browser behavior (same-origin browsers send Sec-Fetch-Site: same-origin).
    const csrfResponse = await request.get(`${apiOrigin}/sanctum/csrf-cookie`, {
      headers: {
        Origin: 'http://127.0.0.1:5173',
        Referer: 'http://127.0.0.1:5173/',
        Accept: 'application/json',
      },
    })
    expect(csrfResponse.status()).toBe(204)
    const setCookies = csrfResponse
      .headersArray()
      .filter((h) => h.name.toLowerCase() === 'set-cookie')
      .map((h) => h.value)
    expect(setCookies.some((cookie) => cookie.startsWith('XSRF-TOKEN='))).toBe(true)

    // Without Sec-Fetch-Site: same-origin, PreventRequestForgery falls through
    // to tokensMatch() and rejects an invalid X-XSRF-TOKEN with HTTP 419.
    const rejected = await request.post(`${apiOrigin}/api/login`, {
      headers: {
        Origin: 'http://127.0.0.1:5173',
        Referer: 'http://127.0.0.1:5173/',
        Accept: 'application/json',
        'X-XSRF-TOKEN': 'invalid-csrf-token',
      },
      data: {
        email: E2E_ACCOUNTS.session,
        password: 'placeholder-not-checked-before-csrf',
      },
    })
    expect(rejected.status()).toBe(419)
  })

  test('frontend apiFetch retry contract: controlled 419 triggers /sanctum/csrf-cookie refresh and retries with refreshed X-XSRF-TOKEN, followed by reload and logout revocation', async ({ page, request }) => {
    const { password, totpSecret, apiOrigin } = readE2eCredentials()
    const requestLog: string[] = []
    let loginXsrfHeader = ''

    type TimelineEvent = {
      kind: 'req' | 'res'
      method: string
      path: string
      status?: number
    }
    let trackingVerify = false
    const verifyTimeline: TimelineEvent[] = []

    page.on('request', (req) => {
      const path = new URL(req.url()).pathname
      const method = req.method()
      requestLog.push(`${method} ${path}`)
      if (method === 'POST' && path.endsWith('/api/login')) {
        loginXsrfHeader = req.headers()['x-xsrf-token'] ?? ''
      }
      if (trackingVerify && (path.endsWith('/sanctum/csrf-cookie') || path.endsWith('/api/mfa/verify'))) {
        verifyTimeline.push({ kind: 'req', method, path })
      }
    })

    page.on('response', (res) => {
      const path = new URL(res.url()).pathname
      const method = res.request().method()
      if (trackingVerify && (path.endsWith('/sanctum/csrf-cookie') || path.endsWith('/api/mfa/verify'))) {
        verifyTimeline.push({ kind: 'res', method, path, status: res.status() })
      }
    })

    await page.goto('/login')
    await page.locator('#login-email').fill(E2E_ACCOUNTS.session)
    await page.locator('#login-password').fill(password)

    const loginPromise = page.waitForResponse(
      (res) => res.url().includes('/api/login') && res.request().method() === 'POST',
    )
    await page.getByRole('button', { name: 'Log in' }).click()
    expect((await loginPromise).status()).toBe(200)

    const csrfIdx = requestLog.indexOf('GET /sanctum/csrf-cookie')
    const loginIdx = requestLog.indexOf('POST /api/login')
    expect(csrfIdx).toBeGreaterThanOrEqual(0)
    expect(loginIdx).toBeGreaterThan(csrfIdx)
    expect(loginXsrfHeader.length).toBeGreaterThan(0)

    const preRefreshCookie = (await page.context().cookies()).find((c) => c.name === 'XSRF-TOKEN')
    const preRefreshXsrfToken = preRefreshCookie ? decodeURIComponent(preRefreshCookie.value) : ''
    expect(preRefreshXsrfToken.length).toBeGreaterThan(0)

    // Controlled route interception proves client `apiFetch` refresh-and-retry
    // behavior ONLY — it does NOT claim to prove cross-site browser CSRF
    // resistance, because Chromium sends `Sec-Fetch-Site: same-origin` through
    // Vite's proxy and Laravel accepts same-origin requests in hasValidOrigin().
    let verifyAttempts = 0
    let firstVerifyXsrfHeader = ''
    let retryVerifyXsrfHeader = ''
    let postRefreshXsrfToken = ''

    trackingVerify = true
    await page.route('**/api/mfa/verify', async (route) => {
      if (route.request().method() !== 'POST') {
        await route.continue()
        return
      }

      if (verifyAttempts === 0) {
        verifyAttempts += 1
        firstVerifyXsrfHeader = route.request().headers()['x-xsrf-token'] ?? ''
        await route.fulfill({
          status: 419,
          contentType: 'application/json',
          body: JSON.stringify({ message: 'CSRF token mismatch.' }),
        })
        return
      }

      if (verifyAttempts === 1) {
        verifyAttempts += 1
        retryVerifyXsrfHeader = route.request().headers()['x-xsrf-token'] ?? ''
        const updatedCookie = (await page.context().cookies()).find((c) => c.name === 'XSRF-TOKEN')
        postRefreshXsrfToken = updatedCookie ? decodeURIComponent(updatedCookie.value) : ''
        await route.continue()
        return
      }

      await route.continue()
    })

    const { code } = await generateNextMonotonicTotp(totpSecret, null)
    await page.locator('#login-mfa-code').fill(code)
    const verifyOkPromise = page.waitForResponse(
      (res) =>
        res.url().includes('/api/mfa/verify') &&
        res.request().method() === 'POST' &&
        res.status() === 200,
    )
    await page.getByRole('button', { name: 'Verify and sign in' }).click()
    await verifyOkPromise
    trackingVerify = false
    await page.unroute('**/api/mfa/verify')

    expect(verifyAttempts).toBe(2)

    // Verify exact request and response sequences and causal ordering.
    const verifyRequests = verifyTimeline
      .filter((event) => event.kind === 'req')
      .map((event) => `${event.method} ${event.path}`)
    const verifyResponses = verifyTimeline
      .filter((event) => event.kind === 'res')
      .map((event) => `${event.status} ${event.method} ${event.path}`)

    expect(verifyRequests).toEqual([
      'POST /api/mfa/verify',
      'GET /sanctum/csrf-cookie',
      'POST /api/mfa/verify',
    ])
    expect(verifyResponses).toEqual([
      '419 POST /api/mfa/verify',
      '204 GET /sanctum/csrf-cookie',
      '200 POST /api/mfa/verify',
    ])

    const fail419Idx = verifyTimeline.findIndex(
      (e) => e.kind === 'res' && e.status === 419 && e.method === 'POST' && e.path.endsWith('/api/mfa/verify'),
    )
    const refreshReqIdx = verifyTimeline.findIndex(
      (e) => e.kind === 'req' && e.method === 'GET' && e.path.endsWith('/sanctum/csrf-cookie'),
    )
    const refreshResIdx = verifyTimeline.findIndex(
      (e) => e.kind === 'res' && e.status === 204 && e.method === 'GET' && e.path.endsWith('/sanctum/csrf-cookie'),
    )
    const retryReqIdx = verifyTimeline.reduce(
      (last, e, idx) => (e.kind === 'req' && e.method === 'POST' && e.path.endsWith('/api/mfa/verify') ? idx : last),
      -1,
    )
    expect(fail419Idx).toBeGreaterThanOrEqual(0)
    expect(refreshReqIdx).toBeGreaterThan(fail419Idx)
    expect(refreshResIdx).toBeGreaterThan(refreshReqIdx)
    expect(retryReqIdx).toBeGreaterThan(refreshResIdx)

    // Verify retry sent the newly refreshed XSRF-TOKEN cookie value (not merely
    // succeeding because of Sec-Fetch-Site: same-origin).
    expect(firstVerifyXsrfHeader).toBe(preRefreshXsrfToken)
    expect(postRefreshXsrfToken.length).toBeGreaterThan(0)
    expect(postRefreshXsrfToken).not.toBe(preRefreshXsrfToken)
    expect(retryVerifyXsrfHeader).toBe(postRefreshXsrfToken)

    await expect(page).toHaveURL(/\/dashboard$/)
    await expect(page.getByRole('heading', { name: 'Technology Scheduling Center' })).toBeVisible()

    // Reload restores authenticated state via /api/me + /api/mfa/status.
    await page.reload()
    await expect(page).toHaveURL(/\/dashboard$/)
    await expect(page.getByRole('heading', { name: 'Technology Scheduling Center' })).toBeVisible()

    // Capture token before logout, then verify both token and session are revoked.
    const activeToken = await page.evaluate(() => window.localStorage.getItem('token'))
    expect(activeToken).not.toBeNull()

    const logoutPromise = page.waitForResponse(
      (res) => res.url().includes('/api/logout') && res.request().method() === 'POST',
    )
    await page.getByRole('button', { name: 'Log out' }).first().click()
    const logoutResponse = await logoutPromise
    const logoutSetCookieNames = (await logoutResponse.headersArray())
      .filter((header) => header.name.toLowerCase() === 'set-cookie')
      .map((header) => header.value.split('=')[0].trim())
    expect(
      logoutResponse.status(),
      `POST /api/logout returned ${logoutResponse.status()} (set-cookie names=${JSON.stringify(logoutSetCookieNames)})`,
    ).toBe(200)

    await expect(page).toHaveURL(/\/login$/)
    expect(await page.evaluate(() => window.localStorage.getItem('token'))).toBeNull()

    const meAfterLogout = await request.get(`${apiOrigin}/api/me`, {
      headers: { Authorization: `Bearer ${activeToken}`, Accept: 'application/json' },
    })
    expect(meAfterLogout.status()).toBe(401)

    const sectionsAfterLogout = await page.evaluate(async () => {
      const response = await window.fetch('/api/sections', {
        headers: { Accept: 'application/json' },
        credentials: 'include',
      })
      return {
        status: response.status,
        cacheControl: response.headers.get('cache-control'),
        contentType: response.headers.get('content-type'),
      }
    })
    expect(
      sectionsAfterLogout.status,
      `GET /api/sections after logout returned ${sectionsAfterLogout.status} (cache-control=${sectionsAfterLogout.cacheControl}, content-type=${sectionsAfterLogout.contentType}, logout set-cookie names=${JSON.stringify(logoutSetCookieNames)})`,
    ).toBe(401)
  })
})
