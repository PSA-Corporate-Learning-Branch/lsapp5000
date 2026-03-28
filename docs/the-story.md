I want to tell a story about where we are now and where we want to be and how LSApp gets us there. I want to use an analogy to illustrate that Corporate Learning (CL) is a beautiful mountain pass that has evolved from a single walking trail to a well-travelled route that connects many different places and organizations across the public service; where the use of our trail has increased dramatically, but there is almost zero supporting infrastructure; no pavement, no guardrails, no monitoring, crashes and roadkill unattended to. "There be dragons..." 

Using the `development-challenges.md` document, construct the story showing the place where we are now and how dangerous it is to our sustainability, and presenting the plan that is already well in place (use the assessments to relate to future plans to move to openshift where in order to do that we need to build proper system that *could* be migrated as opposed to our current state where if we were asked to migrate today we would implode), as "paving the cow paths" bringing bringing stability and oversight into our existing processes using lsapp as the tool that provides the harness we need to assess our current situation, clean it up and prepare, then transition into a new era where we meet our organizational OKRIs, providing wins on numerous fronts from transparency and succession management, to standards and best practices to better align with our profession and environment. Show that, rather than needing to adopt a whole new app or platform to manage things for us, that we already have all the pieces we need and that this directions creates a wholistic approach that meets us where we are and puts structure, documentation, and guidance as paramount concerns.

STEP 1
Acknowledge GitHub as our central content repository. A concisous decision to no longer attempt to use any other repo (e.g. LAN) but the PSACLB organization-based repository.

STEP 2
Acknowledge the necessity of adopting pre-determined course delivery models that are fully documented.

STEP 3 
Acknowldge the need to have enforced guardrails standardized and baked into the processes.

STEP 4
Affirm LSApp as the method by which we achieve steps 2 and 3. Finish LSApp 5000.

STEP 5
Take a fulsome inventory of the course content we are currently responsible for and clean house.

STEP 6
Review and test KeplerLMS and decide to integrate it into LSApp and rename LSApp to KeplerLMS.

STEP 7
Commit to develop the platform and prepare for a transition to OpenShift or otherwise off of Kepler.dmz

---

# Paving the Cow Paths

## The Mountain Pass

There is a beautiful mountain pass in the BC Public Service. It connects ministries to the learning they need, leadership development to the people leaders who deliver public programs, and a small, dedicated branch to the tens of thousands of employees it serves. For years this pass has carried increasing traffic with remarkable reliability, considering what it is: a trail that was never engineered to be a road.

Corporate Learning's technology infrastructure evolved the way most trails do. A foot path became a cart track, became a road, became the route that everyone depends on. Today, the Kepler server hosts three tightly coupled web properties, bridges Oracle PeopleSoft ELM to Moodle LMS, serves a 48-gigabyte library of eLearning content to any authenticated government employee, and publishes a public-facing course catalog. All of this runs on a single Windows Server 2016 machine, held together by IIS configuration, a shared filesystem, and institutional memory.

The trail is busy. And the trail has no guardrails.

## There Be Dragons

The reality of our current state is documented plainly in our development challenges assessment. We operate with:

**No single source of truth for course content.** Git repositories contain one version. Moodle production contains another. Instructional designers can and do edit content directly in production with no traceability. Legacy course files are scattered across LAN shares, local drives, and locations that only their original authors remember.

**No enforced deployment process.** Content updates happen via manual copy-paste or Moodle's backup-and-restore mechanism. There is no staging environment, no review step, no rollback capability. A bad paste job in production is a live incident.

**No clear system boundaries.** Proprietary authoring tools (Articulate Rise, Storyline) are embedded inside Moodle, creating a runtime mismatch where debugging boundaries are unclear, accessibility responsibility is ambiguous, and platform upgrades introduce fragility. We have not decided whether Moodle is a learning platform we develop *for* or a launch surface we deliver content *through* and this indecision has compounding cost.

**No monitoring or operational visibility.** If a course breaks, we find out when a learner reports it. If an enrolment fails to sync between ELM and Moodle, we find out when someone notices they're missing from a class. The enrolment bridge that connects our system of record to our delivery platform has no automated health checks.

**No succession plan for institutional knowledge.** Critical processes live in the heads of a small number of people. If those people leave, the knowledge leaves with them. There is no documentation, no onboarding path, and no way to discover what you don't know you don't know.

This is not a people problem. The people on this trail have done extraordinary work with extraordinary constraints. This is a system design problem, and the system was never designed. It grew.

The cost of this technical debt appears as slower upgrades, increased support burden, risk to the enrolment bridge, and the quiet erosion of confidence in our ability to deliver. If we were asked to migrate to OpenShift today, we would implode. Not because the destination is wrong, but because the thing we'd be migrating is not a system. It's an accumulation.

## The Plan: Paving the Cow Paths

The good news is that we are not starting from zero. The plan is already well underway, and it doesn't require adopting a whole new platform or waiting for a future procurement to save us. We already have all the pieces we need. The work is to connect them deliberately, document them thoroughly, and enforce them consistently.

The approach is called "paving the cow paths" and it means exactly what it sounds like. We're not bulldozing the mountain to build a highway. We're studying where the traffic actually goes, stabilizing the ground, laying pavement, adding guardrails, and installing signs. We meet ourselves where we are.

The tool that makes this possible is LSApp, a course management system built by our own branch, for our own branch. LSApp is not a theoretical future state. It is running today, managing courses, tracking change requests, syncing enrollment data, publishing feeds to the LearningHUB, onboarding new colleagues, and providing the operational visibility we've never had. Every feature was built to address a real gap in our current operations.

But LSApp is more than an application. It is the method by which we achieve organizational maturity. Here is how.

---

## Step 1: Acknowledge GitHub as Our Central Content Repository

**The decision:** All course source content lives in the PSA-Corporate-Learning-Branch GitHub organization. No exceptions. The LAN is not a repository. Local drives are not repositories. Email attachments are not repositories.

**Why this matters:** Without a single source of truth, we cannot audit, cannot roll back, cannot attribute changes, and cannot onboard new team members into an understandable system. Git provides version history, attribution, branching, and review workflows that are industry standard for a reason.

**What LSApp provides:** LSApp already tracks GitHub repository URLs per course and displays repository statistics on course pages. The new GitHub issue integration automatically creates issues on linked repositories when course change requests are submitted, and closes them when the work is done. This creates a bidirectional link between the operational request and the technical work, all tracked, all auditable.

## Step 2: Acknowledge the Necessity of Pre-Determined Course Delivery Models

**The decision:** Every course must conform to one of a small number of explicitly defined, fully documented delivery models. No more ad-hoc embedding, no more "it worked when I tested it on my machine."

**Why this matters:** Our development challenges assessment identifies the core tension: we are trying to combine version-controlled software artifacts with live CMS editing, proprietary authoring tools with an open-source LMS, and external content with platform assumptions. These models have opposing assumptions and the result is drift, fragility, and ambiguity.

Mature organizations operate in one clearly chosen model: platform-native (Moodle-first), content-first (external delivery), or an explicitly governed hybrid. We currently align with none of these. Choosing and documenting our models eliminates an entire category of recurring problems.

**What LSApp provides:** LSApp's course catalog already tracks delivery methods through a managed taxonomy. The resource review tool evaluates courses against BCPS Corporate Learning Framework principles with structured rubrics. The course change request system enforces categorized, scoped, approved workflows for any modification. These are the building blocks of governed delivery models.

## Step 3: Acknowledge the Need for Enforced Guardrails

**The decision:** Standards are not optional guidelines. Guardrails must be built into the process so that the default path is the correct path. It should be harder to do the wrong thing than the right thing.

**Why this matters:** The current system implicitly encourages editing directly in production, skipping version control for small changes, and operating outside established boundaries. This is not because people are careless. It is because the system makes the careful path harder than the expedient one. That is a design failure.

**What LSApp provides:** The 8-step course change request wizard doesn't just collect information, it guides requestors through each decision with detailed explanations, category-specific guidance, scope assessment, and approval workflows. Notifications go to the right people automatically. Directors are alerted for urgent requests. Progress is tracked visually. Comments create an auditable discussion thread. Nothing falls through the cracks because the process won't let it.

The email notification system ensures stakeholders are informed. The audit log captures every database change with automatic SQLite triggers. The function map documents who is responsible for what. These aren't features added for completeness. They are guardrails.

## Step 4: Affirm LSApp as the Method. Finish LSApp 5000.

**The commitment:** LSApp is not a side project. It is the operational backbone that ties together content management, process governance, team coordination, and data-driven decision making. The current development cycle (LSApp 5000) completes the feature set needed to support the full course lifecycle.

**What is already built:**
- Course catalog with full-text search, taxonomy filtering, and partner/platform tracking
- Class scheduling with venue management and enrolment tracking synced from ELM
- People management with demographic API integration, team assignments, and function mapping
- Course Team Roles dashboard showing workload distribution across stewards and developers
- Course change request system with 8-step wizard, progress tracking, email notifications, GitHub issue integration, and comment threads
- Resource review tool for BCPS learning principle alignment
- Learning folder inventory with filesystem scanning, soft-delete pipeline, and course content linking
- Email system with CHES integration, editable templates, and subscriber audit
- Newsletter management with campaign tools and saved query CSV attachments
- Saved SQL query editor with parameterized execution and CSV export
- Analytics dashboard for presentation-ready data
- Comprehensive audit trail with automatic triggers on all business tables
- Onboarding workflow with demographic API lookup and automated access provisioning
- GitHub integration for repository tracking and automated issue management

**What this supports:** The OKRI alignment assessment maps these capabilities directly to the branch's objectives. LSApp addresses initiatives across all four strategic objectives: learning technology readiness (O1), evidence-based curriculum decisions (O2), people leader support (O3), and internal leadership development (O4). This isn't a coincidence. The application was built to serve the branch's actual needs as they emerged.

## Step 5: Take a Fulsome Inventory and Clean House

**The work:** The production /Learning folder contains 48 gigabytes and 260,000+ files accumulated over more than a decade. Flash content, dead links, orphaned assets, duplicate files, and content that no one can identify or attribute. Before we can migrate anywhere, we need to know what we have.

**What LSApp provides:** The learning inventory sub-app is purpose-built for this. The filesystem scanner catalogs every file with size, type, timestamps, and directory structure. Junk detection flags Thumbs.db, temp files, and OS artifacts. Dead technology detection identifies Flash (.swf, .flv, .fla) and Shockwave (.dcr, .dir) content. The soft-delete pipeline (flag, review, trash, purge) provides a safe, auditable cleanup process with the ability to restore mistakes.

The new `legacy_content_folder` field on courses links each course to its content in the inventory, creating a bridge between the curriculum we manage and the files we serve. This is how we move from "a folder full of stuff" to "a governed content library."

## Step 6: Review and Test KeplerLMS

**The vision:** LSApp manages the operational layer: courses, people, change requests, partners, analytics. Moodle manages the delivery layer: enrolments, content presentation, completion tracking. These are different concerns that should be different systems. But they need to be coordinated, and they need a shared identity.

KeplerLMS is the name for the integrated platform: LSApp's operational management layer combined with Moodle's delivery capabilities, presented as a unified service. This is not a rewrite. It is a naming and integration decision that acknowledges what we've built and where it's going.

**What this means in practice:** Course creation in LSApp provisions the corresponding Moodle course shell. Change requests in LSApp trigger content deployments to Moodle from GitHub. Enrolment data flows through documented, monitored pathways. The operational and delivery layers are distinct but connected, with LSApp as the control plane.

## Step 7: Commit to the Platform and Prepare for Transition

**The destination:** The BC Gov Private Cloud (OpenShift) is where modern government applications run. It provides container orchestration, automated scaling, CI/CD pipelines, and the infrastructure standards that come with a platform team behind you. It is where we need to be.

**Why we can't go there today:** The OpenShift migration assessment documents the challenge plainly. Our current environment is a Windows Server with IIS, Active Directory authentication at the server level, a shared filesystem coupling three web properties, and 100 GB of static content that can't be containerized. If we attempted this migration today, we would be containerizing chaos.

**Why we can go there after Steps 1 through 6:** Each preceding step removes a migration blocker:

- **Step 1** (GitHub) means content is no longer trapped on a filesystem. It's in repositories that can be pulled into any environment.
- **Step 2** (delivery models) means we know what patterns our container architecture needs to support, rather than discovering them mid-migration.
- **Step 3** (guardrails) means processes are documented and enforced, not dependent on server-specific configuration and institutional memory.
- **Step 4** (LSApp completion) means the management layer is a portable PHP application with a SQLite database (already tested against PostgreSQL migration paths), not a collection of scripts welded to a Windows share.
- **Step 5** (inventory and cleanup) means the content we migrate is the content we need, not 48 GB of accumulated history including Flash animations from 2012.
- **Step 6** (KeplerLMS integration) means we have a clear architecture to containerize: an operations layer, a delivery layer, and documented interfaces between them.

The transition to OpenShift is not the starting line. It is the destination that every preceding step is building toward. And when we get there, we arrive with a system that was designed to be migrated, not an accumulation that imploded under the attempt.

---

## The Holistic Approach

What makes this plan different from "buy a platform" or "hire a vendor" is that it meets us where we are. We are not waiting for a procurement cycle to deliver salvation. We are not adopting someone else's workflow and hoping it fits. We are studying our own trails, understanding where the traffic goes, and paving them with intention.

LSApp is the tool. The steps are the plan. The OKRIs are the measure of success. And the destination: a stable, documented, governed, portable platform that serves the branch, the public service, and the learners who depend on us, is already taking shape.

The mountain pass is beautiful. Let's make it safe.

