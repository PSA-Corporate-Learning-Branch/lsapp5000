import { test, expect } from '@playwright/test';

// Opt-in only after a successful LSApp import/publish. Actions enforces ordering.
test('HubSync', async ({ page }) => {
  // The batched sync runs many requests after the click; the 240s global
  // timeout is too short. 10 min still fits the job's 30-minute limit.
  test.setTimeout(10 * 60_000);
  test.skip(process.env.ELM_SYNC_MODE !== 'import' || process.env.ELM_ENABLE_HUB_SYNC !== '1',
    'LearningHub sync is paused until explicitly enabled after LSApp verification.');
  await page.goto('https://learningcentre.gww.gov.bc.ca/learninghub/wp-admin/');

  await page.locator('#user').fill(''+process.env.IDIR_USER);
  await page.getByLabel('Password').fill(''+process.env.IDIR_PASS);
  await page.getByRole('button', { name: 'Continue' }).click();

  await page.getByLabel('Username or Email Address').fill(''+process.env.LH_USER);
  await page.getByLabel('Password', { exact: true }).fill(''+process.env.LH_PASS);
  await page.getByRole('button', { name: 'Log In' }).click();
  // WordPress periodically shows an "Administration email verification" screen
  // after an admin logs in, which hides the admin menu. Dismiss it if present.
  const emailConfirm = page.getByRole('button', { name: 'The email is correct' });
  try {
    await emailConfirm.waitFor({ state: 'visible', timeout: 5000 });
    await emailConfirm.click();
  } catch {
    // Interstitial not shown this time — carry on.
  }
  // Click through the UI to get to the right page as linking directly to it
  // above doesn't seem to work consistently.
  await page.getByRole('link', { name: 'Courses', exact: true }).click();
  await page.getByRole('link', { name: 'Systems Sync' }).click();
  // The plugin's resumable sync (wp-learninghub-plugin 3.2.1) replaced the
  // "Start Systems Sync" link with a <button> that drives a JS loop of
  // admin-ajax requests in the page. The click returns immediately, so we wait
  // for the loop to finish: the button is disabled while it runs and re-enabled
  // when it completes or fails. Select by id because the label flips to
  // "Resume" after an interrupted run.
  const start = page.locator('#learninghub-sync-start');
  const status = page.locator('#learninghub-sync-status');
  const error = page.locator('#learninghub-sync-error');

  await start.click();
  await expect(start).toBeDisabled();
  await expect(start).toBeEnabled({ timeout: 9 * 60_000 });
  // Surfaces the page's own failure message (e.g. an HTTP 504 on a batch)
  // instead of a bare timeout. Progress is saved, so the next run resumes.
  await expect(error).toBeEmpty();
  await expect(status).toContainText('Sync complete');
  console.log('Systems Synchronized!', await status.textContent());

});
