# Delivery Models

Every course in LSApp declares a **delivery model** that defines how a course is
built, published, and tracked. It is the most important classifier a course has:
the model decides whether learners enrol, whether completion is tracked, whether
the course runs as a facilitated cohort, and what kind of GitHub repository (if
any) is scaffolded for its content.

A course has exactly **one** model. The catalogue of models is data-driven and
managed by admins on the **Delivery Models** admin page (`course_models_admin.php`).

## Why models exist

Historically a course was a loose bag of metadata with no agreed shape. The
delivery model makes the approach **explicit and finite**: instead of every
course being bespoke, each one conforms to one of a small number of fully
defined models. That consistency is what lets the system automate publishing,
repository scaffolding, and completion tracking.

## The seeded models

| Model | What it means |
|-------|---------------|
| **Catalog only** | Catalog-tracked metadata; not delivered via the LMS. This is the default for existing courses. |
| **Simple / Self-paced** | Self-paced content; the learner self-certifies completion. |
| **Advanced / Requirements** | Self-paced with completion requirements (quiz, SCORM, or H5P). |
| **Cohort / Facilitated** | Facilitated group learning; attendance-based completion. |
| **Resource / Public** | Public reference content; no authentication, enrolment, or tracking. |

Behind each model is a set of **capability flags** (enrolment, completion
tracking, cohorts, public access) and **defaults** (completion mode, publish
target, repo template). Application code reads these flags to choose behaviour —
adding a model that needs genuinely new behaviour is still a code change.

## Where the model appears

- **Course detail** (`course.php`) — a *Delivery Model* panel in the sidebar
  shows the course's model and its description.
- **Course request** (`course_request.php`) — the requester picks a model in the
  taxonomies step.
- **Course edit** (`course_edit.php`) — admins can change a course's model.
- **Repo scaffolding** — the model's repo template selects the starter files when
  a GitHub repository is created for the course.

## Managing models (admins)

On the **Delivery Models** admin page:

- Each model has a unique **slug**, the join key to `courses.course_model`. A
  slug is **locked once any course uses it** — renaming it would orphan those
  courses.
- A model that is in use **cannot be deleted**. Deactivate it instead: it stops
  being offered as a choice without breaking the courses already on it.

See also: [Course repo scaffolding](course-repo-scaffolding.md).
