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
        path: '/course.php?id=COURSE001',
        description: 'Course Details',
        section: 'Courses',
        waitFor: '.card',
        maxHeight: 2000
    },
    {
        name: 'course-view-dark',
        path: '/course.php?id=COURSE001',
        description: 'Course Details (Dark Mode)',
        section: 'Courses',
        waitFor: '.card',
        darkMode: true,
        maxHeight: 2000
    },
    {
        name: 'course-edit',
        path: '/course_edit.php?id=COURSE001',
        description: 'Edit Course',
        section: 'Courses',
        waitFor: 'form'
    },

    // =========================================================================
    // CLASSES
    // =========================================================================
    {
        name: 'upcoming-classes',
        path: '/upcoming_classes.php',
        description: 'Upcoming Classes',
        section: 'Classes',
        waitFor: '.card',
        capture: 'viewport'
    },
    {
        name: 'upcoming-classes-dark',
        path: '/upcoming_classes.php',
        description: 'Upcoming Classes (Dark Mode)',
        section: 'Classes',
        waitFor: '.card',
        darkMode: true,
        capture: 'viewport'
    },
    {
        name: 'class-detail',
        path: '/class.php?id=CLASS001',
        description: 'Class Details',
        section: 'Classes',
        waitFor: '.card',
        maxHeight: 2000
    },
    {
        name: 'class-bulk-insert',
        path: '/class-bulk-insert.php?courseid=COURSE001',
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
        path: '/person_view.php?id=jsmith',
        description: 'Person Profile',
        section: 'People',
        waitFor: '.card'
    },
    {
        name: 'person-edit',
        path: '/person_edit.php?id=jsmith',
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
        path: '/venues.php',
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
    {
        name: 'change-request-create',
        path: '/course-changes/create.php?courseid=COURSE001',
        description: 'Create Change Request — Category Selection',
        section: 'Change Requests',
        waitFor: '.card'
    },
    {
        name: 'change-request-view',
        path: '/course-changes/view.php?id=CHG-TEST-001',
        description: 'View Change Request',
        section: 'Change Requests',
        waitFor: '.card'
    },
    {
        name: 'change-request-guidance',
        path: '/course-changes/guidance.php',
        description: 'Change Request Guidance',
        section: 'Change Requests',
        waitFor: '.card'
    },

    // =========================================================================
    // EMAIL
    // =========================================================================
    {
        name: 'email-templates',
        path: '/emails/',
        description: 'Email Templates',
        section: 'Email',
        waitFor: '.card',
        capture: 'viewport'
    },
    {
        name: 'email-template-edit',
        path: '/emails/template_edit.php?slug=partner-request-team-notify',
        description: 'Edit Email Template',
        section: 'Email',
        waitFor: 'form'
    },
    {
        name: 'email-log',
        path: '/emails/log.php',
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
        name: 'learning-inventory',
        path: '/learning-inventory/',
        description: 'Learning Inventory Dashboard',
        section: 'Learning Inventory',
        waitFor: '.card',
        capture: 'viewport'
    },
    {
        name: 'learning-inventory-files',
        path: '/learning-inventory/files.php',
        description: 'Learning Inventory Files',
        section: 'Learning Inventory',
        waitFor: '.card',
        capture: 'viewport'
    },
    {
        name: 'learning-inventory-queue',
        path: '/learning-inventory/queue.php',
        description: 'Learning Inventory Queue',
        section: 'Learning Inventory',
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
    console.log(`Total pages: ${pages.length}`);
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

        const browserPage = await context.newPage();
        const url = `${BASE_URL}${page.path}`;
        const filename = `${page.name}.png`;
        const filepath = path.join(SCREENSHOT_DIR, filename);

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

            console.log(`  Saved: ${filename}`);
            results.push({ name: page.name, success: true, file: filename, page });

        } catch (error) {
            console.error(`  ERROR: ${error.message}`);

            // Capture debug screenshot on failure
            try {
                const debugFilename = `debug-${page.name}.png`;
                const debugFilepath = path.join(SCREENSHOT_DIR, debugFilename);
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

        await context.close();
    }

    await browser.close();

    // Summary
    console.log('');
    console.log('='.repeat(50));
    console.log('Screenshot Capture Complete');
    console.log('='.repeat(50));

    const successful = results.filter(r => r.success).length;
    const failed = results.filter(r => !r.success).length;

    console.log(`Successful: ${successful}/${pages.length}`);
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

These screenshots are automatically generated by \`scripts/capture-screenshots.js\`.

To regenerate locally:
\`\`\`bash
php scripts/seed-lighthouse-data.php
echo "DEV_REMOTE_USER=lighthouse-user" > .env
php -S localhost:8000 &
npm run screenshots
\`\`\`

## Table of Contents

`;

    // Generate TOC
    for (const sectionName of Object.keys(sections)) {
        const anchor = sectionName.toLowerCase().replace(/\s+/g, '-');
        md += `- [${sectionName}](#${anchor})\n`;
        for (const screenshot of sections[sectionName]) {
            const pageAnchor = screenshot.page.description
                .toLowerCase()
                .replace(/[^a-z0-9\s-]/g, '')
                .replace(/\s+/g, '-');
            md += `  - [${screenshot.page.description}](#${pageAnchor})\n`;
        }
    }

    md += `\n---\n\n`;

    // Generate sections with screenshots
    for (const sectionName of Object.keys(sections)) {
        md += `## ${sectionName}\n\n`;

        for (const screenshot of sections[sectionName]) {
            md += `### ${screenshot.page.description}\n\n`;
            md += `**Path:** \`${screenshot.page.path}\`\n\n`;
            md += `![${screenshot.page.description}](${screenshot.file})\n\n`;
        }
    }

    return md;
}

// Run
captureScreenshots().catch(err => {
    console.error('Fatal error:', err);
    process.exit(1);
});
