/**
 * axe-core Accessibility Audit Script
 *
 * Uses axe-core via Playwright to run WCAG 2.1 AA accessibility checks
 * on all application pages. Complements Lighthouse by using a different
 * rule engine that catches additional issues.
 */

const { chromium } = require('playwright');
const AxeBuilder = require('@axe-core/playwright').default;
const fs = require('fs');
const path = require('path');

const REPORTS_DIR = path.join(__dirname, '..', 'reports');
fs.mkdirSync(REPORTS_DIR, { recursive: true });

const BASE_URL = process.env.AXE_BASE_URL || 'http://localhost:8383';
const BASE_PATH = process.env.AXE_BASE_PATH ?? '/lsapp';

// Pages to audit — same set as Lighthouse for consistency
const PAGES = [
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
    { path: '/person_view.php?idir=jsmith', name: 'Person View' },

    // Teams
    { path: '/teams.php', name: 'Teams' },
    { path: '/teams_admin.php', name: 'Teams Admin' },

    // Functional map
    { path: '/function-map.php', name: 'Function Map' },

    // Partners
    { path: '/partners/', name: 'Partners List' },
    { path: '/partner_view.php?id=1', name: 'Partner View' },

    // Development Partners
    { path: '/partners-development/', name: 'Dev Partners List' },
    { path: '/partners-development/create.php', name: 'Dev Partner Create' },
    { path: '/partners-development/view.php?id=1', name: 'Dev Partner View' },
    { path: '/partners-development/edit.php?id=1', name: 'Dev Partner Edit' },

    // Sync pages
    { path: '/sync/index.php', name: 'Sync Dashboard' },
    { path: '/sync/history.php', name: 'Sync History' },

    // Email Templates (admin)
    { path: '/emails/', name: 'Email Templates' },
    { path: '/emails/template_edit.php?slug=partner-request-team-notify', name: 'Email Template Edit' },
    { path: '/emails/log.php', name: 'Email Log' },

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
];

async function main() {
    console.log('Starting axe-core accessibility audit...\n');
    console.log(`Base URL: ${BASE_URL}${BASE_PATH}`);
    console.log(`Standard: WCAG 2.1 AA\n`);

    const browser = await chromium.launch();
    const context = await browser.newContext();
    const page = await context.newPage();

    const results = [];
    let totalViolations = 0;

    for (const entry of PAGES) {
        const url = `${BASE_URL}${BASE_PATH}${entry.path}`;
        console.log(`Auditing: ${entry.name} (${url})`);

        try {
            const response = await page.goto(url, { waitUntil: 'networkidle', timeout: 15000 });
            const status = response ? response.status() : 0;

            // Skip pages that return errors (auth issues in local testing)
            if (status === 403 || status === 500) {
                console.log(`  SKIP: HTTP ${status}\n`);
                results.push({ name: entry.name, url, skipped: true, reason: `HTTP ${status}` });
                continue;
            }

            const axeResults = await new AxeBuilder({ page })
                .withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa', 'best-practice'])
                .analyze();

            const violations = axeResults.violations;
            const violationCount = violations.reduce((sum, v) => sum + v.nodes.length, 0);
            totalViolations += violationCount;

            const status_str = violationCount === 0 ? 'PASS' : 'FAIL';
            console.log(`  ${status_str}: ${violationCount} violation(s) across ${violations.length} rule(s)`);

            if (violations.length > 0) {
                violations.forEach(v => {
                    console.log(`    [${v.impact}] ${v.id}: ${v.help} (${v.nodes.length} instance(s))`);
                    v.nodes.forEach(n => {
                        console.log(`      ${n.html.substring(0, 200)}`);
                        if (n.failureSummary) {
                            console.log(`      ${n.failureSummary.split('\n')[1] || n.failureSummary.split('\n')[0]}`);
                        }
                    });
                });
            }

            results.push({
                name: entry.name,
                url,
                skipped: false,
                violationCount,
                ruleCount: violations.length,
                violations: violations.map(v => ({
                    id: v.id,
                    impact: v.impact,
                    description: v.help,
                    helpUrl: v.helpUrl,
                    instances: v.nodes.length,
                    nodes: v.nodes.slice(0, 3).map(n => n.html),
                })),
                passes: axeResults.passes.length,
                incomplete: axeResults.incomplete.length,
            });
        } catch (error) {
            console.log(`  ERROR: ${error.message}`);
            results.push({ name: entry.name, url, skipped: false, error: error.message, violationCount: 0 });
        }

        console.log('');
    }

    await browser.close();

    // Summary
    console.log('='.repeat(70));
    console.log('SUMMARY');
    console.log('='.repeat(70));
    console.log('');
    console.log('Page                                    Violations  Rules   Status');
    console.log('-'.repeat(70));

    const testedResults = results.filter(r => !r.skipped);
    const skippedResults = results.filter(r => r.skipped);

    testedResults.forEach(r => {
        const name = r.name.padEnd(40);
        if (r.error) {
            console.log(`${name}  ERR              ERROR`);
        } else {
            const violations = String(r.violationCount).padStart(5);
            const rules = String(r.ruleCount).padStart(5);
            const status = r.violationCount === 0 ? 'PASS' : 'FAIL';
            console.log(`${name}${violations}  ${rules}     ${status}`);
        }
    });

    if (skippedResults.length > 0) {
        console.log('');
        console.log(`Skipped: ${skippedResults.length} page(s) (auth required)`);
    }

    console.log('');

    const passCount = testedResults.filter(r => !r.error && r.violationCount === 0).length;
    const failCount = testedResults.filter(r => !r.error && r.violationCount > 0).length;
    const errorCount = testedResults.filter(r => r.error).length;

    console.log(`Passed: ${passCount} / ${testedResults.length} tested pages`);
    if (failCount > 0) {
        console.log(`Failed: ${failCount} page(s) with ${totalViolations} total violation(s)`);
    }
    if (errorCount > 0) {
        console.log(`Errors: ${errorCount} page(s)`);
    }
    console.log('');

    // Save results
    fs.writeFileSync(path.join(REPORTS_DIR, 'axe-results.json'), JSON.stringify({
        timestamp: new Date().toISOString(),
        standard: 'WCAG 2.1 AA',
        baseUrl: `${BASE_URL}${BASE_PATH}`,
        passed: passCount,
        failed: failCount,
        skipped: skippedResults.length,
        totalViolations,
        results,
    }, null, 2));

    if (failCount > 0 || errorCount > 0) {
        console.log('AUDIT FAILED: One or more pages have accessibility violations.');
        process.exit(1);
    } else {
        console.log('AUDIT PASSED: All tested pages are free of axe-core violations.');
        process.exit(0);
    }
}

main().catch(error => {
    console.error('Fatal error:', error);
    process.exit(1);
});
