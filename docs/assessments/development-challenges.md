# Development Challenges: Moodle, Version Control, and Course Authoring

## Context

Our organization delivers adult learning in a public‑sector, corporate environment. To address scalability and governance challenges associated with hosting standalone HTML/CSS/JavaScript content on a document server, we adopted **Moodle** as a Learning Management System (LMS).

At the same time, we rely on **Oracle PeopleSoft ELM** as our system of record for course registration. A custom **enrolment bridge** has been implemented:

- Enrolments flow from ELM → intermediary JSON datastore → Moodle
- Course completions flow from Moodle → intermediary JSON datastore → ELM

This integration makes Moodle a **stateful, mission‑critical component** of a distributed learning system, not merely a content host.

---

## Current Reality

### Content Authoring Model
- Static and interactive course content is authored primarily outside Moodle:
  - Custom HTML/CSS/JavaScript.
  - Proprietary authoring tools (e.g., Articulate Rise / Storyline).
- A limited amount of recent source content is stored in **private GitHub repositories**.
- Legacy course data has no version control at all, with sources files scattered across the LAN and beyond.
- Updates are deployed to Moodle via **manual copy/paste** or "backup from test and restore into prod" process that is fragile.
- Instructional Designers (IDs) can and do edit content **directly in production**.

### Moodle Usage Pattern
- Moodle is often used as a **delivery shell**.
- Limited use of Moodle‑native activities (quizzes, lessons, completion logic).
- External content is embedded as opaque units often in conflict with structural constraints e.g. overwritten global CSS.
- Some nascent use of GitHub for version control but the approach is not properly structured or standardized.

---

## Core Tensions

### 1. Version Control vs Live Editing

We are attempting to combine:

- **Version‑controlled software artifacts** (Git, commit history, pull requests)
- With a **live CMS/LMS editing model** (direct production edits, no enforced history)

These models have **opposing assumptions**:

| Version Control | CMS/LMS Editing |
|-----------------|-----------------|
| Changes are deliberate and reviewed | Changes are immediate and local |
| History is authoritative | History is implicit or absent |
| Rollback is expected | Rollback is difficult |

The result is drift between Git and production and loss of auditability.

---

### 2. Proprietary Authoring Tools Inside Moodle

Proprietary tools like Articulate Rise / Storyline:

- Are self‑contained and opinionated
- Manage their own CSS, JavaScript, layout, and accessibility
- Are versioned and deployed as **units**

Moodle:

- Is a stateful application platform
- Has global DOM, CSS, and JS assumptions
- Is upgraded and patched frequently

Embedding one inside the other creates a **runtime and governance mismatch**:

- Debugging boundaries are unclear
- Accessibility responsibility is ambiguous
- Upgrades introduce fragility

This pattern is widely observed and widely regretted.

---

### 3. Source of Truth Ambiguity

We currently have **no single source of truth** for course content:

- Git repositories contain "official" source
- Moodle production contains the actual running version
- IDs can modify production without traceability

This creates:

- Unknown change history
- Inability to attribute changes
- Difficulty rolling back or reproducing state

---

### 4. Incentives That Encourage Risk

The current system implicitly encourages:

- Editing directly in production
- Skipping version control for small changes
- Thinking "outside Moodle" while still depending on it

This is not a people problem — it is a **system design problem**.

---

## Why This Is Technical Debt

This situation meets the definition of **technical debt**:

- Manual process is used where automation is expected
- Fragility is accepted for short‑term convenience
- Complexity accumulates silently until failure

The cost of this debt appears as:

- Slower Moodle upgrades
- Increased support burden
- Risk to the ELM ↔ Moodle enrolment bridge
- Loss of institutional knowledge

---

## Architectural Models Observed in Practice

Mature organizations typically operate in **one** of the following modes:

### Model A: LMS‑First (Platform‑Native)
- Moodle activities and supported plugins are primary
- Minimal custom JS/CSS
- External tools are exceptions

**Works well with enrolment bridges**

---

### Model B: Content‑First (External Delivery)
- Courses are standalone web applications
- Hosted on document servers or CDNs
- LMS handles registration, launch, and completion only

**Aligns well with proprietary authoring tools**

---

### Model C: Explicitly Governed Hybrid
- Clear criteria for Moodle‑native vs external content
- Strong enforcement and ownership
- Rare and expensive to sustain

---

Our current approach aligns with **none** of these models.

---

## The Key Decision Required

We must explicitly decide:

> **Is Moodle a learning platform we develop *for*, or a launch surface we deliver content *through*?**

This decision determines:

- Where version control lives
- How content is deployed
- Whether production edits are acceptable
- How risk is managed

Not deciding is itself a decision — with compounding cost.

---

## Risks of Maintaining the Status Quo

### Operational Risk
- Fragile upgrades
- Increased troubleshooting
- Unpredictable interactions between custom code and Moodle core

### Governance & Compliance Risk
- No reliable audit trail
- Accessibility responsibility unclear
- Difficult to justify or review changes

### Strategic Risk
- Underutilized LMS features
- Growing platform complexity
- Erosion of confidence in completion data

---

## Guiding Principles Going Forward

1. **Single Source of Truth**
   - Content must have one authoritative home

2. **No Untracked Production Changes**
   - If changes matter, they must be attributable

3. **Respect System Boundaries**
   - LMS platforms and proprietary tools have different design assumptions

4. **Architecture Over Convenience**
   - Short‑term speed should not dictate long‑term fragility

---

## Conclusion

This is not a tooling preference debate, nor a skills issue.

It is a question of **system boundaries, governance, and sustainability**.

The current model places Moodle, version control, and proprietary authoring tools in structural conflict. Resolving that conflict requires a deliberate architectural decision, not incremental workarounds.

Making that decision now reduces risk, cost, and future rework.

