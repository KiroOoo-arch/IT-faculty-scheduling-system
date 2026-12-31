import { env } from 'node:process'
import { defineConfig, devices } from '@playwright/test'

/*
 * Phase 1 Playwright E2E configuration (dormant until explicitly executed on a
 * supported Linux runner with an isolated PostgreSQL `itfss_e2e_ci` database
 * and Laravel running under `APP_ENV=e2e`).
 *
 * Projects map 1:1 to independent CI jobs so each job stays strictly inside
 * `POST /api/login`'s `throttle:5,1` IP budget without weakening production
 * throttles.
 */
const baseURL = env.E2E_BASE_URL ?? 'http://127.0.0.1:5173'

export default defineConfig({
  testDir: './e2e',
  fullyParallel: false,
  forbidOnly: Boolean(env.CI),
  retries: 0,
  workers: 1,
  timeout: 45_000,
  expect: {
    timeout: 10_000,
  },
  reporter: [
    ['list'],
    ['junit', { outputFile: 'test-results/junit.xml' }],
  ],
  use: {
    baseURL,
    // MFA enrollment and recovery screens display plaintext TOTP secrets, QR
    // SVGs, and recovery codes, and Playwright traces capture cookies and
    // Authorization headers. Keep trace, screenshot, and video disabled so
    // sensitive failure artifacts are never persisted in `frontend/test-results/`.
    trace: 'off',
    screenshot: 'off',
    video: 'off',
  },
  webServer:
    env.E2E_START_VITE === 'true'
      ? {
          command: 'npx vite --host 127.0.0.1 --port 5173 --strictPort',
          url: baseURL,
          reuseExistingServer: false,
          timeout: 60_000,
        }
      : undefined,
  projects: [
    {
      name: 'setup',
      testMatch: /auth\.setup\.ts/,
      use: { ...devices['Desktop Chrome'] },
    },
    {
      name: 'auth-mfa',
      testMatch: /auth-mfa\.spec\.ts/,
      use: { ...devices['Desktop Chrome'] },
    },
    {
      name: 'recovery',
      testMatch: /mfa-recovery\.spec\.ts/,
      use: { ...devices['Desktop Chrome'] },
    },
    {
      name: 'session-csrf',
      testMatch: /session-csrf\.spec\.ts/,
      use: { ...devices['Desktop Chrome'] },
    },
    {
      name: 'workspace-ui',
      testMatch: /(dashboard-modules|responsive-sidebar)\.spec\.ts/,
      dependencies: ['setup'],
      use: {
        ...devices['Desktop Chrome'],
        storageState: 'e2e/.auth/admin.json',
      },
    },
  ],
})
