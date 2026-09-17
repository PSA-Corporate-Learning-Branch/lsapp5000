# Saved Queries

Open **Admin > Saved Queries** to create and run reusable read-only SQL reports. This feature is superuser-only.

## Creating a Query

1. Select **New Query**.
2. Enter a name and optional description.
3. Write a `SELECT` or `WITH` query in the SQL editor.
4. Add parameters with `{parameter_name}` syntax.
5. Save the query. LSApp validates and test-runs it before saving.

The CodeMirror editor provides SQL highlighting, bracket matching, and `Ctrl`+`Space` autocomplete. Select a table or column in the schema browser to insert it at the cursor.

## Available Databases

The schema browser includes:

- the main LSApp database, using unqualified table names such as `courses`
- the surveys database, using names such as `surveys.responses`
- the content-inventory database, using names such as `ci.files`
- the newsletter database, using names such as `newsletters.subscriptions` and `newsletters.subscription_history`

The secondary databases appear only when their files are available. Cross-database joins are supported.

For example, to count current subscribers for each newsletter:

```sql
SELECT n.id, n.name, COUNT(s.id) AS active_subscribers
FROM newsletters.newsletters AS n
LEFT JOIN newsletters.subscriptions AS s
    ON s.newsletter_id = n.id AND s.status = 'active'
GROUP BY n.id, n.name
ORDER BY n.name
```

## Parameters

Each detected parameter can be configured as text, a dropdown, or a date. You can set its label, default value, and dropdown options.

```sql
SELECT course_id, course_name, status
FROM courses
WHERE status = {status}
ORDER BY course_name
```

## Running and Exporting

Open a saved query, enter any parameters, and select **Run Query**. The page shows up to 1,000 rows and reports when the display is truncated.

Use **CSV** or **Excel** to export the full result set. Saved-query CSV output can also be attached to newsletter sends; the query runs at send time so the attachment uses current data.

## Security

Saved queries are restricted to one `SELECT` or `WITH` statement. Write keywords and multiple statements are rejected, parameters are bound rather than interpolated, and execution uses a read-only SQLite connection or `PRAGMA query_only` fallback.

## Related

- [Newsletter Emailer](../newsletter-emailer.md)
- [Database Schema](../../reference/schema.md)
