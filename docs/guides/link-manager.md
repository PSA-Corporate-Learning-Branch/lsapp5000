# Link Manager

This guide covers the **Link Manager** at `/links/`.

## What It Is For

The Link Manager maintains curated categories and links used for branch-facing navigation and footer-style reference lists.

It supports:

- top-level categories
- child categories
- ordered links within categories
- category and link CRUD

## Access

Admin-level and above.

## Common Tasks

### Create a category

1. Open `/links/`
2. Add a top-level or child category
3. Save

### Reorder categories

Use the up/down controls in the category list to adjust display order.

### Add a link

1. Select a category
2. Add a title and URL
3. Save

### Edit or delete a link

Open the category, then use the row-level actions beside the link entry.

## Content Model

The Link Manager is hierarchical:

- top-level categories
- optional child categories
- links assigned to a category

When viewing a category, its child category links can also be surfaced together for management.

## Troubleshooting

### A link is not appearing where expected

Check:

- category selection
- category ordering
- whether the link was saved under a child category instead of the top-level group

### Category order looks wrong

Use the move up/down controls rather than assuming alphabetical display.

## Related

- [Admin and Settings](admin-and-settings.md)
- [Permission Levels](permission-levels.md)
