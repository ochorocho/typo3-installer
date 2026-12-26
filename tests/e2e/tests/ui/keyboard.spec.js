import { test, expect } from '@playwright/test';
import { openStep } from '../helpers.js';

/**
 * The wizard with the keyboard only, and what screen readers get to know.
 */
const heading = page => page.locator('h2');
const announcement = page => page.locator('installer-app > .installer > [role="status"]');

/** Presses Tab until the element has the focus, fails if it can't be reached */
async function tabTo(page, locator, maxTabs = 60) {
  for (let i = 0; i < maxTabs; i++) {
    await page.keyboard.press('Tab');
    if (await locator.evaluate(element => element === document.activeElement)) return;
  }
  throw new Error(`Not reachable with the keyboard: ${locator}`);
}

test('goes through the wizard with the keyboard', async ({ page }) => {
  await openStep(page, 'packages');
  await tabTo(page, page.getByRole('button', { name: 'Continue' }));
  await page.keyboard.press('Enter');

  await expect(heading(page)).toHaveText('System Requirements');
  await expect(heading(page)).toBeFocused();
  await tabTo(page, page.getByRole('button', { name: 'Continue' }));
  await page.keyboard.press('Enter');

  await expect(heading(page)).toHaveText('Database Configuration');
  await expect(heading(page)).toBeFocused();
  await tabTo(page, page.getByRole('button', { name: 'Continue' }));
  await expect(page.locator('.alert-success')).toBeVisible();
  await page.keyboard.press('Enter');

  await expect(heading(page)).toHaveText('Admin Account');
  await tabTo(page, page.getByLabel('Username'));
  await page.keyboard.press('ControlOrMeta+A');
  await page.keyboard.type('admin');
  await tabTo(page, page.getByRole('button', { name: 'Continue' }));
  await page.keyboard.press('Space');

  await expect(heading(page)).toHaveText('Site Configuration');
  await tabTo(page, page.getByRole('button', { name: 'Start Installation' }));
  await page.keyboard.press('Enter');

  await expect(page.locator('.success-message')).toBeVisible();
  await expect(announcement(page)).toHaveText('Installation complete');
  await tabTo(page, page.getByRole('link', { name: 'Go to TYPO3 Backend' }));
});

for (const key of ['Enter', 'Space']) {
  test(`opens a step in the header with ${key}`, async ({ page }) => {
    await openStep(page, 'packages');
    const step = page.getByRole('button', { name: /^Admin/ });
    await tabTo(page, step);
    await page.keyboard.press(key);

    await expect(heading(page)).toHaveText('Admin Account');
    await expect(heading(page)).toBeFocused();
    await expect(step).toHaveAttribute('aria-current', 'step');
    await expect(page.locator('[aria-current]')).toHaveCount(1);
    await expect(page).toHaveTitle('Admin - TYPO3 Installer');
  });
}

test('explains why an incomplete form can not be continued', async ({ page }) => {
  await openStep(page, 'admin', { admin: { username: '', password: '', email: '' } });
  const button = page.getByRole('button', { name: 'Continue' });
  await tabTo(page, button);
  await page.keyboard.press('Enter');

  await expect(page.getByLabel('Username')).toBeFocused();
  await expect(page.getByLabel('Username')).toHaveAttribute('aria-invalid', 'true');
  await expect(announcement(page)).toHaveText('This step is not complete yet');
  // The following steps were not visited yet, so they are no errors
  await expect(page.locator('.step-indicator.has-error')).toHaveCount(1);
});

test('names the missing database fields', async ({ page }) => {
  await openStep(page, 'database', {
    database: { driver: 'pdo_mysql', host: 'db', port: '3306', name: '', user: '', password: '', tested: false, valid: false }
  });
  await tabTo(page, page.getByRole('button', { name: 'Continue' }));
  await page.keyboard.press('Enter');

  await expect(page.getByRole('alert')).toContainText('Database Name, Username');
});

test('opens the PHP information with the keyboard', async ({ page }) => {
  await openStep(page, 'packages');
  const toggle = page.getByRole('button', { name: 'PHP Information' });
  await tabTo(page, toggle);
  await expect(toggle).toHaveAttribute('aria-expanded', 'false');
  await page.keyboard.press('Enter');

  await expect(toggle).toHaveAttribute('aria-expanded', 'true');
  await expect(page.getByTitle('PHP Information')).toBeVisible();
});

test('announces the result of the requirements check', async ({ page }) => {
  await openStep(page, 'requirements', { requirements: { checked: false, passed: false, results: [] } });

  await expect(announcement(page)).toHaveText('Requirements checked: 1 passed, 0 failed, 1 with a warning');
});

test('keeps the focus after the installer was deleted', async ({ page }) => {
  await openStep(page, 'install');
  await tabTo(page, page.getByRole('button', { name: 'Delete Installer' }));
  await page.keyboard.press('Enter');

  await expect(page.getByText('The installer was deleted from your server.')).toBeFocused();
});

for (const theme of ['light', 'dark']) {
  test(`shows a focus outline with enough contrast in ${theme} mode`, async ({ page }) => {
    await openStep(page, 'admin', {}, theme);
    for (const element of [page.getByLabel('Username'), page.getByRole('button', { name: 'Continue' }), page.getByRole('button', { name: /^Site/ })]) {
      await tabTo(page, element);
      const { outline, background, style } = await element.evaluate(node => {
        const rgb = color => color.match(/[\d.]+/g).slice(0, 3).map(Number);
        return {
          outline: rgb(getComputedStyle(node).outlineColor),
          style: getComputedStyle(node).outlineStyle,
          background: rgb(getComputedStyle(node.closest('.content, .installer-progress-bar').closest('.shadow-radius')).backgroundColor)
        };
      });
      const luminance = color => {
        const [r, g, b] = color.map(value => value / 255).map(value => value <= 0.04045 ? value / 12.92 : ((value + 0.055) / 1.055) ** 2.4);
        return 0.2126 * r + 0.7152 * g + 0.0722 * b;
      };
      const [light, dark] = [luminance(outline), luminance(background)].sort((a, b) => b - a);
      expect(style).toBe('solid');
      expect((light + 0.05) / (dark + 0.05), `outline ${outline} on ${background}`).toBeGreaterThanOrEqual(3);
    }
  });
}
