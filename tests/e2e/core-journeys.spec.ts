import { expect, test, type Page, type Response } from '@playwright/test';
import { readFileSync } from 'node:fs';
import AxeBuilder from '@axe-core/playwright';

const schoolSlug = 'e2e-school';
const adminNationalId = '9000000001';
const adminPassword = 'Manager-E2E-Password-2026!';
const schoolManagerName = 'E2E School Manager';
const parentName = 'E2E Journey Parent';
const parentNationalId = '1000000001';
const parentPhone = '09120000001';
const childName = 'E2E Journey Student';
const childNationalId = '2000000002';
const childNumber = 'E2E-STUDENT-2002';
const parentPassword = 'Guardian-E2E-Password-2026!';
const childPassword = 'Student-E2E-Password-2026!';

async function waitForOtpRequest(page: Page, purpose: string, trigger: () => Promise<void>) {
  const responsePromise = page.waitForResponse((response: Response) =>
    response.url().includes('/api/auth/otp/request') &&
    response.request().method() === 'POST' &&
    response.status() === 201,
  );
  await trigger();
  const response = await responsePromise;
  const payload = await response.json();
  expect(payload.debug_code, `local OTP must be returned for ${purpose} browser tests`).toMatch(/^\d{6}$/);
  return payload as { challenge_id: string; debug_code: string };
}

async function login(page: Page, identifier: string, password: string) {
  await page.getByLabel('کد ملی یا شناسه دانش‌آموزی').fill(identifier);
  await page.getByLabel('رمز عبور', { exact: true }).fill(password);
  await page.getByRole('button', { name: 'ورود امن' }).click();
}

async function navigateToPage(page: Page, label: string) {
  const heading = await page.locator('.topbar h1').textContent().catch(() => '');
  if (heading?.trim() !== 'نمای کلی') {
    await page.locator('.sidebar nav .nav-item').filter({ hasText: 'نمای کلی' }).click();
  }
  const quickLink = page.locator('.quick-link').filter({ hasText: label });
  await expect(quickLink).toBeVisible();
  await quickLink.click();
}

async function recoverPassword(page: Page, phone: string, nationalId: string, password: string) {
  await page.getByRole('button', { name: 'فراموشی رمز عبور' }).click();
  await page.getByLabel('شماره موبایل ثبت‌شده').fill(phone);
  const otp = await waitForOtpRequest(page, 'password_reset', async () => {
    await page.getByRole('button', { name: 'ارسال کد بازیابی' }).click();
  });
  await page.getByLabel('کد پیامک‌شده').fill(otp.debug_code);
  await page.getByRole('button', { name: 'تأیید کد' }).click();
  await page.getByLabel('کد ملی (اگر شماره برای چند حساب مشترک است)').fill(nationalId);
  await page.getByLabel('رمز جدید (حداقل ۱۲ نویسه)').fill(password);
  await page.getByLabel('تکرار رمز جدید').fill(password);
  await page.getByRole('button', { name: 'تنظیم رمز جدید' }).click();
  await expect(page.getByRole('heading', { name: 'ورود به سامانه' })).toBeVisible();
}

test('mobile-first shell works at narrow phone widths and keeps every allowed page reachable', async ({ page }) => {
  await page.setViewportSize({ width: 390, height: 844 });
  await page.goto('/');
  await expect(page.getByRole('heading', { name: 'ورود به سامانه' })).toBeVisible();
  for (const width of [390, 320]) {
    await page.setViewportSize({ width, height: 844 });
    const noHorizontalPageOverflow = await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth + 1);
    expect(noHorizontalPageOverflow, `no document-level horizontal overflow at ${width}px`).toBeTruthy();
  }

  await login(page, adminNationalId, adminPassword);
  await expect(page.getByRole('heading', { name: 'نمای کلی' })).toBeVisible();
  const bottomNav = page.getByRole('navigation', { name: 'میانبرهای اصلی' });
  await expect(bottomNav).toBeVisible();
  await expect(bottomNav.getByRole('button')).toHaveCount(5);
  for (const width of [390, 320]) {
    await page.setViewportSize({ width, height: 844 });
    const noHorizontalPageOverflow = await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth + 1);
    expect(noHorizontalPageOverflow, `no document-level horizontal overflow at ${width}px after login`).toBeTruthy();
  }
  const moreButton = bottomNav.getByRole('button', { name: 'بیشتر' });
  await moreButton.click();
  const menu = page.getByRole('dialog', { name: 'همهٔ بخش‌ها' });
  await expect(menu).toBeVisible();
  await expect(page.locator('body')).toHaveCSS('overflow', 'hidden');
  const menuClose = menu.getByRole('button', { name: 'بستن فهرست' });
  const menuLogout = menu.getByRole('button', { name: 'خروج' });
  await expect(menuClose).toBeFocused();
  await page.keyboard.press('Shift+Tab');
  await expect(menuLogout).toBeFocused();
  await page.keyboard.press('Tab');
  await expect(menuClose).toBeFocused();
  await expect(menu.getByRole('navigation', { name: 'همهٔ صفحات' }).getByRole('button')).toHaveCount(await page.locator('.sidebar nav .nav-item').count());
  await page.keyboard.press('Escape');
  await expect(menu).toHaveCount(0);
  await expect(moreButton).toBeFocused();
  await moreButton.click();
  await menu.getByRole('button', { name: 'دانش‌آموزان' }).click();
  await expect(page.locator('.topbar h1')).toHaveText('دانش‌آموزان');
  await expect(menu).toHaveCount(0);

  // Every role-visible page must remain discoverable and must not widen the phone viewport.
  const pageIds = await page.locator('.sidebar nav .nav-item').evaluateAll(elements => elements.map(element => element.getAttribute('data-page')).filter(Boolean));
  for (const pageId of pageIds) {
    await bottomNav.getByRole('button', { name: 'بیشتر' }).click();
    const pageMenu = page.getByRole('dialog', { name: 'همهٔ بخش‌ها' });
    await pageMenu.locator(`[data-page="${pageId}"]`).click();
    await expect(page.locator(`.sidebar nav [data-page="${pageId}"]`)).toHaveAttribute('aria-current', 'page');
    await page.waitForTimeout(40);
    const routeHasNoHorizontalOverflow = await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth + 1);
    expect(routeHasNoHorizontalOverflow, `page ${pageId} must not overflow the 390px viewport`).toBeTruthy();
  }
  const touchTargets = await page.locator('.mobile-bottom-nav button, .mobile-nav-trigger').evaluateAll(elements =>
    elements.map(element => {
      const rect = element.getBoundingClientRect();
      return { width: rect.width, height: rect.height };
    }),
  );
  expect(touchTargets.every(target => target.width >= 44 && target.height >= 44)).toBeTruthy();
});

test('registration approval, account recovery, messaging, assignments, exams, and payment work end-to-end in the browser', async ({ page }) => {
  await page.goto('/');

  // Public family registration and OTP verification.
  await page.getByRole('button', { name: 'ثبت‌نام خانواده' }).click();
  await page.getByLabel('شماره موبایل والد/سرپرست').fill(parentPhone);
  const registrationOtp = await waitForOtpRequest(page, 'guardian_registration', async () => {
    await page.getByRole('button', { name: 'ارسال کد تأیید' }).click();
  });
  await page.getByLabel('کد پیامک').fill(registrationOtp.debug_code);
  await page.getByRole('button', { name: 'تأیید شماره' }).click();
  await page.locator('[name="organization_slug"]').fill(schoolSlug);
  await page.locator('[name="parent_name"]').fill(parentName);
  await page.locator('[name="parent_nid"]').fill(parentNationalId);
  await page.locator('[name="student_0_first"]').fill('E2E Journey');
  await page.locator('[name="student_0_last"]').fill('Student');
  await page.locator('[name="student_0_nid"]').fill(childNationalId);
  await page.locator('[name="student_0_number"]').fill(childNumber);
  await page.locator('[name="student_0_grade"]').fill('grade-7');
  await page.locator('[name="second_name"]').fill('E2E Second Parent');
  await page.locator('[name="second_nid"]').fill('3000000003');
  await page.locator('[name="second_phone"]').fill('09120000003');
  const submittedRegistration = page.waitForResponse(response =>
    response.url().endsWith('/api/registrations/family') && response.request().method() === 'POST' && response.status() === 201,
  );
  await page.getByRole('button', { name: 'ثبت درخواست برای بررسی مدرسه' }).click();
  const registrationResult = await (await submittedRegistration).json();
  expect(registrationResult.status).toBe('pending_school_review');
  expect(registrationResult.family_id).toMatch(/^[0-9A-HJKMNP-TV-Z]{26}$/);
  await page.goto('/');

  // School manager reviews and approves the family in the UI.
  await login(page, adminNationalId, adminPassword);
  await expect(page.getByRole('heading', { name: 'نمای کلی' })).toBeVisible();
  await navigateToPage(page, 'درخواست‌های ثبت‌نام');
  const registrationCard = page.locator('article.list-item').filter({ hasText: parentName });
  await expect(registrationCard).toBeVisible();
  await registrationCard.getByRole('button', { name: 'تأیید' }).click();
  await expect(registrationCard).toHaveCount(0);

  // Recover the new guardian account through the OTP browser flow.
  await page.getByTitle('خروج').click();
  await recoverPassword(page, parentPhone, parentNationalId, parentPassword);
  await login(page, parentNationalId, parentPassword);
  await expect(page.getByRole('heading', { name: 'نمای کلی' })).toBeVisible();

  // Connect the required parent bot activation using the UI-issued one-time link and signed webhook.
  await navigateToPage(page, 'اتصال ربات');
  const linkResponsePromise = page.waitForResponse(response =>
    response.url().endsWith('/api/bots/link') && response.request().method() === 'POST' && response.status() === 200,
  );
  await page.getByRole('button', { name: 'ساخت کد اتصال' }).click();
  const linkPayload = await (await linkResponsePromise).json();
  expect(linkPayload.link_code).toMatch(/^[A-Za-z0-9_-]{24,80}$/);
  const orgId = await page.evaluate(() => sessionStorage.getItem('schoolyar.organization'));
  const webhookResponse = await page.evaluate(async ({ organizationId, code }) => {
    const result = await fetch(`/api/bots/webhook/${organizationId}/telegram`, {
      method: 'POST',
      headers: { 'Content-Type': 'application/json', 'X-Bot-Webhook-Secret': 'e2e-local-webhook-secret' },
      body: JSON.stringify({ message: { chat: { id: 'e2e-parent-chat' }, text: `/start ${code}` } }),
    });
    return { status: result.status, body: await result.json() };
  }, { organizationId: orgId, code: linkPayload.link_code });
  expect(webhookResponse.status).toBe(200);
  await page.reload();
  await expect(page.getByRole('heading', { name: 'نمای کلی' })).toBeVisible();

  // Guardian reads the role-scoped course and submits the assignment for the approved child.
  await navigateToPage(page, 'دوره و محتوای آموزشی');
  const courseCard = page.locator('article.list-item').filter({ hasText: 'E2E Grade Seven Course' });
  await expect(courseCard).toBeVisible();
  await courseCard.getByRole('button', { name: 'باز کردن دوره' }).click();
  await expect(page.getByRole('heading', { name: 'E2E Grade Seven Course' })).toBeVisible();
  await page.getByPlaceholder('پاسخ خود را بنویسید یا فایل پیوست کنید…').fill('Browser submitted assignment response.');
  await page.getByRole('button', { name: 'ارسال پاسخ' }).click();
  await expect(page.getByRole('status')).toContainText('پاسخ و پیوست‌های تکلیف ارسال شد.');
  await page.getByRole('button', { name: 'بستن دوره' }).click();

  // Reset the student account using the same phone plus the child's national ID, then complete an exam.
  await page.getByTitle('خروج').click();
  await recoverPassword(page, parentPhone, childNationalId, childPassword);
  await login(page, childNationalId, childPassword);
  await expect(page.getByRole('heading', { name: 'نمای کلی' })).toBeVisible();

  // Student-to-teacher conversation: search, select, create, and send from the UI.
  await navigateToPage(page, 'گفت‌وگوها');
  await page.getByRole('button', { name: /گفت‌وگوی جدید/ }).click();
  await page.getByPlaceholder('نام کاربر').fill(schoolManagerName);
  const schoolManagerChoice = page.locator('label.check-line').filter({ hasText: schoolManagerName }).last();
  await expect(schoolManagerChoice).toBeVisible();
  await schoolManagerChoice.locator('input').check();
  await page.getByRole('button', { name: 'ایجاد گفت‌وگو' }).click();
  await page.getByPlaceholder('پیام خود را بنویسید…').fill('Browser conversation journey message.');
  await page.getByRole('button', { name: 'ارسال ←' }).click();
  await expect(page.locator('.message-thread')).toContainText('Browser conversation journey message.');

  await navigateToPage(page, 'آزمون‌ها');
  const examCard = page.locator('article.list-item').filter({ hasText: 'E2E Grade Seven Exam' });
  await expect(examCard).toBeVisible();
  await examCard.getByRole('button', { name: 'شروع آزمون' }).click();
  const examDialog = page.getByRole('dialog', { name: /آزمون: E2E Grade Seven Exam/ });
  await expect(examDialog).toBeVisible();
  await examDialog.getByLabel('4').check();
  await examDialog.getByRole('button', { name: 'مرور پاسخ‌ها' }).click();
  await examDialog.getByRole('button', { name: 'ثبت نهایی پاسخ‌نامه' }).click();
  await expect(examDialog.getByText('پاسخ‌نامه ثبت شد')).toBeVisible();
  await examDialog.getByRole('button', { name: 'بستن' }).click();

  // The manager issues an invoice through the UI; a local mock Zibal provider settles it via callback.
  await page.getByTitle('خروج').click();
  await login(page, adminNationalId, adminPassword);
  await expect(page.getByRole('heading', { name: 'نمای کلی' })).toBeVisible();
  await navigateToPage(page, 'مالی و پرداخت');
  await page.getByRole('button', { name: 'صدور صورتحساب' }).click();
  const invoiceDialog = page.getByRole('dialog', { name: 'صدور صورتحساب' });
  await invoiceDialog.getByLabel('جست‌وجوی دانش‌آموز').fill(childNumber);
  const studentSelect = invoiceDialog.locator('select[name="student_id"]');
  const matchingStudentOption = studentSelect.locator('option').filter({ hasText: childNumber });
  await expect(matchingStudentOption).toHaveCount(1);
  await studentSelect.selectOption((await matchingStudentOption.getAttribute('value')) || '');
  await invoiceDialog.getByLabel('عنوان').fill('E2E Journey Invoice');
  await invoiceDialog.getByLabel('مبلغ (تومان)').fill('1250');
  const invoiceCreated = page.waitForResponse(response =>
    response.url().endsWith('/api/invoices') && response.request().method() === 'POST' && response.status() === 201,
  );
  await invoiceDialog.getByRole('button', { name: 'صدور صورتحساب' }).click();
  const invoicePayload = await (await invoiceCreated).json();
  const invoiceId = invoicePayload.invoice?.id || invoicePayload.id;
  expect(invoiceId).toBeTruthy();

  await page.getByTitle('خروج').click();
  await login(page, parentNationalId, parentPassword);
  await expect(page.getByRole('heading', { name: 'نمای کلی' })).toBeVisible();
  await navigateToPage(page, 'مالی و پرداخت');
  const invoiceRow = page.locator('tr').filter({ hasText: 'E2E Journey Invoice' });
  await expect(invoiceRow).toBeVisible();
  let checkoutPayload: any;
  await page.route('**/api/payments/invoices/*/checkout', async route => {
    const original = route.request();
    const requestHeaders = original.headers();
    const backendResponse = await page.request.post(original.url(), {
      data: original.postDataJSON(),
      headers: {
        Accept: 'application/json',
        'Content-Type': 'application/json',
        Authorization: requestHeaders.authorization || '',
        'X-Organization-ID': requestHeaders['x-organization-id'] || '',
        'X-Organization-Role': requestHeaders['x-organization-role'] || '',
        'Idempotency-Key': requestHeaders['idempotency-key'] || '',
      },
    });
    expect(backendResponse.status()).toBe(200);
    checkoutPayload = await backendResponse.json();
    await route.fulfill({ status: backendResponse.status(), contentType: 'application/json', body: JSON.stringify(checkoutPayload) });
  });
  await page.route('https://gateway.zibal.ir/start/**', async route => {
    const trackId = new URL(route.request().url()).pathname.split('/').pop();
    const callbackUrl = `http://127.0.0.1:8080/api/payments/zibal/${checkoutPayload.payment_id}/callback?trackId=${trackId}`;
    await route.fulfill({ status: 302, headers: { location: callbackUrl } });
  });
  await invoiceRow.getByRole('button', { name: 'زیبال' }).click({ noWaitAfter: true });
  await expect.poll(() => checkoutPayload?.payment_id).toBeTruthy();
  expect(checkoutPayload.redirect_url).toContain('gateway.zibal.ir/start/');
  await expect(page).toHaveURL(/payment=success/);
  await page.reload();
  const paidInvoicesResponse = page.waitForResponse(response => response.url().includes('/api/invoices?') && response.request().method() === 'GET' && response.status() === 200);
  await navigateToPage(page, 'مالی و پرداخت');
  const paidInvoicesPayload = await (await paidInvoicesResponse).json();
  expect(paidInvoicesPayload.data.some((invoice: Row) => invoice.id === invoiceId && invoice.status === 'paid')).toBe(true);
  const paidInvoiceRow = page.locator('tr').filter({ hasText: 'E2E Journey Invoice' });
  await expect(paidInvoiceRow).toBeVisible();
  await expect(paidInvoiceRow).toContainText('پرداخت‌شده');
});

test('school manager grants message moderation as a scoped membership capability and the moderator sees only the report queue', async ({ page }) => {
  await page.goto('/');
  await login(page, adminNationalId, adminPassword);
  await expect(page.getByRole('heading', { name: 'نمای کلی' })).toBeVisible();
  await navigateToPage(page, 'کاربران و نقش‌ها');

  const moderatorRow = page.locator('tr').filter({ hasText: 'E2E Moderator' });
  await expect(moderatorRow).toBeVisible();
  await moderatorRow.getByRole('button', { name: 'ویرایش' }).click();
  await page.getByRole('checkbox', { name: /ناظر پیام‌های گزارش‌شده/ }).check();
  await page.getByRole('button', { name: 'ذخیره', exact: true }).click();
  await expect(page.getByText('نقش و مجوز به‌روزرسانی شد.')).toBeVisible();
  await expect(page.locator('tr').filter({ hasText: 'E2E Moderator' })).toContainText('ناظر پیام‌های گزارش‌شده');

  await page.getByTitle('خروج').click();
  await login(page, '9000000003', 'Moderator-E2E-Password-2026!');
  await expect(page.getByRole('heading', { name: 'نمای کلی' })).toBeVisible();
  await navigateToPage(page, 'گفت‌وگوها');
  await expect(page.getByRole('button', { name: 'گزارش‌های پیام' })).toBeVisible();
  await expect(page.getByText('E2E confidential reported message')).toHaveCount(0);
  await page.getByRole('button', { name: 'گزارش‌های پیام' }).click();
  const moderationDialog = page.getByRole('dialog', { name: 'صف بررسی گزارش پیام' });
  await expect(moderationDialog).toContainText('E2E confidential reported message');
  await expect(moderationDialog).toContainText('E2E moderation report reason');
  await moderationDialog.getByRole('button', { name: '×' }).click();

  await navigateToPage(page, 'حساب من');
  await page.getByLabel('شماره‌ی جدید').fill('09120000010');
  const rejectedSameNumber = page.waitForResponse(response => response.url().endsWith('/api/auth/phone/change/request') && response.request().method() === 'POST');
  await page.getByRole('button', { name: 'ارسال کد به شماره‌ی جدید' }).click();
  expect((await rejectedSameNumber).status()).toBe(422);
  await expect(page.getByLabel('شماره‌ی جدید')).toBeVisible();
});

test('role switching keeps permissions isolated in a multi-role account', async ({ page }) => {
  await page.goto('/');
  await login(page, '9000000006', 'MultiRole-E2E-Password-2026!');
  await expect(page.getByRole('heading', { name: 'سازمان و نقش فعال را انتخاب کنید' })).toBeVisible();
  await page.locator('.context-option').filter({ hasText: 'معلم' }).click();
  await expect(page.getByRole('heading', { name: 'نمای کلی' })).toBeVisible();
  const teacherFinanceStatus = await page.evaluate(async () => {
    const response = await fetch('/api/admin/payments', { headers: {
      Authorization: `Bearer ${sessionStorage.getItem('schoolyar.token')}`,
      'X-Organization-ID': sessionStorage.getItem('schoolyar.organization') || '',
      'X-Organization-Role': sessionStorage.getItem('schoolyar.role') || '',
      Accept: 'application/json',
    } });
    return response.status;
  });
  expect(teacherFinanceStatus).toBe(403);

  await page.locator('.org-switch').click();
  await expect(page.getByRole('heading', { name: 'سازمان و نقش فعال را انتخاب کنید' })).toBeVisible();
  await page.locator('.context-option').filter({ hasText: 'مسئول مالی' }).click();
  await expect(page.getByRole('heading', { name: 'نمای کلی' })).toBeVisible();
  const financeStatus = await page.evaluate(async () => {
    const response = await fetch('/api/admin/payments', { headers: {
      Authorization: `Bearer ${sessionStorage.getItem('schoolyar.token')}`,
      'X-Organization-ID': sessionStorage.getItem('schoolyar.organization') || '',
      'X-Organization-Role': sessionStorage.getItem('schoolyar.role') || '',
      Accept: 'application/json',
    } });
    return response.status;
  });
  expect(financeStatus).toBe(200);
});

test('platform administrator can enter the tenant management flow without acquiring tenant roles', async ({ page }) => {
  await page.goto('/');
  await login(page, '9000000007', 'Platform-E2E-Password-2026!');
  await expect(page.getByRole('heading', { name: 'مدیریت سازمان‌ها' })).toBeVisible();
  const organizationRow = page.locator('.platform-org-row').filter({ hasText: 'E2E Learning School' });
  await expect(organizationRow).toBeVisible();
  await organizationRow.getByRole('button', { name: 'ورود به سازمان' }).click();
  await expect(page.getByRole('heading', { name: 'نمای کلی' })).toBeVisible();
  const platformContext = await page.evaluate(() => sessionStorage.getItem('schoolyar.role'));
  expect(platformContext).toBe('platform_admin');
});

test('personal grade report downloads stay scoped to the active student and guardian family', async ({ page }) => {
  await page.goto('/');
  await login(page, '7000000002', 'Report-Student-Password-2026!');
  await expect(page.getByRole('heading', { name: 'نمای کلی' })).toBeVisible();
  await navigateToPage(page, 'کارنامه‌های من');
  await expect(page.getByRole('row', { name: /E2E Report Student/ }).first()).toBeVisible();
  await expect(page.getByText('Private Other Student', { exact: true })).toHaveCount(0);
  const studentDownloadPromise = page.waitForEvent('download');
  await page.getByRole('button', { name: 'دریافت Excel راست‌چین' }).click();
  const studentDownload = await studentDownloadPromise;
  const studentWorkbook = readFileSync((await studentDownload.path())!);
  expect(studentWorkbook.subarray(0, 2).toString()).toBe('PK');
  expect(studentWorkbook.byteLength).toBeGreaterThan(0);

  const guardianPage = await page.context().newPage();
  await guardianPage.goto('/');
  await login(guardianPage, '7000000001', 'Report-Guardian-Password-2026!');
  await expect(guardianPage.getByRole('heading', { name: 'نمای کلی' })).toBeVisible();
  await navigateToPage(guardianPage, 'کارنامه‌های من');
  await expect(guardianPage.getByRole('row', { name: /E2E Report Student/ }).first()).toBeVisible();
  await expect(guardianPage.getByText('Private Other Student', { exact: true })).toHaveCount(0);
  const guardianDownloadPromise = guardianPage.waitForEvent('download');
  await guardianPage.getByRole('button', { name: 'دریافت Excel راست‌چین' }).click();
  const guardianDownload = await guardianDownloadPromise;
  const guardianWorkbook = readFileSync((await guardianDownload.path())!);
  expect(guardianWorkbook.subarray(0, 2).toString()).toBe('PK');
  expect(guardianWorkbook.byteLength).toBeGreaterThan(0);
  await guardianPage.close();
});

test('a separate school manager approves a pending immutable grade report before release', async ({ page }) => {
  await page.goto('/');
  await login(page, '7000000003', 'Report-Reviewer-Password-2026!');
  await expect(page.getByRole('heading', { name: 'نمای کلی' })).toBeVisible();
  await navigateToPage(page, 'دفتر نمره');
  const classroomSelect = page.locator('label.field').filter({ hasText: 'کلاس' }).locator('select').first();
  const periodSelect = page.locator('label.field').filter({ hasText: 'بازهٔ گزارش' }).locator('select').first();
  await expect(classroomSelect.locator('option')).toHaveCount(2);
  await expect(periodSelect.locator('option')).toHaveCount(2);
  await classroomSelect.selectOption({ index: 1 });
  await periodSelect.selectOption({ index: 1 });
  const previewCard = page.locator('section.card').filter({ hasText: 'پیش‌نمایش و انتشار نسخهٔ کارنامه' });
  await previewCard.getByLabel('کد درس').fill('SCI');
  await previewCard.getByRole('button', { name: 'محاسبهٔ پیش‌نمایش' }).click();
  const pendingSnapshot = previewCard.locator('tr').filter({ hasText: 'در انتظار بازبینی مستقل' });
  await expect(pendingSnapshot).toBeVisible();
  await pendingSnapshot.getByRole('button', { name: 'تأیید و انتشار' }).click();
  await expect(previewCard.locator('tr').filter({ hasText: 'تأیید و منتشرشده' })).toBeVisible();
});

test('guardian submits an encrypted discipline appeal and a manager resolves it once in the browser', async ({ page }) => {
  await page.goto('/');
  await login(page, '7000000001', 'Report-Guardian-Password-2026!');
  await expect(page.getByRole('heading', { name: 'نمای کلی' })).toBeVisible();
  await navigateToPage(page, 'پروندهٔ انضباطی');
  const recordRow = page.locator('tr').filter({ hasText: 'E2E Disciplinary Appeal Record' });
  await expect(recordRow).toBeVisible();
  const submitted = page.waitForResponse(response => response.url().includes('/api/discipline/records/') && response.url().endsWith('/appeals') && response.request().method() === 'POST');
  page.once('dialog', dialog => dialog.accept('درخواست بازبینی آزمایشی برای بررسی نتیجه و مستندات پرونده'));
  await recordRow.getByRole('button', { name: 'درخواست بازبینی' }).click();
  expect((await submitted).status()).toBe(201);
  await expect(page.getByText('در انتظار بررسی', { exact: true })).toBeVisible();

  await page.getByTitle('خروج').click();
  await login(page, adminNationalId, adminPassword);
  await expect(page.getByRole('heading', { name: 'نمای کلی' })).toBeVisible();
  await navigateToPage(page, 'پروندهٔ انضباطی');
  const disciplineDownloadPromise = page.waitForEvent('download');
  await page.getByRole('button', { name: 'دریافت Excel راست‌چین' }).click();
  const disciplineDownload = await disciplineDownloadPromise;
  expect(readFileSync((await disciplineDownload.path())!).byteLength).toBeGreaterThan(0);
  await page.getByLabel('وضعیت درخواست‌ها').selectOption('all');
  const appealQueue = page.locator('section.card').filter({ hasText: 'درخواست‌های بازبینی انضباطی' });
  const appealRow = appealQueue.locator('tbody tr').filter({ hasText: 'E2E Disciplinary Appeal Record' });
  await expect(appealRow).toBeVisible();
  const resolved = page.waitForResponse(response => response.url().includes('/api/admin/discipline/appeals/') && response.request().method() === 'PATCH');
  page.once('dialog', dialog => dialog.accept('درخواست پذیرفته و برای پیگیری مدرسه ثبت شد'));
  await appealRow.getByRole('button', { name: 'پذیرش' }).click();
  expect((await resolved).status()).toBe(200);
  await expect(appealRow).toContainText('پذیرفته‌شده');

  await page.getByTitle('خروج').click();
  await login(page, '7000000001', 'Report-Guardian-Password-2026!');
  await expect(page.getByRole('heading', { name: 'نمای کلی' })).toBeVisible();
  await navigateToPage(page, 'پروندهٔ انضباطی');
  await expect(page.getByText('پذیرفته‌شده', { exact: true })).toBeVisible();
});

test('guardian can reserve a school meal and manager cancellation closes the reservation in the browser', async ({ page }) => {
  await page.goto('/');
  await login(page, '7000000001', 'Report-Guardian-Password-2026!');
  await expect(page.getByRole('heading', { name: 'نمای کلی' })).toBeVisible();
  await navigateToPage(page, 'رزرو غذای مدرسه');
  const menuCard = page.locator('article.list-item').filter({ hasText: 'E2E Nutrition Lunch' });
  await expect(menuCard).toBeVisible();
  const reservation = page.waitForResponse(response => response.url().includes('/api/nutrition/menus/') && response.url().endsWith('/orders') && response.request().method() === 'POST');
  await menuCard.getByRole('button', { name: 'رزرو برای دانش‌آموز' }).click();
  expect((await reservation).status()).toBe(201);
  const personalOrders = page.locator('section.card').filter({ hasText: 'رزروهای من و خانواده' });
  await expect(personalOrders).toContainText('رزروشده');

  await page.getByTitle('خروج').click();
  await login(page, adminNationalId, adminPassword);
  await expect(page.getByRole('heading', { name: 'نمای کلی' })).toBeVisible();
  await navigateToPage(page, 'رزرو غذای مدرسه');
  const managerMenu = page.locator('article.list-item').filter({ hasText: 'E2E Nutrition Lunch' });
  page.once('dialog', dialog => dialog.accept());
  const cancellation = page.waitForResponse(response => response.url().includes('/api/admin/nutrition/menus/') && response.request().method() === 'PATCH');
  await managerMenu.getByRole('button', { name: 'لغو منو' }).click();
  expect((await cancellation).status()).toBe(200);
  await expect(page.getByText('رزرو فعالی ثبت نشده است.')).toBeVisible();

  await page.getByTitle('خروج').click();
  await login(page, '7000000001', 'Report-Guardian-Password-2026!');
  await expect(page.getByRole('heading', { name: 'نمای کلی' })).toBeVisible();
  await navigateToPage(page, 'رزرو غذای مدرسه');
  await expect(page.locator('section.card').filter({ hasText: 'رزروهای من و خانواده' })).toContainText('لغوشده');
});

test('login, role-aware dashboard, membership form, and moderation dialog meet WCAG 2.1 AA checks', async ({ page }) => {
  const audit = async (label: string) => {
    const result = await new AxeBuilder({ page }).withTags(['wcag2a','wcag2aa','wcag21a','wcag21aa']).analyze();
    const violations = result.violations.map(issue => ({ id: issue.id, impact: issue.impact, help: issue.help, nodes: issue.nodes.map(node => ({ target: node.target, failureSummary: node.failureSummary, checks: [...node.any, ...node.all, ...node.none].map(check => ({ id: check.id, message: check.message, data: check.data })) })) }));
    expect(violations, label).toEqual([]);
  };
  await page.goto('/');
  await expect(page.locator('link[href$="/fonts/builtin/faces.css"]')).toHaveCount(1);
  const aradLoaded = await page.evaluate(async () => {
    await document.fonts.load('16px Arad');
    return document.fonts.check('16px Arad');
  });
  expect(aradLoaded, 'the bundled Arad font must load from the deployed public asset path').toBeTruthy();
  const fontCssResponse = await page.request.get(new URL('/fonts/builtin/faces.css', page.url()).toString());
  expect(fontCssResponse.status()).toBe(200);
  const fontCss = await fontCssResponse.text();
  const fontPaths = [...fontCss.matchAll(/url\([\"']?([^\"')]+)[\"']?\)/g)].map(match => match[1]);
  expect(fontPaths.length).toBeGreaterThan(0);
  const fontResponses = await Promise.all([...new Set(fontPaths)].map(path => page.request.get(new URL(path, fontCssResponse.url()).toString())));
  expect(fontResponses.map(response => response.status()), 'every bundled font URL must resolve').toEqual(fontResponses.map(() => 200));
  await audit('login screen');
  const managerLoginResponse = page.waitForResponse(response => response.url().includes('/api/auth/login') && response.request().method() === 'POST');
  await login(page, adminNationalId, adminPassword);
  expect((await managerLoginResponse).status()).toBe(200);
  await expect(page.getByRole('heading', { name: 'نمای کلی' })).toBeVisible();
  await audit('school manager dashboard');
  await navigateToPage(page, 'کاربران و نقش‌ها');
  await page.getByRole('button', { name: /افزودن عضو/ }).click();
  await audit('membership permission form');
  await page.getByRole('button', { name: 'انصراف' }).click();
  await navigateToPage(page, 'گفت‌وگوها');
  await page.getByRole('button', { name: 'گزارش‌های پیام' }).click();
  await audit('message moderation dialog');
});

test('school manager changes a classroom roster only through preview, explicit apply, history and rollback', async ({ page }) => {
  await page.goto('/');
  await login(page, adminNationalId, adminPassword);
  await expect(page.getByRole('heading', { name: 'نمای کلی' })).toBeVisible();
  await page.locator('.sidebar nav .nav-item').filter({ hasText: 'کلاس‌ها' }).click();

  const classRow = page.locator('tr').filter({ hasText: 'E2E-Reports' });
  await expect(classRow).toBeVisible();
  await classRow.getByRole('button', { name: 'تغییر فهرست' }).click();

  const workflow = page.locator('.roster-workflow');
  await expect(workflow).toBeVisible();
  const applyButton = workflow.getByRole('button', { name: /^اعمال تغییرات/ });
  await expect(applyButton).toHaveCount(0);

  // Removing a member is only a draft until preview and explicit confirmation.
  await workflow.locator('.subcard').first().getByRole('checkbox').first().click();
  await workflow.getByRole('button', { name: 'پیش‌نمایش تغییرات' }).click();
  const preview = workflow.locator('[aria-live="polite"]');
  await expect(preview).toContainText('خروج از کلاس');
  await expect(applyButton).toBeDisabled();

  await workflow.getByLabel('برای اعمال، عبارت APPLY ROSTER را دقیقاً تایپ کنید').fill('APPLY');
  await expect(workflow.getByRole('button', { name: /^اعمال تغییرات/ })).toBeDisabled();
  await workflow.getByLabel('برای اعمال، عبارت APPLY ROSTER را دقیقاً تایپ کنید').fill('APPLY ROSTER');
  await workflow.getByRole('button', { name: /^اعمال تغییرات/ }).click();
  await expect(page.getByText('تغییر فهرست اعمال شد و در تاریخچه ثبت شد.')).toBeVisible();

  const history = workflow.locator('.subcard').last();
  await expect(history).toContainText('اعمال‌شده');
  await history.getByRole('button', { name: 'برگرداندن' }).first().click();
  await history.getByPlaceholder('ROLLBACK ROSTER').fill('ROLLBACK ROSTER');
  await history.getByRole('button', { name: 'تأیید برگشت' }).click();
  await expect(page.getByText('تغییر فهرست برگشت داده شد.')).toBeVisible();
  await expect(history).toContainText('برگشت‌داده‌شده');
});
