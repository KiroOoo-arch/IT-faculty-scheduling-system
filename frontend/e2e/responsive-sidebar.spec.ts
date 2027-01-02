import { expect, test } from '@playwright/test'

/*
 * Responsive fixed-sidebar and mobile/tablet drawer tests based on the actual
 * 1024px CSS breakpoint in `AdminDashboard.css`. Uses `storageState` (0 logins).
 */
test.describe('Dashboard V2 responsive sidebar and drawer', () => {
  test('desktop viewport (>=1024px) displays permanent fixed sidebar while scrolling', async ({ page }) => {
    await page.setViewportSize({ width: 1280, height: 800 })
    await page.goto('/dashboard')
    await expect(page.getByRole('heading', { name: 'Technology Scheduling Center' })).toBeVisible()

    const desktopSidebar = page.locator('.itfss-cc-sidebar-desktop')
    await expect(desktopSidebar).toBeVisible()
    const position = await desktopSidebar.evaluate((el) => window.getComputedStyle(el).position)
    expect(position).toBe('fixed')

    await expect(page.getByRole('button', { name: 'Open navigation menu' })).toBeHidden()

    await page.evaluate(() => window.scrollTo(0, 400))
    await expect(desktopSidebar).toBeVisible()
    const box = await desktopSidebar.boundingBox()
    expect(box).not.toBeNull()
    expect(box?.y ?? -1).toBe(0)
  })

  for (const viewport of [
    { label: 'mobile', width: 390, height: 844 },
    { label: 'tablet', width: 768, height: 1024 },
  ]) {
    test(`${viewport.label} viewport (${viewport.width}x${viewport.height}) opens, Escape-closes with focus return, and navigates drawer`, async ({ page }) => {
      await page.setViewportSize({ width: viewport.width, height: viewport.height })
      await page.goto('/dashboard')
      await expect(page.getByRole('heading', { name: 'Technology Scheduling Center' })).toBeVisible()

      await expect(page.locator('.itfss-cc-sidebar-desktop')).toBeHidden()

      const openButton = page.getByRole('button', { name: 'Open navigation menu' })
      await expect(openButton).toBeVisible()
      await openButton.click()

      const drawer = page.locator('#itfss-sidebar-drawer')
      await expect(drawer).toBeVisible()
      await expect(drawer).toHaveAttribute('role', 'dialog')

      const closeButton = page.getByRole('button', { name: 'Close navigation menu' })
      await expect(closeButton).toBeFocused()

      // Escape closes drawer and restores focus to the trigger button.
      await page.keyboard.press('Escape')
      await expect(drawer).toBeHidden()
      await expect(openButton).toBeFocused()

      // Reopen drawer and navigate to Sections; drawer closes on navigation.
      await openButton.click()
      await expect(drawer).toBeVisible()
      await drawer.getByRole('link', { name: 'Sections' }).click()
      await expect(page).toHaveURL(/\/admin\/sections$/)
    })
  }
})
