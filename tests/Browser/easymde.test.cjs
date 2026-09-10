const { test, before, after } = require('node:test');
const assert = require('node:assert/strict');
const path = require('node:path');
const { chromium } = require('playwright');

let browser;
before(async () => { browser = await chromium.launch(); });
after(async () => { await browser?.close(); });

async function editorPage(t, { limited = true, external = false } = {}) {
    const page = await browser.newPage();
    t.after(() => page.close());
    // These are offline component tests: real browser + real shipped assets, no app server or credentials.
    await page.route('**/*', route => route.abort());
    const textarea = `<label for="description">Description</label><textarea id="description" name="description"
        ${external ? 'form="request"' : ''} data-easymde data-platform="psa-learning-system"
        ${limited ? 'maxlength="254" data-max="254"' : ''}></textarea>`;
    await page.setContent(`<form id="request">${external ? '' : textarea}<button>Next</button></form>${external ? textarea : ''}`);
    const root = path.resolve(__dirname, '../..');
    await page.addStyleTag({ path: path.join(root, 'assets/vendor/easymde/easymde.min.css') });
    await page.addScriptTag({ path: path.join(root, 'assets/vendor/easymde/easymde.min.js') });
    await page.addScriptTag({ path: path.join(root, 'assets/js/easymde-init.js') });
    await page.evaluate(() => {
        initEasyMDE();
        window.submissions = [];
        document.querySelector('form').addEventListener('submit', event => {
            event.preventDefault(); // Capture the submitted payload without navigating away.
            window.submissions.push(new FormData(event.target).get('description'));
        });
    });
    return page;
}

for (const external of [false, true]) {
    test(`over-limit paste is blocked, then correction submits (${external ? 'form-associated' : 'inside form'} textarea)`, async t => {
        const page = await editorPage(t, { external });
        await page.locator('.CodeMirror').click();
        await page.keyboard.insertText('a'.repeat(255));
        await page.getByRole('button', { name: 'Next', exact: true }).click();
        assert.deepEqual(await page.evaluate(() => window.submissions), []);
        assert.match(await page.getByRole('alert').innerText(), /254/);
        assert.equal(await page.getByRole('textbox', { name: 'Description', exact: true }).getAttribute('aria-invalid'), 'true');
        assert.equal(await page.getByRole('textbox', { name: 'Description', exact: true }).evaluate(el => el === document.activeElement), true);
        // Focus returns to the editor, so the user can remove the extra character without losing their work.
        await page.keyboard.press('Backspace');
        await page.getByRole('button', { name: 'Next', exact: true }).click();
        assert.deepEqual(await page.evaluate(() => window.submissions), ['a'.repeat(254)]);
        assert.equal(await page.getByRole('textbox', { name: 'Description', exact: true }).getAttribute('aria-invalid'), 'false');
    });
}

test('an editor without data-max still accepts a long abstract', async t => {
    const page = await editorPage(t, { limited: false });
    await page.locator('.CodeMirror').click();
    await page.keyboard.insertText('a'.repeat(600));
    await page.getByRole('button', { name: 'Next', exact: true }).click();
    assert.deepEqual(await page.evaluate(() => window.submissions), ['a'.repeat(600)]);
});

test('htmx request configuration is cancelled for invalid editor content', async t => {
    const page = await editorPage(t);
    await page.locator('.CodeMirror').click();
    await page.keyboard.insertText('a'.repeat(255));
    const allowed = await page.evaluate(() => document.querySelector('form').dispatchEvent(
        new CustomEvent('htmx:configRequest', { bubbles: true, cancelable: true,
            detail: { elt: document.querySelector('form'), parameters: {} } })
    ));
    assert.equal(allowed, false);
});
