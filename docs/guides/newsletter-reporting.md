# Reporting on newsletters and event websites

Use this guide to pull the numbers for an evaluation or report on a newsletter campaign, and on the website it promotes. It covers the website (Matomo), the newsletter issues (Matomo and the [Emailer](newsletter-emailer.md)) and the subscriber list (the Emailer and CHEFS). Keep notes for a specific event, such as campaign codes and tracking gaps, with that event's own files.

Menu names can differ slightly between Matomo versions.

## Before you start

- **Check when tracking started.** Open Visitors > Overview by day for the site and find the first day with data. Anything before that is missing. Say so in the report and in the event's notes.
- **Check tracking early, not just at reporting time.** On the Corporate Learning WordPress network, tracking comes from a network-shared code snippet that has to be turned on for each new site. Check Visitors > Overview by day when the site is built, when registration opens and just before the event.
- **Date range:** use a custom range from the start of promotion (or the first day of data) to the day you pull the numbers. Also pull event week on its own, so recording views after the event don't blur the event numbers.
- **Unique visitors:** adding up daily unique visitors counts the same person more than once. Our Matomo doesn't calculate unique visitors for custom date ranges, only for days, weeks (Monday to Sunday) and months. Use the **Week** period for event week, and report visits for longer ranges.
- **Sync the list.** In the Emailer, run **Sync** on the newsletter so the latest form submissions are included.
- **Export:** each Matomo report has an export icon at the bottom. Choose CSV, Standard report, clear **Format metrics** and set the row limit to **All**. Matomo saves these CSV files in UTF-16, so open them in Excel instead of a plain text editor. Keep the raw numbers with the evaluation, not in this repository. To get many reports at once, use a scheduled report (see below).

### Export many reports at once with a scheduled report

Exporting each report one at a time is slow and easy to get wrong. A scheduled report bundles all the reports you choose into one file.

1. Go to **Administration (gear icon) > Personal > Email Reports** and select **Create and schedule a report**.
2. Give it a name that says which segment it uses, for example "L@WW 2026 – any page – reach and behaviour".
3. Choose the segment.
4. Set **Email schedule** to **Never**, so it doesn't send itself.
5. Set **Report period** to **Week**. The only choices are day, week, month and year, so a custom range isn't possible. Week also gives you unique visitors.
6. Set **Report format** to **CSV**.
7. Check the reports you want, such as Visits overview, Visits over time, Pages, Entry pages, Outlinks, Downloads, Channel type, Websites, Campaigns, Devices and Visits per local time.
8. Save the report.

To download it, set the calendar at the top of the page to a day in the week you want, then select **Download** next to the report. Repeat for each week, and name the files by week (for example, `week1`, `week2`). You can add up the weeks for a longer range, except unique visitors, which can't be added.

Scheduled reports only list the top rows of each table and group the rest as "Others". In Campaigns, they list only the top sub-rows (campaign name with source), so the rows can add up to less than the Campaigns channel. For a full list, open the report in Matomo and use the table's search box, or export that one table with the row limit set to All.

A segment you create now may come back empty for older dates, because Matomo may only process it from the day it's created. If a segment shows nothing for a past event, search the unsegmented report instead.

Matomo can't duplicate a scheduled report. To make the second report (for example, "L@WW 2026 – landed on – traffic sources" with the Entry page URL segment), either create it from scratch or edit the first one, change the segment and name, download the weeks, and then change it back.

## What Matomo can and can't see

Matomo counts a **visit** when someone lands on a page that runs Matomo tracking. It doesn't see the email itself.

| Matomo can report | Matomo can't report |
| --- | --- |
| Visits that arrive from a link tagged with `mtm_campaign` | How many people received or opened the email |
| Which page each visit landed on (entry page) | Clicks on links to sites without Matomo tracking |
| What visitors did next: pages viewed, time on site, outbound links clicked | Clicks on untagged links (they show as direct traffic or a referring site) |
| Which link was used, if each link has its own `mtm_content` value | Whether the same person clicked more than once in 30 minutes (that's still one visit) |

The posted browser copies of the newsletters don't have Matomo tracking, so views of them aren't counted. Clicks from a browser copy to the site are counted, since they use the same tagged links.

## Website stats

Select the Matomo site that holds the event pages. If it also holds other sites, as the shared Corporate Learning site does, add a segment for the event first (see below).

### When the event shares a Matomo site

Make a segment with **Behaviour > Page URL** contains the event's folder, including the slashes (for example, `/latww2026/`). Check the exact folder in a real page address first.

- **Visit-level numbers include other pages.** The segment keeps every visit that viewed at least one event page, along with everything else that visitor did. Visits, time on site, outlinks and downloads can include pages outside the event.
- **For page counts, skip the segment.** In Behaviour > Pages, open the event folder in the hierarchical view. Its pageviews only count event pages.
- **For traffic sources, use a second segment.** Make one with **Entry page URL** contains the folder, and use it for Acquisition reports (All channels, Websites, Campaigns). A visit's source belongs to the page it landed on, so this keeps other sites' traffic out of the event's sources. Use the Page URL segment for everything else.
- **Outlinks and downloads:** check the URLs in the segmented reports and leave out any that don't come from event pages.

| Stat | Where to find it | What it shows |
| --- | --- | --- |
| Visits, unique visitors, pageviews | Visitors > Overview | Overall reach. Visits are sessions, unique visitors are roughly people (one per browser), and pageviews are every page loaded. |
| Visits by day | Visitors > Overview, with the period set to Day | When interest peaked. Compare the peaks with session days and newsletter send times. |
| Engagement | Visitors > Overview: actions per visit, average visit duration, bounce rate | How much people did once they arrived. A bounce is a visit that viewed one page and left. |
| New and returning visitors | Visitors > Engagement | Whether people came back, for example to register for more sessions or watch recordings. |
| Top pages | Behaviour > Pages, with the table set to flat | Which pages drew the most views. Session pages show interest in each session. Also check pages such as the schedule, registration instructions and recordings index. |
| Entry pages | Behaviour > Entry pages | Where people first landed. It shows which links (in newsletters, emails or intranet posts) brought people in. |
| Traffic sources | Acquisition > All channels | How people got to the site: direct (bookmarks and links in emails without a campaign tag), websites, search engines or campaigns. |
| Referring websites | Acquisition > Websites | Which sites sent visitors, such as the intranet, Compass, Teams or other gov.bc.ca pages. On sites behind the IDIR login, many visits show `sfs7.gov.bc.ca`, the login page, as the referrer. That hides where those visitors really came from, so report them as "via IDIR login (source unknown)". Campaign tags survive the login, which is another reason to tag links. |
| Register and other outbound clicks | Behaviour > Outlinks | Clicks from the site to other sites. Clicks to the learning system are a stand-in for registration intent. Clicks to the CART link show captioning use. |
| Downloads | Behaviour > Downloads | Files people opened, such as slide decks, participant resources, transcripts and caption files. |
| Recording views | Behaviour > Pages for each recording page, or Behaviour > Media if the Media Analytics plugin is installed | Interest in recordings after each session. Without the plugin, Matomo counts page views, not whether the video was played. |
| Time of day | Visitors > Times | When people visit. Useful for setting the newsletter send time. Check whether it's in site time or server time. |
| Devices | Visitors > Devices | Desktop compared with mobile use, which helps decide how much to test on phones. |

## Newsletter stats

### Set up the campaign segment

1. **Find the campaign names.** Go to **Acquisition > Campaigns**. The Campaign Names report lists each `mtm_campaign` value and its visits. Check the event's notes for the codes used.
2. **Make a campaign segment.** Open the segment editor (**All visits > Add new segment**). Choose **Referrers > Referrer type** is `Campaign`, and **Referrer name** starts with the campaign code (for example, `latww27day` for the L@WW 2027 daily newsletters). Under "This segment is visible to", choose **all websites** so you can use it on other sites.
3. **Check for the content report.** If Acquisition > Campaigns also shows **Campaign Content** or **Campaign Name - Content**, the Marketing Campaigns Reporting plugin is installed and ranks each tagged link directly. If not, use Entry pages, or the keyword under each campaign name if `mtm_kwd` was used.

### Stats to pull

| Stat | Where to find it | What it shows |
| --- | --- | --- |
| Recipients, failed sends | Emailer > the newsletter > Campaign details for each send | How many people each issue reached. This is the base for every rate below. |
| Visits from each issue | Acquisition > Campaigns (Campaign Names), with no segment | How many site visits each day's newsletter produced. Compare days to see which issues worked best. |
| Visits per 100 recipients | Visits from each issue divided by recipients, times 100 | A response rate you can compare across issues and years. It's visits, not people, so treat it as approximate. |
| Newsletter share of site traffic | Visits from all issues divided by total visits in Visitors > Overview | How much of the site's traffic came from the newsletters. |
| Top links in each issue | Campaign segment, then Behaviour > Entry pages (or Campaign Content, if the plugin is installed) | Which links people followed, ranked by visits. On Entry pages, each landing page stands in for the link that led to it, so two links to the same page can't be split. |
| Engagement of newsletter visitors | Campaign segment, then Visitors > Overview | Actions per visit, time on site and bounce rate for newsletter visits. Compare with the whole site to see if newsletter readers explored more. |
| Register clicks after a newsletter visit | Campaign segment, then Behaviour > Outlinks | How many newsletter visits went on to the learning system. The closest measure of registrations from the newsletters. |
| Visits over time | Acquisition > Campaigns, then the row evolution icon on a campaign row | How long each issue kept bringing visits after it was sent. |

### Links that go to different places

A segment limited to pages on the event site misses newsletter visits that went elsewhere.

| Link goes to | How to report on it |
| --- | --- |
| **The event site** | Use the campaign segment. Entry pages ranks these links. |
| **Another government site that has Matomo tracking** | Use the campaign segment **without** a page restriction. If the site is in the same Matomo site as the event pages (such as the shared Corporate Learning site), it shows in the same Entry pages report. If not, switch sites with the site selector and apply the same segment there. |
| **An external site, or one without Matomo** (including the learning system registration pages) | Matomo can't count these clicks. Use a stand-in measure from the list below. |

To check which Matomo site a destination is in, ask the Matomo admin or check **All websites**. You can also view the destination page's source and search for `idSite` or `setSiteId`.

Stand-in measures for links Matomo can't track:

- **Outlink clicks from your pages.** When people go from an event page to the learning system, Matomo records it under Behaviour > Outlinks. A **goal** for clicks on links to the learning system credits registrations to the newsletter campaign.
- **Registration numbers.** Compare enrolments in the learning system before and after each send.
- **Route the link through a tracked page.** Link to the session's page on the event site, which has the Register button, instead of straight to the registration page. This adds a click for readers, so use it where tracking matters most.
- **Emailer data.** The Emailer doesn't report clicks or open rates yet. Use its recipient count for each campaign, and divide campaign visits by recipients for a rough "visits per 100 recipients".

Give every tagged link a unique `mtm_content` value so each link can be reported on its own, and only tag links to sites with Matomo tracking. Keep a spreadsheet of each issue's links and tags. It makes the report much faster to build.

## Subscription stats

Use the Emailer for the list numbers and CHEFS for when people signed up. When a newsletter's sign-up form is a CHEFS form, each submission is a subscribe or unsubscribe request, and **Sync** in the Emailer pulls them into the list.

| Stat | Where to find it | What it shows |
| --- | --- | --- |
| Active subscribers | Emailer > the newsletter dashboard (summary cards) | The current list size. Note the number on each send date too, from Campaign details. |
| Subscriptions and removals by month | Emailer > the newsletter dashboard > List Activity | Sign-ups, removals and net change for each month. |
| How people joined | Emailer subscription history (export from the dashboard), by source | Whether people came through the form (API sync), a CSV import or a manual add. |
| Unsubscribes | Emailer > the newsletter dashboard: unsubscribed count, plus List Activity | People who left the list, through the form or by hand. |
| Audit and reconfirmation removals | Emailer > the newsletter dashboard: Recent Audit Removals | People removed because they left government or didn't reconfirm. Report these separately from unsubscribes, since they aren't a reaction to the newsletter. |
| Sign-ups over time | CHEFS > the form > Submissions, exported to CSV, if you have access to the form. Otherwise, use the Emailer subscription history export, which dates each sign-up by when Sync ran. | The date of each form submission, including the promotion period before the event. |
| Subscribe and unsubscribe requests | CHEFS export, counted by the action field, if you have access | How many people used the form to join or leave. A report for this in the Emailer is requested in issue #574. |

The CHEFS and Emailer numbers won't match:

- People who submit the form twice count twice in CHEFS but once in the Emailer.
- The Emailer list also includes people added by CSV import or by hand, and removes people through the audit and reconfirmation.
- New CHEFS submissions only reach the Emailer when someone runs Sync.

For list size, report the Emailer numbers. Use CHEFS to show when interest picked up.

## What these tools can't tell you

| Gap | Where to get it instead |
| --- | --- |
| Registrations and attendance per session | The learning system and Teams attendance reports. Matomo only shows clicks toward registration. |
| Email opens | Not available. The Emailer doesn't report open rates yet. |
| Clicks on links to untracked sites | Not available. See the stand-in measures above. |
| Views of the newsletter browser copies | Not available, since the posted files don't have Matomo tracking. |
| Whether recordings were actually watched | Media Analytics plugin, if the Matomo admin can add it. Otherwise, report recording page views. |
| Anything before tracking started | Not recoverable. Use learning system registrations and CHEFS sign-ups for that period. |

## Metrics checklist

Report these for each issue and for the campaign as a whole.

- [ ] **Website reach**: visits, unique visitors and pageviews, for event week and the full range
- [ ] **Top pages**, including session pages and recordings
- [ ] **Traffic sources**, including the newsletter share of visits
- [ ] **Register clicks**: outlinks to the learning system, or goal conversions if a goal is set up
- [ ] **Registrations**: enrolments per session in the learning system, compared with send dates
- [ ] **Visits from each newsletter issue**, and visits per 100 recipients
- [ ] **Top links in each issue**
- [ ] **Engagement** of newsletter visitors compared with the whole site
- [ ] **List size**, sign-ups, unsubscribes and audit removals
- [ ] **Gaps**: when tracking started, and links that couldn't be tracked

## Related guides

- [Newsletter and Campaign Emailer](newsletter-emailer.md)
