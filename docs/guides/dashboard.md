# Dashboard

The dashboard is the LSApp landing page. It is built from **widgets** — the calendar, the team cards, the leaderboards, the charts — and you choose which ones appear and in what order. Your layout is saved against your profile, so it follows you to any browser or device, and nobody else sees it.

If you never customize anything, the dashboard shows every standard widget in its standard order, exactly as it always has. A few widgets are **opt-in** — they never appear until you add them yourself (see the table below).

## Customizing your dashboard

Select **Customize** in the top-right of the dashboard. The editor shows two lists:

- **Your dashboard** — the widgets you currently have, in the order they appear.
- **Available widgets** — everything you're not using.

From here you can:

- **Reorder** — drag a widget up or down, or use its ▲ ▼ chevrons to move it one spot at a time.
- **Remove** — select the ✕ on a widget. It moves back to the Available list in its usual place; nothing is lost.
- **Add** — select the ✚ on any available widget.
- **Remove all** — clears the list in one go, for when you want to build up from nothing rather than pare down from everything.
- **Reset to default layout** — puts everything back the way it started.

Nothing changes until you select **Save layout**. **Cancel** discards your edits.

Widgets marked **Half** take up half the page width and sit side by side with the next half-width widget. Everything else spans the full width. Widget widths aren't adjustable yet.

## The widgets

| Widget | Shows |
|---|---|
| Global search | Search box across courses, people, and classes |
| Week at a Glance | This week's classes, holidays, and who's away |
| Executive Director | The branch Executive Director, featured |
| Branch teams | One card per branch team, with its director and headcount |
| Org stat tiles | People, Teams, Functions, and Collaborators counts |
| Course change requests | Open change requests by progress, and how many await approval |
| Top learning partners | The four partners with the most published courses |
| Course team roles | Course Steward and Developer roles, with assignment counts |
| Course categorization | Audiences, delivery methods, platforms, and topics |
| Learning platforms | LearningHUB, PSA Learning System, and PSA Moodle |
| LSApp features | Emailer, Resource Reviews, and Documentation |
| Top facilitators | Who facilitated the most classes in the last 12 months |
| Top administrators | Who completed the most service requests in the last 12 months |
| Classes facilitated | Monthly facilitated class volume, last 12 months |
| Service requests | Monthly service request volume, last 12 months |
| Top contributors | All-time GitHub commits, PRs, and issues |
| Top course stewards | Who stewards the most active courses |
| Top developers | Who develops the most active courses |
| External resources | Managed links to platforms, support, and communications |
| Bookmarked docs | Documentation pages you have bookmarked (half width) |
| Activity feed | Recent changes across LSApp as a feed (half width, **opt-in**) |

**Bookmarked docs** lists the documentation pages you've bookmarked — add one from the **Bookmark** button on any doc page. It's personal: it only ever shows your own bookmarks, and the same list appears on your profile.

**Activity feed** shows what's been happening across LSApp — classes scheduled, change requests opened and moved along, courses edited, doc pages updated — grouped into short posts, with sync runs summarised in a single line. It's opt-in: add it from **Customize**. See [Activity feed](activity-feed.md).

**External resources** used to live in the page footer. It now appears only as a widget, so if you remove it you won't find those links elsewhere — add it back from the editor.

New widgets are badged **New** in the Available list for 30 days and sorted to the top, because a saved layout never picks up a new widget on its own. If you've customized your dashboard, the editor is the only place you'll meet one.

A widget with nothing to show doesn't render. If Top Contributors is empty, for instance, nobody has a GitHub handle with any recorded activity — the widget stays on your layout and appears as soon as there's something to display.

Course change requests is the exception: with nothing outstanding it says so rather than vanishing, because "nothing to do" is the answer it exists to give.

## An empty dashboard

Removing every widget is allowed, and it sticks — the dashboard won't quietly put them back on your next visit. You'll get a short message with a link back to the editor. Use **Reset to default layout** to undo it.

## Without JavaScript

The editor works fully without JavaScript. The ▲ ▼ chevrons, ✕, ✚, and Remove all are ordinary buttons that submit and re-render the editor; only Save writes anything. Both paths save identically.

The chevrons also stay available *with* JavaScript enabled, because dragging is mouse-only — they're the keyboard and touch route to reordering.

## For operators

The layout is stored in `people.dashboard_widgets` as an ordered `slug:width` list (for example `week-calendar:12,top-facilitators:6`).

- `NULL` means the person has never customized — they get the default layout.
- `'none'` means they removed every widget — they get an empty dashboard.
- An unreadable value degrades to the default rather than breaking the page.

Changes are captured in the audit log like any other `people` column. Adding a new widget requires a registry entry in `includes/dashboard_widgets.php` and a partial in `includes/dashboard/`; see [CLAUDE.md](https://github.com/PSA-Corporate-Learning-Branch/lsapp5000/blob/main/CLAUDE.md) for the contract.
