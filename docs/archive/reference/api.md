> **Archived (July 2026).** This REST API was retired — nothing is served at `/api/` any more, and the endpoints below no longer exist. The document is kept for historical reference only. The `api_tokens` and `api_rate_limits` tables are not part of the canonical schema (`database/schema.sql`); where they linger in an older database they are inert.

# API Reference

LSApp exposes a REST API at `/api/` for programmatic access to all application data. Every endpoint returns JSON and requires authentication.

## Authentication

Two authentication methods are supported:

### Bearer Token (Programmatic Access)

Create a token via `POST /api/tokens.php`, then include it in every request:

```
Authorization: Bearer <token>
```

Tokens are tied to a person's IDIR. The plaintext is shown once at creation and never stored (the database holds a SHA-256 hash). Tokens can have expiry dates and custom rate limits.

Rate limiting: 60 requests per minute per token by default (configurable). Returns `429 Too Many Requests` with a `Retry-After: 60` header when exceeded.

### Browser Session (IDIR)

If the web server sets `REMOTE_USER` (standard IDIR authentication), the API uses the existing session. State-changing methods (POST, PUT, PATCH, DELETE) require a CSRF token:

```
X-CSRF-Token: <token>
```

The CSRF token is available as `window.csrfToken` on any authenticated page.

## Response Format

### Success

```json
{
    "data": { ... }
}
```

### Paginated List

```json
{
    "data": [ ... ],
    "meta": {
        "total": 378,
        "page": 1,
        "per_page": 25,
        "total_pages": 16
    }
}
```

### Error

```json
{
    "error": {
        "message": "Course not found",
        "status": 404
    }
}
```

HTTP status codes: `200` success, `201` created, `400` bad request, `401` unauthenticated, `403` forbidden, `404` not found, `405` method not allowed, `409` conflict, `422` unprocessable, `429` rate limited.

## Pagination

All list endpoints support:

| Parameter | Default | Max | Description |
|-----------|---------|-----|-------------|
| `page` | 1 | — | Page number |
| `per_page` | 25 | 100 | Results per page |

## Sorting

Many endpoints support `?sort=<field>&order=asc|desc`. Allowed sort fields are documented per endpoint. Default order is ASC.

## Filtering

Equality filters use `?field=value`. Array filters use bracket syntax: `?status[]=Active&status[]=Inactive`.

---

## Endpoints

### Discovery

| Method | Path | Description |
|--------|------|-------------|
| GET | `/api/index.php` | Lists all available endpoints with methods and descriptions |

### Token Management

| Method | Path | Description |
|--------|------|-------------|
| GET | `/api/tokens.php` | List your tokens (superadmin sees all) |
| POST | `/api/tokens.php` | Create token. Body: `{"name": "...", "expires_at": "...", "rate_limit": 60}`. Returns plaintext once. |
| DELETE | `/api/tokens.php?id=X` | Revoke a token |

---

### Courses

Full CRUD with full-text search (FTS5).

| Method | Path | Description |
|--------|------|-------------|
| GET | `/api/courses.php` | List courses (paginated) |
| GET | `/api/courses.php?id=X` | Single course with people and development partners |
| POST | `/api/courses.php` | Create course (superadmin) |
| PUT | `/api/courses.php?id=X` | Update course fields (superadmin) |
| DELETE | `/api/courses.php?id=X` | Deactivate course (sets Status=Inactive, superadmin) |

**Filters:** `search` (FTS5), `status[]`, `topics[]`, `audiences[]`, `delivery[]`, `partner[]`, `platform[]`, `hub_include`

**Sort:** `name`, `method`, `topics`, `audience`, `status`, `partner`. When `search` is used, results are sorted by relevance.

### Classes

| Method | Path | Description |
|--------|------|-------------|
| GET | `/api/classes.php` | List classes (paginated) |
| GET | `/api/classes.php?id=X` | Single class with course and venue names |
| POST | `/api/classes.php` | Create class (auto-generated ClassID) |
| PUT | `/api/classes.php?id=X` | Update class (superadmin) |
| DELETE | `/api/classes.php?id=X` | Cancel class (sets Status=Cancelled, superadmin) |

**Filters:** `course_id`, `status`, `venue_id`, `delivery_method`, `city`, `date_from`, `date_to`, `upcoming` (flag)

**Sort:** `date` (default), `venue`, `course`

### People

| Method | Path | Description |
|--------|------|-------------|
| GET | `/api/people.php` | List people (paginated, default: Active) |
| GET | `/api/people.php?id=IDIR` | Single person with courses and function assignments |
| PUT | `/api/people.php?id=IDIR` | Update person (self-edit or superadmin) |

**Filters:** `role`, `status`, `search`

**Sort:** `name` (default), `idir`, `title`, `role`

**Access control:** Non-superadmins can only update their own profile. Superadmins can additionally change `Status`, `Role`, `Director`, `Super`.

### Venues

| Method | Path | Description |
|--------|------|-------------|
| GET | `/api/venues.php` | List venues (paginated) |
| GET | `/api/venues.php?id=X` | Single venue with upcoming classes |
| POST | `/api/venues.php` | Create venue (superadmin) |
| PUT | `/api/venues.php?id=X` | Update venue (superadmin) |

**Filters:** `city`, `active`, `search`

`active` accepts `1`/`0` (preferred), or legacy strings `TRUE`/`FALSE`/`yes`/`no`/`active`/`inactive` (case-insensitive). Stored as INTEGER 0/1. The same shape applies to the `Active` field in POST/PATCH bodies.

**Sort:** `name` (default), `city`

### Teams

| Method | Path | Description |
|--------|------|-------------|
| GET | `/api/teams.php` | List all teams with member counts |
| GET | `/api/teams.php?id=X` | Single team with full member list |
| POST | `/api/teams.php` | Create team (superadmin) |
| PUT | `/api/teams.php?id=X` | Update team (superadmin) |
| DELETE | `/api/teams.php?id=X` | Delete team (superadmin, blocked if members exist) |

**Filters:** `is_branch` (0 or 1)

---

### Taxonomies

Topics, audiences, and delivery methods share the same API pattern. All return `course_count` on list. Create/update/delete require superadmin. Delete is blocked if the taxonomy is linked to courses.

| Method | Path | Description |
|--------|------|-------------|
| GET | `/api/topics.php` | List topics with course counts |
| GET | `/api/topics.php?id=X` | Single topic |
| POST | `/api/topics.php` | Create topic (superadmin) |
| PUT | `/api/topics.php?id=X` | Update topic (superadmin) |
| DELETE | `/api/topics.php?id=X` | Delete topic (superadmin) |

Same pattern for `/api/audiences.php` and `/api/delivery-methods.php`.

**Fields:** `name`, `description`, `slug`, `display_order`

---

### Partners

| Method | Path | Description |
|--------|------|-------------|
| GET | `/api/partners.php` | List partners with course counts |
| GET | `/api/partners.php?id=X` | Single partner with contacts and course count |
| PUT | `/api/partners.php?id=X` | Update partner (superadmin) |

**Filters:** `status`, `search`

### Development Partners

| Method | Path | Description |
|--------|------|-------------|
| GET | `/api/development-partners.php` | List development partners |
| GET | `/api/development-partners.php?id=X` | Single partner with linked courses |
| POST | `/api/development-partners.php` | Create (superadmin) |
| PUT | `/api/development-partners.php?id=X` | Update (superadmin) |
| DELETE | `/api/development-partners.php?id=X` | Delete (superadmin, cascades course links) |

**Filters:** `status`, `type`, `search`

---

### Course Change Requests

| Method | Path | Description |
|--------|------|-------------|
| GET | `/api/course-changes.php` | List change requests (paginated) |
| GET | `/api/course-changes.php?id=X` | Single request with comments, timeline, files, links |
| GET | `/api/course-changes.php?id=X&sub=comments` | Comments only |
| GET | `/api/course-changes.php?id=X&sub=timeline` | Timeline only |
| GET | `/api/course-changes.php?id=X&sub=files` | Files only |
| GET | `/api/course-changes.php?id=X&sub=links` | Links only |
| POST | `/api/course-changes.php` | Create change request (auto ID: CHG-...) |
| POST | `/api/course-changes.php?id=X&sub=comments` | Add comment |
| PUT | `/api/course-changes.php?id=X` | Update fields |

**Filters:** `category`, `progress`, `approval_status`, `assign_to`, `course_id`, `urgent`

**Sort:** `date_created` (default), `progress`, `category`

### Resource Reviews

| Method | Path | Description |
|--------|------|-------------|
| GET | `/api/resource-reviews.php` | List reviews (own only, superadmin sees all) |
| GET | `/api/resource-reviews.php?id=X` | Single review |
| POST | `/api/resource-reviews.php` | Create review |
| PUT | `/api/resource-reviews.php?id=X` | Update review (owner or superadmin) |
| DELETE | `/api/resource-reviews.php?id=X` | Delete review (owner or superadmin) |

**Filters:** `status`, `resource_type`, `course_id`

### Saved Queries (Superadmin)

| Method | Path | Description |
|--------|------|-------------|
| GET | `/api/saved-queries.php` | List saved queries |
| GET | `/api/saved-queries.php?id=X` | Single query definition |
| GET | `/api/saved-queries.php?id=X&run=1` | Execute query (pass params as query string) |
| POST | `/api/saved-queries.php` | Create query (validates SELECT-only) |
| PUT | `/api/saved-queries.php?id=X` | Update query |
| DELETE | `/api/saved-queries.php?id=X` | Delete query |

Queries execute against a **read-only** database connection. Only SELECT statements are accepted. Parameters use `{name}` placeholders in SQL, passed as query string params when running.

---

### Email Templates (Superadmin)

| Method | Path | Description |
|--------|------|-------------|
| GET | `/api/email-templates.php` | List all templates |
| GET | `/api/email-templates.php?id=X` | Single template (by id or slug) |
| PUT | `/api/email-templates.php?id=X` | Update template |

### Access Requests

| Method | Path | Description |
|--------|------|-------------|
| GET | `/api/access-requests.php` | List requests |
| GET | `/api/access-requests.php?id=X` | Single request |
| PUT | `/api/access-requests.php?id=X` | Approve or deny (superadmin). Body: `{"status": "Approved"}` |

**Filters:** `status` (Pending, Approved, Denied)

### Audit Log (Read-only)

| Method | Path | Description |
|--------|------|-------------|
| GET | `/api/audit-log.php` | Paginated audit log |

**Filters:** `entity_type`, `entity_id`, `actor`, `action`, `date_from`, `date_to`

### App Settings (Superadmin)

| Method | Path | Description |
|--------|------|-------------|
| GET | `/api/settings.php` | List settings (encrypted values masked) |
| GET | `/api/settings.php?id=key` | Get single setting |
| PUT | `/api/settings.php?id=key` | Set value. Body: `{"value": "..."}` |
| DELETE | `/api/settings.php?id=key` | Delete setting |

### Sync (Superadmin)

| Method | Path | Description |
|--------|------|-------------|
| GET | `/api/sync.php` | List recent sync runs (paginated) |
| GET | `/api/sync.php?id=X` | Single sync run with course-level changes |
| GET | `/api/sync.php?action=status` | Current file status (which CSVs are uploaded) |

### Newsletters (Superadmin)

Uses a separate SQLite database (`newsletters.db`).

| Method | Path | Description |
|--------|------|-------------|
| GET | `/api/newsletters.php` | List newsletters with subscriber counts |
| GET | `/api/newsletters.php?id=X` | Single newsletter with counts |
| GET | `/api/newsletters.php?id=X&sub=subscribers` | Paginated subscriber list |

**Subscriber filters:** `status` (active, unsubscribed)

### Search

| Method | Path | Description |
|--------|------|-------------|
| GET | `/api/search.php?q=term` | Cross-entity search |

Searches courses (FTS5 with LIKE fallback), people (LIKE on name/IDIR/email), and classes (LIKE on course name/class ID/item code). Returns grouped results:

```json
{
    "data": {
        "query": "leadership",
        "results": {
            "courses": [...],
            "people": [...],
            "classes": [...]
        },
        "counts": {
            "courses": 12,
            "people": 3,
            "classes": 8
        }
    }
}
```

**Parameters:** `q` (required), `limit` (default 20, max 50)

---

## Setup

### Migration

```bash
php tools/migrate_api_tokens.php
```

Creates `api_tokens` and `api_rate_limits` tables.

### Creating Your First Token

From the browser (as an authenticated superadmin), POST to the tokens endpoint:

```bash
curl -X POST http://localhost:8383/lsapp/api/tokens.php \
  -H "Content-Type: application/json" \
  -d '{"name": "my-script"}'
```

The response includes the plaintext token once. Store it securely.

### Testing

```bash
# List courses
curl -H "Authorization: Bearer <token>" \
  "http://localhost:8383/lsapp/api/courses.php?status=Active&per_page=5"

# Search
curl -H "Authorization: Bearer <token>" \
  "http://localhost:8383/lsapp/api/search.php?q=leadership"

# Get team with members
curl -H "Authorization: Bearer <token>" \
  "http://localhost:8383/lsapp/api/teams.php?id=Operations"
```

## Architecture

The API uses per-entity PHP files (`api/courses.php`, `api/classes.php`, etc.) following the same file-based routing pattern as the rest of the application. No external dependencies or URL rewriting required.

See [API Architecture Assessment](../assessments/overall-technical/api-architecture.md) for the full evaluation of three approaches and the rationale for this design.
