import { expect, test } from '@playwright/test'
import { completeMfaLogin, E2E_ACCOUNTS, readE2eCredentials } from './fixtures/totp'

/*
 * Authenticated Dashboard V2, BIT/ELEC module navigation, printable views, and
 * Terms of Use acceptance gate.
 *
 * Uses `e2e/.auth/admin.json` storageState for workspace checks (0 extra logins)
 * and spends exactly 1 login for the unaccepted Terms identity (`e2e-terms@itfss.invalid`).
 */
test.describe('Dashboard V2 and BIT/ELEC modules', () => {
  test('renders seeded BIT/ELEC schedules and navigates all sidebar modules cleanly', async ({ page }) => {
    const pageErrors: string[] = []
    page.on('pageerror', (err) => pageErrors.push(err.message))

    await page.goto('/dashboard')
    await expect(page.getByRole('heading', { name: 'Technology Scheduling Center' })).toBeVisible()

    // Scope strictly to visible Schedule Review cards so locators never match
    // hidden <option> elements inside the Generate Schedule <select>.
    const reviewCards = page.locator('section[aria-labelledby="schedule-review-heading"] article.itfss-cc-card')
    const bitCard = reviewCards.filter({ hasText: 'BIT-1A — Year 1 (1st Semester)' })
    const elecCard = reviewCards.filter({ hasText: 'ELEC-1A — Year 1 (1st Semester)' })

    await expect(bitCard).toHaveCount(1)
    await expect(bitCard).toBeVisible()
    await expect(bitCard.getByText('BIT-1A — Year 1 (1st Semester)')).toBeVisible()
    await expect(bitCard.getByText('E2E-BIT101')).toBeVisible()
    await expect(bitCard.getByText('Engr. E2E BIT Instructor')).toBeVisible()

    await expect(elecCard).toHaveCount(1)
    await expect(elecCard).toBeVisible()
    await expect(elecCard.getByText('ELEC-1A — Year 1 (1st Semester)')).toBeVisible()
    await expect(elecCard.getByText('E2E-ELEC101')).toBeVisible()
    await expect(elecCard.getByText('Engr. E2E ELEC Instructor')).toBeVisible()

    const moduleRoutes: Array<{ label: string; url: RegExp }> = [
      { label: 'Users', url: /\/admin\/users$/ },
      { label: 'Faculty', url: /\/admin\/faculty$/ },
      { label: 'Subjects', url: /\/admin\/subjects$/ },
      { label: 'Rooms', url: /\/admin\/rooms$/ },
      { label: 'Sections', url: /\/admin\/sections$/ },
      { label: 'Reports', url: /\/admin\/reports$/ },
      { label: 'Security', url: /\/mfa\/settings$/ },
    ]

    for (const target of moduleRoutes) {
      await page.goto('/dashboard')
      await page
        .getByRole('navigation', { name: 'Primary administration modules' })
        .getByRole('link', { name: target.label })
        .click()
      await expect(page).toHaveURL(target.url)
      await expect(page.locator('body')).not.toBeEmpty()
    }

    expect(pageErrors).toEqual([])
  })

  test('printable schedule and printable faculty schedule render seeded records', async ({ page }) => {
    await page.goto('/dashboard')

    const ids = await page.evaluate(async () => {
      const token = window.localStorage.getItem('token')
      const headers = { Authorization: `Bearer ${token}`, Accept: 'application/json' }
      const schedulesResp = await window.fetch('/api/schedules', { headers, credentials: 'include' })
      const facultiesResp = await window.fetch('/api/faculties', { headers, credentials: 'include' })

      if (!schedulesResp.ok) {
        throw new Error(`Expected /api/schedules 200, received ${schedulesResp.status}`)
      }
      if (!facultiesResp.ok) {
        throw new Error(`Expected /api/faculties 200, received ${facultiesResp.status}`)
      }

      const schedules = (await schedulesResp.json()) as Array<{
        id: number
        status: string
        section?: { name?: string }
      }>
      const faculties = (await facultiesResp.json()) as Array<{
        id: number
        employee_no?: string | null
        name?: string
      }>

      // Select seeded BIT-1A published schedule and E2E-FAC-001 deterministically
      // instead of assuming response array ordering.
      const publishedBit = schedules.find(
        (s) => s.status === 'published' && s.section?.name === 'BIT-1A',
      )
      const bitFaculty = faculties.find((f) => f.employee_no === 'E2E-FAC-001')

      return {
        scheduleId: typeof publishedBit?.id === 'number' ? publishedBit.id : null,
        facultyId: typeof bitFaculty?.id === 'number' ? bitFaculty.id : null,
        facultyName: bitFaculty?.name ?? null,
        facultyEmployeeNo: bitFaculty?.employee_no ?? null,
      }
    })

    expect(ids.scheduleId).not.toBeNull()
    expect(ids.facultyId).not.toBeNull()
    expect(ids.facultyEmployeeNo).toBe('E2E-FAC-001')
    expect(ids.facultyName).toBe('Engr. E2E BIT Instructor')

    await page.goto(`/print-schedule?schedule=${ids.scheduleId}`)
    await expect(page.getByText('Loading schedule...')).toBeHidden()
    await expect(page.getByText('Failed to load schedule')).toHaveCount(0)
    await expect(page.getByText('BIT-1A — Year 1')).toBeVisible()
    await expect(page.getByText('E2E-BIT101')).toBeVisible()
    await expect(page.getByText('Engr. E2E BIT Instructor')).toBeVisible()

    await page.goto(`/print-faculty-schedule?faculty=${ids.facultyId}`)
    await expect(page.getByText('Loading schedule...')).toBeHidden()
    await expect(page.getByText('Failed to load the faculty schedule')).toHaveCount(0)
    await expect(page.getByText('Engr. E2E BIT Instructor')).toBeVisible()
    await expect(page.getByText('E2E-BIT101').first()).toBeVisible()
    await expect(page.getByText('BIT-1A').first()).toBeVisible()
  })
})

test.describe('Terms of Use acceptance gate', () => {
  test.use({ storageState: { cookies: [], origins: [] } })

  test('blocks dashboard until unaccepted admin accepts current Terms version', async ({ page }) => {
    const { password, totpSecret } = readE2eCredentials()

    await completeMfaLogin(page, E2E_ACCOUNTS.terms, password, totpSecret, 0)
    await expect(page).toHaveURL(/\/dashboard$/)
    await expect(page.getByRole('heading', { name: 'Terms of Use' })).toBeVisible()

    const acceptButton = page.getByRole('button', { name: 'Accept and continue' })
    await expect(acceptButton).toBeDisabled()

    await page.getByLabel(/I have read and accept the Terms of Use, version/).check()
    await expect(acceptButton).toBeEnabled()

    const acceptPromise = page.waitForResponse(
      (res) => res.url().includes('/api/terms/acceptance') && res.request().method() === 'POST',
    )
    await acceptButton.click()
    expect([200, 201]).toContain((await acceptPromise).status())

    await expect(page.getByRole('heading', { name: 'Technology Scheduling Center' })).toBeVisible()

    // Acceptance persists across reload.
    await page.reload()
    await expect(page.getByRole('heading', { name: 'Technology Scheduling Center' })).toBeVisible()
    await expect(page.getByRole('heading', { name: 'Terms of Use' })).toHaveCount(0)
  })
})
