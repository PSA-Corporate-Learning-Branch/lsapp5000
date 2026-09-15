# Analytics leadership presentation

Open `analytics-leadership.html` directly in a browser. No build or server is
required. Keep `screenshots/` beside the HTML when copying or sharing the deck.
Include the Markdown notes if you want its background links to work too.

## Editing

- **Appearance:** edit the formatted `<style>` block near the top of the HTML.
- **Slide content:** edit the numbered `<section class="slide …">` elements.
- **Presenter notes and source links:** edit `DATA.slides` and `DATA.sources` in
  the `<script>` block. Keep the entries in the same order as the slide sections.
- **Screenshots:** replace the named PNG files in `screenshots/`.
- **Recording narration:** keep `recording-script.md` and the HTML's presenter
  notes in sync when changing the narration.

Keep the source readable and unminified. Slide markup has one authoritative copy;
the JavaScript stores only presenter metadata and controls.

## Presenting

Arrow keys change slides. **P** opens the synchronized presenter window, **N**
toggles notes, **F** opens fullscreen, and **R** hides controls for recording.
Click a screenshot to enlarge it. The toolbar also opens a printable script.

## Optional live demo

From the repository root:

```sh
sh artifacts/analytics-leadership/demo/start-demo.sh
```

The demo requires PHP with SQLite support and the separate analytics source
worktree at `.claude/worktrees/analytics`. That feature is not included on this
documentation branch. The static deck works without it.

The server listens at `http://127.0.0.1:8424`; open `/deck` for the presentation or
`/lsapp/analytics/` for the demo. Fictional data lives separately in
`/private/tmp/lsapp-analytics-leadership-demo`, and existing demo data is reused.
The demo scripts bypass local configuration and authenticate a fictional admin
for the permitted demo pages. Use them only for a local presentation.

The notes and screenshots describe the September 2026 proposal. They are a
presentation snapshot, not a current deployment or approval record. See
`recording-script.md`, `okri-alignment.md` and `site-keys-explained.md` for context.
