import { test } from '@playwright/test';
import { downloadJson, loginToElm } from './helpers/elm-json';
import { importEnabled, uploadEnrolment } from './helpers/lsapp-sync';

// Download-only by default; ELM_SYNC_MODE=import also imports in LSApp.
test.describe.configure({ retries: 0, timeout: 480000 });

test('ELMEnrolNumsSync', async ({ page }, testInfo) => {
  importEnabled();
  await loginToElm(page);
  await downloadJson(page, testInfo,
    'https://learning.gov.bc.ca/PSIGW/RESTListeningConnector/GBCLMPRD/ExecuteQuery.v1/PUBLIC/GBC_CURRENT_COURSE_INFO/JSON/NONFILE?isconnectedquery=n&maxrows=20000&json_resp=true',
    'GBC_CURRENT_COURSE_INFO.json');

  if (importEnabled()) {
    await uploadEnrolment(page, testInfo.outputPath('GBC_CURRENT_COURSE_INFO.json'));
  }
});
