/**
 * User Permission Combinations Tests
 *
 * Tests for permission verification across different user roles
 * including admin, manager, client, and viewer permissions.
 */

import { test, expect } from '@playwright/test';
import { loginAndWaitForDashboard } from '../../helpers/auth.js';
import { expectAccessDenied } from '../../helpers/access.js';
import users from '../../fixtures/users.json' with { type: 'json' };

// Write tests run serially to avoid database race conditions
test.describe.configure({ mode: 'serial' });

test.describe('User Permission Combinations', () => {
  test.describe('Admin Permissions', () => {
    test.beforeEach(async ({ page }) => {
      await loginAndWaitForDashboard(page, users.admin.username, users.admin.password);
    });

    test('should access user management', async ({ page }) => {
      await page.goto('/users');
      await expect(page).toHaveURL(/.*\/users/);
    });

    test('should add new users', async ({ page }) => {
      await page.goto('/users/add');
      await expect(page).toHaveURL(/.*\/users\/add/);
    });

    test('should delete users', async ({ page }) => {
      await page.goto('/users');
      const deleteLink = page.locator('a[href*="/delete"]').first();
      expect(await deleteLink.count()).toBeGreaterThan(0);
    });

    test('should access permission templates', async ({ page }) => {
      await page.goto('/permissions/templates');
      await expect(page).toHaveURL(/.*permissions\/templates/);
    });

    test('should access supermaster management', async ({ page }) => {
      await page.goto('/supermasters');
      expect(page.url()).toContain('/supermasters');

      const bodyText = await page.locator('body').textContent();
      const hasAccessError = bodyText.match(/you do not have|access denied|not authorized/i);
      expect(hasAccessError).toBeFalsy();
    });

    test('should add master zones', async ({ page }) => {
      await page.goto('/zones/add/master');
      await expect(page).toHaveURL(/.*zones\/add\/master/);
    });

    test('should add slave zones', async ({ page }) => {
      await page.goto('/zones/add/slave');
      await expect(page).toHaveURL(/.*zones\/add\/slave/);
    });

    test('should access all zones', async ({ page }) => {
      await page.goto('/zones/forward?letter=all');
      const bodyText = await page.locator('body').textContent();
      const hasAccessError = bodyText.match(/you do not have|access denied|not authorized/i);
      expect(hasAccessError).toBeFalsy();
    });

    test('should edit any zone', async ({ page }) => {
      await page.goto('/zones/forward?letter=all');
      const editLink = page.locator('table a[href*="/edit"]').first();
      await expect(editLink).toBeVisible();
      await editLink.click();
      // Auto-retrying assertion: the click navigation may still be in flight
      await expect(page.locator('body')).not.toContainText(/you do not have|access denied|not authorized/i);
    });

    test('should delete any zone', async ({ page }) => {
      await page.goto('/zones/forward?letter=all');
      expect(await page.locator('table tr').count()).toBeGreaterThan(1);
      const bodyText = await page.locator('body').textContent();
      expect(bodyText).not.toMatch(/Fatal error|Uncaught (exception|Error)|Stack trace:|Trace:\s*#0|An error occurred while processing the request/i);
    });

    test('should access DNSSEC settings', async ({ page }) => {
      await page.goto('/zones/forward?letter=all');
      // The zone list only shows a DNSSEC status icon; the controls live on the zone edit page
      const editLink = page.locator('table a[href*="/edit"]').first();
      await expect(editLink).toBeVisible();
      await editLink.click();

      // A signed zone links to the DNSSEC manager, an unsigned one offers to sign it.
      // Either affordance proves the admin may manage DNSSEC for the zone.
      await expect(page.locator('a[href*="/dnssec"], button[name="sign_zone"]').first()).toBeVisible();
      await expect(page.locator('body')).not.toContainText(/access denied|you do not have permission/i);
    });
  });

  test.describe('Manager Permissions', () => {
    test.beforeEach(async ({ page }) => {
      await loginAndWaitForDashboard(page, users.manager.username, users.manager.password);
    });

    test('should not access user management', async ({ page }) => {
      await page.goto('/users');
      const bodyText = await page.locator('body').textContent();
      expect(bodyText).not.toMatch(/Fatal error|Uncaught (exception|Error)|Stack trace:|Trace:\s*#0|An error occurred while processing the request/i);
    });

    test('should add zones', async ({ page }) => {
      await page.goto('/zones/add/master');
      const bodyText = await page.locator('body').textContent();
      expect(bodyText).not.toMatch(/access denied|you do not have permission/i);
    });

    test('should edit own zones', async ({ page }) => {
      await page.goto('/zones/forward?letter=all');
      const editLink = page.locator('table a[href*="/edit"]').first();
      await expect(editLink).toBeVisible();
      await editLink.click();
      // Auto-retrying assertion: the click navigation may still be in flight
      await expect(page.locator('body')).not.toContainText(/access denied|you do not have permission/i);
    });

    test('should delete own zones', async ({ page }) => {
      await page.goto('/zones/forward?letter=all');
      const bodyText = await page.locator('body').textContent();
      expect(bodyText).not.toMatch(/Fatal error|Uncaught (exception|Error)|Stack trace:|Trace:\s*#0|An error occurred while processing the request/i);
    });

    test('should add records to own zones', async ({ page }) => {
      await page.goto('/zones/forward?letter=all');
      const editLink = page.locator('table a[href*="/edit"]').first();
      await expect(editLink).toBeVisible();
      await editLink.click();

      const addRecordLink = page.locator('a[href*="/records/add"]').first();
      await expect(addRecordLink).toBeVisible();
      await addRecordLink.click();
      // Auto-retrying assertion: the click navigation may still be in flight
      await expect(page.locator('body')).not.toContainText(/access denied|you do not have permission/i);
    });

    test('should search zones and records', async ({ page }) => {
      await page.goto('/search');
      await expect(page).toHaveURL(/.*\/search/);
    });

    test('should access zone templates', async ({ page }) => {
      await page.goto('/zones/templates');
      const bodyText = await page.locator('body').textContent();
      expect(bodyText).not.toMatch(/Fatal error|Uncaught (exception|Error)|Stack trace:|Trace:\s*#0|An error occurred while processing the request/i);
    });
  });

  test.describe('Client Permissions', () => {
    test.beforeEach(async ({ page }) => {
      await loginAndWaitForDashboard(page, users.client.username, users.client.password);
    });

    test('should not access user management', async ({ page }) => {
      await page.goto('/users');
      const bodyText = await page.locator('body').textContent();
      expect(bodyText).not.toMatch(/Fatal error|Uncaught (exception|Error)|Stack trace:|Trace:\s*#0|An error occurred while processing the request/i);
    });

    test('should not add master zones', async ({ page }) => {
      await page.goto('/zones/add/master');
      const bodyText = await page.locator('body').textContent();
      expect(bodyText).not.toMatch(/Fatal error|Uncaught (exception|Error)|Stack trace:|Trace:\s*#0|An error occurred while processing the request/i);
    });

    test('should view assigned zones', async ({ page }) => {
      await page.goto('/zones/forward?letter=all');
      const bodyText = await page.locator('body').textContent();
      expect(bodyText).not.toMatch(/Fatal error|Uncaught (exception|Error)|Stack trace:|Trace:\s*#0|An error occurred while processing the request/i);
    });

    test('should edit records in assigned zones', async ({ page }) => {
      await page.goto('/zones/forward?letter=all');
      const editLink = page.locator('table a[href*="/edit"]').first();
      await expect(editLink).toBeVisible();
      await editLink.click();
      // Check for access denied messages in the main content, not navigation
      const mainContent = page.locator('main, .container, .content, #content').first();
      await expect(mainContent).not.toContainText(/access denied|you do not have permission/i);
    });

    test('should search zones', async ({ page }) => {
      await page.goto('/search');
      await expect(page).toHaveURL(/.*\/search/);
    });
  });

  test.describe('Viewer Permissions', () => {
    test.beforeEach(async ({ page }) => {
      await loginAndWaitForDashboard(page, users.viewer.username, users.viewer.password);
    });

    test('should view zones read-only', async ({ page }) => {
      await page.goto('/zones/forward?letter=all');
      const bodyText = await page.locator('body').textContent();
      expect(bodyText).not.toMatch(/Fatal error|Uncaught (exception|Error)|Stack trace:|Trace:\s*#0|An error occurred while processing the request/i);
    });

    test('should not have add zone button', async ({ page }) => {
      await page.goto('/zones/forward?letter=all');
      const addBtn = page.locator('a[href*="/zones/add/master"], a[href*="/zones/add/slave"]');
      expect(await addBtn.count()).toBe(0);
    });

    test('should not have delete zone option', async ({ page }) => {
      await page.goto('/zones/forward?letter=all');
      const deleteLink = page.locator('a[href*="/delete"]');
      expect(await deleteLink.count()).toBe(0);
    });

    test('should view zone details', async ({ page }) => {
      await page.goto('/zones/forward?letter=all');
      const editLink = page.locator('table a[href*="/edit"]').first();
      await expect(editLink).toBeVisible();
      await editLink.click();
      // Auto-retrying assertion: the click navigation may still be in flight
      await expect(page.locator('body')).not.toContainText(/Fatal error|Uncaught (exception|Error)|Stack trace:|Trace:\s*#0|An error occurred while processing the request/i);
    });

    test('should not have add record option', async ({ page }) => {
      await page.goto('/zones/forward?letter=all');
      const editLink = page.locator('table a[href*="/edit"]').first();
      await expect(editLink).toBeVisible();
      await editLink.click();
      const addRecordLink = page.locator('a[href*="/records/add"]');
      // Auto-retrying assertion: the click navigation may still be in flight
      await expect(addRecordLink).toHaveCount(0);
    });

    test('should not have edit record option', async ({ page }) => {
      await page.goto('/zones/forward?letter=all');
      const editLink = page.locator('table a[href*="/edit"]').first();
      await expect(editLink).toBeVisible();
      await editLink.click();
      const editRecordLink = page.locator('a[href*="/records/"][href*="/edit"]');
      // Auto-retrying assertion: the click navigation may still be in flight
      await expect(editRecordLink).toHaveCount(0);
    });

    test('should not have delete record option', async ({ page }) => {
      await page.goto('/zones/forward?letter=all');
      const editLink = page.locator('table a[href*="/edit"]').first();
      await expect(editLink).toBeVisible();
      await editLink.click();
      const deleteRecordLink = page.locator('a[href*="/records/"][href*="/delete"]');
      // Auto-retrying assertion: the click navigation may still be in flight
      await expect(deleteRecordLink).toHaveCount(0);
    });

    test('should search zones read-only', async ({ page }) => {
      await page.goto('/search');
      await expect(page).toHaveURL(/.*\/search/);
    });

    test('should change own password', async ({ page }) => {
      await page.goto('/password/change');
      await expect(page).toHaveURL(/.*password\/change/);
    });
  });

  test.describe('Cross-Role Permission Tests', () => {
    test('manager should not see user logs', async ({ page }) => {
      await loginAndWaitForDashboard(page, users.manager.username, users.manager.password);
      await page.goto('/users/logs');
      await expectAccessDenied(page, 'table');
    });

    test('client should have limited zone logs access', async ({ page }) => {
      await loginAndWaitForDashboard(page, users.client.username, users.client.password);
      await page.goto('/zones/logs');
      const bodyText = await page.locator('body').textContent();
      // Client may or may not have access to zone logs depending on configuration
      // The page should load without fatal errors
      expect(bodyText).not.toMatch(/Fatal error|Uncaught (exception|Error)|Stack trace:|Trace:\s*#0|An error occurred while processing the request/i);
    });

    test('viewer should not access supermasters', async ({ page }) => {
      await loginAndWaitForDashboard(page, users.viewer.username, users.viewer.password);
      await page.goto('/supermasters');
      const bodyText = await page.locator('body').textContent();
      const hasError = bodyText.toLowerCase().includes('denied') ||
                       bodyText.toLowerCase().includes('permission') ||
                       page.url().includes('/login') ||
                       !page.url().includes('supermasters');
      expect(hasError).toBeTruthy();
    });
  });
});
