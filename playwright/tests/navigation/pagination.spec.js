import { test, expect } from '@playwright/test';
import { loginAndWaitForDashboard } from '../../helpers/auth.js';
import { findZoneIdByName } from '../../helpers/zones.js';
import users from '../../fixtures/users.json' assert { type: 'json' };

function uniqueName(prefix) {
  const stamp = Date.now().toString(36).slice(-5);
  const rand = Math.random().toString(36).slice(2, 6);
  return `e2e-${prefix}-${stamp}${rand}`.slice(0, 63);
}

async function deleteZoneById(page, zoneId) {
  await page.goto(`/zones/${zoneId}/delete`);
  const confirm = page.locator('[data-testid="confirm-delete-zone"]');
  if (await confirm.count() > 0) {
    await confirm.click();
    await page.waitForLoadState('domcontentloaded');
  }
}

/**
 * Producing a paginated zone list takes two things. The page size is a stored
 * per-user preference that the query parameter writes, and the seeding sets it
 * to 100, so it is shrunk here and restored afterwards for the specs that
 * follow in this worker. The list is filtered to one letter so the page count
 * does not depend on how many zones other specs have created.
 *
 * The page size and sort order are stored per user, so everything runs as a
 * throwaway administrator-template user created for this file. The seeded admin
 * account (shared with every other spec) is never touched.
 */
test.describe.configure({ mode: 'serial' });

const PAGE_SIZE = 10;
const LETTER = 'p';
const FILLER_COUNT = 12;

const pgUser = { username: uniqueName('pgn'), password: 'PagePass123!@#' };

async function createPagingUser(page) {
  await page.goto('/users/add');
  await page.locator('input[name="username"]').fill(pgUser.username);
  await page.locator('input[name="fullname"]').fill('Pagination Test User');
  await page.locator('input[name="email"]').fill(`${pgUser.username}@example.com`);
  await page.locator('input[name="password"]').fill(pgUser.password);
  await page.locator('select[name="perm_templ"]').selectOption({ label: 'Administrator' });
  await page.locator('button[name="commit"]').click();
  await expect(page.locator('.alert-success')).toContainText(/success/i);
}

async function deletePagingUser(page) {
  await page.goto(`/users?search=${pgUser.username}`);
  const row = page.locator(`tr:has(input[value="${pgUser.username}"])`);
  if (await row.count() > 0) {
    await row.locator('a[href*="/delete"]').first().click();
    await page.locator('button[type="submit"][name="commit"]').click();
    await page.waitForLoadState('domcontentloaded');
  }
}

async function setZoneListPageSize(page, size) {
  await page.goto(`/zones/forward?rows_per_page=${size}`);
  await page.waitForLoadState('domcontentloaded');
}

async function openPaginatedList(page) {
  await page.goto(`/zones/forward?letter=${LETTER}&start=1`);
  await page.waitForLoadState('domcontentloaded');
}

/** Enough zones under one letter to fill more than one page of PAGE_SIZE. */
async function createFillerZones(page, prefix, zones) {
  for (let i = 1; i <= FILLER_COUNT; i++) {
    const zoneName = `${prefix}-${String(i).padStart(2, '0')}.example.com`;
    // Tracked before the create so a partial failure is still cleaned up
    zones.push(zoneName);
    await page.goto('/zones/add/master');
    await page.locator('[data-testid="zone-name-input"]').fill(zoneName);
    await page.locator('[data-testid="add-zone-button"]').click();
    await page.waitForLoadState('domcontentloaded');
    await expect(page.locator('.alert-danger')).toHaveCount(0);
  }
}

async function removeZones(page, zones) {
  for (const zone of zones) {
    const zoneId = await findZoneIdByName(page, zone);
    if (zoneId) {
      await deleteZoneById(page, zoneId);
    }
  }
}

test.describe('Pagination Functionality', () => {
  test.beforeEach(async ({ page }) => {
    await loginAndWaitForDashboard(page, pgUser.username, pgUser.password);
  });

  let fillerZones = [];

  test.beforeAll(async ({ browser }) => {
    test.setTimeout(180000);
    const admin = await browser.newPage();
    await loginAndWaitForDashboard(admin, users.admin.username, users.admin.password);
    await createPagingUser(admin);
    await admin.close();

    const page = await browser.newPage();
    await loginAndWaitForDashboard(page, pgUser.username, pgUser.password);
    await setZoneListPageSize(page, PAGE_SIZE);
    await createFillerZones(page, `${LETTER}${uniqueName('pg').slice(4)}`, fillerZones);
    await page.close();
  });

  test.afterAll(async ({ browser }) => {
    test.setTimeout(180000);
    const page = await browser.newPage();
    await loginAndWaitForDashboard(page, users.admin.username, users.admin.password);
    try {
      await removeZones(page, fillerZones);
    } finally {
      await deletePagingUser(page);
      await page.close();
    }
  });

  test('should display pagination controls when zone list exceeds page size', async ({ page }) => {
    await openPaginatedList(page);

    // The letter strip is a .pagination list too, so scope to the last match,
    // which is the pager below the table
    await expect(page.locator('.pagination').last()).toBeVisible();
  });

  test('should navigate to next page of zones', async ({ page }) => {
    await openPaginatedList(page);

    const nextButton = page.locator('a:has-text("Next"), button:has-text("Next"), a:has-text("›"), a:has-text("»")').first();
    await expect(nextButton).toBeVisible();

    await nextButton.click();
    await page.waitForLoadState('domcontentloaded');

    // The zone list paginates with ?start=<page number>
    expect(page.url()).toMatch(/[?&]start=2\b/);
  });

  test('should navigate to previous page of zones', async ({ page }) => {
    await openPaginatedList(page);

    const nextButton = page.locator('a:has-text("Next"), button:has-text("Next"), a:has-text("›")').first();
    await expect(nextButton).toBeVisible();
    await nextButton.click();
    await page.waitForLoadState('domcontentloaded');

    const prevButton = page.locator('a:has-text("Previous"), button:has-text("Previous"), a:has-text("‹"), a:has-text("«")').first();
    await expect(prevButton).toBeVisible();
    await prevButton.click();
    await page.waitForLoadState('domcontentloaded');

    expect(page.url()).not.toMatch(/[?&]start=2\b/);
  });

  test('should display correct page numbers in pagination', async ({ page }) => {
    await openPaginatedList(page);

    const pager = page.locator('.pagination').last();
    const pageLinks = pager.locator('a, button').filter({ hasText: /^[0-9]+$/ });

    await expect(pageLinks.first()).toBeVisible();
    expect(await pageLinks.count()).toBeGreaterThan(1);
  });

  test('should handle direct page navigation via URL', async ({ page }) => {
    await page.goto('/zones/forward');

    const currentUrl = new URL(page.url());
    currentUrl.searchParams.set('page', '2');

    await page.goto(currentUrl.toString());

    await expect(page.locator('body')).toBeVisible();
  });

  test('should display items per page selector if available', async ({ page }) => {
    await page.goto('/zones/forward');

    // The control is an id-only select with no name attribute
    const perPageSelector = page.locator('#rows-per-page');
    await expect(perPageSelector).toBeVisible();

    const options = perPageSelector.locator('option');
    await expect(options.first()).toBeAttached();
    expect(await options.count()).toBeGreaterThan(1);
  });

  test('should show total count of items', async ({ page }) => {
    await page.goto('/zones/forward');

    const bodyText = await page.locator('body').textContent();
    const hasTotalInfo = bodyText.match(/showing|total|of \d+|displaying/i);

    expect(hasTotalInfo).not.toBeNull();
  });

  test('should handle pagination with records list', async ({ page }, testInfo) => {
    // Creating a zone and 15 records one full page load at a time needs more
    // than the default per-test budget.
    test.slow();

    const zoneName = `${uniqueName('recpage')}.example.com`;

    // Create a zone and add many records
    await page.goto('/zones/add/master');
    await page.locator('[data-testid="zone-name-input"]').fill(zoneName);
    await page.locator('[data-testid="add-zone-button"]').click();

    await page.waitForLoadState('networkidle');

    await expect(page.locator('.alert-danger')).toHaveCount(0);

    // The list is paginated, so resolve the zone by name rather than by row
    const zoneId = await findZoneIdByName(page, zoneName);
    expect(zoneId).not.toBeNull();

    try {
      await page.goto(`/zones/${zoneId}/edit`);
      await page.waitForLoadState('networkidle');

      // The top add form has no test ids on this branch, so the form is found by its card
      const addCard = page.locator('.card').filter({ has: page.locator('strong', { hasText: 'Add new record' }) }).first();
      for (let i = 1; i <= 15; i++) {
        await addCard.locator('select[name="type"]').selectOption('A');
        await addCard.locator('input[name="name"]').fill(`host${i}`);
        await addCard.locator('input[name="content"]').fill(`192.168.1.${i}`);
        await addCard.locator('input[name="commit"]').click();
        // Each add reloads the edit page; the next iteration must not race the reload.
        await page.waitForLoadState('networkidle');
      }

      // 15 A records + SOA + NS exceed the page size of 10
      await expect(page.locator('.pagination, [data-testid*="pagination"]').first()).toBeVisible();
    } finally {
      await deleteZoneById(page, zoneId);
    }
  });

  test('should preserve sort order across pages', async ({ page }) => {
    // The unfiltered view never paginates on the SQL backend, so the sort is chosen
    // there and the comparison is made on the letter-filtered list that does
    await page.goto('/zones/forward');
    const sortableHeader = page.locator('th a').first();
    await expect(sortableHeader).toBeVisible();
    await sortableHeader.click();
    await page.waitForLoadState('domcontentloaded');

    await openPaginatedList(page);

    // Column 1 is the bulk-delete checkbox for an administrator; the name is column 2
    const names = () => page.locator('table tbody tr td:nth-child(2)')
      .evaluateAll(cells => cells.map(c => c.innerText.trim().toLowerCase()));

    const firstPage = await names();
    expect(firstPage.length).toBeGreaterThan(1);

    const nextButton = page.locator('a:has-text("Next"), button:has-text("Next")').first();
    await expect(nextButton).toBeVisible();

    await nextButton.click();
    await page.waitForLoadState('domcontentloaded');

    // The chosen sort lives in the session, not in the pagination link, so
    // assert the data order across both pages rather than the query string.
    const secondPage = await names();
    expect(secondPage.length).toBeGreaterThan(0);

    const all = [...firstPage, ...secondPage];
    expect(all.every(n => n.startsWith(LETTER))).toBe(true);
    expect(new Set(all).size).toBe(all.length);
    const ascending = [...all].sort().join('|') === all.join('|');
    const descending = [...all].sort().reverse().join('|') === all.join('|');
    expect(ascending || descending).toBe(true);
  });
});
