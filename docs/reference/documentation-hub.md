# Documentation Hub Reference

This reference covers the internal documentation browser under `/documentation/`.

## Scope

The documentation hub is a rendered mirror of the repository’s `docs/` tree, backed by database content rather than live file reads.

It includes:

- root browser page
- markdown document viewer
- image proxy for synced docs assets
- full-text search over mirrored docs

## Main Pages

| Surface | Purpose |
|---------|---------|
| `documentation/index.php` | Root browser, search, directory browsing, rendered docs README |
| `documentation/github-doc.php` | Render a single mirrored markdown file |
| `documentation/github-image.php` | Serve mirrored image assets referenced from docs |
| `documentation/ical-subscribe.php` | Per-user calendar subscription manager — create/revoke tokens for the public ICS feed, plus calendar-app setup instructions |

## Data Model

The browser depends on the `github_docs` mirror table and its FTS companion.

Observed usage in the code:

- `github_docs.path`
- `github_docs.directory`
- `github_docs.title`
- `github_docs.content`
- `github_docs.synced_at`
- `github_docs_fts` for search and snippets

## Sync Dependency

The browser is fed by the `github_docs_sync` scheduled task, which populates or refreshes the mirrored documentation content from GitHub.

If the sync has not run, the browser falls back to a limited empty-state experience.

## Rendering Model

The doc viewer in [documentation/github-doc.php](https://github.com/PSA-Corporate-Learning-Branch/lsapp5000/blob/main/documentation/github-doc.php#L1):

- normalizes requested paths
- only allows `docs/*.md`
- loads mirrored content from the DB
- rewrites relative markdown image links to `github-image.php`
- rewrites relative markdown doc links to `github-doc.php`
- renders markdown through Parsedown in safe mode
- applies Bootstrap-friendly table/image classes
- enables Mermaid client-side rendering for `language-mermaid` blocks

## Search Model

The browser index page in [documentation/index.php](https://github.com/PSA-Corporate-Learning-Branch/lsapp5000/blob/main/documentation/index.php#L1):

- supports FTS-based search
- supports directory browsing
- renders `docs/README.md` as the landing content when available
- builds breadcrumbs from mirrored directory metadata

## Security Notes

- the entire documentation hub requires authentication
- doc path normalization prevents traversal-style requests outside the mirrored `docs/` scope
- markdown rendering uses Parsedown safe mode

## What This System Is Not

It is not a general-purpose local file browser and it is not a separate custom app per topic. If a page like `snowplow.php` does not exist, the correct model is “markdown content synced into the hub,” not “hidden route missing from the docs.”

## Related

- [Documentation Hub Guide](../guides/documentation-hub.md)
- [Scheduled Tasks](scheduled-tasks.md)
- [Subsystem Inventory](subsystem-inventory.md)
