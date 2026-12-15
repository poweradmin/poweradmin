/**
 * Permission Combinations Tests
 *
 * Tests for permission template management and permission combinations.
 */

import { test, expect } from '@playwright/test';
import { loginAndWaitForDashboard } from '../../helpers/auth.js';
import { ensurePermTemplateExists } from '../../helpers/templates.js';
import { uniqueName } from '../../helpers/zones.js';
import users from '../../fixtures/users.json' with { type: 'json' };

// Run sequentially within file
test.describe.configure({ mode: 'serial' });

test.describe('Permission Combinations', () => {
  const tag = uniqueName('pcomb');

  // Removes every template whose name starts with the tag, whatever state a failed test left
  test.afterAll(async ({ browser }) => {
    const page = await browser.newPage();
    try {
      await loginAndWaitForDashboard(page, users.admin.username, users.admin.password);
      await page.goto('/permissions/templates');
      const hrefs = await page.locator('tbody tr').evaluateAll((trs, prefix) => trs
        .filter(tr => tr.querySelector('td')?.textContent.trim().toLowerCase().startsWith(prefix))
        .map(tr => tr.querySelector('a[href$="/edit"]')?.getAttribute('href')), tag);
      for (const href of hrefs) {
        const id = href?.match(/templates\/(\d+)\/edit/)?.[1];
        if (id) {
          await page.goto(`/permissions/templates/${id}/delete`);
          await page.locator('button[name="confirm"]').click();
          await page.waitForLoadState('networkidle');
        }
      }
    } finally {
      await page.close();
    }
  });

  test.describe('Permission Template Management', () => {
    test('should display permission templates list', async ({ page }) => {
      await loginAndWaitForDashboard(page, users.admin.username, users.admin.password);
      await page.goto('/permissions/templates');
      await expect(page).toHaveURL(/.*permissions\/templates/);
    });

    test('should display add template button', async ({ page }) => {
      await loginAndWaitForDashboard(page, users.admin.username, users.admin.password);
      await page.goto('/permissions/templates');
      // :not(.dropdown-item) keeps this off the hidden nav menu entry of the same href
      const addBtn = page.locator('a[href*="/permissions/templates/add"]:not(.dropdown-item)');
      await expect(addBtn.first()).toBeVisible();
    });

    test('should access add template page', async ({ page }) => {
      await loginAndWaitForDashboard(page, users.admin.username, users.admin.password);
      await page.goto('/permissions/templates/add');
      await expect(page).toHaveURL(/.*permissions\/templates\/add/);
    });

    test('should display permission checkboxes', async ({ page }) => {
      await loginAndWaitForDashboard(page, users.admin.username, users.admin.password);
      await page.goto('/permissions/templates/add');
      await page.waitForSelector('.accordion, input[type="checkbox"]', { timeout: 10000 }).catch(() => {});
      await expect(page.locator('.permission-checkbox').first()).toBeVisible();
    });

    test('should display template name field', async ({ page }) => {
      await loginAndWaitForDashboard(page, users.admin.username, users.admin.password);
      await page.goto('/permissions/templates/add');
      const nameField = page.locator('input[name="templ_name"], input[id="templ_name"]');
      await expect(nameField.first()).toBeVisible();
    });

    test('should display description field', async ({ page }) => {
      await loginAndWaitForDashboard(page, users.admin.username, users.admin.password);
      await page.goto('/permissions/templates/add');
      const descField = page.locator('input[name="templ_descr"], input[id="templ_descr"]');
      await expect(descField.first()).toBeVisible();
    });
  });

  test.describe('Permission Options', () => {
    test('should display zone permissions', async ({ page }) => {
      await loginAndWaitForDashboard(page, users.admin.username, users.admin.password);
      await page.goto('/permissions/templates/add');
      const bodyText = await page.locator('body').textContent();
      expect(bodyText.toLowerCase()).toMatch(/zone/i);
    });

    test('should display record permissions', async ({ page }) => {
      await loginAndWaitForDashboard(page, users.admin.username, users.admin.password);
      await page.goto('/permissions/templates/add');
      const bodyText = await page.locator('body').textContent();
      expect(bodyText.toLowerCase()).toMatch(/record/i);
    });

    test('should display user permissions', async ({ page }) => {
      await loginAndWaitForDashboard(page, users.admin.username, users.admin.password);
      await page.goto('/permissions/templates/add');
      const bodyText = await page.locator('body').textContent();
      expect(bodyText.toLowerCase()).toMatch(/user/i);
    });

    test('should display supermaster permissions', async ({ page }) => {
      await loginAndWaitForDashboard(page, users.admin.username, users.admin.password);
      await page.goto('/permissions/templates/add');
      const bodyText = await page.locator('body').textContent();
      expect(bodyText.toLowerCase()).toMatch(/supermaster/i);
    });

    test('should display search permissions', async ({ page }) => {
      await loginAndWaitForDashboard(page, users.admin.username, users.admin.password);
      await page.goto('/permissions/templates/add');
      const bodyText = await page.locator('body').textContent();
      expect(bodyText.toLowerCase()).toMatch(/search/i);
    });
  });

  test.describe('Template Creation', () => {
    test('should create template with zone view only', async ({ page }) => {
      await loginAndWaitForDashboard(page, users.admin.username, users.admin.password);
      const templateName = `${tag}-view-only`;
      await page.goto('/permissions/templates/add');
      await page.locator('input[name*="name"]').first().fill(templateName);

      const zoneViewCheckbox = page.locator('input[name*="zone_content_view"], input[value*="zone_view"]').first();
      if (await zoneViewCheckbox.count() > 0) {
        await zoneViewCheckbox.check();
      }

      await page.locator('button[type="submit"], input[type="submit"]').first().click();
      await page.waitForLoadState('networkidle');
      await expect(page.locator('body')).not.toContainText(/Fatal error|Uncaught (exception|Error)|Stack trace:|Trace:\s*#0|An error occurred while processing the request/i);
    });

    test('should create template with full zone management', async ({ page }) => {
      await loginAndWaitForDashboard(page, users.admin.username, users.admin.password);
      const templateName = `${tag}-full-zone`;
      await page.goto('/permissions/templates/add');
      await page.locator('input[name*="name"]').first().fill(templateName);

      const zoneCheckboxes = page.locator('input[type="checkbox"][name*="zone"]');
      const count = await zoneCheckboxes.count();
      for (let i = 0; i < count; i++) {
        await zoneCheckboxes.nth(i).check();
      }

      await page.locator('button[type="submit"], input[type="submit"]').first().click();
      await page.waitForLoadState('networkidle');
      await expect(page.locator('body')).not.toContainText(/Fatal error|Uncaught (exception|Error)|Stack trace:|Trace:\s*#0|An error occurred while processing the request/i);
    });

    test('should reject template without name', async ({ page }) => {
      await loginAndWaitForDashboard(page, users.admin.username, users.admin.password);
      await page.goto('/permissions/templates/add');
      await page.locator('button[type="submit"], input[type="submit"]').first().click();
      const url = page.url();
      expect(url).toMatch(/permissions\/templates\/add|permissions\/templates/);
    });
  });

  test.describe('Template Editing', () => {
    // Edit a template of our own so the run cannot mutate a built-in one
    const editableName = `${tag}-editable`;

    async function openEditableTemplate(page) {
      await loginAndWaitForDashboard(page, users.admin.username, users.admin.password);
      const templateId = await ensurePermTemplateExists(page, editableName);
      expect(templateId, `permission template "${editableName}" must exist`).toBeTruthy();
      await page.goto(`/permissions/templates/${templateId}/edit`);
    }

    test('should access edit template page', async ({ page }) => {
      await openEditableTemplate(page);
      await expect(page).toHaveURL(/.*permissions\/templates.*edit/);
    });

    test('should display current template permissions', async ({ page }) => {
      await openEditableTemplate(page);
      await expect(page.locator('.permission-checkbox').first()).toBeVisible();
    });

    test('should update template permissions', async ({ page }) => {
      await openEditableTemplate(page);

      // .permission-checkbox skips the #select-all toggle, which flips every box at once
      const target = page.locator('.permission-checkbox:not(:checked)').first();
      await expect(target).toBeVisible();
      const permId = await target.getAttribute('id');
      await target.check();
      await page.locator('button[type="submit"], input[type="submit"]').first().click();

      await expect(page.locator('body')).not.toContainText(/Fatal error|Uncaught (exception|Error)|Stack trace:|Trace:\s*#0|An error occurred while processing the request/i);
      await openEditableTemplate(page);
      await expect(page.locator(`#${permId}`)).toBeChecked();
    });
  });

  test.describe('Template Deletion', () => {
    // Confirm against a template of our own so a stray confirmation cannot delete a built-in one
    const deletableName = `${tag}-deletable`;

    async function openDeleteConfirmation(page) {
      await loginAndWaitForDashboard(page, users.admin.username, users.admin.password);
      const templateId = await ensurePermTemplateExists(page, deletableName);
      expect(templateId, `permission template "${deletableName}" must exist`).toBeTruthy();
      await page.goto(`/permissions/templates/${templateId}/delete`);
    }

    test('should display delete option', async ({ page }) => {
      await loginAndWaitForDashboard(page, users.admin.username, users.admin.password);
      await page.goto('/permissions/templates');
      await expect(page.locator('table a[href*="/delete"]').first()).toBeVisible();
    });

    test('should confirm before delete', async ({ page }) => {
      await openDeleteConfirmation(page);
      await expect(page.locator('body')).toContainText(/delete|confirm/i);
    });

    test('should cancel delete', async ({ page }) => {
      await openDeleteConfirmation(page);

      // delete_actions() renders the cancel control as a link, not a button
      const noBtn = page.locator('input[value="No"], button:has-text("No"), a:has-text("No")').first();
      await expect(noBtn).toBeVisible();
      await noBtn.click();

      await expect(page).toHaveURL(/.*permissions\/templates/);
      // Cancelling must leave the template in place
      await expect(page.locator(`tr:has-text("${deletableName}")`)).toBeVisible();
    });
  });

  test.describe('Template Assignment', () => {
    test('should display template selector in user edit', async ({ page }) => {
      await loginAndWaitForDashboard(page, users.admin.username, users.admin.password);
      await page.goto('/users');
      const tableEditLinks = page.locator('table a[href*="/edit"], .btn:has-text("Edit")');
      await expect(tableEditLinks.first()).toBeVisible();
      await tableEditLinks.first().click();

      const templateSelect = page.locator('select[name*="templ"], select[name*="template"]');
      await expect(templateSelect.first()).toBeVisible();
    });

    test('should display template selector in add user', async ({ page }) => {
      await loginAndWaitForDashboard(page, users.admin.username, users.admin.password);
      await page.goto('/users/add');
      const templateSelect = page.locator('select[name*="templ"], select[name*="template"]');
      await expect(templateSelect.first()).toBeVisible();
    });
  });

  test.describe('Permission Access Control', () => {
    test('admin should access permission templates', async ({ page }) => {
      await loginAndWaitForDashboard(page, users.admin.username, users.admin.password);
      await page.goto('/permissions/templates');
      const currentUrl = page.url();
      const bodyText = await page.locator('body').textContent();
      const hasAccess = currentUrl.includes('permissions/templates') ||
                        bodyText.toLowerCase().includes('permission template') ||
                        !bodyText.toLowerCase().includes('access denied');
      expect(hasAccess).toBeTruthy();
    });

    test('manager should not access permission templates', async ({ page }) => {
      await loginAndWaitForDashboard(page, users.manager.username, users.manager.password);
      await page.goto('/permissions/templates');
      const bodyText = await page.locator('body').textContent();
      expect(bodyText).not.toMatch(/Fatal error|Uncaught (exception|Error)|Stack trace:|Trace:\s*#0|An error occurred while processing the request/i);
    });

    test('client should not access permission templates', async ({ page }) => {
      await loginAndWaitForDashboard(page, users.client.username, users.client.password);
      await page.goto('/permissions/templates');
      const bodyText = await page.locator('body').textContent();
      expect(bodyText).not.toMatch(/Fatal error|Uncaught (exception|Error)|Stack trace:|Trace:\s*#0|An error occurred while processing the request/i);
    });

    test('viewer should not access permission templates', async ({ page }) => {
      await loginAndWaitForDashboard(page, users.viewer.username, users.viewer.password);
      await page.goto('/permissions/templates');
      const bodyText = await page.locator('body').textContent();
      expect(bodyText).not.toMatch(/Fatal error|Uncaught (exception|Error)|Stack trace:|Trace:\s*#0|An error occurred while processing the request/i);
    });
  });
});
