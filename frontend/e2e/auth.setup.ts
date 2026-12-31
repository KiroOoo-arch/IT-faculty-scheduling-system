import { mkdirSync } from 'node:fs'
import { dirname } from 'node:path'
import { expect, test } from '@playwright/test'
import { completeMfaLogin, E2E_ACCOUNTS, readE2eCredentials } from './fixtures/totp'

const AUTH_STATE_PATH = 'e2e/.auth/admin.json'

test('authenticate dashboard admin into reusable storageState', async ({ page }) => {
  const { password, totpSecret } = readE2eCredentials()

  await completeMfaLogin(page, E2E_ACCOUNTS.dashboard, password, totpSecret, 0)
  await expect(page).toHaveURL(/\/dashboard$/)
  await expect(page.getByRole('heading', { name: 'Technology Scheduling Center' })).toBeVisible()

  mkdirSync(dirname(AUTH_STATE_PATH), { recursive: true })
  await page.context().storageState({ path: AUTH_STATE_PATH })
})
