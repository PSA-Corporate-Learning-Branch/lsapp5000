# Saved Queries

Navigate to **Admin > Saved Queries** to create, save, and run SQL queries against the database. This is restricted to super users (level 2).

![Saved queries list with search](../../screenshots/saved-queries/saved-queries.png)

## Security

Saved queries execute against a **read-only** database connection. Three layers of protection prevent data modification:

1. SQLite opens the database with `?mode=ro`, rejecting writes at the engine level
2. A server-side validator rejects non-SELECT statements
3. Queries are test-run before saving, catching syntax errors early

## Creating a Query

Navigate to **New Query** to create a saved query.

![Create saved query with SQL editor and parameter configuration](../../screenshots/saved-queries/saved-query-create.png)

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

## Running a Query

1. Click **Run** on any saved query
2. If the query has parameters, fill in the form and click **Run Query**
3. Results display in a table (capped at 1,000 rows for display)
4. Click **Export CSV** to download the full result set without the display cap

The **View SQL** toggle shows the underlying query for reference.

## CSV Export

Click **Export CSV** on the run page. The CSV includes a UTF-8 BOM for Excel compatibility, column headers from the query's SELECT columns, and all matching rows (no display cap). Filename format: `{query_name}_{date}.csv`.

## Newsletter Integration

Saved query CSV output can be attached to newsletter emails. When composing a newsletter send, select a saved query from the attachment dropdown. The query runs at send time for fresh data. See [Newsletter Emailer](../newsletter-emailer.md) for details.
