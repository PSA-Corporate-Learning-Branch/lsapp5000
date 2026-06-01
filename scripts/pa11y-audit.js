/**
 * Pa11y (HTML CodeSniffer) Accessibility Audit — the SECOND engine.
 *
 * Peer-reviewed work (ASSETS '22) found automated a11y engines have "very poor"
 * inter-rater agreement at the element level — each flags issues the others
 * miss. axe-core (scripts/axe-audit.js) is our primary gate; this runs Pa11y's
 * default HTML_CodeSniffer runner (WCAG2AA), a genuinely different ruleset, over
 * the same routes to catch what axe doesn't. See Tier B of
 * docs/assessments/overall-technical/accessibility-testing-assessment-2026-05-30.md.
 *
 * ADVISORY by default: HTML_CodeSniffer reports error/warning/notice levels;
 * warnings/notices need human judgement and are inherently noisy, and even its
 * "error" set overlaps axe and carries some false-positives. So this REPORTS and
 * does not gate unless PA11Y_GATING=1 — mirroring how target-size is handled in
 * the axe gate. Flip it on once the error set is triaged to zero.
 *
 * Env mirrors axe-audit.js (AXE_BASE_URL / AXE_BASE_PATH) so the same
 * run-a11y-local.sh / axe.yml server serves all three engines.
 */

const pa11y = require('pa11y');
const puppeteer = require('puppeteer');
const fs = require('fs');
const path = require('path');
const { buildAuditPages } = require('./a11y-pages');

const REPORTS_DIR = path.join(__dirname, '..', 'reports');
fs.mkdirSync(REPORTS_DIR, { recursive: true });

const BASE_URL = process.env.AXE_BASE_URL || 'http://localhost:8383';
const BASE_PATH = process.env.AXE_BASE_PATH ?? '/lsapp';

// Off by default — see header. Set PA11Y_GATING=1 to fail the build on errors.
const GATING = process.env.PA11Y_GATING === '1';

// Same verified false-positive axe excludes: the LearningHUB gov-blue/gov-yellow
// brand chrome is accessible in reality (~4.83:1) but engines misattribute its
// background. Hidden from analysis on hub pages only (mirrors LEARNINGHUB_CHROME
// in axe-audit.js).
const LEARNINGHUB_CHROME = '.navbar, #bcgovfoot';

// EasyMDE markdown-editor toolbar. Its decorative `<i class="separator">`
// dividers have `color: transparent` (the divider is a CSS border, not text),
// which HTML CodeSniffer misreads as zero-contrast text — ~54 false-positive
// G18 findings on every editor page. It's vendored third-party chrome we don't
// theme, so hide it from analysis (verified false-positive, like the hub chrome).
const EASYMDE_TOOLBAR = '.editor-toolbar';

// HTML_CodeSniffer rule codes to ignore globally. Keep this list small and
// documented — every entry is a deliberate, justified suppression, not a way to
// hide real failures.
const IGNORE_CODES = [
    // H32.2 "form has no submit button" — verified false-positive across every
    // flagged form (2026-05-31). HTML CodeSniffer fails to recognise our submit
    // controls: the filter/edit forms DO have `<button type="submit">` (e.g.
    // "Apply Filter", "Save"), and the dashboard search is a single-input form
    // that submits on Enter (valid implicit submission per the HTML spec). Both
    // are accessible; the rule just can't see them.
    'WCAG2AA.Principle3.Guideline3_2.3_2_2.H32.2',
];

// Reuse Playwright's already-installed Chromium rather than puppeteer's own
// download: the axe run already installs it (so CI needs no second browser),
// and puppeteer's macOS Chrome-for-Testing download is unreliable here. Falls
// back to puppeteer's bundled browser if Playwright can't be resolved.
function resolveExecutablePath() {
    try {
        return require('playwright').chromium.executablePath();
    } catch (_e) {
        return undefined;
    }
}

function parsePageFilter() {
    const idx = process.argv.indexOf('--pages');
    if (idx === -1 || !process.argv[idx + 1]) return null;
    return process.argv[idx + 1].split(',').map(s => s.trim().toLowerCase());
}

async function main() {
    console.log('Pa11y (HTML CodeSniffer) accessibility audit — second engine\n');
    console.log(`Base URL: ${BASE_URL}${BASE_PATH}`);
    console.log(`Standard: WCAG2AA (runner: htmlcs)`);
    console.log(`Mode: ${GATING ? 'GATING' : 'advisory (non-gating)'}\n`);

    // openAccessCode null → that one public route carries a skipReason; we skip
    // declared skips (Pa11y has no per-page skip plumbing and it's one page).
    let pages = buildAuditPages(null).filter(p => !p.skipReason);

    const filter = parsePageFilter();
    if (filter) {
        pages = pages.filter(p => filter.some(f => p.name.toLowerCase().includes(f) || p.path.toLowerCase().includes(f)));
        console.log(`Filtered to ${pages.length} page(s)\n`);
    }

    const executablePath = resolveExecutablePath();
    if (executablePath) console.log(`Browser: Playwright Chromium (${executablePath.split('/ms-playwright/')[1]?.split('/')[0] || 'shared'})\n`);
    const browser = await puppeteer.launch(executablePath ? { executablePath } : {});
    const results = [];
    let totalErrors = 0;
    const errorCodeTotals = {};

    for (const entry of pages) {
        const url = `${BASE_URL}${entry.basePath || BASE_PATH}${entry.path}`;
        process.stdout.write(`Auditing: ${entry.name}... `);

        const options = {
            standard: 'WCAG2AA',
            runners: ['htmlcs'],
            browser,
            ignore: IGNORE_CODES,
            timeout: 30000,
        };
        // Always hide the EasyMDE toolbar (third-party false-positives); add the
        // LearningHUB brand chrome on hub pages.
        options.hideElements = entry.basePath === '/learninghub'
            ? `${EASYMDE_TOOLBAR}, ${LEARNINGHUB_CHROME}`
            : EASYMDE_TOOLBAR;

        let result;
        try {
            result = await pa11y(url, options);
        } catch (error) {
            console.log(`ERROR: ${error.message}`);
            results.push({ name: entry.name, url, error: error.message });
            continue;
        }

        const errors = result.issues.filter(i => i.type === 'error');
        const warnings = result.issues.filter(i => i.type === 'warning');
        const notices = result.issues.filter(i => i.type === 'notice');
        totalErrors += errors.length;
        errors.forEach(e => { errorCodeTotals[e.code] = (errorCodeTotals[e.code] || 0) + 1; });

        results.push({
            name: entry.name,
            url,
            errors: errors.length,
            warnings: warnings.length,
            notices: notices.length,
            errorDetails: errors.slice(0, 10).map(e => ({ code: e.code, message: e.message, selector: e.selector })),
        });

        if (errors.length === 0) {
            console.log(`PASS (${warnings.length}w/${notices.length}n advisory)`);
        } else {
            console.log(`${errors.length} error(s) (${warnings.length}w/${notices.length}n)`);
            errors.slice(0, 5).forEach(e => console.log(`    [error] ${e.code}\n        ${e.message.slice(0, 140)}\n        @ ${e.selector}`));
        }
    }

    await browser.close();

    // Summary
    console.log(`\n${'='.repeat(70)}\nSUMMARY (Pa11y / HTML CodeSniffer — second engine)\n${'='.repeat(70)}`);
    const errored = results.filter(r => r.error);
    const pagesWithErrors = results.filter(r => r.errors > 0);
    const totalWarnings = results.reduce((s, r) => s + (r.warnings || 0), 0);
    const totalNotices = results.reduce((s, r) => s + (r.notices || 0), 0);

    console.log(`\nPages audited: ${results.length - errored.length}/${results.length}`);
    console.log(`Errors (HTMLCS type=error): ${totalErrors} across ${pagesWithErrors.length} page(s)`);
    console.log(`Advisory: ${totalWarnings} warning(s), ${totalNotices} notice(s) (never gating — need human judgement)`);
    if (Object.keys(errorCodeTotals).length > 0) {
        console.log(`\nError breakdown by HTMLCS code (these are a DIFFERENT ruleset from axe):`);
        Object.entries(errorCodeTotals).sort((a, b) => b[1] - a[1]).forEach(([code, n]) => {
            console.log(`    ${n.toString().padStart(4)}  ${code}`);
        });
    }
    if (errored.length > 0) {
        console.log(`\nFailed to audit ${errored.length} page(s):`);
        errored.forEach(r => console.log(`    - ${r.name}: ${r.error}`));
    }

    fs.writeFileSync(path.join(REPORTS_DIR, 'pa11y-results.json'), JSON.stringify({
        timestamp: new Date().toISOString(),
        engine: 'pa11y / HTML_CodeSniffer',
        standard: 'WCAG2AA',
        gating: GATING,
        baseUrl: `${BASE_URL}${BASE_PATH}`,
        totalErrors,
        totalWarnings,
        totalNotices,
        errorCodeTotals,
        pagesWithErrors: pagesWithErrors.length,
        results,
    }, null, 2));
    console.log(`\nReport: reports/pa11y-results.json`);

    if (GATING && (totalErrors > 0 || errored.length > 0)) {
        console.log(`\nPA11Y AUDIT FAILED (gating): ${totalErrors} error(s), ${errored.length} page error(s).`);
        process.exit(1);
    }
    const note = totalErrors > 0 ? ` — ${totalErrors} error(s) reported for triage, not gating` : '';
    console.log(`\nPA11Y AUDIT ${GATING ? 'PASSED' : 'COMPLETE (advisory)'}${note}.`);
    process.exit(0);
}

main().catch(error => {
    console.error('Fatal error:', error);
    process.exit(1);
});
