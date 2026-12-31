import { expect, test } from '@playwright/test'
import {
  currentTotpStep,
  E2E_ACCOUNTS,
  generateNextMonotonicTotp,
  readE2eCredentials,
  waitForTotpStepHeadroom,
} from './fixtures/totp'

/*
 * Serial authentication, MFA challenge, TOTP replay, and first-time enrollment
 * tests. Designed to spend exactly 5 POST /api/login calls total so this
 * dedicated CI job stays strictly inside `throttle:5,1`.
 *
 * Login budget:
 *   1. Invalid credentials (401)
 *   2. Enrolled admin challenge + invalid TOTP (422) + valid monotonic TOTP (current step S)
 *   3. Enrolled admin replay rejection (exact same step S while still inside ±1 window -> 422)
 *   4. Unenrolled admin restricted enrollment (restricted token -> 403; confirm step S1)
 *   5. Fresh login after enrollment (strictly newer monotonic step S2 > S1 -> 200)
 */
test.describe.serial('Authentication and MFA lifecycle', () => {
  let enrolledUsedTotpCode = ''
  let enrolledConsumedStep = -1

  test('1. invalid credentials stay on login with uniform 401 error', async ({ page }) => {
    await page.goto('/dashboard')
    await expect(page).toHaveURL(/\/login$/)

    await page.locator('#login-email').fill(E2E_ACCOUNTS.invalid)
    await page.locator('#login-password').fill('WrongPassword-123!')

    const loginResponsePromise = page.waitForResponse(
      (res) => res.url().includes('/api/login') && res.request().method() === 'POST',
    )
    await page.getByRole('button', { name: 'Log in' }).click()
    const loginResponse = await loginResponsePromise

    expect(loginResponse.status()).toBe(401)
    await expect(page).toHaveURL(/\/login$/)
    await expect(page.locator('#login-error')).toContainText('The provided credentials are incorrect.')

    const storedToken = await page.evaluate(() => window.localStorage.getItem('token'))
    expect(storedToken).toBeNull()
  })

  test('2. enrolled admin enters MFA challenge, rejects invalid TOTP, accepts valid TOTP', async ({ page }) => {
    const { password, totpSecret } = readE2eCredentials()

    await page.goto('/login')
    await page.locator('#login-email').fill(E2E_ACCOUNTS.enrolled)
    await page.locator('#login-password').fill(password)

    const loginResponsePromise = page.waitForResponse(
      (res) => res.url().includes('/api/login') && res.request().method() === 'POST',
    )
    await page.getByRole('button', { name: 'Log in' }).click()
    const loginResponse = await loginResponsePromise

    expect(loginResponse.status()).toBe(200)
    const loginPayload = (await loginResponse.json()) as {
      mfa_required?: boolean
      challenge?: string
      token?: string
    }
    expect(loginPayload.mfa_required).toBe(true)
    expect(typeof loginPayload.challenge).toBe('string')
    expect(loginPayload.token).toBeUndefined()

    await expect(page.getByRole('heading', { name: 'Two-step verification' })).toBeVisible()

    // Password-only challenge state must not persist a token or grant API access.
    const tokenWhilePending = await page.evaluate(() => window.localStorage.getItem('token'))
    expect(tokenWhilePending).toBeNull()

    const blockedApiStatus = await page.evaluate(async () => {
      const response = await window.fetch('/api/sections', {
        headers: { Accept: 'application/json' },
        credentials: 'include',
      })
      return response.status
    })
    expect(blockedApiStatus).toBe(401)

    // Ensure step S has >=10s left before submitting so Test 3 replays the exact
    // same code while S is still inside Google2FA's ±1 verification window.
    await waitForTotpStepHeadroom(10_000)

    // Invalid TOTP code is rejected with 422 while keeping the challenge active.
    const { code: validCode, step: consumedStep } = await generateNextMonotonicTotp(totpSecret, null)
    const invalidCode = validCode === '000000' ? '111111' : '000000'

    await page.locator('#login-mfa-code').fill(invalidCode)
    const invalidVerifyPromise = page.waitForResponse(
      (res) => res.url().includes('/api/mfa/verify') && res.request().method() === 'POST',
    )
    await page.getByRole('button', { name: 'Verify and sign in' }).click()
    const invalidVerify = await invalidVerifyPromise

    expect(invalidVerify.status()).toBe(422)
    await expect(page.locator('#login-mfa-error')).toContainText('Invalid code.')
    await expect(page.getByRole('heading', { name: 'Two-step verification' })).toBeVisible()

    // Valid TOTP completes authentication and opens Dashboard V2.
    enrolledUsedTotpCode = validCode
    enrolledConsumedStep = consumedStep
    await page.locator('#login-mfa-code').fill(validCode)
    const validVerifyPromise = page.waitForResponse(
      (res) => res.url().includes('/api/mfa/verify') && res.request().method() === 'POST',
    )
    await page.getByRole('button', { name: 'Verify and sign in' }).click()
    const validVerify = await validVerifyPromise

    expect(validVerify.status()).toBe(200)
    await expect(page).toHaveURL(/\/dashboard$/)
    await expect(page.getByRole('heading', { name: 'Technology Scheduling Center' })).toBeVisible()
  })

  test('3. replaying the consumed TOTP step on a new challenge is rejected', async ({ browser }) => {
    const { password } = readE2eCredentials()
    expect(enrolledUsedTotpCode).toMatch(/^\d{6}$/)
    expect(enrolledConsumedStep).toBeGreaterThan(0)

    const context = await browser.newContext()
    const page = await context.newPage()
    try {
      await page.goto('/login')
      await page.locator('#login-email').fill(E2E_ACCOUNTS.enrolled)
      await page.locator('#login-password').fill(password)

      const loginPromise = page.waitForResponse(
        (res) => res.url().includes('/api/login') && res.request().method() === 'POST',
      )
      await page.getByRole('button', { name: 'Log in' }).click()
      expect((await loginPromise).status()).toBe(200)

      await expect(page.getByRole('heading', { name: 'Two-step verification' })).toBeVisible()
      await page.locator('#login-mfa-code').fill(enrolledUsedTotpCode)

      const replayPromise = page.waitForResponse(
        (res) => res.url().includes('/api/mfa/verify') && res.request().method() === 'POST',
      )
      await page.getByRole('button', { name: 'Verify and sign in' }).click()
      const replayResponse = await replayPromise

      // Prove rejection happened while the consumed step was still within
      // Google2FA's ±1 verification window (replay protection, not expiry).
      expect(currentTotpStep()).toBeLessThanOrEqual(enrolledConsumedStep + 1)
      expect(replayResponse.status()).toBe(422)
      await expect(page.locator('#login-mfa-error')).toContainText('Invalid code.')
      const tokenAfterReplay = await page.evaluate(() => window.localStorage.getItem('token'))
      expect(tokenAfterReplay).toBeNull()
    } finally {
      await context.close()
    }
  })

  test('4. unenrolled admin is restricted to enrollment and must sign in again with MFA', async ({ browser }) => {
    const { password } = readE2eCredentials()

    const context = await browser.newContext()
    const page = await context.newPage()
    try {
      await page.goto('/login')
      await page.locator('#login-email').fill(E2E_ACCOUNTS.unenrolled)
      await page.locator('#login-password').fill(password)

      const restrictedLoginPromise = page.waitForResponse(
        (res) => res.url().includes('/api/login') && res.request().method() === 'POST',
      )
      await page.getByRole('button', { name: 'Log in' }).click()
      const restrictedLogin = await restrictedLoginPromise
      expect(restrictedLogin.status()).toBe(200)

      const restrictedPayload = (await restrictedLogin.json()) as {
        restricted?: boolean
        mfa_enrolled?: boolean
        token?: string
      }
      expect(restrictedPayload.restricted).toBe(true)
      expect(restrictedPayload.mfa_enrolled).toBe(false)

      await expect(page).toHaveURL(/\/mfa\/enroll$/)
      await expect(page.getByRole('heading', { name: 'Set up two-factor authentication' })).toBeVisible()

      // Direct navigation to /dashboard bounces back to /mfa/enroll.
      await page.goto('/dashboard')
      await expect(page).toHaveURL(/\/mfa\/enroll$/)

      // Business endpoint must answer 403 for the restricted token.
      const businessCheck = await page.evaluate(async () => {
        const token = window.localStorage.getItem('token')
        const response = await window.fetch('/api/sections', {
          headers: { Authorization: `Bearer ${token}`, Accept: 'application/json' },
          credentials: 'include',
        })
        return {
          status: response.status,
          body: (await response.json()) as { mfa_enrolled?: boolean },
        }
      })
      expect(businessCheck.status).toBe(403)
      expect(businessCheck.body.mfa_enrolled).toBe(false)

      // Start enrollment and verify QR data URI + manual setup key.
      await page.locator('#mfa-enroll-password').fill(password)
      const enrollPromise = page.waitForResponse(
        (res) => res.url().includes('/api/mfa/enroll') && !res.url().includes('confirm') && res.request().method() === 'POST',
      )
      await page.getByRole('button', { name: 'Continue' }).click()
      expect((await enrollPromise).status()).toBe(200)

      await expect(page.getByRole('heading', { name: 'Scan this code' })).toBeVisible()
      const qrImg = page.getByRole('img', { name: 'QR code for adding this account to an authenticator app' })
      await expect(qrImg).toHaveAttribute('src', /^data:image\/svg\+xml;charset=utf-8,/)

      const enrolledSecret = (await page.locator('code').first().innerText()).trim()
      expect(enrolledSecret).toMatch(/^[A-Z2-7]{32}$/)

      // Confirm enrollment with current monotonic step S1 (no expired -1 offset).
      const confirmTotp = await generateNextMonotonicTotp(enrolledSecret, null)
      await page.locator('#mfa-enroll-code').fill(confirmTotp.code)
      const confirmPromise = page.waitForResponse(
        (res) => res.url().includes('/api/mfa/enroll/confirm') && res.request().method() === 'POST',
      )
      await page.getByRole('button', { name: 'Confirm and enable' }).click()
      expect((await confirmPromise).status()).toBe(200)

      await expect(page.getByRole('heading', { name: 'Save your recovery codes' })).toBeVisible()
      await expect(page.locator('ul li')).toHaveCount(10)

      const continueButton = page.getByRole('button', { name: 'Continue to sign in' })
      await expect(continueButton).toBeDisabled()
      await page.getByLabel('I have saved these codes somewhere safe.').check()
      await expect(continueButton).toBeEnabled()
      await continueButton.click()

      await expect(page).toHaveURL(/\/login$/)
      expect(await page.evaluate(() => window.localStorage.getItem('token'))).toBeNull()

      // Fresh login now requires MFA and succeeds with strictly newer step S2 > S1.
      await page.locator('#login-email').fill(E2E_ACCOUNTS.unenrolled)
      await page.locator('#login-password').fill(password)
      const secondLoginPromise = page.waitForResponse(
        (res) => res.url().includes('/api/login') && res.request().method() === 'POST',
      )
      await page.getByRole('button', { name: 'Log in' }).click()
      expect((await secondLoginPromise).status()).toBe(200)

      await expect(page.getByRole('heading', { name: 'Two-step verification' })).toBeVisible()
      const loginTotp = await generateNextMonotonicTotp(enrolledSecret, confirmTotp.step)
      expect(loginTotp.step).toBeGreaterThan(confirmTotp.step)
      await page.locator('#login-mfa-code').fill(loginTotp.code)
      const verifyPromise = page.waitForResponse(
        (res) => res.url().includes('/api/mfa/verify') && res.request().method() === 'POST',
      )
      await page.getByRole('button', { name: 'Verify and sign in' }).click()
      expect((await verifyPromise).status()).toBe(200)

      await expect(page).toHaveURL(/\/dashboard$/)
      await expect(page.getByRole('heading', { name: 'Technology Scheduling Center' })).toBeVisible()
    } finally {
      await context.close()
    }
  })
})
