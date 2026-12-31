import test from 'node:test'
import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import { dirname, resolve } from 'node:path'
import { fileURLToPath } from 'node:url'

const __dirname = dirname(fileURLToPath(import.meta.url))
const frontendRoot = resolve(__dirname, '..')

function read(rel) {
  return readFileSync(resolve(frontendRoot, rel), 'utf8')
}

test('AuthProvider implements 5-state MFA machine, memory-only challenge, and preserves logoutFlow coordinator', () => {
  const provider = read('src/context/AuthProvider.tsx')
  const authMod = read('src/context/auth.ts')

  for (const state of ['authResolving', 'signedOut', 'challengePending', 'restricted', 'authenticated']) {
    assert.match(authMod, new RegExp(`'${state}'`))
  }

  assert.match(provider, /challengeRef = useRef<string \| null>\(null\)/)
  assert.doesNotMatch(provider, /localStorage\.setItem\([^)]*challenge/i)
  assert.doesNotMatch(provider, /sessionStorage/i)
  assert.match(provider, /createLogoutCoordinator/)
  assert.match(provider, /fetchImpl:\s*\(input,\s*init\)\s*=>\s*apiFetch\(input,\s*init\)/)
  assert.match(provider, /meAbortRef\.current\?\.abort\(\)/)
  assert.match(provider, /challengeRef\.current = null/)
})

test('auth.ts provides CSRF cookie bootstrap, single 419 retry, credentialed apiFetch, and excludes login/logout from 401 redirect', () => {
  const authMod = read('src/context/auth.ts')

  assert.match(authMod, /API_BASE_URL = import\.meta\.env\.VITE_API_BASE_URL \?\? '\/api'/)
  assert.match(authMod, /CSRF_COOKIE_URL/)
  assert.match(authMod, /X-XSRF-TOKEN/)
  assert.match(authMod, /credentials: 'include'/)
  assert.match(authMod, /response\.status === 419/)
  assert.match(authMod, /shouldInterceptUnauthorized\(url\)/)
  // 403 must never clear the restricted enrollment token.
  assert.doesNotMatch(authMod, /response\.status === 403/)
})

test('LoginPage, MfaEnrollPage, MfaSettingsPage, and App.tsx wire all MFA routes and sanitize QR SVG', () => {
  const login = read('src/pages/LoginPage.tsx')
  const enroll = read('src/pages/MfaEnrollPage.tsx')
  const settings = read('src/pages/MfaSettingsPage.tsx')
  const app = read('src/App.tsx')

  assert.match(login, /challengePending/)
  assert.match(login, /verifyMfa/)
  assert.match(login, /useRecoveryCode/)
  assert.match(login, /cancelChallenge/)

  assert.match(enroll, /safeQrDataUri/)
  assert.doesNotMatch(enroll, /dangerouslySetInnerHTML/)
  assert.match(enroll, /\/mfa\/enroll\/confirm/)

  assert.match(settings, /\/mfa\/recovery-codes\/regenerate/)
  assert.match(settings, /\/mfa\/disable/)

  assert.match(app, /path="\/mfa\/enroll"/)
  assert.match(app, /path="\/mfa\/settings"/)
  assert.match(app, /EnrollRoute/)
  assert.match(app, /SettingsRoute/)
})

test('All Track A frontend API modules use apiFetch instead of raw fetch', () => {
  const apiModules = [
    'src/pages/AdminDashboard.tsx',
    'src/pages/admin/FacultyPage.tsx',
    'src/pages/admin/ReportsPage.tsx',
    'src/pages/admin/RoomsPage.tsx',
    'src/pages/admin/ScheduleSessionEditor.tsx',
    'src/pages/admin/SectionsPage.tsx',
    'src/pages/admin/SubjectsPage.tsx',
    'src/pages/admin/UsersPage.tsx',
    'src/pages/PrintableFacultySchedule.tsx',
    'src/pages/PrintableSchedule.tsx',
    'src/utils/legal.ts',
  ]

  for (const rel of apiModules) {
    const src = read(rel)
    assert.match(src, /\bapiFetch\(/, `${rel} must call apiFetch()`)
    assert.doesNotMatch(src, /(?<!api)(?<![\w.])fetch\(/, `${rel} must not use raw fetch()`)
  }
})

test('UsersPage satisfies current_password reauthentication contract and AdminDashboard preserves all 7 routes plus /mfa/settings', () => {
  const users = read('src/pages/admin/UsersPage.tsx')
  const dashboard = read('src/pages/AdminDashboard.tsx')

  assert.match(users, /PasswordConfirmDialog/)
  assert.match(users, /current_password/)
  assert.match(users, /from '\.\.\/\.\.\/context\/auth'/)

  for (const route of ['/dashboard', '/admin/users', '/admin/faculty', '/admin/subjects', '/admin/rooms', '/admin/sections', '/admin/reports', '/mfa/settings']) {
    assert.match(dashboard, new RegExp(route.replace(/\//g, '\\/')))
  }
})
