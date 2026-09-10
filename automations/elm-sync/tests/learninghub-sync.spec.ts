import { test } from '@playwright/test';

// Opt-in only after a successful LSApp import/publish. Actions enforces ordering.
test('HubSync', async ({ page }) => {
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
  // The shared timeout allows the existing long-running Systems Sync action.
  await page.getByRole('link', { name: 'Start Systems Sync' }).click();
  console.log('Systems Synchronized!');

});
