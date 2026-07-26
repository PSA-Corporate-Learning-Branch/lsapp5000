# Completion Models

Every course in LSApp declares a **completion model** that defines how a course is built, published, and tracked. It is the most important classifier a course has: the model decides whether learners enrol, whether completion is tracked, whether the course runs as a facilitated cohort, and what kind of GitHub repository (if any) is scaffolded for its content.

A course has exactly **one** completion model. The catalogue of models is data-driven and managed by admins on the **Completion Models** tab of the taxonomy hub (`taxonomy.php?tab=completion_models`).

## Why completion models exist

Historically a course was a loose bag of metadata with no agreed shape. The completion model makes the approach **explicit and finite**: instead of every course being bespoke, each one conforms to one of a small number of fully defined models. That consistency is what lets the system automate publishing, repository scaffolding, and completion tracking.

## The spectrum of models

The seeded models form a spectrum from "not yet classified" through to fully public reference content:

| Model                       | What it means                                                                                                             |
|-----------------------------|---------------------------------------------------------------------------------------------------------------------------|
| **Undefined**               | This course has not had its completion model defined. This is the default for any unclassified course (slug `undefined`). |
| **Simple / Self-paced**     | Self-paced content; the learner self-certifies completion.                                                                |
| **Advanced / Requirements** | Self-paced with completion requirements (quiz, SCORM, or H5P).                                                            |
| **Cohort / Facilitated**    | Facilitated group learning; attendance-based completion.                                                                  |
| **Resource / Public**       | Public reference content; no authentication, enrolment, or tracking.                                                      |

Behind each model is a set of **capability flags** (enrolment, completion tracking, cohorts, public access) and **defaults** (completion mode, publish target, repo template). Application code reads these flags to choose behaviour — adding a model that needs genuinely new behaviour is still a code change.

The default for an unclassified course is **Undefined** (slug `undefined`). It offers no repo by default and is not delivered via the LMS; a course can be moved off it onto a real model at any time.

## Sibling course-classification taxonomies

The completion model is one of several axes that classify a course. The others are managed alongside it on the taxonomy hub:

- **Hosting Platform** (`hosting_platforms`, multi-select via the `courses_hosting_platforms` junction) — *where the course content runs*: Moodle, a website, or GitHub Pages. A course can be hosted in more than one place at once (e.g. Moodle for a SCORM component AND a standalone server). This replaces the old `is_moodle` flag; "is it a Moodle course?" is now "is the course linked to the 'moodle' hosting platform?". Managed at `taxonomy.php?tab=hosting_platforms`.
- **Course Technologies** (`course_technologies`, multi-select) — *what the course is built with*: H5P, Articulate Storyline, Articulate Rise, SCORM, or custom JavaScript. A course can carry several. Managed at `taxonomy.php?tab=course_technologies`.
- **Registration Platform** (`platforms`) — the *system of record for registration* (e.g. PSA Learning System / ELM). This is a separate axis from Hosting Platform: it records where a learner registers, not where the content runs. (Formerly labelled simply "Platform.")

## Where the completion model appears

- **Course detail** (`course.php`) — a *Completion Model* panel in the sidebar shows the course's model and its description.
- **Course request** (`course_request.php`) — the requester picks a model in the taxonomies step.
- **Course edit** (`course_edit.php`) — admins can change a course's model.
- **Repo scaffolding** — the model's repo template selects the starter files when a GitHub repository is created for the course.

## Managing completion models (admins)

On the **Completion Models** tab (`taxonomy.php?tab=completion_models`):

- Each model has a unique **slug**, the join key to `courses.completion_model`. A slug is **locked once any course uses it** — renaming it would orphan those courses.
- A model that is in use **cannot be deleted**. Deactivate it instead: it stops being offered as a choice without breaking the courses already on it.

See also: [Course repo scaffolding](course-repo-scaffolding.md).

# A Test Change

 Scottish fold siberian yet cheetah so siberian. Mouser abyssinian for cheetah yet cougar panther. Tomcat ragdoll but thai for thai. Cheetah ragdoll. Leopard lynx. Cougar jaguar or bobcat but kitty so savannah and mouser. Panther scottish fold yet abyssinian birman. Kitty lion or norwegian forest birman. Donskoy mouser ocicat so havana brown. Cornish rex tom. Sphynx scottish fold but balinese or ocicat yet grimalkin or tom. Turkish angora jaguar. Panther ocicat, grimalkin. Ocelot bombay, and malkin. Cornish rex donskoy. Himalayan siamese.
