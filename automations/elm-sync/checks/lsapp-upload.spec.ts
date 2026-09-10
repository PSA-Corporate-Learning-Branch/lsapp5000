import { test, expect } from '@playwright/test';
import { writeFile } from 'node:fs/promises';
import { uploadCatalog, uploadEnrolment } from '../tests/helpers/lsapp-sync';

for (const mode of ['catalog', 'enrolment'] as const) {
  test(`${mode} submits JSON and CSRF to the current Sync page`, async ({ page }, testInfo) => {
    let post = '';
    const action = mode === 'catalog' ? 'upload' : 'upload_enrolment';
    await page.route('https://gww.bcpublicservice.gov.bc.ca/**', async route => {
      if (route.request().method() === 'POST') {
        post = route.request().postDataBuffer()?.toString('utf8') || '';
        await route.fulfill({ contentType: 'text/html', body: `<div class="alert-success">${mode === 'catalog' ? 'Complete workflow finished successfully!' : 'Enrolment sync completed successfully:'}</div>` });
      } else {
        await route.fulfill({ contentType: 'text/html', body: `<form method="post" enctype="multipart/form-data">
          <input type="hidden" name="action" value="${action}"><input type="hidden" name="csrf_token" value="test-csrf">
          ${mode === 'catalog' ? '<input type="file" name="catalog_file"><input type="file" name="keywords_file">' : '<input type="file" name="enrolment_file">'}
          <button>${mode === 'catalog' ? 'Upload &amp; Process' : 'Upload &amp; Sync Enrolment Numbers'}</button></form>` });
      }
    });
    const file = testInfo.outputPath('sample.json');
    await writeFile(file, '{"status":"success"}');
    if (mode === 'catalog') await uploadCatalog(page, file, file);
    else await uploadEnrolment(page, file);
    expect(post).toContain('name="csrf_token"');
    expect(post).toContain('test-csrf');
    expect(post).toContain('filename="sample.json"');
    expect(post).toContain(`name="${mode === 'catalog' ? 'catalog_file' : 'enrolment_file'}"`);
    if (mode === 'catalog') expect(post).toContain('name="keywords_file"');
  });
}
