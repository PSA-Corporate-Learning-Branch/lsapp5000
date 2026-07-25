# People Picker (`<people-picker>`)

A reusable, accessible control for assigning a person to something (course team,
class facilitator/admin, and future sites). Introduced for issue #108.

## What it is

- **Server:** `peoplePickerField(PDO $db, array $opts): string` (in
  `includes/helpers.php`) renders a native `<select>` of scoped people (option
  `value` = `people.id`) + an **Add** submit button, wrapped in a
  `<people-picker>` custom element. The external-person disclosure is optional.
- **Enhancement:** `assets/js/people-picker.js` upgrades the `<select>` into a
  searchable, keyboard-accessible combobox and adds the chosen person in **one
  click** by calling `form.requestSubmit()` (htmx turns that into a partial swap).
- **Graceful degradation:** with JS off — or on a browser without
  `requestSubmit()` — the native `<select>` + Add button is a fully working
  picker. The form submits the same `people.id` either way.

It uses **htmx only for the partial form submit** (its sweet spot), not for the
search (which is client-side over the rendered options — no search endpoint).

## Options

| Option | Default | Meaning |
|---|---|---|
| `name` (required) | — | POST field carrying the chosen `people.id` |
| `scope` | `active` | `active` \| `all` \| `branch:<level3_branch>` |
| `allow_external` | `false` | show the "Add someone external" disclosure |
| `label` | `Person` | field label (also the combobox's accessible name) |
| `placeholder` | `Type a name…` | combobox placeholder |
| `required` | `false` | visible `*`; native `required` on the no-JS select (only when not `allow_external`) |
| `submit_label` | `Add` | text of the Add / no-JS submit button |
| `auto_submit` | `true` | submit as soon as a person is chosen |
| `show_submit` | `true` | render the submit button (turn off when embedded in a larger form) |
| `selected` | — | pre-selected `people.id` |
| `id_suffix` | — | disambiguate element IDs when several pickers share a page |
| `label_sr_only` | `false` | visually hide the label (keep it for screen readers) |

## Adopting it on a new page (the recipe)

1. **Wrap the list + picker** in a section with a stable id, e.g.
   `<div id="course-team-section">…</div>`.
2. **Form per add control:** `method="post"` + `action` (no-JS) **and**
   `hx-post="…" hx-target="#your-section" hx-swap="outerHTML"`. Include a hidden
   `action` + `csrfField()` (and any extra required field, e.g. a role select).
   Drop `peoplePickerField()` inside it.
3. **POST handler:** call `requireCSRFToken()` (not a folded `verifyCSRFToken`),
   then resolve the person with `resolvePersonId($db, $_POST['<name>'])`
   (accepts a `people.id` or a legacy idir). For external pickers, when it
   resolves to `null` and `<name>_ext_email` is set, call
   `findOrCreateExternalPerson()`. Business logic belongs in a `*_service.php`.
4. **htmx fragment path:** when `HX-Request` is set for your people action, do
   **not** redirect — `ob_start()`, and at the section boundary `ob_end_clean()`,
   `htmxAnnounce($message)`, render only the section, then `exit`. Reload the
   people data **after** the action so the fragment reflects the change. Keep the
   PRG `redirectWithFlash()` path for the non-htmx / no-JS case.
5. **Assets:** the page's footer must load `assets/js/people-picker.js` and
   include the `#a11y-live` region. The main `includes/footer.php` and
   `learninghub/includes/footer.php` already do; **any other sub-app footer must
   add both** before using the picker.

`course.php` (course team) and `class.php` (facilitators + assigned admins) are
the canonical worked examples.

## Notes / limits

- All scoped candidates are inlined as `<option>`s (~hundreds of staff — fine).
  If a site ever needs to pick from thousands, switch the component to fetch a
  JSON candidate list instead of reading the `<select>`.
- The component is single-person (add one at a time). Multi-select is not built.
- External people are stored as shell `people` rows (`is_external = 1`); they are
  excluded from staff-only surfaces (people audit, digests). See
  [people-and-teams.md](people-and-teams.md).
