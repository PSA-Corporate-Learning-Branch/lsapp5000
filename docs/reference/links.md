# Links Reference

This reference covers the link manager subsystem at `/links/`.

## Scope

The links subsystem maintains categorized link records used for curated navigation and footer-style reference content.

## Main Pages and Handlers

| Surface | Purpose |
|---------|---------|
| `links/index.php` | Main category/link management UI |
| `links/controller.php` | POST handler for category and link CRUD plus ordering actions |

## Access Model

Admin-level and above.

Both the UI and controller require authenticated admin access.

## Core Data

Main tables involved:

- `link_categories`
- `links`

### `link_categories`

Implements a shallow hierarchy:

- top-level categories via `parent_id IS NULL`
- child categories via `parent_id`
- ordering via `sort_order`

### `links`

Each link belongs to one category and stores:

- `category_id`
- `title`
- `url`
- `description`
- `sort_order`

## UI Model

The UI in [links/index.php](https://github.com/PSA-Corporate-Learning-Branch/lsapp5000/blob/main/links/index.php#L1):

- loads all categories and groups them by parent
- shows category counts
- allows selecting a category to view/edit links
- includes child-category links when browsing a selected parent

## Controller Actions

The POST controller in [links/controller.php](https://github.com/PSA-Corporate-Learning-Branch/lsapp5000/blob/main/links/controller.php#L1) handles:

- `create_category`
- `update_category`
- `delete_category`
- `create_link`
- `update_link`
- `delete_link`
- `move_link_up`
- `move_link_down`
- `move_category_up`
- `move_category_down`

Behavior notes:

- `return_url` is validated to ensure redirects stay under `APP_BASE_PATH`
- category self-parenting is prevented
- move actions renumber sibling `sort_order` values sequentially

## Validation / Sanitization

- names and titles are sanitized with `sanitizeText()`
- URLs are passed through `validateUrl()`
- all write actions require CSRF

## Related

- [Link Manager Guide](../guides/link-manager.md)
- [Permission Levels](../guides/permission-levels.md)
