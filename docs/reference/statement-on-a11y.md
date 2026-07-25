# Statement on Accessibility

We build LSApp to be usable by everyone, and we treat accessibility as part of getting the work right — not an afterthought.

## What we aim for

Our target is [WCAG 2.2](https://www.w3.org/TR/WCAG22/) Level AA. Pages should be fully operable by keyboard, readable by screen readers, and legible at high zoom and in both light and dark colour modes.

## How we check

- **Automated audits.** We run [axe-core](https://github.com/dequelabs/axe-core) and [Lighthouse](https://developer.chrome.com/docs/lighthouse) against key pages with `composer a11y`. These catch common issues — missing labels, insufficient contrast, invalid ARIA — before they ship.
- **Manual testing.** Automation only covers part of the standard, so we also test by keyboard and with VoiceOver on macOS, following the [Manual Accessibility Test Plan](../development/manual-accessibility-test-plan.md).

We are candid about the limits: automated tools verify only a subset of WCAG success criteria, and coverage is strongest on the pages we exercise most.

## Reporting a problem

If you hit an accessibility barrier, tell us. Use the feedback pin on any documentation page, or contact the Corporate Learning team directly. Real-world reports are the most valuable input we get, and we fix what they surface.
