# Project artifacts

Track reusable deliverables and the source assets needed to maintain them.

- `analytics-leadership/`: leadership presentation, recording script, background
  notes, screenshots and an optional local demo using fictional data.

Dated `analytics-review-*` and `analytics-launch-fixes-*` directories contain
session-specific review notes, probes and generated evidence. They remain local
and are ignored by Git, as is browser automation output in `.playwright-mcp/`.
Keep maintained regression tests in `tests/` rather than these evidence folders.
