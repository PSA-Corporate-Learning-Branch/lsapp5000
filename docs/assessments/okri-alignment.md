# LSApp: Assessment Against CLB OKRIs

This document maps LSApp's capabilities to the Corporate Learning Branch's Objectives, Key Results, and Initiatives (OKRIs), identifying where the application directly supports, enables, or has potential to further support each area.

---

## O1: Learning technology meets the needs of the CLB, learners, and ministries

### KR1: Prepare to onboard a new enterprise LMS

| Initiative | LSApp Relevance |
|---|---|
| **O1KR1I1**: Business case for new LMS | LSApp provides the structured data foundation (course catalog, enrollment history, class scheduling, partner relationships) that would inform any LMS migration business case. The sync system already bridges ELM and internal data, demonstrating the integration patterns a transition would require. |
| **O1KR1I2**: Software roles & responsibilities matrix | LSApp's people management with organizational functions, team assignments, and the new Course Team Roles dashboard directly tracks who does what across learning technology. |
| **O1KR1I3**: Software admin master list | People records with role assignments, function mapping, and the demographic API integration maintain an authoritative list of who administers what. |
| **O1KR1I4**: Onboarding strategy for software knowledge | LSApp itself is onboarding-aware — the onboarding flow with demographic API pre-fill, access request workflow, and welcome emails demonstrates the pattern. The function map tracks knowledge holders. |
| **O1KR1I5**: Renew ELM admin training | LSApp's ELM sync system maintains the bridge between ELM and internal course management, and the course change request system tracks process improvements related to ELM administration. |

### KR2: CLB employees have the skills for digital/tech needs

| Initiative | LSApp Relevance |
|---|---|
| **O1KR2I3**: Identify digital skills & competencies | LSApp is itself evidence of the branch building internal digital capability — a PHP/SQLite application with API integrations, automated workflows, and a CI/CD pipeline. The GitHub integration tracks development activity. |
| **O1KR2I4**: Professional development plans | The function map and team assignments track who is responsible for what. The Course Team Roles dashboard shows workload distribution across stewards and developers. |

### KR3: Technology and evaluation are better integrated

| Initiative | LSApp Relevance |
|---|---|
| **O1KR3I1**: Identify reporting needs | The saved queries system provides a superadmin SQL editor with parameterized execution and CSV export. The analytics dashboard (bythenumbers.php) presents enrollment and scheduling data. The XLSX export capability supports ad-hoc reporting. |
| **O1KR3I2**: Identify evaluation tools and gaps | Resource reviews assess courses against the 7 BCPS Corporate Learning Framework principles — a structured evaluation tool built directly into the course management workflow. |
| **O1KR3I3**: Evaluation pain points | The course change request system with its 8-step wizard, comment threads, and progress tracking provides a structured way to identify and act on process improvements. |
| **O1KR3I4**: Target response rates | Class enrollment tracking with actual vs. capacity data provides the foundation for measuring engagement. |
| **O1KR3I5**: API connections (Alchemer, CHEFs) | LSApp already demonstrates the API integration pattern the branch needs — demographic API, CHES email service, GitHub REST API, and the LearningHUB JSON feed. These patterns are directly transferable to connecting with survey and evaluation tools. |

---

## O2: The right learning for the right people at the right time

### KR1: Evidence-based decisions about learning offerings

| Initiative | LSApp Relevance |
|---|---|
| **O1KR1I1**: Review course intake requests | The course change request system is purpose-built for this — structured requests with categories (content update, retirement, new development), scope assessment, approval workflows, steward notifications, and timeline tracking. |
| **O1KR1I3**: Define and implement course review process | The resource review tool evaluates courses against BCPS learning principles with structured rubrics (7 principles, Yes/No/Both ratings, alignment percentages, continuous improvement recommendations). |
| **O1KR1I4**: Build out curriculum map for partners | LSApp manages partner relationships, partner contacts, and the LearningHUB partner portal. The course catalog tracks which partner delivers each course, with taxonomy (topic, audience, delivery method) providing the curriculum structure. |
| **O1KR1I5**: Learner feedback process | Course steward assignments (tracked via Course Team Roles), email notifications on course changes, and the comment system on change requests create an accountable feedback loop. |
| **O1KR1I6**: Review feedback questions | Resource reviews provide a standardized framework. The course change request system enables stewards to request evaluation changes through the formal change process. |
| **O1KR1I7**: Reporting framework | Saved queries with parameterized execution, analytics dashboards, XLSX export, and the newsletter system (which can attach query CSV output to email sends) form a reporting toolkit. |

### KR2: Learners can FIND corporate learning

| Initiative | LSApp Relevance |
|---|---|
| **O2KR2I1**: LearningHUB Phase 1 | LSApp's sync system imports course data from ELM and publishes a JSON feed consumed by the LearningHUB. LSApp is the source of truth that the HUB displays. |
| **O2KR2I2a**: LearningHUB Phase 2 | LSApp manages the course metadata (descriptions, topics, audiences, delivery methods, partners) that populates the HUB. Improvements to course data in LSApp directly improve what learners see on the HUB. |
| **O2KR2I2b**: LearningHUB Phase 3 (SQL-backed catalog) | LSApp's SQLite-backed course catalog with FTS5 full-text search demonstrates the SQL approach this initiative envisions. The existing search, filter, and taxonomy infrastructure could inform or directly serve a future HUB architecture. |
| **O2KR2I4**: Course review process connection to findability | Resource reviews assess whether courses meet learner needs. Change requests track title/description updates. Both feed into making courses more findable. |
| **O2KR2I5**: Review course titles and descriptions | The course change request system with its 8-step wizard guides stewards through requesting description improvements. The notification system ensures the right people are informed. |

### KR3: Learners can ACCESS corporate learning

| Initiative | LSApp Relevance |
|---|---|
| **O2KR3I1a**: Accessibility messaging | The LearningHUB partner portal and course metadata management allow updating accessibility information across the catalog. |
| **O2KR3I3**: Best lead time for enrollment | LSApp's class scheduling data (class dates, enrollment numbers, enrollment open/close dates) provides the raw data for this analysis. The saved queries system enables ad-hoc analysis. |
| **O2KR3I4**: Best day/time for live courses | Same enrollment and scheduling data supports day/time analysis across all scheduled classes. |
| **O2KR3I5**: Audience demographics assessment | The audience taxonomy, class-level enrollment tracking, and demographic API integration provide the data to assess whether intended audiences are participating. |
| **O2KR3I6**: Enrolled vs. active learner discrepancy | The ELM enrollment sync tracks enrollment numbers. The Moodle-related analysis this initiative requires could be supported by extending LSApp's sync capabilities. |

---

## O3: People leaders at all levels are supported to lead effectively

### KR1: PLs have a clear learning map

| Initiative | LSApp Relevance |
|---|---|
| **O3KR1I1**: Corporate learning map for people leaders | LSApp's course catalog with audience taxonomy can surface PL-targeted learning. The course catalog filters by audience, making it possible to view the PL learning pathway. The resource review tool evaluates whether courses align with learning principles. |

### KR2: Learning for PLs is effectively promoted

| Initiative | LSApp Relevance |
|---|---|
| **O3KR2I1**: Marketing and communication strategy | The newsletter system (campaigns, subscriber management, subscriber audit against demographic API, email templates) directly supports promoting PL learning. The CHES integration enables targeted email campaigns. The subscriber audit ensures the right people are receiving communications. |

### KR3: Practice and discussion environments

LSApp does not directly provide practice or discussion environments for learners, but the comment system on course change requests and the team collaboration features (function map, course team assignments) demonstrate the collaboration patterns that could be extended.

---

## O4: We grow leaders in the Corporate Learning Branch

### KR1-KR3: Leadership development within CLB

| Area | LSApp Relevance |
|---|---|
| **Organizational visibility** | The function map, team assignments, and Course Team Roles dashboard provide visibility into who holds what responsibilities — essential context for identifying stretch opportunities and succession planning. |
| **Workload distribution** | The Course Team Roles dashboard with its active/inactive course counts and unassigned course tracking helps directors understand workload distribution and identify development opportunities. |
| **Process ownership** | The course change request system with its assignment workflow, progress tracking, and claim mechanism enables people to take ownership of work items — a practical leadership development opportunity. |

---

## Cross-Cutting Capabilities

Several LSApp capabilities support multiple OKRIs simultaneously:

| Capability | OKRIs Supported |
|---|---|
| **Course change request system** (8-step wizard, notifications, progress tracking, GitHub integration) | O2KR1 (evidence-based decisions), O1KR3 (tech + evaluation integration), O2KR2 (findability improvements) |
| **Resource review tool** (BCPS principle alignment, structured rubrics) | O2KR1 (evidence-based decisions), O1KR3 (evaluation integration) |
| **Sync and feed publishing** (ELM import, LearningHUB JSON feed) | O2KR2 (findability), O2KR3 (accessibility), O1KR1 (LMS transition prep) |
| **Email and newsletter system** (CHES, templates, subscriber management) | O3KR2 (PL promotion), O2KR2 (engagement campaigns), onboarding |
| **People and team management** (demographic API, function map, Course Team Roles) | O1KR1 (admin tracking), O1KR2 (skills/roles), O4 (leadership development) |
| **Audit and accountability** (audit log, timeline tracking, email logging) | All objectives — provides the evidence trail that supports evidence-based operations |
| **Learning inventory** (filesystem scanning, soft-delete pipeline, course content folder linking) | O1KR1 (LMS migration prep — understanding what content exists and where) |
| **Saved queries and analytics** (SQL editor, CSV export, dashboards) | O1KR3 (reporting needs), O2KR1 (evidence-based decisions), O2KR3 (access analysis) |

---

## Gaps and Opportunities

Areas where LSApp could be extended to better support the OKRIs:

1. **Learner-facing search** (O2KR2I2b): LSApp's FTS5 search currently serves staff. Exposing a learner-facing course search or API could directly address the LearningHUB Phase 3 initiative.

2. **Survey/evaluation integration** (O1KR3I5): The API integration patterns are proven (demographic API, GitHub, CHES). Connecting to Alchemer or CHEFs would bring evaluation data into the same ecosystem.

3. **PL learning pathway view** (O3KR1I1): A filtered view of the course catalog showing only PL-audience courses in a recommended sequence could directly visualize the people leader learning map.

4. **Enrollment analytics** (O2KR3I3/I4): The enrollment and scheduling data exists. Purpose-built analytics views for lead-time and day/time analysis would make this self-serve rather than requiring ad-hoc queries.

5. **Partner evaluation data** (O2KR1I7): Extending the sync system to import partner course evaluation data would close the reporting framework gap for partner-delivered learning.
