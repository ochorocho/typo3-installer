import { test, expect } from '@playwright/test';

/**
 * How the client handles the installation stream, with mocked API responses.
 */
const sse = (event, data) => `event: ${event}\ndata: ${JSON.stringify(data)}\n\n`;

async function openWithClient(page, routes) {
  await page.route(/route=api\/(install|install-stream|status)$/, route => {
    const name = route.request().url().split('route=api/')[1];
    return route.fulfill(routes[name]);
  });
  await page.goto('/typo3-installer.php');
  await page.waitForSelector('h2:has-text("Select Packages")');
}

/** Runs the real progress step, which starts the installation when it is added to the page */
async function startInstallation(page) {
  await page.evaluate(() => {
    const step = document.createElement('step-progress');
    step.state = {
      typo3Version: '14.3',
      packages: { selected: ['typo3/cms-core'] },
      requirements: { checked: true, passed: true },
      phpDetection: { checked: true, mismatch: false },
      database: { driver: 'pdo_sqlite', tested: true, valid: true },
      admin: { username: 'admin', password: 'SecurePass123!', email: 'admin@example.com' },
      site: { name: 'Test', baseUrl: 'https://example.com' },
      installation: {}
    };
    step.addEventListener('state-update', event => {
      step.state = { ...step.state, ...event.detail };
    });
    document.body.replaceChildren(step);
  });
}

const json = (data, status = 200) => ({ status, contentType: 'application/json', body: JSON.stringify(data) });

test('shows why the installation was not started', async ({ page }) => {
  await openWithClient(page, {
    install: json({ error: true, message: 'TYPO3 is already installed' }, 409),
    // Left over from an earlier installation, must not be shown as success
    status: json({ progress: 100, step: 'finalize', completed: true, error: null })
  });
  await startInstallation(page);

  await expect(page.locator('t3-section-error')).toContainText('TYPO3 is already installed');
});

test('continues with polling if the stream ends early', async ({ page }) => {
  await openWithClient(page, {
    install: json({ success: true }),
    'install-stream': {
      status: 200,
      contentType: 'text/event-stream',
      body: sse('start', { message: 'Starting' }) + sse('progress', { progress: 20, step: 'composer', task: 'Composer' })
    },
    status: json({ progress: 100, step: 'finalize', currentTask: 'Done', completed: true, error: null, backendUrl: '/typo3/' })
  });
  await startInstallation(page);

  await expect(page.locator('.success-message')).toBeVisible();
  await expect(page.locator('t3-task-list .task.completed')).toHaveCount(9);
});

test('follows an installation that is already running', async ({ page }) => {
  await openWithClient(page, {
    install: json({ error: true, message: 'An installation is already running' }, 409),
    'install-stream': {
      status: 200,
      contentType: 'text/event-stream',
      body: sse('start', { message: 'Starting' }) + sse('complete', { message: 'Done', backendUrl: '/typo3/' })
    },
    status: json({ progress: 20, step: 'composer', running: true, completed: false, error: null })
  });
  await startInstallation(page);

  await expect(page.locator('.success-message')).toBeVisible();
});

test.describe('Delete the installer', () => {
  test.beforeEach(async ({ page }) => {
    await openWithClient(page, {
      install: json({ success: true }),
      'install-stream': {
        status: 200,
        contentType: 'text/event-stream',
        body: sse('complete', { message: 'Done', backendUrl: '/typo3/' })
      }
    });
    await startInstallation(page);
  });

  test('confirms that it was deleted', async ({ page }) => {
    await page.route(/route=api\/delete-installer$/, route => route.fulfill(json({ success: true })));
    await page.getByRole('button', { name: 'Delete Installer' }).click();

    await expect(page.locator('.installer-cleanup')).toContainText('The installer was deleted');
    await expect(page.getByRole('button', { name: 'Delete Installer' })).toHaveCount(0);
  });

  test('shows the reason if it could not be deleted', async ({ page }) => {
    await page.route(/route=api\/delete-installer$/, route =>
      route.fulfill(json({ error: true, message: 'Could not delete /www/typo3-installer.php' }, 500)));
    await page.getByRole('button', { name: 'Delete Installer' }).click();

    await expect(page.locator('.installer-cleanup')).toContainText('Could not delete /www/typo3-installer.php');
    await expect(page.getByRole('button', { name: 'Delete Installer' })).toBeEnabled();
  });
});
