# Analytics and Reports

This guide covers the dashboard, the analytics presentation dashboard, the Kepler server reference page, Snowplow analytics, and the video embedding guide. These pages provide data visibility, analytics integration, and production server information.

## Dashboard

The dashboard at `/index.php` is the landing page for the application. It provides a real-time overview of the branch's learning operations.

![Dashboard showing teams, classes, courses, and partner widgets](../screenshots/dashboard/dashboard.png)

The dashboard supports both light and dark color modes.

![Dashboard in dark mode](../screenshots/dashboard/dashboard-dark.png)

![Dashboard widget cards showing key metrics](../screenshots/dashboard/dashboard-widgets.png)

### Teams Widget

The top of the dashboard shows a card for each team:

- **Team name** and description
- **Member count**
- **Profile avatar grid** -- photos for people who have uploaded one, coloured initials for those who have not. The colour is consistent per person.
- **Hover** an avatar to see the person's name and job title
- **Directors** have a star indicator on their avatar
- Click a team card to navigate to the full team view

![Executive Director card with prominent placement on the dashboard](../screenshots/dashboard/dashboard-ed-card.png)

### Classes Widget

The classes section shows:

- **Upcoming classes** -- the next scheduled classes with course name, date, venue, and enrolment
- **Recent classes** -- classes that have recently concluded
- **12-month enrolment bar chart** -- a visual summary of enrolment trends over the past year, showing enrolled counts per month

### Courses Widget

The courses section displays:

- **Active/inactive course counts**
- **Upcoming class counts** across all courses
- **Topics with course counts** -- each topic shows how many active courses it contains
- **Delivery methods** -- breakdown by how courses are delivered
- **Audiences** -- breakdown by target learner group

### Partners and Platforms Widget

The bottom of the dashboard shows:

- **Learning partners** with course counts -- how many courses each partner is associated with
- **Platforms** with course counts -- how many courses are hosted on each platform (ELM, Moodle, etc.)

### Global Search

A search bar on the dashboard provides quick access to the [global search](admin/search.md), searching across courses, people, and classes using full-text search.

![Global search bar on the dashboard](../screenshots/dashboard/dashboard-search.png)

## Analytics Presentation Dashboard

The presentation dashboard at `/bythenumbers.php` provides a full-screen, scroll-snap view designed for sharing in meetings or presentations. It transforms the application's data into a visually engaging format suitable for projecting on a screen or sharing during a Teams call.

### Navigating the Dashboard

Navigate between slides by:

- **Scrolling** -- each slide snaps into place
- **Keyboard arrows** -- up/down or left/right to move between slides
- The slides fill the viewport, creating a presentation-like experience

### Slides

The presentation includes the following slides:

**Course and Class Totals**
- Active and inactive course counts
- Total classes with upcoming count
- Visual breakdown of status distribution

**Team Members**
- Each team with member count and initials avatars
- Shows the organizational structure at a glance

**12-Month Enrolment Trend**
- Bar chart showing monthly enrolment numbers over the past year
- Useful for identifying seasonal patterns and trends

**Word Clouds**
- **Topics** -- sized by course count, each term links to the filtered course catalog
- **Delivery Methods** -- sized by course count, with links
- **Audiences** -- sized by course count, with links
- **Partners** -- sized by course count, with links
- **Platforms** -- sized by course count, with links

Each term in the word clouds is a link that navigates to the course catalog pre-filtered to that term. This makes the dashboard interactive during presentations -- click a topic to show the audience which courses fall under it.

### Use Cases

- **Branch meetings** -- show the team an overview of learning operations
- **Executive briefings** -- provide quick metrics without navigating through multiple pages
- **Planning sessions** -- use enrolment trends and topic distributions to inform decisions
- **Onboarding** -- give new team members a visual overview of what the branch manages

## Kepler Server

The [Kepler guide](kepler.md) provides reference information for the production KEPLER Windows server including drive mapping, access requests, and the Snowplow analytics code snippet.

The page shows:

- **Server access details** -- how to connect to the server (RDP, credentials, network requirements)
- **Connection instructions** -- step-by-step guide for accessing the server
- **People with Kepler access** -- a list of staff who have the `kepler` flag set on their people record, showing who currently has server access
- **iStore designees** -- people authorized to make procurement requests
- **Designee management** -- add or remove designees (superadmin)

This page is useful for quickly checking who has access to the production server without needing to look up individual records.

## Snowplow Analytics

The Snowplow page at `/documentation/snowplow.php` documents the GDX Analytics integration for tracking user behaviour on the LearningHUB website.

The page covers:

- **What Snowplow tracks** -- page views, user events, and engagement metrics
- **How to access GDX dashboards** -- links and instructions for viewing analytics data
- **JavaScript snippet** -- the tracking code that needs to be included on LearningHUB pages for analytics collection
- **Links to BC Government analytics resources** -- documentation and support contacts for the GDX Analytics platform

This is a reference page for developers and content managers who need to implement or understand the analytics integration.

## Video Embedding Guide

The video embedding guide at `/documentation/video-embedding-guide.php` provides step-by-step instructions for hosting and embedding video content in courses.

The guide covers:

- **Hosting video files on the Kepler server** -- where to place video files, naming conventions, and file format requirements
- **Embedding videos in course content** -- HTML markup for the `<video>` element with proper attributes
- **Adding caption/subtitle files** -- how to create and link WebVTT (.vtt) caption files for accessibility
- **Setting poster frame images** -- providing a thumbnail image that displays before the video plays
- **Responsive video containers** -- CSS patterns for making videos resize properly across screen sizes

This guide is aimed at content developers who need to add video to learning materials hosted on the Kepler server.

## Data Sources

The metrics and visualizations across the dashboard and analytics pages draw from:

- **Course and class data** -- imported via [Data Sync](data-sync.md) from ELM
- **People and team data** -- maintained through the [People Directory](people-and-teams.md) and demographic API audit
- **Enrolment numbers** -- updated via [Enrolment Sync](data-sync.md)
- **Taxonomy terms** -- managed in [Taxonomy Management](admin/taxonomy.md)

All metrics update in real time as the underlying data changes. There is no caching layer -- each page load queries the database for current values.

## Cross-References

- Course data shown on the dashboard comes from the [Course Catalog](courses-and-classes.md)
- Team membership displayed in widgets is managed in [People and Teams](people-and-teams.md)
- Enrolment data is imported through [Data Sync](data-sync.md)
- The global search is documented in [Global Search](admin/search.md)
