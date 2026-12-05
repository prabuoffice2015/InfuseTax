import { test, expect } from '@playwright/test';
import { loginAs } from './helpers/auth';

const currency = (amount: number) => new Intl.NumberFormat('en-IN', {
  style: 'currency',
  currency: 'INR',
}).format(amount);

test('Retailer shows the confirmed wallet after login and reload', async ({ page }) => {
  let releaseProfile = () => {};
  const holdProfile = () => new Promise<void>(resolve => { releaseProfile = resolve; });
  let pending = holdProfile();
  let returnZero = false;
  let expectedAmount = '';
  await page.route('**/api/v1/auth/profile', async route => {
    const response = await route.fetch();
    const profile = await response.json();
    if (returnZero) profile.user.wallet = 0;
    expectedAmount = currency(Number(profile.user.wallet));
    await pending;
    await route.fulfill({ response, json: profile });
  });

  const headerWallet = page.locator('header').getByText('Wallet Balance', { exact: true }).locator('..');
  const workingWallet = page.getByText('Store Working Wallet', { exact: true }).locator('..');
  const walletFloat = page.getByText('Store Wallet Float', { exact: true }).locator('../..');

  async function checkBalance() {
    await expect(workingWallet).toContainText('—');
    await expect(walletFloat).toContainText('—');
    await expect(page.getByText('₹48,750.00', { exact: true })).toHaveCount(0);
    releaseProfile();
    await expect(workingWallet.getByText(/^₹/)).toBeVisible();
    for (const wallet of [headerWallet, workingWallet, walletFloat]) {
      await expect(wallet.getByText(expectedAmount, { exact: true })).toBeVisible();
    }
  }

  try {
    await loginAs(page, 'retailer');
    await checkBalance();
    pending = holdProfile();
    returnZero = true;
    await page.reload({ waitUntil: 'domcontentloaded' });
    await checkBalance();
    await expect(workingWallet.getByText('₹0.00', { exact: true })).toBeVisible();
  } finally {
    releaseProfile();
  }
});

test('Super Admin waits for the master pool total on reload', async ({ page }) => {
  let releaseStats = () => {};
  const holdStats = () => new Promise<void>(resolve => { releaseStats = resolve; });
  let statsReady = holdStats();
  let expectedAmount = '';
  await page.route('**/api/v1/dashboard/stats', async route => {
    const response = await route.fetch();
    const data = await response.json();
    expectedAmount = currency(Number(data.stats.master_pool_inr));
    await statsReady;
    await route.fulfill({ response, json: data });
  });

  try {
    const liquidity = page.getByText('Master Pool Liquidity', { exact: true }).locator('../..');
    const checkLiquidity = async () => {
      await expect(liquidity).toContainText('—');
      releaseStats();
      await expect(liquidity.getByText(/^₹/)).toBeVisible();
      await expect(liquidity.getByText(expectedAmount, { exact: true })).toBeVisible();
    };
    await loginAs(page, 'superadmin');
    await checkLiquidity();
    statsReady = holdStats();
    await page.reload({ waitUntil: 'domcontentloaded' });
    await checkLiquidity();
  } finally {
    releaseStats();
  }
});

for (const role of ['distributor', 'customer'] as const) {
  test(`${role} dashboard does not show a personal wallet badge`, async ({ page }) => {
    await loginAs(page, role);
    const profileLoaded = page.waitForResponse(response =>
      response.url().endsWith('/api/v1/auth/profile') && response.ok()
    );
    await page.reload({ waitUntil: 'domcontentloaded' });
    await expect(page.locator('aside nav')).toBeVisible();
    await expect(page.locator('header').getByText('Wallet Balance', { exact: true })).toHaveCount(0);
    await profileLoaded;
    await expect(page.locator('header').getByText('Wallet Balance', { exact: true })).toHaveCount(0);
  });
}
