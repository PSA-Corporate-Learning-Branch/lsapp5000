# Development Partners Reference

This reference covers the development partner subsystem at `/partners-development/`.

## Scope

Development partners represent organizations involved in course development work. They are not the same as learning partners in the partnership approval workflow.

## Main Pages

| Surface | Purpose |
|---------|---------|
| `partners-development/index.php` | Filterable listing of development partners |
| `partners-development/create.php` | Create form |
| `partners-development/edit.php` | Edit form |
| `partners-development/view.php` | Detail page with linked courses |

## Access Model

- authenticated users can browse
- admin-level users can create, edit, and delete

## Core Data

Main tables involved:

- `development_partners`
- `courses_development_partners`

### `development_partners`

Common fields used by the UI/API:

- `id`
- `name`
- `description`
- `status`
- `type`
- `url`
- `contact_name`
- `contact_email`

### `courses_development_partners`

Join table connecting development partners to courses.

Deletion protections in the UI are based on this linkage.

## UI Behavior

The index page in [partners-development/index.php](https://github.com/PSA-Corporate-Learning-Branch/lsapp5000/blob/main/partners-development/index.php#L1):

- supports search
- filters by status and type
- sorts by name, linked course count, status, or type
- reports linked course counts through a grouped query

Deletion is blocked at the UI layer if a partner still has linked courses.

## API Surface

The REST endpoint is [api/development-partners.php](https://github.com/PSA-Corporate-Learning-Branch/lsapp5000/blob/main/api/development-partners.php#L1).

Supported methods:

- `GET /api/development-partners.php`
- `GET /api/development-partners.php?id=X`
- `POST /api/development-partners.php`
- `PUT/PATCH /api/development-partners.php?id=X`
- `DELETE /api/development-partners.php?id=X`

Detail responses include linked courses.

## Operational Notes

- the browser UI blocks deletes when linked courses exist
- the API delete path does not include the same preflight explanation, so callers should understand linkage rules before deleting
- these records are used for course metadata and reporting, not partner portal access

## Security / Permission Notes

- UI write actions require admin auth and CSRF protection
- API writes require admin auth

## Related

- [Development Partners Guide](../guides/development-partners.md)
- [Partners](partners.md)
- [API Reference](api.md)
