import { test, expect } from '@playwright/test';
import { loginAs } from './helpers/auth';

test.describe('05 - Local Environment Healthcheck & API Verifications', () => {
  test('should return 200 OK with PostgreSQL and Redis status from /api/v1/health', async ({ request }) => {
    const response = await request.get('/api/v1/health');
    expect(response.status()).toBe(200);

    const data = await response.json();
    expect(data.status).toBe('ok');
    expect(data.database).toContain('PostgreSQL');
    expect(data.redis).toContain('Redis');
  });

  test('should return 401 Unauthorized when accessing protected endpoint without token', async ({ request }) => {
    const response = await request.get('/api/v1/admin/users');
    expect(response.status()).toBe(401);
  });

  test('marks notifications as read for the signed-in customer', async ({ page }) => {
    await loginAs(page, 'customer');
    const token = await page.evaluate(() => localStorage.getItem('infusetax_jwt_token'));
    expect(token).toBeTruthy();
    const headers = { Authorization: `Bearer ${token}` };

    const response = await page.request.post('/api/v1/notifications/read-all', { headers });
    expect(response.ok()).toBeTruthy();
    expect(await response.json()).toMatchObject({ status: 'success' });

    const notifications = await page.request.get('/api/v1/notifications', { headers });
    expect(notifications.ok()).toBeTruthy();
    expect(await notifications.json()).toMatchObject({ unread_count: 0 });
  });
});
