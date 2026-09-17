# Saved Queries

The saved queries tool lets superadmins write, save, and run SQL SELECT queries against the application database. Results can be viewed in the browser, exported as CSV, or attached to newsletter sends.

## Overview

- **Read-only** — queries run on a separate read-only database connection enforced at the SQLite engine level
- **Parameterized** — queries can include `{param_name}` placeholders that become form inputs at run time
- **Audited** — all create, update, and delete operations are logged via audit triggers
- **Integrated** — saved query results can be attached as CSV files to newsletter emails

## Security

Three layers of protection ensure saved queries cannot modify data:

1. **SQLite read-only connection** — the query runner opens the database with `?mode=ro` in the URI, which makes SQLite reject any write operation at the engine level
2. **SQL validation** — a server-side validator rejects statements that don't start with `SELECT` or `WITH`, contain write keywords (`INSERT`, `UPDATE`, `DELETE`, `DROP`, `ALTER`, `CREATE`, `PRAGMA`, etc.), or contain multiple statements (semicolons)
3. **Test execution** — queries are test-run against the read-only connection before saving, catching syntax errors early
4. **Access control** — all pages require superadmin access (`requireAuth(true)`)

## Creating a Query

1. Navigate to **Admin > Saved Queries > New Query**
2. Enter a name and optional description
3. Write the SQL using `{param_name}` syntax for any values that should be configurable at run time:

```sql
SELECT Name, Email, Title, Role
FROM people
WHERE Status = {status}
  AND Role = {team}
ORDER BY Name
```

4. On save, the system auto-detects parameters from the SQL and shows configuration fields for each:
   - **Label** — human-readable name shown on the run form
   - **Type** — `text` (free input), `select` (dropdown), or `date` (date picker)
   - **Default** — pre-filled value
   - **Options** — for dropdowns, one option per line

5. The query is validated (SELECT-only) and test-run before saving. SQL errors are shown immediately.

## Running a Query

1. From the query list, click **Run** on any saved query
2. If the query has parameters, fill in the form and click **Run Query**
3. Results display in a table (capped at 1,000 rows for display, with a notice if truncated)
4. Click **Export CSV** to download the full result set without the display cap

The **View SQL** toggle shows the underlying query for reference.

## CSV Export

Click **Export CSV** on the run page or in the query list. The CSV includes:
- UTF-8 BOM for Excel compatibility
- Column headers from the query's SELECT columns
- All matching rows (no display cap)
- Filename: `{query_name}_{date}.csv`

## Newsletter Integration

The newsletter database is also available read-only in the schema browser and SQL
autocomplete. Use qualified names such as `newsletters.subscriptions`,
`newsletters.subscription_history`, and `newsletters.newsletters`. These work in
saved reports, cross-database joins, CSV/XLSX exports, and scheduled attachments.

When composing a newsletter send, you can optionally attach CSV output from a saved query:

1. On the **Send Newsletter** page, select a saved query from the **Attach Query Results** dropdown
2. If the query has parameters, fill them in (the form re-submits to show parameter fields since there's no JavaScript)
3. Click **Preview** to see the attachment filename and confirm
4. Click **Send** — the query runs at send time for fresh data, and the CSV is attached to each outgoing email

The attachment is stored as base64-encoded CSV on each email queue row and passed to the CHES API as a standard email attachment.

### Key Files

| File | Purpose |
|------|---------|
| `queries/index.php` | Dashboard — list, search, delete saved queries |
| `queries/create.php` | New query form with parameter detection |
| `queries/edit.php` | Edit existing query |
| `queries/run.php` | Execute query, parameter form, results table |
| `queries/export_csv.php` | CSV download endpoint |
| `queries/controller.php` | POST handler — create, update, delete with validation |
| `queries/includes/query_helpers.php` | Read-only DB, SQL validation, param extraction, CSV generation |
| `tools/migrate_saved_queries.php` | Migration — creates table, triggers, newsletter DB columns |

### Database Table

**`saved_queries`** (in `course_management.db`)

| Column | Description |
|--------|-------------|
| `name` | Human-readable query name |
| `description` | Optional description |
| `sql_text` | The SQL SELECT query with `{param}` placeholders |
| `parameters_json` | JSON array of parameter definitions (name, label, type, default, options) |
| `created_by` | IDIR of creator |
| `updated_by` | IDIR of last editor |
| `created_at`, `updated_at` | Timestamps |

### Parameter Syntax

| Syntax | Example | Notes |
|--------|---------|-------|
| `{name}` | `WHERE Status = {status}` | Replaced with `:name` PDO parameter at runtime |
| Identifiers | `[a-zA-Z_][a-zA-Z0-9_]*` | Letters, numbers, underscores |
| Multiple uses | `{status}` used twice | Bound once, applied to all occurrences |

### Example Queries

**Active people by team:**
```sql
SELECT Name, Email, Title
FROM people
WHERE Status = 'Active' AND Role = {team}
ORDER BY Name
```

**Courses with upcoming classes:**
```sql
SELECT c.CourseName, c.CourseShort, cl.ClassDate, cl.Enrolled
FROM courses c
JOIN classes cl ON cl.CourseID = c.CourseID
WHERE cl.ClassDate >= {start_date}
ORDER BY cl.ClassDate
```

**All email addresses for a newsletter report:**
```sql
SELECT p.Name, p.Email, p.Title, p.Role, t.name AS Team
FROM people p
LEFT JOIN teams t ON t.id = p.Role
WHERE p.Status = 'Active'
ORDER BY t.name, p.Name
```

### Migration

```bash
php tools/migrate_saved_queries.php
```

This creates the `saved_queries` table with audit triggers and adds attachment columns (`query_id`, `query_params_json`, `attachment_filename`, `attachment_csv`) to the newsletter `email_campaigns` table, and (`attachment_filename`, `attachment_base64`) to the `email_queue` table.
