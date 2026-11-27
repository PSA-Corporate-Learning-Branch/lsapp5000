# Adding an AICC-based course to ELM

A course can report completion to ELM (the Learning System) with AICC. The course stays on Kepler, and ELM links to it.

- **Set it up in ELM.** Add four files to an `aicc/` folder to describe the course to ELM:
  - `[CODE].crs`: course details
  - `[CODE].au`: the unit ELM launches (usually `index.php`)
  - `[CODE].des`: title and description
  - `[CODE].cst`: structure

  Use the course's short name from LSApp as the course code. Send the files to the ELM admin to import.
- **Launching.** ELM opens the launch page with two values in the address: `aicc_sid` (the learner's session) and `aicc_url` (where results go). The course's AICC script (for example, `assets/js/aicc.js`) saves them for that browser tab and removes them from the address bar. That way, they're still there when the learner reaches the last page.
- **Completing.** On the last page, show a **Mark the course complete** button only when the tab has an ELM session. When selected, the button sends `PutParam` with `Lesson_Status=passed` and the time spent, then `ExitAU`.
  - Use `passed`, not `completed`. ELM counts `passed` as a pass whatever the score. It checks `completed` against a mastery score, so a course with no score may not record.
  - Never send `incomplete`. It would overwrite an earlier pass.
- **Outside ELM.** If the course is opened any other way, it works as usual. Nothing is sent. Explain on the last page how learners can record completion.
- **Where results go.** Always send results to `https://learning.gov.bc.ca`, whatever server `aicc_url` names. ELM gives its internal server address there, so use the public address instead. Set this in the script (for example, `ELM_ORIGIN`).
- **Shell files.** Load the AICC script only on the launch page and the completion page, so the shared shell stays the same. ELM must launch the page that picks up the session.

**Limits.** ELM is on another site, so the course can't read ELM's replies. Don't use `GetParam`. The course can't tell whether a learner has already completed it.


