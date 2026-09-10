import { expect, type Page, type TestInfo } from '@playwright/test';
import { writeFile } from 'node:fs/promises';
import { setTimeout as delay } from 'node:timers/promises';

function requiredEnv(name: string): string {
  const value = process.env[name];
  if (!value) throw new Error(`Set ${name} in the project's .env file before running this test.`);
  return value;
}

export async function loginToElm(page: Page): Promise<void> {
  const username = requiredEnv('IDIR_USER');
  const password = requiredEnv('IDIR_PASS');
  await page.goto('https://logon7.gov.bc.ca/clp-cgi/int/logon.cgi?flags=1000:1,0&partner=fed50&TYPE=33554433&REALMOID=06-eb45be98-e81a-497b-adb0-fa7979b354a3&GUID=&SMAUTHREASON=0&METHOD=GET&SMAGENTNAME=$SM$opFtztG2LwiPGPi5mV8yhh%2fbCQNrqfUm0dlQqCfPyxUXUDW%2bEeu%2fR71ORPvl%2fVLD&TARGET=$SM$https%3a%2f%2flearning%2egov%2ebc%2eca%2fCHIPSPLM%2fsignon%2ehtml');
  await page.locator('#user').fill(username);
  await page.getByLabel('Password').fill(password);
  await page.getByRole('button', { name: 'Continue' }).click();
  // Let SiteMinder finish setting the browser's session cookies before fetching.
  await page.waitForURL(url => url.hostname === 'learning.gov.bc.ca', { timeout: 30000 });
  await page.waitForLoadState('domcontentloaded');
}

export async function downloadJson(page: Page, testInfo: TestInfo, url: string, filename: string): Promise<void> {
  // page.request shares the authenticated browser's cookies. A JSON response
  // need not trigger a browser download event; save its response body ourselves.
  // ELM has intermittently returned 500 for these same URLs between successful
  // requests. Retry only transient server errors, retaining each error response.
  let response = await page.request.get(url, {
    headers: { Accept: 'application/json' }, timeout: 60000,
  });
  for (let attempt = 1; attempt < 3 && [500, 502, 503, 504].includes(response.status()); attempt++) {
    await testInfo.attach(`${filename} attempt ${attempt} HTTP ${response.status()}`, {
      body: await response.body(), contentType: 'text/plain',
    });
    console.log(`${filename}: HTTP ${response.status()} on attempt ${attempt}; retrying the export.`);
    await response.dispose();
    await delay(attempt * 1000);
    response = await page.request.get(url, {
      headers: { Accept: 'application/json' }, timeout: 60000,
    });
  }
  try {
    if (!response.ok()) {
      await testInfo.attach(`${filename} HTTP ${response.status()} response`, {
        body: await response.body(),
        contentType: 'text/plain',
      });
    }
    expect(response.ok(), `${filename}: ELM returned HTTP ${response.status()}. Check account access and the export URL.`).toBeTruthy();
    const body = await response.body();
    let data: unknown;
    try {
      data = JSON.parse(body.toString('utf8').replace(/^\uFEFF/, ''));
    } catch {
      throw new Error(`${filename}: ELM did not return valid JSON (content-type: ${response.headers()['content-type'] || 'missing'}). Check for a login redirect or an ELM error page.`);
    }
    expect(data !== null && typeof data === 'object', `${filename}: expected a JSON object or array.`).toBeTruthy();
    const outputPath = testInfo.outputPath(filename);
    // Preserve the original response for inspecting the new ELM format.
    await writeFile(outputPath, body);
    await testInfo.attach(filename, { path: outputPath, contentType: 'application/json' });
    console.log(`Saved ${filename} (${body.length} bytes) to ${outputPath}`);
  } finally {
    await response.dispose();
  }
}
