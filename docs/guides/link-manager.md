# Link Manager

The Link Manager at `/links/` is admin CRUD for the links shown in the **External resources** dashboard widget. (These links used to render in the site footer; that moved to the dashboard widget in #266.) Users see them only if they have the External resources widget in their dashboard layout.

**Access:** Admin (`role_level >= 1`). Reached via **Admin → Link Manager**.

## Structure

Links are organized as a shallow hierarchy:

- **Top-level categories** — the headings.
- **Child categories** (optional) — a category can nest under another via `link_categories.parent_id`.
- **Links** — a title and URL, assigned to a category.

Categories and the links within them each have an explicit display order, set with up/down controls rather than sorted alphabetically.

## Tasks

| Task | How |
|------|-----|
| Add a category | Add a top-level category, or pick a parent to nest it |
| Rename or delete a category | Row actions in the category list |
| Add a link | Select its category, enter a title and URL |
| Edit or delete a link | Row actions beside the link |
| Reorder | Up/down controls on the category or link |

## Related

- [Admin and Settings](admin-and-settings.md)
- [Dashboard](dashboard.md) — where the External resources widget appears
- [Links Reference](../reference/links.md)
