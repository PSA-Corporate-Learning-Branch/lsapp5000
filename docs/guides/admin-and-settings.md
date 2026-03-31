# Admin and Settings

This guide covers the admin dashboard, application settings, taxonomy management, the audit log, saved queries, and global search. These are the system administration tools used to configure and monitor the application.

## Admin Dashboard

Navigate to **Admin** to see the superadmin dashboard.

![Admin dashboard showing pending items and system status](../screenshots/admin-dashboard.png)

The admin dashboard provides a centralized view of items needing attention:

- **Requested classes** -- class requests awaiting review
- **Pending changes** -- open change requests that have not been acted on
- **Unassigned classes** -- classes without a facilitator assignment
- **Access requests** -- pending user onboarding requests
- **Quick links** -- to settings, taxonomy management, email templates, audit log, saved queries, and other admin tools

This page is restricted to superadmins.

## Application Settings

Navigate to **Admin > Settings** to configure system integrations.

![Settings hub with configuration options](../screenshots/settings.png)

The settings hub links to each configuration area.

### Demographic API

The demographic API connection is used for:

- **Onboarding** -- looking up new users when they first access the application
- **People audit** -- keeping staff profiles current (see [People and Teams](people-and-teams.md))
- **Newsletter subscriber audit** -- verifying subscriber email addresses (see [Newsletter Emailer](newsletter-emailer.md))

Configuration requires:

1. **API URL** -- the base URL of the PSA Analytics employee demographic OData endpoint
2. **API Token** -- the `x-cdata-authtoken` value for authentication

The token is stored encrypted in the database using libsodium. Encryption requires the `LSAPP_ENCRYPTION_KEY` environment variable to be set. If it is not configured, the settings page displays a warning with instructions for generating a key:

```bash
php -r "echo base64_encode(random_bytes(32));"
```

**Test Connection** allows you to verify the API is working by looking up a known IDIR. Enter an IDIR and click Test to see whether the API returns employee data.

### CHES Email

The CHES (Common Hosted Email Service) connection is used for all outbound email -- both event-driven notifications and newsletter campaigns.

Configuration requires:

1. **Token Endpoint** -- the OAuth2 token URL for authentication
2. **API Base URL** -- the CHES API endpoint
3. **Client ID** -- the OAuth2 client identifier
4. **Client Secret** -- stored encrypted using the same libsodium mechanism as the demographic API token

**Test Connection** sends a test email to your address to verify the integration is working end-to-end. This confirms that OAuth2 authentication succeeds and the CHES API accepts email submissions.

For details on email templates and notifications, see [Auto Email System](auto-email-system.md). For newsletters and campaigns, see [Newsletter Emailer](newsletter-emailer.md).

## Taxonomy Management

Navigate to **Admin > Taxonomy** to manage the three taxonomies used for course categorization.

![Taxonomy management page with topics, audiences, and delivery methods](../screenshots/taxonomy.png)

The three taxonomies are:

- **Topics** -- subject areas (e.g., "Diversity & Inclusion", "Leadership", "Technology")
- **Audiences** -- target learner groups (e.g., "All Employees", "People Leaders", "Senior Leaders")
- **Delivery Methods** -- how courses are delivered (e.g., "Classroom", "eLearning", "Blended", "Webinar")

Each taxonomy term has:

| Field | Description |
|-------|-------------|
| Name | Display name shown in dropdowns and filters |
| Description | Explanation of what the term covers |
| Slug | URL-friendly identifier (auto-generated from name) |
| Display Order | Controls the order terms appear in dropdowns and filter lists |

Superadmins can:

- **Add** new terms with name, description, and display order
- **Edit** existing terms
- **Reorder** terms by changing display order values
- **Delete** terms (only if no courses are using them)

Taxonomy changes take effect immediately across the application -- all course filter dropdowns, the course edit form, and the catalog sidebar reflect the current taxonomy terms.

## Audit Log

Navigate to **Admin > Audit Log** to browse the complete change history.

![Audit log with entity type and date filters](../screenshots/audit-log.png)

All database changes are automatically tracked via SQLite triggers on business tables (INSERT, UPDATE, DELETE). The audit log is append-only and cannot be modified through the application.

### Filtering

- **Entity type** -- filter by what was changed: people, courses, classes, teams, partners, change requests, etc.
- **Actor** -- filter by who made the change (IDIR)
- **Date range** -- from and to date

### What Each Entry Shows

- **Event type** -- INSERT, UPDATE, or DELETE
- **Entity type and ID** -- what was changed (e.g., "course #142")
- **Actor** -- who made the change (IDIR) and from what IP address
- **Timestamp**
- **For updates** -- a JSON diff showing old and new values for each changed field
- **For inserts** -- a full snapshot of the new row
- **For deletes** -- a full snapshot of the deleted row

### Practical Uses

- **Investigating unexpected changes** -- filter by entity type and date to find who changed what
- **Verifying sync results** -- after a data sync, check the audit log for the sync actor to see all changes made
- **Compliance and accountability** -- the audit trail provides a permanent record of who did what and when
- **Troubleshooting** -- if a record looks wrong, check the audit log to see what changed and when

## Saved Queries

Navigate to **Admin > Saved Queries** to create, save, and run SQL queries against the database.

![Saved queries list with search](../screenshots/saved-queries.png)

### Security

Saved queries execute against a **read-only** database connection. Three layers of protection prevent data modification:

1. SQLite opens the database with `?mode=ro`, rejecting writes at the engine level
2. A server-side validator rejects non-SELECT statements
3. Queries are test-run before saving, catching syntax errors early

Access is restricted to superadmins.

### Creating a Query

Navigate to **New Query** to create a saved query.

![Create saved query with SQL editor and parameter configuration](../screenshots/saved-query-create.png)

1. Enter a **name** and optional **description**
2. Write the **SQL** using `{param_name}` syntax for configurable values:

   ```sql
   SELECT Name, Email, Title, Role
   FROM people
   WHERE Status = {status}
     AND Role = {team}
   ORDER BY Name
   ```

3. On save, the system auto-detects parameters and shows configuration for each:
   - **Label** -- human-readable name shown on the run form
   - **Type** -- text (free input), select (dropdown), or date (date picker)
   - **Default** -- pre-filled value
   - **Options** -- for dropdowns, one option per line

4. The query is validated and test-run before saving. SQL errors are shown immediately.

### Running a Query

1. Click **Run** on any saved query
2. If the query has parameters, fill in the form and click **Run Query**
3. Results display in a table (capped at 1,000 rows for display)
4. Click **Export CSV** to download the full result set without the display cap

The **View SQL** toggle shows the underlying query for reference.

### CSV Export

Click **Export CSV** on the run page. The CSV includes a UTF-8 BOM for Excel compatibility, column headers from the query's SELECT columns, and all matching rows (no display cap). Filename format: `{query_name}_{date}.csv`.

### Newsletter Integration

Saved query CSV output can be attached to newsletter emails. When composing a newsletter send, select a saved query from the attachment dropdown. The query runs at send time for fresh data. See [Newsletter Emailer](newsletter-emailer.md) for details.

## Global Search

The global search at `/search.php` uses SQLite FTS5 full-text search to find results across courses, people, and classes.

![Search results showing matches across courses, people, and classes](../screenshots/search-results.png)

Access search from:

- The **search bar** on the dashboard
- Direct navigation to `/search.php`

### How Search Works

- Results are ranked by **BM25 relevance** -- the most relevant matches appear first
- Search works across **course names, descriptions, topics, and keywords**; **people names and IDIRs**; and **class details**
- Results are grouped by type (courses, people, classes) with counts
- Click any result to navigate to the detail page

### Tips for Effective Searching

- **Use specific terms** -- "leadership development" will return more relevant results than "learning"
- **Try different variations** -- if a name search does not find results, try the IDIR or a partial name
- **Clear filters first** -- if searching from the course catalog, clear any active filters before searching to avoid confusion about which filters are applied

## Onboarding and Access Requests

### How Onboarding Works

When a user authenticates with their IDIR but does not yet have an account in the system, they are automatically redirected to an onboarding page. The page queries the demographic API to look up their name, email, position, organization, division, and branch.

### Corporate Learning Staff

Users whose `level2_division` is **Corporate Learning** are automatically approved. Their account is created immediately and they are redirected into the application. Their team assignment is set automatically based on their branch (see [People and Teams](people-and-teams.md)).

### Other Users

Users from other divisions see their profile information and can click **Request Access**. Their request appears on the People page where any authenticated user can approve or deny it.

### When the API is Not Configured

If the demographic API credentials have not been set up in Settings, users who are not in the system see a fallback message directing them to contact the Corporate Learning team.

## Cross-References

- Course taxonomy is used throughout the [Course Catalog](courses-and-classes.md)
- The demographic API powers the people audit in [People and Teams](people-and-teams.md)
- CHES email powers automatic notifications in [Auto Email System](auto-email-system.md) and newsletter campaigns in [Newsletter Emailer](newsletter-emailer.md)
- Saved queries integrate with newsletter sending in [Newsletter Emailer](newsletter-emailer.md)
- Audit log entries are generated by all changes across the application, including [Data Sync](data-sync.md) and [Change Requests](change-requests.md)
