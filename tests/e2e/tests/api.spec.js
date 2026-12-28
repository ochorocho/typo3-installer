import { readFileSync, unlinkSync, writeFileSync } from 'node:fs';
import { test, expect } from '@playwright/test';
import { resetMySQLDatabase, resetTYPO3Installation } from './helpers.js';

const DB_PORT = parseInt(process.env.DB_PORT || process.env.DATABASE_PORT || '3306', 10);

// Reset TYPO3 test environment before running API tests
test.beforeAll(async () => {
  console.log('Running TYPO3 reset before API tests...');
  resetMySQLDatabase();
  resetTYPO3Installation();
});

/**
 * API Tests for TYPO3 Installer Backend
 *
 * These tests verify that all API endpoints work correctly,
 * return proper response structures, and handle errors appropriately.
 */

test.describe('API: Requirements Check', () => {
  test('POST /api/check-requirements - should return requirements list', async ({ request }) => {
    const response = await request.post('/typo3-installer.php?route=api/check-requirements');

    expect(response.ok()).toBeTruthy();
    expect(response.status()).toBe(200);

    const data = await response.json();
    expect(data.success).toBe(true);
    expect(data.requirements).toBeInstanceOf(Array);
    expect(data.requirements.length).toBeGreaterThan(0);
  });

  test('should return proper requirement structure', async ({ request }) => {
    const response = await request.post('/typo3-installer.php?route=api/check-requirements');
    const data = await response.json();

    // Check first requirement has all required fields
    const requirement = data.requirements[0];
    expect(requirement).toHaveProperty('title');
    expect(requirement).toHaveProperty('description');
    expect(requirement).toHaveProperty('status');
    expect(['passed', 'failed', 'warning']).toContain(requirement.status);
  });

  test('should check PHP version requirement', async ({ request }) => {
    const response = await request.post('/typo3-installer.php?route=api/check-requirements');
    const data = await response.json();

    const phpCheck = data.requirements.find(r => r.title === 'PHP Version');
    expect(phpCheck).toBeDefined();
    expect(phpCheck.description).toContain('8.2');
    expect(phpCheck.status).toBe('passed'); // Should pass in DDEV environment
  });

  test('should check required PHP extensions', async ({ request }) => {
    const response = await request.post('/typo3-installer.php?route=api/check-requirements');
    const data = await response.json();

    const requiredExtensions = ['pdo', 'json', 'mbstring', 'openssl'];

    for (const ext of requiredExtensions) {
      const extCheck = data.requirements.find(r =>
        r.title.includes(`Extension: ${ext}`)
      );
      expect(extCheck).toBeDefined();
      // Extension can be marked as required or recommended, verify it has valid status
      expect(extCheck.status).toMatch(/passed|warning/);
    }
  });

  test('should check file permissions', async ({ request }) => {
    const response = await request.post('/typo3-installer.php?route=api/check-requirements');
    const data = await response.json();

    const permCheck = data.requirements.find(r => r.title === 'File Permissions');
    expect(permCheck).toBeDefined();
    expect(permCheck.description).toContain('writable');
    expect(permCheck.status).toBe('passed');
  });

  test('should check memory limit', async ({ request }) => {
    const response = await request.post('/typo3-installer.php?route=api/check-requirements');
    const data = await response.json();

    const memCheck = data.requirements.find(r => r.title === 'Memory Limit');
    expect(memCheck).toBeDefined();
    expect(memCheck.description).toContain('256M');
  });
});

test.describe('API: Database Connection Test', () => {
  test('POST /api/test-database - should validate database config with DDEV credentials', async ({ request }) => {
    const response = await request.post('/typo3-installer.php?route=api/test-database', {
      data: {
        driver: 'pdo_mysql',
        host: 'db',
        port: DB_PORT,
        name: 'db',
        user: 'db',
        password: 'db'
      }
    });

    expect(response.ok()).toBeTruthy();
    expect(response.status()).toBe(200);

    const data = await response.json();
    expect(data.success).toBe(true);
    expect(data.message).toContain('successful');
  });

  test('connects with mysqli', async ({ request }) => {
    const response = await request.post('/typo3-installer.php?route=api/test-database', {
      data: { driver: 'mysqli', host: 'db', port: DB_PORT, name: 'db', user: 'db', password: 'db' }
    });

    expect(await response.json()).toMatchObject({ success: true });
  });

  test('should return error for invalid database host', async ({ request }) => {
    const response = await request.post('/typo3-installer.php?route=api/test-database', {
      data: {
        driver: 'pdo_mysql',
        host: 'invalid-host-that-does-not-exist',
        port: 3306,
        name: 'db',
        user: 'db',
        password: 'db'
      }
    });

    expect(response.status()).toBe(400);
    const data = await response.json();
    expect(data.error).toBe(true);
    expect(data.message).toBeDefined();
  });

  test('should return error for invalid credentials', async ({ request }) => {
    const response = await request.post('/typo3-installer.php?route=api/test-database', {
      data: {
        driver: 'pdo_mysql',
        host: 'db',
        port: DB_PORT,
        name: 'db',
        user: 'invalid_user',
        password: 'invalid_password'
      }
    });

    expect(response.status()).toBe(400);
    const data = await response.json();
    expect(data.error).toBe(true);
    expect(data.message).toMatch(/access denied|authentication failed/i);
  });

  test('should return error for invalid database name', async ({ request }) => {
    const response = await request.post('/typo3-installer.php?route=api/test-database', {
      data: {
        driver: 'pdo_mysql',
        host: 'db',
        port: DB_PORT,
        name: 'nonexistent_database_12345',
        user: 'db',
        password: 'db'
      }
    });

    expect(response.status()).toBe(400);
    const data = await response.json();
    expect(data.error).toBe(true);
  });

  test('should return 400 for missing request data', async ({ request }) => {
    const response = await request.post('/typo3-installer.php?route=api/test-database', {
      data: null
    });

    expect(response.status()).toBe(400);
    const data = await response.json();
    expect(data.error).toBe(true);
    expect(data.message).toContain('Invalid request data');
  });

  test('should handle empty request body', async ({ request }) => {
    const response = await request.post('/typo3-installer.php?route=api/test-database', {
      data: {}
    });

    expect(response.status()).toBe(400);
  });

  test('should support default port parameter', async ({ request }) => {
    const response = await request.post('/typo3-installer.php?route=api/test-database', {
      data: {
        driver: 'pdo_mysql',
        host: 'db',
        // port omitted, should default to 3306
        name: 'db',
        user: 'db',
        password: 'db'
      }
    });

    // Should succeed even without explicit port
    expect(response.ok()).toBeTruthy();
  });

  test('should validate SQLite connection with file path', async ({ request }) => {
    const response = await request.post('/typo3-installer.php?route=api/test-database', {
      data: {
        driver: 'pdo_sqlite',
        host: '',
        port: 0,
        name: '/tmp/typo3-test.sqlite',
        user: '',
        password: ''
      }
    });

    expect(response.ok()).toBeTruthy();
    expect(response.status()).toBe(200);

    const data = await response.json();
    expect(data.success).toBe(true);
    expect(data.message).toContain('successful');
  });

});

test.describe('API: Installation', () => {
  // The package doesn't exist, so Composer stops the installation early
  const config = {
    packages: ['typo3/cms-does-not-exist'],
    typo3Version: '14.2',
    database: { driver: 'pdo_mysql', host: 'db', port: DB_PORT, name: 'test_install', user: 'db', password: 'db' },
    admin: { username: 'admin', password: 'Test1234!', email: 'admin@test.local' },
    site: { name: 'Test Site', baseUrl: 'https://test.local' }
  };

  test('POST /api/install - should start once and report the error', async ({ request }) => {
    const response = await request.post('/typo3-installer.php?route=api/install', { data: config });

    expect(response.status()).toBe(200);
    const data = await response.json();
    expect(data.success).toBe(true);
    expect(data.message).toContain('started');

    // A second installation would remove the files of the first one
    const second = await request.post('/typo3-installer.php?route=api/install', { data: config });
    expect(second.status()).toBe(409);
    expect((await second.json()).message).toContain('already running');

    await expect.poll(async () => {
      const status = await (await request.get('/typo3-installer.php?route=api/status')).json();
      return status.error !== null && status.running === false;
    }, { timeout: 45000 }).toBe(true);
  });

  test('should return 400 for null request data', async ({ request }) => {
    const response = await request.post('/typo3-installer.php?route=api/install', {
      data: null
    });

    expect(response.status()).toBe(400);
    const data = await response.json();
    expect(data.error).toBe(true);
    expect(data.message).toContain('Invalid request data');
  });

  test('should return 400 if no packages are selected', async ({ request }) => {
    const response = await request.post('/typo3-installer.php?route=api/install', { data: {} });

    expect(response.status()).toBe(400);
    expect((await response.json()).message).toContain('No packages selected');
  });

  test('should reject GET, because browsers send it without an origin', async ({ request }) => {
    const response = await request.get('/typo3-installer.php?route=api/install');

    expect(response.status()).toBe(405);
  });
});

test('POST /api/delete-installer - should reject GET', async ({ request }) => {
  const response = await request.get('/typo3-installer.php?route=api/delete-installer');

  expect(response.status()).toBe(405);
});

test.describe('API: Installation Status', () => {
  test('GET /api/status - should return status object', async ({ request }) => {
    const response = await request.get('/typo3-installer.php?route=api/status');

    expect(response.ok()).toBeTruthy();
    expect(response.status()).toBe(200);

    const data = await response.json();
    expect(data).toHaveProperty('progress');
    expect(data).toHaveProperty('currentTask');
    expect(data).toHaveProperty('completed');
    expect(data).toHaveProperty('error');
  });

  test('should return initial status before installation starts', async ({ request }) => {
    const response = await request.get('/typo3-installer.php?route=api/status');
    const data = await response.json();

    expect(data.progress).toBeGreaterThanOrEqual(0);
    expect(data.progress).toBeLessThanOrEqual(100);
    expect(typeof data.currentTask).toBe('string');
    expect(typeof data.completed).toBe('boolean');
  });

  test('should have error property in response', async ({ request }) => {
    const response = await request.get('/typo3-installer.php?route=api/status');
    const data = await response.json();

    // Error property should exist (can be null or undefined when no errors)
    expect(data).toHaveProperty('error');
  });

  test('progress should be a valid percentage', async ({ request }) => {
    const response = await request.get('/typo3-installer.php?route=api/status');
    const data = await response.json();

    expect(typeof data.progress).toBe('number');
    expect(data.progress).toBeGreaterThanOrEqual(0);
    expect(data.progress).toBeLessThanOrEqual(100);
  });
});

test('GET /api/phpinfo - contains no data of the request', async ({ request }) => {
  const response = await request.get('/typo3-installer.php?route=api/phpinfo', {
    headers: { Cookie: 'session=secret-cookie', Authorization: 'Bearer secret-token' }
  });
  const html = await response.text();

  expect(html).toContain('memory_limit');
  expect(html).not.toContain('secret-');
});

test.describe('API: Error Handling', () => {
  test('should return 404 for unknown endpoints', async ({ request }) => {
    const response = await request.post('/typo3-installer.php?route=api/unknown-endpoint-xyz');

    expect(response.status()).toBe(404);

    const data = await response.json();
    expect(data.error).toBeDefined();
  });

  test('should return 404 for invalid API paths', async ({ request }) => {
    const response = await request.get('/typo3-installer.php?route=api/does-not-exist');

    expect(response.status()).toBe(404);
  });

  for (const endpoint of ['validate-requirements', 'test-database', 'validate-php-binary']) {
    test(`${endpoint} should reject GET`, async ({ request }) => {
      expect((await request.get(`/typo3-installer.php?route=api/${endpoint}`)).status()).toBe(405);
    });
  }
});

test('the page only loads its own content', async ({ request }) => {
  const headers = (await request.get('/typo3-installer.php')).headers();

  expect(headers['content-security-policy']).toContain("default-src 'none'");
  expect(headers['content-security-policy']).toContain("connect-src 'self'");
  expect(headers['x-frame-options']).toBe('DENY');
  expect(headers['cache-control']).toContain('no-store');
});

test.describe('Damaged installer file', () => {
  const directory = `${process.env.INSTALL_DIR || '/var/www/html/test-installer-root'}/public`;

  for (const [name, title, damage] of [
    ['truncated', 'Incomplete File', content => content.subarray(0, content.length - 1000)],
    // Like an upload in text mode
    ['changed', 'File Integrity Error', content => {
      content[content.length - 5000] ^= 1;
      return content;
    }]
  ]) {
    test(`explains that the file is ${name}`, async ({ request }) => {
      const file = `${directory}/installer-${name}.php`;
      writeFileSync(file, damage(readFileSync(`${directory}/typo3-installer.php`)));
      try {
        // DDEV may sync files between the containers with a delay
        await expect.poll(async () => (await request.get(`/installer-${name}.php`)).status()).toBe(500);
        expect(await (await request.get(`/installer-${name}.php`)).text()).toContain(title);
      } finally {
        unlinkSync(file);
      }
    });
  }
});

test.describe('API: Response Headers', () => {
  test('should return JSON content type', async ({ request }) => {
    const response = await request.post('/typo3-installer.php?route=api/check-requirements');

    const contentType = response.headers()['content-type'];
    expect(contentType).toContain('application/json');
  });

  test('all endpoints should return JSON', async ({ request }) => {
    const endpoints = [
      { method: 'POST', path: '/typo3-installer.php?route=api/check-requirements' },
      { method: 'POST', path: '/typo3-installer.php?route=api/test-database', data: { driver: 'pdo_mysql', host: 'db', name: 'db', user: 'db', password: 'db' } },
      { method: 'GET', path: '/typo3-installer.php?route=api/status' }
    ];

    for (const endpoint of endpoints) {
      let response;
      if (endpoint.method === 'POST') {
        response = await request.post(endpoint.path, { data: endpoint.data || {} });
      } else {
        response = await request.get(endpoint.path);
      }

      const contentType = response.headers()['content-type'];
      expect(contentType).toContain('application/json');
    }
  });
});

test.describe('API: Integration Tests', () => {
  test('full workflow - requirements → database test → status check', async ({ request }) => {
    // Step 1: Check requirements
    const reqResponse = await request.post('/typo3-installer.php?route=api/check-requirements');
    expect(reqResponse.ok()).toBeTruthy();

    const reqData = await reqResponse.json();
    expect(reqData.success).toBe(true);

    // Step 2: Test database connection
    const dbResponse = await request.post('/typo3-installer.php?route=api/test-database', {
      data: {
        driver: 'pdo_mysql',
        host: 'db',
        port: DB_PORT,
        name: 'db',
        user: 'db',
        password: 'db'
      }
    });
    expect(dbResponse.ok()).toBeTruthy();

    // Step 3: Check installation status
    const statusResponse = await request.get('/typo3-installer.php?route=api/status');
    expect(statusResponse.ok()).toBeTruthy();

    const statusData = await statusResponse.json();
    expect(statusData).toHaveProperty('progress');
  });
});
