# Open Access Reference

This reference covers the public open-access course surface and its admin control page.

## Scope

Open access consists of:

- the public-facing course page at `/openaccess/`
- the admin control surface at `/open-access-code-manager.php`
- app settings storing the shared access code and its history

## Main Pages

| Surface | Purpose |
|---------|---------|
| `openaccess/index.php` | Public course page protected by shared access code |
| `open-access-code-manager.php` | Admin UI to rotate and restore the shared code |

## Access Model

- `openaccess/index.php` is public but code-gated
- `open-access-code-manager.php` requires admin access

## Access Control Model

The public page in [openaccess/index.php](https://github.com/PSA-Corporate-Learning-Branch/lsapp5000/blob/main/openaccess/index.php#L1) validates:

1. `accesscode` query parameter
2. stored app setting `open_access_code`
3. course slug match
4. course opt-in flag via `OpenAccessOptin`

If the code is missing or wrong, the page returns `403`.
If the course is missing or not opted in, the page returns `404`.

## Data Dependencies

App settings used:

- `open_access_code`
- `open_access_code_created`
- `open_access_code_created_by`
- `open_access_code_history`

Course/class data used by the public page:

- `courses.CourseShort`
- `courses.CourseDescription`
- `courses.PreWork`
- `courses.OpenAccessOptin`
- future active rows in `classes`

## Admin Control Behavior

The control page in [open-access-code-manager.php](https://github.com/PSA-Corporate-Learning-Branch/lsapp5000/blob/main/open-access-code-manager.php#L1):

- rotates the current code
- archives prior values in history JSON
- allows restoring archived codes
- lists all courses currently opted into open access

Current code generation uses `random_int()` over a restricted alphabet to avoid ambiguous characters.

## URL Model

Public URLs follow this pattern:

`/openaccess/?course=<slug>&accesscode=<code>`

The admin page also builds a public base URL from:

- `OPEN_ACCESS_PUBLIC_URL` when configured
- otherwise a host-derived fallback using `OPEN_ACCESS_BASE_PATH`

## Security Notes

- all open-access courses share one global code
- rotating the code invalidates all distributed links immediately
- webinar join links are only exposed on the day of class

This model is intentionally simple but coarse-grained.

## Related

- [Open Access Guide](../guides/open-access.md)
- [Security Audit](../assessments/security/security-audit-2026-03-26.md)
