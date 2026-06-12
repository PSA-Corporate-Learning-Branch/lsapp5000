# CodeMirror 5 (vendored)

- **Version**: 5.65.21 (the maintained `version5` npm dist-tag line)
- **License**: MIT (see LICENSE)
- **Source**: https://cdn.jsdelivr.net/npm/codemirror@5.65.21/ (jsDelivr-minified npm dist files)
- **Used by**: the saved-query editor (`/queries/create.php`, `/queries/edit.php`) only.
  Loaded per-page, not globally — keep it scoped to that feature.

Files vendored (npm `lib/` layout, unlike cdnjs which flattens it):

- `lib/codemirror.min.js` + `lib/codemirror.min.css` — editor core
- `mode/sql/sql.min.js` — SQL highlighting (use MIME `text/x-sqlite`)
- `addon/hint/show-hint.min.js` + `show-hint.min.css` — completion popup
- `addon/hint/sql-hint.min.js` — schema-aware SQL completion (`hintOptions.tables`)
- `addon/display/placeholder.min.js` — renders the textarea's `placeholder`
- `addon/edit/matchbrackets.min.js` — bracket matching
- `theme/material-darker.min.css` — dark theme paired with Bootstrap's `data-bs-theme="dark"`

CodeMirror 5 is in maintenance mode (development continues at
https://code.haverbeke.berlin/codemirror/codemirror5); it was chosen over
CodeMirror 6 because CM6 cannot be vendored without a JS build step, which
this project does not have. If a one-shot build step ever becomes acceptable,
a single-file CM6 + lang-sql IIFE bundle (~430KB via esbuild) is the upgrade
path; the page glue in `assets/js/query-editor.js` is ~50 lines to port.
