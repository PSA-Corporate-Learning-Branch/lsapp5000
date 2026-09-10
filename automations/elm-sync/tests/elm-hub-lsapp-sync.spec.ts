import { test, expect } from '@playwright/test';
import { downloadJson, loginToElm } from './helpers/elm-json';
import { importEnabled, uploadCatalog } from './helpers/lsapp-sync';

// Download-only by default; ELM_SYNC_MODE=import also imports and publishes in LSApp.
test.describe.configure({ retries: 0, timeout: 660000 });

test('ELM-LSApp-Sync', async ({ page }, testInfo) => {
  importEnabled(); // Validate mode before starting any network work.
  await loginToElm(page);
  // Soft assertions let us verify both endpoints even if one export fails.
  await expect.soft(downloadJson(page, testInfo,
    'https://learning.gov.bc.ca/PSIGW/RESTListeningConnector/GBCLMPRD/ExecuteQuery.v1/PUBLIC/GBC_LEARNINGHUB_SYNC2/JSON/NONFILE?isconnectedquery=n&maxrows=20000&json_resp=true',
    'GBC_LEARNINGHUB_SYNC2.json')).resolves.toBeUndefined();
  await expect.soft(downloadJson(page, testInfo,
    'https://learning.gov.bc.ca/PSIGW/RESTListeningConnector/GBCLMPRD/ExecuteQuery.v1/PUBLIC/GBC_ATWORK_CATALOG_KEYWORDS/JSON/NONFILE?isconnectedquery=n&maxrows=20000&json_resp=true',
    'GBC_ATWORK_CATALOG_KEYWORDS.json')).resolves.toBeUndefined();

  if (importEnabled() && testInfo.errors.length === 0) {
    await uploadCatalog(page, testInfo.outputPath('GBC_LEARNINGHUB_SYNC2.json'), testInfo.outputPath('GBC_ATWORK_CATALOG_KEYWORDS.json'));
  }
});
