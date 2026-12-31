import { expect, test } from '@playwright/test'
import {
  E2E_ACCOUNTS,
  generateNextMonotonicTotp,
  readE2eCredentials,
} from './fixtures/totp'

/*
 * Serial recovery-code single-use, count display, regeneration, and MFA disable
 * lifecycle. Spends exactly 4 POST /api/login calls total (inside `throttle:5,1`
 * with 1 call of headroom):
 *   1. Test 1: recovery-code login (200)
 *   2. Test 2: consumed/pre-regeneration/regenerated recovery-code login (200)
 *   3. Test 3: pre-disable TOTP login (200)
 *   4. Test 3: post-disable fresh password login entering restricted enrollment (200)
 */
test.describe.serial('MFA recovery codes and disable lifecycle', () => {
  let consumedInitialCode = ''
  let preRegenUnusedCode = ''
  let regeneratedCode = ''
  let recoveryLastTotpStep: number | null = null

  test('1. unused recovery code logs in, count decrements to 9, regeneration replaces codes', async ({ page }) => {
    const { password, totpSecret, recoveryCodes } = readE2eCredentials()
    consumedInitialCode = recoveryCodes[0]
    preRegenUnusedCode = recoveryCodes[1]

    await page.goto('/login')
    await page.locator('#login-email').fill(E2E_ACCOUNTS.recovery)
    await page.locator('#login-password').fill(password)

    const loginPromise = page.waitForResponse(
      (res) => res.url().includes('/api/login') && res.request().method() === 'POST',
    )
    await page.getByRole('button', { name: 'Log in' }).click()
    expect((await loginPromise).status()).toBe(200)

    await page.getByRole('button', { name: 'Use a recovery code' }).click()
    await page.locator('#login-mfa-code').fill(consumedInitialCode)

    const verifyPromise = page.waitForResponse(
      (res) => res.url().includes('/api/mfa/verify') && res.request().method() === 'POST',
    )
    await page.getByRole('button', { name: 'Verify and sign in' }).click()
    expect((await verifyPromise).status()).toBe(200)

    await expect(page).toHaveURL(/\/dashboard$/)
    await page.goto('/mfa/settings')
    await expect(page.getByRole('heading', { name: 'Security settings' })).toBeVisible()
    await expect(page.getByText('Enabled')).toBeVisible()
    await expect(page.locator('dl')).toContainText('9')

    // Regenerate using a monotonic step (no expired -1 offset) and track the
    // consumed step so Test 3 strictly advances past it.
    const regenTotp = await generateNextMonotonicTotp(totpSecret, recoveryLastTotpStep)
    recoveryLastTotpStep = regenTotp.step

    await page.locator('#mfa-settings-password').fill(password)
    await page.locator('#mfa-settings-code').fill(regenTotp.code)

    const regenPromise = page.waitForResponse(
      (res) => res.url().includes('/api/mfa/recovery-codes/regenerate') && res.request().method() === 'POST',
    )
    await page.getByRole('button', { name: 'Regenerate codes' }).click()
    expect((await regenPromise).status()).toBe(200)

    await expect(page.getByRole('heading', { name: 'New recovery codes' })).toBeVisible()
    const codeItems = page.locator('section ul li')
    await expect(codeItems).toHaveCount(10)
    regeneratedCode = (await codeItems.first().innerText()).trim()
    expect(regeneratedCode).toMatch(/^[A-Z0-9]{4}-[A-Z0-9]{4}$/)

    await expect(page.locator('dl')).toContainText('10')
    await page.getByLabel('I have saved these codes somewhere safe.').check()
    await page.getByRole('button', { name: 'Done' }).click()
    await expect(page.getByRole('heading', { name: 'New recovery codes' })).toBeHidden()
  })

  test('2. consumed and pre-regeneration codes are rejected; regenerated code succeeds', async ({ browser }) => {
    const { password } = readE2eCredentials()
    expect(regeneratedCode).toMatch(/^[A-Z0-9]{4}-[A-Z0-9]{4}$/)

    const context = await browser.newContext()
    const page = await context.newPage()
    try {
      await page.goto('/login')
      await page.locator('#login-email').fill(E2E_ACCOUNTS.recovery)
      await page.locator('#login-password').fill(password)

      const loginPromise = page.waitForResponse(
        (res) => res.url().includes('/api/login') && res.request().method() === 'POST',
      )
      await page.getByRole('button', { name: 'Log in' }).click()
      expect((await loginPromise).status()).toBe(200)

      await page.getByRole('button', { name: 'Use a recovery code' }).click()

      // Consumed code is rejected.
      await page.locator('#login-mfa-code').fill(consumedInitialCode)
      const reusePromise = page.waitForResponse(
        (res) => res.url().includes('/api/mfa/verify') && res.request().method() === 'POST',
      )
      await page.getByRole('button', { name: 'Verify and sign in' }).click()
      expect((await reusePromise).status()).toBe(422)
      await expect(page.locator('#login-mfa-error')).toContainText('Invalid code.')

      // Pre-regeneration unused code is invalidated and rejected.
      await page.locator('#login-mfa-code').fill(preRegenUnusedCode)
      const oldCodePromise = page.waitForResponse(
        (res) => res.url().includes('/api/mfa/verify') && res.request().method() === 'POST',
      )
      await page.getByRole('button', { name: 'Verify and sign in' }).click()
      expect((await oldCodePromise).status()).toBe(422)

      // Newly regenerated code succeeds.
      await page.locator('#login-mfa-code').fill(regeneratedCode)
      const validNewPromise = page.waitForResponse(
        (res) => res.url().includes('/api/mfa/verify') && res.request().method() === 'POST',
      )
      await page.getByRole('button', { name: 'Verify and sign in' }).click()
      expect((await validNewPromise).status()).toBe(200)

      await expect(page).toHaveURL(/\/dashboard$/)
    } finally {
      await context.close()
    }
  })

  test('3. disabling MFA revokes bearer token, removes admin authorization, and returns account to restricted enrollment', async ({ browser, request }) => {
    // Allow headroom when advancing to a strictly newer 30s TOTP step for the
    // third same-account TOTP operation in this serial suite.
    test.setTimeout(75_000)

    const { password, totpSecret, apiOrigin } = readE2eCredentials()

    const context = await browser.newContext()
    const page = await context.newPage()
    try {
      await page.goto('/login')
      await page.locator('#login-email').fill(E2E_ACCOUNTS.recovery)
      await page.locator('#login-password').fill(password)

      const loginPromise = page.waitForResponse(
        (res) => res.url().includes('/api/login') && res.request().method() === 'POST',
      )
      await page.getByRole('button', { name: 'Log in' }).click()
      expect((await loginPromise).status()).toBe(200)

      await expect(page.getByRole('heading', { name: 'Two-step verification' })).toBeVisible()
      const loginTotp = await generateNextMonotonicTotp(totpSecret, recoveryLastTotpStep)
      expect(loginTotp.step).toBeGreaterThan(recoveryLastTotpStep ?? 0)
      recoveryLastTotpStep = loginTotp.step
      await page.locator('#login-mfa-code').fill(loginTotp.code)
      const verifyPromise = page.waitForResponse(
        (res) => res.url().includes('/api/mfa/verify') && res.request().method() === 'POST',
      )
      await page.getByRole('button', { name: 'Verify and sign in' }).click()
      expect((await verifyPromise).status()).toBe(200)

      await expect(page).toHaveURL(/\/dashboard$/)
      const preDisableToken = await page.evaluate(() => window.localStorage.getItem('token'))
      expect(preDisableToken).not.toBeNull()

      // Verify pre-disable bearer identity and admin authorization.
      const meBeforeDisable = await request.get(`${apiOrigin}/api/me`, {
        headers: { Authorization: `Bearer ${preDisableToken}`, Accept: 'application/json' },
      })
      expect(meBeforeDisable.status()).toBe(200)
      const meBeforePayload = (await meBeforeDisable.json()) as { email?: string }
      expect(meBeforePayload.email).toBe(E2E_ACCOUNTS.recovery)

      const sectionsBeforeDisable = await page.evaluate(async () => {
        const response = await window.fetch('/api/sections', {
          headers: { Accept: 'application/json' },
          credentials: 'include',
        })
        return response.status
      })
      expect(sectionsBeforeDisable).toBe(200)

      await page.goto('/mfa/settings')
      await page.locator('#mfa-settings-password').fill(password)
      const disableTotp = await generateNextMonotonicTotp(totpSecret, recoveryLastTotpStep)
      expect(disableTotp.step).toBeGreaterThan(recoveryLastTotpStep ?? 0)
      recoveryLastTotpStep = disableTotp.step
      await page.locator('#mfa-settings-code').fill(disableTotp.code)

      const disablePromise = page.waitForResponse(
        (res) => res.url().includes('/api/mfa/disable') && res.request().method() === 'POST',
      )
      await page.getByRole('button', { name: 'Disable two-factor authentication' }).click()
      expect((await disablePromise).status()).toBe(200)

      await expect(page).toHaveURL(/\/login$/)
      expect(await page.evaluate(() => window.localStorage.getItem('token'))).toBeNull()

      // 1. Old bearer token must be revoked server-side (401 on /api/me).
      const meWithOldToken = await request.get(`${apiOrigin}/api/me`, {
        headers: { Authorization: `Bearer ${preDisableToken}`, Accept: 'application/json' },
      })
      expect(meWithOldToken.status()).toBe(401)

      // 2. Old browser session must no longer hold admin/business authorization.
      // Note: MfaController::disable() revokes all Sanctum tokens and clears
      // mfa_enabled_at, without calling Auth::guard('web')->logout(); therefore
      // EnsureUserIsAdmin rejects business endpoints with 403 { mfa_enrolled: false }
      // on the remaining stateful session cookie.
      const preDisableSessionAdminCheck = await page.evaluate(async () => {
        const response = await window.fetch('/api/sections', {
          headers: { Accept: 'application/json' },
          credentials: 'include',
        })
        return {
          status: response.status,
          body: (await response.json().catch(() => ({}))) as { mfa_enrolled?: boolean },
        }
      })
      expect(preDisableSessionAdminCheck.status).toBe(403)
      expect(preDisableSessionAdminCheck.body.mfa_enrolled).toBe(false)

      // 3. Fresh password login (4th POST /api/login in recovery job) enters the
      // restricted MFA enrollment flow and stays confined to /mfa/enroll.
      await page.locator('#login-email').fill(E2E_ACCOUNTS.recovery)
      await page.locator('#login-password').fill(password)

      const postDisableLoginPromise = page.waitForResponse(
        (res) => res.url().includes('/api/login') && res.request().method() === 'POST',
      )
      await page.getByRole('button', { name: 'Log in' }).click()
      const postDisableLogin = await postDisableLoginPromise
      expect(postDisableLogin.status()).toBe(200)

      const postDisablePayload = (await postDisableLogin.json()) as {
        restricted?: boolean
        mfa_enrolled?: boolean
        mfa_required?: boolean
        token?: string
      }
      expect(postDisablePayload.restricted).toBe(true)
      expect(postDisablePayload.mfa_enrolled).toBe(false)
      expect(postDisablePayload.mfa_required).toBe(true)
      expect(typeof postDisablePayload.token).toBe('string')
      expect(postDisablePayload.token).not.toBe(preDisableToken)

      await expect(page).toHaveURL(/\/mfa\/enroll$/)
      await expect(page.getByRole('heading', { name: 'Set up two-factor authentication' })).toBeVisible()

      await page.goto('/dashboard')
      await expect(page).toHaveURL(/\/mfa\/enroll$/)

      await page.goto('/mfa/settings')
      await expect(page).toHaveURL(/\/mfa\/enroll$/)

      const restrictedSectionsCheck = await page.evaluate(async () => {
        const token = window.localStorage.getItem('token')
        const response = await window.fetch('/api/sections', {
          headers: { Authorization: `Bearer ${token}`, Accept: 'application/json' },
          credentials: 'include',
        })
        return {
          status: response.status,
          body: (await response.json().catch(() => ({}))) as { mfa_enrolled?: boolean },
        }
      })
      expect(restrictedSectionsCheck.status).toBe(403)
      expect(restrictedSectionsCheck.body.mfa_enrolled).toBe(false)
    } finally {
      await context.close()
    }
  })
})
