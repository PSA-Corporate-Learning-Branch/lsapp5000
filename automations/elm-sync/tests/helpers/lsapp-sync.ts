import { expect, type Page } from '@playwright/test';

export function importEnabled(): boolean {
  const mode = process.env.ELM_SYNC_MODE || 'download';
  if (!['download', 'import'].includes(mode)) throw new Error('ELM_SYNC_MODE must be download or import.');
  return mode === 'import';
}

async function openSync(page: Page, tab: 'courses' | 'enrolment'): Promise<void> {
  const base = new URL(process.env.LSAPP_BASE_URL || 'https://gww.bcpublicservice.gov.bc.ca/lsapp/');
  if (base.protocol !== 'https:') throw new Error('LSAPP_BASE_URL must use HTTPS.');
  base.pathname = base.pathname.replace(/\/?$/, '/');
  const url = new URL(`sync/?tab=${tab}`, base);
  const response = await page.goto(url.href);
  expect(response?.ok(), 'LSApp Sync page must be accessible to the automation account.').toBeTruthy();
  // The browser session carries authentication; forms carry their own CSRF token.
  // Fail clearly if the account is not authorized, rather than submitting elsewhere.
  await expect(page.locator(`form:has(input[name="action"][value="${tab === 'courses' ? 'upload' : 'upload_enrolment'}"])`)).toBeVisible();
}

export async function uploadCatalog(page: Page, catalogPath: string, keywordsPath: string): Promise<void> {
  await openSync(page, 'courses');
  const form = page.locator('form:has(input[name="action"][value="upload"])');
  await form.locator('input[name="catalog_file"]').setInputFiles(catalogPath);
  await form.locator('input[name="keywords_file"]').setInputFiles(keywordsPath);
  await form.getByRole('button', { name: 'Upload & Process', exact: true }).click();
  await expect(page.locator('.alert-success')).toContainText('Complete workflow finished successfully!', { timeout: 180000 });
}

export async function uploadEnrolment(page: Page, path: string): Promise<void> {
  await openSync(page, 'enrolment');
  const form = page.locator('form:has(input[name="action"][value="upload_enrolment"])');
  await form.locator('input[name="enrolment_file"]').setInputFiles(path);
  await form.getByRole('button', { name: 'Upload & Sync Enrolment Numbers', exact: true }).click();
  await expect(page.locator('.alert-success')).toContainText('Enrolment sync completed successfully:', { timeout: 180000 });
}
