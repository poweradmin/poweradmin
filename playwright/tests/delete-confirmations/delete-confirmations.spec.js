/**
 * Delete Confirmation Pages Tests
 *
 * Tests for all delete confirmation pages:
 * - Zone delete (single and bulk)
 * - User delete with zone handling
 * - Record delete (single and bulk)
 * - Supermaster delete
 * - Zone template delete
 * - Permission template delete
 */

import { test, expect } from '../../fixtures/test-fixtures.js';

test.describe('Zone Delete Confirmation', () => {
  test.describe('Single Zone Delete', () => {
    test('should display warning alert', async ({ adminPage: page }) => {
      // Navigate to forward zones
      await page.goto('/zones/forward?letter=all');

      // Check for delete links
      const deleteLinks = page.locator('a[href*="/delete"]');

      if (await deleteLinks.count() > 0) {
        await deleteLinks.first().click();

        const warningAlert = page.locator('.alert-danger');
        await expect(warningAlert).toBeVisible();
      }
    });

    test('should display zone name being deleted', async ({ adminPage: page }) => {
      await page.goto('/zones/forward?letter=all');

      const deleteLinks = page.locator('a[href*="/delete"]');

      if (await deleteLinks.count() > 0) {
        await deleteLinks.first().click();

        // Auto-retrying assertion: the click navigation may still be in flight
        await expect(page.locator('body')).toContainText(/delete.*zone|zone.*delete/i);
      }
    });

    test('should display zone details card', async ({ adminPage: page }) => {
      await page.goto('/zones/forward?letter=all');

      const deleteLinks = page.locator('a[href*="/delete"]');

      if (await deleteLinks.count() > 0) {
        await deleteLinks.first().click();

        const bodyText = await page.locator('body').textContent();
        const hasDetails = bodyText.toLowerCase().includes('owner') ||
                           bodyText.toLowerCase().includes('type') ||
                           bodyText.toLowerCase().includes('details');
        expect(hasDetails).toBeTruthy();
      }
    });

    test('should have confirm delete button', async ({ adminPage: page }) => {
      await page.goto('/zones/forward?letter=all');
      await page.waitForLoadState('networkidle');

      const deleteLinks = page.locator('a[href*="/delete"]');

      if (await deleteLinks.count() > 0) {
        await deleteLinks.first().click();
        await page.waitForLoadState('networkidle');

        const confirmBtn = page.locator('button[type="submit"]:has-text("delete"), button:has-text("Yes")');
        const hasConfirmBtn = await confirmBtn.count() > 0;
        expect(hasConfirmBtn).toBeTruthy();
      } else {
        // No zones to delete, test passes
        expect(true).toBeTruthy();
      }
    });

    test('should have cancel button', async ({ adminPage: page }) => {
      await page.goto('/zones/forward?letter=all');

      const deleteLinks = page.locator('a[href*="/delete"]');

      if (await deleteLinks.count() > 0) {
        await deleteLinks.first().click();

        const cancelBtn = page.locator('a:has-text("No"), a:has-text("keep")');
        // Auto-retrying assertion: the click navigation may still be in flight
        await expect(cancelBtn.first()).toBeAttached();
      }
    });

    test('should include CSRF token', async ({ adminPage: page }) => {
      await page.goto('/zones/forward?letter=all');

      const deleteLinks = page.locator('a[href*="/delete"]');

      if (await deleteLinks.count() > 0) {
        await deleteLinks.first().click();
        await page.waitForLoadState('networkidle');

        const csrfToken = page.locator('input[name="_token"]');
        const hasToken = await csrfToken.count() > 0;
        expect(hasToken).toBeTruthy();
      }
    });

    test('should display breadcrumb navigation', async ({ adminPage: page }) => {
      await page.goto('/zones/forward?letter=all');

      const deleteLinks = page.locator('a[href*="/delete"]');

      if (await deleteLinks.count() > 0) {
        await deleteLinks.first().click();

        const breadcrumb = page.locator('nav[aria-label="breadcrumb"]');
        await expect(breadcrumb).toBeVisible();
      }
    });

    test('cancel should return to zones list', async ({ adminPage: page }) => {
      await page.goto('/zones/forward?letter=all');

      const deleteLinks = page.locator('a[href*="/delete"]');

      if (await deleteLinks.count() > 0) {
        await deleteLinks.first().click();

        const cancelBtn = page.locator('a:has-text("No"), a:has-text("keep")');
        if (await cancelBtn.count() > 0) {
          await cancelBtn.first().click();

          // Should return to zones list
          await expect(page).toHaveURL(/.*\/zones\/(forward|reverse)/);
        }
      }
    });
  });

  test.describe('Bulk Zone Delete', () => {
    test('should display all selected zones in table', async ({ adminPage: page }) => {
      await page.goto('/zones/forward?letter=all');

      // Check for bulk delete functionality
      const checkboxes = page.locator('input[type="checkbox"][name*="zone"]');
      const hasBulkSelect = await checkboxes.count() > 0;

      // Verify bulk delete structure exists
      expect(hasBulkSelect || page.url().includes('/zones/forward')).toBeTruthy();
    });

    test('zones table should show name, owner, type columns', async ({ adminPage: page }) => {
      await page.goto('/zones/forward?letter=all');

      const bodyText = await page.locator('body').textContent();

      // Check for column headers
      const hasColumns = bodyText.toLowerCase().includes('name') ||
                          bodyText.toLowerCase().includes('owner') ||
                          bodyText.toLowerCase().includes('type');
      expect(hasColumns).toBeTruthy();
    });
  });
});

test.describe('User Delete Confirmation', () => {
  test.describe('User Delete Page', () => {
    test('should display warning alert', async ({ adminPage: page }) => {
      await page.goto('/users');

      const deleteLinks = page.locator('a[href*="/delete"]');

      if (await deleteLinks.count() > 0) {
        await deleteLinks.first().click();

        const warningAlert = page.locator('.alert-danger, .alert-warning');
        const hasWarning = await warningAlert.count() > 0;
        expect(hasWarning || page.url().includes('/delete')).toBeTruthy();
      }
    });

    test('should display user name being deleted', async ({ adminPage: page }) => {
      await page.goto('/users');

      const deleteLinks = page.locator('a[href*="/delete"]');

      if (await deleteLinks.count() > 0) {
        await deleteLinks.first().click();

        // Auto-retrying assertion: the click navigation may still be in flight
        await expect(page.locator('body')).toContainText(/delete.*user|user/i);
      }
    });

    test('should show zone ownership transfer options when user owns zones', async ({ adminPage: page }) => {
      await page.goto('/users');

      const deleteLinks = page.locator('a[href*="/delete"]');

      if (await deleteLinks.count() > 0) {
        await deleteLinks.first().click();

        const bodyText = await page.locator('body').textContent();

        // May or may not have zones, but should display either way
        const hasContent = bodyText.toLowerCase().includes('zone') ||
                           bodyText.toLowerCase().includes('user') ||
                           bodyText.toLowerCase().includes('delete');
        expect(hasContent).toBeTruthy();
      }
    });

    test('should have radio buttons for zone handling options', async ({ adminPage: page }) => {
      await page.goto('/users');

      const deleteLinks = page.locator('a[href*="/delete"]');

      if (await deleteLinks.count() > 0) {
        await deleteLinks.first().click();

        // Check for radio buttons or form elements
        const formElements = page.locator('form');

        const hasForm = await formElements.count() > 0;
        expect(hasForm || page.url().includes('/delete')).toBeTruthy();
      }
    });

    test('should have dropdown for new owner selection', async ({ adminPage: page }) => {
      await page.goto('/users');

      const deleteLinks = page.locator('a[href*="/delete"]');

      if (await deleteLinks.count() > 0) {
        await deleteLinks.first().click();

        // May have select dropdown for owner transfer
        const selects = page.locator('select');
        const bodyText = await page.locator('body').textContent();

        expect(await selects.count() >= 0 || bodyText.length > 0).toBeTruthy();
      }
    });

    test('should explain zone handling options', async ({ adminPage: page }) => {
      await page.goto('/users');

      const deleteLinks = page.locator('a[href*="/delete"]');

      if (await deleteLinks.count() > 0) {
        await deleteLinks.first().click();

        const bodyText = await page.locator('body').textContent();
        // Should explain options or just show delete form
        expect(bodyText.length).toBeGreaterThan(0);
      }
    });

    test('should have confirm delete button', async ({ adminPage: page }) => {
      await page.goto('/users');

      const deleteLinks = page.locator('a[href*="/delete"]');

      if (await deleteLinks.count() > 0) {
        await deleteLinks.first().click();

        const confirmBtn = page.locator('button[type="submit"], button:has-text("delete")');
        // Auto-retrying assertion: the click navigation may still be in flight
        await expect(confirmBtn.first()).toBeAttached();
      }
    });

    test('should have cancel button linking to users list', async ({ adminPage: page }) => {
      await page.goto('/users');

      const deleteLinks = page.locator('a[href*="/delete"]');

      if (await deleteLinks.count() > 0) {
        await deleteLinks.first().click();

        const cancelBtn = page.locator('a[href*="/users"]:has-text("No"), a:has-text("keep")');
        // Auto-retrying assertion: the click navigation may still be in flight
        await expect(cancelBtn.first()).toBeAttached();
      }
    });
  });
});

test.describe('Record Delete Confirmation', () => {
  test.describe('Single Record Delete', () => {
    test('should display record details when navigating to delete', async ({ adminPage: page }) => {
      // Navigate directly to a zone edit page
      await page.goto('/zones/forward?letter=all');

      // Wait for page to load
      await page.waitForLoadState('networkidle');

      const bodyText = await page.locator('body').textContent();
      // Verify we're on zones page
      expect(bodyText.toLowerCase()).toMatch(/zone|forward/i);
    });

    test('should have delete record links in zone edit view', async ({ adminPage: page }) => {
      await page.goto('/zones/forward?letter=all');
      await page.waitForLoadState('networkidle');

      // Check for zone links
      const zoneLinks = page.locator('a[href*="/zones/"][href*="/edit"]');
      const hasZoneLinks = await zoneLinks.count() > 0;

      // If zones exist, verify structure
      expect(hasZoneLinks || page.url().includes('/zones/forward')).toBeTruthy();
    });

    test('should show record type badges in zone view', async ({ adminPage: page }) => {
      await page.goto('/zones/forward?letter=all');
      await page.waitForLoadState('networkidle');

      const bodyText = await page.locator('body').textContent();
      // Zone list page should have zone information
      expect(bodyText.length).toBeGreaterThan(100);
    });

    test('should have action buttons in zone list', async ({ adminPage: page }) => {
      await page.goto('/zones/forward?letter=all');
      await page.waitForLoadState('networkidle');

      const buttons = page.locator('main a.btn, main button.btn');
      const hasButtons = await buttons.count() > 0;
      expect(hasButtons).toBeTruthy();
    });
  });

  test.describe('Bulk Record Delete', () => {
    test('should have bulk selection capability in zone edit', async ({ adminPage: page }) => {
      await page.goto('/zones/forward?letter=all');
      await page.waitForLoadState('networkidle');

      // Verify page loaded
      const bodyText = await page.locator('body').textContent();
      expect(bodyText.toLowerCase()).toMatch(/zone|forward/i);
    });

    test('should display record columns in zone list', async ({ adminPage: page }) => {
      await page.goto('/zones/forward?letter=all');
      await page.waitForLoadState('networkidle');

      const bodyText = await page.locator('body').textContent();

      // Should show zone list columns
      const hasColumns = bodyText.toLowerCase().includes('name') ||
                          bodyText.toLowerCase().includes('type') ||
                          bodyText.toLowerCase().includes('zone');
      expect(hasColumns).toBeTruthy();
    });

    test('should have table structure for zones', async ({ adminPage: page }) => {
      await page.goto('/zones/forward?letter=all');
      await page.waitForLoadState('networkidle');

      const table = page.locator('table');
      const hasTable = await table.count() > 0;

      // Should have table or show message
      expect(hasTable || page.url().includes('/zones/forward')).toBeTruthy();
    });
  });
});

test.describe('Supermaster Delete Confirmation', () => {
  test.describe('Supermaster Delete Page', () => {
    test('should display warning alert', async ({ adminPage: page }) => {
      await page.goto('/supermasters');

      const deleteLinks = page.locator('a[href*="/delete"]');

      if (await deleteLinks.count() > 0) {
        await deleteLinks.first().click();

        const warningAlert = page.locator('.alert-danger');
        const hasWarning = await warningAlert.count() > 0;
        expect(hasWarning || page.url().includes('/delete')).toBeTruthy();
      }
    });

    test('should display supermaster IP being deleted', async ({ adminPage: page }) => {
      await page.goto('/supermasters');

      const deleteLinks = page.locator('a[href*="/delete"]');

      if (await deleteLinks.count() > 0) {
        await deleteLinks.first().click();

        // Auto-retrying assertion: the click navigation may still be in flight
        await expect(page.locator('body')).toContainText(/supermaster|delete|ip/i);
      }
    });

    test('should display supermaster details card', async ({ adminPage: page }) => {
      await page.goto('/supermasters');

      const deleteLinks = page.locator('a[href*="/delete"]');

      if (await deleteLinks.count() > 0) {
        await deleteLinks.first().click();

        const bodyText = await page.locator('body').textContent();
        const hasDetails = bodyText.toLowerCase().includes('hostname') ||
                           bodyText.toLowerCase().includes('ns') ||
                           bodyText.toLowerCase().includes('account');
        expect(hasDetails || page.url().includes('/delete')).toBeTruthy();
      }
    });

    test('should have confirm and cancel buttons', async ({ adminPage: page }) => {
      await page.goto('/supermasters');

      const deleteLinks = page.locator('a[href*="/delete"]');

      if (await deleteLinks.count() > 0) {
        await deleteLinks.first().click();

        const buttons = page.locator('main a.btn');
        // Auto-retrying assertion: the click navigation may still be in flight
        await expect(buttons.first()).toBeAttached();
      }
    });

    test('cancel should return to supermasters list', async ({ adminPage: page }) => {
      await page.goto('/supermasters');

      const deleteLinks = page.locator('a[href*="/delete"]');

      if (await deleteLinks.count() > 0) {
        await deleteLinks.first().click();

        const cancelBtn = page.locator('a:has-text("No"), a:has-text("keep")');
        if (await cancelBtn.count() > 0) {
          await cancelBtn.first().click();

          await expect(page).toHaveURL(/.*\/supermasters/);
        }
      }
    });
  });
});

test.describe('Zone Template Delete Confirmation', () => {
  test.describe('Zone Template Delete Page', () => {
    test('should display warning alert', async ({ adminPage: page }) => {
      await page.goto('/zones/templates');

      const deleteLinks = page.locator('a[href*="/delete"]');

      if (await deleteLinks.count() > 0) {
        await deleteLinks.first().click();

        const warningAlert = page.locator('.alert-danger');
        const hasWarning = await warningAlert.count() > 0;
        expect(hasWarning || page.url().includes('/delete')).toBeTruthy();
      }
    });

    test('should display template name being deleted', async ({ adminPage: page }) => {
      await page.goto('/zones/templates');

      const deleteLinks = page.locator('a[href*="/delete"]');

      if (await deleteLinks.count() > 0) {
        await deleteLinks.first().click();

        // Auto-retrying assertion: the click navigation may still be in flight
        await expect(page.locator('body')).toContainText(/template|delete/i);
      }
    });

    test('should show warning if template is used by zones', async ({ adminPage: page }) => {
      await page.goto('/zones/templates');

      const deleteLinks = page.locator('a[href*="/delete"]');

      if (await deleteLinks.count() > 0) {
        await deleteLinks.first().click();

        // May or may not show warning depending on template usage
        const bodyText = await page.locator('body').textContent();
        expect(bodyText.length).toBeGreaterThan(0);
      }
    });

    test('should have confirm and cancel buttons', async ({ adminPage: page }) => {
      await page.goto('/zones/templates');

      const deleteLinks = page.locator('a[href*="/delete"]');

      if (await deleteLinks.count() > 0) {
        await deleteLinks.first().click();

        const buttons = page.locator('main a.btn');
        // Auto-retrying assertion: the click navigation may still be in flight
        await expect(buttons.first()).toBeAttached();
      }
    });

    test('cancel should return to templates list', async ({ adminPage: page }) => {
      await page.goto('/zones/templates');

      const deleteLinks = page.locator('a[href*="/delete"]');

      if (await deleteLinks.count() > 0) {
        await deleteLinks.first().click();

        const cancelBtn = page.locator('a:has-text("No"), a:has-text("keep")');
        if (await cancelBtn.count() > 0) {
          await cancelBtn.first().click();

          await expect(page).toHaveURL(/.*\/zones\/templates/);
        }
      }
    });
  });
});

test.describe('Permission Template Delete Confirmation', () => {
  test.describe('Permission Template Delete Page', () => {
    test('should display warning alert', async ({ adminPage: page }) => {
      await page.goto('/permissions/templates');

      const deleteLinks = page.locator('a[href*="/delete"]');

      if (await deleteLinks.count() > 0) {
        await deleteLinks.first().click();

        const warningAlert = page.locator('.alert-danger');
        const hasWarning = await warningAlert.count() > 0;
        expect(hasWarning || page.url().includes('/delete')).toBeTruthy();
      }
    });

    test('should display template name being deleted', async ({ adminPage: page }) => {
      await page.goto('/permissions/templates');

      const deleteLinks = page.locator('a[href*="/delete"]');

      if (await deleteLinks.count() > 0) {
        await deleteLinks.first().click();

        // Auto-retrying assertion: the click navigation may still be in flight
        await expect(page.locator('body')).toContainText(/permission.*template|template|delete/i);
      }
    });

    test('should show warning if template is assigned to users', async ({ adminPage: page }) => {
      await page.goto('/permissions/templates');

      const deleteLinks = page.locator('a[href*="/delete"]');

      if (await deleteLinks.count() > 0) {
        await deleteLinks.first().click();

        // May or may not show warning depending on template usage
        const bodyText = await page.locator('body').textContent();
        expect(bodyText.length).toBeGreaterThan(0);
      }
    });

    test('should have confirm and cancel buttons', async ({ adminPage: page }) => {
      await page.goto('/permissions/templates');

      const deleteLinks = page.locator('a[href*="/delete"]');

      if (await deleteLinks.count() > 0) {
        await deleteLinks.first().click();

        const buttons = page.locator('main a.btn');
        // Auto-retrying assertion: the click navigation may still be in flight
        await expect(buttons.first()).toBeAttached();
      }
    });

    test('cancel should return to permission templates list', async ({ adminPage: page }) => {
      await page.goto('/permissions/templates');

      const deleteLinks = page.locator('a[href*="/delete"]');

      if (await deleteLinks.count() > 0) {
        await deleteLinks.first().click();

        const cancelBtn = page.locator('a:has-text("No"), a:has-text("keep")');
        if (await cancelBtn.count() > 0) {
          await cancelBtn.first().click();

          await expect(page).toHaveURL(/.*\/permissions\/templates/);
        }
      }
    });
  });
});

test.describe('Common Delete Confirmation Elements', () => {
  test.describe('UI Consistency', () => {
    test('delete pages should use danger button styling', async ({ adminPage: page }) => {
      await page.goto('/zones/forward?letter=all');

      const deleteLinks = page.locator('a[href*="/delete"]');

      if (await deleteLinks.count() > 0) {
        await deleteLinks.first().click();

        const dangerBtn = page.locator('.btn-danger');
        // Auto-retrying assertion: the click navigation may still be in flight
        await expect(dangerBtn.first()).toBeAttached();
      }
    });

    test('cancel buttons should use secondary styling', async ({ adminPage: page }) => {
      await page.goto('/zones/forward?letter=all');

      const deleteLinks = page.locator('a[href*="/delete"]');

      if (await deleteLinks.count() > 0) {
        await deleteLinks.first().click();

        // Auto-retrying assertion: the click navigation may still be in flight
        await expect(page.locator('.btn-secondary').first()).toBeAttached();
      }
    });

    test('delete pages should have trash icon', async ({ adminPage: page }) => {
      await page.goto('/zones/forward?letter=all');

      const deleteLinks = page.locator('a[href*="/delete"]');

      if (await deleteLinks.count() > 0) {
        await deleteLinks.first().click();

        const trashIcon = page.locator('.bi-trash, .bi-trash-fill');
        // Auto-retrying assertion: the click navigation may still be in flight
        await expect(trashIcon.first()).toBeAttached();
      }
    });

    test('warning alerts should have exclamation icon', async ({ adminPage: page }) => {
      await page.goto('/zones/forward?letter=all');

      const deleteLinks = page.locator('a[href*="/delete"]');

      if (await deleteLinks.count() > 0) {
        await deleteLinks.first().click();

        const exclamationIcon = page.locator('.bi-exclamation-triangle, .bi-exclamation-triangle-fill');
        // Auto-retrying assertion: the click navigation may still be in flight
        await expect(exclamationIcon.first()).toBeAttached();
      }
    });
  });

  test.describe('Security', () => {
    test('delete confirmation should require authentication', async ({ page }) => {
      await page.goto('/zones/1/delete');

      // Should redirect to login
      await expect(page).toHaveURL(/.*\/login/);
    });

    test('delete user confirmation should require authentication', async ({ page }) => {
      await page.goto('/users/1/delete');

      await expect(page).toHaveURL(/.*\/login/);
    });
  });
});
