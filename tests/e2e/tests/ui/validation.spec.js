import { test, expect } from '@playwright/test';
import { navigateToDatabaseStep, openStep } from '../helpers.js';

/**
 * Form Validation Tests
 *
 * Tests form validation behavior without requiring database operations.
 * These tests verify client-side validation and UI feedback.
 */

test.describe('Database Form Validation', () => {
  test.setTimeout(120000);

  test.beforeEach(async ({ page }) => {
    await page.goto('/typo3-installer.php', { waitUntil: 'networkidle' });
  });

  test('should show error with invalid database credentials', async ({ page }) => {
    await navigateToDatabaseStep(page);

    // Fill form with invalid credentials
    await page.locator('#driver').selectOption('pdo_mysql');
    await page.locator('#host').fill('db');
    await page.locator('#port').fill(process.env.DB_PORT || process.env.DATABASE_PORT || '3306');
    await page.locator('#name').fill('db');
    await page.locator('#user').fill('invalid_user');
    await page.locator('#password').fill('invalid_password');

    // Wait for auto-validation to show error (uses t3-section-error component)
    await expect(page.locator('t3-section-error').first()).toBeVisible({ timeout: 15000 });
  });

  test('should hide server fields when SQLite is selected', async ({ page }) => {
    await navigateToDatabaseStep(page);

    // Initially (MySQL selected), server fields should be visible
    await expect(page.locator('#host')).toBeVisible();
    await expect(page.locator('#port')).toBeVisible();
    await expect(page.locator('#user')).toBeVisible();
    await expect(page.locator('#password')).toBeVisible();

    // Select SQLite driver
    await page.locator('#driver').selectOption('pdo_sqlite');

    // Server fields should be hidden for SQLite
    await expect(page.locator('#host')).toBeHidden();
    await expect(page.locator('#port')).toBeHidden();
    await expect(page.locator('#user')).toBeHidden();
    await expect(page.locator('#password')).toBeHidden();
    await expect(page.locator('#name')).toBeHidden();
  });

  test('should show server fields when switching back from SQLite', async ({ page }) => {
    await navigateToDatabaseStep(page);

    // Select SQLite driver first
    await page.locator('#driver').selectOption('pdo_sqlite');
    await expect(page.locator('#host')).toBeHidden();

    // Switch back to MySQL
    await page.locator('#driver').selectOption('pdo_mysql');

    // Server fields should be visible again
    await expect(page.locator('#host')).toBeVisible();
    await expect(page.locator('#port')).toBeVisible();
    await expect(page.locator('#user')).toBeVisible();
    await expect(page.locator('#password')).toBeVisible();
  });

  test('should support PostgreSQL driver selection', async ({ page }) => {
    await navigateToDatabaseStep(page);

    // Select PostgreSQL driver
    await page.locator('#driver').selectOption('pdo_pgsql');

    // Server fields should still be visible (unlike SQLite)
    await expect(page.locator('#host')).toBeVisible();
    await expect(page.locator('#port')).toBeVisible();
    await expect(page.locator('#user')).toBeVisible();
    await expect(page.locator('#password')).toBeVisible();
  });
});

// Playwright waits for "aria-disabled" to end, but a click has to show what is wrong
const submit = (page, name) => page.getByRole('button', { name }).click({ force: true });

test.describe('Admin Form Validation', () => {
  const emptyAdmin = { admin: { username: '', password: '', email: '' } };

  // The rules of TYPO3's default password policy, otherwise "typo3 setup" fails after Composer is done
  for (const [password, error] of [
    ['Pass.1', 'at least 8 characters'],
    ['password.1', 'uppercase letter'],
    ['PASSWORD.1', 'lowercase letter'],
    ['Password.', 'one number'],
    ['Password1', 'special character']
  ]) {
    test(`rejects the password ${password}`, async ({ page }) => {
      await openStep(page, 'admin', { admin: { username: 'admin', password: '', email: 'admin@example.com' } });
      await page.locator('#password').fill(password);
      await submit(page, 'Continue');

      await expect(page.locator('#password-desc')).toContainText(error);
      await expect(page.locator('h2')).toHaveText('Admin Account');
    });
  }

  test('accepts a password that TYPO3 accepts', async ({ page }) => {
    await openStep(page, 'admin', { admin: { username: 'admin', password: '', email: 'admin@example.com' } });
    await page.locator('#password').fill('Password.1');
    await submit(page, 'Continue');

    await expect(page.locator('h2')).toHaveText('Site Configuration');
  });

  test('shows the password strength', async ({ page }) => {
    await openStep(page, 'admin', emptyAdmin);
    await page.locator('#password').fill('abc');
    await expect(page.locator('.password-strength')).toContainText('Weak');

    await page.locator('#password').fill('SecurePass123!');
    await expect(page.locator('.password-strength')).toContainText('Strong');
  });

  test('explains an invalid email address', async ({ page }) => {
    await openStep(page, 'admin', emptyAdmin);
    await page.locator('#email').fill('invalid-email');
    await page.locator('#email').blur();

    await expect(page.locator('#email')).toHaveAttribute('aria-invalid', 'true');
    await expect(page.locator('#email-desc')).toHaveText('Please enter a valid email address');
  });
});

test.describe('Site Form Validation', () => {
  test('requires a site name', async ({ page }) => {
    await openStep(page, 'site', { site: { name: '', baseUrl: 'https://example.com' } });
    await submit(page, 'Start Installation');

    await expect(page.locator('#siteName-desc')).toHaveText('Site name is required');
  });

  test('fills in the base URL', async ({ page, baseURL }) => {
    await openStep(page, 'site', { site: { name: 'Test', baseUrl: '' } });

    await expect(page.locator('#baseUrl')).toHaveValue(new URL(baseURL).origin);
  });

  for (const url of ['ftp://example.com', 'example.com', 'https://']) {
    test(`rejects the base URL ${url}`, async ({ page }) => {
      await openStep(page, 'site');
      await page.locator('#baseUrl').fill(url);
      await submit(page, 'Start Installation');

      await expect(page.locator('#baseUrl-desc')).toContainText('http:// or https://');
      await expect(page.locator('h2')).toHaveText('Site Configuration');
    });
  }
});
