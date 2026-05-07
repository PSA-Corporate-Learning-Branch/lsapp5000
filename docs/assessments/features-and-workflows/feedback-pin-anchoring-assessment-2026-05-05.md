# Feedback Pin Anchoring Assessment

**Date:** 2026-05-05
**Status:** Decision needed — markup-free anchoring approach

## Goal

The page feedback sub-app (`/feedback/`) lets users drop visual "pins" anywhere on a page to capture UI feedback. Each pin needs to be re-drawn at the right spot every time the page loads.

We have a working anchoring strategy for the main app, but want to extend the feedback tool to **course content hosted on the same server** — content authored in arbitrary HTML by external developers. We can't ask those developers to add special markup, so we need an anchoring approach that works without it.

This assessment describes where the system is today, the problem we hit, what we patched in the short term, and the options for a more general solution.

## Current State

### How pins are anchored today

When a user drops a pin (`assets/js/page-feedback.js`, `captureAnchor()` and `buildSelector()`), we capture two kinds of position data:

1. **A CSS selector** built by walking up from the clicked element. The walk uses `:nth-of-type()` at each level where the element has same-tag siblings, and stops as soon as it hits an ancestor with an `id`. We also store the click's fractional offset within that element's bounding rect, so the pin lands at the correct spot inside the element rather than at its top-left.
2. **Absolute page coordinates** (`pageX` / `pageY`) at click time, originally used as a last-resort fallback.

At render time (`computePinPosition()`):

1. Resolve the stored selector via `document.querySelector()`.
2. Verify the resolved element by checking that its leading text matches a snippet captured at click time (`anchor_text_before`). This catches non-unique selectors that happen to resolve to the wrong sibling.
3. If the selector misses or text doesn't match → fall back to the captured `pageX` / `pageY`. (This is the behaviour we since changed — see below.)

### Page scoping

`currentPagePath()` decides which page a pin belongs to. The `id` query parameter is **deliberately stripped** from the path on entity-detail pages — pins on `course.php?id=1` and `course.php?id=2` are treated as the same page. This is intentional: the feedback tool captures opinions about the UI, not about specific data.

## The Problem

Pins on entity-detail pages (`course.php`, `class.php`, `person.php`, `venue.php`, `partner_view.php`) are intentionally shared across all data variations. A complaint pinned beside the "Open Access" widget on Course A should appear beside the "Open Access" widget on Course B.

But the sidebar widget order changes per course:

- Adding more team members pushes the Open Access widget further down.
- Hiding the Partner widget (when no partner is set) shifts everything else up.
- Some widgets are admin-only and don't render at all for non-admins.

The structural CSS selector — built around `:nth-of-type()` — therefore resolves to the **wrong widget** on a different course. The text-match guard correctly detected this mismatch, but the fallback to absolute `pageX` / `pageY` then landed the pin at the screen position from the *original* course, which is meaningless on the new render.

The visible symptom: pins appear "frozen" at coordinates that only made sense on the page they were created on.

## Short-Term Patch (Already Shipped)

Two changes, both intended as immediate fixes for the five entity-detail pages we control:

### 1. `data-pf-anchor` attributes on every sidebar widget

Each sidebar widget root carries a stable `data-pf-anchor` attribute (e.g. `data-pf-anchor="course-open-access"`). About 25 widgets tagged across the five entity pages.

### 2. JS changes

- `buildSelector()` prefers `[data-pf-anchor="..."]` over the `:nth-of-type` walk. If the clicked element or any ancestor has an anchor attribute, that becomes the selector. `#id` selectors are also preferred over structural walks.
- `computePinPosition()` no longer falls back to absolute `pageX` / `pageY`. If the selector can't be resolved cleanly, the pin is **hidden** on that page rather than rendered at stale coordinates. Stable selectors (`[data-pf-anchor]`, `#id`) are trusted. Structural selectors (`:nth-of-type`) still need the text-match guard.

This works well for the tagged pages: pins on Open Access now follow the Open Access widget regardless of how many team members or partners reorder the sidebar. Pins on data-specific elements (a particular team member, a specific link) orphan and hide on courses where that element doesn't exist, which is the desired behaviour.

The orphaned pin is still visible in the drawer list, so the user can always read their feedback even when the on-page pin is hidden.

## Why We Want To Revisit This

The patched approach depends on us tagging every reorderable widget with `data-pf-anchor`. That's fine inside the app. It does not work for course content hosted on the same server, where:

- Course content is authored by external developers using arbitrary HTML templates.
- We can't reasonably ask them to add anchor attributes throughout their content.
- Course content also reorders dynamically (e.g. conditional sections, learner-state-specific blocks).

So we need an anchoring strategy that does not require markup, while still being robust enough that pins follow visible UI elements rather than screen coordinates.

## How Other Tools Do It

A note on prior art: we don't have authoritative knowledge of PageProofer's internals, only general industry practice for visual-feedback tools (PageProofer, BugHerd, Marker.io, Userback, Pastel). The typical stack:

1. CSS selector with class names + `:nth-child` as primary identifier
2. XPath as backup
3. Text-content snippet of the clicked element for verification
4. Document-coordinate bounding box as last-resort fallback
5. Often: a screenshot of the page layered behind the pin so the visual doesn't drift even when the DOM does

**These tools have an implicit assumption that doesn't hold for us: that the same URL renders roughly the same DOM each time.** They're built for marketing sites, prototypes, and review-sandbox staging environments where pins-per-URL are essentially one-to-one. Our case — pins intentionally shared across many *different* data renderings of the same URL — is harder than what they're designed to solve. PageProofer almost certainly suffers from the same issue we hit; it just rarely surfaces in their typical workflow.

So beating the off-the-shelf tools at this specific problem is achievable.

## Options For A Markup-Free Approach

Three options, ranked from simplest to most robust.

### Option A — Heading / label-relative anchoring

At click time, walk up from the clicked element looking for the nearest heading (`h1`–`h6`), label-like element (`<strong>`, `<dt>`, `<legend>`), or `aria-label`. Store its text and the click's offset within the section's bounding box. On render, find the element whose text matches; walk up to its containing block; position the pin at the same fractional offset.

This is essentially what `data-pf-anchor` does, but using *naturally-occurring text* as the anchor instead of a custom attribute. The Open Access widget literally says "Open Access" in a styled `<span>` — that text alone is a reliable anchor. Most course content also has headings.

**Strengths**

- Simple to implement on top of what we have.
- Easy to debug: anchors read as "near the heading 'Open Access'".
- Works on app pages without any markup.
- Works for typical course content with headings.
- Hides the pin cleanly when the label has changed or disappeared.

**Weaknesses**

- Fails when the same label appears multiple times on a page without disambiguation.
- Fails when labels themselves are user-supplied and vary between renders.
- Fails on heading-less / label-less content blocks.

### Option B — Text-fragment anchoring (browser-style)

Capture a 30–100 character snippet of unique-enough text *near* the click target — same concept as Chrome's `#:~:text=` URL fragments. On render, locate that snippet via `Range` / `TreeWalker` and position the pin near it.

More flexible than Option A — doesn't need a heading specifically, just any stable text anywhere near the click.

**Strengths**

- Doesn't depend on DOM structure or attributes at all.
- Well-understood algorithm; the browser already ships an implementation we can model on.
- Handles heading-less course content.

**Weaknesses**

- Brittle when the surrounding text changes (e.g. counts, dates, descriptions that differ per course).
- Requires care to choose a snippet that is unique on the page without being too long.
- Pin position is anchored to a point in text flow, not to a visible block — pins on whitespace or imagery have nothing to grab onto.

### Option C — Multi-signal scoring

Capture multiple signals at click time: tag, ARIA label, class fingerprint, text content, nearest heading, bounding-box aspect ratio, role, etc. On render, walk plausible candidate elements and score each against the stored signals. Pick the highest scorer above a threshold; otherwise hide.

This is what we'd build if we were shipping a SaaS feedback tool.

**Strengths**

- Most robust against any single signal being wrong.
- Degrades gracefully — partial matches still resolve.
- Handles content with neither headings nor stable text.

**Weaknesses**

- Significantly more code to write and maintain.
- Performance cost: scoring is O(N) over candidates per pin.
- Can confidently match the *wrong* element when scores are close, which is harder to debug than a clean orphan / hide.
- Storage cost: more signals per pin in the database.

## Recommendation

A **layered approach** — try strategies in order, falling through to the next when one doesn't resolve:

1. `data-pf-anchor` / `#id` selector — fast path for pages we control. Kept as a free optimisation.
2. Heading / label-relative anchoring — markup-free, handles app pages and typical course content.
3. Text-fragment anchoring — handles content without headings or labels.
4. CSS selector with text-match guard — current fallback for everything else.
5. Hide the pin when nothing resolves.

This combines best-in-class accuracy on tagged pages, decent accuracy on untagged content, and graceful degradation when nothing matches. Each layer is independently useful and can be added incrementally.

### Open question: keep the markup or not?

With the layered approach, the heading layer makes most of the `data-pf-anchor` attributes redundant — the visible widget labels would do the anchoring naturally. Two ways to go:

- **Keep the attributes** as a fast-path optimisation. Slight maintenance cost; gives us deterministic anchoring on pages we control.
- **Remove the attributes** and rely entirely on natural-text anchoring. Simpler codebase; one consistent strategy across app and course content; small accuracy risk if widget labels are not as unique as we think.

Worth discussing as a team before committing.

## Caveats For Any Approach

- **Cross-page-type sharing** is a separate question. A pin on `course.php` follows widgets across courses (intentional), but a pin made on `course.php` would not appear on `class.php` because the page paths differ. If we eventually want shared pins across page types (e.g. "the search bar in the global header"), that's a separate design problem.
- **Data-specific pins** (dropped on a particular team member, a specific link) will orphan and hide on pages where that data isn't present. We've decided this is acceptable — relocating or showing in the wrong spot is worse.
- **Orphaned pins still appear in the drawer list** even when the on-page pin is hidden, so users can always find their feedback by reading the list.
- **Existing pins** in the database have CSS selectors and absolute coordinates from the old capture format. They will continue to work where the structural selector still resolves cleanly; otherwise they orphan and hide, which is preferable to floating in the wrong place. No migration is required.

## Related Files

- `assets/js/page-feedback.js` — pin capture, rendering, drawer
- `assets/css/page-feedback.css` — pin overlay and popover styling
- `feedback/api.php` — pin storage, list, preview, attachment endpoints
- `feedback/thread.php` — full thread view
- `feedback/index.php` — feedback inbox
- `feedback/attachments.php` — attachment download
- `course.php`, `class.php`, `person.php`, `venue.php`, `partner_view.php` — currently carry `data-pf-anchor` attributes
