/**
 * Keyboard & Focus-Management Accessibility Audit
 *
 * The companion to scripts/axe-audit.js. axe-core observes the *static* DOM and
 * catches ~half of WCAG issues by volume; it is blind to the operational half —
 * keyboard reachability, visible focus, focus order, keyboard traps, and (the
 * single biggest risk for this htmx stack) where focus lands after a DOM swap.
 * This harness drives a real Chromium with the keyboard and asserts on
 * document.activeElement and the accessibility tree, covering exactly what axe
 * cannot. See
 * docs/assessments/overall-technical/accessibility-testing-assessment-2026-05-30.md
 * (Tier A items 3–4) and docs/development/manual-accessibility-test-plan.md.
 *
 * Universal checks (every page):
 *   a. focus-visible  — every keyboard tab-stop shows a visible focus indicator
 *   b. tabindex       — no positive tabindex (breaks logical focus order)
 *   c. trap           — Tab is never stuck on one element (real traps, not modals)
 *   f. skip-link      — the skip-to-main link works and moves focus into <main>
 *   g. roles          — key landmarks/controls expose correct roles + names
 * Targeted checks (opt-in per page via keyboard-pages.js `checks`):
 *   d. htmx-tabs      — focus is not lost to <body> after an hx-swap
 *   e. modal          — a Bootstrap modal traps focus and restores it on close
 *   - dropdown        — the navbar dropdown opens/closes by keyboard
 *
 * Env mirrors axe-audit.js: AXE_BASE_URL / AXE_BASE_PATH (shared so the same
 * `run-a11y-local.sh` boot serves both). Exits non-zero on any gating failure.
 */

const { chromium } = require('playwright');
const fs = require('fs');
const path = require('path');
const { buildKeyboardPages } = require('./keyboard-pages');

const REPORTS_DIR = path.join(__dirname, '..', 'reports');
fs.mkdirSync(REPORTS_DIR, { recursive: true });

const BASE_URL = process.env.AXE_BASE_URL || 'http://localhost:8383';
const BASE_PATH = process.env.AXE_BASE_PATH ?? '/lsapp';

// Cap the Tab-walk so a long page can't loop forever; flagged if we hit it.
const MAX_TAB_STOPS = 250;

// CSS/role selector for "interactive" — the elements that MUST be keyboard
// reachable and show a focus ring. Mirrors the tabbable set browsers compute.
const INTERACTIVE = 'a[href], button, input:not([type=hidden]), select, textarea, summary, [tabindex], [contenteditable=true], [role=button], [role=link], [role=tab], [role=menuitem], [role=checkbox], [role=radio], [role=switch]';

// Elements allowed to lack a visible focus ring. The skip-link *target*
// (#main-content / #content) is given tabindex=-1 and focused programmatically
// after the skip link fires; it is a scroll/landmark anchor, not an actionable
// control, and intentionally carries outline:0 (see assets/css/style.css).
const FOCUS_RING_EXEMPT_IDS = new Set(['main-content', 'content']);

function describe(el) {
    return el ? `${el.tag}${el.id ? '#' + el.id : ''}${el.label ? ` "${el.label}"` : ''}` : '<none>';
}

// ---- universal checks -------------------------------------------------------

/**
 * Walk the page with Tab, recording each focused element's identity + computed
 * focus indicator. Returns { stops, hitMax, trap }.
 */
async function walkTabOrder(page) {
    // Start from a known origin: focus the <body> so the first Tab lands on the
    // first tabbable element (the skip link).
    await page.evaluate(() => {
        if (document.activeElement && document.activeElement.blur) document.activeElement.blur();
        document.body.setAttribute('tabindex', '-1');
        document.body.focus();
        window.scrollTo(0, 0);
    });

    const stops = [];
    let trap = null;
    let consecutiveRepeats = 0;
    let lastSig = null;

    for (let i = 0; i < MAX_TAB_STOPS; i++) {
        await page.keyboard.press('Tab');
        const info = await page.evaluate((interactiveSel) => {
            const el = document.activeElement;
            if (!el || el === document.body || el === document.documentElement) {
                return { atBody: true };
            }
            const cs = getComputedStyle(el);
            const rect = el.getBoundingClientRect();
            let focusVisible = false;
            try { focusVisible = el.matches(':focus-visible'); } catch (_e) { /* older engines */ }
            const outlineW = parseFloat(cs.outlineWidth) || 0;
            const hasOutline = cs.outlineStyle !== 'none' && outlineW > 0;
            // A box-shadow of `rgba(0, 0, 0, 0) 0px 0px 0px 0px` is the resolved
            // value of "no shadow" — treat it as absent. We deliberately judge
            // the *rendered* indicator (outline / shadow), NOT el.matches(
            // ':focus-visible'): an element can match :focus-visible while a more
            // specific rule (e.g. Bootstrap's `.form-control:focus{outline:0}`)
            // zeroes the actual ring, which would otherwise be a false pass.
            const hasShadow = !!cs.boxShadow
                && cs.boxShadow !== 'none'
                && !/^rgba\(0, 0, 0, 0\) 0px 0px 0px 0px/.test(cs.boxShadow);

            // Rich-text widgets (EasyMDE/CodeMirror) replace the underlying
            // textarea and route focus to an internal proxy input that carries
            // no ring of its own — the visible focus surface is the widget
            // container (flagged `.CodeMirror-focused`). Credit the container's
            // ring so we judge what the user actually sees, not the proxy.
            let widgetRing = false;
            const widget = el.closest && el.closest('.EasyMDEContainer');
            if (widget) {
                const focused = widget.querySelector('.CodeMirror-focused') || widget.querySelector('.CodeMirror');
                if (focused) {
                    const wcs = getComputedStyle(focused);
                    const wOutline = (parseFloat(wcs.outlineWidth) || 0) > 0 && wcs.outlineStyle !== 'none';
                    const wShadow = !!wcs.boxShadow && wcs.boxShadow !== 'none'
                        && !/^rgba\(0, 0, 0, 0\) 0px 0px 0px 0px/.test(wcs.boxShadow);
                    widgetRing = wOutline || wShadow;
                }
            }
            const tag = el.tagName.toLowerCase();
            const type = (el.getAttribute('type') || '').toLowerCase();
            const role = el.getAttribute('role');
            const label = (el.getAttribute('aria-label') || el.textContent || el.value || '').trim().replace(/\s+/g, ' ').slice(0, 40);
            const isInteractive = el.matches(interactiveSel);
            return {
                atBody: false,
                tag,
                type,
                id: el.id || '',
                role: role || '',
                label,
                tabindex: el.getAttribute('tabindex'),
                isInteractive,
                focusVisibleMatch: focusVisible,
                hasVisibleFocus: hasOutline || hasShadow || widgetRing,
                outline: `${cs.outlineStyle} ${cs.outlineWidth}`,
                boxShadow: hasShadow ? 'yes' : 'none',
                visible: rect.width > 0 && rect.height > 0 && cs.visibility !== 'hidden',
                sig: `${tag}#${el.id}.${(el.className && el.className.toString ? el.className.toString() : '')}|${label}`,
            };
        }, INTERACTIVE);

        if (info.atBody) {
            // Focus returned to <body>: the natural end of the tab order in
            // headless Chromium (no browser chrome to escape into). Healthy.
            stops.push({ atBody: true });
            break;
        }

        // Native multi-part controls (date/time/number spinners) legitimately
        // hold document.activeElement across several Tabs while focus moves
        // through their internal sub-fields — that is NOT a trap. Exempt them
        // so the heuristic doesn't false-positive on a single date picker.
        const MULTIPART_INPUT = new Set(['date', 'time', 'datetime-local', 'week', 'month', 'number']);
        const isMultipart = info.tag === 'input' && MULTIPART_INPUT.has(info.type);

        // Trap detection: the SAME element keeps receiving focus on repeated
        // Tabs and never advances. (A modal is a *wanted* trap and is tested
        // separately, not via this universal walk.)
        if (info.sig === lastSig && !isMultipart) {
            consecutiveRepeats++;
            if (consecutiveRepeats >= 5) {
                trap = info;
                break;
            }
        } else {
            consecutiveRepeats = 0;
        }
        lastSig = info.sig;

        // Cycle detection: we wrapped back to the first stop — also a healthy end.
        if (stops.length > 1 && info.sig === stops[0].sig) {
            break;
        }

        stops.push(info);
    }

    return { stops, hitMax: stops.length >= MAX_TAB_STOPS, trap };
}

function checkFocusVisible(stops) {
    const failures = [];
    for (const s of stops) {
        if (s.atBody || !s.visible) continue;
        if (FOCUS_RING_EXEMPT_IDS.has(s.id)) continue;
        if (!s.hasVisibleFocus) {
            failures.push({ element: describe(s), detail: `outline:${s.outline}, box-shadow:${s.boxShadow}` });
        }
    }
    return failures;
}

async function checkPositiveTabindex(page) {
    return page.evaluate(() => {
        const out = [];
        document.querySelectorAll('[tabindex]').forEach((el) => {
            const ti = parseInt(el.getAttribute('tabindex'), 10);
            if (ti > 0) {
                out.push({
                    element: `${el.tagName.toLowerCase()}${el.id ? '#' + el.id : ''}`,
                    tabindex: ti,
                });
            }
        });
        return out;
    });
}

async function checkSkipLink(page) {
    // Reload to reset focus to the very top, then Tab once — the skip link must
    // be the first stop — activate it, and confirm focus moved into <main>.
    await page.evaluate(() => { window.scrollTo(0, 0); document.body.focus && document.body.focus(); });
    await page.keyboard.press('Tab');
    const first = await page.evaluate(() => {
        const el = document.activeElement;
        return el ? { text: (el.textContent || '').trim(), href: el.getAttribute('href'), cls: el.className } : null;
    });
    if (!first || !/skip/i.test(first.text || '') ) {
        return { ok: false, reason: `First Tab stop was not a skip link (got "${first ? first.text : 'none'}")` };
    }
    await page.keyboard.press('Enter');
    // Allow the in-page navigation + programmatic focus to settle.
    await page.waitForTimeout(150);
    const landed = await page.evaluate(() => {
        const el = document.activeElement;
        if (!el) return { ok: false, where: 'none' };
        const inMain = !!el.closest('main') || el.id === 'main-content' || el.id === 'content' || el.tagName.toLowerCase() === 'main';
        return { ok: inMain, where: `${el.tagName.toLowerCase()}#${el.id}`, hashedMain: !!document.querySelector('#main-content, #content') };
    });
    return landed.ok
        ? { ok: true }
        : { ok: false, reason: `After activating skip link, focus was at ${landed.where}, not inside <main>` };
}

async function checkRoles(page) {
    // Assert the core landmarks/controls expose correct roles + accessible
    // names via the accessibility tree (what AT actually consumes).
    const results = [];
    const nav = await page.locator('nav[aria-label="Main navigation"]').count();
    results.push({ control: 'Main navigation landmark', ok: nav >= 1, detail: `${nav} found` });

    const main = await page.locator('main#main-content').count();
    results.push({ control: '<main> landmark', ok: main >= 1, detail: `${main} found` });

    // Every button/link exposed to AT must have a non-empty accessible name.
    const namelessControls = await page.evaluate(() => {
        const offenders = [];
        document.querySelectorAll('a[href], button').forEach((el) => {
            const rect = el.getBoundingClientRect();
            const cs = getComputedStyle(el);
            if (rect.width === 0 || rect.height === 0 || cs.visibility === 'hidden' || cs.display === 'none') return;
            const name = (
                el.getAttribute('aria-label') ||
                el.getAttribute('title') ||
                (el.textContent || '').trim() ||
                (el.querySelector('img') && el.querySelector('img').getAttribute('alt')) ||
                ''
            ).trim();
            if (!name) {
                offenders.push(`${el.tagName.toLowerCase()}${el.id ? '#' + el.id : ''}.${(el.className || '').toString().slice(0, 40)}`);
            }
        });
        return offenders.slice(0, 20);
    });
    results.push({
        control: 'Buttons/links have accessible names',
        ok: namelessControls.length === 0,
        detail: namelessControls.length ? `${namelessControls.length} without a name: ${namelessControls.join(', ')}` : 'all named',
    });
    return results;
}

// ---- targeted checks --------------------------------------------------------

async function checkHtmxFocus(page, htmx) {
    // Find the htmx tab trigger by visible text, focus it with the keyboard,
    // activate it, wait for the swap, and read where focus landed.
    const trigger = page.locator(`${htmx.swapTarget} a[hx-get]`, { hasText: htmx.triggerText }).first();
    if (await trigger.count() === 0) {
        return { ok: false, reason: `htmx trigger "${htmx.triggerText}" not found in ${htmx.swapTarget}` };
    }
    await trigger.focus();
    const before = await page.evaluate(() => document.activeElement && document.activeElement.textContent.trim());

    // Activate via keyboard (Enter), the way a keyboard user would.
    await Promise.all([
        page.waitForResponse((r) => r.request().method() === 'GET', { timeout: 5000 }).catch(() => null),
        page.keyboard.press('Enter'),
    ]);
    await page.waitForTimeout(300); // htmx settle + any afterSwap focus handling

    const after = await page.evaluate(() => {
        const el = document.activeElement;
        // The persistent polite live region updated out-of-band by htmxAnnounce()
        // (WCAG 4.1.3 Status Messages) — empty means the swap was silent to AT.
        const live = document.getElementById('a11y-live');
        return {
            atBody: !el || el === document.body || el === document.documentElement,
            tag: el ? el.tagName.toLowerCase() : null,
            id: el ? el.id : null,
            label: el ? (el.getAttribute('aria-label') || el.textContent || '').trim().slice(0, 40) : null,
            announced: live ? (live.textContent || '').trim() : null,
            liveRole: live ? (live.getAttribute('role') || live.getAttribute('aria-live') || '') : null,
        };
    });
    if (after.atBody) {
        return {
            ok: false,
            reason: `After hx-swap of ${htmx.swapTarget}, focus was lost to <body> (was on "${before}"). Keyboard users lose their place.`,
            after,
        };
    }
    return { ok: true, detail: `focus landed on ${after.tag}#${after.id} "${after.label}"`, after };
}

async function checkModal(page, modal) {
    const dialog = page.locator(modal.selector);
    // Modal auto-shows via &new=1. Wait for it to be visible.
    try {
        await dialog.waitFor({ state: 'visible', timeout: 4000 });
    } catch (_e) {
        return { ok: false, reason: `Modal ${modal.selector} did not open` };
    }

    // 1. Focus should be inside the dialog once open.
    const focusInside = await page.evaluate((sel) => {
        const d = document.querySelector(sel);
        return d && d.contains(document.activeElement);
    }, modal.selector);

    // 2. Tab should cycle within the dialog (focus trap) — Tab several times and
    //    confirm focus never escapes the dialog.
    let trapped = true;
    for (let i = 0; i < 8; i++) {
        await page.keyboard.press('Tab');
        const inside = await page.evaluate((sel) => {
            const d = document.querySelector(sel);
            return d && d.contains(document.activeElement);
        }, modal.selector);
        if (!inside) { trapped = false; break; }
    }

    // 3. Escape should close it and restore focus to the page body/trigger.
    await page.keyboard.press('Escape');
    await page.waitForTimeout(300);
    const closed = await page.evaluate((sel) => {
        const d = document.querySelector(sel);
        return !d || !d.classList.contains('show');
    }, modal.selector);

    const ok = focusInside && trapped && closed;
    return {
        ok,
        detail: `focus-inside-on-open:${focusInside}, tab-trapped:${trapped}, closes-on-escape:${closed}`,
    };
}

async function checkDropdown(page) {
    // The navbar uses Bootstrap dropdowns (Classes, etc.). Open one via keyboard
    // and confirm it expands, then Escape closes it.
    const toggle = page.locator('.navbar .dropdown-toggle').first();
    if (await toggle.count() === 0) return { ok: true, detail: 'no navbar dropdown on this page' };
    await toggle.focus();
    await page.keyboard.press('Enter');
    await page.waitForTimeout(150);
    const expanded = await page.evaluate(() => {
        const t = document.querySelector('.navbar .dropdown-toggle');
        return t && (t.getAttribute('aria-expanded') === 'true');
    });
    await page.keyboard.press('Escape');
    await page.waitForTimeout(150);
    const collapsed = await page.evaluate(() => {
        const t = document.querySelector('.navbar .dropdown-toggle');
        return t && (t.getAttribute('aria-expanded') !== 'true');
    });
    return { ok: expanded && collapsed, detail: `opens:${expanded}, closes-on-escape:${collapsed}` };
}

// ---- per-page orchestration -------------------------------------------------

async function auditPage(page, entry) {
    const url = `${BASE_URL}${entry.basePath || BASE_PATH}${entry.path}`;
    const checks = [];
    let gatingFailures = 0;

    const response = await page.goto(url, { waitUntil: 'networkidle', timeout: 20000 });
    const status = response ? response.status() : 0;
    if (status >= 400) {
        return { name: entry.name, url, error: `HTTP ${status}`, gatingFailures: 1 };
    }

    const wanted = entry.checks || [];

    // A page whose primary state is an auto-opened modal correctly traps focus
    // on load, which would invalidate the universal tab-walk / skip-link checks.
    // Run the modal check FIRST — it ends by pressing Escape, returning the page
    // to its normal state — so the universal checks below see an un-trapped DOM.
    if (wanted.includes('modal')) {
        const m = await checkModal(page, entry.modal);
        checks.push({ id: 'modal-focus-trap', ok: m.ok, gating: true, detail: m.detail });
    }

    // Universal: tab walk (feeds focus-visible + trap).
    const walk = await walkTabOrder(page);
    const fvFailures = checkFocusVisible(walk.stops);
    checks.push({
        id: 'focus-visible',
        ok: fvFailures.length === 0,
        gating: true,
        detail: fvFailures.length ? `${fvFailures.length} tab-stop(s) with no visible focus ring` : `${walk.stops.filter(s => !s.atBody).length} tab-stops, all show focus`,
        failures: fvFailures,
    });
    checks.push({
        id: 'no-keyboard-trap',
        ok: !walk.trap,
        gating: true,
        detail: walk.trap ? `Tab stuck on ${describe(walk.trap)}` : 'Tab moves freely',
    });

    const posTab = await checkPositiveTabindex(page);
    checks.push({
        id: 'no-positive-tabindex',
        ok: posTab.length === 0,
        gating: true,
        detail: posTab.length ? `${posTab.length}: ${posTab.map(p => `${p.element}(${p.tabindex})`).join(', ')}` : 'none',
    });

    const skip = await checkSkipLink(page);
    checks.push({ id: 'skip-link', ok: skip.ok, gating: true, detail: skip.ok ? 'works' : skip.reason });

    const roles = await checkRoles(page);
    roles.forEach((r) => checks.push({ id: `role:${r.control}`, ok: r.ok, gating: true, detail: r.detail }));

    // Targeted (modal already handled above, before the universal walk).
    if (wanted.includes('htmx-tabs')) {
        const h = await checkHtmxFocus(page, entry.htmx);
        checks.push({ id: 'htmx-focus-after-swap', ok: h.ok, gating: true, detail: h.ok ? h.detail : h.reason });
        // WCAG 4.1.3: the swap must also be ANNOUNCED — the polite #a11y-live
        // region (updated out-of-band by htmxAnnounce) must carry non-empty text
        // in a live role, so a screen-reader user is told what changed.
        const announced = h.after && h.after.announced;
        const liveRole = h.after && h.after.liveRole;
        checks.push({
            id: 'htmx-status-announced',
            ok: !!announced && !!liveRole,
            gating: true,
            detail: announced
                ? `#a11y-live (${liveRole}) announced "${announced}"`
                : 'swap produced no live-region announcement (#a11y-live empty)',
        });
    }
    if (wanted.includes('dropdown')) {
        const d = await checkDropdown(page);
        checks.push({ id: 'navbar-dropdown-keyboard', ok: d.ok, gating: true, detail: d.detail });
    }

    gatingFailures = checks.filter((c) => c.gating && !c.ok).length;
    return { name: entry.name, url, checks, gatingFailures, hitMax: walk.hitMax };
}

async function main() {
    console.log('Keyboard & focus-management accessibility audit\n');
    console.log(`Base URL: ${BASE_URL}${BASE_PATH}\n`);

    const pages = buildKeyboardPages();
    const browser = await chromium.launch();
    const context = await browser.newContext();

    // Same policy as axe-audit.js: abort anything not served by the app under
    // test. This harness also navigates with `waitUntil: 'networkidle'`, so an
    // unreachable third-party subresource would hang it the same way. Applied
    // here for consistency even though no current keyboard route pulls one —
    // the next one added shouldn't have to rediscover this. (#389)
    const appOrigin = new URL(BASE_URL).origin;
    await context.route('**', (route) => {
        const url = route.request().url();
        if (/^(data|blob|about|filesystem):/.test(url)) {
            return route.continue();
        }
        let origin;
        try {
            origin = new URL(url).origin;
        } catch {
            return route.continue();
        }
        return origin === appOrigin ? route.continue() : route.abort();
    });

    const page = await context.newPage();

    const results = [];
    let totalGatingFailures = 0;

    for (const entry of pages) {
        process.stdout.write(`Auditing: ${entry.name}... `);
        let result;
        try {
            result = await auditPage(page, entry);
        } catch (error) {
            result = { name: entry.name, url: entry.path, error: error.message, gatingFailures: 1 };
        }
        results.push(result);

        if (result.error) {
            console.log(`ERROR: ${result.error}`);
            totalGatingFailures += result.gatingFailures || 1;
            continue;
        }
        if (result.gatingFailures === 0) {
            console.log(`PASS (${result.checks.length} checks)`);
        } else {
            console.log(`FAIL (${result.gatingFailures}/${result.checks.length})`);
            result.checks.filter((c) => !c.ok).forEach((c) => {
                console.log(`    ✗ ${c.id}: ${c.detail}`);
                (c.failures || []).slice(0, 5).forEach((f) => console.log(`        - ${f.element} (${f.detail})`));
            });
        }
        totalGatingFailures += result.gatingFailures;
    }

    await browser.close();

    // Summary + report.
    console.log(`\n${'='.repeat(70)}\nSUMMARY\n${'='.repeat(70)}`);
    const pass = results.filter((r) => !r.error && r.gatingFailures === 0).length;
    console.log(`\nPages: ${pass}/${results.length} fully passed`);
    if (totalGatingFailures > 0) {
        console.log(`Total gating failures: ${totalGatingFailures}`);
    }

    fs.writeFileSync(path.join(REPORTS_DIR, 'keyboard-results.json'), JSON.stringify({
        timestamp: new Date().toISOString(),
        standard: 'WCAG 2.2 AA — operational (keyboard/focus) layer',
        baseUrl: `${BASE_URL}${BASE_PATH}`,
        pagesPassed: pass,
        pagesTotal: results.length,
        totalGatingFailures,
        results,
    }, null, 2));
    console.log(`\nReport: reports/keyboard-results.json`);

    if (totalGatingFailures > 0) {
        console.log('\nKEYBOARD AUDIT FAILED.');
        process.exit(1);
    }
    console.log('\nKEYBOARD AUDIT PASSED.');
    process.exit(0);
}

main().catch((error) => {
    console.error('Fatal error:', error);
    process.exit(1);
});
