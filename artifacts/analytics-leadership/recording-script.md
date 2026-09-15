# Course content analytics: recording script

Target: **about 9 minutes**, including brief pauses to point out the screens. The narration is about 1,175 words. Do not read the demo cues or source notes aloud.

Open `analytics-leadership.html` in a browser, or use <http://127.0.0.1:8424/deck> while the demo server is running. **P** opens the synchronized presenter window, **N** toggles notes, **F** opens fullscreen, and **R** hides controls for recording. Use left/right arrows to navigate. Click any screenshot to enlarge it. Record the audience window only.

## Before recording

- All screenshots use fictional courses, ministry labels and traffic in an isolated database. They are real screens from `worktree-analytics` at commit `1c5a761`.
- The demo server has 14,401 sample requests across five fictional courses and 90 days, including public and external beacon traffic. It runs only on `127.0.0.1:8424`. Its seeded traffic does not represent a live ingestion or beacon test.
- Recent records are **pseudonymous**, not fully anonymous. Pending IDIRs, recent coded records and source logs have different lifecycles. Do not promise that the MVP removes the need for privacy/security review.
- The 35-day setting is a de-identification target. Backlogs and failed maintenance can extend it. Confirm source-log and backup retention, access to identity material, small ministry counts, and operating ownership before launch. The PR also records a shared audit-log issue that can preserve previous encrypted identifier secrets. These are review inputs, not proof of approval or compliance.
- Some branch documentation predates fixes. The current maintenance code removes division and branch with visitor keys. Ministry remains. Small-count suppression is not enabled by default.
- The feature has **not** been merged or deployed for this presentation. The decision slide asks leadership for permission. A future named learner pathway needs a separate purpose and approval.
- The cost statement is a recommendation based on reuse and avoided retrofit. No budget estimate or costed comparison has been supplied. Integration/export for other data products is proposed, not implemented.

The opening highlights **O2KR1**, **O1KR3** and **O2KR1I7**, selected from the supplied raw OKRI dump. [The alignment note](okri-alignment.md) includes exact source wording and the limits of this contribution. [Site keys explained](site-keys-explained.md) provides additional background for questions after the recording.

## Demo setup

The existing local demo is at <http://127.0.0.1:8424/lsapp/analytics/>. To restart it from the repository root:

```sh
sh artifacts/analytics-leadership/demo/start-demo.sh
```

It uses the existing `.claude/worktrees/analytics` source and its own databases at `/private/tmp/lsapp-analytics-leadership-demo`. The demo bypasses local production configuration, disables scheduled jobs and permits browsing selected demo pages and adding/removing analytics rules in the isolated sample database. It creates no real learner events and does not run an actual beacon. The `screenshots/` folder contains the captured PNGs referenced by the HTML. The deck works offline with no server; keep the HTML and `screenshots/` folder together when copying or sharing it.

For a smooth recording, open the course stats, overview and beacon screens in separate tabs before starting. Narrate while pointing rather than stopping for a second walkthrough. The screenshots are a fallback if you prefer to stay entirely in the deck.

## Slide 1: Course content analytics

Partners are increasingly asking us for basic access data: are people reaching their learning resources, and what is being used? Our branch priorities also call for evidence-based course decisions, less reporting effort and inconsistency, and the data leaders need to make decisions. This proposal responds to both. We’ve built a first version of course-content analytics in LSApp, and I’m asking for approval to introduce it. Access data adds one useful piece of evidence alongside learning records and evaluation. Today I’ll show what it tells us, how we protect privacy, and the limited scope we’re proposing. All demo figures are fictional.

**Demo cue:** Begin with partner demand. The three highlighted links are O2KR1, O1KR3 and O2KR1I7. See okri-alignment.md for source wording and the contribution of this MVP. The spreadsheet dump mixes historical status and planning notes; this is alignment, not a claim about current initiative status or completion. PR #442 remains open.

**Sources:** [Proposed feature: PR #442](https://github.com/PSA-Corporate-Learning-Branch/lsapp5000/pull/442), [CLB OKRI alignment — selected source wording](okri-alignment.md)

## Slide 2: What analytics means here

By analytics, I mean evidence of visits to our learning content. Which courses receive traffic? Which pages and downloads do people request? Is that use increasing or decreasing? Where do visitors arrive from, when that information is available? For authenticated traffic, we can also report ministry reach. These are useful signals for maintaining content, improving navigation and deciding where to investigate further. They complement the enrolment and completion information we already have.

**Demo cue:** Keep the distinction between content usage and formal learning records clear.

**Sources:** [Analytics user guide](https://github.com/PSA-Corporate-Learning-Branch/lsapp5000/blob/1c5a7617b33c6a35aba2027f1c5c4fef11546c73/docs/guides/analytics.md), [Analytics implementation](https://github.com/PSA-Corporate-Learning-Branch/lsapp5000/blob/1c5a7617b33c6a35aba2027f1c5c4fef11546c73/includes/analytics_service.php)

## Slide 3: What a visit cannot tell us

A page request does not prove attention, understanding or learning. A download does not tell us whether someone used the resource. We still need ELM records for recorded completions, and evaluation for learning outcomes. Nor can a ministry count tell us its participation rate without a reliable staff population to compare it with. There are measurement limits too. Cached pages, offline use and activity inside an already loaded course can be invisible. We should use these numbers to ask better questions, not treat them as a measure of learning quality.

**Demo cue:** No click-path, time-on-task, heatmap, session replay or individual completion claim belongs in the MVP demo.

**Sources:** [Analytics user guide](https://github.com/PSA-Corporate-Learning-Branch/lsapp5000/blob/1c5a7617b33c6a35aba2027f1c5c4fef11546c73/docs/guides/analytics.md), [Analytics design](https://github.com/PSA-Corporate-Learning-Branch/lsapp5000/blob/1c5a7617b33c6a35aba2027f1c5c4fef11546c73/docs/development/analytics-design.md), [Analytics implementation](https://github.com/PSA-Corporate-Learning-Branch/lsapp5000/blob/1c5a7617b33c6a35aba2027f1c5c4fef11546c73/includes/analytics_service.php)

## Slide 4: Every page needs the tracking code

With a JavaScript drop-in approach, such as the usual Matomo setup, every page we want to measure must load the tracking code. A shared template can make that easy on one managed website. Across separate course packages and older files, it becomes a retrofit and maintenance job. Pages that never receive the tag remain invisible. That is the practical problem we’re solving. Our approach makes the data directly useful inside LSApp.

**Demo cue:** “Opt-in” here means including the tracking code in the content. It is not a statement about legal consent requirements.

**Sources:** [Matomo JavaScript installation](https://matomo.org/faq/how-to/how-do-i-install-the-matomo-analytics-tracking-code-on-an-html-website/), [Matomo also supports server logs](https://matomo.org/faq/log-analytics-tool/do-i-have-to-use-a-javascript-tracker-with-matomo-or-can-i-use-it-just-like-i-used-awstats-log-based/), [Analytics design](https://github.com/PSA-Corporate-Learning-Branch/lsapp5000/blob/1c5a7617b33c6a35aba2027f1c5c4fef11546c73/docs/development/analytics-design.md)

## Slide 5: Kepler already records the requests

Kepler, the server that hosts much of our content, already records incoming requests. Our solution reads those records, filters out things like images and known automated traffic, and connects the remaining page and download requests to courses. This gives us broad coverage across the configured intranet and public sites without editing the course files. That includes older content we would otherwise have to reopen and republish. History extends only as far as usable logs exist. LSApp’s own application pages are excluded by default.

**Demo cue:** Do not imply all HTTP requests are counted. Defaults count eligible GET responses with status 200 or 304. The server must have logging and read access configured.

**Sources:** [Analytics user guide](https://github.com/PSA-Corporate-Learning-Branch/lsapp5000/blob/1c5a7617b33c6a35aba2027f1c5c4fef11546c73/docs/guides/analytics.md), [Analytics implementation](https://github.com/PSA-Corporate-Learning-Branch/lsapp5000/blob/1c5a7617b33c6a35aba2027f1c5c4fef11546c73/includes/analytics_service.php)

## Slide 6: A course’s usage, in its course record

Here is the actual course screen, using fictional data. The Front-end Stats tab puts usage beside the course record, rather than in a separate reporting system someone has to reconcile manually. We can choose a date range and see page requests, downloads and the trend. The visitor count tells us how many different signed-in users accessed the content. On the public site, we can count page views and downloads, but we cannot tell how many different people made those visits. For older date ranges, someone returning in different months may be counted more than once, so those visitor totals are marked as estimates.

**Demo cue:** Optional live demo: open Coaching conversations → Front-end Stats. Point to the date selector, Page hits, Downloads and the chart. Stay on Last 30 days for the sample. Speak while moving the pointer. Click the slide image to enlarge it if you prefer to stay in the deck.

**Local screen:** <http://127.0.0.1:8424/lsapp/course.php?id=DEMO-101&tab=stats>

**Sources:** [Analytics user guide](https://github.com/PSA-Corporate-Learning-Branch/lsapp5000/blob/1c5a7617b33c6a35aba2027f1c5c4fef11546c73/docs/guides/analytics.md), [Analytics implementation](https://github.com/PSA-Corporate-Learning-Branch/lsapp5000/blob/1c5a7617b33c6a35aba2027f1c5c4fef11546c73/includes/analytics_service.php)

## Slide 7: The pages and audiences behind the total

Below the total, we can see which pages and resources receive traffic, the ministries represented where a match is available, and referring sites when the browser supplies that information. This can help a course owner decide which resource to refresh, or where to investigate low use. It is aggregate reporting. There is no list of named learners here. An unknown ministry remains unknown, and a high count does not establish why people visited.

**Demo cue:** Optional live demo: scroll down to Pages in this course, Ministries and Referrers. Point out the unknown row. All ministry labels and traffic in this sample are invented.

**Local screen:** <http://127.0.0.1:8424/lsapp/course.php?id=DEMO-101&tab=stats>

**Sources:** [Analytics user guide](https://github.com/PSA-Corporate-Learning-Branch/lsapp5000/blob/1c5a7617b33c6a35aba2027f1c5c4fef11546c73/docs/guides/analytics.md), [Analytics implementation](https://github.com/PSA-Corporate-Learning-Branch/lsapp5000/blob/1c5a7617b33c6a35aba2027f1c5c4fef11546c73/includes/analytics_service.php)

## Slide 8: Privacy is a deliberate design choice

Privacy is a deliberate choice on our private server. The first release minimizes identity data and reports aggregate use. An IDIR is temporarily used to look up the visitor’s ministry, then removed. A coded identifier supports visitor counts. The default target is to remove that code, along with division and branch detail, after 35 days. Detailed analytics hits have a 400-day retention window. We do not copy IP addresses or session cookies into the analytics database. To be precise, recent data is pseudonymous, rather than fully anonymous. The underlying server logs have their own retention policy. The private server could retain IDIRs and link a learner’s path through the system. Doing that would be a separate design and approval decision. It would expand the questions in a Privacy Impact Assessment and a Security Threat and Risk Assessment, including purpose, access and retention. It is outside this release.

**Demo cue:** The code retains a pending IDIR until resolution or a seven-day expiry handled by the resolver. Ministry survives de-identification. Nightly processing and incomplete ingestion can delay removal, so 35 days is a configured target, not an unconditional guarantee. Raw server logs can identify authenticated visitors. Do not claim that the MVP avoids PIA/STRA review or that hiding names makes re-identification impossible.

**Sources:** [Retention and de-identification implementation](https://github.com/PSA-Corporate-Learning-Branch/lsapp5000/blob/1c5a7617b33c6a35aba2027f1c5c4fef11546c73/includes/analytics_jobs_service.php), [Analytics implementation](https://github.com/PSA-Corporate-Learning-Branch/lsapp5000/blob/1c5a7617b33c6a35aba2027f1c5c4fef11546c73/includes/analytics_service.php), [Proposed feature: PR #442](https://github.com/PSA-Corporate-Learning-Branch/lsapp5000/pull/442), [B.C. government PIA guidance](https://www2.gov.bc.ca/gov/content/governments/services-for-government/information-management-technology/privacy/privacy-impact-assessments/guidance-for-privacy-impact-assessments), [B.C. government STRA guidance](https://www2.gov.bc.ca/gov/content/governments/services-for-government/information-management-technology/information-security/security-threat-and-risk-assessment)

## Slide 9: The wider view of our content

The overview gives us the wider picture across the configured sites. Importantly, content does not disappear from the report just because it has not yet been matched to a course. Unattributed traffic becomes a worklist we can resolve. The same server-log data also feeds the content inventory, showing recorded use and warning about recently used files before deletion. A lack of recorded hits still needs context, especially if the available history is short. It is evidence for a decision, not an automatic instruction to delete.

**Demo cue:** Optional live demo: show Analytics Overview. Point to the source filter and Unattributed. Mention the inventory integration without opening an unseeded inventory page in this isolated demo.

**Local screen:** <http://127.0.0.1:8424/lsapp/analytics/>

**Sources:** [Analytics user guide](https://github.com/PSA-Corporate-Learning-Branch/lsapp5000/blob/1c5a7617b33c6a35aba2027f1c5c4fef11546c73/docs/guides/analytics.md), [Content inventory integration](https://github.com/PSA-Corporate-Learning-Branch/lsapp5000/blob/1c5a7617b33c6a35aba2027f1c5c4fef11546c73/includes/analytics_content_feed_service.php)

## Slide 10: A small beacon extends the coverage

For content on another domain, we need a small addition to the page or its shared template. The clever part is that it asks our server for a tiny, invisible image. The image request becomes an ordinary server-log entry. The existing system then processes it into the same reports. We do not need a second collection database at that endpoint. This extends basic reporting to participating sites beyond Kepler. It still depends on the browser and host allowing the request. Off-network coverage needs the public fallback collector configured.

**Demo cue:** Explain the mechanism, not the code syntax. The beacon transmits page location, referring location, title and site key. It strips query strings and fragments from the URLs it sends. It does not transmit an IDIR in JavaScript, but server authentication can identify the request. This deck itself contains no analytics beacon.

**Sources:** [Beacon script](https://github.com/PSA-Corporate-Learning-Branch/lsapp5000/blob/1c5a7617b33c6a35aba2027f1c5c4fef11546c73/analytics/a.js), [Image collector](https://github.com/PSA-Corporate-Learning-Branch/lsapp5000/blob/1c5a7617b33c6a35aba2027f1c5c4fef11546c73/analytics/collect.php), [Analytics user guide](https://github.com/PSA-Corporate-Learning-Branch/lsapp5000/blob/1c5a7617b33c6a35aba2027f1c5c4fef11546c73/docs/guides/analytics.md)

## Slide 11: External visits flow into the right course report

Here is the external-content report with fictional data. Suppose Coaching Conversations is hosted on a partner’s website and its LSApp course ID is DEMO-101. The site owner adds our snippet to the course pages or their shared template, with DEMO-101 as the site key. When someone opens a page, the beacon sends our server a tiny image request carrying that course ID and the external page’s address. LSApp processes the record and automatically counts the page view toward Coaching Conversations. The same course ID can work across several websites, and the Beacon report still shows the domains reporting. The key identifies the course, not the learner. External pages need the snippet installed; Kepler-hosted content uses the records the server already keeps. Browser restrictions can still leave gaps.

**Demo cue:** Optional live demo: open Analytics → Beacon. Point to DEMO-101 in Site keys seen, the fictional LSApp ID for Coaching Conversations, then partner-learning.example under Hosts reporting. If asked about UTM/MTM: those labels describe the campaign or source that brought someone to a page; our site key identifies the course the page view belongs to. Keys are public content labels, not credentials or learner IDs. Exact key matching takes priority over host/path rules. Custom labels can group other content but need mapping to link to a course. The sample is seeded, not a live beacon test.

**Local screen:** <http://127.0.0.1:8424/lsapp/analytics/beacon.php?site=DEMO-101>

**Sources:** [Beacon script](https://github.com/PSA-Corporate-Learning-Branch/lsapp5000/blob/1c5a7617b33c6a35aba2027f1c5c4fef11546c73/analytics/a.js), [Analytics user guide](https://github.com/PSA-Corporate-Learning-Branch/lsapp5000/blob/1c5a7617b33c6a35aba2027f1c5c4fef11546c73/docs/guides/analytics.md), [Analytics implementation](https://github.com/PSA-Corporate-Learning-Branch/lsapp5000/blob/1c5a7617b33c6a35aba2027f1c5c4fef11546c73/includes/analytics_service.php)

## Slide 12: A cost-effective foundation we can extend

For this limited first release, our recommendation is that this is the most cost-effective route. We reuse infrastructure we already run, avoid editing Kepler’s course files, and connect the data to records and workflows we already maintain. There is still an internal maintenance cost. As reporting needs become clearer, we can add integration and aggregate exports for other data products. That integration is a next step, not something this version already delivers. We also have ideas for useful learner-facing tools, but anything that identifies individuals or follows their journeys needs its own proposal and approval.

**Demo cue:** Frame cost-effectiveness as the team’s recommendation based on reuse and avoided retrofit. There is no quantified cost model or proof that this is cheaper than every alternative. Integration/export for other data products is proposed, not implemented.

**Sources:** [Analytics design](https://github.com/PSA-Corporate-Learning-Branch/lsapp5000/blob/1c5a7617b33c6a35aba2027f1c5c4fef11546c73/docs/development/analytics-design.md), [Content inventory integration](https://github.com/PSA-Corporate-Learning-Branch/lsapp5000/blob/1c5a7617b33c6a35aba2027f1c5c4fef11546c73/includes/analytics_content_feed_service.php), [Proposed feature: PR #442](https://github.com/PSA-Corporate-Learning-Branch/lsapp5000/pull/442)

## Slide 13: The decision we’re asking for

The decision we’re asking for is approval to proceed with this limited first release: aggregate course-content analytics and ministry reporting, with data minimization as the default. Before enabling it, we will confirm the privacy and security review, retention controls and responsibility for operating it. Named learner tracking remains outside this scope. We can then use real reporting needs to guide what we add next.

**Demo cue:** End here. Approval of the MVP does not authorize named learner tracking, a wider retention window or new uses of identity data. PR #442 remains unmerged until separately authorized.

**Sources:** [Proposed feature: PR #442](https://github.com/PSA-Corporate-Learning-Branch/lsapp5000/pull/442), [B.C. government PIA guidance](https://www2.gov.bc.ca/gov/content/governments/services-for-government/information-management-technology/privacy/privacy-impact-assessments/guidance-for-privacy-impact-assessments), [B.C. government STRA guidance](https://www2.gov.bc.ca/gov/content/governments/services-for-government/information-management-technology/information-security/security-threat-and-risk-assessment)
