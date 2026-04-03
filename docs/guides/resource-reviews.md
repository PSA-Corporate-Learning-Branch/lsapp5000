# Resource Reviews

This guide covers the resource review tool -- creating reviews, evaluating resources against the BCPS learning principles, viewing and editing reviews, and linking reviews to courses. The tool ensures learning resources align with the Corporate Learning Framework.

## Overview

The resource review tool collects consistent data about learning resources across the catalogue and evaluates their alignment with the [Corporate Learning Framework](https://learningcentre.gww.gov.bc.ca/learninghub/what-is-corp-learning-framework/) and its 7 BCPS learning principles.

The tool is accessed at `/resource-review/` (outside the main application path, similar to the LearningHUB partner portal). It uses the main application's database, authentication, and Bootstrap assets but has its own header, footer, and navigation.

## Browsing Reviews

Navigate to **Resource Review** to see the dashboard.

![Resource reviews dashboard with filters](../screenshots/resource-reviews/resource-reviews.png)

The dashboard uses the standard sidebar-and-table layout. Each review row shows:

- Resource name and type
- Partner
- Status (Draft or Complete)
- Overall alignment percentage
- Author
- Date created/updated

### Filtering

The sidebar provides filters for:

- **Status** -- Draft or Complete
- **Resource Type** -- Catalog course, External course, Webinar, Job aid, etc.
- **Partner** -- the learning partner associated with the resource
- **Author** -- who created the review

## Creating a Review

Navigate to **Resource Review > New Review** (or click "New Review" from the dashboard sidebar) to start a new review.

![Resource review create form showing the four-part structure](../screenshots/resource-reviews/resource-review-create.png)

The review form has four parts, all on a single page.

### Part 1 -- Overview

This section captures basic information about the resource:

- **Resource Type** -- select from Catalog Course, External Course, Webinar, Job Aid, Video, Podcast, or Other
- **Link to Course** (optional) -- select a course from the catalog to auto-fill fields. You can also pass `?courseid=` in the URL to pre-fill from a course page.
- **Resource Name** -- the name of the resource being reviewed
- **Partner** -- the learning partner or provider
- **Delivery Method** -- how the resource is delivered
- **Audience** -- who the resource is intended for
- **Topic** -- subject area
- **Duration** -- estimated time to complete
- **Learning Outcomes** -- what learners are expected to achieve (supports Markdown)
- **Notes** -- any additional context

When you link to a course from the catalog, the resource name, topic, audience, delivery method, and partner fields are automatically populated. This saves time and ensures consistency with the course record.

### Part 2 -- Priorities and Impact

This section evaluates the resource's strategic value:

- **Learning Metrics** -- how success is measured (completion rates, assessment scores, learner feedback, etc.)
- **Measurable Organizational Outcomes** -- what business results the learning is expected to drive
- **Current Measurement Baselines** -- existing data or benchmarks to compare against
- **Changing Workforce Skills** -- whether the resource supports emerging skill needs

All text fields support Markdown for formatting.

### Part 3 -- BCPS Principle Alignment

This is the core of the review. Evaluate the resource against each of the 7 BCPS learning principles:

1. **Place learners at the centre** -- does the resource prioritize the learner's needs, preferences, and context?
2. **Aligned with business priorities** -- does it connect to organizational goals and strategic direction?
3. **Available and just-in-time** -- is the resource accessible when learners need it, in a convenient format?
4. **Empower career growth** -- does it support learners' professional development and career progression?
5. **Promote connectedness** -- does it foster collaboration, community, or knowledge sharing?
6. **Anchor on established content** -- is it built on proven frameworks, evidence-based practices, or recognized standards?
7. **Encourage active reflection** -- does it prompt learners to think critically about what they have learned?

For each principle:

- Select **Yes**, **No**, or **Yes & No** to indicate alignment
- Provide **supporting context** explaining your assessment (supports Markdown)

After evaluating all 7 principles, set an **Overall Alignment Percentage**:

- **25%** -- minimal alignment
- **50%** -- partial alignment
- **75%** -- strong alignment
- **100%** -- full alignment

### Part 4 -- Continuous Improvement

This section identifies opportunities to improve the resource:

- **Accessibility** -- does the resource meet accessibility standards (WCAG, captioning, etc.)?
- **Missing Content** -- are there key competencies or topics that are not covered?
- **Risk Reduction** -- does the resource help mitigate organizational or compliance risks?
- **Audience Reach** -- how broadly is the resource used, and could it reach more learners?
- **Recommended Improvements** -- categorized as:
  - **Critical Updates** -- must be addressed to maintain quality or compliance
  - **If Time Allows** -- improvements that would be nice but are not urgent
- **Alternative Resources** -- what alternatives exist if this resource were discontinued?

### Saving

At the bottom of the form:

- **Save Draft** -- saves the review in Draft status. You can return to edit it later.
- **Mark Complete** -- saves and marks the review as Complete. Complete reviews are considered final assessments, though they can still be edited by the author or a superadmin.

## Viewing a Review

Click a review name in the dashboard to open the read-only view. The view displays all four parts of the review with Markdown content rendered to HTML.

The view page shows:

- Resource metadata (type, name, partner, delivery method, audience, topic)
- Principle alignment ratings with a visual indicator for each (Yes/No/Yes & No)
- Overall alignment percentage
- All text fields rendered with formatting
- Author and dates

## Editing a Review

Click **Edit** on a review to modify it. The edit form is identical to the create form, pre-populated with the existing values.

Reviews can be edited by:

- **The author** -- the person who created the review
- **Super users** -- administrators can edit any review

When editing, you can change the status between Draft and Complete.

## Access Control

- **Any authenticated user** can create reviews and view/edit their own
- **Super users** can view and edit all reviews
- The dashboard shows **all reviews** regardless of author (everyone can browse the full list)

There is no separate approval workflow for reviews -- the author marks their own review as Complete when they are satisfied with the assessment.

## Linking Reviews to Courses

Reviews can be linked to courses in the catalog in two ways:

1. **From the review form** -- select a course from the "Link to Course" dropdown during creation or editing
2. **From the course page** -- on a course detail page, click "New Review" to start a review pre-filled with that course's data (passes `?courseid=` in the URL)

The link is informational -- it connects the review to a course record for reference and auto-fills metadata. A course can have multiple reviews (e.g., reviewed at different times or by different people).

## Tips

- **Start with the Overview** and fill in what you know. You can save as Draft and return to complete the principles section later.
- **Be specific in principle assessments.** Rather than just selecting Yes or No, explain what about the resource does or does not align with the principle. This context is valuable for future reviewers.
- **Use the course link** when reviewing a catalog course. It saves time and ensures the review metadata matches the course record.
- **Review periodically.** Resources change over time -- a review from two years ago may no longer be accurate. Consider re-reviewing key resources annually.

## Cross-References

- Courses that can be linked to reviews are managed in the [Course Catalog](courses-and-classes.md)
- Review authors are people in the [People Directory](people-and-teams.md)
- The taxonomy used for topics, audiences, and delivery methods is managed in [Taxonomy Management](admin/taxonomy.md)
