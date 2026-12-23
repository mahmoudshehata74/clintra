import { test, expect, type Browser, type Page } from '../../web/node_modules/@playwright/test/index.mjs';
import { shotDirectory } from '../../web/e2e/browserArtifacts';
import { execFileSync } from 'node:child_process';
import { createHmac, randomUUID } from 'node:crypto';
import { fileURLToPath } from 'node:url';

const api = fileURLToPath(new URL('../../api/', import.meta.url));
const shots = shotDirectory('e2e/admin-shots');
type Fixture = { id: string; email: string; password: string; recovery: string };
function command(action: string, id = '', extra = '') {
  return JSON.parse(execFileSync('php', [api + 'scripts/panel-test-fixtures.php', action, id, extra], {
    cwd: api, env: { ...process.env, APP_ENV: 'testing', DB_DATABASE: 'clintra_test' }, encoding: 'utf8',
  }));
}
function forwardedFor(id: string) {
  return { 'X-Forwarded-For': `2001:db8:${id.replaceAll('-', '').slice(0, 24).match(/.{4}/g)!.join(':')}` };
}
/** RFC 6238 from the base32 key the enrolment page shows, independent of the server. */
function totp(base32: string, offset = 0): string {
  const alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
  let bits = '';
  for (const character of base32) bits += alphabet.indexOf(character).toString(2).padStart(5, '0');
  const key = Buffer.from(bits.match(/.{8}/g)!.map((byte) => parseInt(byte, 2)));
  const counter = Buffer.alloc(8);
  counter.writeBigUInt64BE(BigInt(Math.floor(Date.now() / 30000) + offset));
  const mac = createHmac('sha1', key).update(counter).digest();
  const start = mac[19] & 15;
  return String((mac.readUInt32BE(start) & 0x7fffffff) % 1000000).padStart(6, '0');
}
async function signIn(page: Page, who: Fixture) {
  await page.goto('/panel/sign-in');
  await page.getByLabel('البريد الإلكتروني', { exact: true }).fill(who.email);
  await page.getByLabel('كلمة السر', { exact: true }).fill(who.password);
  await page.getByLabel('كود التحقق', { exact: true }).fill(who.recovery);
  await page.getByRole('button', { name: 'تسجيل الدخول', exact: true }).click();
  await expect(page).toHaveURL(/panel\/admin-log$/);
}
async function stepUp(page: Page, form: ReturnType<Page['locator']>, button: string, who: Fixture) {
  await form.getByRole('button', { name: button, exact: true }).click();
  const dialog = form.locator('dialog');
  await expect(dialog).toBeVisible();
  await dialog.getByLabel('كود التحقق', { exact: true }).fill(command('otp', who.id).otp);
  await dialog.getByRole('button', { name: 'تأكيد', exact: true }).click();
}
async function openAdmins(page: Page) {
  // In the account menu (a disclosure on narrow screens), next to the password change.
  if (page.viewportSize()!.width <= 640) await page.locator('.mobile-account summary').click();
  await page.getByRole('link', { name: 'المسؤولين', exact: true }).filter({ visible: true }).click();
}
async function shot(page: Page, name: string) {
  await page.evaluate(() => document.fonts.ready);
  await page.screenshot({ path: `${shots}/n8-${test.info().project.name}-${name}.png`, fullPage: true });
  expect(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth)).toBe(true);
}
/** The new admin opens the link on their own device: no panel session, their own address. */
async function enrolPage(browser: Browser, link: string) {
  const context = await browser.newContext({ extraHTTPHeaders: forwardedFor(randomUUID()), viewport: test.info().project.use.viewport });
  const page = await context.newPage();
  await page.goto(link);
  await expect(page.getByLabel('رمز الرابط', { exact: true })).not.toHaveValue('');
  // The token left the address bar (and history) as soon as the page read it.
  expect(new URL(page.url()).hash).toBe('');
  await page.getByRole('button', { name: 'متابعة', exact: true }).click();
  return { context, page };
}
async function createAlone(page: Page, email: string): Promise<string> {
  await signIn(page, fixture);
  await openAdmins(page);
  await expect(page.getByRole('heading', { name: 'إضافة مسؤول', exact: true })).toBeVisible();
  const form = page.locator('form').filter({ has: page.getByLabel('الاسم', { exact: true }) });
  await form.getByLabel('البريد الإلكتروني', { exact: true }).fill(email);
  await form.getByLabel('الاسم', { exact: true }).fill('مسؤول جديد');
  await stepUp(page, form, 'إضافة المسؤول', fixture);
  await expect(page.getByRole('heading', { name: 'رابط التفعيل جاهز', exact: true })).toBeVisible();
  created.push(command('find-admin', fixture.id, email).id);
  return (await page.locator('[data-minted-code]').textContent())!.trim();
}

let fixture: Fixture;
let others: string[] = [];
let created: string[] = [];
test.beforeEach(async ({ context }) => {
  fixture = command('create');
  created = [];
  others = [];
  await context.setExtraHTTPHeaders(forwardedFor(fixture.id));
});
test.afterEach(() => {
  for (const id of created) command('inactive', id);
  if (others.length) command('restore', fixture.id, JSON.stringify(others));
  command('retire', fixture.id);
});

test('create-enrol-sign-in', async ({ page, browser }) => {
  others = command('solo', fixture.id).others;
  const email = `b4-${randomUUID()}@example.invalid`;
  const link = await createAlone(page, email);
  expect(link).toMatch(/\/enrol#[A-Za-z0-9_-]{43}$/);
  await shot(page, 'enrolment-link');
  const { context, page: enrol } = await enrolPage(browser, link);
  await expect(enrol.getByRole('img', { name: 'كود QR لتطبيق التحقق' })).toBeVisible();
  const secret = (await enrol.locator('[data-enrol-secret]').textContent())!.trim();
  await shot(enrol, 'enrol-form');
  await enrol.getByLabel('كلمة السر', { exact: true }).fill('Chosen-panel-password-1');
  await enrol.getByLabel('كرّر كلمة السر', { exact: true }).fill('Chosen-panel-password-1');
  await enrol.getByLabel('كود التحقق من التطبيق', { exact: true }).fill(totp(secret));
  await enrol.getByRole('button', { name: 'تفعيل الحساب', exact: true }).click();
  await expect(enrol.locator('[data-recovery-codes] li')).toHaveCount(10);
  await shot(enrol, 'enrol-done');
  await enrol.getByRole('link', { name: 'تسجيل الدخول', exact: true }).click();
  await enrol.getByLabel('البريد الإلكتروني', { exact: true }).fill(email);
  await enrol.getByLabel('كلمة السر', { exact: true }).fill('Chosen-panel-password-1');
  // The enrolment used the current step; the next one signs in.
  await enrol.getByLabel('كود التحقق', { exact: true }).fill(totp(secret, 1));
  await enrol.getByRole('button', { name: 'تسجيل الدخول', exact: true }).click();
  await expect(enrol).toHaveURL(/panel\/admin-log$/);
  await expect(enrol.locator(`[data-new-admin="${created[0]}"]`)).toContainText('اتضاف مسؤول جديد');
  await shot(enrol, 'home-notice');
  await context.close();
});

test('enrolment-link-reuse-refused', async ({ page, browser }) => {
  others = command('solo', fixture.id).others;
  const link = await createAlone(page, `b4-${randomUUID()}@example.invalid`);
  const first = await enrolPage(browser, link);
  const secret = (await first.page.locator('[data-enrol-secret]').textContent())!.trim();
  await first.page.getByLabel('كلمة السر', { exact: true }).fill('Chosen-panel-password-1');
  await first.page.getByLabel('كرّر كلمة السر', { exact: true }).fill('Chosen-panel-password-1');
  await first.page.getByLabel('كود التحقق من التطبيق', { exact: true }).fill(totp(secret));
  await first.page.getByRole('button', { name: 'تفعيل الحساب', exact: true }).click();
  await expect(first.page.locator('[data-recovery-codes] li')).toHaveCount(10);
  await first.context.close();
  const again = await enrolPage(browser, link);
  await expect(again.page.getByRole('alert')).toHaveText('الرابط ده اتستخدم قبل كده');
  await expect(again.page.locator('[data-enrol-secret]')).toHaveCount(0);
  await shot(again.page, 'enrol-reused');
  await again.context.close();
});

test('expired-enrolment-link-refused', async ({ page, browser }) => {
  others = command('solo', fixture.id).others;
  const link = await createAlone(page, `b4-${randomUUID()}@example.invalid`);
  command('expire-enrolment', fixture.id, created[0]);
  const { context, page: enrol } = await enrolPage(browser, link);
  await expect(enrol.getByRole('alert')).toHaveText('الرابط ده خلص، اطلب رابط جديد من المسؤول');
  await expect(enrol.locator('[data-enrol-secret]')).toHaveCount(0);
  await context.close();
});

test('two-admin-approval', async ({ page, browser }) => {
  const approver: Fixture = command('create');
  try {
    const email = `b4-${randomUUID()}@example.invalid`;
    await signIn(page, fixture);
    await openAdmins(page);
    await expect(page.locator('[data-approval-needed]')).toBeVisible();
    const form = page.locator('form').filter({ has: page.getByLabel('الاسم', { exact: true }) });
    await form.getByLabel('البريد الإلكتروني', { exact: true }).fill(email);
    await form.getByLabel('الاسم', { exact: true }).fill('مسؤول بموافقة');
    await stepUp(page, form, 'طلب إضافة المسؤول', fixture);
    await expect(page.locator('.notice[role="status"]')).toHaveText('طلب إضافة المسؤول مستني موافقة مسؤول تاني');
    const own = page.locator('[data-admin-request]').filter({ hasText: email });
    await expect(own).toContainText('مستني موافقة مسؤول تاني');
    await expect(own.getByRole('button', { name: 'الموافقة', exact: true })).toHaveCount(0);
    await shot(page, 'admin-request-pending');

    const second = await browser.newContext({ extraHTTPHeaders: forwardedFor(approver.id), viewport: test.info().project.use.viewport });
    const approverPage = await second.newPage();
    await signIn(approverPage, approver);
    await openAdmins(approverPage);
    const request = approverPage.locator('[data-admin-request]').filter({ hasText: email });
    await stepUp(approverPage, request.locator('form'), 'الموافقة', approver);
    await expect(approverPage.getByRole('heading', { name: 'رابط التفعيل جاهز', exact: true })).toBeVisible();
    const link = (await approverPage.locator('[data-minted-code]').textContent())!.trim();
    const createdAdmin = command('find-admin', fixture.id, email);
    created.push(createdAdmin.id);
    expect(createdAdmin.created_by).toBe(fixture.id);
    expect(createdAdmin.approved_by).toBe(approver.id);
    await second.close();

    const { context, page: enrol } = await enrolPage(browser, link);
    const secret = (await enrol.locator('[data-enrol-secret]').textContent())!.trim();
    await enrol.getByLabel('كلمة السر', { exact: true }).fill('Approved-panel-password-1');
    await enrol.getByLabel('كرّر كلمة السر', { exact: true }).fill('Approved-panel-password-1');
    await enrol.getByLabel('كود التحقق من التطبيق', { exact: true }).fill(totp(secret));
    await enrol.getByRole('button', { name: 'تفعيل الحساب', exact: true }).click();
    await expect(enrol.locator('[data-recovery-codes] li')).toHaveCount(10);
    await context.close();
    await page.goto('/panel/admin-log');
    await expect(page.locator(`[data-new-admin="${createdAdmin.id}"]`)).toContainText('ووافق');
  } finally {
    command('retire', approver.id);
  }
});
