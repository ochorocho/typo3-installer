import AxeBuilder from '@axe-core/playwright';
import { expect } from '@playwright/test';
import { execSync } from 'node:child_process';

/**
 * Check if a command is available in the current environment.
 */
function isCommandAvailable(cmd) {
  try {
    execSync(`command -v ${cmd}`, { stdio: 'ignore' });
    return true;
  } catch {
    return false;
  }
}

/**
 * Shared test helpers for TYPO3 Installer E2E tests
 */

/**
 * Navigate from packages step through requirements step.
 * Clicks Continue on packages, waits for requirements check to complete.
 * @param {import('@playwright/test').Page} page
 */
export async function navigateToRequirements(page) {
  await page.waitForSelector('h2:has-text("Select Packages")');
  await page.locator('button.btn-primary:has-text("Continue")').click();
  await page.waitForSelector('h2:has-text("System Requirements")');
  await page.locator('.summary').waitFor({ state: 'visible', timeout: 65000 });
}

/**
 * Navigate from packages step through to the database step.
 * @param {import('@playwright/test').Page} page
 */
export async function navigateToDatabaseStep(page) {
  await navigateToRequirements(page);
  const continueBtn = page.locator('button.btn-primary:has-text("Continue")');
  await expect(continueBtn).toBeEnabled({ timeout: 5000 });
  await continueBtn.click();
  await page.waitForSelector('h2:has-text("Database Configuration")');
}

const STEP_IDS = ['packages', 'requirements', 'database', 'admin', 'site', 'install'];

/** Everything the wizard needs to start the installation */
const completeState = {
  typo3Version: '14.3',
  versions: [{ version: '14.3', latest: '14.3.0' }],
  packages: {
    available: {
      'typo3/theme-camino': { name: 'Camino', description: 'Default theme' },
      'typo3/cms-form': { name: 'Form', description: 'Forms for the frontend' }
    },
    required: ['typo3/cms-core'],
    selected: ['typo3/cms-core', 'typo3/cms-form'],
    validated: true
  },
  requirements: {
    checked: true,
    passed: true,
    results: [
      { title: 'PHP Version', description: 'PHP 8.3', status: 'passed' },
      { title: 'PHP Extension: apcu', description: 'Recommended', status: 'warning', packages: ['typo3/cms-core'] }
    ]
  },
  phpDetection: { checked: true, mismatch: false, availableVersions: [], selectedBinary: '/usr/bin/php' },
  database: { driver: 'pdo_sqlite', host: '', port: '', name: '', user: '', password: '', tested: true, valid: true },
  admin: { username: 'admin', password: 'SecurePass123!', email: 'admin@example.com' },
  site: { name: 'Test', baseUrl: 'https://example.com' }
};

/**
 * Open a step directly with a filled wizard and mocked API responses.
 * Nothing is installed, opening "install" shows the result at once.
 * @param {import('@playwright/test').Page} page
 * @param {string} stepId - One of STEP_IDS
 * @param {Object} [state] - Overrides parts of the filled state
 * @param {'light'|'dark'} [theme]
 * @param {Object} [responses] - Overrides API responses, by the name of the route
 */
export async function openStep(page, stepId, state = {}, theme = 'light', responses = {}) {
  const json = (data, status = 200) => ({ status, contentType: 'application/json', body: JSON.stringify(data) });
  const { requirements, phpDetection } = completeState;
  const mocks = {
    install: json({ success: true }),
    'install-stream': {
      status: 200,
      contentType: 'text/event-stream',
      body: `event: complete\ndata: ${JSON.stringify({ message: 'Done', backendUrl: '/typo3/' })}\n\n`
    },
    'delete-installer': json({ success: true }),
    'validate-requirements': json({ passed: true, requirements: requirements.results }),
    'detect-php': json({ success: true, fpmVersion: '8.3.0', cliVersion: '8.3.0', cliBinary: phpDetection.selectedBinary, mismatch: false, availableVersions: [] }),
    'database-drivers': json({ drivers: [
      { value: 'pdo_mysql', label: 'MySQL', defaultPort: 3306 },
      { value: 'pdo_sqlite', label: 'SQLite', defaultPort: null }
    ] }),
    'test-database': json({ success: true, message: 'Connection successful' }),
    ...responses
  };
  await page.route(/route=\/?api\//, route => {
    const name = new URL(route.request().url()).searchParams.get('route').replace(/^\/?api\//, '');
    return mocks[name] ? route.fulfill(mocks[name]) : route.continue();
  });
  await page.addInitScript(([stored, selectedTheme]) => {
    // Not after a reload
    if (sessionStorage.getItem('opened')) return;
    sessionStorage.setItem('opened', '1');
    sessionStorage.setItem('typo3-installer-state', stored);
    localStorage.setItem('t3-installer-theme', selectedTheme);
  }, [JSON.stringify({ ...completeState, ...state, currentStep: STEP_IDS.indexOf(stepId) }), theme]);
  await page.goto('/typo3-installer.php', { waitUntil: 'networkidle' });
}

/**
 * Fill database form with MySQL/MariaDB credentials.
 * @param {import('@playwright/test').Page} page
 * @param {Object} [options] - Optional credentials override
 * @param {string} [options.host] - Database host (default: env.DB_HOST or 'db')
 * @param {string} [options.port] - Database port (default: env DB_PORT/DATABASE_PORT or '3306')
 * @param {string} [options.name] - Database name (default: env.DB_NAME or 'db')
 * @param {string} [options.user] - Database user (default: env.DB_USER or 'db')
 * @param {string} [options.password] - Database password (default: env.DB_PASSWORD or 'db')
 */
export async function fillMySQLForm(page, options = {}) {
  const {
    host = process.env.DB_HOST || 'db',
    port = process.env.DB_PORT || process.env.DATABASE_PORT || '3306',
    name = process.env.DB_NAME || 'db',
    user = process.env.DB_USER || 'db',
    password = process.env.DB_PASSWORD || 'db'
  } = options;

  await page.locator('#driver').selectOption('pdo_mysql');
  await page.locator('#host').fill(host);
  await page.locator('#port').fill(port);
  await page.locator('#name').fill(name);
  await page.locator('#user').fill(user);
  await page.locator('#password').fill(password);
}

/**
 * Fill database form with PostgreSQL credentials.
 * @param {import('@playwright/test').Page} page
 * @param {Object} [options] - Optional credentials override
 * @param {string} [options.host] - Database host (default: env.DB_HOST or 'postgres')
 * @param {string} [options.port] - Database port (default: env DB_PORT/DATABASE_PORT or '5432')
 * @param {string} [options.name] - Database name (default: env.DB_NAME or 'db')
 * @param {string} [options.user] - Database user (default: env.DB_USER or 'db')
 * @param {string} [options.password] - Database password (default: env.DB_PASSWORD or 'db')
 */
export async function fillPostgreSQLForm(page, options = {}) {
  const {
    host = process.env.DB_HOST || 'postgres',
    port = process.env.DB_PORT || process.env.DATABASE_PORT || '5432',
    name = process.env.DB_NAME || 'db',
    user = process.env.DB_USER || 'db',
    password = process.env.DB_PASSWORD || 'db'
  } = options;

  await page.locator('#driver').selectOption('pdo_pgsql');
  await page.locator('#host').fill(host);
  await page.locator('#port').fill(port);
  await page.locator('#name').fill(name);
  await page.locator('#user').fill(user);
  await page.locator('#password').fill(password);
}

/**
 * Fill database form with SQLite configuration.
 * @param {import('@playwright/test').Page} page
 * @param {Object} [options] - Optional configuration override
 * @param {string} [options.path='/tmp/typo3-e2e-test.sqlite'] - SQLite file path
 */
export async function fillSQLiteForm(page, options = {}) {
  const { path = '/tmp/typo3-e2e-test.sqlite' } = options;

  await page.locator('#driver').selectOption('pdo_sqlite');
}

/**
 * Fill admin account form with valid test data.
 * @param {import('@playwright/test').Page} page
 * @param {Object} [options] - Optional credentials override
 * @param {string} [options.username='admin'] - Admin username
 * @param {string} [options.password='SecurePass123!'] - Admin password
 * @param {string} [options.email='admin@example.com'] - Admin email
 */
export async function fillAdminForm(page, options = {}) {
  const {
    username = 'admin',
    password = 'SecurePass123!',
    email = 'admin@example.com'
  } = options;

  await page.locator('#username').fill(username);
  await page.locator('#password').fill(password);
  await page.locator('#email').fill(email);
}

/**
 * Fill site configuration form.
 * @param {import('@playwright/test').Page} page
 * @param {Object} [options] - Optional configuration override
 * @param {string} [options.siteName='Test TYPO3 Site'] - Site name
 */
export async function fillSiteForm(page, options = {}) {
  const { siteName = 'Test TYPO3 Site' } = options;

  await page.locator('#siteName').fill(siteName);
}

/**
 * Complete installation and verify success.
 * @param {import('@playwright/test').Page} page
 */
export async function completeInstallationAndVerify(page) {
  // Click Start Installation
  await page.locator('button:has-text("Start Installation")').click();

  // Wait for installation to start
  await page.waitForSelector('h2:has-text("Installing TYPO3")');

  // Wait for installation to complete (up to 180s)
  await page.locator('.success-message h3:has-text("Installation Complete!")')
    .waitFor({ state: 'visible', timeout: 180000 });

  // Assert session storage is cleared
  const storedState = await page.evaluate(() => sessionStorage.getItem('typo3-installer-state'));
  expect(storedState).toBeNull();

  // Assert heading changed to "TYPO3 Installed"
  await expect(page.locator('h2')).toContainText('TYPO3 Installed');

  // Assert "Go to TYPO3 Backend" button
  const backendLink = page.locator('.success-buttons a.btn-success');
  await expect(backendLink).toBeVisible();
  await expect(backendLink).toContainText('Go to TYPO3 Backend');

  // Assert "Go to Frontend" button
  const frontendLink = page.locator('.success-buttons a.btn-outline');
  await expect(frontendLink).toBeVisible();
  await expect(frontendLink).toContainText('Go to Frontend');

  // Assert progress bar at 100%
  const progressFill = page.locator('.progress-fill');
  await expect(progressFill).toHaveAttribute('style', 'width: 100%');

  // Assert all 9 tasks are completed
  const completedTasks = page.locator('t3-task-list .task.completed');
  await expect(completedTasks).toHaveCount(9);
}

/**
 * Run axe accessibility scan and check for violations.
 * @param {import('@playwright/test').Page} page
 * @param {string} stepName - Name of the current step for error reporting
 */
export async function checkAccessibility(page, stepName) {
  const results = await new AxeBuilder({ page })
    .withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa', 'wcag22aa'])
    .analyze();

  const violations = results.violations;

  if (violations.length > 0) {
    const violationSummary = violations.map(v => {
      const nodes = v.nodes.map(n => n.target.join(' > ')).join('\n    - ');
      return `  ${v.id} (${v.impact}): ${v.description}\n    Affected elements:\n    - ${nodes}`;
    }).join('\n');

    console.log(`\nAccessibility violations at ${stepName}:\n${violationSummary}\n`);
  }

  expect(violations, `WCAG violations found at ${stepName}`).toHaveLength(0);

  return violations;
}

/**
 * Wait for database connection test result (success or error).
 * @param {import('@playwright/test').Page} page
 * @param {number} [timeout=15000] - Timeout in milliseconds
 * @returns {Promise<boolean>} - True if connection succeeded (empty database), false otherwise
 */
export async function waitForDatabaseTestResult(page, timeout = 15000) {
  const result = page.locator('.alert-success, t3-section-error');
  await result.first().waitFor({ state: 'visible', timeout });

  const successAlert = page.locator('.alert-success');
  return await successAlert.isVisible();
}

/**
 * Verify TYPO3 Backend is accessible and login works.
 * @param {import('@playwright/test').Page} page
 * @param {Object} [options] - Optional credentials override
 * @param {string} [options.username='admin'] - Admin username
 * @param {string} [options.password='SecurePass123!'] - Admin password
 */
export async function verifyTYPO3Backend(page, options = {}) {
  const {
    username = 'admin',
    password = 'SecurePass123!'
  } = options;

  // Get the backend URL from the success button
  const backendLink = page.locator('.success-buttons a.btn-success');
  const backendUrl = await backendLink.getAttribute('href');

  // First load after fresh installation triggers TYPO3 cache compilation;
  // reload once to get a stable, fully cached backend.
  await page.goto(backendUrl, { waitUntil: 'networkidle' });
  await page.waitForLoadState('networkidle');
  await page.reload({ waitUntil: 'networkidle' });

  // Attempt login with retries — fresh TYPO3 installs may reject the first
  // login while caches are still compiling or sessions are not yet stable.
  const maxLoginAttempts = 3;
  for (let attempt = 1; attempt <= maxLoginAttempts; attempt++) {
    const loginButton = page.getByRole('button', { name: 'Login' });
    await loginButton.waitFor({ state: 'visible', timeout: 60000 });

    // Use fill() for the standard TYPO3 login form — it's atomic and clears
    // the field first, avoiding issues with pressSequentially on retries.
    const usernameField = page.getByRole('textbox', { name: 'Username' });
    const passwordField = page.getByRole('textbox', { name: 'Password' });
    await usernameField.fill(username);
    await passwordField.fill(password);

    // Click login and wait for either navigation to /main or staying on /login
    await loginButton.click();
    try {
      await page.waitForURL('**/main**', { timeout: 15000 });
      // Login succeeded
      break;
    } catch {
      // Login failed — check if we're on the last attempt
      if (attempt === maxLoginAttempts) {
        throw new Error(`TYPO3 login failed after ${maxLoginAttempts} attempts`);
      }
      console.log(`Login attempt ${attempt}/${maxLoginAttempts} failed, retrying...`);
      await page.waitForTimeout(3000);
    }
  }

  await page.waitForLoadState('networkidle');

  // Verify successful login - TYPO3 backend shows module menu
  await page.getByRole('navigation', { name: 'Module Menu' })
    .waitFor({ state: 'visible', timeout: 60000 });
}

/**
 * Reset MySQL/MariaDB database for testing.
 * Drops and recreates the database.
 * Uses environment variables: DB_HOST, DB_USER, DB_PASSWORD, DB_NAME
 */
export function resetMySQLDatabase() {
  if (!isCommandAvailable('mysql')) {
    console.log('mysql not available — skipping reset (handled by ddev typo3:reset)');
    return;
  }
  const host = process.env.DB_HOST || 'db';
  const user = process.env.DB_USER || 'db';
  const password = process.env.DB_PASSWORD || 'db';
  const name = process.env.DB_NAME || 'db';
  console.log(`Resetting MySQL database at ${host}...`);
  execSync(`mysql -u${user} -h ${host} -p${password} -e "DROP DATABASE IF EXISTS ${name}; CREATE DATABASE ${name};"`, {
    stdio: 'inherit'
  });
}

/**
 * Reset PostgreSQL database for testing.
 * Drops and recreates the database.
 * Uses environment variables: DB_HOST, DB_USER, DB_PASSWORD, DB_NAME
 */
export function resetPostgreSQLDatabase() {
  if (!isCommandAvailable('psql')) {
    console.log('psql not available — skipping reset (handled by ddev typo3:reset)');
    return;
  }
  const host = process.env.DB_HOST || 'postgres';
  const user = process.env.DB_USER || 'db';
  const password = process.env.DB_PASSWORD || 'db';
  const name = process.env.DB_NAME || 'db';
  console.log(`Resetting PostgreSQL database at ${host}...`);
  execSync(`PGPASSWORD=${password} psql -h ${host} -U ${user} -d postgres -c "DROP DATABASE IF EXISTS ${name};" -c "CREATE DATABASE ${name};"`, {
    stdio: 'inherit'
  });
}

/**
 * Reset SQLite database for testing.
 * Removes all SQLite files from the var/sqlite directory.
 * Uses environment variable: INSTALL_DIR
 */
export function resetSQLiteDatabase() {
  if (process.env.REMOTE_TEST) return;
  const installDir = process.env.INSTALL_DIR || '/var/www/html/test-installer-root';
  console.log('Resetting SQLite database...');
  try {
    execSync(`rm -f "${installDir}/var/sqlite"/*.sqlite`, {
      stdio: 'inherit'
    });
  } catch {
    // Ignore errors if directory or files don't exist
  }
}

/**
 * Reset TYPO3 installation files (shared across all DB types).
 * Removes config, var, vendor, and other generated files.
 * Uses environment variable: INSTALL_DIR
 */
export function resetTYPO3Installation() {
  if (process.env.REMOTE_TEST) return;
  const installDir = process.env.INSTALL_DIR || '/var/www/html/test-installer-root';
  console.log('Resetting TYPO3 installation files...');
  const commands = [
    `rm -Rf "${installDir}/config"`,
    `rm -Rf "${installDir}/var"`,
    `rm -Rf "${installDir}/vendor"`,
    `rm -Rf "${installDir}/composer"*`,
    `rm -Rf "${installDir}/public/_assets"`,
    `rm -Rf "${installDir}/public/fileadmin"`,
    `rm -Rf "${installDir}/public/typo3temp"`,
    `rm -Rf "${installDir}/public/index.php"`,
  ];
  commands.forEach(cmd => {
    try {
      execSync(cmd, { stdio: 'inherit' });
    } catch {
      // Ignore errors if files don't exist
    }
  });
}
