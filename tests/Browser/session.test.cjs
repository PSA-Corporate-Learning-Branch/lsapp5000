const { test, before, after } = require('node:test');
const assert = require('node:assert/strict');
const path = require('node:path');
const { chromium } = require('playwright');

const root = path.resolve(__dirname, '../..');
const oldToken = 'a'.repeat(64);
const newToken = 'b'.repeat(64);
let browser;
before(async () => { browser = await chromium.launch(); });
after(async () => { await browser?.close(); });

async function formPage(t, { renewalStatus = 200, renewalError = '', csrfError = true } = {}) {
    const page = await browser.newPage();
    t.after(() => page.close());
    const posts = [];
    const renewals = [];
    await page.route('http://lsapp.test/**', async route => {
        const request = route.request();
        if (request.url().endsWith('/session-refresh.php')) {
            renewals.push(request.headers()['x-lsapp-user']);
            return route.fulfill({
                status: renewalStatus,
                contentType: 'application/json',
                body: JSON.stringify(renewalStatus === 200 ? { csrf_token: newToken } : { error: renewalError })
            });
        }
        if (request.method() === 'POST') {
            const isJson = request.headers()['content-type']?.includes('application/json');
            const payload = isJson ? request.postDataJSON() : Object.fromEntries(new URLSearchParams(request.postData()));
            posts.push(payload);
            const accepted = payload.csrf_token === newToken;
            return route.fulfill({
                status: accepted ? 200 : 403,
                headers: !accepted && csrfError ? { 'X-LSApp-CSRF-Error': '1' } : {},
                contentType: isJson ? 'application/json' : 'text/html',
                body: isJson ? JSON.stringify({ ok: accepted }) : (accepted ? '<p>Note saved.</p>' : '<h1>Security Token Invalid</h1>')
            });
        }
        return route.fulfill({ contentType: 'text/html', body: `<!doctype html>
            <main><section id="notes"><form hx-post="/course.php" hx-target="#notes" hx-swap="innerHTML">
                <input type="hidden" name="csrf_token" value="${oldToken}">
                <label>Note<textarea name="note">My unsaved draft</textarea></label>
                <button type="submit">Add Note</button>
            </form></section>
            <form id="other"><input name="csrf_token" type="hidden" value="${oldToken}"></form>
            <p id="feedback-error" role="alert"></p></main>` });
    });
    await page.goto('http://lsapp.test/course.php');
    await page.evaluate(token => {
        window.csrfToken = token;
        window.lsappSession = { user: 'TEST001', refreshUrl: '/session-refresh.php' };
    }, oldToken);
    await page.addScriptTag({ path: path.join(root, 'assets/js/session.js') });
    await page.addScriptTag({ path: path.join(root, 'assets/vendor/htmx/htmx.min.js') });
    await page.evaluate(() => htmx.process(document.body));
    return { page, posts, renewals };
}

test('an idle note keeps its draft, renews all form tokens, and saves only on explicit retry', async t => {
    const { page, posts, renewals } = await formPage(t);
    await page.getByRole('button', { name: 'Add Note' }).click();
    await page.waitForFunction(() => document.querySelector('#session-recovery-message')?.textContent.includes('Submit again'));
    assert.equal(await page.getByRole('textbox', { name: 'Note' }).inputValue(), 'My unsaved draft');
    assert.equal(posts.length, 1, 'A rejected write must not be automatically replayed');
    assert.deepEqual(renewals, ['TEST001']);
    assert.equal(await page.locator('#other input').inputValue(), newToken);
    assert.equal(await page.evaluate(() => window.csrfToken), newToken);
    assert.equal(await page.locator('#session-recovery-message').evaluate(el => el === document.activeElement), true);
    await page.getByRole('button', { name: 'Add Note' }).click();
    await page.getByText('Note saved.', { exact: true }).waitFor();
    assert.equal(posts.length, 2);
    assert.equal(posts[1].note, 'My unsaved draft');
    assert.equal(posts[1].csrf_token, newToken);
});

test('feedback fetch reports renewal and leaves the draft intact until explicit retry', async t => {
    const { page, posts } = await formPage(t);
    const first = await page.evaluate(async () => {
        try {
            await fetchWithCSRF('/feedback/api.php', { body: { note_body: document.querySelector('textarea').value } });
        } catch (error) {
            return error.message;
        }
    });
    assert.match(first, /Submit again/);
    assert.equal(posts.length, 1);
    assert.equal(await page.locator('textarea').inputValue(), 'My unsaved draft');
    const saved = await page.evaluate(async () => {
        const response = await fetchWithCSRF('/feedback/api.php', { body: { note_body: document.querySelector('textarea').value } });
        return response.json();
    });
    assert.equal(saved.ok, true);
    assert.equal(posts[1].csrf_token, newToken);
    assert.equal(posts[1].note_body, 'My unsaved draft');
});

for (const status of [401, 409]) {
    test(`failed renewal (${status}) preserves the draft and does not retry the write`, async t => {
        const { page, posts } = await formPage(t, {
            renewalStatus: status,
            renewalError: 'Your access has changed. Copy your draft before reloading this page.'
        });
        await page.getByRole('button', { name: 'Add Note' }).click();
        await page.getByText('Your access has changed. Copy your draft before reloading this page.', { exact: true }).waitFor();
        assert.equal(await page.locator('textarea').inputValue(), 'My unsaved draft');
        assert.equal(await page.evaluate(() => window.csrfToken), oldToken);
        assert.equal(posts.length, 1);
    });
}

test('a permission denial is visible and does not attempt CSRF renewal', async t => {
    const { page, renewals } = await formPage(t, { csrfError: false });
    await page.getByRole('button', { name: 'Add Note' }).click();
    await page.waitForFunction(() => document.querySelector('#session-recovery-message')?.textContent.includes('access could not be verified'));
    assert.deepEqual(renewals, []);
    assert.equal(await page.locator('textarea').inputValue(), 'My unsaved draft');
});

test('the CSRF helper refuses to send a token to another origin', async t => {
    const { page } = await formPage(t);
    const error = await page.evaluate(async () => {
        try {
            await fetchWithCSRF('https://outside.test/collect', { body: { note: 'draft' } });
        } catch (error) {
            return error.message;
        }
    });
    assert.match(error, /same origin/);
});
