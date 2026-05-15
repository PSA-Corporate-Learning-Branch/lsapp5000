# Pilot KeplerLMS: An Experiment, Not a Commitment

**A 30-minute briefing for Corporate Learning Branch leadership**
**Prepared: 2026-05-14**
**Decision asked: approve one pilot course on KeplerLMS for 60–90 days, in parallel with current systems.**

---

## How to read this document

This is a slide deck written in Markdown. Each `## Slide N — ...` heading is one slide. The bulleted lines beneath are what appears on screen. Each slide has a **"Speaking notes"** subsection below it — that is what the presenter says aloud. The audience does not see the speaking notes.

Format intent: ~10 slides for a 30-minute meeting (≈7 minutes of talk, 20+ minutes of discussion). Appendices A–G are reference material — pull from them if questions go deep, otherwise leave them as a leave-behind.

---

## Slide 1 — Title

**Pilot KeplerLMS: An Experiment, Not a Commitment**

One course. Sixty days. Reversible.

Allan Haggett · Corporate Learning Branch · 2026-05-14

### Speaking notes

> Thank you for the time. I want to be honest with the framing up front: this is not a pitch to replace Moodle, it is not a pitch to commit to a new platform, and it is not a pitch that asks anyone here to change what they are doing.
>
> What I am asking for is permission to run one course — one — through a system we already own, in parallel with our existing systems, for sixty days. Nobody loses access to anything. Moodle keeps running. ELM keeps running. The LearningHUB keeps running. We just learn something at the end of sixty days that we cannot learn any other way.
>
> I picked thirty minutes because I want most of it to be discussion. The slides are a guided tour through a decision, not a sales pitch. If you stop me at any slide and we never get to slide ten, that is a successful meeting.
>
> The one thing I want everyone to take away, regardless of what you decide today: *we already have all the pieces.* This is not "buy a thing" or "wait for a procurement." This is "use what we built, on the server we already run, for one course, and see what we learn." The decision today is whether to learn that thing, or to keep deferring.

---

## Slide 2 — Where we actually are today

- **Three systems doing the work of one.** LSApp manages the catalogue, Moodle delivers courses, WordPress publishes the public HUB. Each has its own database, its own auth, its own failure mode.
- **One server, no guardrails.** Kepler.dmz: ~300 courses, 48 GB of content, 260,000+ files accumulated since 2012. Flash from 2014 still sits on disk. No inventory until LSApp built one.
- **No source of truth for content.** Instructional designers can edit production directly. Git and Moodle drift. We find out something is broken when a learner reports it.
- **A small team holding it together by memory.** If the people who know how this works leave, the knowledge leaves with them.

### Speaking notes

> This slide is not new information for anyone in this room. It is what the development-challenges document and the story document say plainly, in our own words. I am putting it on screen so that the rest of the conversation has a shared starting point.
>
> The line that matters most is "no source of truth for content." Today, when an instructional designer fixes a typo in a course, there is no enforced record that it happened. Git might have one version. Moodle production has another. Someone's local drive might have a third. If we are asked tomorrow "show me what changed in this course in the last six months and who approved it," the honest answer is "we cannot." That is not a people problem — those people are doing extraordinary work. It is a system design problem.
>
> The other line that matters: "260,000 files." That number is not an estimate. That is what the content inventory in LSApp counted when we pointed it at the /Learning folder. Roughly half of that content has not been accessed since 2022. Some of it is Flash, which has not run in any modern browser since end of 2020. We are paying — in storage, in backup time, in confusion, in audit risk — to keep all of it.
>
> Pause here. Look around the room. If anyone wants to push back on the framing of "where we are," let them. The rest of the deck depends on us agreeing this is roughly accurate.

---

## Slide 3 — Why this is urgent now: PSA restructuring

- The Public Service Agency restructuring is going to land courses on us from other ministries — likely **dozens**, in Articulate Rise/Storyline format, on a timeline we do not control.
- Today, the answer to "where do we put a new course?" is *"wherever the person who set it up first remembers how."*
- Every new course that lands without a rule becomes another file on the pile, another orphan, another future cleanup.
- **The cost of indecision is not zero. It compounds weekly.**

### Speaking notes

> This is the only slide in the deck where I am going to use the word "urgent," and I want to use it carefully. I am not trying to alarm anyone. Leadership is dealing with enormous amounts of change outside this room, and nobody needs another fire to put out.
>
> But the structural reality is this: PSA restructuring is going to result in courses moving to us. We do not know exactly how many, we do not know exactly when, and we do not know exactly which ministries. What we do know is that it is coming, and that the volume is non-trivial — the working group has been told to expect dozens.
>
> Right now, today, if a ministry handed us a SCORM package on Monday, the honest answer to "where does it go?" is whichever path of least resistance the receiving person picks. There is no written rule. There is no consistent process. And every course that lands without a rule adds to the pile we will eventually have to sort through.
>
> The cost of not deciding is not zero. It looks like zero in any given week. It compounds. Six months from now, the question "what do we have, where is it, and who owns it?" gets harder, not easier. The pilot I am asking you to approve today is, among other things, the cheapest way to build the rule before the volume hits.
>
> I am not asking us to solve the restructuring problem in this meeting. I am asking us to not make it worse by deferring on a decision we can make today for the cost of one pilot course.

---

## Slide 4 — What the pilot serves: OKRI alignment

| Objective | What the pilot directly touches |
|---|---|
| **O1** — Learning technology meets needs | Demonstrates a real, working alternative path. Provides evidence for the LMS transition business case (KR1). |
| **O2** — Right learning, right people, right time | Tests one course end-to-end with the standardised delivery model the curriculum maps work toward (KR1). |
| **O3** — People leaders supported to lead | Cohort model is native — facilitator-led delivery without the Moodle Face-to-Face workarounds (KR3). |
| **O4** — Grow leaders in the branch | The pilot itself is a leadership development opportunity for whoever owns it. |

This pilot is not extra work alongside the OKRIs. **It is one of the most direct ways to advance them.**

### Speaking notes

> I want to be very explicit here because I know that "would you like to try a new system" sounds like a side quest. It is not.
>
> Every single objective on our OKRI sheet is, in one way or another, gated on knowing what we have, where it lives, who owns it, and how it gets to learners. That is true for O1 (technology readiness), it is true for O2 (right learning right people), and it is true for O3 (supporting people leaders).
>
> The pilot directly advances each of those. O1: the business case for a new LMS — whatever LMS we eventually move to — needs evidence about what our actual delivery patterns look like. The pilot generates that evidence in production. O2: the right-learning-right-people work requires a standardised course model so that learners and managers experience consistency. The pilot is the first time we deliver a course inside a standardised model end-to-end. O3: people leader support depends on facilitated cohort delivery, which is currently held together with the Moodle Face-to-Face plugin and a lot of manual coordination. Kepler does this natively.
>
> If anyone asks "is this distracting from the OKRIs?" — the answer is "the pilot is one of the most direct ways to advance them." That framing is in the okri-alignment document already, but I want it said out loud.

---

## Slide 5 — What we already have (the lucky bit)

- **LSApp 5000** — running in production now. Course catalogue, change requests, audit log, content inventory, GitHub integration, ELM sync, email queue, OKRI-mapped.
- **KeplerLMS** — built, near production-ready. ELM enrollment sync, completion posting, SCORM 1.2, H5P, cohort/attendance, three documented course models, GitHub-based content.
- **Content inventory** — already cataloguing the 260,000 files, already flagging dead Flash content, soft-delete pipeline in place.
- **Same server. Same auth. Same team. Same stack.** No procurement. No new licence. No new vendor. No new server.

This pilot does not ask leadership to buy anything new. **It asks leadership to use what is already paid for.**

### Speaking notes

> This is the slide that I most want to land. The unusual thing about our situation is that all the pieces a normal organisation would have to buy, integrate, and learn — we already have. We built them. They are running. They are documented. They are on the same server. They use the same login.
>
> LSApp 5000 is not theoretical. It is the application that this branch's people log into every day for the catalogue, for change requests, for the audit trail. It is OKRI-mapped, and the mapping document is already written.
>
> KeplerLMS is the second app, sitting next to LSApp on the same server. It does the part LSApp deliberately does not do: it talks to learners. It receives an enrollment from ELM, it gates the course content behind the right authenticated person, it records that they completed, and it posts that completion back to ELM. End-to-end. The CI/CD pipeline includes automated accessibility checks, security scans, and a 770-test suite.
>
> Neither of those exists because somebody wrote a procurement. They exist because somebody — and I will be transparent that the "somebody" is largely me — wrote them to solve specific problems that have been documented in our development-challenges work for over a year.
>
> The argument I am making is: we have an unusual opportunity, which is that the experiment costs us nearly nothing because we already paid for the parts. Whatever the eventual destination is for our LMS strategy, learning what these tools do under one real course is a small, contained, reversible step. It does not commit us to anything beyond that learning.

---

## Slide 6 — The ask

- **One pilot course** delivered through KeplerLMS.
- **60–90 days.** Real learners, real enrollment from ELM, real completion posted back.
- **Parallel** to Moodle. Nothing in Moodle changes. Nothing in ELM changes. Nothing in the HUB changes.
- **Reversible.** If it does not work, we stop. The learners' completion record is in ELM, where it would have been anyway.
- **Defined stop conditions** so we don't argue at day 60 about whether to continue.

**That is the entire ask.** Everything else in this deck is context for that one decision.

### Speaking notes

> If you only remember one slide, this is it. The ask is one course, sixty to ninety days, in parallel, reversible.
>
> "In parallel" matters. Nobody loses access to anything they have today. Moodle keeps running. ELM is still the system of record. The completion still posts to ELM transcripts the same way it would if the course were on Moodle. From a learner's transcript perspective, it is indistinguishable from any other course.
>
> "Reversible" matters. If at day 30 we say "this is not working," we stop. The cost is the time of one pilot course owner over thirty days. The completion records have flowed to ELM where they would have anyway. We have lost nothing, and we have learned what does not work — which is also valuable.
>
> "Defined stop conditions up front" is a discipline that I think matters a lot for this kind of experiment. I do not want us to be sitting here on day 60 arguing about whether it worked. I want the criteria written down on day 0, agreed by everyone in this room, and assessed against the actual outcome.
>
> I'll cover the stop conditions on slide 7. But the headline is: this is genuinely small. It is genuinely reversible. It is genuinely not a commitment to anything beyond itself. If we say no today, we have lost the option to learn something. If we say yes and it fails, we have learned something. The asymmetry favours saying yes.

---

## Slide 7 — How we pick the pilot course (criteria, not a course)

A pilot course should be:

1. **Low stakes** — not mandatory training, not compliance-driven, not on a board's quarterly dashboard.
2. **New or about-to-be-revised** — so we are not asking anyone to migrate working content for the sake of the experiment.
3. **Single-owner** — one steward, willing, available, supported. Not a committee.
4. **Modest enrolment** — tens, not thousands, per term. Enough to be real, small enough to fix mistakes by hand.
5. **No compliance reporting dependency** — completion lands in ELM the same way, but no audit body is going to ask us mid-pilot for a custom report.
6. **A willing facilitator (for cohort-model pilots)** — somebody who will tell us honestly what does and does not work.

**Concrete next step:** leadership names two candidate courses meeting these criteria within one week of this meeting. The pilot owner picks one.

### Stop conditions (agreed on day 0)

- Enrollment fails to flow from ELM to KeplerLMS for any learner.
- Completion fails to post back to ELM for any learner who completes.
- Any FIPPA / privacy / accessibility flag that cannot be resolved within two business days.
- The pilot course owner asks to stop.

### Speaking notes

> I deliberately did not bring a named course to this meeting. I considered it, and I think it would have been the wrong move, for two reasons. First, the right pilot course is the one whose owner is bought in — picking the course before identifying the willing owner is backwards. Second, this group knows the courses better than I do, and there is more credibility in leadership picking the candidate than in me declaring it.
>
> The criteria on the slide are deliberately conservative. "Low stakes, low enrolment, single owner, willing facilitator." This is not the slide where I argue for an ambitious pilot. The cheapest way to fail this experiment is to pick a high-stakes mandatory training course with three thousand learners and a compliance deadline. We are not trying to prove KeplerLMS is the future today. We are trying to prove that one course can move end-to-end through it without breaking, and learn what we did not anticipate.
>
> The stop conditions matter because they protect the experiment from us. Without them, sixty days from now we will be in a room arguing about feelings rather than outcomes. With them, the criteria do the arguing for us. Notice that "the pilot course owner asks to stop" is one of the conditions. The person closest to the work has a veto. That is deliberate.
>
> The concrete next step is the actionable thing: within a week of today, two candidate courses come back from this group, the pilot owner picks one, and we begin. If we cannot find two candidates that meet the criteria, that is itself an important finding and we re-scope.

---

## Slide 8 — The risk matrix

The most common objection to a pilot is "isn't this risky?" The honest answer is that *the riskiest thing on the table is doing nothing.*

|  | **Path A: Do nothing** | **Path B: Manual cleanup, no platform change** | **Path C: Run the pilot** |
|---|---|---|---|
| **Content sprawl** | Worsens weekly. PSA restructuring adds to the pile. | Improves slowly *if* someone has capacity to do it, *if* we know what's where. We mostly don't. | Same cleanup happens via the inventory we already built. Pilot proves the route. |
| **Source-of-truth ambiguity** | Persists. Compounding audit risk. | Untouched — manual cleanup doesn't change where editing happens. | Pilot enforces Git-as-source-of-truth for one course. Builds the muscle. |
| **Moodle infrastructure burden** | 5-container HA stack + 9 CI workflows + Moodle 3.x security exposure stays the same. | Same. | Same during pilot. Optionality on sunset opens later, not committed. |
| **PSA influx readiness** | Each new course lands ad-hoc. Wider drift. | Marginal — cleanup doesn't establish a default route. | A documented default route exists. Even one course through it is a precedent. |
| **Cost of failure** | Compounds invisibly. We pay later, in worse conditions, with less optionality. | Sunk staff time with no platform-level outcome. | One pilot owner's time over 60 days. ELM transcripts unchanged. |
| **Cost of success** | — (no success state defined) | Cleaner files. No structural change. | Evidence for whatever LMS strategy comes next. A working second path. A pilot owner who knows how to do this again. |
| **Reversibility** | High but worsening — we still get to choose later, with less time and a bigger pile. | High. | High. Stop conditions defined. |
| **Optionality preserved** | Decreases weekly. | Preserved. | Preserved *plus* one new option (Kepler-as-default) becomes evidenced. |

**Doing nothing is not "safe." It is the option that quietly removes the most options from us.**

### Speaking notes

> This is the slide I wrestled with the most when preparing. I do not want to come across as alarmist. Leadership is dealing with so much change already. The temptation to say "no thanks, not this quarter" is completely understandable.
>
> But I would do this group a disservice if I did not put the matrix on screen. Path A — doing nothing — is not the safe option. It is the option that quietly removes the most options from us. Every week we defer, the pile gets bigger, the institutional memory gets older, and the PSA restructuring inches closer with no rule in place for the inbound courses.
>
> Path B — manual cleanup without a platform change — is what we would default to if we did not have the pilot option available. And I want to be honest: manual cleanup is useful work. It is not nothing. It does not, however, address any of the *structural* problems. The same instructional designer is editing the same production course the same way at the end of manual cleanup as at the beginning. Source-of-truth ambiguity does not improve because we deleted some Flash files.
>
> Path C — the pilot — is the only option on the matrix that touches every row without committing us to anything beyond sixty days.
>
> If somebody in the room genuinely believes Path A or Path B is the right answer, I want to hear that. The matrix is on screen so the conversation can happen against shared evidence rather than vibes. But I want to be clear that "wait" is its own decision with its own cost, and it is on the page.

---

## Slide 9 — Three scenarios at +12 months

### Scenario 1 — Doesn't go well (≈25% likelihood)

The pilot exposes a problem we did not anticipate. Maybe the CData enrollment bridge is too slow for the course's deadline pattern. Maybe a learner-facing UI issue we cannot fix in the timeline. We hit a stop condition and end the pilot.

**At +12 months:**
- Moodle still runs. WordPress still runs. ELM still the system of record.
- We have **documented evidence** of where Kepler's current limits actually are — not opinions, evidence.
- The eventual LMS business case is **better informed**.
- The pilot owner has hands-on experience with what a Git-based content workflow looks like — they can apply that anywhere.
- Sunk cost: ≈30–60 hours of one pilot owner. Reversal: complete.

**Net:** still a win. We bought information that nobody else can sell us.

### Scenario 2 — Goes moderately well (≈55% likelihood)

The pilot course delivers successfully. Enrolments flow, completions post, the facilitator is satisfied. We discover some workflow gaps that need addressing before a second course but nothing structural.

**At +12 months:**
- 3–5 additional courses are running on KeplerLMS, including (likely) one of the PSA restructuring inbound courses.
- A written eLearning hosting policy exists, applied consistently — Kepler-default for new content-first courses, ELM-native SCORM as the documented exception for the cases that warrant it (per the 2026-05-07 hosting strategy paper).
- Moodle is unchanged but its sunset becomes a *real* conversation with concrete numbers rather than a hypothetical.
- The merge work (Phases 1–3 of the keplerlms-merge-evaluation plan) is sequenced and partly underway.
- Content inventory cleanup has progressed from "we know what we have" to "we have cleaned up the dead categories."

**Net:** the branch has materially advanced on O1, O2, and O3 with no platform commitment beyond what the evidence supports.

### Scenario 3 — Goes hugely well (≈20% likelihood)

The pilot is unambiguously successful. The pilot owner becomes a champion. The PSA restructuring courses route through Kepler by default. We discover the cohort model is exactly what the people-leader learning programme needed.

**At +12 months:**
- 10–15 courses running on KeplerLMS, including the inbound PSA courses.
- LSApp and KeplerLMS merged into the single unified application (Phases 1–3 of the merge plan).
- Static LearningHUB generation prototyped — credible path to retiring the WordPress plugin maintenance.
- Moodle sunset plan is on the table for fiscal-year discussion. Not committed, but *evidenced* enough to discuss seriously.
- Migration to OpenShift, or whatever the eventual platform is, becomes a "move one application" conversation rather than "move three applications and a web of integrations."
- The branch has a defensible answer to "show me your learning technology roadmap" for the first time in years.

**Net:** we have done in twelve months what waiting-for-a-new-LMS-procurement would not deliver in three years.

### Speaking notes

> I want to walk through these three scenarios because I think the asymmetry is the most important thing on this slide.
>
> Scenario 1 — "doesn't go well." The thing I most want to land is that *this scenario is still a win*. We pay sixty hours of someone's time, we hit a stop condition, we end the pilot. What we get back is documented evidence of where the limits are. Right now we are debating Kepler's limits in the abstract — we have a balanced paper from May 7th that lays out the arguments fairly, but it cannot answer "what happens when a real course goes through it" because no real course has gone through it. The pilot answers that question regardless of the outcome.
>
> Scenario 2 — "moderately well" — is the realistic expected case. Three to five additional courses, the hosting policy from the May 7 paper gets adopted and applied, content inventory cleanup progresses, and Moodle sunset becomes a real conversation rather than a hypothetical. Notice that even in this scenario, we have not committed to sunsetting Moodle. We have just earned the right to talk about it credibly.
>
> Scenario 3 — "hugely successful" — I want to be careful not to oversell. The probability I have assigned is 20%, deliberately on the conservative side. But the slide describes what that looks like: ten to fifteen courses, the PSA influx absorbed cleanly, LSApp and KeplerLMS merged, the WordPress retirement on the table. *None of that is committed by today's decision.* All of it is enabled by today's decision.
>
> The asymmetry is the headline. The downside of saying yes is bounded — at most we lose sixty hours of one person's time. The downside of saying no is unbounded, because we lose the optionality that the pilot would have created.

---

## Slide 10 — Steel-manning the arguments against

Honest objections from a hostile reader, and how I'd answer them:

| Objection | Honest response |
|---|---|
| **"This is a single-developer dependency."** | True, today. The KeplerLMS codebase is documented, tested (770+ tests), accessibility-checked, and security-scanned in CI. But the bus factor is real. Mitigation: the pilot itself is the test of whether the documentation supports a second person. If it fails that test, that is a stop condition. |
| **"What about PIA / STRA / FOIPPA?"** | Drafts exist in `keplerlms/docs/privacy-impact-assessment.md` and `security-threat-risk-assessment.md`. The pilot is constrained to a low-stakes course with no special-category data. A formal PIA review would be needed before any compliance or sensitive-data course. We do not skip this step. |
| **"What about accessibility?"** | Lighthouse audits run in CI at 90% threshold. SCORM/H5P content accessibility remains the content author's responsibility (same as today on Moodle). Manual QA is still required — no platform fixes that. |
| **"Why not just put SCORM on ELM and be done?"** | A fair question, addressed in the May 7 hosting strategy paper. For some courses, ELM-native SCORM *is* the better answer — that is documented as the exception path. For most content, hosting on Kepler preserves version control, communications, cohort delivery, and the deferred-but-designed LRS option. ELM forecloses the option permanently; Kepler preserves it. |
| **"Aren't we already busy enough finishing LSApp 5000?"** | LSApp 5000 is in production and stable. The merge work (Phase 1–3) is on a stable plateau and not blocking anything else. The pilot does *not* depend on the merge being done — KeplerLMS works standalone today. |
| **"Aren't you the person who built KeplerLMS? Isn't this self-serving?"** | Yes. Disclosed in the May 7 hosting strategy paper. Mitigation: the pilot has externally-verifiable success criteria, an externally-named pilot owner, and stop conditions agreed before day 0. The author of the tool does not get to grade his own homework. |
| **"What about CData reliability?"** | A real dependency. Same dependency Moodle already has — the enrollment bridge is the same plumbing. If CData goes down, Kepler can't enrol learners, Moodle can't either. The pilot does not *increase* CData dependency, it just uses the bridge the same way Moodle does. |
| **"What if we should be moving to a commercial enterprise LMS instead?"** | That conversation belongs in the O1 LMS business case, which is a separate work item. The pilot informs that business case rather than competing with it. Whatever the eventual destination is, learning what our actual delivery patterns look like in a real Git-based, content-first workflow will improve the requirements for the procurement. |
| **"Change fatigue is real — this is more change."** | The pilot involves *one course owner and one course's learners.* It is the smallest unit of change that produces real evidence. The branch-wide change cost is near-zero. |
| **"What about the existing Moodle deployment and the work that's gone into it?"** | The moodle-nginx OpenShift deployment (5 containers, 9 CI workflows, Moodle 3.x) is real sunk effort. Acknowledging that effort does not change the analysis — the question is forward-looking. The pilot does not retire any of it. Whether to retire it is a separate, later decision informed by the pilot's results. |

### Speaking notes

> I want to spend more time on this slide than on any other. The job of leadership in this conversation is to push hard on the proposal, and I want to make it easy by pre-loading the strongest objections I could think of.
>
> I'll briefly hit the ones I expect to come up most. **Single-developer dependency** is real, and it is the one I worry about most personally. The mitigation is that the documentation has to support a second person, and the pilot is the test of that. If we cannot transfer knowledge during the pilot, we should stop.
>
> **PIA, STRA, FOIPPA** — drafts exist, and they get formalised before any course that actually needs that level of review. The pilot is deliberately constrained to a low-stakes course so we are not running ahead of those reviews.
>
> **"Why not SCORM-on-ELM"** is the strongest technical objection and it is addressed at length in the May 7 hosting strategy paper. The short version is: for some courses, yes, ELM is the right answer. For most, hosting on Kepler preserves options that ELM forecloses. Both options should be in the policy.
>
> **"Aren't you self-interested"** — yes, I am. I built KeplerLMS. I have a bias. The way to handle that bias is to put the success criteria in writing, have someone other than me grade them, and stop if we hit a stop condition. I am not asking anyone to take my word on the outcome.
>
> **Change fatigue** is the most empathetic objection and the one I want to take most seriously. The branch is dealing with a lot. The reason the pilot is one course, sixty days, parallel, reversible, is precisely to keep change fatigue close to zero. If the proposal involved retraining the branch on day one, I would not be standing here making it.
>
> Pause here. Invite the group to put any other objection on the table. The point of this slide is that the meeting is not a sales pitch — it is a stress test. Let the stress test happen.

---

## Slide 11 — The decision

**Approve:** one pilot course on KeplerLMS, 60–90 days, parallel to existing systems, with the criteria and stop conditions on slide 7.

**Within one week of this meeting:**
- Leadership names 2 candidate pilot courses.
- Pilot owner identified by the candidate's steward.
- Stop conditions and success criteria countersigned by [pilot owner], [presenter], and [leadership delegate].

**At day 60:**
- Live status review. Continue, expand, or stop.

**At day 90:**
- Written report against success criteria. Either:
  - Recommend Phase 1 of the merge plan begins (see Appendix D), or
  - Recommend the pilot ends and we apply the lessons elsewhere.

**Cost to approve today: $0. Cost to approve in six months: every week of compounding indecision.**

### Speaking notes

> The decision in front of the room is small. The framing is: do we authorise one pilot course on KeplerLMS, in parallel, with the stop conditions on slide 7, for sixty to ninety days?
>
> If yes — within a week, leadership names two candidates, a pilot owner is identified, the criteria are signed, and we begin. At day 60 we look at it together. At day 90 there is a written report.
>
> If no — that is also a clean outcome, and I will respect it. I would ask, if the answer is no, that we agree on a specific date or trigger when we revisit. Otherwise this decision just slides off the table, and the cost of indecision continues to compound.
>
> If the answer is "not today, come back with more" — please tell me concretely what "more" looks like. I would rather leave with a clear next step than a vague "let me think about it."
>
> The last line on the slide is the one I want everyone to leave with. *Cost to approve today: zero dollars.* This is not a procurement. This is not a licence. This is not a new server. This is permission to use what we already own, for one course, with explicit stop conditions. The cost of approving in six months is every week of compounding indecision between now and then.
>
> Thank you. I'll take any question, in any order, for as long as you'd like.

---

# Appendix A — Detailed steel-man and rebuttals

This appendix expands on slide 10. Each objection is given a full paragraph, organised by category.

## A.1 People and capacity objections

### "This is a single-developer dependency. What happens if you leave?"

This is a legitimate and important objection — arguably the most important non-technical risk in the proposal. The pilot does not remove the risk; it *exposes* it. The documentation in the KeplerLMS repository (architecture.md, dev-guide.md, admin-guide.md, course-integration.md, scorm-integration.md, h5p-integration.md, email-system.md, troubleshooting.md, plus a CLAUDE.md for AI-assisted onboarding) is intended to be sufficient for a successor. The CI pipeline runs PHPUnit across PHP 8.0–8.3, PHPStan level 5, PSR-12 style, Semgrep OWASP top-10, Composer audit, Lighthouse accessibility. The test suite is 770+ tests and grows with each feature.

But "documentation is sufficient" is a claim that has to be tested. The pilot is the test. If during the pilot the pilot owner cannot operate the relevant Kepler workflows from the documentation, that finding is more valuable than any number of hours spent improving the documentation in the abstract. If the documentation is genuinely inadequate, we will find out, and the next decision will be informed by it.

### "Doesn't this distract the team from finishing LSApp 5000?"

LSApp 5000 is functionally complete. It is in production. It is taking feedback from regular users. The remaining roadmap is incremental — the unified scheduler is built, the leave calendar is built, the daily digest is built, the documentation hub is built, the content inventory is built. The KeplerLMS merge work is documented as on a "stable plateau" — preparation complete, Phase 1–3 not started — and has been in that state for over a month with no negative effects on LSApp's day-to-day operation.

The pilot does not require Phase 1–3 to be done first. The standalone KeplerLMS install works today; it has a tested deployment. The pilot can run on the standalone install while the merge work proceeds at whatever pace the team can sustain.

### "Change fatigue is real. The branch is exhausted."

This is real and it is the objection that deserves the most empathy. The deliberate design of this pilot is to minimise change-fatigue cost. One course owner. One course's learners. Parallel to everything else. Reversible. Sixty days. The branch-wide change cost approaches zero. There is no retraining. There is no migration. There is no rip-and-replace. The pilot is the smallest possible unit of change that produces real evidence.

If, after sixty days, the evidence supports a larger move, *that* conversation is a separate change-management conversation with its own change-fatigue calculus. The pilot does not pre-commit anyone to it.

## A.2 Compliance and governance objections

### "What about Privacy Impact Assessment (PIA)?"

A draft PIA exists at `keplerlms/docs/privacy-impact-assessment.md`. It is marked DRAFT. For the pilot to proceed, the PIA needs to be (1) reviewed against the specific pilot course's data flows, (2) updated to reflect what the pilot actually does, and (3) signed off appropriately. This is a *prerequisite* to the pilot starting, not an output of it. It is on the critical path before day 0.

The pilot's deliberately conservative criteria (low-stakes, no compliance dependency, modest enrolment) keep the PIA review scope tractable. A high-stakes course with special-category data would require substantially more PIA effort, which is one reason the criteria exclude such courses.

### "What about Security Threat Risk Assessment (STRA)?"

Similarly: a draft STRA exists. It needs to be finalised against the pilot's specific architecture. The Kepler.dmz server is already in operation; the security posture is not changing as a result of the pilot — KeplerLMS already runs on the same server, alongside Moodle and LSApp, with the same auth boundary. The STRA review confirms this rather than discovering it.

### "What about FOIPPA?"

The information in Kepler comes from ELM via CData, the same path Moodle uses. The same FOIPPA rules apply to the same data, in the same residency. The pilot does not move data outside Canada, does not introduce new third-party data processors, and does not change the data classification of any record. The FOIPPA posture during the pilot is materially identical to the FOIPPA posture today.

### "What about accessibility?"

Two layers. **Platform accessibility:** KeplerLMS itself runs Lighthouse audits in CI at 90% threshold across pages. The page chrome, the form controls, the gating UI — these are tested. **Content accessibility:** SCORM and H5P content accessibility remains the responsibility of the content author. That is identical to the responsibility model on Moodle today. No platform change can shoulder content accessibility for the content author.

The pilot is an opportunity to make accessibility a documented part of the course-onboarding workflow rather than a hope-and-pray afterthought. That alone may justify the pilot.

### "What about the audit log?"

LSApp has a comprehensive audit log with automatic SQLite triggers on all business tables. KeplerLMS has its own audit logging (`includes/audit.php`, 477 lines). The two are functionally similar. The merge plan consolidates them. During the pilot, audit logging is in place on both systems. No audit visibility is lost.

## A.3 Architecture and technology objections

### "Why not put SCORM directly on ELM?"

The May 7 hosting strategy paper addresses this at length. The short version:

- For *some* courses (vendor-supplied SCORM packages with no version-control workflow, very low volume, real-time enrollment requirements, content owners outside the learning team), ELM-native SCORM is the better answer. This is documented as the "exception path" in the proposed policy.
- For *most* courses, hosting on Kepler preserves capabilities that ELM structurally cannot provide: version control, communications layer, cohort delivery, cross-course dashboard visibility, and the deferred-but-designed Learning Record Store option.
- ELM forecloses the LRS option permanently — the storage layer doesn't exist and Oracle is not adding one.

A defensible policy uses both, with explicit criteria for each. The pilot is consistent with this policy because it exercises the "default" path (Kepler) for a course that meets the default criteria.

### "What about CData reliability?"

CData is the enrollment bridge between PeopleSoft ELM and our learning platforms. Moodle depends on it today. The 5+ minute enrollment-to-launch latency is real. KeplerLMS uses the same bridge.

The pilot does not increase CData dependency. It uses the same plumbing Moodle uses. If CData has a bad week during the pilot, it will affect Moodle the same way it affects Kepler.

What the pilot *does* do is generate concrete data on whether the CData latency is acceptable for the specific course's enrollment patterns. The May 7 paper hypothesises about this; the pilot tests it.

### "Aren't we re-inventing the wheel? There are commercial LMS products."

There are. Many of them are excellent. Some of them might be what we eventually buy. The business case for that procurement is on the O1 OKRI sheet (O1KR1I1).

The pilot is not a substitute for that business case. The pilot *informs* that business case by generating real evidence about our actual delivery patterns. Whatever procurement we eventually run will need to specify the requirements — and our current ability to specify those requirements is limited by the fact that we have never delivered a course end-to-end through a Git-based content-first workflow. The pilot fixes that. The procurement, when it happens, will be better-specified because of it.

### "SQLite is a toy database — we can't run an LMS on it."

SQLite is in use by ~1B devices, is the database in every iPhone and Android device, is used in production by Bloomberg, Mozilla, Adobe, Airbus, the Library of Congress, and many others. It is more rigorously tested than most databases. The argument against it is usually about concurrent writes — and the LSApp + KeplerLMS workload (peak ~2,000 concurrent users on a single VM that has ~8x headroom, per the vm-hosting assessment) is *trivial* for SQLite. The PostgreSQL migration assessment in the repo concluded that staying on SQLite is the right choice for our scale.

This objection is most often a category mistake: SQLite-as-application-format gets confused with SQLite-as-server-database. The application-format use case requires concurrent writes from many clients. The server-database use case requires concurrent writes from one application server. The latter is what we run, and it is well within SQLite's design envelope.

### "What about disaster recovery?"

The vm-hosting-vs-openshift-2026-04-12 assessment recommends a cold-standby VM with automated SQLite backups, achieving < 2 hour RTO at approximately one week of effort. This is in flight regardless of the pilot decision.

The DR posture for the pilot is the DR posture for the existing Kepler.dmz server: copy a SQLite file, copy a content folder, restart the application. There is no clustered database to repair, no orchestration to recover, no manifests to re-apply.

## A.4 The author-bias objection

### "You built KeplerLMS. You have an obvious bias toward this outcome."

True. Disclosed in the May 7 hosting strategy paper and again here. The author has a real bias and is not asking anyone to take his word on the outcome.

Mitigations:

- The success criteria are written and countersigned before day 0.
- The pilot owner is named externally (i.e., not the author).
- The day-60 review and the day-90 report are evaluated by the leadership delegate, not by the author.
- Stop conditions are agreed before day 0 and any of them can end the pilot.
- The May 7 paper deliberately states the SCORM-on-ELM case in its strongest form before critiquing it; this deck makes the same effort for the broader "don't do the pilot" case in slides 8 and 10 and this appendix.

If at any point during the pilot the author appears to be grading his own homework, that is itself a stop condition and the leadership delegate has authority to invoke it.

---

# Appendix B — The 12-month scenarios in more detail

## B.1 Scenario 1 — Doesn't go well

**Probability:** ~25%
**Defining event:** A stop condition is invoked between day 0 and day 90.

**Possible causes:**
- CData bridge latency proves unworkable for the pilot course's enrollment pattern.
- An accessibility issue surfaces in the course content that cannot be resolved within the timeline.
- A PIA or STRA finding requires more remediation than the pilot timeline supports.
- The pilot owner withdraws.
- A workflow gap emerges that we cannot close fast enough.

**Outcome at +12 months:**
- Moodle, ELM, WordPress, LSApp all running as today.
- A written post-mortem documents the specific cause.
- The post-mortem becomes input to the O1KR1I1 LMS business case.
- The pilot owner has hands-on experience with Git-based content workflow.
- Sunk cost: 30–60 hours of pilot-owner time, plus deck-and-meeting time.

**Value preserved:**
- The evidence is irreplaceable. The hostile reader's objection to scenarios 2 and 3 is "you don't know what you don't know." Scenario 1 *resolves* that objection in the most expensive way possible — but it resolves it.
- The branch can speak with concrete examples in any LMS procurement that follows.
- The pilot owner becomes a credible internal voice on what content-first delivery does and does not require.

**Net assessment:** still net-positive. The cost is bounded; the information is durable.

## B.2 Scenario 2 — Moderately well

**Probability:** ~55%
**Defining event:** Pilot completes successfully. No stop conditions invoked. Workflow gaps identified but not blocking.

**Course count at +12 months:** 3–5 on KeplerLMS, including likely one PSA-restructuring inbound course.

**Operational state:**
- Written eLearning hosting policy adopted (per May 7 paper): Kepler default for new content-first courses, ELM-native SCORM as documented exception for the named cases.
- Phase 1 of the merge plan underway (enrollment_service.php, elm-enrollment-sync.php, completion handler) — partially complete depending on team capacity.
- Phase 2 (SCORM API endpoint, course gate) in queue.
- Content inventory cleanup has progressed: dead Flash content soft-deleted; trash pipeline applied; storage footprint reduced; orphan files identified.
- Moodle unchanged. Sunset still hypothetical.

**Strategic state:**
- O1KR1I1 (LMS business case) is materially better informed.
- O2KR1 (evidence-based decisions) has a working evidence pipeline.
- O3KR3 (people leader cohort experiences) has a tested cohort delivery option.
- The branch has a defensible, written, applied policy for "where does this course go?" — *the actual deliverable the May 7 paper argued for.*

**Net assessment:** the expected case. Material progress on three OKRIs. No commitment beyond what the evidence supports. A cleaner, more governable surface.

## B.3 Scenario 3 — Hugely successful

**Probability:** ~20%
**Defining event:** Pilot completes successfully *and* the pilot owner becomes an internal champion *and* a PSA-restructuring inbound course routes naturally through Kepler.

**Course count at +12 months:** 10–15 on KeplerLMS, including PSA inbound courses.

**Operational state:**
- LSApp and KeplerLMS merged (Phases 1–3 complete). Single PHP app, single SQLite database, single admin surface.
- Static LearningHUB generation prototyped. WordPress retirement on the table — *evidenced* enough to discuss seriously with concrete numbers.
- Moodle sunset plan drafted for fiscal-year discussion. Not committed. Not implemented. Drafted.
- The moodle-nginx 5-container + 9-CI-workflow infrastructure has a documented end state, even if not yet executed.
- Migration path to OpenShift (or whatever the eventual platform is) becomes "move one PHP app and a content folder" rather than "move three applications and a web of fragile integrations."

**Strategic state:**
- O1 advanced materially across all KRs.
- The branch has a defensible answer to "show me your learning technology roadmap" for the first time in years.
- The "we have all the pieces and we connected them" narrative is true and demonstrable.

**Net assessment:** the optimistic case. *None of it is committed by today's decision.* All of it is enabled by today's decision.

## B.4 The asymmetry

The downside of approving the pilot is bounded by sixty hours of one pilot owner's time.

The upside of approving the pilot ranges from "we learned something important about the limits" (scenario 1) to "we materially advanced multiple OKRIs with no platform commitment beyond evidence" (scenarios 2 and 3).

The downside of *not* approving the pilot is the compounding cost of indecision plus the lost optionality. Every week of indecision is a week PSA-restructuring inbound courses might land on us, a week of content sprawl continuing to accumulate, a week of source-of-truth ambiguity costing us nothing visible and a great deal invisibly.

The asymmetry favours approving.

---

# Appendix C — The risk matrix in more detail

This appendix is the substance of slide 8 with the analytical reasoning behind each cell.

## C.1 Content sprawl

**Path A — Do nothing:** The content inventory subsystem in LSApp will continue to catalogue what is on disk. We will increasingly know what is there but not act on it. PSA restructuring adds to the pile. The number of orphan files grows. The cost of eventual cleanup grows non-linearly because institutional memory of what each file was *for* decays.

**Path B — Manual cleanup, no platform change:** Useful work. The soft-delete pipeline in the content inventory supports it. Storage footprint reduces. But the *source of new sprawl* (no enforced default home for new content) is unchanged. Cleanup is a one-time gain; the slope of accumulation is the same.

**Path C — Run the pilot:** Same cleanup happens via the inventory we already built. The pilot establishes one course end-to-end through a documented, Git-backed, single-source-of-truth workflow. Even one course through it is precedent. The slope of accumulation can be argued against, on evidence.

## C.2 Source-of-truth ambiguity

**Path A:** Persists. Drift between Git, Moodle, and local drives continues. Audit risk compounds invisibly.

**Path B:** Untouched. Manual cleanup does not change where editing happens or who can edit production.

**Path C:** For the pilot course, Git is enforced as the only editing path. The team learns what that workflow actually feels like. The instructional designer's experience is documented. This is the only path that addresses the structural problem rather than its symptoms.

## C.3 Moodle infrastructure burden

**Path A:** 5-container HA stack (PHP-fpm, PHP-fpm cron, nginx, redis, mariadb) plus 9 GitHub Actions workflows plus OpenShift template plus the Moodle 3.x version (whose security support has ended) stays exactly the same.

**Path B:** Same. Manual cleanup does not retire infrastructure.

**Path C:** Same *during the pilot.* The pilot does not retire any Moodle infrastructure. What it does is begin to surface concrete numbers about what a Moodle alternative looks like in practice. Sunset optionality opens. It is not committed.

## C.4 PSA-restructuring inbound readiness

**Path A:** Each inbound course lands ad-hoc, in whichever spot the receiving person picks. Wider drift. More orphans. Future cleanup cost grows.

**Path B:** Marginal improvement. Cleaner disk does not establish a default route for new content.

**Path C:** A documented default route exists, exercised once, precedent set. When inbound courses arrive, the question "where does this go?" has a written answer for the courses that fit the default criteria, and a written exception process for the ones that don't.

## C.5 Cost of failure

**Path A:** Compounds invisibly. The pain shows up later — at the next audit, at the next staff transition, at the next outage — and by then we have less time and less optionality.

**Path B:** Sunk staff time with no platform-level outcome. Cleanup is useful, but it does not give us a defensible answer to "what is our learning technology direction?"

**Path C:** 30–60 hours of one pilot owner's time. ELM transcripts unchanged. Reversal is complete and clean.

## C.6 Cost of success

**Path A:** Not defined. There is no "success state" for inaction.

**Path B:** Cleaner files. No structural change. Useful, bounded.

**Path C:** Evidence for whatever LMS strategy comes next. A working second delivery path. A pilot owner with transferable experience. A precedent. A policy that can be applied.

## C.7 Reversibility

**Path A:** High *today,* worsening *weekly.* We still get to choose later — with less time, a bigger pile, and (potentially) a PSA-restructuring constraint we did not have today.

**Path B:** High. Cleanup can be stopped.

**Path C:** High. Stop conditions are explicit. The pilot's reach is bounded by design.

## C.8 Optionality preserved

**Path A:** Decreases weekly. Every week of inaction narrows the set of futures we can still navigate to.

**Path B:** Preserved. We can do the pilot later. The cost of "later" is the cost of "every week we waited."

**Path C:** Preserved *plus* one new option becomes evidenced. We are not committed to Kepler-as-default — we have generated evidence that lets us decide credibly.

## C.9 The matrix's headline

Path A is not the safe path. Path A is the path that quietly removes options. Path B is useful but does not address structural problems. Path C is the only path that touches every row with bounded cost and explicit reversibility.

---

# Appendix D — The 5-phase roadmap (context only, not for approval today)

This is the larger arc the pilot fits into. **Approving the pilot does not commit to any of this.** It is included so leadership has the map even if today's decision is only step 1.

### Phase 1 — Proof of concept (the pilot we are asking about today)

One course. 60–90 days. Parallel to Moodle. Reversible. Already detailed.

### Phase 2 — Expand course delivery (2–4 weeks once phase 1 is approved to continue)

Route all *new* incoming content (especially PSA-restructuring inbound) through KeplerLMS. Document the GitHub repository workflow for instructional designers. Begin migrating low-traffic existing courses where the owners are willing.

### Phase 3 — LSApp integration (4–6 weeks)

Build out KeplerLMS's enrollment service in LSApp (`includes/enrollment_service.php`), port the ELM enrollment sync (`tools/elm-enrollment-sync.php`), port the completion handler, port the SCORM API endpoint. Merge the two applications into one admin interface. This is the work documented in `keplerlms-merge-evaluation.md` as currently on a "stable plateau."

### Phase 4 — WordPress LearningHUB elimination (6–10 weeks)

Generate the public-facing course catalogue as static HTML directly from the LSApp/KeplerLMS database. Migrate DNS. Decommission the WordPress Multisite. This is the goal already on the working group's roadmap; the merge makes it achievable without building a separate static generator.

### Phase 5 — Moodle sunset (3–6 months)

Migrate remaining courses from Moodle to KeplerLMS. Maintain Moodle in read-only mode for historical completion access during a transition period. Decommission the 5-container OpenShift Moodle deployment and its 9 CI workflows.

### How the pilot relates to the roadmap

The pilot is *only* Phase 1. Phases 2–5 each require their own decision, their own evidence, and their own change-management work. The pilot is the smallest possible step on this path, with explicit off-ramps at every transition.

---

# Appendix E — OKRI mapping (excerpt)

The full mapping is in `docs/assessments/strategy-and-reporting/okri-alignment.md`. The pilot directly touches:

### O1 — Learning technology meets the needs of the CLB, learners, and ministries

- **O1KR1I1** (Business case for new LMS): Pilot generates first-hand evidence of delivery patterns that any LMS business case will require.
- **O1KR1I2** (Software roles & responsibilities matrix): The pilot exercises a defined-roles workflow (pilot owner, facilitator, learner, admin) end-to-end.
- **O1KR3I1** (Reporting needs): Pilot completion data flows to ELM where reporting already happens; pilot cohort dashboard adds cross-course visibility that does not exist today.
- **O1KR3I2** (Evaluation tools and gaps): Pilot exposes whether xAPI / LRS data would change which evaluation tools we use.

### O2 — The right learning for the right people at the right time

- **O2KR1I3** (Course review process): The pilot's course is implicitly subject to a course review during the pilot.
- **O2KR2** (Findability): No direct impact during the pilot — findability remains via ELM/HUB. *After* the pilot, if Phase 4 proceeds, static generation replaces WordPress maintenance.
- **O2KR3I6** (Enrolled vs. active learner discrepancy): The pilot generates one course's worth of clean enrolled-vs-active data.

### O3 — People leaders supported

- **O3KR1I1** (Learning map for people leaders): If the pilot course is a people-leader-targeted course, the cohort-model delivery is directly relevant.
- **O3KR3** (Practice and discussion environments): The cohort model with native facilitator support is closer to the spirit of practice/discussion than Moodle Face-to-Face plugin currently delivers.

### O4 — Grow leaders in the CLB

- **O4 (general):** The pilot itself is a leadership development opportunity for whoever owns it.

---

# Appendix F — Glossary

- **CData** — Intermediary endpoint service that exposes PeopleSoft ELM data to other applications (enrollments, course catalogue, etc.). The "bridge" between ELM and our applications. ~5-minute latency. Used today by Moodle and (in the proposed pilot) KeplerLMS.
- **CHES** — Common Hosted Email Service. BC Government's centralised email-sending service.
- **CLB** — Corporate Learning Branch.
- **Cohort model** — A course delivery model where learners are grouped into a cohort with a facilitator and a schedule of sessions; completion can be based on content, attendance, or both.
- **ELM** — Enterprise Learning Management. PeopleSoft's HCM module that the BC PSA uses as the system of record for learning. The transcript of record.
- **FOIPPA** — Freedom of Information and Protection of Privacy Act. The applicable BC privacy legislation.
- **H5P** — A free and open-source content collaboration framework supporting interactive content. Native xAPI emitter.
- **HA** — High Availability. An infrastructure pattern that keeps an application running through component failures (typically via redundancy).
- **HUB / LearningHUB** — The public-facing course catalogue currently delivered as a WordPress Multisite. Consumes a JSON feed from LSApp.
- **IDIR** — Individual Directory IDentifier. The BC Government's domain username system, used as the authentication identity throughout.
- **KeplerLMS** — A lightweight, purpose-built LMS for the CLB, sharing the same technology stack as LSApp.
- **LRS** — Learning Record Store. An xAPI-compliant statement store for richer learning analytics than SCORM's completion-and-score ceiling.
- **LSApp / LSApp 5000** — The course-management application the CLB built and runs. The current production version is "LSApp 5000."
- **Moodle** — The open-source LMS the CLB currently uses for course delivery. Runs as a 5-container deployment on OpenShift.
- **OKRI** — Objectives, Key Results, and Initiatives. CLB's strategic-planning framework.
- **OpenShift** — Red Hat's enterprise Kubernetes platform; what the BC Gov private cloud runs on.
- **PIA** — Privacy Impact Assessment.
- **PSA** — Public Service Agency. The BC central HR authority.
- **SCORM** — Sharable Content Object Reference Model. The dominant standard for packaging e-learning content.
- **STRA** — Security Threat Risk Assessment.
- **xAPI** — Experience API (Tin Can). The modern successor to SCORM for learning analytics, requiring an LRS.

---

# Appendix G — Source documents

This deck synthesises and references the following documents already in our repositories. They are the audit trail.

- `lsapp5000/docs/reference/the-story.md` — "Paving the Cow Paths" — the 7-step narrative this pilot fits into.
- `lsapp5000/docs/assessments/overall-technical/development-challenges.md` — The structural Moodle / version-control / authoring tensions.
- `lsapp5000/docs/assessments/strategy-and-reporting/okri-alignment.md` — Full OKRI mapping.
- `lsapp5000/docs/assessments/strategy-and-reporting/elearning-hosting-strategy-2026-05-07.md` — Balanced KeplerLMS vs. SCORM-on-ELM analysis with proposed policy.
- `lsapp5000/docs/assessments/strategy-and-reporting/executive-report.md` — LSApp modernization strategy and technical debt assessment.
- `lsapp5000/docs/assessments/overall-technical/keplerlms-merge-evaluation.md` — Merge plan, preparation status (complete), Phase 1–3 status (stable plateau).
- `lsapp5000/docs/assessments/operations-and-infrastructure/vm-hosting-vs-openshift-2026-04-12.md` — Infrastructure decision: stay on VM.
- `keplerlms/KeplerLMS_Strategic_Proposal.md` — Original Jan 2026 strategic proposal.
- `keplerlms/keplerlms/docs/decision-memo-keplerlms.md` — Decision memo on KeplerLMS as content-first platform, with explicit non-goals.
- `keplerlms/keplerlms/docs/merge-lsapp-feasibility.md` — Detailed feasibility analysis.
- `keplerlms/keplerlms/docs/privacy-impact-assessment.md` — Draft PIA.
- `keplerlms/keplerlms/docs/security-threat-risk-assessment.md` — Draft STRA.
- `keplerlms/keplerlms/docs/lrs-implementation-feasibility.md` — LRS extension design (deferred).
- `keplerlms/keplerlms/README.md` — KeplerLMS capability inventory.
- `moodle-nginx/README.md` and `moodle-nginx/.github/workflows/` — Current Moodle HA deployment: 5 containers, 9 CI workflows.

---

# Presenter's pre-meeting checklist

- [ ] Identify the leadership delegate who will countersign success criteria.
- [ ] Pre-circulate this document (or appendices only) at least 48 hours before the meeting.
- [ ] Confirm PIA/STRA reviewers are available for a pre-pilot review (estimated 1–2 hours of their time before day 0).
- [ ] Prepare a one-page printable version of slides 6, 7, 8, and 11 as a leave-behind.
- [ ] Have the 30-day, 60-day, and 90-day review meetings provisionally booked, conditional on pilot approval.
- [ ] Bring a notebook. The objections raised in the meeting are the most valuable artefact the meeting produces, whether the decision is yes or no.

---

*End of deck.*
