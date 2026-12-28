import { test, expect } from '@playwright/test';
import { openStep } from '../helpers.js';

/**
 * Decisions and errors within the wizard, with mocked API responses.
 */
const json = (data, status = 200) => ({ status, contentType: 'application/json', body: JSON.stringify(data) });
const sse = (event, data) => ({ status: 200, contentType: 'text/event-stream', body: `event: ${event}\ndata: ${JSON.stringify(data)}\n\n` });
const heading = page => page.locator('h2');
const button = (page, name) => page.getByRole('button', { name, exact: true });

/** Resolves with the body of the next request to a route */
const nextRequest = async (page, route) =>
  (await page.waitForRequest(request => request.url().endsWith(`route=api/${route}`))).postDataJSON();

test.describe('Other PHP version for the CLI', () => {
  const mismatch = {
    phpDetection: {
      checked: true, mismatch: true, fpmVersion: '8.3.0', cliVersion: '8.2.0', selectedBinary: null,
      availableVersions: [{ path: '/usr/bin/php8.3', version: '8.3.0' }]
    }
  };

  test('needs a decision, which is used for the installation', async ({ page }) => {
    await openStep(page, 'requirements', mismatch);
    await expect(button(page, 'Continue')).toHaveAttribute('aria-disabled', 'true');

    await page.locator('#php-binary-select').selectOption('/usr/bin/php8.3');
    await button(page, 'Continue').click();
    await button(page, 'Continue').click();
    await button(page, 'Continue').click();
    const request = nextRequest(page, 'install');
    await button(page, 'Start Installation').click();

    expect((await request).phpBinary).toBe('/usr/bin/php8.3');
  });

  test('accepts an own path', async ({ page }) => {
    await openStep(page, 'requirements', mismatch, 'light', {
      'validate-php-binary': json({ success: true, valid: true, version: '8.3.0', matchesFpm: true, resolvedPath: '/opt/php/bin/php' })
    });
    await button(page, 'Enter custom PHP path').click();
    await page.getByLabel('Custom PHP binary path').fill(' /opt/php ');
    const request = nextRequest(page, 'validate-php-binary');
    await button(page, 'Validate').click();

    expect(await request).toEqual({ binaryPath: '/opt/php' });
    await expect(page.locator('.validation-result')).toContainText('Matches web server version');
    await expect(page.locator('.validation-result')).toContainText('Resolves to: /opt/php/bin/php');
    await expect(button(page, 'Continue')).toHaveAttribute('aria-disabled', 'false');
  });

  test('explains why an own path does not work', async ({ page }) => {
    await openStep(page, 'requirements', mismatch, 'light', {
      'validate-php-binary': json({ success: true, valid: false, error: 'File not found', debugInfo: 'stat failed' })
    });
    await button(page, 'Enter custom PHP path').click();
    await page.getByLabel('Custom PHP binary path').fill('/opt/php');
    await button(page, 'Validate').click();

    await expect(page.locator('.validation-result.error')).toContainText('File not found');
    await expect(button(page, 'Continue')).toHaveAttribute('aria-disabled', 'true');
  });
});

test.describe('Failed installation', () => {
  const failed = { 'install-stream': sse('error', { message: 'Composer command failed', details: 'Not enough memory' }) };

  test.beforeEach(async ({ page }) => {
    await openStep(page, 'site', {}, 'light', failed);
    await button(page, 'Start Installation').click();
    await expect(page.locator('t3-section-error')).toContainText('Composer command failed');
    // The next attempt works
    await page.route(/route=api\/install-stream$/, route => route.fulfill(sse('complete', { message: 'Done', backendUrl: '/typo3/' })));
  });

  test('can be repeated', async ({ page }) => {
    await button(page, 'Retry Installation').click();

    await expect(heading(page)).toHaveText('TYPO3 Installed');
  });

  test('starts again after going back, with all entries', async ({ page }) => {
    await button(page, 'Go Back to Configuration').click();
    await expect(page.locator('#siteName')).toHaveValue('Test');
    await page.locator('#siteName').fill('New name');
    const request = nextRequest(page, 'install');
    await button(page, 'Start Installation').click();

    expect(await request).toMatchObject({ site: { name: 'New name' }, admin: { username: 'admin', password: 'SecurePass123!' } });
    await expect(heading(page)).toHaveText('TYPO3 Installed');
  });
});

test.describe('Packages', () => {
  const packagesOf = version => ({
    success: true,
    packages: {
      'typo3/cms-core': { name: 'Core', description: 'Core', required: true },
      'typo3/cms-form': { name: 'Form', description: `Form ${version}` },
      'typo3/cms-seo': { name: 'Seo', description: `SEO ${version}` }
    },
    required: ['typo3/cms-core'],
    recommended: ['typo3/cms-seo', 'typo3/cms-not-available']
  });
  const versions = { versions: [{ version: '15.0', latest: '15.0.1' }, { version: '14.3', latest: '14.3.2' }] };
  const selected = page => page.evaluate(() => JSON.parse(sessionStorage.getItem('typo3-installer-state')).packages.selected);

  test('selects the required and the available recommended ones for another version', async ({ page }) => {
    await openStep(page, 'packages', versions, 'light', { packages: json(packagesOf('15.0')) });
    await page.locator('#typo3-version').selectOption('15.0');

    await expect(page.locator('t3-package-list')).toContainText('SEO 15.0');
    await expect.poll(() => selected(page)).toEqual(['typo3/cms-core', 'typo3/cms-seo']);
  });

  test('can be selected all at once, but the required ones stay', async ({ page }) => {
    await openStep(page, 'packages', versions, 'light', { packages: json(packagesOf('15.0')) });
    await page.locator('#typo3-version').selectOption('15.0');
    const all = page.locator('#select-all-extensions');
    await expect(page.locator('t3-package-list')).toContainText('Core Extensions (1/2)');

    await all.check();
    await expect.poll(() => selected(page)).toEqual(['typo3/cms-core', 'typo3/cms-seo', 'typo3/cms-form']);
    await all.uncheck();
    await expect.poll(() => selected(page)).toEqual(['typo3/cms-core']);
  });

  test('belong to the last version after two quick changes', async ({ page }) => {
    await openStep(page, 'packages', versions);
    let answerFirst;
    const firstIsWaiting = new Promise(resolve => { answerFirst = resolve; });
    await page.route(/route=api\/packages$/, async route => {
      const { typo3Version } = route.request().postDataJSON();
      if (typo3Version === '15.0') await firstIsWaiting;
      await route.fulfill(json(packagesOf(typo3Version)));
    });
    await page.locator('#typo3-version').selectOption('15.0');
    await page.locator('#typo3-version').selectOption('14.3');
    await expect(page.locator('t3-package-list')).toContainText('SEO 14.3');

    const late = page.waitForResponse(/route=api\/packages$/);
    answerFirst();
    await (await late).finished();
    await page.waitForTimeout(200);

    await expect(page.locator('t3-package-list')).toContainText('SEO 14.3');
    await expect(page.locator('.version-info')).toContainText('^14.3');
  });

  test('can be loaded again after an error', async ({ page }) => {
    await openStep(page, 'packages', versions, 'light', { packages: json({ error: true, message: 'Packagist is not available' }, 400) });
    await page.locator('#typo3-version').selectOption('15.0');
    await expect(page.locator('t3-package-list')).toContainText('Packagist is not available');
    await expect(button(page, 'Continue')).toHaveAttribute('aria-disabled', 'true');

    await page.route(/route=api\/packages$/, route => route.fulfill(json(packagesOf('15.0'))));
    await button(page, 'Refresh').click();

    await expect(page.locator('t3-package-list')).toContainText('SEO 15.0');
    await expect(button(page, 'Continue')).toHaveAttribute('aria-disabled', 'false');
  });
});

test('keeps the step and the entries after a reload', async ({ page }) => {
  await openStep(page, 'admin');
  await page.locator('#username').fill('editor');
  await button(page, 'Continue').click();
  await expect(heading(page)).toHaveText('Site Configuration');
  await page.reload();

  await expect(heading(page)).toHaveText('Site Configuration');
  await expect(page.locator('.site-summary')).toContainText('editor');
});

test('links the incomplete steps in the summary', async ({ page }) => {
  await openStep(page, 'site', { admin: { username: 'admin', password: '', email: 'admin@example.com' } });
  // Playwright waits for "aria-disabled" to end
  await button(page, 'Start Installation').click({ force: true });

  const summary = page.locator('.validation-summary');
  await expect(summary.getByRole('listitem')).toHaveText(['Admin Account']);
  await summary.getByRole('link', { name: 'Admin Account' }).click();
  await expect(heading(page)).toHaveText('Admin Account');
});
