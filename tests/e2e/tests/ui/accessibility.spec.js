import { test, expect } from '@playwright/test';
import { checkAccessibility, navigateToDatabaseStep, openStep } from '../helpers.js';

/**
 * WCAG Accessibility Tests
 *
 * Tests WCAG 2.2 accessibility compliance without requiring full installation.
 * The steps use mocked API responses, the full-flows tests scan them with real data.
 *
 * WCAG Requirements Tested:
 * - 1.4.3 Contrast (Minimum) - AA: Text 4.5:1, Large text 3:1
 * - 1.4.11 Non-text Contrast - AA: UI components 3:1
 */

const failure = {
  status: 500,
  contentType: 'application/json',
  body: JSON.stringify({ error: true, message: 'Something went wrong' })
};

for (const theme of ['light', 'dark']) {
  test.describe(`Accessibility - ${theme} mode`, () => {
    for (const step of ['packages', 'requirements', 'database', 'admin', 'site', 'install']) {
      test(`${step} step`, async ({ page }) => {
        await openStep(page, step, {}, theme);
        await expect(page.locator('h2')).toBeVisible();
        await checkAccessibility(page, `${step} - ${theme}`);
      });
    }

    test('invalid fields', async ({ page }) => {
      await openStep(page, 'admin', { admin: { username: 'a', password: 'abc', email: 'invalid' } }, theme);
      await expect(page.locator('.error-text')).toHaveCount(3);
      await checkAccessibility(page, `Invalid fields - ${theme}`);
    });

    test('failed requirements check', async ({ page }) => {
      await openStep(page, 'requirements', { requirements: { checked: false } }, theme, { 'validate-requirements': failure });
      await expect(page.locator('t3-section-error')).toContainText('Requirements Check Failed');
      await checkAccessibility(page, `Failed requirements check - ${theme}`);
    });

    test('failed installation', async ({ page }) => {
      await openStep(page, 'install', {}, theme, { install: failure });
      await expect(page.locator('t3-section-error')).toContainText('Something went wrong');
      await checkAccessibility(page, `Failed installation - ${theme}`);
    });

    test('PHP version mismatch', async ({ page }) => {
      await openStep(page, 'requirements', {
        phpDetection: { checked: true, mismatch: true, fpmVersion: '8.3.0', cliVersion: '8.2.0', selectedBinary: null, availableVersions: [{ path: '/usr/bin/php8.3', version: '8.3.0' }] }
      }, theme);
      await page.getByRole('button', { name: 'Enter custom PHP path' }).click();
      await checkAccessibility(page, `PHP version mismatch - ${theme}`);
    });
  });
}

// A window of 1280 x 1024 pixels with 200 % and 400 % zoom, WCAG 1.4.10
for (const [zoom, viewport] of [[200, { width: 640, height: 512 }], [400, { width: 320, height: 256 }]]) {
  test.describe(`Accessibility - ${zoom} % zoom`, () => {
    test.use({ viewport });

    for (const step of ['packages', 'requirements', 'database', 'admin', 'site', 'install']) {
      test(`${step} step needs no horizontal scrolling`, async ({ page }) => {
        await openStep(page, step);
        await expect(page.locator('h2')).toBeVisible();
        expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(viewport.width);
      });
    }
  });
}

test.describe('Accessibility - Error States', () => {
  test.setTimeout(120000);

  test('database error state should be accessible', async ({ page }) => {
    await page.goto('/typo3-installer.php', { waitUntil: 'networkidle' });

    await navigateToDatabaseStep(page);

    // Fill form with invalid credentials to trigger error
    await page.locator('#driver').selectOption('pdo_mysql');
    await page.locator('#host').fill('invalid-host');
    await page.locator('#port').fill(process.env.DB_PORT || process.env.DATABASE_PORT || '3306');
    await page.locator('#name').fill('invalid_db');
    await page.locator('#user').fill('invalid_user');
    await page.locator('#password').fill('invalid_password');

    // Wait for auto-validation to show error (uses t3-section-error component)
    await page.locator('t3-section-error').waitFor({ state: 'visible', timeout: 30000 });

    // Check accessibility of error state
    await checkAccessibility(page, 'Database - Error State');
  });
});

test.describe('Accessibility - Theme Toggle', () => {
  test('theme toggle should switch modes correctly', async ({ page }) => {
    await page.goto('/typo3-installer.php', { waitUntil: 'networkidle' });
    await page.waitForSelector('h2:has-text("Select Packages")');

    // Light mode first
    await checkAccessibility(page, 'Initial - Light Mode');

    // Switch to dark mode
    const darkModeButton = page.locator('t3-theme-toggle .theme-btn[title="Dark mode"]');
    if (await darkModeButton.isVisible()) {
      await darkModeButton.click();
      await page.waitForTimeout(500);

      await checkAccessibility(page, 'After Toggle - Dark Mode');

      // Switch back to light mode
      const lightModeButton = page.locator('t3-theme-toggle .theme-btn[title="Light mode"]');
      if (await lightModeButton.isVisible()) {
        await lightModeButton.click();
        await page.waitForTimeout(500);

        await checkAccessibility(page, 'After Toggle Back - Light Mode');
      }
    }
  });
});
