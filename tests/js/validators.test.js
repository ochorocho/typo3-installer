import assert from 'node:assert/strict';
import { test } from 'node:test';
import {
  getPasswordError, getPasswordStrength, isValidAdmin, isValidEmail, isValidPassword, isValidSite, isValidUrl
} from '../../Assets/utils/validators.js';
import { canStartInstallation, getIncompleteStepDetails, validateInstallationConfig } from '../../Assets/utils/step-validators.js';

const complete = () => ({
  packages: { selected: ['typo3/cms-core'] },
  requirements: { passed: true },
  database: { driver: 'pdo_mysql', host: 'db', name: 'typo3', user: 'db', tested: true, valid: true },
  admin: { username: 'admin', password: 'Password.1', email: 'admin@example.com' },
  site: { name: 'Site', baseUrl: 'https://example.com' }
});

test('a password needs everything that TYPO3 requires', () => {
  for (const password of [undefined, '', 'Pass.1', 'password.1', 'PASSWORD.1', 'Password.', 'Password1']) {
    assert.equal(isValidPassword(password), false, password);
    assert.notEqual(getPasswordError(password), null, password);
  }
  assert.equal(isValidPassword('Password.1'), true);
  assert.equal(isValidPassword('Passwörd1'), true);
});

test('the password strength grows with length and variety', () => {
  assert.deepEqual(
    ['', 'abc', 'Password1', 'Password.1', 'Long.Password.1'].map(password => getPasswordStrength(password).level),
    ['weak', 'weak', 'medium', 'strong', 'strong']
  );
});

test('email addresses', () => {
  for (const email of ['', 'admin', 'admin@example', 'ad min@example.com', 'a@b@example.com']) {
    assert.equal(isValidEmail(email), false, email);
  }
  assert.equal(isValidEmail('admin+typo3@example.com'), true);
});

test('only http and https URLs', () => {
  for (const url of ['', 'example.com', 'http:example.com', 'https://', 'ftp://example.com', 'javascript:alert(1)']) {
    assert.equal(isValidUrl(url), false, url);
  }
  for (const url of ['https://example.com', 'http://localhost:8080/new', 'HTTPS://example.com']) {
    assert.equal(isValidUrl(url), true, url);
  }
});

test('admin and site need all fields', () => {
  assert.ok(!isValidAdmin(undefined));
  assert.ok(!isValidAdmin({ ...complete().admin, username: 'ab' }));
  assert.ok(!isValidSite({ name: '  ', baseUrl: 'https://example.com' }));
  assert.ok(isValidAdmin(complete().admin) && isValidSite(complete().site));
});

test('the installation starts only if all steps are complete', () => {
  assert.equal(canStartInstallation(complete()), true);
  assert.equal(canStartInstallation({}), false);

  // A connection that was not tested again after a change
  const state = { ...complete(), database: { ...complete().database, tested: false }, requirements: { passed: false } };
  assert.equal(canStartInstallation(state), false);
  assert.deepEqual(getIncompleteStepDetails(state).map(step => step.id), ['requirements', 'database']);
});

test('names the missing fields', () => {
  assert.deepEqual(validateInstallationConfig(complete()), { valid: true, missingFields: [] });
  assert.deepEqual(
    validateInstallationConfig({ ...complete(), database: { driver: 'pdo_mysql', name: 'typo3' } }).missingFields,
    ['Database host', 'Database user']
  );
  assert.equal(validateInstallationConfig({ ...complete(), database: { driver: 'pdo_sqlite' } }).valid, true);
});
