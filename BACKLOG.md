# LSApp Backlog — Prioritized

> Scrum-lead triage of all open GitHub issues, grouped by **risk × value × blocking-power**.
> Generated 2026-06-04, updated 2026-06-04. **55 open issues.** Re-run triage as issues are added/closed.
>
> **Recently closed:** #78 (People table primary key) — ✅ done & deployed to prod. All 6 phases of the `people.id` surrogate migration complete; IDIR renames are now a safe one-cell update. This **unblocks #108**.

---

## 🔴 P0 — Operational risk & foundational blockers

These either expose the team to "could break with no lead time" risk or block a lot of downstream work.

| # | Title | Why P0 | Notes |
|---|-------|--------|-------|
| **#5** | Get a service account for automations | User-flagged high priority. The ELM→Hub sync currently runs on a personal IDIR from a Mac Mini on a desk — single point of failure, could break anytime. | Procurement/iStore lead-time item. Start the request **now** even though code isn't blocked. Cost scoped (~$5–12.50/mo) + forms. |
| **#6** | Automate ELM→LSApp→Hub pipeline | Removes the desktop dependency entirely (scheduled task on Kepler). | **Blocked by #5.** Sequence after the service account lands. |

> ~~#78 (People table primary key)~~ — ✅ **closed**, was the foundational blocker for #108. Done and deployed to prod.

---

## 🟠 P1 — Functional bugs (broken behavior users hit today)

| # | Title | Severity / Quick win |
|---|-------|----------------------|
| **#84** | Leave weekly email shows *next* week, not this week | Clear off-by-one bug; everyone on a team gets the wrong email weekly. **Quick win — do first.** |
| **#106** | `courses_changes_comments` table unused; comments read from timeline instead | Data-layer correctness; comments aren't landing where intended. |
| **#68** | Can't edit an existing partner contact (must delete/re-add) | Regression vs legacy; also missing "Retire" option. |
| **#69** | Partner contact data issues (`unknown@gov.bc.ca` mailto links) | Import normalization + UX. Pairs with #68 as a "partner contacts" mini-epic. |
| **#80** | Course "ELM Direct Link" sends user to ELM Maintain Courses page | Broken link behavior. |
| **#95** | Coaching Essentials Part 1 — broken links | Likely same root cause as #80 (migrated ELM link fields). Investigate together. |
| **#86** | Change-request URL special-character conversion | Link rendering bug. |
| **#47** | Duplicate course listing in person profile | Data/dedup bug. |
| **#50** | "Date created" incorrect on person requests tab | Bug. |
| **#77** | Dashboard team count differs from Teams page | Counting inconsistency — pick the source of truth. |
| **#49** | Broken image in Courses & Classes doc | Docs content fix, trivial. |

> **Cluster tip:** #80 + #95 (migrated ELM link fields) and #68 + #69 (partner contacts) are each one focused PR.

---

## 🟡 P2 — High-value features

| # | Title | Notes |
|---|-------|-------|
| **#108** | Consistent people-assignment mechanism | ✅ **Unblocked** (#78 + #83 both done) — **ready to scope now.** Parent epic for the assignment cleanup: unified picker/service for external facilitators, active-only filtering, branch-vs-everyone. Also flag UI still referencing people by IDIR. |
| **#4** | Partner activation → automated welcome email | Well-scoped; fits existing email-template/event infra. Strong ROI, removes manual follow-up. |
| **#11** | Approval workflow for course-change guidance | Already proven needed (people adding misleading guidance). **Closely tied to #7.** |
| **#7** | Course Delivery Update guidance is wrong | Content fix **plus** governance — fold the correction into #11's review process. |
| **#64** | Attendance "responsibility for processing" field | Enables dashboards/reminders; sets up partner-administered classes. |
| **#12** | Monthly report: courses added to the Hub (sortable by platform) | Stakeholder (Shannon) ask; ELM-side query already exists. |
| **#65** | LST Dashboard updates | Bundle of dashboard improvements from LST meeting; some sub-items deferred. Worth splitting. |
| **#3** | New-partner request form lists courses they own | Bonus: relate to existing Hub courses. |

---

## 🟢 P3 — UX consistency & polish

| # | Title |
|---|-------|
| **#60** | Inconsistent Edit-button placement across pages |
| **#61** | Inconsistent table headers / sort affordances |
| **#66** | Move Request Notes above Notes on course/class pages |
| **#67** | Class page layout for associated people (move Assigned/Requested/Modified to sidebar) |
| **#70** | Enrollment progress-bar colors inverted vs legacy expectations |
| **#10** | Classes filters (status defaults, Inactive/Cancelled overlap, missing Requested) |
| **#41** | Show year on classes outside the current calendar year |
| **#85** | "GitHub" badge on feedback kanban cards (tiny) |

---

## ⚪ P4 — Page-feedback queue (small content/UX notes)

Lower-priority pinned-note feedback; batch into a "feedback cleanup" sprint. Several are questions/discussions rather than defined work:

`#30, #32, #33 (in-progress), #38, #44, #45, #46, #51, #52, #54, #62, #63, #79, #82, #87, #88, #89, #90, #92, #93, #94, #96, #97`

> A few are quietly substantive (#52 claim button, #62 last-modified date, #92 org chart, #97 assign-to-IDIR) — they may graduate to P2/P3 once triaged. #33 is already in progress.

---

## 📋 Recommended next sprint — "Stabilize + unblock"

1. **Kick off #5 today** (procurement clock) — non-coding, parallelizable.
2. **Quick-win bug sweep:** #84 → #106 → #49, then the link cluster (#80/#95) and partner-contacts cluster (#68/#69).
3. **One feature with clear ROI:** #4 (partner welcome email) — self-contained, uses existing infra.
4. **Scope #108** — now unblocked (#78 done). Start with a survey of current assignment patterns, then a unified picker/service design.

### Dependency chains
- `#5 → #6` (service account before pipeline automation)
- ~~`#78 / #83 → #108`~~ — ✅ resolved; #108 is now unblocked.

### Merge candidates
- **#7 + #11** → ship as one piece of work (guidance correction + approval governance).
- **#80 + #95** → one PR (migrated ELM link fields).
- **#68 + #69** → one PR (partner contacts).
