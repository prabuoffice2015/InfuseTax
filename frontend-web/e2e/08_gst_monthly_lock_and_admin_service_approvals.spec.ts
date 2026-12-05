import { test, expect } from '@playwright/test';
import { loginAs } from './helpers/auth';
import { TEST_USERS } from './fixtures/test-data';

test.describe('08 - Monthly GST Return Lock & Admin Service Approvals Flow', () => {

  for (const { returnType, monthsAgo } of [
    { returnType: 'GSTR-3B', monthsAgo: 1 },
    { returnType: 'GSTR-1', monthsAgo: 2 },
  ]) {
  test(`${returnType}: customer invoice, retailer submission, and Admin approval`, async ({ page }) => {
    test.setTimeout(90_000);
    // Automatically accept any browser confirmation dialogs (e.g. window.confirm)
    page.on('dialog', async (dialog) => {
      await dialog.accept();
    });

    const currentDate = new Date();
    const filingDate = new Date(currentDate.getFullYear(), currentDate.getMonth() - monthsAgo, 1);
    const testMonth = `${filingDate.getFullYear()}-${String(filingDate.getMonth() + 1).padStart(2, '0')}`;
    const monthLabel = filingDate.toLocaleDateString('en-IN', { month: 'long', year: 'numeric' });
    const openMonth = `${currentDate.getFullYear()}-${String(currentDate.getMonth() + 1).padStart(2, '0')}`;
    const monthOption = page.locator(`option[value="${testMonth}"]`);
    const invoiceTitle = `GST workflow invoice ${Date.now()}`;
    const clearSession = async () => {
      await page.evaluate(() => { localStorage.clear(); sessionStorage.clear(); });
      await page.context().clearCookies();
    };

    await loginAs(page, 'sailesh');
    await page.locator('aside').getByText('My Filings').click();
    await page.locator('select').filter({ has: monthOption }).selectOption(testMonth);
    await page.getByRole('button', { name: '+ Upload Daily Invoice' }).click();
    const invoiceDate = page.locator('input[type="date"]');
    await expect(invoiceDate).toHaveAttribute('min', `${testMonth}-01`);
    await expect(invoiceDate).toHaveValue(`${testMonth}-01`);
    await invoiceDate.fill(`${openMonth}-01`);
    expect(await invoiceDate.evaluate((input: HTMLInputElement) => input.validity.rangeOverflow)).toBe(true);
    await invoiceDate.fill(`${testMonth}-01`);
    await page.locator('input[required][type="text"]').fill(invoiceTitle);
    await page.locator('input[type="file"]').setInputFiles({
      name: 'sample-invoice.pdf',
      mimeType: 'application/pdf',
      buffer: Buffer.from('%PDF-1.4\n%%EOF'),
    });
    await page.getByRole('button', { name: 'Save Invoice' }).click();
    await expect(page.getByText(invoiceTitle, { exact: true })).toBeVisible();
    await clearSession();

    // -------------------------------------------------------------------------
    // Step 1: Retailer logs in and navigates to GST Filing desk
    // -------------------------------------------------------------------------
    await loginAs(page, 'retailer');
    await expect(page).toHaveURL(/\/dashboard\/retailer/);

    const gstFilingNav = page.locator('aside').getByText('GST Filing');
    await expect(gstFilingNav).toBeVisible({ timeout: 10000 });
    await gstFilingNav.click();

    // Select the same customer who later verifies the month lock.
    const customerSelect = page.locator('select').filter({ hasText: /Choose Customer/i });
    await expect(customerSelect).toBeVisible({ timeout: 10000 });
    const customerOption = customerSelect.locator('option').filter({ hasText: TEST_USERS.sailesh.name });
    await expect(customerOption).toHaveCount(1);
    await customerSelect.selectOption({ label: (await customerOption.innerText()).trim() });
    await page.waitForTimeout(1000);

    // Select the previous month from the return month dropdown.
    const monthSelect = page.locator('select').filter({ has: monthOption });
    await expect(monthSelect).toBeVisible({ timeout: 10000 });
    await monthSelect.selectOption(testMonth);
    await expect(page.getByText(invoiceTitle, { exact: true })).toBeVisible();

    // Check if return was already submitted or submit it now
    const reviewBanner = page.getByText(`Monthly GST Return for ${monthLabel} Under Admin Review`, { exact: false });
    const alreadySubmitted = await reviewBanner.isVisible();

    if (!alreadySubmitted) {
      await page.locator('select').filter({ has: page.locator(`option[value="${returnType}"]`) }).selectOption(returnType);
      // Fill GSTR return form
      const gstinInput = page.locator('input[placeholder*="GSTIN" i], input[maxlength="15"]').first();
      if (await gstinInput.isVisible()) {
        await gstinInput.fill('33AABCT9981K1Z2');
      }

      // Submit Monthly Return
      const submitReturnBtn = page.locator('button').filter({ hasText: /Submit Monthly GST Return/i });
      await expect(submitReturnBtn).toBeVisible({ timeout: 10000 });
      await submitReturnBtn.click();

      // Verify review banner
      await expect(reviewBanner).toBeVisible({ timeout: 15000 });
    }

    // Verify Month Locked badge is shown on Retailer desk
    await expect(page.getByText(/Month Locked \(Return Submitted\)/i)).toBeVisible({ timeout: 10000 });
    await expect(page.getByRole('button', { name: /Attach Customer Invoice/ })).toHaveCount(0);
    await monthSelect.selectOption(openMonth);
    await page.getByRole('button', { name: /Attach Customer Invoice/ }).click();
    await expect(invoiceDate).toHaveAttribute('min', `${openMonth}-01`);
    await invoiceDate.fill(`${testMonth}-01`);
    expect(await invoiceDate.evaluate((input: HTMLInputElement) => input.validity.rangeUnderflow)).toBe(true);
    await page.getByRole('button', { name: 'Cancel', exact: true }).click();

    // -------------------------------------------------------------------------
    // Step 2: Customer (Sailesh) logs in and checks that Month is Locked
    // -------------------------------------------------------------------------
    await page.evaluate(() => { localStorage.clear(); sessionStorage.clear(); });
    await page.context().clearCookies();

    await loginAs(page, 'sailesh');
    await expect(page).toHaveURL(/\/dashboard\/customer/);

    // Click "Manage Monthly Invoices" button to open the invoices desk
    const manageInvoicesBtn = page.locator('button').filter({ hasText: /Manage Monthly Invoices/i });
    if (await manageInvoicesBtn.isVisible()) {
      await manageInvoicesBtn.click();
    } else {
      await page.locator('aside').getByText('My Filings').click();
    }
    await page.waitForTimeout(1000);

    // Verify GST Daily Invoices Desk is present
    await expect(page.getByText('GST Daily Invoices Desk (Month-Wise)')).toBeVisible({ timeout: 10000 });

    const custMonthSelect = page.locator('select').filter({ has: monthOption });
    await expect(custMonthSelect).toBeVisible({ timeout: 10000 });
    await custMonthSelect.selectOption(testMonth);
    await page.waitForTimeout(1500);

    // Verify Customer sees Under Review / Submitted banner
    await expect(page.getByText(`Monthly GST Return for ${monthLabel} Submitted`, { exact: false })).toBeVisible({ timeout: 10000 });

    // Verify Customer sees "Month Locked (Return Submitted)" badge
    await expect(page.getByText(/Month Locked \(Return Submitted\)/i)).toBeVisible({ timeout: 10000 });

    // Verify "+ Upload Daily Invoice" is NOT visible for customer
    await expect(page.getByRole('button', { name: '+ Upload Daily Invoice' })).not.toBeVisible();

    await page.getByRole('button', { name: 'Upload for another month' }).click();
    const uploadMonthPicker = page.getByRole('combobox', { name: 'Invoice month', exact: true });
    const olderDate = new Date(filingDate.getFullYear(), filingDate.getMonth() - 1, 1);
    const olderMonth = `${olderDate.getFullYear()}-${String(olderDate.getMonth() + 1).padStart(2, '0')}`;
    await expect(uploadMonthPicker.locator(`option[value="${testMonth}"]`)).toBeDisabled();
    await expect(uploadMonthPicker.locator(`option[value="${olderMonth}"]`)).toBeEnabled();
    await expect(uploadMonthPicker.locator(`option[value="${openMonth}"]`)).toBeEnabled();
    await uploadMonthPicker.selectOption(olderMonth);
    await expect(invoiceDate).toHaveAttribute('min', `${olderMonth}-01`);
    await uploadMonthPicker.selectOption(openMonth);
    await expect(invoiceDate).toHaveAttribute('min', `${openMonth}-01`);
    await page.getByRole('button', { name: 'Cancel', exact: true }).click();

    // Verify direct upload API call is rejected with HTTP 422
    const sendInvoice = async (month: string) => page.evaluate(async ({ month, invoiceMonth }) => {
      const token = localStorage.getItem('infusetax_jwt_token') || 
                    document.cookie.split('; ').find(row => row.startsWith('infusetax_token='))?.split('=')[1] || '';
      const res = await fetch('/api/v1/customer/invoices/upload', {
        method: 'POST',
        headers: {
          'Content-Type': 'application/json',
          'Authorization': `Bearer ${token}`
        },
        body: JSON.stringify({
          month: month,
          invoice_date: `${invoiceMonth}-01`,
          invoice_title: 'Blocked Daily Invoice',
          invoice_number: 'INV-BLOCKED-99',
          file_url: 'https://example.com/blocked_invoice.pdf'
        })
      });
      const data = await res.json();
      return { status: res.status, data };
    }, { month, invoiceMonth: testMonth });

    const directApiUploadResult = await sendInvoice(testMonth);
    expect(directApiUploadResult.status).toBe(422);
    expect(directApiUploadResult.data.message).toContain('already been submitted');
    const mismatchedUpload = await sendInvoice(openMonth);
    expect(mismatchedUpload.status).toBe(422);
    expect(mismatchedUpload.data.message).toContain('within the selected month');

    // -------------------------------------------------------------------------
    // Step 3: Admin logs in, views All Service Approvals with Wallet Fee
    // -------------------------------------------------------------------------
    await page.evaluate(() => { localStorage.clear(); sessionStorage.clear(); });
    await page.context().clearCookies();

    await loginAs(page, 'distributor');
    await expect(page).toHaveURL(/\/dashboard\/(admin|distributor)/);

    // Click "All Service Approvals" in Admin sidebar
    const allApprovalsNav = page.locator('aside').getByText('All Service Approvals');
    await expect(allApprovalsNav).toBeVisible({ timeout: 10000 });
    await allApprovalsNav.click();

    // Verify Header
    await expect(page.getByText('All Service Approvals (Network Submissions)')).toBeVisible({ timeout: 10000 });

    // Verify Table Headers
    await expect(page.getByText('ARN / Ref')).toBeVisible();
    await expect(page.getByText('Customer / Client')).toBeVisible();
    await expect(page.getByText('Service & Constitution')).toBeVisible();
    await expect(page.getByText('Retailer / Submitter')).toBeVisible();
    await expect(page.getByText('Fee (₹)')).toBeVisible();

    // Locate the row for our submitted Monthly GST Return
    const monthlyReturnRow = page.getByRole('row')
      .filter({ hasText: /Monthly GST Return/i })
      .filter({ hasText: TEST_USERS.sailesh.name })
      .filter({ has: page.getByText(returnType, { exact: true }) });
    await expect(monthlyReturnRow).toBeVisible({ timeout: 10000 });

    // Verify wallet amount is displayed in the table (₹350.00)
    await expect(monthlyReturnRow).toContainText('₹350.00');

    // Click "View & Approve" button
    const viewApproveBtn = monthlyReturnRow.locator('button').filter({ hasText: /View & Approve/i });
    await expect(viewApproveBtn).toBeVisible();
    await viewApproveBtn.click();

    // Verify inspection modal shows Debited Wallet Fee
    await expect(page.getByText('Debited Wallet Fee')).toBeVisible({ timeout: 5000 });
    await expect(page.getByText('₹350.00').first()).toBeVisible({ timeout: 5000 });

    await page.getByRole('button', { name: /Approve & Upload Verified Document/i }).click();
    const approval = page.waitForResponse(response =>
      response.url().endsWith('/api/v1/service-approvals/approve') && response.request().method() === 'POST'
    );
    await page.getByRole('button', { name: 'Confirm Approval & Issue Certificate' }).click();
    const approvalResponse = await approval;
    expect(approvalResponse.ok()).toBeTruthy();
    expect(await approvalResponse.json()).toMatchObject({ status: 'success' });
    await expect(page.getByText(/approved and verified document attached/i)).toBeVisible();
    await page.getByRole('button', { name: /^approved/i }).click();
    await expect(monthlyReturnRow.getByText('APPROVED', { exact: true })).toBeVisible();

    await clearSession();
    await loginAs(page, 'sailesh');
    await page.locator('aside').getByText('My Filings').click();
    await custMonthSelect.selectOption(testMonth);
    await expect(page.getByText(`Monthly GST Return for ${monthLabel} Approved!`, { exact: false })).toBeVisible();
    await expect(page.getByRole('button', { name: '+ Upload Daily Invoice' })).toHaveCount(0);

    await clearSession();
    await loginAs(page, 'retailer');
    await gstFilingNav.click();
    await customerSelect.selectOption({ label: (await customerOption.innerText()).trim() });
    await monthSelect.selectOption(testMonth);
    await expect(page.getByText(`Monthly GST Return for ${monthLabel} Approved!`, { exact: false })).toBeVisible();
    await expect(page.getByRole('button', { name: /Attach Customer Invoice/ })).toHaveCount(0);
  });
  }

});
