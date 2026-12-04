/**
 * ขั้นชำระเงิน — ประเภทบัตรเมื่อรับด้วย Credit Card (ร้านขอ 4 ธ.ค. 2026)
 *
 * ช่อง "ประเภทบัตร *" โผล่เฉพาะตอนเลือก Credit Card · ไม่เลือกค่าให้เอง · ค้นหาได้ ·
 * ยังไม่เลือก = บันทึกไม่ได้ · เปลี่ยนเป็นวิธีอื่นแล้วช่องหายและค่าถูกล้าง · สรุปก่อนบันทึก
 * และประวัติการรับเงินแสดงประเภทบัตร · ด่านจริงอยู่ที่ API (api/tests/99-payment-card-type)
 *
 *   E2E_BASE_URL=http://127.0.0.1:3010 npx playwright test payment-card-type --project=tablet-1024 --no-deps
 */
import { readFileSync } from 'node:fs';
import { test, expect } from '@playwright/test';

test.use({ storageState: { cookies: [], origins: [] } });

const CASE = JSON.parse(readFileSync(new URL('./fixtures/case-payment.json', import.meta.url), 'utf8'));
const EMPLOYEE = { id: 680, employee_name: 'พนักงานทดสอบ' };
const ACTOR = {
  id: 1, username: 'e2e.sales', displayName: 'พนักงานทดสอบ', roleText: 'Sales',
  roles: ['sales'], perms: ['frontdesk.use'], home: '/', mustChangePassword: false,
};
const META = {
  lists: {
    pay_type: ['ThungNgern', 'BBL', 'Cash', 'Credit Card'],
    pay_type_labels: { ThungNgern: 'ถุงเงิน', BBL: 'BBL', Cash: 'Cash', 'Credit Card': 'Credit Card' },
  },
  employees: [EMPLOYEE], statuses: [], suppliers: [],
  booking: { service_types: [], statuses: [], channels: [], intake_questions: [] },
  today: '2026-12-04', now: '2026-12-04 10:00:00',
};

function reply(route, body, status = 200) {
  const req = route.request();
  const headers = {
    'Access-Control-Allow-Origin': req.headers().origin || '*',
    'Access-Control-Allow-Credentials': 'true',
    'Access-Control-Allow-Headers': req.headers()['access-control-request-headers'] || 'Content-Type',
    'Access-Control-Allow-Methods': 'GET, POST, PUT, DELETE, OPTIONS',
  };
  if (req.method() === 'OPTIONS') return route.fulfill({ status: 204, headers });
  return route.fulfill({ status, contentType: 'application/json', headers, body: JSON.stringify(body) });
}

async function openPayment(page) {
  const state = {
    ...CASE,
    processes: {
      ...CASE.processes,
      sales: {
        ...CASE.processes.sales, status: 'completed', stored: 1, missing: [],
        started_at: '2026-12-04 10:00:00', completed_at: '2026-12-04 10:00:00',
      },
    },
  };
  const posts = [];
  await page.route('**/api/**', async (route) => {
    const req = route.request();
    const p = new URL(req.url()).pathname;
    if (p.endsWith('/api/auth/me')) return reply(route, ACTOR);
    if (p.endsWith('/api/meta')) return reply(route, META);
    if (p.endsWith(`/api/cases/${CASE.id}`)) return reply(route, state);
    if (p.endsWith('/api/payments') && req.method() === 'POST') {
      const body = req.postDataJSON();
      posts.push(body);
      const amount = Number(body.amount);
      state.paid = Number(state.paid) + amount;
      state.balance = Math.max(0, Number(state.balance) - amount);
      state.payments = [{
        id: 9100 + posts.length, amount, kind: body.kind, method: body.method, card_type: body.card_type || null,
        paid_at: '2026-12-04 10:00:00', received_by_name: EMPLOYEE.employee_name, cancelled_at: null,
      }, ...(state.payments || [])];
      return reply(route, { id: 9100 + posts.length });
    }
    return reply(route, []);
  });
  await page.goto(`/cases/detail/?id=${CASE.id}&step=payment`);
  await expect(page.getByRole('heading', { name: 'รับเงินเข้ามาใหม่' })).toBeVisible({ timeout: 30_000 });
  return { posts };
}

const saveButton = (page) => page.locator('.pay-actions button[type="submit"]');
const cardField = (page) => page.locator('.card-type-field');
const dialog = (page) => page.locator('.modal');

test('Credit Card → ต้องเลือกประเภทบัตร · ค้นหาได้ · สรุปและประวัติแสดงประเภทบัตร', async ({ page }) => {
  const { posts } = await openPayment(page);
  await page.locator('.sel-trigger').filter({ hasText: 'เลือกพนักงาน' }).click();
  await page.getByRole('option', { name: EMPLOYEE.employee_name }).click();

  await expect(cardField(page)).toHaveCount(0);
  await page.getByRole('button', { name: 'Credit Card' }).click();
  await expect(cardField(page)).toBeVisible();
  await expect(cardField(page)).toContainText('ประเภทบัตร *');
  await expect(cardField(page).locator('.sel-trigger')).toContainText('เลือกประเภทบัตร');
  await expect(saveButton(page)).toBeDisabled();
  await expect(page.locator('.pay-actions')).toContainText('ประเภทบัตร');
  await page.screenshot({ path: 'e2e/report/card-type-empty.png', fullPage: false });

  await cardField(page).locator('.sel-trigger').click();
  await page.getByLabel('ค้นหาในรายการ').fill('jcb');
  await expect(page.getByRole('option')).toHaveCount(1);
  await page.screenshot({ path: 'e2e/report/card-type-search.png', fullPage: false });
  await page.getByRole('option', { name: 'JCB' }).click();
  await expect(saveButton(page)).toBeEnabled();

  /* เปลี่ยนเป็นเงินสด — ช่องหาย ค่าถูกล้าง · กลับมาบัตรต้องเลือกใหม่ */
  await page.getByRole('button', { name: 'Cash', exact: true }).click();
  await expect(cardField(page)).toHaveCount(0);
  await page.getByRole('button', { name: 'Credit Card' }).click();
  await expect(cardField(page).locator('.sel-trigger')).toContainText('เลือกประเภทบัตร');

  await cardField(page).locator('.sel-trigger').click();
  await page.getByLabel('ค้นหาในรายการ').fill('pending');
  await page.getByRole('option', { name: /Pending Verification/ }).click();

  await saveButton(page).click();
  await expect(dialog(page)).toContainText('ประเภทบัตร');
  await expect(dialog(page)).toContainText('ไม่ทราบประเภทบัตร (Pending Verification)');
  await page.screenshot({ path: 'e2e/report/card-type-confirm.png', fullPage: false });
  await dialog(page).getByRole('button', { name: /^ยืนยันบันทึก/ }).click();

  await expect.poll(() => posts.length).toBe(1);
  expect([posts[0].method, posts[0].card_type]).toEqual(['Credit Card', 'PENDING']);
  await expect(page.locator('.pay-feed')).toContainText('Credit Card · ไม่ทราบประเภทบัตร (Pending Verification)');
  await expect(cardField(page).locator('.sel-trigger')).toContainText('เลือกประเภทบัตร');
});

test('เงินสดไม่มีช่องประเภทบัตร และไม่ส่งประเภทบัตร', async ({ page }) => {
  const { posts } = await openPayment(page);
  await page.locator('.sel-trigger').filter({ hasText: 'เลือกพนักงาน' }).click();
  await page.getByRole('option', { name: EMPLOYEE.employee_name }).click();
  await page.getByRole('button', { name: 'Cash', exact: true }).click();
  await expect(cardField(page)).toHaveCount(0);
  await saveButton(page).click();
  await expect(dialog(page)).not.toContainText('ประเภทบัตร');
  await dialog(page).getByRole('button', { name: /^ยืนยันบันทึก/ }).click();
  await expect.poll(() => posts.length).toBe(1);
  expect(posts[0].card_type).toBe('');
});
