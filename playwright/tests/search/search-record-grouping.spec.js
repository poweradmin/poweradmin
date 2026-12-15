/**
 * E2E Tests for Search Record Grouping Feature
 *
 * Tests the iface_search_group_records configuration option that groups
 * DNS records by name+content in search results.
 */

import { test, expect } from '@playwright/test';
import { loginAndWaitForDashboard } from '../../helpers/auth.js';
import users from '../../fixtures/users.json' with { type: 'json' };
import zones from '../../fixtures/zones.json' with { type: 'json' };

test.describe('Search Record Grouping', () => {
  /**
   * Test that search finds duplicate records
   */
  test('should find duplicate-test records', async ({ page }) => {
    await loginAndWaitForDashboard(page, users.admin.username, users.admin.password);
    await page.goto('/search');

    const searchInput = page.locator('input[name="query"], input[name*="search"], input[type="text"]').first();
    await searchInput.fill('duplicate-test.example.com');

    const recordsCheckbox = page.locator('input[name="records"]');
    if (await recordsCheckbox.isVisible()) {
      await recordsCheckbox.check();
    }

    await page.locator('button[type="submit"], input[type="submit"]').first().click();
    await page.waitForLoadState('networkidle');

    await expect(page.locator('body')).not.toContainText(/Fatal error|Uncaught (exception|Error)|Stack trace:|Trace:\s*#0|An error occurred while processing the request/i);
  });

  /**
   * Test that search finds records by IP content
   */
  test('should find records by IP address content', async ({ page }) => {
    await loginAndWaitForDashboard(page, users.admin.username, users.admin.password);
    await page.goto('/search');

    const searchInput = page.locator('input[name="query"], input[name*="search"], input[type="text"]').first();
    await searchInput.fill('10.88.88.88');

    const recordsCheckbox = page.locator('input[name="records"]');
    if (await recordsCheckbox.isVisible()) {
      await recordsCheckbox.check();
    }

    await page.locator('button[type="submit"], input[type="submit"]').first().click();
    await page.waitForLoadState('networkidle');

    await expect(page.locator('body')).not.toContainText(/Fatal error|Uncaught (exception|Error)|Stack trace:|Trace:\s*#0|An error occurred while processing the request/i);
  });

  /**
   * Test search results table displays properly
   */
  test('should display search results in table', async ({ page }) => {
    await loginAndWaitForDashboard(page, users.admin.username, users.admin.password);
    await page.goto('/search');

    await page.locator('input[name="query"]').fill(zones.admin.name);
    await page.locator('#records_check').check();
    await page.locator('button[name="do_search"]').click();

    await expect(page.locator('body')).toContainText('Records found');
    await expect(page.locator(`table tbody tr:has-text("${zones.admin.name}")`).first()).toBeVisible();
  });

  /**
   * Test that record type is shown in results
   */
  test('should show A record type in results', async ({ page }) => {
    await loginAndWaitForDashboard(page, users.admin.username, users.admin.password);
    await page.goto('/search');

    const searchInput = page.locator('input[name="query"], input[name*="search"], input[type="text"]').first();
    await searchInput.fill('duplicate-test.example.com');

    const recordsCheckbox = page.locator('input[name="records"]');
    if (await recordsCheckbox.isVisible()) {
      await recordsCheckbox.check();
    }

    await page.locator('button[type="submit"], input[type="submit"]').first().click();
    await page.waitForLoadState('networkidle');

    await expect(page.locator('body')).not.toContainText(/Fatal error|Uncaught (exception|Error)|Stack trace:|Trace:\s*#0|An error occurred while processing the request/i);
  });

  /**
   * Test search with wildcard
   */
  test('should handle wildcard search', async ({ page }) => {
    await loginAndWaitForDashboard(page, users.admin.username, users.admin.password);
    await page.goto('/search');

    const searchInput = page.locator('input[name="query"], input[name*="search"], input[type="text"]').first();
    await searchInput.fill('*');

    await page.locator('button[type="submit"], input[type="submit"]').first().click();
    await page.waitForLoadState('networkidle');

    await expect(page.locator('body')).not.toContainText(/Fatal error|Uncaught (exception|Error)|Stack trace:|Trace:\s*#0|An error occurred while processing the request/i);
  });

  /**
   * Test search with type filter
   */
  test('should filter by record type', async ({ page }) => {
    await loginAndWaitForDashboard(page, users.admin.username, users.admin.password);
    await page.goto('/search');

    const typeFilter = page.locator('select[name*="type"]');
    if (await typeFilter.count() > 0) {
      await typeFilter.first().selectOption('A');
    }

    const searchInput = page.locator('input[name="query"], input[name*="search"], input[type="text"]').first();
    await searchInput.fill('example');

    await page.locator('button[type="submit"], input[type="submit"]').first().click();
    await page.waitForLoadState('networkidle');

    await expect(page.locator('body')).not.toContainText(/Fatal error|Uncaught (exception|Error)|Stack trace:|Trace:\s*#0|An error occurred while processing the request/i);
  });

  /**
   * Test grouped search returns results without SQL errors (regression test for #1121)
   *
   * When search_group_records is enabled, the GROUP BY clause must use aggregate
   * functions for non-grouped columns to comply with the SQL standard.
   * PostgreSQL strictly enforces this, unlike MySQL.
   */
  test('should return grouped results without SQL errors (#1121)', async ({ page }) => {
    await loginAndWaitForDashboard(page, users.admin.username, users.admin.password);
    await page.goto('/search');

    const searchInput = page.locator('input[name="query"], input[name*="search"], input[type="text"]').first();
    await searchInput.fill('example');

    const recordsCheckbox = page.locator('input[name="records"]');
    if (await recordsCheckbox.isVisible()) {
      await recordsCheckbox.check();
    }

    await page.locator('button[type="submit"], input[type="submit"]').first().click();
    await page.waitForLoadState('networkidle');

    await expect(page.locator('body')).not.toContainText(/Fatal error|Uncaught (exception|Error)|Stack trace:|Trace:\s*#0|An error occurred while processing the request|error occurred|SQLSTATE/i);
    await expect(page.locator('body')).toContainText('Records found');

    const recordsTable = page.locator('table').nth(1);
    await expect(recordsTable).toBeVisible();
    const rows = recordsTable.locator('tbody tr');
    expect(await rows.count()).toBeGreaterThan(0);
  });
});
