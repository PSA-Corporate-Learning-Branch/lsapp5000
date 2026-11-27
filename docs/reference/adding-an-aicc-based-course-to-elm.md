# Adding an AICC-based course to ELM

- **Setting it up in ELM.** The four files in `aicc/` describe the course to ELM: `LFC.crs` (course details), `LFC.au` (the one unit ELM launches, `index.php`), `LFC.des` (its title and description) and `LFC.cst` (structure). The ELM admin imports them. The course code, `LFC`, is the course's short name in LSApp.
- **Launching.** ELM opens `index.php` with `aicc_sid` (the learner's session) and `aicc_url` (where results go) in the address. `assets/js/aicc.js` saves them for that browser tab and takes them out of the address bar, so they're still there when the learner reaches Next steps.
- **Completing.** The **Finish the course** panel on the Next steps page (`practice.php`) shows a **Mark the course complete** button when the tab has an ELM session. Selecting it sends `PutParam` with `Lesson_Status=passed` (no score) and the time spent, then `ExitAU`. ELM counts `passed` as a pass whatever the score, but checks `completed` against a mastery score, and this course has none. The course never sends `incomplete`, which would overwrite an earlier pass.
- **Outside ELM.** Opened any other way, the course works as usual and the panel explains how to record completion. Nothing is sent.
- **Where results go.** Always `https://learning.gov.bc.ca` (`ELM_ORIGIN` in `aicc.js`), whatever server `aicc_url` names. ELM gives its internal server there; the public address is used instead, as in the example course.
- **Shell files.** Only `index.php` and `practice.php` load `aicc.js`, so the shared shell is unchanged. ELM must launch `index.php` for the session to be picked up.

The course can't read ELM's replies (ELM is on another site), so it doesn't use `GetParam` and can't tell whether a learner has already completed.

