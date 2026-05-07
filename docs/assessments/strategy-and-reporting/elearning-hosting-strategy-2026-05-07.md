# eLearning Hosting Strategy: KeplerLMS vs. SCORM-on-ELM

**Date:** 2026-05-07
**Status:** Discussion paper for working group
**Scope:** Where new and migrating eLearning content should be hosted, and on what criteria

---

## Author bias disclosure

This paper is authored by the original developer of KeplerLMS. That is a real bias and worth naming up front. To compensate, this document deliberately:

- States the SCORM-on-ELM case in its strongest form before critiquing it.
- Distinguishes what KeplerLMS **does today in production** from what it is **planned to do**.
- Explicitly identifies course types where SCORM-on-ELM is the better answer.
- Names operational risks that argue *against* concentrating delivery in KeplerLMS until specific gating criteria are met.

The intent is not to win an argument. It is to give the working group a defensible decision framework that survives a hostile reading.

---

## 1. The question on the table

A colleague has raised reasonable skepticism: for simpler self-paced content, why route learners through KeplerLMS — accepting the 5+ minute CData enrollment-bridge latency, an additional system to operate, and another link in the failure chain — when ELM already supports SCORM natively? The learner registers and launches in the same click, no bridge, no second authentication, no second authorisation surface.

This skepticism is healthy. It deserves a structured answer rather than a default "KeplerLMS wins." The honest answer is **it depends on the course**, and the criteria can be made explicit.

---

## 2. The two options, stated fairly

### Option A — SCORM hosted directly on ELM

The learner experience: register in ELM, launch from the transcript, content runs inside ELM's player frame, completion + score post directly to the enrollment record, no intermediary system.

**What you get:**

- **Real-time enrollment-to-launch.** No CData bridge, no 5-minute lag.
- **Single sign-on already solved.** ELM is the auth boundary.
- **One fewer system to operate, monitor, back up, and patch.**
- **Native to PeopleSoft's reporting and compliance views.** Mandatory training rolls up where managers and auditors expect it.
- **Vendor-supported runtime.** Whatever PeopleTools edition is deployed, the SCORM player is part of it; no custom code in the launch path.

**What you give up:**

- **Version control.** SCORM packages are uploaded through ELM admin pages. There is no Git, no diff, no PR review. "Fix a typo" means re-export, re-zip, re-upload, re-version a Learning Component, with no enforced history.
- **Iteration speed.** Content updates are package-level. No partial updates, no asset-level fixes.
- **Communications.** Limited to whatever ELM's notification configuration permits. Custom welcome emails, session reminders, conditional follow-ups, per-course template overrides — not available without development work in PeopleSoft.
- **Analytics ceiling.** ELM captures score, completion, time, and (if the content emits it) `cmi.interactions.n.*` per attempt. No xAPI. No LRS. No ability to instrument anything beyond what the SCORM 1.2 / 2004 vocabulary already defines. *This is a hard structural limit, not a configuration gap — see §4.*
- **Cross-system visibility.** A course on ELM is invisible to LSApp's catalogue admin views unless we manually keep metadata in sync, which is exactly the fragmentation problem the working group is trying to retire.
- **Authoring tool independence.** Content has to be SCORM 1.2 (and ideally only SCORM 1.2, given ELM's partial 2004 support). H5P, web-component-based content, and anything emitting xAPI either has to be SCORM-wrapped (lossy) or hosted elsewhere.

### Option B — Hosted via KeplerLMS (current and target architecture)

The learner experience: registers in ELM, ELM tells CData, CData feeds KeplerLMS, learner launches from KeplerLMS course page, KeplerLMS gates access, content runs as static HTML/SCORM/H5P, completion is recorded locally and posted back to ELM.

**What you get:**

- **Course content lives in Git.** Source of truth is unambiguous. Edits are reviewable, diffable, attributable, rollbackable. This directly addresses the four "core tensions" documented in `development-challenges.md`.
- **Communications layer.** CHES email queue, per-course template overrides, welcome / reminder / completion / facilitator-alert workflows, daily digest support.
- **Cohort and session capability.** Native facilitator-led delivery model with attendance, hybrid completion (content + attendance), and learner dashboard — features Moodle's Face-to-Face plugin handles awkwardly.
- **Centralised dashboard.** Admin can see enrollment, progress, completion, time-on-task, attendance, and email delivery state in one place rather than reconciling ELM transcripts against Moodle reports against partner-platform exports.
- **Authoring flexibility.** SCORM 1.2, H5P with native xAPI emission, and plain HTML/CSS/JS course models all supported alongside the same enrollment and completion plumbing.
- **A path to a real LRS** (`docs/lrs-implementation-feasibility.md` in the KeplerLMS repo). Three additive tables, one new endpoint, no migration risk — but explicitly **deferred** until current course models are validated in production. More on this in §4.

**What you give up:**

- **Real-time launch.** The CData bridge introduces a 5+ minute window between ELM enrollment and KeplerLMS-side availability. For a learner who registered for mandatory training in a panic five minutes before a deadline, this matters.
- **An extra operational surface.** A second app, a second database, a second backup story, a second incident response loop. Today this is a single VM with a SQLite file — modest, but non-zero.
- **Dependence on the bridge.** When CData is down or rate-limited, learners can register in ELM but can't launch in KeplerLMS until sync resumes. ELM-native SCORM has no such dependency.
- **Concentration risk.** The more learning that flows through KeplerLMS, the more its outages matter. ELM-native SCORM can keep delivering even if every other system we operate is down.

---

## 3. The "fragmentation glued by institutional knowledge" problem

The working group has stated the current state plainly, and the December 2025 `development-challenges.md` document captured it before any of this discussion: we operate **none** of the three coherent architectural models that mature LMS deployments tend to settle into.

> **Model A — LMS-First:** Moodle activities + supported plugins. External tools are exceptions.
> **Model B — Content-First:** Standalone web courses. The LMS handles registration, launch, completion only.
> **Model C — Explicitly Governed Hybrid:** Clear rules for which content goes where. Rare and expensive to maintain.

Our current state mixes Moodle, ELM, partner platforms, WordPress LearningHUB, LSApp, and assorted file shares with no enforced rule about which content goes where. The criterion for "where does this course live" today is, honestly, **whoever set it up first and whoever still remembers how**. That is the institutional-knowledge fragility the working group has identified.

The eLearning-hosting question therefore is not just "Kepler vs. ELM for this course." It is **"can we agree on a rule about which content goes where, and apply it consistently?"** Without that, neither option succeeds — we just pick a different surface to scatter content across.

The strongest argument for KeplerLMS-as-default is **not** that it has more features. It is that it makes Model B operationally feasible at our scale, with our team, on our existing server. The strongest argument for ELM-native SCORM is that it makes Model A trivial for content that genuinely belongs in Model A.

A defensible policy probably uses both: KeplerLMS as the default Model-B host, with explicit named exceptions where ELM-native SCORM is documented as the preferred surface. The point is the **rule is written down and applied**, not which option wins on any given course.

---

## 4. The LRS / analytics dimension

This is where the conversation shifts from "where do we host this course" to "what business are we actually in."

### What ELM can capture (the ceiling)

- Completion status (passed / failed / completed / incomplete)
- Score (raw, min, max, scaled in 2004)
- Total time in the SCO
- Lesson location and `suspend_data` for resume
- `cmi.interactions[]` per attempt — question-level results, *if* the content emits them and the L&D team is willing to write PS Query / BI Publisher reports against `PS_LM_CI_TRK_INTR`

That is the entire vocabulary. **There is no LRS in ELM. There is no xAPI endpoint. There is no statement store.** Oracle is not adding one — Oracle's strategic LMS is Oracle Learning Cloud (Fusion HCM), and PeopleSoft ELM is in maintenance mode. The L&D industry shifted to xAPI / cmi5 specifically to escape this ceiling, and that shift happened a decade ago.

### What modern eLearning measurement looks like

xAPI lets content emit statements like "Allan watched the video to 1:43 then scrubbed back to 0:30," "Allan opened the glossary 4 times during module 2," "Allan attempted the branching scenario via path A then retried via path C." Those statements land in a Learning Record Store and become queryable for analytics that a single completion-and-score row can never approximate.

The L&D community broadly considers raw "did they finish, what was the score" to be a weak measure of learning. Not invalid — useful for compliance — but no longer sufficient on its own to justify investment in a course or to demonstrate impact.

### The implication

If we host eLearning **only on ELM-native SCORM**, our analytics ceiling is permanently capped at score-and-completion. We can never instrument what we don't already capture, because the storage layer doesn't exist.

If we host eLearning **on KeplerLMS**, we're not getting xAPI today either — `h5p-shim.js` currently *discards* statements rather than persisting them. But the `lrs-implementation-feasibility.md` doc in the KeplerLMS repo lays out exactly how to add it: three additive tables, one new endpoint, ~1–2 weeks of work, zero breaking changes. **It is a deferred but designed-for capability.** ELM has no equivalent path.

This is the strongest version of the argument for KeplerLMS-first: it is the only surface we operate that has a credible path to richer learning analytics. Whether we ever exercise that path is a separate decision — but losing the option would be irreversible.

### The honesty qualifier

"KeplerLMS can become an LRS" is a planned capability, not a current one. The LRS feasibility doc explicitly recommends **deferring implementation until current course models are validated in production**. We should not lean on this in colleague-facing arguments as if it were available now. The defensible framing is: "ELM forecloses the option, KeplerLMS preserves it."

---

## 5. Comparison on the dimensions that matter

| Dimension | SCORM on ELM | KeplerLMS |
|---|---|---|
| **Enrollment-to-launch latency** | Real-time | 5+ minute CData bridge lag |
| **Auth surface** | ELM only | ELM + KeplerLMS (REMOTE_USER) |
| **Source of truth for content** | ELM Learning Component (opaque) | Git repository (auditable) |
| **Production-edit risk** | Yes — admin can replace package | Eliminated — Git is the only path |
| **Communications** | ELM notifications only | CHES queue + per-course templates + digest |
| **Cohort / facilitated delivery** | Awkward — ELM session offerings | Native — cohorts, sessions, attendance, hybrid completion |
| **Dashboard / cross-course visibility** | ELM transcript views; manual reconciliation | Single admin surface across all courses |
| **Analytics today** | Score + completion (+ buried interactions) | Score + completion (xAPI discarded) |
| **Analytics ceiling** | **Hard ceiling at SCORM 2004 vocabulary** | Designed for LRS extension, deferred |
| **Authoring formats** | SCORM 1.2 (2004 partial); H5P only via SCORM wrap | SCORM 1.2, H5P/xAPI, plain HTML, custom |
| **Operational surface** | Already operated for everything else | Additional VM-hosted PHP/SQLite app |
| **Failure modes that can block launch** | ELM down | ELM down, CData down, KeplerLMS down |
| **Disaster recovery** | PeopleSoft DBA function | Copy a SQLite file |

No row dominates uniformly. Six rows favour KeplerLMS strongly, two rows favour ELM strongly, the rest are mixed or context-dependent.

---

## 6. Where SCORM-on-ELM is genuinely the better answer

To take the colleague's position seriously, here are the cases where ELM-native SCORM wins and we should say so out loud rather than defaulting to KeplerLMS:

1. **Mandatory compliance training where the SCORM package is authoritative and rarely changes.** Privacy, IM-117, security awareness — content authored by another ministry, delivered as a vendor-supplied SCORM package, with completion-and-date as the only metric anyone will ever ask about. The bridge latency is real annoyance for compliance deadlines.
2. **Courses where the content owner is not the learning team** and we have no commitment or capacity to host their content in our Git workflow. Forcing external owners through Kepler's GitHub flow adds friction without value when their content is already SCORM-packaged elsewhere.
3. **Very low-volume legacy content** where the operational cost of routing it through KeplerLMS exceeds the value of having it in our admin dashboard. "Three completions per year" is a real category.
4. **Anything where regulatory or audit posture requires the LMS to be the system of record for delivery**, not just for registration. We currently have no such requirement, but it is worth noting as a category.
5. **During any period when CData reliability is unacceptable.** If the bridge is causing more learner-facing problems than the additional features are solving, ELM-native SCORM is the safer surface.

A clear policy distinguishing (1)–(5) from everything else is more valuable than a strong opinion either way. **Writing the criteria down is the actual deliverable.**

---

## 7. The state-of-readiness qualifier

A balanced report has to be honest about where KeplerLMS sits as a delivery target *today*, on May 7, 2026.

From `docs/assessments/overall-technical/keplerlms-merge-evaluation.md` (last updated April 12):

**Done in LSApp (preparation phase):**
- Course delivery columns on `courses`
- 9 enrollment/cohort tables with audit triggers
- Email queue with retry logic
- SCORM and H5P shim files placed (inert — endpoint URLs await the API)

**Not started:**
- `includes/enrollment_service.php` (Phase 1)
- `tools/elm-enrollment-sync.php` (Phase 1)
- Completion handler with ELM posting (Phase 1)
- `api/scorm.php` endpoint (Phase 2)
- `includes/course_gate.php` (Phase 2)
- All admin and learner UI (Phase 3)
- LRS work (deferred per the feasibility doc)

The KeplerLMS source itself (`../keplerlms`) is feature-complete and in production-ready shape, but it has not yet been merged into LSApp, and the working architectural target is the merged app, not the standalone KeplerLMS install. The estimated effort to complete Phase 1–3 is several focused weeks. The merge has been at a "stable plateau" for roughly a month.

**What this means for the decision:**

- For courses we want to host **before Phase 1–3 land in LSApp**, the choice is between standalone KeplerLMS (which works) and ELM-native SCORM (which works). Both are real options.
- For courses we want to host **after Phase 1–3 land**, the choice is between merged-LSApp KeplerLMS and ELM-native SCORM. The architectural argument shifts toward the merged app because cross-course visibility, catalogue integration, and the LRS path all live on the same surface.
- The single most useful thing we could do for the strategic argument is **finish Phase 1**. Until enrollment sync runs end-to-end against a real ELM course in the merged app, the "KeplerLMS-first" recommendation is partly a forward-looking commitment rather than a description of current capability.

---

## 8. Recommended decision framework

Rather than a single binary recommendation, the proposal is a **policy** the working group can apply consistently:

### Default

New eLearning courses are hosted on **KeplerLMS** (standalone today, merged into LSApp once Phase 1–3 ships). This is the path that:

- Resolves source-of-truth ambiguity (Git → KeplerLMS).
- Enables the communications, cohort, and dashboard capabilities we are asked for repeatedly.
- Preserves the option for richer analytics via the deferred LRS work.
- Aligns us with Model B (content-first), the architectural model we are converging on.

### Documented exceptions

A course is hosted on **ELM-native SCORM** when *any* of:

1. The content is vendor-supplied SCORM with no commitment to maintain it in our Git workflow.
2. Real-time enrollment-to-launch is a hard requirement (deadline-driven mandatory training where the 5-minute bridge lag has caused learner-facing incidents).
3. The course is low-enough volume that the operational cost of KeplerLMS hosting exceeds the value of unified administration. *Threshold to be agreed — suggested starting point: <50 enrollments/year and no roadmap for expansion.*
4. The content owner is outside the learning team and we have no capacity to onboard them to Kepler's workflow.

### Revisit triggers

The policy should be revisited when:

- Phase 1–3 of the KeplerLMS merge ships into LSApp.
- The CData bridge SLA improves or degrades meaningfully.
- An LRS becomes a real (not deferred) capability.
- A course type emerges that doesn't fit cleanly into the rule.

### What to write down

- The **decision criteria** above — public, in `docs/`, version-controlled.
- For each exception course, **the specific reason** it is on ELM rather than Kepler. This converts "institutional knowledge" into auditable rationale.
- The **review cadence** — quarterly is probably enough.

---

## 9. The honest summary

The colleague is right that for some content, ELM-native SCORM is more efficient. The author's bias toward KeplerLMS does not change that.

The author is right that for most content, KeplerLMS gives us capabilities ELM structurally cannot — chiefly version control, communications, cohort delivery, cross-course visibility, and a path (deferred but designed) to learning analytics that aren't capped at score-and-completion. The colleague's skepticism does not erase those.

The disagreement is therefore **not about which option is better in the abstract** but about **where we draw the line between default and exception**. Both of us probably agree that the worst outcome is the current one: every course landing wherever institutional knowledge happened to put it, with no rule and no review.

The deliverable the working group needs is not a winner. It is a written policy — defaults, exceptions, criteria, review cadence — applied consistently for the next year. Picking *either* option as the default and writing the rules down is materially better than continuing without a rule. Picking KeplerLMS as the default is, in this author's biased-but-evidenced view, the better of those two policies, contingent on Phase 1 of the merge actually shipping.

---

## Appendix: source documents referenced

- `lsapp5000/docs/assessments/overall-technical/development-challenges.md` — Moodle / version control / authoring tensions
- `lsapp5000/docs/assessments/overall-technical/keplerlms-merge-evaluation.md` — Merge plan, prep status, phase sequencing (last updated 2026-04-12)
- `keplerlms/KeplerLMS_Strategic_Proposal.md` — Original strategic case for KeplerLMS as the unified platform
- `keplerlms/keplerlms/docs/lrs-implementation-feasibility.md` — LRS extension design and deferral rationale
- `keplerlms/keplerlms/README.md` — Current capability inventory
- `keplerlms/keplerlms/CLAUDE.md` — Architecture overview

