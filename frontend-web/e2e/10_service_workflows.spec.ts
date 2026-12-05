import { test, expect, type APIRequestContext } from '@playwright/test';
import { loginAs } from './helpers/auth';
import { TEST_USERS } from './fixtures/test-data';

const gstRegistration = (reg_type: string) => ({
  reg_type,
  trade_name: 'Playwright Test Business',
  pan: 'ABCDE1234F',
  documents: { identity: 'e2e-fixture.pdf' },
});
const governmentService = (service_type: string) => ({
  service_type,
  applicant_name: 'Playwright Test Applicant',
  mobile: '9000000010',
});
const services = [
  ...['sole_proprietorship', 'private_limited', 'partnership_llp'].map(type => ({
    name: 'GST registration ' + type, path: '/tax/gst-registration', category: 'gst_registration', payload: gstRegistration(type),
  })),
  ...['GSTR-1', 'GSTR-3B'].map(type => ({
    name: 'GST return ' + type, path: '/tax/gstr-filing', category: 'gstr_filing',
    payload: { gstin: '33AABCT9981K1Z2', turnover: 10000, return_type: type },
  })),
  ...['individual', 'business'].map(type => ({
    name: 'ITR ' + type, path: '/tax/it-filing', category: 'itr',
    payload: { filer_type: type, customer_name: 'Playwright Test Taxpayer', pan: 'ABCDE1234F' },
  })),
  ...['income', 'nativity', 'community', 'first_graduate', 'obc', 'pan_new_pan', 'pan_correction', 'passport_fresh', 'passport_reissue'].map(type => ({
    name: type, path: '/services/esevai/apply', category: 'esevai', payload: governmentService(type),
  })),
  { name: 'Monthly GST return', path: '/retailer/gstr/monthly-submit', category: 'gstr_filing', payload: { gstin: '33AABCT9981K1Z2' }, monthly: true },
  { name: 'Monthly IT return', path: '/retailer/itr/monthly-submit', category: 'itr', payload: {}, monthly: true },
];

async function signIn(request: APIRequestContext, user: keyof typeof TEST_USERS) {
  const { email, password } = TEST_USERS[user];
  const response = await request.post('/api/v1/auth/login', { data: { identifier: email, password } });
  expect(response.ok()).toBeTruthy();
  const { token, user: { id } } = await response.json();
  return { id, headers: { Authorization: `Bearer ${token}` } };
}

test.describe('Service application, approval, rejection, and wallet accounting', () => {
  test.describe.configure({ mode: 'default' });
  for (const [index, service] of services.entries()) {
    test(service.name, async ({ request, browser }) => {
      const retailer = await signIn(request, 'retailer');
      const customer = await signIn(request, 'sailesh');
      const admin = await signIn(request, 'distributor');
      const superAdmin = await signIn(request, 'superadmin');
      const approver = index % 2 ? admin : superAdmin;
      const rejecter = index % 2 ? superAdmin : admin;
      const now = new Date();
      const filingMonth = new Date(now.getFullYear(), now.getMonth() - (service.category === 'itr' ? 4 : 3), 1);
      const month = `${filingMonth.getFullYear()}-${String(filingMonth.getMonth() + 1).padStart(2, '0')}`;
      const payload = 'monthly' in service
        ? { ...service.payload, customer_id: customer.id, month }
        : service.payload;

      const balance = async (headers = retailer.headers) => {
        const response = await request.get('/api/v1/auth/profile', { headers });
        expect(response.ok()).toBeTruthy();
        return Number((await response.json()).user.wallet_balance);
      };
      const adjust = async (amount: number, direction: string) => {
        const response = await request.post('/api/v1/admin/users/adjust-wallet', {
          headers: superAdmin.headers, data: { user_id: retailer.id, amount, direction, remarks: 'Playwright wallet validation' },
        });
        expect(response.ok()).toBeTruthy();
      };
      const apply = (data: object, headers = retailer.headers) =>
        request.post('/api/v1' + service.path, { headers, data });
      const review = (action: string, reference: string, headers: Record<string, string>, remarks = 'Playwright correction required') =>
        request.post('/api/v1/service-approvals/' + action, {
          headers,
          data: { application_id: reference, service_category: service.category, rejection_remarks: remarks },
        });
      const lookup = async (reference: string) => {
        const response = await request.get('/api/v1/service-approvals/list', { headers: admin.headers });
        expect(response.ok()).toBeTruthy();
        return (await response.json()).applications.find((item: { arn: string }) => item.arn === reference);
      };

      const invoiceTitle = 'Monthly filing invoice ' + service.category;
      const invoiceStatus = async () => {
        const response = await request.get('/api/v1/customer/invoices', { headers: customer.headers, params: { month } });
        expect(response.ok()).toBeTruthy();
        const { invoices } = await response.json();
        return invoices.find((invoice: { invoice_title: string }) => invoice.invoice_title === invoiceTitle)?.status;
      };
      if ('monthly' in service) {
        const invoice = await request.post('/api/v1/customer/invoices/upload', {
          headers: customer.headers,
          data: { month, invoice_date: month + '-01', invoice_title: invoiceTitle, file_url: 'https://example.test/invoice.pdf' },
        });
        expect(invoice.ok()).toBeTruthy();
      }

      const initial = await balance();
      const customerBalance = await balance(customer.headers);
      const invalid = await apply({});
      expect(invalid.status()).toBe(422);
      expect(await balance()).toBe(initial);
      if ('monthly' in service || service.category === 'esevai') {
        expect((await apply(payload, customer.headers)).status()).toBe(403);
      }

      await adjust(initial, 'DEBIT');
      try {
        const insufficient = await apply(payload);
        expect(insufficient.status()).toBe(422);
        expect((await insufficient.json()).message).toMatch(/insufficient wallet/i);
        expect(await balance()).toBe(0);
      } finally {
        await adjust(initial, 'CREDIT');
      }

      const created = await apply(payload);
      const application = await created.json();
      expect(created.ok(), application.message).toBeTruthy();
      const reference: string = application.arn || application.ack_number || application.application?.id;
      expect(reference).toBeTruthy();
      const pending = await lookup(reference);
      expect(pending).toMatchObject({ status: 'PENDING_APPROVAL', service_category: service.category });
      const fee = Number(pending.amount);
      expect(fee).toBeGreaterThan(0);
      expect(await balance()).toBeCloseTo(initial - fee, 2);
      if ('monthly' in service) {
        expect(await invoiceStatus()).toBe('FILED');
        expect((await apply(payload)).status()).toBe(409);
        expect(await balance()).toBeCloseTo(initial - fee, 2);
      }

      expect((await review('approve', reference, customer.headers)).status()).toBe(403);
      expect((await request.get('/api/v1/service-approvals/list', { headers: customer.headers })).status()).toBe(403);
      expect((await review('reject', reference, retailer.headers)).status()).toBe(403);
      expect((await review('reject', reference, rejecter.headers, '')).status()).toBe(422);
      const rejectionAttempts = await Promise.all([
        review('reject', reference, rejecter.headers),
        review('reject', reference, rejecter.headers),
      ]);
      expect(rejectionAttempts.map(response => response.status()).sort()).toEqual([200, 409]);
      const rejected = rejectionAttempts.find(response => response.ok())!;
      expect(await rejected.json()).toMatchObject({ approval_status: 'REJECTED', refunded_amount: fee });
      expect(await lookup(reference)).toMatchObject({ status: 'REJECTED', rejection_remarks: 'Playwright correction required' });
      expect((await review('reject', reference, rejecter.headers)).status()).toBe(409);
      expect((await review('approve', reference, approver.headers)).status()).toBe(409);
      expect(await balance()).toBe(initial);
      expect(await balance(customer.headers)).toBe(customerBalance);
      if ('monthly' in service) expect(await invoiceStatus()).toBe('UPLOADED');
      if (service.name === 'Monthly GST return') {
        const page = await browser.newPage({ baseURL: test.info().project.use.baseURL });
        try {
          const monthOption = page.locator(`option[value="${month}"]`);
          await loginAs(page, 'sailesh');
          await page.locator('aside').getByText('My Filings').click();
          await page.locator('select').filter({ has: monthOption }).selectOption(month);
          await expect(page.getByText(/Monthly return for .* Rejected/)).toBeVisible();
          await expect(page.getByRole('button', { name: '+ Upload Daily Invoice' })).toBeVisible();
          await page.evaluate(() => localStorage.clear());
          await page.context().clearCookies();
          await loginAs(page, 'retailer');
          await page.locator('aside').getByText('GST Filing').click();
          const customerSelect = page.locator('select').filter({ hasText: 'Choose Customer' });
          const customerLabel = customerSelect.locator('option').filter({ hasText: TEST_USERS.sailesh.name });
          await customerSelect.selectOption({ label: await customerLabel.innerText() });
          await page.locator('select').filter({ has: monthOption }).selectOption(month);
          await expect(page.getByText('Monthly return rejected. Update the invoices and resubmit.')).toBeVisible();
          await expect(page.getByRole('button', { name: /Submit Monthly GST Return/ })).toBeVisible();
        } finally {
          await page.close();
        }
      }

      // A wallet with exactly the configured fee can submit, leaving zero.
      await adjust(initial - fee, 'DEBIT');
      try {
        const second = await apply(payload);
        const secondApplication = await second.json();
        expect(second.ok(), secondApplication.message).toBeTruthy();
        const secondRef: string = secondApplication.arn || secondApplication.ack_number || secondApplication.application?.id;
        expect(secondRef).toBeTruthy();
        const approved = await review('approve', secondRef, approver.headers);
        expect(approved.ok()).toBeTruthy();
        expect(await lookup(secondRef)).toMatchObject({ status: 'APPROVED' });
        expect((await review('approve', secondRef, approver.headers)).status()).toBe(409);
        expect((await review('reject', secondRef, rejecter.headers)).status()).toBe(409);
        expect(await balance()).toBe(0);
      } finally {
        await adjust(initial - fee, 'CREDIT');
      }
    });
  }
});

test('Retailer PAN and Passport forms persist applications for Admin review', async ({ page }) => {
  await loginAs(page, 'retailer');
  for (const form of [
    { desk: 'Pan Card', nameField: 'Full Name', action: 'Submit PAN Application' },
    { desk: 'Passport', nameField: 'Given Name + Surname', action: 'Submit Passport Application' },
  ]) {
    await page.locator('aside').getByRole('link', { name: form.desk, exact: true }).click();
    await page.getByPlaceholder(form.nameField, { exact: true }).fill('Playwright Test Applicant');
    await page.locator('main input[type="tel"]').fill('9000000010');
    if (form.desk === 'Pan Card') {
      await page.getByPlaceholder('12-digit Aadhaar No.').fill('999999990019');
    } else {
      await page.locator('main input[type="date"]').fill('1990-01-01');
    }
    const submission = page.waitForResponse(response =>
      response.url().endsWith('/api/v1/services/esevai/apply') && response.request().method() === 'POST'
    );
    await page.getByRole('button', { name: form.action }).click();
    const response = await submission;
    expect(response.status()).toBe(201);
    expect(await response.json()).toMatchObject({ status: 'success', application: { status: 'PENDING_APPROVAL' } });
  }
});
