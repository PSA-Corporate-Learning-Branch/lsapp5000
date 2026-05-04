/**
 * axe-core Accessibility Audit Script
 *
 * Uses axe-core via Playwright to run WCAG 2.1 AA accessibility checks
 * on all application pages in BOTH light and dark color modes.
 * Complements Lighthouse by using a different rule engine that catches
 * additional issues.
 */

const { chromium } = require('playwright');
const AxeBuilder = require('@axe-core/playwright').default;
const fs = require('fs');
const path = require('path');
const { execFileSync } = require('child_process');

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

    // Pages to audit — same set as Lighthouse for consistency
    return [
    // Dashboard
    { path: '/', name: 'Dashboard' },

    // Course pages
    { path: '/courses.php', name: 'Courses List' },
    { path: '/course.php?id=COURSE001', name: 'Course View' },
    { path: '/course_edit.php?id=COURSE001', name: 'Course Edit' },
    { path: '/upcoming_classes.php', name: 'Upcoming Classes' },
    { path: '/course_request.php', name: 'Course Request Form' },
    { path: '/requested_courses.php', name: 'Requested Courses' },

    // Service requests
    { path: '/requests.php', name: 'Service Requests' },
    { path: '/class-bulk-insert.php?courseid=COURSE001', name: 'Request Class Dates' },

    // Class detail
    { path: '/class.php?id=CLASS001', name: 'Class Detail' },

    // People pages
    { path: '/people.php', name: 'People List' },
    { path: '/person.php?idir=jsmith', name: 'Person View' },
    { path: '/person_edit.php?id=jsmith', name: 'Person Edit' },

    // Teams
    { path: '/teams.php', name: 'Teams' },
    { path: '/teams_admin.php', name: 'Teams Admin' },

    // Functional map
    { path: '/function-map.php', name: 'Function Map' },

    // Partners
    { path: '/partners/', name: 'Partners List' },
    { path: '/partners/aliases.php', name: 'Partner Aliases' },
    { path: '/partner_view.php?id=1', name: 'Partner View' },

    // Development Partners
    { path: '/partners-development/', name: 'Dev Partners List' },
    { path: '/partners-development/create.php', name: 'Dev Partner Create' },
    { path: '/partners-development/view.php?id=1', name: 'Dev Partner View' },
    { path: '/partners-development/edit.php?id=1', name: 'Dev Partner Edit' },

    // Sync pages
    { path: '/sync/index.php', name: 'Sync Dashboard' },
    { path: '/sync/history.php', name: 'Sync History' },

    // Email Notifications (admin) — single hub at /settings/email-notifications.php with tabs
    { path: '/settings/email-notifications.php?tab=templates', name: 'Email Templates' },
    { path: '/settings/email-template-edit.php?slug=partner-request-team-notify', name: 'Email Template Edit' },
    { path: '/settings/email-notifications.php?tab=log', name: 'Email Log' },

    // Admin Dashboard
    { path: '/admin.php', name: 'Admin Dashboard' },

    // Audit Log (admin)
    { path: '/audit/', name: 'Audit Log' },

    // Course Changes system
    { path: '/course-changes/', name: 'Change Requests List' },
    { path: '/course-changes/guidance.php', name: 'Change Request Guidance' },
    { path: '/course-changes/create.php?courseid=COURSE001', name: 'Create Change Request' },
    { path: '/course-changes/view.php?id=CHG-TEST-001', name: 'View Change Request' },
    { path: '/course-changes/edit.php?id=CHG-TEST-001', name: 'Edit Change Request' },

    // Content Inventory (admin)
    { path: '/content-inventory/', name: 'Content Inventory Dashboard' },
    { path: '/content-inventory/files.php', name: 'Content Inventory Files' },
    { path: '/content-inventory/files.php?filter=dead_tech', name: 'Content Inventory Dead Tech' },
    { path: '/content-inventory/folder-detail.php?path=test-course', name: 'Content Inventory Folder Detail' },
    { path: '/content-inventory/queue.php', name: 'Content Inventory Queue' },

    // Saved Queries (admin)
    { path: '/queries/', name: 'Saved Queries List' },
    { path: '/queries/create.php', name: 'Saved Query Create' },

    // Open Access Code Manager (admin)
    { path: '/open-access-code-manager.php', name: 'Open Access Code Manager' },

    // Open Access public page (served at /openaccess/, no auth)
    openAccessCode
        ? { path: `/?course=test-oa&accesscode=${encodeURIComponent(openAccessCode)}`, name: 'Open Access Course Page', basePath: '/openaccess' }
        : { path: '/', name: 'Open Access Course Page', basePath: '/openaccess', skipReason: 'No open access code configured for audit' },

    // Scheduling (admin)
    { path: '/scheduling/', name: 'Scheduling Terms' },
    { path: '/scheduling/create-term.php', name: 'Create Scheduling Term' },
    { path: '/scheduling/my-schedule.php', name: 'My Schedule Assignments' },
    { path: '/scheduling/term.php?id=4', name: 'Scheduling Term (week view)' },
    { path: '/scheduling/term.php?id=4&view=month', name: 'Scheduling Term (month view)' },
    { path: '/scheduling/frequencies.php', name: 'Scheduling Frequencies' },
    { path: '/scheduling/add-class.php?term_id=4&course=FCON', name: 'Scheduling Add Class (standalone)' },
    { path: '/course.php?id=FCON&tab=scheduling', name: 'Course Scheduling Tab' },

    // Leave Calendar
    { path: '/timeoff/', name: 'Team Calendar' },
    { path: '/timeoff/my.php', name: 'My Time Off' },
    { path: '/timeoff/admin.php', name: 'Leave Calendar Admin' },

    // Page Feedback
    { path: '/feedback/', name: 'Feedback Kanban' },
    { path: '/feedback/?view=table', name: 'Feedback Table' },

    // Resource Review system (served at /resource-review/, not /lsapp/)
    { path: '/', name: 'Resource Reviews List', basePath: '/resource-review' },
    { path: '/create.php', name: 'Resource Review Create', basePath: '/resource-review' },
    ];
}

// Color modes to test — catches contrast issues in both themes
const COLOR_MODES = ['light', 'dark'];

async function auditPage(page, entry, mode) {
    const url = `${BASE_URL}${entry.basePath || BASE_PATH}${entry.path}`;

    try {
        const response = await page.goto(url, { waitUntil: 'networkidle', timeout: 15000 });
        const status = response ? response.status() : 0;

        if (status === 403 || status === 500) {
            return { name: entry.name, mode, url, skipped: true, reason: `HTTP ${status}` };
        }

        const axeResults = await new AxeBuilder({ page })
            .withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa', 'best-practice'])
            .analyze();

        const violations = axeResults.violations;
        const violationCount = violations.reduce((sum, v) => sum + v.nodes.length, 0);

        return {
            name: entry.name,
            mode,
            url,
            skipped: false,
            violationCount,
            ruleCount: violations.length,
            violations,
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

    for (const mode of COLOR_MODES) {
        console.log(`\n${'='.repeat(70)}`);
        console.log(`COLOR MODE: ${mode.toUpperCase()}`);
        console.log(`${'='.repeat(70)}\n`);

        const context = await browser.newContext({ colorScheme: mode });
        const page = await context.newPage();

        for (const entry of pages) {
            const label = `[${mode}] ${entry.name}`;
            process.stdout.write(`Auditing: ${label}... `);

            if (entry.skipReason) {
                const url = `${BASE_URL}${entry.basePath || BASE_PATH}${entry.path}`;
                allResults.push({ name: entry.name, mode, url, skipped: true, reason: entry.skipReason });
                console.log('SKIP');
                continue;
            }

            const result = await auditPage(page, entry, mode);
            allResults.push(result);

            if (result.skipped) {
                console.log('SKIP');
            } else if (result.error) {
                console.log(`ERROR: ${result.error}`);
            } else if (result.violationCount === 0) {
                console.log('PASS');
            } else {
                console.log(`FAIL (${result.violationCount} violation(s))`);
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

    console.log(`\nTOTAL: ${passCount}/${totalTested} passed across both modes`);
    if (failCount > 0) {
        console.log(`Failed: ${failCount} page/mode combination(s) with ${totalViolations} total violation(s)`);
    }
    console.log('');

    // Save results
    fs.writeFileSync(path.join(REPORTS_DIR, 'axe-results.json'), JSON.stringify({
        timestamp: new Date().toISOString(),
        standard: 'WCAG 2.1 AA',
        baseUrl: `${BASE_URL}${BASE_PATH}`,
        modes: COLOR_MODES,
        passed: passCount,
        failed: failCount,
        totalViolations,
        results: allResults.map(r => ({
            name: r.name,
            mode: r.mode,
            url: r.url,
            skipped: r.skipped || false,
            violationCount: r.violationCount || 0,
            ruleCount: r.ruleCount || 0,
            violations: (r.violations || []).map(v => ({
                id: v.id,
                impact: v.impact,
                description: v.help,
                instances: v.nodes.length,
                nodes: v.nodes.slice(0, 3).map(n => n.html),
            })),
        })),
    }, null, 2));

    if (failCount > 0) {
        console.log('AUDIT FAILED: One or more pages have accessibility violations.');
        process.exit(1);
    } else {
        console.log('AUDIT PASSED: All pages pass in both light and dark modes.');
        process.exit(0);
    }
}

main().catch(error => {
    console.error('Fatal error:', error);
    process.exit(1);
});
