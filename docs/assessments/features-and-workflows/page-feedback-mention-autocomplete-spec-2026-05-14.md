# Scope: `@mention` autocomplete in the comment composer

Date: 2026-05-14
Status: scoped, not yet implemented
Builds on: `feat/feedback-mentions` (commits `90a0f88`, `2671c0d`, plus the linkify and help-note follow-ups)

## What "autocomplete" means here
While typing in the EasyMDE editor, when the user hits `@` and starts
typing characters, a small dropdown appears just below the cursor showing
matching people:

```
@a|
┌─────────────────────────────────┐
│ Allan Haggett   (ahaggett)      │ ← selected
│ Adrian Hawkes   (ahawkes)       │
│ Amelia Chan     (achan)         │
└─────────────────────────────────┘
```

↑/↓ moves selection, Tab/Enter inserts `@ahaggett`, Esc dismisses.
Clicking a row also inserts.

## The JS question
This **requires client-side JS** — there is no htmx pattern that can read
the textarea's caret position, anchor a dropdown to it, and intercept key
events. CLAUDE.md forbids JS broadly but EasyMDE is already a substantial
JS dependency the project accepts, so this is a precedent-following
addition, not a new departure.

**Graceful degradation:** typing `@ahaggett` manually still works fine
with no JS; autocomplete is a discoverability/typo-prevention layer on
top.

## Pieces of work

### 1. Backend — people-search endpoint
**New:** `feedback/mention-search.php` (or `api/mentions.php` if we want
it under the API umbrella).

```
GET /lsapp/feedback/mention-search.php?q=ah
→ 200 application/json
[
  {"idir":"ahaggett","name":"Allan Haggett","title":"…"},
  {"idir":"ahawkes","name":"Adrian Hawkes","title":"…"},
  …
]
```

Rules:

- Auth required (`requireAuth(false)` — any authenticated user).
- Query matches IDIR prefix OR Name substring, case-insensitive.
- Only active people (`Status='Active'`), `Email != ''`. Excludes
  contractors (`contractor_org IS NULL OR contractor_org = ''`).
- Hard limit 10 results, ranked: IDIR-prefix exact match → IDIR-prefix
  → name-prefix → name-contains.
- Bail with empty array if `q` is under 1 character.
- Return JSON; existing `header('Content-Type: application/json')`
  pattern.

**~30 min** including tests (4–5 cases: prefix, no-match, auth gate,
contractor exclusion, limit).

### 2. Frontend — a small CodeMirror hint controller
EasyMDE wraps CodeMirror, which has a built-in `showHint` addon. We will
not pull in tribute.js or at.js — keep dependencies minimal.

**New file:** `assets/js/feedback-mention-hint.js` (~80–120 lines).

Hooks into every `data-easymde` editor on the page that opts in via a
new attribute, e.g. `data-easymde-mentions="1"`. Inside thread.php's
comment textarea we add that attribute.

Behavior:

- On every CodeMirror `change` event, inspect the line up to the cursor.
- If it matches `/(^|[\s(])@([A-Za-z][A-Za-z0-9.\-_]{0,32})$/`, debounce
  150 ms, fetch `mention-search.php?q=<token>` with a `fetch()` +
  `AbortController` so old in-flight requests get cancelled.
- Feed the results into
  `editor.codemirror.showHint({hint: …, completeSingle: false})`. Each
  hint's `text` is `@idir`, its `displayText` is `Name (idir)`. Selection
  inserts `@idir ` (trailing space).
- Esc/click-outside dismisses naturally (CodeMirror handles).
- Failures (network, 500) silently do nothing — typing still works.

**~2–3 hr** including manual testing.

### 3. EasyMDE plumbing
`includes/easymde.php` currently picks up `data-easymde` to instantiate
EasyMDE. Extend it (one line) to also call `initMentionHints(editor)` if
the textarea has `data-easymde-mentions`. Keeps the opt-in explicit so
we can roll it out per-page.

**~15 min.**

### 4. Permissions & visibility

- Should mention search expose **everyone** in the org, or only people
  the requester would already see on `people.php`? Currently
  `people.php` is open to all auth'd users, so "everyone" matches
  existing exposure — no new disclosure surface.
- Contractors are excluded by default because they can't actually
  receive mentions (`notifyPageFeedbackMentions` already skips no-email
  rows, and contractors typically have no LSApp email set up the same
  way). Worth confirming.
- No rate limit needed for v1 — 10-result cap and authenticated-only.

### 5. Tests

- PHPUnit for the endpoint (4–5 cases above).
- No automated test for the JS itself — manual cross-browser smoke
  (Chrome/Firefox/Edge).

## Estimated total: ~half a day end-to-end

## Open questions

1. **Hint payload — show what?** `Allan Haggett (ahaggett)` only, or
   also include Title/Team for context
   (e.g. `Allan Haggett — Web Developer, Operations`)?
2. **Where else should this work?** Just feedback comments, or also
   course-change comments, course notes, class notes? Same JS file can
   be reused — it's per-page opt-in.
3. **Should we silently restrict to gov.bc.ca emails / active employees
   only**, even though `people.php` shows everyone?
