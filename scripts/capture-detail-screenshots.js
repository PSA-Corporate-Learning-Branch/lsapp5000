#!/usr/bin/env node
/**
 * Targeted UI Detail Screenshot Capture
 *
 * Captures cropped screenshots of specific UI elements for documentation.
 * Uses Playwright element selectors to screenshot just the relevant part.
 * Outputs into section subdirectories matching capture-screenshots.js.
 *
 * Usage:
 *   node scripts/capture-detail-screenshots.js
 */

const { chromium } = require('playwright');
const path = require('path');
const fs = require('fs');

const BASE_URL = process.env.SCREENSHOT_BASE_URL || 'http://localhost:8383/lsapp';
const SCREENSHOT_DIR = path.join(__dirname, '..', 'docs', 'screenshots');

// Each entry: { name, url, selector, section, padding?, actions? }
// selector: CSS selector for the element to screenshot
// section: section folder slug (must match capture-screenshots.js sections)
// padding: extra pixels around the element (default 8)
// actions: async function to run before screenshot (click dropdowns, etc.)
const captures = [
    // Newsletter send page - sidebar sections
    {
        name: 'newsletter-send-subscribers',
        url: '/newsletters/send_newsletter.php?newsletter_id=2',
        selector: '.col-md-3 .row.g-2',
        section: 'email',
        description: 'Subscriber count and sending time widgets',
    },
    {
        name: 'newsletter-send-template',
        url: '/newsletters/send_newsletter.php?newsletter_id=2',
        selector: '.col-md-3 select[name="template_id"]',
        section: 'email',
        padding: 20,
        description: 'Template selector dropdown',
    },
    {
        name: 'newsletter-send-attachment',
        url: '/newsletters/send_newsletter.php?newsletter_id=2',
        selector: '.col-md-3 select[name="attach_query_id"]',
        section: 'email',
        padding: 40,
        description: 'Saved query attachment dropdown',
    },
    {
        name: 'newsletter-send-schedule',
        url: '/newsletters/send_newsletter.php?newsletter_id=2',
        selector: '.col-md-3 input[name="scheduled_for"]',
        section: 'email',
        padding: 80,
        description: 'Schedule controls in sidebar',
    },

    // Course page - delivery/topic/audience widgets
    {
        name: 'course-taxonomy-widgets',
        url: '/course.php?id=FCON',
        selector: '.row.g-2.mb-3',
        section: 'courses',
        description: 'Delivery, Topic, and Audience widget cards',
    },
    // Course page - sidebar action buttons
    {
        name: 'course-sidebar-actions',
        url: '/course.php?id=FCON',
        selector: '.col-md-3 .d-grid',
        section: 'courses',
        description: 'Launch, Request Change, Edit buttons',
    },
    // Course page - steward/developer warnings
    {
        name: 'course-team-warnings',
        url: '/course.php?id=FCON',
        selector: '#team',
        section: 'courses',
        padding: 60,
        description: 'Course team section with role warnings',
    },

    // People page - leadership table
    {
        name: 'people-leadership-table',
        url: '/people.php',
        selector: '.card.border-primary-subtle',
        section: 'people',
        description: 'Leadership table with directors',
    },
    // People page - batch audit button
    {
        name: 'people-audit-button',
        url: '/people.php',
        selector: '#batchAuditForm',
        section: 'people',
        padding: 30,
        description: 'Batch audit button with last audit time',
    },

    // Teams page - ED card
    {
        name: 'teams-ed-card',
        url: '/teams.php',
        selector: '.card.border-primary-subtle',
        section: 'teams',
        description: 'Executive Director prominence card',
    },
    // Teams page - team functions section (first expanded team)
    {
        name: 'teams-functions',
        url: '/teams.php?expand',
        selector: '.team-section[open] .card-body .row',
        section: 'teams',
        description: 'Team 50/50 layout with people and functions',
    },

    // Person page - profile card
    {
        name: 'person-profile-card',
        url: '/person.php?id=jmoreau',
        selector: '.col-md-4 .card',
        section: 'people',
        description: 'Person profile card with photo and contact info',
    },
    // Person page - sidebar metadata
    {
        name: 'person-sidebar',
        url: '/person.php?id=jmoreau',
        selector: '.col-md-3',
        section: 'people',
        description: 'Person sidebar with functions, classification, stats',
    },

    // Dashboard - search bar
    {
        name: 'dashboard-search',
        url: '/',
        selector: 'form[action*="search.php"]',
        section: 'dashboard',
        padding: 10,
        description: 'Dashboard search bar',
    },
    // Dashboard - people/teams/functions widgets
    {
        name: 'dashboard-widgets',
        url: '/',
        selector: '.row.g-3.mb-4:first-of-type',
        section: 'dashboard',
        description: 'People, Teams, Functions widget cards',
    },
    // Dashboard - ED card
    {
        name: 'dashboard-ed-card',
        url: '/',
        selector: '.card.border-primary-subtle',
        section: 'dashboard',
        description: 'Executive Director card on dashboard',
    },

    // Content inventory - about section
    {
        name: 'content-inventory-about',
        url: '/content-inventory/',
        selector: 'details.mt-3',
        section: 'content-inventory',
        padding: 10,
        description: 'Content inventory about section with pipeline',
        actions: async (page) => {
            await page.click('details.mt-3 summary');
            await page.waitForTimeout(300);
        },
    },

    // Footer - navigation and links
    {
        name: 'footer',
        url: '/',
        selector: 'footer',
        section: 'dashboard',
        description: 'Footer with navigation and managed links',
    },

    // Admin dashboard - team list
    {
        name: 'admin-team-list',
        url: '/admin.php',
        selector: '.col-md-3 .list-group',
        section: 'admin',
        description: 'Admin team list with role badges',
    },

    // Taxonomy page
    {
        name: 'taxonomy-management',
        url: '/taxonomy.php',
        selector: '.col.p-4 .card',
        section: 'admin',
        description: 'Taxonomy management table',
    },

    // Header - admin badge
    {
        name: 'header-role-badge',
        url: '/',
        selector: '.navbar .d-flex.align-items-center:last-child',
        section: 'admin',
        padding: 5,
        description: 'Header showing user name with role badge',
    },
];

(async () => {
    console.log('Targeted UI Detail Screenshots');
    console.log('='.repeat(50));
    console.log(`Base URL: ${BASE_URL}`);
    console.log(`Output: ${SCREENSHOT_DIR}/<section>/`);
    console.log(`Captures: ${captures.length}`);
    console.log();

    const browser = await chromium.launch();
    const context = await browser.newContext({
        viewport: { width: 1400, height: 900 },
        deviceScaleFactor: 2,
    });

    let success = 0;
    let failed = 0;
    const failures = [];

    for (const cap of captures) {
        const sectionDir = path.join(SCREENSHOT_DIR, cap.section);
        if (!fs.existsSync(sectionDir)) {
            fs.mkdirSync(sectionDir, { recursive: true });
        }

        const page = await context.newPage();
        process.stdout.write(`  ${cap.section}/${cap.name}... `);

        try {
            await page.goto(BASE_URL + cap.url, { waitUntil: 'networkidle', timeout: 15000 });

            if (cap.actions) {
                await cap.actions(page);
            }

            const element = await page.locator(cap.selector).first();
            await element.scrollIntoViewIfNeeded({ timeout: 5000 });
            await element.waitFor({ state: 'visible', timeout: 5000 });
            await page.waitForTimeout(200);

            const padding = cap.padding || 8;

            await element.screenshot({
                path: path.join(sectionDir, cap.name + '.png'),
            });

            console.log('OK');
            success++;
        } catch (err) {
            console.log(`FAILED: ${err.message.split('\n')[0]}`);
            failures.push({ name: cap.name, error: err.message.split('\n')[0] });
            failed++;
        }

        await page.close();
    }

    await browser.close();

    console.log();
    console.log('='.repeat(50));
    console.log(`Done: ${success} captured, ${failed} failed`);

    if (failures.length > 0) {
        console.log('\nFailures:');
        for (const f of failures) {
            console.log(`  - ${f.name}: ${f.error}`);
        }
    }
})();
