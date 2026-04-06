#!/usr/bin/env node
/**
 * Course Management System — Screencast Capture with Captions
 *
 * Records a guided video tour of the application using Playwright,
 * generates SRT subtitle files, and burns captions into MP4 output.
 *
 * Usage:
 *   node scripts/capture-screencast.js
 *
 * Or via the wrapper (seeds test DB, starts server, records, cleans up):
 *   bash scripts/take-screencast.sh
 */

const { chromium } = require('playwright');
const { execSync } = require('child_process');
const path = require('path');
const fs = require('fs');

const BASE_URL = process.env.SCREENSHOT_BASE_URL || 'http://localhost:8383/lsapp';
const OUTPUT_DIR = path.join(__dirname, '..', 'docs', 'screencasts');

if (!fs.existsSync(OUTPUT_DIR)) {
    fs.mkdirSync(OUTPUT_DIR, { recursive: true });
}

// ── Subtitle tracker ─────────────────────────────────────────────────
class SubtitleTracker {
    constructor() {
        this.entries = [];
        this.startTime = null;
    }

    start() {
        this.startTime = Date.now();
        this.entries = [];
    }

    caption(text, durationMs = 3000) {
        if (!this.startTime) return;
        const offset = Date.now() - this.startTime;
        this.entries.push({
            start: offset,
            end: offset + durationMs,
            text: text
        });
    }

    toSRT() {
        return this.entries.map((e, i) => {
            return `${i + 1}\n${formatSRTTime(e.start)} --> ${formatSRTTime(e.end)}\n${e.text}\n`;
        }).join('\n');
    }
}

function formatSRTTime(ms) {
    const h = Math.floor(ms / 3600000);
    const m = Math.floor((ms % 3600000) / 60000);
    const s = Math.floor((ms % 60000) / 1000);
    const f = ms % 1000;
    return `${String(h).padStart(2, '0')}:${String(m).padStart(2, '0')}:${String(s).padStart(2, '0')},${String(f).padStart(3, '0')}`;
}

// ── Helpers ───────────────────────────────────────────────────────────

async function pause(page, ms = 2000) {
    await page.waitForTimeout(ms);
}

async function scrollDown(page, pixels = 400) {
    const step = 80;
    const steps = Math.ceil(pixels / step);
    for (let i = 0; i < steps; i++) {
        await page.evaluate((px) => window.scrollBy({ top: px, behavior: 'smooth' }), step);
        await page.waitForTimeout(120);
    }
    await pause(page, 1500);
}

async function scrollTop(page) {
    const currentY = await page.evaluate(() => window.scrollY);
    const step = 100;
    const steps = Math.ceil(currentY / step);
    for (let i = 0; i < steps; i++) {
        await page.evaluate((px) => window.scrollBy({ top: -px, behavior: 'smooth' }), step);
        await page.waitForTimeout(80);
    }
    await pause(page, 1000);
}

// ── Recording ─────────────────────────────────────────────────────────

async function recordSegment(browser, name, actions) {
    console.log(`\n Recording: ${name}...`);

    const subs = new SubtitleTracker();

    const context = await browser.newContext({
        viewport: { width: 1280, height: 800 },
        colorScheme: name.includes('dark') ? 'dark' : 'light',
        recordVideo: {
            dir: OUTPUT_DIR,
            size: { width: 1280, height: 800 }
        }
    });

    const page = await context.newPage();
    subs.start();

    try {
        await actions(page, subs);
    } catch (err) {
        console.error(`  Error in ${name}: ${err.message}`);
    }

    await page.close();
    await context.close();

    // Rename the video file
    const videos = fs.readdirSync(OUTPUT_DIR)
        .filter(f => f.endsWith('.webm'))
        .map(f => ({ name: f, time: fs.statSync(path.join(OUTPUT_DIR, f)).mtimeMs }))
        .sort((a, b) => b.time - a.time);

    if (videos.length > 0) {
        const latest = videos[0].name;
        const webmTarget = `${name}.webm`;
        fs.renameSync(path.join(OUTPUT_DIR, latest), path.join(OUTPUT_DIR, webmTarget));

        // Write SRT
        const srtContent = subs.toSRT();
        if (srtContent.trim()) {
            fs.writeFileSync(path.join(OUTPUT_DIR, `${name}.srt`), srtContent);
        }

        console.log(`  Saved: ${webmTarget} (${subs.entries.length} captions)`);
    }
}

// ── Main ──────────────────────────────────────────────────────────────

async function main() {
    console.log('Course Management System — Screencast Capture');
    console.log('='.repeat(50));
    console.log(`Base URL: ${BASE_URL}`);
    console.log(`Output: ${OUTPUT_DIR}`);

    const browser = await chromium.launch({ headless: true });

    // ─── Segment 1: Dashboard Tour ───────────────────
    await recordSegment(browser, '01-dashboard-tour', async (page, subs) => {
        await page.goto(BASE_URL + '/', { waitUntil: 'networkidle' });
        subs.caption('Dashboard — Corporate Learning Branch overview');
        await pause(page, 3000);

        subs.caption('Team cards with member avatars and directors');
        await scrollDown(page, 400);

        subs.caption('People, Teams, Functions, and Collaborators at a glance');
        await scrollDown(page, 400);

        subs.caption('Top corporate learning partners');
        await scrollDown(page, 500);

        subs.caption('Upcoming classes, recent classes, and enrolment trends');
        await scrollDown(page, 500);

        subs.caption('Course categorization — browse by taxonomy');
        await scrollDown(page, 500);
        await pause(page, 1500);

        const deliveryTab = page.locator('a.nav-link', { hasText: 'Delivery Methods' });
        if (await deliveryTab.isVisible()) {
            subs.caption('Switching to Delivery Methods taxonomy');
            await deliveryTab.click();
            await pause(page, 2000);
        }

        const topicsTab = page.locator('a.nav-link', { hasText: 'Topics' });
        if (await topicsTab.isVisible()) {
            subs.caption('Browsing learning Topics with course counts');
            await topicsTab.click();
            await pause(page, 2000);
        }

        subs.caption('LearningHUB, PSA Learning System, and PSA Moodle');
        await scrollDown(page, 500);

        subs.caption('Top facilitators and administrators leaderboards');
        await scrollDown(page, 500);

        await scrollTop(page);
        await pause(page, 1000);
    });

    // ─── Segment 2: Course Catalog → Course Detail ───
    await recordSegment(browser, '02-courses', async (page, subs) => {
        await page.goto(BASE_URL + '/courses.php', { waitUntil: 'networkidle' });
        subs.caption('Course Catalog — browse and filter all courses');
        await pause(page, 3000);

        const searchInput = page.locator('input[name="search"]');
        if (await searchInput.isVisible()) {
            subs.caption('Searching the catalog for "leadership"');
            await searchInput.fill('leadership');
            await searchInput.press('Enter');
            await page.waitForLoadState('networkidle');
            await pause(page, 2500);
        }

        const firstCourse = page.locator('.table tbody tr td a').first();
        if (await firstCourse.isVisible()) {
            subs.caption('Opening a course to view details');
            await firstCourse.click();
            await page.waitForLoadState('networkidle');
            await pause(page, 2500);
        }

        subs.caption('Course details — taxonomy widgets, description, team');
        await scrollDown(page, 400);

        subs.caption('Course notes, links, and class schedule');
        await scrollDown(page, 400);
        await pause(page, 1500);

        const changesTab = page.locator('a.nav-link', { hasText: 'Course Changes' });
        if (await changesTab.isVisible()) {
            subs.caption('Course Changes tab — active requests and timeline');
            await changesTab.click();
            await pause(page, 2500);
        }

        const infoTab = page.locator('a.nav-link', { hasText: 'Course Info' });
        if (await infoTab.isVisible()) {
            await infoTab.click();
            await pause(page, 1500);
        }

        await scrollTop(page);
        await pause(page, 1000);
    });

    // ─── Segment 3: People → Person Profile ──────────
    await recordSegment(browser, '03-people', async (page, subs) => {
        await page.goto(BASE_URL + '/people.php', { waitUntil: 'networkidle' });
        subs.caption('People Directory — all staff and collaborators');
        await pause(page, 3000);

        subs.caption('Leadership table and sortable staff directory');
        await scrollDown(page, 300);
        await pause(page, 1500);

        const personLink = page.locator('.table tbody tr td a').first();
        if (await personLink.isVisible()) {
            subs.caption('Opening a person profile');
            await personLink.click();
            await page.waitForLoadState('networkidle');
            await pause(page, 2500);
        }

        subs.caption('Profile card, sidebar metadata, and course team roles');
        await pause(page, 2000);

        const facilTab = page.locator('a.nav-link', { hasText: 'Facilitating' });
        if (await facilTab.isVisible()) {
            subs.caption('Facilitating tab — classes this person is teaching');
            await facilTab.click();
            await pause(page, 2500);
        }

        const calTab = page.locator('a.nav-link', { hasText: 'Calendar' });
        if (await calTab.isVisible()) {
            subs.caption('Calendar view of facilitated classes');
            await calTab.click();
            await pause(page, 2500);
        }

        const teamsTab = page.locator('a.nav-link', { hasText: 'Teams' });
        if (await teamsTab.isVisible()) {
            subs.caption('Teams tab — current course team assignments');
            await teamsTab.click();
            await pause(page, 2000);
        }

        await scrollTop(page);
        await pause(page, 1000);
    });

    // ─── Segment 4: Teams ────────────────────────────
    await recordSegment(browser, '04-teams', async (page, subs) => {
        await page.goto(BASE_URL + '/teams.php?expand', { waitUntil: 'networkidle' });
        subs.caption('CLB Teams — organizational structure and members');
        await pause(page, 3000);

        subs.caption('Team cards with people and functions side by side');
        await scrollDown(page, 400);

        subs.caption('Sub-teams and team hierarchy');
        await scrollDown(page, 400);

        await scrollDown(page, 400);
        await scrollTop(page);
        await pause(page, 1000);
    });

    // ─── Segment 5: Classes ──────────────────────────
    await recordSegment(browser, '05-classes', async (page, subs) => {
        await page.goto(BASE_URL + '/classes.php', { waitUntil: 'networkidle' });
        subs.caption('Classes — upcoming and past class offerings');
        await pause(page, 3000);

        const calTab = page.locator('a.nav-link', { hasText: 'Calendar' });
        if (await calTab.isVisible()) {
            subs.caption('Calendar view — classes by month');
            await calTab.click();
            await pause(page, 2500);
        }

        const upTab = page.locator('a.nav-link', { hasText: 'Upcoming' });
        if (await upTab.isVisible()) {
            subs.caption('Back to upcoming classes list');
            await upTab.click();
            await pause(page, 2000);
        }

        const classLink = page.locator('.table tbody tr td a').first();
        if (await classLink.isVisible()) {
            subs.caption('Opening class details — enrolment, facilitators, venue');
            await classLink.click();
            await page.waitForLoadState('networkidle');
            await pause(page, 2500);
        }

        subs.caption('Class detail page with enrolment breakdown');
        await scrollDown(page, 400);
        await scrollTop(page);
        await pause(page, 1000);
    });

    // ─── Segment 6: Dark Mode ────────────────────────
    await recordSegment(browser, '06-dark-mode', async (page, subs) => {
        await page.emulateMedia({ colorScheme: 'dark' });
        await page.goto(BASE_URL + '/', { waitUntil: 'networkidle' });
        subs.caption('Dark mode — automatic color scheme support');
        await pause(page, 3000);

        subs.caption('All pages adapt to the system color preference');
        await scrollDown(page, 500);
        await scrollDown(page, 500);
        await pause(page, 1500);

        subs.caption('Course catalog in dark mode');
        await page.goto(BASE_URL + '/courses.php', { waitUntil: 'networkidle' });
        await pause(page, 3000);

        await scrollTop(page);
        await pause(page, 1000);
    });

    // ─── Segment 7: Documentation Hub ────────────────
    await recordSegment(browser, '07-documentation', async (page, subs) => {
        await page.goto(BASE_URL + '/documentation/', { waitUntil: 'networkidle' });
        subs.caption('Documentation Hub — browsable, searchable docs from GitHub');
        await pause(page, 3000);

        subs.caption('Directory browser with folder navigation');
        await scrollDown(page, 300);

        const folderLink = page.locator('a[href*="dir="]').first();
        if (await folderLink.isVisible()) {
            subs.caption('Navigating into a documentation folder');
            await folderLink.click();
            await page.waitForLoadState('networkidle');
            await pause(page, 2500);
        }

        const docLink = page.locator('a[href*="github-doc.php"]').first();
        if (await docLink.isVisible()) {
            subs.caption('Viewing a rendered markdown document');
            await docLink.click();
            await page.waitForLoadState('networkidle');
            await pause(page, 2500);
        }

        subs.caption('Full markdown rendering with syntax highlighting');
        await scrollDown(page, 400);
        await scrollTop(page);
        await pause(page, 1000);
    });

    // ─── Segment 8: Search ───────────────────────────
    await recordSegment(browser, '08-search', async (page, subs) => {
        await page.goto(BASE_URL + '/search.php', { waitUntil: 'networkidle' });
        subs.caption('Global Search — full-text search across all content');
        await pause(page, 2000);

        const searchInput = page.locator('input[name="q"]');
        if (await searchInput.isVisible()) {
            subs.caption('Typing a search query...');
            await searchInput.click();
            for (const char of 'leadership') {
                await searchInput.type(char, { delay: 80 });
            }
            await pause(page, 500);
            await searchInput.press('Enter');
            await page.waitForLoadState('networkidle');
            subs.caption('Results from People, Courses, Partners, and Documentation');
            await pause(page, 3000);
        }

        await scrollDown(page, 400);
        subs.caption('Each result links directly to the relevant page');
        await scrollDown(page, 400);
        await scrollTop(page);
        await pause(page, 1000);
    });

    await browser.close();

    // ── Convert WebM → MP4 with burned-in subtitles ──
    const webmFiles = fs.readdirSync(OUTPUT_DIR).filter(f => f.endsWith('.webm')).sort();

    console.log(`\nConverting ${webmFiles.length} segments to MP4 with captions...`);
    for (const webm of webmFiles) {
        const baseName = webm.replace('.webm', '');
        const mp4 = baseName + '.mp4';
        const srt = baseName + '.srt';
        const webmPath = path.join(OUTPUT_DIR, webm);
        const mp4Path = path.join(OUTPUT_DIR, mp4);
        const srtPath = path.join(OUTPUT_DIR, srt);

        try {
            let filterArgs = '';
            if (fs.existsSync(srtPath)) {
                // Escape path for ffmpeg filter (backslash colons and backslashes)
                const escapedSrt = srtPath.replace(/\\/g, '/').replace(/:/g, '\\:').replace(/'/g, "'\\''");
                filterArgs = `-vf "subtitles='${escapedSrt}':force_style='FontSize=22,PrimaryColour=&H00FFFFFF,OutlineColour=&H00000000,Outline=2,Shadow=1,MarginV=30'"`;
            }

            execSync(
                `ffmpeg -y -i "${webmPath}" ${filterArgs} -c:v libx264 -preset fast -crf 23 -r 30 -c:a aac -movflags +faststart "${mp4Path}"`,
                { stdio: 'pipe', shell: true }
            );
            fs.unlinkSync(webmPath);
            // Keep SRT alongside MP4 for reference
            const sizeMB = (fs.statSync(mp4Path).size / 1048576).toFixed(1);
            console.log(`  ${mp4} (${sizeMB} MB)`);
        } catch (err) {
            console.error(`  Failed to convert ${webm}: ${err.stderr ? err.stderr.toString().split('\n').pop() : err.message}`);
        }
    }

    console.log('\n' + '='.repeat(50));
    console.log('Screencast capture complete!');
    console.log('='.repeat(50));

    const mp4Files = fs.readdirSync(OUTPUT_DIR).filter(f => f.endsWith('.mp4')).sort();
    console.log(`\n${mp4Files.length} segments ready in ${OUTPUT_DIR}`);
}

main().catch(err => {
    console.error('Fatal error:', err);
    process.exit(1);
});
