# Documentation Hub

This guide covers the internal documentation browser at `/documentation/`.

## What It Is For

The Documentation Hub is a searchable, GitHub-synced viewer for the repository’s `docs/` directory.

It is useful when you want to:

- search documentation from inside the app
- browse docs by folder
- open rendered markdown pages without leaving LSApp
- confirm whether documentation sync is current

## Access

Authenticated users.

## Main Features

### Root View

The root view loads the rendered `docs/README.md` content when synced docs are available.

### Search

Search uses the `github_docs` mirror and FTS-backed search results, not a live filesystem scan of local markdown files.

### Directory Browsing

You can browse synced documentation folders and open individual markdown files through the rendered viewer.

## Operational Dependency

This subsystem depends on the `github_docs_sync` scheduled task. If the sync has not run, the documentation browser will have limited or no mirrored content.

## What It Is Not

It is not:

- a custom microsite for Snowplow
- a separate video embedding application
- a general file browser

Those topics may still be documented in markdown guides, but they are not standalone pages under `documentation/` unless the synced docs contain them.

## Troubleshooting

### Search returns nothing

Check whether:

- docs have been synced
- the `github_docs` table exists and has content
- your search term is broad enough

### A markdown link looks wrong

The viewer rewrites relative markdown links into internal doc-viewer links. If a link fails, check whether the target file actually exists in the repo’s `docs/` directory.

## Related

- [Scheduled Tasks](../reference/scheduled-tasks.md)
- [Analytics and Reports](analytics-and-reports.md)
- [Documentation Index](../README.md)
