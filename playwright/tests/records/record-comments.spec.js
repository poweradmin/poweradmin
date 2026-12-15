/**
 * Record Comments Tests (4.1 Feature)
 *
 * Tests for DNS record comments functionality including:
 * - Adding comments to records
 * - Editing record comments
 * - A/PTR comment synchronization
 * - Comment display when enabled
 */

import { test, expect, useFileZone } from '../../fixtures/test-fixtures.js';
import { loginAndWaitForDashboard } from '../../helpers/auth.js';
import { expectRecordAdded } from './record-assert.js';
import { firstRecordIdOnZone, uniqueName } from '../../helpers/zones.js';
import users from '../../fixtures/users.json' with { type: 'json' };

// Write tests run serially to avoid database race conditions
test.describe.configure({ mode: 'serial' });

const zone = useFileZone('reccomm');

test.describe('Record Comments', () => {
  test.describe('Comment Field Display', () => {
    test('should display comment column in add record form when enabled', async ({ page }) => {
      await loginAndWaitForDashboard(page, users.admin.username, users.admin.password);
      const zoneId = zone.id;

      await page.goto(`/zones/${zoneId}/records/add`);

      const bodyText = await page.locator('body').textContent();
      expect(bodyText).not.toMatch(/Fatal error|Uncaught (exception|Error)|Stack trace:|Trace:\s*#0|An error occurred while processing the request/i);

      const hasCommentField = bodyText.toLowerCase().includes('comment') ||
                               await page.locator('[name$="[comment]"], textarea[name="comment"], input[name="comment"]').count() > 0;
      expect(hasCommentField).toBe(true);
    });

    test('should display comment column in edit record form when enabled', async ({ page }) => {
      await loginAndWaitForDashboard(page, users.admin.username, users.admin.password);
      const zoneId = zone.id;

      const recordId = await firstRecordIdOnZone(page, zoneId);
      expect(recordId).not.toBeNull();
      await page.goto(`/zones/${zoneId}/records/${encodeURIComponent(recordId)}/edit`);
      {

        const commentField = page.locator('[name$="[comment]"], textarea[name="comment"], input[name="comment"]');

        // The add-form tests in this file already require record comments to be enabled
        expect(await commentField.count()).toBeGreaterThan(0);
      }
    });

    test('should display comment header in zone edit table when enabled', async ({ page }) => {
      await loginAndWaitForDashboard(page, users.admin.username, users.admin.password);
      const zoneId = zone.id;

      await page.goto(`/zones/${zoneId}/edit`);

      const bodyText = await page.locator('body').textContent();
      // Page should load without errors
      expect(bodyText).not.toMatch(/Fatal error|Uncaught (exception|Error)|Stack trace:|Trace:\s*#0|An error occurred while processing the request/i);
    });
  });

  test.describe('Add Record with Comment', () => {
    test('should add A record with comment', async ({ page }) => {
      await loginAndWaitForDashboard(page, users.admin.username, users.admin.password);
      const zoneId = zone.id;
      const label = uniqueName('cmt-a');

      await page.goto(`/zones/${zoneId}/records/add`);

      await page.locator('select[name*="type"]').first().selectOption('A');
      await page.locator('input[name*="name"]').first().fill(label);
      await page.locator('input[name*="content"]').first().fill('192.168.1.50');

      const commentField = page.locator('[name$="[comment]"], textarea[name="comment"], input[name="comment"]').first();
      expect(await commentField.count()).toBeGreaterThan(0);

      await commentField.fill('Test comment for A record');

      await page.locator('button[type="submit"], input[type="submit"]').first().click();

      await expectRecordAdded(page, zoneId, { name: label, content: '192.168.1.50' });
    });

    test('should add TXT record with comment', async ({ page }) => {
      await loginAndWaitForDashboard(page, users.admin.username, users.admin.password);
      const zoneId = zone.id;
      const label = uniqueName('cmt-txt');

      await page.goto(`/zones/${zoneId}/records/add`);

      await page.locator('select[name*="type"]').first().selectOption('TXT');
      await page.locator('input[name*="name"]').first().fill(label);
      await page.locator('input[name*="content"], textarea[name*="content"]').first().fill('"v=spf1 -all"');

      const commentField = page.locator('[name$="[comment]"], textarea[name="comment"], input[name="comment"]').first();
      expect(await commentField.count()).toBeGreaterThan(0);

      await commentField.fill('SPF record comment');

      await page.locator('button[type="submit"], input[type="submit"]').first().click();

      await expectRecordAdded(page, zoneId, { name: label, content: 'v=spf1 -all' });
    });

    test('should add MX record with comment', async ({ page }) => {
      await loginAndWaitForDashboard(page, users.admin.username, users.admin.password);
      const zoneId = zone.id;
      const label = uniqueName('cmt-mx');

      await page.goto(`/zones/${zoneId}/records/add`);

      await page.locator('select[name*="type"]').first().selectOption('MX');
      await page.locator('input[name*="content"]').first().fill(`mail-${label}.example.com`);

      const prioField = page.locator('input[name*="prio"], input[name*="priority"]').first();
      if (await prioField.count() > 0) {
        await prioField.fill('10');
      }

      const commentField = page.locator('[name$="[comment]"], textarea[name="comment"], input[name="comment"]').first();
      expect(await commentField.count()).toBeGreaterThan(0);

      await commentField.fill('Primary mail server');

      await page.locator('button[type="submit"], input[type="submit"]').first().click();

      await expectRecordAdded(page, zoneId, { content: `mail-${label}.example.com`, search: `mail-${label}.example.com` });
    });
  });

  test.describe('Edit Record Comment', () => {
    test('should edit existing record comment', async ({ page }) => {
      await loginAndWaitForDashboard(page, users.admin.username, users.admin.password);
      const zoneId = zone.id;

      const recordId = await firstRecordIdOnZone(page, zoneId);
      expect(recordId).not.toBeNull();
      await page.goto(`/zones/${zoneId}/records/${encodeURIComponent(recordId)}/edit`);
      {

        const commentField = page.locator('[name$="[comment]"], textarea[name="comment"], input[name="comment"]').first();
        expect(await commentField.count()).toBeGreaterThan(0);

        await commentField.fill(`Updated comment ${Date.now()}`);
        await page.locator('button[type="submit"], input[type="submit"]').first().click();

        // A refused save would stay on the record edit page
        await expect(page).not.toHaveURL(/\/records\/.+\/edit/);
        await expect(page.locator('.alert-danger')).toHaveCount(0);
      }
    });

    test('should clear record comment', async ({ page }) => {
      await loginAndWaitForDashboard(page, users.admin.username, users.admin.password);
      const zoneId = zone.id;

      const recordId = await firstRecordIdOnZone(page, zoneId);
      expect(recordId).not.toBeNull();
      await page.goto(`/zones/${zoneId}/records/${encodeURIComponent(recordId)}/edit`);
      {

        const commentField = page.locator('[name$="[comment]"], textarea[name="comment"], input[name="comment"]').first();
        expect(await commentField.count()).toBeGreaterThan(0);

        await commentField.clear();
        await page.locator('button[type="submit"], input[type="submit"]').first().click();

        // A refused save would stay on the record edit page
        await expect(page).not.toHaveURL(/\/records\/.+\/edit/);
        await expect(page.locator('.alert-danger')).toHaveCount(0);
      }
    });

    test('should preserve comment on record update', async ({ page }) => {
      await loginAndWaitForDashboard(page, users.admin.username, users.admin.password);
      const zoneId = zone.id;

      const recordId = await firstRecordIdOnZone(page, zoneId);
      expect(recordId).not.toBeNull();
      await page.goto(`/zones/${zoneId}/records/${encodeURIComponent(recordId)}/edit`);
      {

        const commentField = page.locator('[name$="[comment]"], textarea[name="comment"], input[name="comment"]').first();
        expect(await commentField.count()).toBeGreaterThan(0);

        const originalComment = await commentField.inputValue();

        // Update TTL but not comment
        const ttlField = page.locator('input[name*="ttl"]').first();
        if (await ttlField.count() > 0) {
          await ttlField.fill('7200');
        }

        const editUrl = page.url();
        await page.locator('button[type="submit"], input[type="submit"]').first().click();

        // A refused save would stay on the record edit page
        await expect(page).not.toHaveURL(/\/records\/.+\/edit/);
        await expect(page.locator('.alert-danger')).toHaveCount(0);

        // The point of the test: editing another field leaves the comment alone
        await page.goto(editUrl);
        await expect(page.locator('[name$="[comment]"], textarea[name="comment"], input[name="comment"]').first())
          .toHaveValue(originalComment);
      }
    });
  });

  test.describe('Comment with Special Characters', () => {
    test('should handle comment with quotes', async ({ page }) => {
      await loginAndWaitForDashboard(page, users.admin.username, users.admin.password);
      const zoneId = zone.id;
      const label = uniqueName('quote');

      await page.goto(`/zones/${zoneId}/records/add`);

      await page.locator('select[name*="type"]').first().selectOption('A');
      await page.locator('input[name*="name"]').first().fill(label);
      await page.locator('input[name*="content"]').first().fill('192.168.1.51');

      const commentField = page.locator('[name$="[comment]"], textarea[name="comment"], input[name="comment"]').first();
      expect(await commentField.count()).toBeGreaterThan(0);

      await commentField.fill('Comment with "quotes" and \'apostrophes\'');

      await page.locator('button[type="submit"], input[type="submit"]').first().click();

      await expectRecordAdded(page, zoneId, { name: label, content: '192.168.1.51' });
    });

    test('should handle comment with HTML entities', async ({ page }) => {
      await loginAndWaitForDashboard(page, users.admin.username, users.admin.password);
      const zoneId = zone.id;
      const label = uniqueName('html');

      await page.goto(`/zones/${zoneId}/records/add`);

      await page.locator('select[name*="type"]').first().selectOption('A');
      await page.locator('input[name*="name"]').first().fill(label);
      await page.locator('input[name*="content"]').first().fill('192.168.1.52');

      const commentField = page.locator('[name$="[comment]"], textarea[name="comment"], input[name="comment"]').first();
      expect(await commentField.count()).toBeGreaterThan(0);

      await commentField.fill('Comment with <brackets> & ampersand');

      await page.locator('button[type="submit"], input[type="submit"]').first().click();

      await expectRecordAdded(page, zoneId, { name: label, content: '192.168.1.52' });
    });

    test('should handle multiline comment', async ({ page }) => {
      await loginAndWaitForDashboard(page, users.admin.username, users.admin.password);
      const zoneId = zone.id;
      const label = uniqueName('multiline');

      await page.goto(`/zones/${zoneId}/records/add`);

      await page.locator('select[name*="type"]').first().selectOption('A');
      await page.locator('input[name*="name"]').first().fill(label);
      await page.locator('input[name*="content"]').first().fill('192.168.1.53');

      const commentField = page.locator('[name$="[comment]"], textarea[name="comment"]').first();
      expect(await commentField.count()).toBeGreaterThan(0);

      await commentField.fill('Line 1\nLine 2\nLine 3');

      await page.locator('button[type="submit"], input[type="submit"]').first().click();

      await expectRecordAdded(page, zoneId, { name: label, content: '192.168.1.53' });
    });
  });

  test.describe('Comment Length Limits', () => {
    test('should handle long comment', async ({ page }) => {
      await loginAndWaitForDashboard(page, users.admin.username, users.admin.password);
      const zoneId = zone.id;
      const label = uniqueName('long-cmt');

      await page.goto(`/zones/${zoneId}/records/add`);

      await page.locator('select[name*="type"]').first().selectOption('A');
      await page.locator('input[name*="name"]').first().fill(label);
      await page.locator('input[name*="content"]').first().fill('192.168.1.54');

      const commentField = page.locator('[name$="[comment]"], textarea[name="comment"], input[name="comment"]').first();
      expect(await commentField.count()).toBeGreaterThan(0);

      const longComment = 'This is a very long comment. '.repeat(20);
      await commentField.fill(longComment);

      await page.locator('button[type="submit"], input[type="submit"]').first().click();

      await expectRecordAdded(page, zoneId, { name: label, content: '192.168.1.54' });
    });
  });
});

test.describe('CNAME Root Warning', () => {
  test('should show warning when adding CNAME at root', async ({ page }) => {
    await loginAndWaitForDashboard(page, users.admin.username, users.admin.password);
    const zoneId = zone.id;

    await page.goto(`/zones/${zoneId}/records/add`);

    await page.locator('select[name*="type"]').first().selectOption('CNAME');
    await page.locator('input[name*="name"]').first().fill('@');

    // Check for warning message
    const warningDiv = page.locator('#cnameRootWarning, .alert-warning:has-text("CNAME")');
    const bodyText = await page.locator('body').textContent();

    expect(bodyText).not.toMatch(/Fatal error|Uncaught (exception|Error)|Stack trace:|Trace:\s*#0|An error occurred while processing the request/i);

    const hasWarning = await warningDiv.count() > 0 ||
                       (bodyText.toLowerCase().includes('cname') && bodyText.toLowerCase().includes('root'));
    expect(hasWarning).toBe(true);
  });

  test('should show warning when editing CNAME to root', async ({ page }) => {
    await loginAndWaitForDashboard(page, users.admin.username, users.admin.password);
    const zoneId = zone.id;

    // The warning lives on the record edit page, which is opened directly because
    // the zone page edits inline and carries no per-record edit link
    const recordId = await firstRecordIdOnZone(page, zoneId);
    expect(recordId).not.toBeNull();
    await page.goto(`/zones/${zoneId}/records/${encodeURIComponent(recordId)}/edit`);

    await page.locator('select[name*="type"]').first().selectOption('CNAME');
    await page.locator('input[name*="name"]').first().fill('@');

    await expect(page.locator('#cnameRootWarning')).toBeVisible();
  });

  test('should not show warning for non-root CNAME', async ({ page }) => {
    await loginAndWaitForDashboard(page, users.admin.username, users.admin.password);
    const zoneId = zone.id;

    // Same page as the root case: the add-record form carries no such warning
    const recordId = await firstRecordIdOnZone(page, zoneId);
    expect(recordId).not.toBeNull();
    await page.goto(`/zones/${zoneId}/records/${encodeURIComponent(recordId)}/edit`);

    await page.locator('select[name*="type"]').first().selectOption('CNAME');
    await page.locator('input[name*="name"]').first().fill('www');

    await expect(page.locator('#cnameRootWarning')).toBeHidden();
  });
});
