import { Buffer } from 'node:buffer'
import { createHmac } from 'node:crypto'
import { env } from 'node:process'
import { expect, type Page } from '@playwright/test'

/*
 * Disposable E2E test identities created by `E2ePlaywrightSeeder.php`.
 * Non-production `.invalid` addresses isolate account throttles and
 * `mfa_last_totp_step` replay state across scenarios.
 */
export const E2E_ACCOUNTS = {
  enrolled: 'e2e-enrolled@itfss.invalid',
  unenrolled: 'e2e-unenrolled@itfss.invalid',
  recovery: 'e2e-recovery@itfss.invalid',
  session: 'e2e-session@itfss.invalid',
  dashboard: 'e2e-dashboard@itfss.invalid',
  terms: 'e2e-terms@itfss.invalid',
  invalid: 'e2e-nonexistent@itfss.invalid',
} as const

export type E2eCredentials = {
  password: string
  totpSecret: string
  recoveryCodes: string[]
  apiOrigin: string
}

const BASE32_ALPHABET = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567'

/**
 * Decode an RFC 4648 Base32 secret into raw key bytes.
 * Matches `PragmaRX\Google2FA` default Base32 secret handling.
 */
export function decodeBase32(secret: string): Buffer {
  const normalized = secret.toUpperCase().replace(/[\s-]/g, '').replace(/=+$/g, '')
  if (!/^[A-Z2-7]+$/.test(normalized)) {
    throw new Error('Invalid Base32 TOTP secret format.')
  }

  let bits = ''
  for (const char of normalized) {
    const value = BASE32_ALPHABET.indexOf(char)
    if (value === -1) {
      throw new Error('Unexpected character in Base32 TOTP secret.')
    }
    bits += value.toString(2).padStart(5, '0')
  }

  const byteCount = Math.floor(bits.length / 8)
  const bytes = new Uint8Array(byteCount)
  for (let i = 0; i < byteCount; i += 1) {
    bytes[i] = Number.parseInt(bits.slice(i * 8, i * 8 + 8), 2)
  }

  return Buffer.from(bytes)
}

export function currentTotpStep(nowMs = Date.now(), periodSeconds = 30): number {
  return Math.floor(nowMs / 1000 / periodSeconds)
}

/**
 * Pure Node RFC 6238 HMAC-SHA1 TOTP generator (6 digits, 30-second steps),
 * matching `MfaController`'s `Google2FA` configuration (`setWindow(1)`).
 */
export function generateTotpForStep(secret: string, step: number, digits = 6): string {
  const key = decodeBase32(secret)
  const counter = Buffer.alloc(8)
  counter.writeBigUInt64BE(BigInt(step), 0)

  const hmac = createHmac('sha1', key).update(counter).digest()
  const offset = hmac[hmac.length - 1] & 0x0f
  const binary =
    ((hmac[offset] & 0x7f) << 24) |
    ((hmac[offset + 1] & 0xff) << 16) |
    ((hmac[offset + 2] & 0xff) << 8) |
    (hmac[offset + 3] & 0xff)

  return (binary % 10 ** digits).toString().padStart(digits, '0')
}

export type MonotonicTotpCode = {
  code: string
  step: number
}

export function msUntilNextTotpStep(nowMs = Date.now(), periodSeconds = 30): number {
  const periodMs = periodSeconds * 1000
  return periodMs - (nowMs % periodMs)
}

/**
 * Wait until the current 30-second TOTP step has at least `minRemainingMs` left.
 *
 * Used before a replay-test pair so step `S` stays inside `Google2FA`'s `±1`
 * verification window across both requests (`minRemainingMs` in step `S` plus
 * the full 30s of step `S + 1`). Adding 250ms avoids landing right on the step
 * boundary.
 */
export async function waitForTotpStepHeadroom(
  minRemainingMs = 10_000,
  periodSeconds = 30,
): Promise<number> {
  const remainingMs = msUntilNextTotpStep(Date.now(), periodSeconds)
  if (remainingMs < minRemainingMs) {
    await new Promise<void>((resolve) => {
      setTimeout(resolve, remainingMs + 250)
    })
  }
  return currentTotpStep(Date.now(), periodSeconds)
}

/**
 * Generate a strictly monotonic TOTP code aligned with `MfaController`'s
 * `Google2FA::setWindow(1)` and `verifyKeyNewer($secret, $code, $lastStep, 1)`.
 *
 * Never uses negative step offsets (`-1`), which can expire across a 30-second
 * boundary during network transit. When `lastAcceptedStep` is provided, the
 * returned step is at least `lastAcceptedStep + 1`. If that step is more than
 * one step ahead of the current clock (`targetStep > nowStep + 1`), this helper
 * waits deterministically until step `targetStep - 1` begins (+250ms buffer) so
 * the code sits inside Laravel's accepted `[serverStep - 1, serverStep + 1]`
 * window when submitted.
 */
export async function generateNextMonotonicTotp(
  secret: string,
  lastAcceptedStep: number | null = null,
  periodSeconds = 30,
): Promise<MonotonicTotpCode> {
  const nowStep = currentTotpStep(Date.now(), periodSeconds)
  const targetStep = lastAcceptedStep === null ? nowStep : Math.max(nowStep, lastAcceptedStep + 1)

  if (targetStep > nowStep + 1) {
    const targetReadyMs = (targetStep - 1) * periodSeconds * 1000 + 250
    const waitMs = targetReadyMs - Date.now()
    if (waitMs > 0) {
      await new Promise<void>((resolve) => {
        setTimeout(resolve, waitMs)
      })
    }
  }

  return {
    step: targetStep,
    code: generateTotpForStep(secret, targetStep),
  }
}

export function generateTotp(secret: string, stepOffset = 0): string {
  if (!Number.isInteger(stepOffset) || stepOffset < 0) {
    throw new Error('Negative or non-integer TOTP stepOffset is disallowed; use generateNextMonotonicTotp().')
  }
  return generateTotpForStep(secret, currentTotpStep() + stepOffset)
}

export function readE2eCredentials(): E2eCredentials {
  const password = env.E2E_ADMIN_PASSWORD ?? ''
  const totpSecret = env.E2E_TOTP_SECRET ?? ''
  const rawCodes = env.E2E_RECOVERY_CODES ?? ''
  const apiOrigin = env.E2E_API_ORIGIN ?? 'http://127.0.0.1:8000'

  if (password.length < 12) {
    throw new Error('E2E_ADMIN_PASSWORD must be provided via environment (min 12 chars).')
  }
  if (!/^[A-Z2-7]{32}$/i.test(totpSecret.trim())) {
    throw new Error('E2E_TOTP_SECRET must be a 32-character Base32 secret provided via environment.')
  }

  const recoveryCodes = rawCodes
    .split(',')
    .map((entry) => entry.trim().toUpperCase())
    .filter(Boolean)

  if (recoveryCodes.length !== 10) {
    throw new Error('E2E_RECOVERY_CODES must contain exactly 10 comma-separated codes.')
  }

  return {
    password,
    totpSecret: totpSecret.trim().toUpperCase(),
    recoveryCodes,
    apiOrigin,
  }
}

export async function completeMfaLogin(
  page: Page,
  email: string,
  password: string,
  totpSecret: string,
  lastAcceptedStep = 0,
): Promise<number> {
  await page.goto('/login')
  await page.locator('#login-email').fill(email)
  await page.locator('#login-password').fill(password)

  const loginResponsePromise = page.waitForResponse(
    (response) => response.url().includes('/api/login') && response.request().method() === 'POST',
  )
  await page.getByRole('button', { name: 'Log in' }).click()
  const loginResponse = await loginResponsePromise
  expect(loginResponse.status()).toBe(200)

  await expect(page.getByRole('heading', { name: 'Two-step verification' })).toBeVisible()

  const { code, step } = await generateNextMonotonicTotp(totpSecret, lastAcceptedStep)
  await page.locator('#login-mfa-code').fill(code)

  const verifyResponsePromise = page.waitForResponse(
    (response) => response.url().includes('/api/mfa/verify') && response.request().method() === 'POST',
  )
  await page.getByRole('button', { name: 'Verify and sign in' }).click()
  const verifyResponse = await verifyResponsePromise
  expect(verifyResponse.status()).toBe(200)

  return step
}
