import { test, expect } from '@playwright/test';
import { loginAs } from './helpers/auth';

for (const { role, pageName, path } of [
  { role: 'superadmin', pageName: 'Companies', path: '/dashboard/company?tab=companies' },
  { role: 'distributor', pageName: 'All Service Approvals', path: '/dashboard/admin?tab=service-approvals' },
  { role: 'retailer', pageName: 'GST Filing', path: '/dashboard/retailer?desk=gstr_filing' },
  { role: 'customer', pageName: 'Receipts', path: '/dashboard/customer?tab=receipts' },
] as const) {
  test(`${role} searches only its available dashboard pages`, async ({ page }) => {
    await loginAs(page, role);
    await expect(page.locator('aside nav').getByRole('link', { name: pageName, exact: true })).toBeVisible();
    const visibleLinks = await page.locator('aside nav a').evaluateAll(links =>
      links.map(link => link.getAttribute('href'))
    );
    expect(visibleLinks).toContain(path);

    await page.getByRole('button', { name: 'Quick search' }).click();
    const search = page.getByRole('dialog', { name: 'Dashboard search' });
    await expect(search.getByRole('link')).toHaveCount(visibleLinks.length);
    const options = await search.getByRole('link').evaluateAll(links =>
      links.map(link => link.getAttribute('href'))
    );
    expect(options).toEqual(visibleLinks);

    const input = search.getByRole('textbox', { name: 'Search dashboard pages' });
    await input.fill('unmatched-page');
    await expect(search.getByText('No matching pages.')).toBeVisible();
    await input.press('Escape');
    await expect(search).toHaveCount(0);

    await page.keyboard.press('Control+k');
    await input.fill(pageName);
    await search.getByRole('link', { name: pageName, exact: true }).click();
    await expect(page).toHaveURL(url => url.pathname + url.search === path);
  });
}

test('Retailer search excludes desks disabled in the user profile', async ({ page }) => {
  await page.route('**/api/v1/auth/profile', async route => {
    const response = await route.fetch();
    const body = await response.json();
    await route.fulfill({
      response,
      json: {
        ...body,
        user: { ...body.user, enabled_services: 'overview,gstr_filing', permissions: ['overview', 'gstr_filing'] },
      },
    });
  });
  await loginAs(page, 'retailer');
  await page.getByRole('button', { name: 'Quick search' }).click();
  const search = page.getByRole('dialog', { name: 'Dashboard search' });
  await expect(search.getByRole('link')).toHaveText(['Dashboard', 'GST Filing']);
  await search.getByRole('textbox').fill('Passport');
  await expect(search.getByText('No matching pages.')).toBeVisible();
});
