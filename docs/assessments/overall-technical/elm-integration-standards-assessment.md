# ELM Integration Standards Assessment

**Author:** Allan Haggett
**Date:** 2026-05-04
**Purpose:** Explain why KeplerLMS uses a custom CData gateway against PeopleSoft ELM rather than SCORM, AICC/HACP, xAPI, cmi5, LTI, or any other standard, and what the trade-offs would be if we switched.

This document is an internal explainer for the KeplerLMS team. It should give us — and anyone evaluating the integration — a clear picture of: what each standard actually does, where each one breaks against our cohort-based model, and why the bespoke CData integration is the right choice for our requirements.

---

## 1. Background — what we have today

KeplerLMS is a downstream learning experience platform sitting alongside PeopleSoft ELM. ELM is the system of record for compliance and transcripts. KeplerLMS is the system of record for the learning experience: course content, cohorts, sessions, attendance, facilitators, communications.

The two are joined by a custom integration built on CData APIs, originally written for the Moodle plugin in `psaelmsync/` and later reused for `keplerlms/`:

```
ELM → CData APIs → sync.php (every 5 min) → SQLite ← course_gate.php ← Learner
                                                ↓
                                          complete.php → CData APIs → ELM
```

### Intake half (ELM → Kepler)

`sync.php` polls the CData enrolment endpoint every five minutes using a high-water mark (`record_enrol_id`). For each new record it:

- Filters out records for ELM courses we don't manage (non-Kepler courses).
- Looks up whether the `COURSE_IDENTIFIER` matches a row in our `cohorts` table; if so, routes the record into `process_cohort_enrollment()` and creates a `cohort_enrollments` row. Otherwise creates a direct `enrollments` row.
- Resolves identity conflicts (GUID-vs-IDIR mismatches) with admin alerts.
- Queues a welcome email through CHES (cohort-specific or generic).
- Handles `Suspend` events the same way (status flip + notes).

The `cohorts` table represents one ELM `COURSE_IDENTIFIER` as a cohort instance with attributes ELM has no concept of: `completion_mode` (`content`/`attendance`/`hybrid`), `sessions_required`, `auto_complete`, `excused_counts`, `start_date`/`end_date`, plus child tables for `sessions`, `session_attendance`, `cohort_completions`, and `facilitators`.

### Completion half (Kepler → ELM)

`complete.php` is fired in several ways:

- Learner self-certification from inside a course page.
- SCORM/H5P-driven completion through the JavaScript API.
- Facilitator marking completion manually.
- Auto-complete when an attendance threshold is met for `attendance` or `hybrid` cohorts.

In all cases it POSTs a JSON payload (`COURSE_IDENTIFIER`, `ENROLMENT_ID`, `OPRID`, etc.) to a separate CData completion endpoint that ELM later reads from.

### Known issues with the ELM-side CData integration

We see flakiness, but it's tractable:

1. **Profile-change noise.** When a person's profile data changes in PeopleSoft (name, email, etc.), records re-flow through the enrolment feed. These are not real enrolment changes and we currently ignore them — manageable.
2. **Sub-second ordering.** The CData feed isn't sorted with microsecond precision, so in edge cases a `Suspend` can arrive before the matching `Enrol` (or two consecutive state changes can land in the wrong order). This is fixable on the ELM side by adding higher-precision timestamps or stable sequence ordering, and it's the most tractable of our concerns.

Neither of these is a fundamental flaw in the integration model. They're addressable on the ELM side. **The integration is more robust than it sometimes feels.**

---

## 2. The question we keep asking

> "Would HACP / SCORM / xAPI / a standard be more robust than what we built?"

The honest answer is **no — not for what KeplerLMS does**. To explain why, we need to walk through what each standard actually covers and where it falls short of our cohort model. That's the rest of this document.

---

## 3. SCORM and PeopleSoft ELM — how the standard conversation actually works

This trips most people up. SCORM is **browser-mediated**, not server-to-server. When ELM "launches" a SCORM course hosted on a separate IIS server, **there is no direct server-to-server communication between the IIS box and the ELM application server**. All telemetry flows through the **learner's browser** acting as the bridge.

```
   ELM server  ─┐                    ┌─ Your IIS server
                │                    │   (SCORM content)
                ▼                    ▼
              ┌───────────────────────┐
              │   Learner's browser   │
              │  (the only thing that │
              │  talks to both sides) │
              └───────────────────────┘
```

### Launch sequence

1. Learner clicks the course in ELM's enrolment list.
2. ELM serves a launch page containing a SCORM API JavaScript object — `API` for SCORM 1.2, `API_1484_11` for SCORM 2004.
3. The launch page opens the course content (on the content server) in an iframe or popup.
4. The content uses `window.parent` / `window.opener` traversal to find the API object in ELM's launch page.
5. The content calls `LMSInitialize()`, then `LMSGetValue()`/`LMSSetValue()`/`LMSCommit()` against the JS object.
6. ELM's launch page wraps those JS calls and POSTs them back to ELM's server.
7. On exit, the content calls `LMSFinish()` and ELM persists the final state.

Standardized data lives in CMI elements: `cmi.core.lesson_status`, `cmi.core.score.raw`, `cmi.suspend_data`, `cmi.interactions.*`, etc.

### Why a separate content server is essentially passive

The content server's only job is serving the static SCORM package files. It never directly authenticates against ELM, never knows who the learner is, never receives a callback, never pushes data to ELM. All "smart" runtime logic happens in JavaScript inside the learner's browser.

### Practical problems

1. **Same-Origin Policy / cross-domain frame access.** If the content lives on `learning.yourorg.gov.bc.ca` and ELM lives on `elm.gov.bc.ca`, the browser blocks the content's JS from reaching `window.parent.API`. Workarounds: host on the same registrable origin, use a `postMessage()`-aware SCORM wrapper (rare for off-the-shelf content), or import the SCORM package into ELM's content repository (the normal path).
2. **Mixed content / HTTPS.** HTTPS-on-HTTP iframe gets blocked.
3. **Authentication for content files.** If the content server requires Windows auth, the iframe gets a 401. SCORM content typically needs to be anonymously accessible at the URL level.

### Realistic SCORM deployment patterns

- **Pattern A — Import into ELM (recommended).** Zip the package, upload to ELM's content repository. ELM serves the files. No cross-origin issues. This is what 99% of PeopleSoft ELM SCORM deployments do.
- **Pattern B — AICC HACP.** Server-to-server HTTP POSTs, no browser bridge. Avoids the cross-origin problem entirely.

We have done Pattern A and find it limiting — we want more control than ELM's content repository gives us.

---

## 4. AICC HACP — the server-to-server alternative

HACP is **not browser-mediated**. It's plain HTTP POSTs between the content server and ELM:

1. ELM generates a launch URL with a session token (`AICC_SID`) and a callback URL (`AICC_URL`).
2. The learner's browser opens the content with those params.
3. The content's server does an HTTP POST from server to `AICC_URL` with `command=GetParam` to fetch the learner's prior state.
4. As the learner progresses, the server POSTs `command=PutParam` with CMI-style key/value pairs.
5. ELM responds with `error=0` / `error_text=Successful`.
6. On exit, the server POSTs `command=ExitAU`.

Wire format is `application/x-www-form-urlencoded` with INI-style response bodies. No XML, no SOAP, no CDATA pivot.

### How HACP compares to our CData gateway

| Concern | CData gateway | HACP |
|---|---|---|
| Transport | ELM → CData → poll → CData → ELM polls | Direct HTTP POST both ways |
| Latency | Poll interval (5 min) | Real-time |
| Auth | Custom token | Session token issued at launch, scoped to that attempt |
| Edge cases | Ours to debug | Oracle's spec, well-trodden |
| ELM-side custom code | Yes | None — uses built-in `LM_HACP` servlet |
| Standardization | None — only we understand it | AICC CMI-001, every major LMS supports it |

### Where HACP fits and where it doesn't

HACP is a viable replacement for **one narrow slice**: the content-completion conversation where a learner is in a launched session and the SCORM-style content reports completion or progress.

It is **not** a replacement for:

1. **Roster pre-fetch.** No "give me everyone enrolled in `COURSE_IDENTIFIER` 32090" call. ELM's HACP servlet only knows about the one launching learner.
2. **Suspension events.** When someone is removed from ELM, they won't launch — and HACP only fires on launch. So we'd never hear about it.
3. **Enrolment-time triggers.** Welcome emails on enrolment require knowing about the enrolment before the learner does anything. HACP's earliest signal is first launch.
4. **Attendance-only cohort completion.** Cohorts with `completion_mode = 'attendance'` complete when a facilitator marks the learner present in enough sessions. The learner never opens SCORM content for that completion. HACP requires a launched session to send completion.
5. **Facilitator-driven completion.** `completion_method = 'facilitator'` is admin-initiated, not learner-initiated.

So: HACP could replace `post_completion_to_elm()` in `complete.php:334` for direct enrolments and content-mode cohorts. It cannot replace the CData enrolment intake, the suspension flow, or the attendance auto-complete flow.

---

## 5. The KeplerLMS cohort model — what it actually depends on

Walk through the actual code path:

- `sync.php:288` calls `kepler_get_cohort_by_elm_course_id($elmCourseId)` first. If the ELM `COURSE_IDENTIFIER` matches a `cohorts` row, the record is routed to `process_cohort_enrollment()`.
- `process_cohort_enrollment()` (`sync.php:487`) creates a `cohort_enrollments` row, calls `send_cohort_welcome_email()` (`sync.php:657`), handles suspensions, and writes to the audit log.
- The `cohorts` table (`database.php:639`) carries the cohort instance attributes (`completion_mode`, `sessions_required`, `auto_complete`, `excused_counts`, `start_date`, `end_date`, `facilitator_name`, `facilitator_email`).
- `sessions`, `session_attendance`, `cohort_completions`, and `facilitators` are all child tables Kepler manages locally.
- `complete.php:128` (`process_cohort_completion`) handles cohort completion, including the hybrid-mode attendance check and the call to `post_completion_to_elm()`.

The critical property of this model: **the full cohort roster is built up at enrolment time, not at launch time.** That roster powers facilitator dashboards, session attendance, welcome emails, mid-program comms, and `auto_complete` for attendance-mode cohorts. None of that depends on the learner having launched any content — and most of it has to work *before* they ever do.

This is the property that no learner-launched standard (SCORM, HACP, xAPI, cmi5) can satisfy. They all require the learner to do something to trigger the data flow.

---

## 6. The full standards landscape

### What each standard covers

| Standard | What it does | Why it doesn't fit cohort LMS |
|---|---|---|
| **SCORM 1.2 / 2004** | Browser-mediated CMI runtime: launch one learner, track progress within one content package | No roster, no enrolment events, single-learner only, browser-bound |
| **AICC HACP** | Server-to-server version of SCORM CMI | Same scope as SCORM — completion of a single launch, no roster, no enrolment intake |
| **xAPI / Tin Can** | "Actor verb object" statements POSTed to an LRS | Statements only — describes *activity*, not *enrolment*. No standard for "give me the cohort roster." LRS is write-then-query, not an enrolment registry |
| **cmi5** | xAPI profile that adds launch + auth + state + completion semantics | Closest to a "modern HACP" — server-to-server, session-tokened. Still single-learner-per-launch. No roster fetch, no enrolment events, no cohort concept |
| **LTI 1.3 / Advantage** | Tool launch with deep linking, grade passback (AGS), and Names and Roles Provisioning Service (NRPS) | NRPS is the *only* mainstream standard that provides a roster — but LTI assumes the LMS is the system of record for the cohort and the external tool is subordinate. PeopleSoft ELM's LTI support is weak/inconsistent |
| **OneRoster (1EdTech)** | K-12-focused: schools, classes, students, teachers, enrolments | Built for K-12 SIS-to-LMS. Models cohort-equivalent ("classes") with rosters. Almost nobody implements it in corporate/government LMS land |
| **IMS Common Cartridge** | Content packaging | Content only — no enrolment, no cohort |
| **Ed-Fi** | K-12 data interoperability | Same as OneRoster — wrong industry |
| **SCIM 2.0** | User and group provisioning events | The closest "shape" for enrolment-event streams. Not an LMS standard, but the event model (group membership add/remove) maps well |

### The one that *almost* fits — LTI 1.3 + NRPS + AGS

If PeopleSoft ELM had solid LTI 1.3 + Names and Roles Provisioning Service support, you could:

- Have ELM act as the LTI Platform, Kepler as the Tool.
- On launch, get the launching learner's identity.
- Use NRPS to **pull the full membership roster** for the LTI context — this *is* the cohort roster.
- Use LTI Advantage Assignment and Grade Services (AGS) to push completion/score back.

That would cover roster pre-fetch, identity, and completion in one standardized stack. It's the closest the industry has to a "cohort-aware integration standard."

But:

1. PeopleSoft ELM's LTI support is patchy. Oracle bolted on basic LTI 1.1 launch years ago; full 1.3 + NRPS + AGS on PSFT ELM is not production-ready for downstream cohort platforms.
2. NRPS is pull, not push. You poll the roster; you don't get notified of suspensions in real time. Workable, but it's polling — same operational shape as our CData intake.
3. No notion of "session attendance" or "facilitator." LTI gives you membership; everything else (sessions, attendance, facilitator role assignments, completion modes) is still ours to design.

So even the closest standard only covers about half of what Kepler does, and the half it covers (roster pull + completion push) is exactly what CData is already doing for us.

### What's standardized vs. what isn't

**Standardized:**
- Single-learner content launch and progress (SCORM, HACP, cmi5)
- Activity statements to a learning record store (xAPI)
- Tool launch with identity and grade passback (LTI core + AGS)
- Roster fetch within an LTI context (LTI NRPS)
- K-12 enrolment data exchange (OneRoster)
- User/group provisioning events (SCIM, but not LMS-specific)

**Not standardized — and this is the Kepler feature set:**
- Asynchronous enrolment-event streams from an enterprise LMS to a downstream system *(our CData intake)*
- Suspension/unenrolment events delivered as they happen
- A "course is a template, this enrolment is an instance/cohort" two-level model
- Session-level attendance distinct from content completion
- Facilitator role assignment to a specific cohort instance
- Communication channels back to the cohort roster outside content launches
- Hybrid completion modes (attendance + content + manual override)

None of that has a standard wire because the standards bodies treat all of it as the LMS's internal concern, not an integration concern. They assumed the LMS that owns enrolment also owns the cohort experience — the world Moodle, Canvas, D2L Brightspace, Blackboard, and SuccessFactors LMS were built for. ELM-as-compliance-layer + downstream-platform-as-experience-layer is a less common architecture.

---

## 7. Why we ended up with CData (and why that's defensible)

The reason we built CData isn't that we missed a standard — it's that the integration we need has no standard wire. Every organization that does this builds something custom:

- Cornerstone-to-SuccessFactors integrations: custom SFTP/API
- Workday Learning to external content: custom OData
- Degreed/EdCast integrations to corporate LMS: custom APIs per platform
- "Experience platforms" sitting in front of SAP SuccessFactors: SCIM + custom completion APIs

CData is our version of that pattern. **It's not less robust because it's bespoke; it's bespoke because the requirement is bespoke.**

### Reframing the flakiness concerns

The two known issues are tractable on the ELM side:

1. **Profile-change noise.** Re-flow records when PeopleSoft profile fields change. We can filter these out — they're identifiable and don't affect enrolment state. *Status: ignorable, low risk.*
2. **Sub-second ordering.** Records lacking microsecond precision can arrive in the wrong sequence (e.g., `Suspend` before `Enrol`). Fix on the ELM side by adding a higher-precision timestamp or a monotonic sequence number to the CData view, then sort by that in `sync.php`. *Status: fixable, ELM-side.*

Neither of these warrants abandoning the architecture. Replacing CData with HACP would not solve them — HACP doesn't address enrolment events at all.

---

## 8. Recommendations

### 1. Keep the CData integration. Harden it.

The intake is doing real work that has no industry-standard equivalent. The fragile piece is the ELM-side custom code that publishes to CData — that's where to invest:

- Add monotonic sequence numbers to the CData view so `sync.php` can sort deterministically.
- Filter profile-change-only records on the ELM side (or in `sync.php` if easier) so they don't show up as enrolment events.
- Treat the CData enrolment feed as a versioned contract — document the schema, document the event types, write integration tests against a fixture of representative records.
- Add observability: per-record processing latency, error budget alerts, dead-letter queue for records that fail processing.

### 2. Optionally adopt xAPI/cmi5 for activity events.

Doesn't replace CData intake, but lets us record richer learner activity in a standard format we can later expose to BI, learning analytics, or other downstream tools. This is the LRS direction we've already discussed. Adds robustness on the *experience-data* side without disrupting the enrolment integration.

### 3. Don't migrate to HACP for completion.

It would replace a working CData POST with a session-scoped protocol that only covers the content-completion paths (~30% of our completion sources). Attendance auto-complete and facilitator completion would still need a separate path. Adding a second protocol without removing the first isn't a win.

### 4. Re-evaluate LTI 1.3 + NRPS in 2-3 years.

If PeopleSoft ELM's LTI Advantage support matures, NRPS could replace the CData intake polling cleanly. Worth tracking the Oracle roadmap. Until then, it's not a real option.

---

## Addendum — What would it take to create a standard for cohort-based downstream LMS?

If we wanted to fill the gap properly — i.e., produce a standard that systems like KeplerLMS could implement against systems like ELM — what would that take? Treating this as a thought experiment:

### What the standard would need to specify

1. **Cohort-instance vocabulary.** A model that distinguishes a *course template* from a *cohort instance* of that course, with identifiers for both, and a way to express the relationship. ELM, SuccessFactors, Cornerstone, and Workday Learning all conflate these in different ways — a standard would need a canonical mapping.

2. **Enrolment-event stream.** A push (webhook) or pull (polling-with-cursor) feed of enrolment, suspension, withdrawal, and reactivation events, with stable ordering guarantees and idempotency keys. This is what SCIM gives us for users and groups, but expressed in LMS vocabulary.

3. **Roster query.** A standardized "give me the membership of cohort X" call, with pagination, change-since semantics, and consistent identity fields (some stable cross-system ID — IDIR/GUID/email/employee-id are all candidates and none are universal).

4. **Completion submission.** A push API for completion records that supports multiple completion sources: learner self-cert, content-driven (SCORM/H5P/xAPI), facilitator-marked, attendance-derived, admin-override. Each with provenance fields so the receiving LMS can audit *how* the completion was determined.

5. **Session and attendance vocabulary.** Optional but valuable: a way to express that a cohort has structured sessions, that learners can attend or be marked absent/excused, and that completion can be derived from attendance. This is the most novel piece — no existing standard models it.

6. **Facilitator/instructor roles scoped to a cohort instance.** A standardized role assignment that says "person X has facilitator privileges over cohort Y" — distinct from system-wide LMS roles. LTI has a hint of this in NRPS roles, but it's not the full picture.

7. **Communication channel hooks.** A standardized way for the downstream system to know how to reach the roster (email addresses, opt-outs) and optionally for the upstream system to inject communications.

### Why it doesn't exist (and probably won't)

1. **Market size.** The number of organizations running this *specific* architecture (compliance LMS upstream, experience platform downstream, with cohort-based programs) is small relative to the broader LMS market. Standards bodies prioritize where the volume is — K-12 (OneRoster), higher-ed tool launches (LTI), and content packaging (SCORM/cmi5).

2. **Vendor incentives.** Enterprise LMS vendors (Oracle, SAP, Cornerstone, Workday) don't want their cohorts to be portable. A standard that lets a downstream system own the cohort experience cannibalizes the upstream LMS's roadmap. There's no commercial pressure on the vendors to build this.

3. **Standards-body composition.** 1EdTech (formerly IMS Global) is the most likely venue, but its membership is dominated by K-12 and higher-ed vendors. Corporate/government LMS interop sits in an awkward gap.

4. **Cmi5 already partially failed at this.** cmi5 was a real attempt to modernize SCORM with server-to-server semantics and richer data. Adoption has been slow because LMS vendors didn't widely implement it — and cmi5 is *easier* than what we'd need (it's still single-learner-per-launch). A more ambitious cohort-aware standard would face the same adoption problem multiplied.

### What it would actually take to push one through

If someone wanted to make it happen:

1. **Find a coalition.** Three to five organizations running similar architectures (Kepler-equivalents over compliance LMSes) willing to co-author. Government training shops are a plausible cohort — BC Public Service, similar provincial/federal training orgs in Canada, US government training, UK Civil Service Learning, Australia APSC, etc. They all have similar problems.

2. **Pick a standards body.** Likely 1EdTech, possibly as an LTI Advantage extension rather than a greenfield standard — extending NRPS with attendance and facilitator semantics is more achievable than starting from scratch. Alternative: an OData/SCIM profile, since enrolment-as-group-membership is a natural fit.

3. **Build a reference implementation.** Open-source, so other Kepler-equivalents can adopt before vendors get on board. Document it as a "best current practice" for a year before pushing for formal standardization.

4. **Get one major LMS vendor to pilot.** Without a major LMS vendor implementing the standard on their side, the whole exercise is downstream-only. Realistically this is the hardest step. Moodle, being open-source, is the most plausible first adopter.

5. **Publish a v0.1 in 6-12 months.** Don't wait for perfection. The closest precedent is xAPI, which iterated in public from 2012 onward and only crystallized into cmi5 by 2016.

### Realistic effort

For a v0.1 spec with a reference implementation: **~6-12 months of focused work for a 2-3 person team**, plus another 12-24 months of evangelism and adoption-building. Funding: hard to source — neither vendors nor end-customers have an obvious budget for "standards work." Probably needs a public-sector grant or an open-source foundation sponsorship.

### Whether it's worth doing

Honestly, probably not — for KeplerLMS specifically. The CData integration works. Standardizing the wire wouldn't reduce the work we're already doing on the cohort-experience side; it would just rename the wire. The biggest beneficiary of such a standard would be future Kepler-equivalents that don't yet exist, and that's a thin justification for the effort.

But if we ever wanted to *productize* KeplerLMS — sell it or open-source it as a generic downstream LMS that other organizations could deploy in front of their own enterprise LMS — then having a documented integration contract (whether formally standardized or just published as an open spec) becomes much more valuable. That's the scenario where this kind of work pays off, and it's worth keeping in the back of our minds as a possible future direction.

---

## Summary

- **No standard covers what KeplerLMS does** end-to-end. SCORM/HACP/cmi5 cover content completion only. xAPI covers activity recording only. LTI 1.3 + NRPS comes closest but ELM doesn't support it well, and even it doesn't model attendance, facilitators, or hybrid completion.
- **The CData integration is the right fit** for our requirements. It's bespoke because the requirement is bespoke. The flakiness we see is fixable on the ELM side and isn't a reason to switch.
- **HACP is not a more robust replacement.** It only covers content-completion launches, can't replace enrolment intake, and breaks attendance-only and facilitator-driven completion flows.
- **The path forward is to harden CData** (sequence numbers, profile-noise filtering, observability, contract testing) rather than chase a standard that doesn't exist for this model.
