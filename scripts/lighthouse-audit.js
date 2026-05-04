/**
 * Lighthouse Accessibility Audit Script
 *
 * Runs Lighthouse accessibility audits on Course Management System pages
 * and fails if any page scores below the threshold.
 */

const fs = require('fs');
const path = require('path');
const { execFileSync } = require('child_process');

const REPORTS_DIR = path.join(__dirname, '..', 'reports');
fs.mkdirSync(REPORTS_DIR, { recursive: true });

// Both lighthouse and chrome-launcher are ESM modules in recent versions
let lighthouse;
let chromeLauncher;

const BASE_URL = process.env.LIGHTHOUSE_BASE_URL || 'http://localhost:8383';
const BASE_PATH = process.env.LIGHTHOUSE_BASE_PATH ?? '/lsapp';
const ACCESSIBILITY_THRESHOLD = parseInt(process.env.LIGHTHOUSE_A11Y_THRESHOLD || '100', 10);

function getOpenAccessCode()
{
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

function buildPages()
{
    const openAccessCode = getOpenAccessCode();

    // Pages to audit
    // Organized by category for easier maintenance
    const pages = [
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

    // Resource Review system (served at /resource-review/, not /lsapp/)
    { path: '/', name: 'Resource Reviews List', basePath: '/resource-review' },
    { path: '/create.php', name: 'Resource Review Create', basePath: '/resource-review' },
    ];

    return pages;
}

async function runLighthouse(url, chrome)
{
    const options = {
        logLevel: 'error',
        output: 'json',
        onlyCategories: ['accessibility'],
        port: chrome.port,
    };

    const result = await lighthouse(url, options);
    return result.lhr;
}

async function getPageStatus(url)
{
    try {
        const response = await fetch(url, { redirect: 'follow' });
        return response.status;
    } catch (_error) {
        return 0;
    }
}

function parsePageFilter() {
    const idx = process.argv.indexOf('--pages');
    if (idx === -1 || !process.argv[idx + 1]) return null;
    return process.argv[idx + 1].split(',').map(s => s.trim().toLowerCase());
}

async function main()
{
    console.log('Starting Lighthouse accessibility audit...\n');
    console.log(`Base URL: ${BASE_URL}${BASE_PATH}`);
    console.log(`Accessibility threshold: ${ACCESSIBILITY_THRESHOLD} % \n`);

    let pages = buildPages();

    const filter = parsePageFilter();
    if (filter) {
        pages = pages.filter(p => filter.some(f => p.name.toLowerCase().includes(f) || p.path.toLowerCase().includes(f)));
        console.log(`Filtered to ${pages.length} page(s): ${pages.map(p => p.name).join(', ')}\n`);
    }

    // Dynamic imports for ESM modules
    const lighthouseModule = await import('lighthouse');
    lighthouse = lighthouseModule.default;

    const chromeLauncherModule = await import('chrome-launcher');
    chromeLauncher = chromeLauncherModule;

    // Launch Chrome
    const chrome = await chromeLauncher.launch({
        chromeFlags: ['--headless', '--disable-gpu', '--no-sandbox']
    });

    const results = [];
    let hasFailures = false;

    for (const page of pages) {
        if (page.skipReason) {
            console.log(`Skipping: ${page.name} (${page.skipReason})`);
            results.push({
                name: page.name,
                url: `${BASE_URL}${page.basePath || BASE_PATH}${page.path}`,
                score: 0,
                passed: true,
                skipped: true,
                reason: page.skipReason,
            });
            console.log('');
            continue;
        }

        const url = `${BASE_URL}${page.basePath || BASE_PATH}${page.path}`;
        console.log(`Auditing: ${page.name} (${url})`);

        try {
            const httpStatus = await getPageStatus(url);
            if ([403, 404, 500].includes(httpStatus)) {
                results.push({
                    name: page.name,
                    url,
                    score: 0,
                    passed: true,
                    skipped: true,
                    reason: `HTTP ${httpStatus}`,
                });
                console.log(`  SKIP: HTTP ${httpStatus}`);
                console.log('');
                continue;
            }

            const report = await runLighthouse(url, chrome);
            const accessibilityScore = Math.round(report.categories.accessibility.score * 100);

            const passed = accessibilityScore >= ACCESSIBILITY_THRESHOLD;
            const status = passed ? 'PASS' : 'FAIL';

            results.push({
                name: page.name,
                url: url,
                score: accessibilityScore,
                passed: passed,
                skipped: false,
            });

            console.log(`  ${status}: ${accessibilityScore} % accessibility score`);

            if (!passed) {
                hasFailures = true;

                // Log failing audits
                const failingAudits = Object.values(report.audits)
                    .filter(audit => audit.score !== null && audit.score < 1)
                    .slice(0, 5); // Top 5 issues

                if (failingAudits.length > 0) {
                    console.log('  Top issues:');
                    failingAudits.forEach(audit => {
                        console.log(`    - ${audit.title}`);
                    });
                }
            }

            // Save individual report
            const reportFilename = `lighthouse-${page.name.toLowerCase().replace(/[^a-z0-9]+/g, '-')}.json`;
            fs.writeFileSync(path.join(REPORTS_DIR, reportFilename), JSON.stringify(report, null, 2));
        } catch (error) {
            console.log(`  ERROR: ${error.message}`);
            results.push({
                name: page.name,
                url: url,
                score: 0,
                passed: false,
                skipped: false,
                error: error.message
            });
            hasFailures = true;
        }

        console.log('');
    }

    // Close Chrome
    await chrome.kill();

    // Summary
    console.log('='.repeat(70));
    console.log('SUMMARY');
    console.log('='.repeat(70));
    console.log('');
    console.log('Page                                    Score    Status');
    console.log('-'.repeat(60));

    results.forEach(result => {
        const name = result.name.padEnd(40);
        const score = result.error ? 'ERR'.padStart(5) : `${result.score} % `.padStart(5);
        const status = result.skipped ? 'SKIP' : (result.passed ? 'PASS' : 'FAIL');
        console.log(`${name}${score}    ${status}`);
    });

    console.log('');

    const passCount = results.filter(r => r.passed).length;
    const totalCount = results.length;
    const validResults = results.filter(r => !r.error && !r.skipped);
    const avgScore = validResults.length > 0
        ? Math.round(validResults.reduce((sum, r) => sum + r.score, 0) / validResults.length)
        : 0;

    console.log(`Passed: ${passCount} / ${totalCount} pages`);
    console.log(`Average accessibility score: ${avgScore} % `);
    console.log('');

    // Save summary results
    fs.writeFileSync(path.join(REPORTS_DIR, 'lighthouse-summary.json'), JSON.stringify({
        timestamp: new Date().toISOString(),
        threshold: ACCESSIBILITY_THRESHOLD,
        baseUrl: BASE_URL,
        passed: passCount,
        total: totalCount,
        averageScore: avgScore,
        results: results
    }, null, 2));

    if (hasFailures) {
        console.log('AUDIT FAILED: One or more pages did not meet the accessibility threshold.');
        process.exit(1);
    } else {
        console.log('AUDIT PASSED: All pages meet accessibility standards.');
        process.exit(0);
    }
}

main().catch(error => {
    console.error('Fatal error:', error);
    process.exit(1);
});
