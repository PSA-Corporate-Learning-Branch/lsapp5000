# Course content analytics: recording script

**874 spoken words — about 28% shorter than the previous narration.** At an assumed slow pace of **100–110 words per minute**, allow **8–9 minutes of speaking**, or roughly **9–10 minutes with brief pauses**. Live demonstrations will add time.

Read only the narration under each slide heading. Blank lines mark natural places to pause. Demo cues and sources are reference notes, not part of the spoken script.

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

Partners keep asking us a simple question: are people using our learning resources?

We’ve built a way to help answer that in LSApp. It supports our branch priorities: better evidence for course decisions, and less time spent pulling reports together.

Today I’ll show you what it can tell us, how we handle privacy, and the first release we’re asking you to approve. All the examples use fictional data.

**Demo cue:** Begin with partner demand. The three highlighted links are O2KR1, O1KR3 and O2KR1I7. See okri-alignment.md for source wording and the contribution of this MVP. The spreadsheet dump mixes historical status and planning notes; this is alignment, not a claim about current initiative status or completion. PR #442 remains open.

**Sources:** [Proposed feature: PR #442](https://github.com/PSA-Corporate-Learning-Branch/lsapp5000/pull/442), [CLB OKRI alignment — selected source wording](okri-alignment.md)

## Slide 2: What analytics means here

Here, analytics means looking at visits to our learning content.

We can see which courses people visit, which resources they download, and whether use is growing or falling. Where people sign in, we can also see which ministries they come from.

That helps us decide where to focus our attention when we review or update a course. This adds to the enrolment and completion information we already have.

**Demo cue:** Keep the distinction between content usage and formal learning records clear.

**Sources:** [Analytics user guide](https://github.com/PSA-Corporate-Learning-Branch/lsapp5000/blob/1c5a7617b33c6a35aba2027f1c5c4fef11546c73/docs/guides/analytics.md), [Analytics implementation](https://github.com/PSA-Corporate-Learning-Branch/lsapp5000/blob/1c5a7617b33c6a35aba2027f1c5c4fef11546c73/includes/analytics_service.php)

## Slide 3: What a visit cannot tell us

A visit tells us someone reached a page. It doesn’t tell us whether they read it, understood it, or learned from it.

We still need completion records and learner feedback. We also won’t capture every visit, including some offline use. Ministry totals need context too: a larger ministry may naturally have more visitors.

These numbers give us questions to follow up on. They can’t tell us, on their own, whether a course is effective.

**Demo cue:** No click-path, time-on-task, heatmap, session replay or individual completion claim belongs in the MVP demo.

**Sources:** [Analytics user guide](https://github.com/PSA-Corporate-Learning-Branch/lsapp5000/blob/1c5a7617b33c6a35aba2027f1c5c4fef11546c73/docs/guides/analytics.md), [Analytics design](https://github.com/PSA-Corporate-Learning-Branch/lsapp5000/blob/1c5a7617b33c6a35aba2027f1c5c4fef11546c73/docs/development/analytics-design.md), [Analytics implementation](https://github.com/PSA-Corporate-Learning-Branch/lsapp5000/blob/1c5a7617b33c6a35aba2027f1c5c4fef11546c73/includes/analytics_service.php)

## Slide 4: Every page needs the tracking code

A common approach, used by tools such as Matomo, is to add tracking code to each page.

That can be straightforward on one website. But our learning content is spread across many course packages and older files. Adding and maintaining that code would take work.

Any pages we miss would also be missing from the reports.

**Demo cue:** “Opt-in” here means including the tracking code in the content. It is not a statement about legal consent requirements.

**Sources:** [Matomo JavaScript installation](https://matomo.org/faq/how-to/how-do-i-install-the-matomo-analytics-tracking-code-on-an-html-website/), [Matomo also supports server logs](https://matomo.org/faq/log-analytics-tool/do-i-have-to-use-a-javascript-tracker-with-matomo-or-can-i-use-it-just-like-i-used-awstats-log-based/), [Analytics design](https://github.com/PSA-Corporate-Learning-Branch/lsapp5000/blob/1c5a7617b33c6a35aba2027f1c5c4fef11546c73/docs/development/analytics-design.md)

## Slide 5: Kepler already records the requests

Our approach uses records that Kepler, our content server, already keeps.

It connects page visits and downloads to the right courses, while filtering out things like images and known automated activity.

For the Kepler sites we include, that means we can report on older content without reopening and changing each course. We can also look back as far as the available records allow.

**Demo cue:** Do not imply all HTTP requests are counted. Defaults count eligible GET responses with status 200 or 304. The server must have logging and read access configured.

**Sources:** [Analytics user guide](https://github.com/PSA-Corporate-Learning-Branch/lsapp5000/blob/1c5a7617b33c6a35aba2027f1c5c4fef11546c73/docs/guides/analytics.md), [Analytics implementation](https://github.com/PSA-Corporate-Learning-Branch/lsapp5000/blob/1c5a7617b33c6a35aba2027f1c5c4fef11546c73/includes/analytics_service.php)

## Slide 6: A course’s usage, in its course record

Here’s what that looks like in a course record.

The Front-end Stats tab shows visits, downloads and changes over time. We can choose the dates we want to look at. There’s no need to open a separate reporting system.

For people who sign in, we can count different visitors. For public visits, we can only count activity. Some older visitor totals are estimates because someone returning in another month may be counted again.

**Demo cue:** Optional live demo: open Coaching conversations → Front-end Stats. Point to the date selector, Page hits, Downloads and the chart. Stay on Last 30 days for the sample. Speak while moving the pointer. Click the slide image to enlarge it if you prefer to stay in the deck.

**Local screen:** <http://127.0.0.1:8424/lsapp/course.php?id=DEMO-101&tab=stats>

**Sources:** [Analytics user guide](https://github.com/PSA-Corporate-Learning-Branch/lsapp5000/blob/1c5a7617b33c6a35aba2027f1c5c4fef11546c73/docs/guides/analytics.md), [Analytics implementation](https://github.com/PSA-Corporate-Learning-Branch/lsapp5000/blob/1c5a7617b33c6a35aba2027f1c5c4fef11546c73/includes/analytics_service.php)

## Slide 7: The pages and audiences behind the total

Further down, we can see the pages and resources people use, their ministries where known, and the websites that sent them here.

A course owner could use this to spot a popular resource worth updating, or a page that may be hard to find.

The report shows totals and patterns. It doesn’t show a list of named learners.

**Demo cue:** Optional live demo: scroll down to Pages in this course, Ministries and Referrers. Point out the unknown row. All ministry labels and traffic in this sample are invented.

**Local screen:** <http://127.0.0.1:8424/lsapp/course.php?id=DEMO-101&tab=stats>

**Sources:** [Analytics user guide](https://github.com/PSA-Corporate-Learning-Branch/lsapp5000/blob/1c5a7617b33c6a35aba2027f1c5c4fef11546c73/docs/guides/analytics.md), [Analytics implementation](https://github.com/PSA-Corporate-Learning-Branch/lsapp5000/blob/1c5a7617b33c6a35aba2027f1c5c4fef11546c73/includes/analytics_service.php)

## Slide 8: Privacy is a deliberate design choice

Privacy is part of the design.

The system briefly uses a person’s work login to look up their ministry. A temporary code lets us count different visitors. The target is to remove that code after thirty-five days.

That doesn’t make every record anonymous. The original server records need their own access and retention rules.

Before launch, we need to confirm the privacy and security review, what information we keep, and for how long. Following named learners through the system would need a separate proposal and approval.

**Demo cue:** The code retains a pending IDIR until resolution or a seven-day expiry handled by the resolver. Ministry survives de-identification. Nightly processing and incomplete ingestion can delay removal, so 35 days is a configured target, not an unconditional guarantee. Raw server logs can identify authenticated visitors. Do not claim that the MVP avoids PIA/STRA review or that hiding names makes re-identification impossible.

**Sources:** [Retention and de-identification implementation](https://github.com/PSA-Corporate-Learning-Branch/lsapp5000/blob/1c5a7617b33c6a35aba2027f1c5c4fef11546c73/includes/analytics_jobs_service.php), [Analytics implementation](https://github.com/PSA-Corporate-Learning-Branch/lsapp5000/blob/1c5a7617b33c6a35aba2027f1c5c4fef11546c73/includes/analytics_service.php), [Proposed feature: PR #442](https://github.com/PSA-Corporate-Learning-Branch/lsapp5000/pull/442), [B.C. government PIA guidance](https://www2.gov.bc.ca/gov/content/governments/services-for-government/information-management-technology/privacy/privacy-impact-assessments/guidance-for-privacy-impact-assessments), [B.C. government STRA guidance](https://www2.gov.bc.ca/gov/content/governments/services-for-government/information-management-technology/information-security/security-threat-and-risk-assessment)

## Slide 9: The wider view of our content

The overview brings together activity across the sites we include.

Visits still appear even if we haven’t yet matched them to a course. We can work through those gaps.

The records also help with content cleanup by warning us when a file has been used recently. Low use is a reason to investigate. It isn’t enough, by itself, to decide to delete something. That is especially important when we only have a short history to draw on.

**Demo cue:** Optional live demo: show Analytics Overview. Point to the source filter and Unattributed. Mention the inventory integration without opening an unseeded inventory page in this isolated demo.

**Local screen:** <http://127.0.0.1:8424/lsapp/analytics/>

**Sources:** [Analytics user guide](https://github.com/PSA-Corporate-Learning-Branch/lsapp5000/blob/1c5a7617b33c6a35aba2027f1c5c4fef11546c73/docs/guides/analytics.md), [Content inventory integration](https://github.com/PSA-Corporate-Learning-Branch/lsapp5000/blob/1c5a7617b33c6a35aba2027f1c5c4fef11546c73/includes/analytics_content_feed_service.php)

## Slide 10: A small beacon extends the coverage

For content hosted elsewhere, the site owner adds a small piece of tracking code. We call it a beacon.

It sends our server a tiny, invisible image request when someone opens the page. That lets the visit feed into the same reports.

This depends on the other site installing the code and allowing the request. Some visits may still be missed.

**Demo cue:** Explain the mechanism, not the code syntax. The beacon transmits page location, referring location, title and site key. It strips query strings and fragments from the URLs it sends. It does not transmit an IDIR in JavaScript, but server authentication can identify the request. This deck itself contains no analytics beacon.

**Sources:** [Beacon script](https://github.com/PSA-Corporate-Learning-Branch/lsapp5000/blob/1c5a7617b33c6a35aba2027f1c5c4fef11546c73/analytics/a.js), [Image collector](https://github.com/PSA-Corporate-Learning-Branch/lsapp5000/blob/1c5a7617b33c6a35aba2027f1c5c4fef11546c73/analytics/collect.php), [Analytics user guide](https://github.com/PSA-Corporate-Learning-Branch/lsapp5000/blob/1c5a7617b33c6a35aba2027f1c5c4fef11546c73/docs/guides/analytics.md)

## Slide 11: External visits flow into the right course report

Here’s an example. Coaching Conversations could sit on a partner’s website while its course record stays in LSApp.

The tracking code includes a label for that course. LSApp uses the label to put visits into the right report, even if the content is spread across several websites.

The label identifies the course. It doesn’t identify the learner. This gives the course owner one place to review that activity.

**Demo cue:** Optional live demo: open Analytics → Beacon. Point to DEMO-101 in Site keys seen, the fictional LSApp ID for Coaching Conversations, then partner-learning.example under Hosts reporting. If asked about UTM/MTM: those labels describe the campaign or source that brought someone to a page; our site key identifies the course the page view belongs to. Keys are public content labels, not credentials or learner IDs. Exact key matching takes priority over host/path rules. Custom labels can group other content but need mapping to link to a course. The sample is seeded, not a live beacon test.

**Local screen:** <http://127.0.0.1:8424/lsapp/analytics/beacon.php?site=DEMO-101>

**Sources:** [Beacon script](https://github.com/PSA-Corporate-Learning-Branch/lsapp5000/blob/1c5a7617b33c6a35aba2027f1c5c4fef11546c73/analytics/a.js), [Analytics user guide](https://github.com/PSA-Corporate-Learning-Branch/lsapp5000/blob/1c5a7617b33c6a35aba2027f1c5c4fef11546c73/docs/guides/analytics.md), [Analytics implementation](https://github.com/PSA-Corporate-Learning-Branch/lsapp5000/blob/1c5a7617b33c6a35aba2027f1c5c4fef11546c73/includes/analytics_service.php)

## Slide 12: A cost-effective foundation we can extend

We recommend this approach because it uses systems and course records we already maintain. It also avoids adding tracking code to every Kepler course.

There will still be work to run and maintain it. We haven’t completed a detailed cost comparison.

Later, we could share these reports with other reporting tools, guided by what people actually need. That’s a future step; it isn’t part of this first version.

**Demo cue:** Frame cost-effectiveness as the team’s recommendation based on reuse and avoided retrofit. There is no quantified cost model or proof that this is cheaper than every alternative. Integration/export for other data products is proposed, not implemented.

**Sources:** [Analytics design](https://github.com/PSA-Corporate-Learning-Branch/lsapp5000/blob/1c5a7617b33c6a35aba2027f1c5c4fef11546c73/docs/development/analytics-design.md), [Content inventory integration](https://github.com/PSA-Corporate-Learning-Branch/lsapp5000/blob/1c5a7617b33c6a35aba2027f1c5c4fef11546c73/includes/analytics_content_feed_service.php), [Proposed feature: PR #442](https://github.com/PSA-Corporate-Learning-Branch/lsapp5000/pull/442)

## Slide 13: The decision we’re asking for

We’re asking for approval for this first release: reports on course use and ministry reach.

Before turning it on, we’ll confirm the privacy and security review, the rules for keeping data, and who will run it.

That gives us a starting point for answering partners’ questions and making better decisions about our learning content.

**Demo cue:** End here. Approval of the MVP does not authorize named learner tracking, a wider retention window or new uses of identity data. PR #442 remains unmerged until separately authorized.

**Sources:** [Proposed feature: PR #442](https://github.com/PSA-Corporate-Learning-Branch/lsapp5000/pull/442), [B.C. government PIA guidance](https://www2.gov.bc.ca/gov/content/governments/services-for-government/information-management-technology/privacy/privacy-impact-assessments/guidance-for-privacy-impact-assessments), [B.C. government STRA guidance](https://www2.gov.bc.ca/gov/content/governments/services-for-government/information-management-technology/information-security/security-threat-and-risk-assessment)
