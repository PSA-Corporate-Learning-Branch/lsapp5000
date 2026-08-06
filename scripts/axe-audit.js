/**
 * axe-core Accessibility Audit Script
 *
 * Uses axe-core via Playwright to run WCAG 2.2 AA accessibility checks on all
 * application pages in three modes: light, dark, and forced-colors (Windows High
 * Contrast). target-size (SC 2.5.8) is reported as advisory, not gating — see
 * ADVISORY_RULES below.
 */

const { chromium } = require('playwright');
const AxeBuilder = require('@axe-core/playwright').default;
const fs = require('fs');
const path = require('path');
const { execFileSync } = require('child_process');
const { buildAuditPages } = require('./a11y-pages');

const REPORTS_DIR = path.join(__dirname, '..', 'reports');
fs.mkdirSync(REPORTS_DIR, { recursive: true });

const BASE_URL = process.env.AXE_BASE_URL || 'http://localhost:8383';
const BASE_PATH = process.env.AXE_BASE_PATH ?? '/lsapp';

function getOpenAccessCode() {
    if (process.env.OPEN_ACCESS_TEST_CODE) {
        return process.env.OPEN_ACCESS_TEST_CODE;
    }

    try {
        const code = execFileSync('php', [
            '-r',
            `
                require ${JSON.stringify(path.join(__dirname, '..', 'includes', 'config.php'))};
                require ${JSON.stringify(path.join(__dirname, '..', 'includes', 'db_connection.php'))};
                require ${JSON.stringify(path.join(__dirname, '..', 'includes', 'app_settings.php'))};
                echo (string) (getAppSetting('open_access_code') ?? '');
            `,
        ], {
            cwd: path.join(__dirname, '..'),
            encoding: 'utf8',
            stdio: ['ignore', 'pipe', 'ignore'],
        }).trim();

        return code || null;
    } catch (_error) {
        return null;
    }
}

function buildPages() {
    const openAccessCode = getOpenAccessCode();
    return buildAuditPages(openAccessCode);
}

// Audit "modes" — each maps to a Playwright browser-context config (see
// contextOptionsForMode). light/dark catch contrast issues in both themes;
// forced-colors exercises Windows High Contrast / forced-colors mode, a
// distinct WCAG dimension (see
// docs/assessments/overall-technical/accessibility-testing-assessment-2026-05-30.md).
const COLOR_MODES = ['light', 'dark', 'forced-colors'];

// Map an audit mode to Playwright newContext() options.
function contextOptionsForMode(mode) {
    if (mode === 'forced-colors') {
        // forcedColors emulates the OS forced-colors setting; keep a light base
        // scheme so we're testing High Contrast over the default theme.
        return { colorScheme: 'light', forcedColors: 'active' };
    }
    return { colorScheme: mode };
}

// Abort every request that is not to the app under test.
//
// We audit OUR markup, not third-party CDNs — a gov logo returning 404 is not
// an accessibility finding. More practically, `waitUntil: 'networkidle'` never
// settles when a blocking subresource hangs: the LearningHub footer pulls
// https://learn.bcpublicservice.gov.bc.ca/.../where-ideas-work-whitetext.svg,
// which resolves on the government network but not from a CI runner, so all
// three LearningHub routes timed out in all three modes and gated as errored
// routes while saying nothing about accessibility. (#389)
//
// Blocked origins are counted and reported rather than silently dropped — if a
// page grows a real dependency on an external asset, that should be visible,
// not swallowed by the harness.
async function blockExternalRequests(context, blockedOrigins) {
    const appOrigin = new URL(BASE_URL).origin;

    await context.route('**', (route) => {
        const url = route.request().url();

        // Inline/synthetic schemes carry no network cost and no origin.
        if (/^(data|blob|about|filesystem):/.test(url)) {
            return route.continue();
        }

        let origin;
        try {
            origin = new URL(url).origin;
        } catch {
            // Unparseable target — let Playwright deal with it rather than
            // silently dropping a request we do not understand.
            return route.continue();
        }

        if (origin === appOrigin) {
            return route.continue();
        }

        blockedOrigins.set(origin, (blockedOrigins.get(origin) || 0) + 1);
        return route.abort();
    });
}

// Rules that are detected and REPORTED but do not fail the build. Empty: every
// axe violation now gates.
//
// target-size (WCAG 2.2 SC 2.5.8) was advisory while we assessed it, on the
// assumption it would flag dozens of sub-24px Bootstrap controls per page. In
// practice the audit reports ZERO target-size violations at our desktop
// viewport (the small controls either clear 24px or meet the SC's spacing
// exception, which axe-core 4.11 applies correctly), so it was promoted to
// gating on 2026-05-31 to lock SC 2.5.8 in. NOTE: the audit only exercises the
// 1280×720 desktop viewport, so this enforces target size at desktop widths;
// narrow/mobile layouts are not covered here. See
// docs/assessments/overall-technical/accessibility-testing-assessment-2026-05-30.md.
const ADVISORY_RULES = new Set();

// Regions excluded from the audit on LearningHUB pages. The shared navbar +
// footer are the production-matching brand chrome (gov-yellow on gov-blue),
// which is accessible in reality (~4.83:1, verified via computed styles) but
// axe misattributes their background as white and false-positives on
// color-contrast in dark mode. They are identical across every hub page, so we
// skip them here and let the audit focus on our functional content.
const LEARNINGHUB_CHROME = ['.navbar', '#bcgovfoot'];

async function auditPage(page, entry, mode) {
    const url = `${BASE_URL}${entry.basePath || BASE_PATH}${entry.path}`;

    try {
        const response = await page.goto(url, { waitUntil: 'networkidle', timeout: 15000 });
        const status = response ? response.status() : 0;

        if (status === 403 || status === 500) {
            // Unexpected runtime skip (broken fixture / regressed auth) — NOT a
            // deliberate skip (those carry entry.skipReason and never reach
            // here). Flagged so the summary can gate on it: a silently-dropped
            // page would otherwise shrink coverage while the run still says PASS.
            return { name: entry.name, mode, url, skipped: true, unexpected: true, reason: `HTTP ${status}` };
        }

        const builder = new AxeBuilder({ page })
            .withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa', 'wcag22a', 'wcag22aa', 'best-practice']);
        if (entry.basePath === '/learninghub') {
            LEARNINGHUB_CHROME.forEach(sel => builder.exclude(sel));
        }
        const axeResults = await builder.analyze();

        const allViolations = axeResults.violations;
        const violations = allViolations.filter(v => !ADVISORY_RULES.has(v.id));
        const advisory = allViolations.filter(v => ADVISORY_RULES.has(v.id));
        const violationCount = violations.reduce((sum, v) => sum + v.nodes.length, 0);
        const advisoryCount = advisory.reduce((sum, v) => sum + v.nodes.length, 0);

        return {
            name: entry.name,
            mode,
            url,
            skipped: false,
            violationCount,
            advisoryCount,
            ruleCount: violations.length,
            violations,
            advisory,
            passes: axeResults.passes.length,
            incomplete: axeResults.incomplete.length,
        };
    } catch (error) {
        return { name: entry.name, mode, url, skipped: false, error: error.message, violationCount: 0 };
    }
}

function parsePageFilter() {
    const idx = process.argv.indexOf('--pages');
    if (idx === -1 || !process.argv[idx + 1]) return null;
    return process.argv[idx + 1].split(',').map(s => s.trim().toLowerCase());
}

async function main() {
    console.log('Starting axe-core accessibility audit...\n');
    console.log(`Base URL: ${BASE_URL}${BASE_PATH}`);
    console.log(`Standard: WCAG 2.1 AA`);
    console.log(`Modes: ${COLOR_MODES.join(', ')}\n`);
    let pages = buildPages();

    const filter = parsePageFilter();
    if (filter) {
        pages = pages.filter(p => filter.some(f => p.name.toLowerCase().includes(f) || p.path.toLowerCase().includes(f)));
        console.log(`Filtered to ${pages.length} page(s): ${pages.map(p => p.name).join(', ')}\n`);
    }

    const browser = await chromium.launch();
    const allResults = [];
    let totalViolations = 0;
    // origin -> request count, for the "external requests blocked" summary.
    const blockedOrigins = new Map();

    for (const mode of COLOR_MODES) {
        console.log(`\n${'='.repeat(70)}`);
        console.log(`COLOR MODE: ${mode.toUpperCase()}`);
        console.log(`${'='.repeat(70)}\n`);

        const context = await browser.newContext(contextOptionsForMode(mode));
        await blockExternalRequests(context, blockedOrigins);
        const page = await context.newPage();

        for (const entry of pages) {
            const label = `[${mode}] ${entry.name}`;
            process.stdout.write(`Auditing: ${label}... `);

            if (entry.skipReason) {
                const url = `${BASE_URL}${entry.basePath || BASE_PATH}${entry.path}`;
                // Deliberate, declared skip — expected, does not gate.
                allResults.push({ name: entry.name, mode, url, skipped: true, expected: true, reason: entry.skipReason });
                console.log('SKIP (declared)');
                continue;
            }

            const result = await auditPage(page, entry, mode);
            allResults.push(result);

            if (result.skipped) {
                console.log('SKIP');
            } else if (result.error) {
                console.log(`ERROR: ${result.error}`);
            } else if (result.violationCount === 0) {
                console.log(result.advisoryCount > 0 ? `PASS (${result.advisoryCount} advisory)` : 'PASS');
            } else {
                const adv = result.advisoryCount > 0 ? ` + ${result.advisoryCount} advisory` : '';
                console.log(`FAIL (${result.violationCount} violation(s)${adv})`);
                totalViolations += result.violationCount;
                result.violations.forEach(v => {
                    console.log(`    [${v.impact}] ${v.id}: ${v.help} (${v.nodes.length} instance(s))`);
                    v.nodes.forEach(n => {
                        console.log(`      ${n.html.substring(0, 200)}`);
                        if (n.failureSummary) {
                            console.log(`      ${n.failureSummary.split('\n')[1] || n.failureSummary.split('\n')[0]}`);
                        }
                    });
                });
            }
        }

        await context.close();
    }

    await browser.close();

    // Summary
    console.log(`\n${'='.repeat(70)}`);
    console.log('SUMMARY');
    console.log('='.repeat(70));

    if (blockedOrigins.size > 0) {
        // Informational, never gating. Surfaced so that a page acquiring a real
        // external dependency is visible rather than silently neutered.
        console.log('\nExternal requests blocked (not audited):');
        [...blockedOrigins.entries()]
            .sort((a, b) => b[1] - a[1])
            .forEach(([origin, count]) => console.log(`  ${origin} (${count} request(s))`));
    }

    for (const mode of COLOR_MODES) {
        const modeResults = allResults.filter(r => r.mode === mode && !r.skipped && !r.error);
        const modePass = modeResults.filter(r => r.violationCount === 0).length;
        const modeFail = modeResults.filter(r => r.violationCount > 0).length;
        const modeViolations = modeResults.reduce((sum, r) => sum + r.violationCount, 0);

        console.log(`\n${mode.toUpperCase()} MODE: ${modePass}/${modeResults.length} passed`);
        if (modeFail > 0) {
            console.log(`  Failed pages:`);
            modeResults.filter(r => r.violationCount > 0).forEach(r => {
                console.log(`    - ${r.name} (${r.violationCount} violation(s))`);
            });
        }
    }

    const testedResults = allResults.filter(r => !r.skipped);
    const passCount = testedResults.filter(r => !r.error && r.violationCount === 0).length;
    const failCount = testedResults.filter(r => !r.error && r.violationCount > 0).length;
    const totalTested = testedResults.length;
    const totalAdvisory = testedResults.reduce((sum, r) => sum + (r.advisoryCount || 0), 0);

    // Coverage-integrity gate: a page that 403/500s at runtime (unexpected skip)
    // or throws (nav timeout / crash) is silently dropped from coverage. Without
    // this, the run could report "all passed" while actually testing fewer pages.
    // Deliberate skips (entry.skipReason → expected) are exempt.
    const unexpectedSkips = allResults.filter(r => r.skipped && !r.expected);
    const errored = allResults.filter(r => r.error);

    console.log(`\nTOTAL: ${passCount}/${totalTested} passed across ${COLOR_MODES.length} modes (${COLOR_MODES.join(', ')})`);
    if (failCount > 0) {
        console.log(`Failed: ${failCount} page/mode combination(s) with ${totalViolations} total violation(s)`);
    }
    if (totalAdvisory > 0) {
        console.log(`Advisory (non-gating): ${totalAdvisory} instance(s) of [${[...ADVISORY_RULES].join(', ')}] — tracked for remediation, not failing the build.`);
    }
    if (unexpectedSkips.length > 0) {
        console.log(`\nUNEXPECTED SKIPS (gating): ${unexpectedSkips.length} page/mode combination(s) dropped from coverage:`);
        unexpectedSkips.forEach(r => console.log(`    - [${r.mode}] ${r.name}: ${r.reason} (${r.url})`));
        console.log(`  Fix the fixture/route, or add a skipReason in scripts/a11y-pages.js if the skip is intentional.`);
    }
    if (errored.length > 0) {
        console.log(`\nERRORS (gating): ${errored.length} page/mode combination(s) failed to audit:`);
        errored.forEach(r => console.log(`    - [${r.mode}] ${r.name}: ${r.error} (${r.url})`));
    }
    console.log('');

    // Save results
    fs.writeFileSync(path.join(REPORTS_DIR, 'axe-results.json'), JSON.stringify({
        timestamp: new Date().toISOString(),
        standard: 'WCAG 2.2 AA',
        advisoryRules: [...ADVISORY_RULES],
        baseUrl: `${BASE_URL}${BASE_PATH}`,
        modes: COLOR_MODES,
        passed: passCount,
        failed: failCount,
        totalViolations,
        totalAdvisory,
        unexpectedSkips: unexpectedSkips.length,
        errors: errored.length,
        blockedOrigins: Object.fromEntries(blockedOrigins),
        results: allResults.map(r => ({
            name: r.name,
            mode: r.mode,
            url: r.url,
            skipped: r.skipped || false,
            expectedSkip: r.skipped ? (r.expected || false) : undefined,
            error: r.error || undefined,
            violationCount: r.violationCount || 0,
            advisoryCount: r.advisoryCount || 0,
            ruleCount: r.ruleCount || 0,
            violations: (r.violations || []).map(v => ({
                id: v.id,
                impact: v.impact,
                description: v.help,
                instances: v.nodes.length,
                nodes: v.nodes.slice(0, 3).map(n => n.html),
            })),
            advisory: (r.advisory || []).map(v => ({
                id: v.id,
                impact: v.impact,
                description: v.help,
                instances: v.nodes.length,
            })),
        })),
    }, null, 2));

    if (failCount > 0 || unexpectedSkips.length > 0 || errored.length > 0) {
        const reasons = [];
        if (failCount > 0) reasons.push(`${failCount} page/mode combination(s) with violations`);
        if (unexpectedSkips.length > 0) reasons.push(`${unexpectedSkips.length} unexpected skip(s)`);
        if (errored.length > 0) reasons.push(`${errored.length} error(s)`);
        console.log(`AUDIT FAILED: ${reasons.join('; ')}.`);
        process.exit(1);
    } else {
        const advNote = totalAdvisory > 0 ? ` (${totalAdvisory} advisory finding(s) reported, not gating)` : '';
        console.log(`AUDIT PASSED: All pages pass across all modes (${COLOR_MODES.join(', ')})${advNote}.`);
        process.exit(0);
    }
}

main().catch(error => {
    console.error('Fatal error:', error);
    process.exit(1);
});
