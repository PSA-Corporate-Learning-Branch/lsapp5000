#!/usr/bin/env node
/**
 * Course Management System Screenshot Capture Script
 *
 * Captures screenshots of all key pages for documentation.
 *
 * Usage:
 *   node scripts/capture-screenshots.js
 *
 * Requirements:
 *   - Node.js 20+
 *   - Playwright (npm install && npx playwright install chromium)
 *   - Dev server running at localhost:8000
 *   - .env file with DEV_REMOTE_USER set
 *
 * To update screenshots, run this script and commit the changes.
 */

const { chromium } = require('playwright');
const path = require('path');
const fs = require('fs');

const BASE_URL = process.env.SCREENSHOT_BASE_URL || 'http://localhost:8383/lsapp';
const SCREENSHOT_DIR = path.join(__dirname, '..', 'docs', 'screenshots');

function sectionSlug(section) {
    return section.toLowerCase().replace(/\s+/g, '-');
}

// Record subresource failures (4xx/5xx responses, network errors, JS errors)
// so a page that screenshots "successfully" but with broken CSS/JS is visible
// in the run log instead of silently producing an unstyled capture.
function trackPageProblems(page, problems) {
    page.on('response', resp => {
        if (resp.status() >= 400) {
            problems.push(`${resp.status()} ${resp.url()}`);
        }
    });
    page.on('requestfailed', req => {
        problems.push(`${req.failure() ? req.failure().errorText : 'FAILED'} ${req.url()}`);
    });
    page.on('pageerror', err => {
        problems.push(`pageerror: ${err.message}`);
    });
}

function reportPageProblems(problems) {
    if (problems.length === 0) {
        return;
    }
    console.log(`  Problems (${problems.length}):`);
    for (const p of problems.slice(0, 8)) {
        console.log(`    ${p}`);
    }
    if (problems.length > 8) {
        console.log(`    ... and ${problems.length - 8} more`);
    }
    problems.length = 0;
}

// The test-site data-reset banner (includes/test_site_banner.php) renders on
// every page until its dismissal cookie is set. Without this it appears at the
// top of every screenshot, and its dismiss form owns the first submit button
// in the DOM, which breaks the wizard's button clicks.
async function dismissTestSiteBanner(context) {
    await context.addCookies([{
        name: 'tsb_dismissed',
        value: '1',
        domain: new URL(BASE_URL).hostname,
        path: '/'
    }]);
}

// All pages to capture - organized by section
const pages = [
    // =========================================================================
    // DASHBOARD
    // =========================================================================
    {
        name: 'dashboard',
        path: '/',
        description: 'Dashboard',
        section: 'Dashboard',
        waitFor: '.card'
    },
    {
        name: 'dashboard-dark',
        path: '/',
        description: 'Dashboard (Dark Mode)',
        section: 'Dashboard',
        waitFor: '.card',
        darkMode: true
    },

    // =========================================================================
    // COURSES
    // =========================================================================
    {
        name: 'courses-list',
        path: '/courses.php',
        description: 'Course Catalog',
        section: 'Courses',
        waitFor: '.card',
        capture: 'viewport'
    },
    {
        name: 'courses-list-dark',
        path: '/courses.php',
        description: 'Course Catalog (Dark Mode)',
        section: 'Courses',
        waitFor: '.card',
        darkMode: true,
        capture: 'viewport'
    },
    {
        name: 'courses-filtered',
        path: '/courses.php?status[]=Active&hub_include=yes',
        description: 'Course Catalog (Filtered)',
        section: 'Courses',
        waitFor: '.card',
        capture: 'viewport'
    },
    {
        name: 'course-view',
        path: '/course.php?id=FCON',
        description: 'Course Details',
        section: 'Courses',
        waitFor: '.card',
        maxHeight: 2000
    },
    {
        name: 'course-view-dark',
        path: '/course.php?id=FCON',
        description: 'Course Details (Dark Mode)',
        section: 'Courses',
        waitFor: '.card',
        darkMode: true,
        maxHeight: 2000
    },
    {
        name: 'course-edit',
        path: '/course_edit.php?id=FCON',
        description: 'Edit Course',
        section: 'Courses',
        waitFor: 'form'
    },

    // =========================================================================
    // CLASSES
    // =========================================================================
    {
        name: 'upcoming-classes',
        path: '/classes.php',
        description: 'Upcoming Classes',
        section: 'Classes',
        waitFor: '.card',
        capture: 'viewport'
    },
    {
        name: 'upcoming-classes-dark',
        path: '/classes.php',
        description: 'Upcoming Classes (Dark Mode)',
        section: 'Classes',
        waitFor: '.card',
        darkMode: true,
        capture: 'viewport'
    },
    {
        name: 'class-detail',
        path: '/class.php?id=CLS-001',
        description: 'Class Details',
        section: 'Classes',
        waitFor: '.card',
        maxHeight: 2000
    },
    {
        name: 'class-bulk-insert',
        path: '/class-bulk-insert.php?courseid=FCON',
        description: 'Request Class Dates',
        section: 'Classes',
        waitFor: 'form'
    },
    {
        name: 'requested-courses',
        path: '/requested_courses.php',
        description: 'Requested Courses',
        section: 'Courses',
        waitFor: '.container-fluid',
        capture: 'viewport'
    },
    {
        name: 'course-request',
        path: '/course_request.php',
        description: 'Course Request Form',
        section: 'Courses',
        waitFor: 'form'
    },

    // =========================================================================
    // PEOPLE
    // =========================================================================
    {
        name: 'people-list',
        path: '/people.php',
        description: 'People Directory',
        section: 'People',
        waitFor: '.card',
        capture: 'viewport'
    },
    {
        name: 'people-list-dark',
        path: '/people.php',
        description: 'People Directory (Dark Mode)',
        section: 'People',
        waitFor: '.card',
        darkMode: true,
        capture: 'viewport'
    },
    {
        name: 'person-view',
        path: '/person.php?id=jmoreau',
        description: 'Person Profile',
        section: 'People',
        waitFor: '.card'
    },
    {
        name: 'person-edit',
        path: '/person_edit.php?id=jmoreau',
        description: 'Edit Person',
        section: 'People',
        waitFor: 'form'
    },

    // =========================================================================
    // TEAMS
    // =========================================================================
    {
        name: 'teams',
        path: '/teams.php?expand',
        description: 'Teams',
        section: 'Teams',
        waitFor: 'details',
        capture: 'viewport'
    },
    {
        name: 'teams-dark',
        path: '/teams.php?expand',
        description: 'Teams (Dark Mode)',
        section: 'Teams',
        waitFor: 'details',
        darkMode: true,
        capture: 'viewport'
    },
    {
        name: 'teams-admin',
        path: '/teams_admin.php',
        description: 'Teams Admin',
        section: 'Teams',
        waitFor: '.card'
    },
    {
        name: 'function-map',
        path: '/function-map.php',
        description: 'Function Map',
        section: 'Teams',
        waitFor: '.container-fluid',
        capture: 'viewport'
    },

    // =========================================================================
    // PARTNERS
    // =========================================================================
    {
        name: 'partners-list',
        path: '/partners/',
        description: 'Partners List',
        section: 'Partners',
        waitFor: '.container-fluid',
        capture: 'viewport'
    },
    {
        name: 'partner-view',
        path: '/partner_view.php?id=1',
        description: 'Partner Details',
        section: 'Partners',
        waitFor: '.card'
    },
    {
        name: 'dev-partners-list',
        path: '/partners-development/',
        description: 'Development Partners',
        section: 'Partners',
        waitFor: '.card',
        capture: 'viewport'
    },
    {
        name: 'dev-partner-view',
        path: '/partners-development/view.php?id=1',
        description: 'Development Partner Details',
        section: 'Partners',
        waitFor: '.card'
    },

    // =========================================================================
    // VENUES
    // =========================================================================
    {
        name: 'venues-list',
        path: '/venues/',
        description: 'Venues',
        section: 'Venues',
        waitFor: '.container-fluid',
        capture: 'viewport'
    },

    // =========================================================================
    // CHANGE REQUESTS
    // =========================================================================
    {
        name: 'change-requests-list',
        path: '/course-changes/',
        description: 'Change Requests List',
        section: 'Change Requests',
        waitFor: '.card',
        capture: 'viewport'
    },
    {
        name: 'change-requests-list-dark',
        path: '/course-changes/',
        description: 'Change Requests List (Dark Mode)',
        section: 'Change Requests',
        waitFor: '.card',
        darkMode: true,
        capture: 'viewport'
    },
    // Wizard steps 1-8 are captured separately via captureWizardSteps()
    {
        name: 'change-request-view',
        path: '/course-changes/view.php?id=CHG-TEST-001',
        description: 'View Change Request',
        section: 'Change Requests',
        waitFor: '.card'
    },
    {
        name: 'change-request-view-new',
        path: '/course-changes/view.php?id=CHG-TEST-001&new=1',
        description: 'View Change Request (First Load Modal)',
        section: 'Change Requests',
        waitFor: '.modal',
        maxHeight: 1200,
        actions: [
            { type: 'wait', ms: 1000 }
        ]
    },
    {
        name: 'change-request-guidance',
        path: '/course-changes/guidance.php',
        description: 'Change Request Guidance',
        section: 'Change Requests',
        waitFor: '.card'
    },

    // =========================================================================
    // COURSE TEAM ROLES
    // =========================================================================
    {
        name: 'course-roles-overview',
        path: '/course_roles.php',
        description: 'Course Team Roles Overview',
        section: 'Course Team Roles',
        waitFor: '.card'
    },
    {
        name: 'course-roles-steward',
        path: '/course_roles.php?role=Course+Steward',
        description: 'Course Team Roles — Stewards',
        section: 'Course Team Roles',
        waitFor: 'table',
        capture: 'viewport'
    },

    // =========================================================================
    // EMAIL
    // =========================================================================
    {
        name: 'email-templates',
        path: '/settings/email-notifications.php?tab=templates',
        description: 'Email Templates',
        section: 'Email',
        waitFor: '.card',
        capture: 'viewport'
    },
    {
        name: 'email-template-edit',
        path: '/settings/email-template-edit.php?slug=partner-request-team-notify',
        description: 'Edit Email Template',
        section: 'Email',
        waitFor: 'form'
    },
    {
        name: 'email-log',
        path: '/settings/email-notifications.php?tab=log',
        description: 'Email Send Log',
        section: 'Email',
        waitFor: '.container-fluid',
        capture: 'viewport'
    },

    // =========================================================================
    // DATA SYNC
    // =========================================================================
    {
        name: 'sync-dashboard',
        path: '/sync/index.php',
        description: 'Sync Dashboard',
        section: 'Data Sync',
        waitFor: '.card'
    },
    {
        name: 'sync-enrolment',
        path: '/sync/index.php?tab=enrolment',
        description: 'Enrolment Sync',
        section: 'Data Sync',
        waitFor: '.card'
    },
    {
        name: 'sync-history',
        path: '/sync/history.php',
        description: 'Sync History',
        section: 'Data Sync',
        waitFor: '.card'
    },

    // =========================================================================
    // ADMIN & AUDIT
    // =========================================================================
    {
        name: 'admin-dashboard',
        path: '/admin.php',
        description: 'Admin Dashboard',
        section: 'Admin',
        waitFor: '.card'
    },
    {
        name: 'audit-log',
        path: '/audit/',
        description: 'Audit Log',
        section: 'Admin',
        waitFor: '.container-fluid',
        capture: 'viewport'
    },
    {
        name: 'activity-feed',
        path: '/activity.php',
        description: 'Activity Feed',
        section: 'Admin',
        waitFor: '.list-group',
        maxHeight: 2000
    },
    {
        name: 'taxonomy',
        path: '/taxonomy.php',
        description: 'Taxonomy Management',
        section: 'Admin',
        waitFor: '.card',
        capture: 'viewport'
    },
    {
        name: 'settings',
        path: '/settings/',
        description: 'Settings Hub',
        section: 'Admin',
        waitFor: '.card'
    },

    // =========================================================================
    // LEARNING INVENTORY
    // =========================================================================
    {
        name: 'content-inventory',
        path: '/content-inventory/',
        description: 'Content Inventory Dashboard',
        section: 'Content Inventory',
        waitFor: 'h1',
        capture: 'viewport'
    },
    {
        name: 'content-inventory-files',
        path: '/content-inventory/files.php',
        description: 'Content Inventory Files',
        section: 'Content Inventory',
        waitFor: '.card',
        capture: 'viewport'
    },
    {
        name: 'content-inventory-queue',
        path: '/content-inventory/queue.php',
        description: 'Content Inventory Queue',
        section: 'Content Inventory',
        waitFor: '.card',
        capture: 'viewport'
    },

    // =========================================================================
    // SAVED QUERIES
    // =========================================================================
    {
        name: 'saved-queries',
        path: '/queries/',
        description: 'Saved Queries',
        section: 'Saved Queries',
        waitFor: '.container-fluid',
        capture: 'viewport'
    },
    {
        name: 'saved-query-create',
        path: '/queries/create.php',
        description: 'Create Saved Query',
        section: 'Saved Queries',
        waitFor: 'form'
    },

    // =========================================================================
    // RESOURCE REVIEWS
    // =========================================================================
    {
        name: 'resource-reviews',
        path: '/../resource-review/',
        description: 'Resource Reviews',
        section: 'Resource Reviews',
        waitFor: '.card',
        capture: 'viewport'
    },
    {
        name: 'resource-review-create',
        path: '/../resource-review/create.php',
        description: 'Create Resource Review',
        section: 'Resource Reviews',
        waitFor: 'form',
        maxHeight: 2000
    },

    // =========================================================================
    // SEARCH
    // =========================================================================
    {
        name: 'search-results',
        path: '/search.php?q=leadership',
        description: 'Search Results',
        section: 'Search',
        waitFor: '.container-fluid',
        capture: 'viewport'
    }
];

async function captureScreenshots()
{
    // Ensure screenshot directory exists
    if (!fs.existsSync(SCREENSHOT_DIR)) {
        fs.mkdirSync(SCREENSHOT_DIR, { recursive: true });
    }

    console.log('Course Management System - Screenshot Capture');
    console.log('='.repeat(50));
    console.log(`Base URL: ${BASE_URL}`);
    console.log(`Output directory: ${SCREENSHOT_DIR}`);
    console.log(`Total pages: ${pages.length} + 8 wizard steps`);
    console.log('');

    const browser = await chromium.launch({
        headless: true
    });

    const results = [];

    for (const page of pages) {
        const context = await browser.newContext({
            viewport: { width: 1280, height: 800 },
            colorScheme: page.darkMode ? 'dark' : 'light'
        });
        await dismissTestSiteBanner(context);

        const browserPage = await context.newPage();
        const pageProblems = [];
        trackPageProblems(browserPage, pageProblems);
        const url = `${BASE_URL}${page.path}`;
        const slug = sectionSlug(page.section || 'other');
        const sectionDir = path.join(SCREENSHOT_DIR, slug);
        if (!fs.existsSync(sectionDir)) {
            fs.mkdirSync(sectionDir, { recursive: true });
        }
        const filename = `${page.name}.png`;
        const filepath = path.join(sectionDir, filename);

        try {
            console.log(`Capturing: ${page.description}`);
            console.log(`  URL: ${url}`);

            const response = await browserPage.goto(url, {
                waitUntil: 'networkidle',
                timeout: 60000
            });

            // Log response status
            const status = response.status();
            console.log(`  HTTP Status: ${status}`);

            if (status === 403) {
                throw new Error('Authentication failed (403 Forbidden)');
            }

            if (status !== 200) {
                throw new Error(`Unexpected status code: ${status}`);
            }

            // Wait for specific element if specified
            if (page.waitFor) {
                await browserPage.waitForSelector(page.waitFor, { timeout: 30000 });
            }

            // Execute any actions before capturing
            if (page.actions && page.actions.length > 0) {
                for (const action of page.actions) {
                    if (action.type === 'click') {
                        await browserPage.click(action.selector);
                        console.log(`  Action: clicked ${action.selector}`);
                    } else if (action.type === 'fill') {
                        await browserPage.fill(action.selector, action.value);
                        console.log(`  Action: filled ${action.selector}`);
                    } else if (action.type === 'select') {
                        await browserPage.selectOption(action.selector, action.value);
                        console.log(`  Action: selected ${action.value}`);
                    } else if (action.type === 'wait') {
                        await browserPage.waitForTimeout(action.ms || 500);
                        console.log(`  Action: waited ${action.ms}ms`);
                    }
                }
                // Wait for UI updates after actions
                await browserPage.waitForTimeout(300);
            }

            // Small delay for animations to settle
            await browserPage.waitForTimeout(500);

            // Take screenshot (full page unless capture: 'viewport' or maxHeight set)
            if (page.maxHeight) {
                await browserPage.screenshot({
                    path: filepath,
                    clip: { x: 0, y: 0, width: 1280, height: page.maxHeight }
                });
            } else {
                const fullPage = page.capture !== 'viewport';
                await browserPage.screenshot({
                    path: filepath,
                    fullPage: fullPage
                });
            }

            console.log(`  Saved: ${slug}/${filename}`);
            results.push({ name: page.name, success: true, file: `${slug}/${filename}`, page });

        } catch (error) {
            console.error(`  ERROR: ${error.message}`);

            // Capture debug screenshot on failure
            try {
                const debugFilename = `debug-${page.name}.png`;
                const debugFilepath = path.join(sectionDir, debugFilename);
                await browserPage.screenshot({ path: debugFilepath, fullPage: true });
                console.error(`  Debug screenshot saved: ${debugFilename}`);

                // Log page content for debugging
                const title = await browserPage.title();
                console.error(`  Page title: ${title}`);
            } catch (debugError) {
                console.error(`  Could not capture debug info: ${debugError.message}`);
            }

            results.push({ name: page.name, success: false, error: error.message, page });
        }

        reportPageProblems(pageProblems);
        await context.close();
    }

    // =========================================================================
    // WIZARD STEPS — needs a single browser context to maintain session
    // =========================================================================
    console.log('');
    console.log('Capturing Change Request Wizard Steps...');

    const wizardSteps = [
        { step: 1, name: 'wizard-step1-category', description: 'Wizard Step 1 — Category' },
        { step: 2, name: 'wizard-step2-scope', description: 'Wizard Step 2 — Scope & Urgency' },
        { step: 3, name: 'wizard-step3-describe', description: 'Wizard Step 3 — Describe' },
        { step: 4, name: 'wizard-step4-approval', description: 'Wizard Step 4 — Approval' },
        { step: 5, name: 'wizard-step5-assignment', description: 'Wizard Step 5 — Assignment' },
        { step: 6, name: 'wizard-step6-links-files', description: 'Wizard Step 6 — Links & Files' },
        { step: 7, name: 'wizard-step7-directions', description: 'Wizard Step 7 — Final Directions' },
        { step: 8, name: 'wizard-step8-review', description: 'Wizard Step 8 — Review & Notify' }
    ];

    let wizContext = null;
    let wizPage = null;
    const wizProblems = [];
    try {
        // Single context keeps session cookies across steps
        wizContext = await browser.newContext({
            viewport: { width: 1280, height: 800 },
            colorScheme: 'light'
        });
        await dismissTestSiteBanner(wizContext);
        wizPage = await wizContext.newPage();
        trackPageProblems(wizPage, wizProblems);

        // Step 1: Load category selection (GET)
        const step1Url = `${BASE_URL}/course-changes/create.php?courseid=FCON`;
        await wizPage.goto(step1Url, { waitUntil: 'networkidle', timeout: 60000 });

        // Verify we didn't get redirected (course must exist in seeded data)
        const currentUrl = wizPage.url();
        if (!currentUrl.includes('create.php')) {
            throw new Error(`Redirected to ${currentUrl} — FCON may not exist in the database. Ensure seed-lighthouse-data.php has been run.`);
        }

        const wizDir = path.join(SCREENSHOT_DIR, 'change-requests');
        if (!fs.existsSync(wizDir)) {
            fs.mkdirSync(wizDir, { recursive: true });
        }

        await wizPage.waitForSelector('.stepper', { timeout: 10000 });
        await wizPage.waitForTimeout(500);
        const step1File = path.join(wizDir, 'wizard-step1-category.png');
        await wizPage.screenshot({ path: step1File, fullPage: true });
        console.log('  Captured: Step 1 — Category');
        reportPageProblems(wizProblems);
        results.push({ name: 'wizard-step1-category', success: true, file: 'change-requests/wizard-step1-category.png',
            page: { description: 'Wizard Step 1 — Category', section: 'Change Requests', path: '/course-changes/create.php?courseid=FCON&step=1' } });

        // Submit step 1: click the first enabled category's Select button
        const firstCategoryBtn = await wizPage.locator('form:has(input[name="category"]) button[type="submit"]:not([disabled])').first();
        await firstCategoryBtn.click();
        await wizPage.waitForURL(/step=2/, { timeout: 15000 });
        await wizPage.waitForSelector('.card', { timeout: 10000 });
        await wizPage.waitForTimeout(500);
        const step2File = path.join(wizDir, 'wizard-step2-scope.png');
        await wizPage.screenshot({ path: step2File, fullPage: true });
        console.log('  Captured: Step 2 — Scope & Urgency');
        results.push({ name: 'wizard-step2-scope', success: true, file: 'change-requests/wizard-step2-scope.png',
            page: { description: 'Wizard Step 2 — Scope & Urgency', section: 'Change Requests', path: '/course-changes/create.php?courseid=FCON&step=2' } });

        // Submit step 2: select scope and continue
        await wizPage.selectOption('#scope', 'Moderate');
        await wizPage.click('form:has(input[name="current_step"]) button.btn-primary[type="submit"]');
        await wizPage.waitForURL(/step=3/, { timeout: 10000 });
        await wizPage.waitForSelector('.card', { timeout: 10000 });
        await wizPage.waitForTimeout(500);
        const step3File = path.join(wizDir, 'wizard-step3-describe.png');
        await wizPage.screenshot({ path: step3File, fullPage: true });
        console.log('  Captured: Step 3 — Describe');
        results.push({ name: 'wizard-step3-describe', success: true, file: 'change-requests/wizard-step3-describe.png',
            page: { description: 'Wizard Step 3 — Describe', section: 'Change Requests', path: '/course-changes/create.php?courseid=FCON&step=3' } });

        // Submit step 3: drive the EasyMDE instance directly so the hidden textarea stays in sync.
        await wizPage.locator('textarea[name="description"]').evaluate((ta, value) => {
            if (ta._easymde) {
                ta._easymde.value(value);
                ta._easymde.codemirror.save();
            } else {
                ta.value = value;
                ta.dispatchEvent(new Event('input', { bubbles: true }));
                ta.dispatchEvent(new Event('change', { bubbles: true }));
            }
        }, 'Update the course materials to reflect the new accessibility guidelines published in Q1 2026. This includes revised slide content, updated facilitator notes, and new handout materials.');
        await wizPage.click('form:has(input[name="current_step"]) button.btn-primary[type="submit"]');
        await wizPage.waitForURL(/step=4/, { timeout: 10000 });
        await wizPage.waitForSelector('.card', { timeout: 10000 });
        await wizPage.waitForTimeout(500);
        const step4File = path.join(wizDir, 'wizard-step4-approval.png');
        await wizPage.screenshot({ path: step4File, fullPage: true });
        console.log('  Captured: Step 4 — Approval');
        results.push({ name: 'wizard-step4-approval', success: true, file: 'change-requests/wizard-step4-approval.png',
            page: { description: 'Wizard Step 4 — Approval', section: 'Change Requests', path: '/course-changes/create.php?courseid=FCON&step=4' } });

        // Submit step 4: continue with defaults
        await wizPage.click('form:has(input[name="current_step"]) button.btn-primary[type="submit"]');
        await wizPage.waitForURL(/step=5/, { timeout: 10000 });
        await wizPage.waitForSelector('.card', { timeout: 10000 });
        await wizPage.waitForTimeout(500);
        const step5File = path.join(wizDir, 'wizard-step5-assignment.png');
        await wizPage.screenshot({ path: step5File, fullPage: true });
        console.log('  Captured: Step 5 — Assignment');
        results.push({ name: 'wizard-step5-assignment', success: true, file: 'change-requests/wizard-step5-assignment.png',
            page: { description: 'Wizard Step 5 — Assignment', section: 'Change Requests', path: '/course-changes/create.php?courseid=FCON&step=5' } });

        // Submit step 5: continue
        await wizPage.click('form:has(input[name="current_step"]) button.btn-primary[type="submit"]');
        await wizPage.waitForURL(/step=6/, { timeout: 10000 });
        await wizPage.waitForSelector('.card', { timeout: 10000 });
        await wizPage.waitForTimeout(500);
        const step6File = path.join(wizDir, 'wizard-step6-links-files.png');
        await wizPage.screenshot({ path: step6File, fullPage: true });
        console.log('  Captured: Step 6 — Links & Files');
        results.push({ name: 'wizard-step6-links-files', success: true, file: 'change-requests/wizard-step6-links-files.png',
            page: { description: 'Wizard Step 6 — Links & Files', section: 'Change Requests', path: '/course-changes/create.php?courseid=FCON&step=6' } });

        // Submit step 6: continue
        await wizPage.click('form:has(input[name="current_step"]) button.btn-primary[type="submit"]');
        await wizPage.waitForURL(/step=7/, { timeout: 10000 });
        await wizPage.waitForSelector('.card', { timeout: 10000 });
        await wizPage.waitForTimeout(500);
        const step7File = path.join(wizDir, 'wizard-step7-directions.png');
        await wizPage.screenshot({ path: step7File, fullPage: true });
        console.log('  Captured: Step 7 — Final Directions');
        results.push({ name: 'wizard-step7-directions', success: true, file: 'change-requests/wizard-step7-directions.png',
            page: { description: 'Wizard Step 7 — Final Directions', section: 'Change Requests', path: '/course-changes/create.php?courseid=FCON&step=7' } });

        // Submit step 7: continue to review
        await wizPage.click('form:has(input[name="current_step"]) button.btn-primary[type="submit"]');
        await wizPage.waitForURL(/step=8/, { timeout: 10000 });
        await wizPage.waitForSelector('.card', { timeout: 10000 });
        await wizPage.waitForTimeout(500);
        const step8File = path.join(wizDir, 'wizard-step8-review.png');
        await wizPage.screenshot({ path: step8File, fullPage: true });
        console.log('  Captured: Step 8 — Review & Notify');
        results.push({ name: 'wizard-step8-review', success: true, file: 'change-requests/wizard-step8-review.png',
            page: { description: 'Wizard Step 8 — Review & Notify', section: 'Change Requests', path: '/course-changes/create.php?courseid=FCON&step=8' } });

        reportPageProblems(wizProblems);
        await wizContext.close();
    } catch (error) {
        console.error(`  Wizard capture error: ${error.message}`);
        if (wizPage) {
            console.error(`  Wizard URL at failure: ${wizPage.url()}`);
            reportPageProblems(wizProblems);
            try {
                const debugFile = path.join(SCREENSHOT_DIR, 'change-requests', 'debug-wizard-failure.png');
                await wizPage.screenshot({ path: debugFile, fullPage: true });
                console.error(`  Debug screenshot saved: ${debugFile}`);
            } catch (debugError) {
                console.error(`  Could not capture debug screenshot: ${debugError.message}`);
            }
        }
        results.push({ name: 'wizard-steps', success: false, error: error.message,
            page: { description: 'Change Request Wizard', section: 'Change Requests', path: '' } });
    }

    await browser.close();

    // Summary
    console.log('');
    console.log('='.repeat(50));
    console.log('Screenshot Capture Complete');
    console.log('='.repeat(50));

    const successful = results.filter(r => r.success).length;
    const failed = results.filter(r => !r.success).length;

    console.log(`Successful: ${successful}/${results.length}`);
    console.log(`Failed: ${failed}`);
    console.log(`Output directory: ${SCREENSHOT_DIR}`);

    if (failed > 0) {
        console.log('');
        console.log('Failed captures:');
        results.filter(r => !r.success).forEach(r => {
            console.log(`  - ${r.name}: ${r.error}`);
        });
    }

    // Generate markdown index
    const indexPath = path.join(SCREENSHOT_DIR, 'README.md');
    const indexContent = generateIndex(results.filter(r => r.success));
    fs.writeFileSync(indexPath, indexContent);
    console.log('');
    console.log(`Generated index: ${indexPath}`);

    // Exit with error if any failed
    if (failed > 0) {
        process.exit(1);
    }
}

function generateIndex(screenshots)
{
    // Group by section
    const sections = {};
    for (const screenshot of screenshots) {
        const section = screenshot.page.section || 'Other';
        if (!sections[section]) {
            sections[section] = [];
        }
        sections[section].push(screenshot);
    }

    let md = `# Course Management System Screenshots

Generated: ${new Date().toISOString().split('T')[0]}

These screenshots are automatically generated by \`scripts/capture-screenshots.js\`, organized into section folders.

To regenerate locally:
\`\`\`bash
php scripts/seed-lighthouse-data.php
echo "DEV_REMOTE_USER=lighthouse-user" > .env
php -S localhost:8000 &
npm run screenshots
\`\`\`

| Section | Screenshots | Folder |
|---------|-------------|--------|
`;

    for (const sectionName of Object.keys(sections)) {
        const slug = sectionSlug(sectionName);
        const count = sections[sectionName].length;
        md += `| [${sectionName}](${slug}/) | ${count} | \`${slug}/\` |\n`;
    }

    md += `\n`;

    // Generate per-section README files
    for (const sectionName of Object.keys(sections)) {
        const slug = sectionSlug(sectionName);
        const sectionDir = path.join(SCREENSHOT_DIR, slug);
        if (!fs.existsSync(sectionDir)) {
            fs.mkdirSync(sectionDir, { recursive: true });
        }

        let sectionMd = `# ${sectionName}\n\n`;
        for (const screenshot of sections[sectionName]) {
            const filename = path.basename(screenshot.file);
            sectionMd += `## ${screenshot.page.description}\n\n`;
            sectionMd += `**Path:** \`${screenshot.page.path}\`\n\n`;
            sectionMd += `![${screenshot.page.description}](${filename})\n\n`;
        }

        fs.writeFileSync(path.join(sectionDir, 'README.md'), sectionMd);
    }

    return md;
}

// Run
captureScreenshots().catch(err => {
    console.error('Fatal error:', err);
    process.exit(1);
});
