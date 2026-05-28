# GitHub Custom Properties Assessment

**Date:** 2026-05-23  
**Context:** PSA-Corporate-Learning-Branch GitHub organization, LSApp/KeplerLMS direction, repo-per-course operating model

## Question

Would GitHub custom properties help the `PSA-Corporate-Learning-Branch` organization manage a future state where there is effectively one repository per course, or is that a misunderstanding of what custom properties are for?

## Short Answer

Yes, they would likely be useful, but in a specific way.

GitHub custom properties are best understood as **organization-level metadata attached to repositories** so that GitHub itself can reason about them for:

- search and filtering
- repository grouping
- governance
- ruleset targeting
- lightweight automation

They are **not** a replacement for LSApp's course management data model, nor a place to replicate large amounts of operational course data.

In this environment, custom properties make sense as a **GitHub-side governance layer** over a growing portfolio of course repositories.

## What GitHub Custom Properties Actually Are

GitHub's documentation positions custom properties as structured metadata fields defined at the organization level and then set on repositories. The practical value is that repositories stop being just names in a long list and become queryable assets with consistent attributes.

Relevant GitHub documentation:

- [Managing custom properties for repositories in your organization](https://docs.github.com/en/enterprise-cloud@latest/organizations/managing-organization-settings/managing-custom-properties-for-repositories-in-your-organization)
- [Creating rulesets for repositories in your organization](https://docs.github.com/en/enterprise-cloud@latest/organizations/managing-organization-settings/creating-rulesets-for-repositories-in-your-organization)
- [Custom properties overview](https://docs.github.com/en/enterprise-cloud@latest/admin/managing-accounts-and-repositories/managing-organizations-in-your-enterprise/custom-properties)

The key point is that custom properties are for **repository classification and governance**, not course delivery logic.

## Why This Matters for PSA-Corporate-Learning-Branch

The current direction described in [the-story.md](../../reference/the-story.md) is explicit:

- all course source content should live in the `PSA-Corporate-Learning-Branch` GitHub organization
- LSApp already stores GitHub repository URLs per course
- LSApp already links course change requests to GitHub issues on the associated repository

This is important because the organization is moving toward GitHub as the **authoritative content repository** while LSApp/KeplerLMS acts as the **operational control layer** around that content.

That direction responds directly to the problems documented in [development-challenges.md](development-challenges.md):

- no single source of truth
- drift between Git and production
- direct production edits with poor traceability
- weak guardrails
- operational ambiguity

If the organization ends up with a repository per course, the GitHub organization will stop being a small collection of mixed technical repos and start becoming a **managed portfolio of course artifacts**. At that point, the problem is no longer just "where is the source code?" but also "how do we govern 50, 100, or 300 repositories consistently?"

That is exactly the kind of problem custom properties are designed to help with.

## How This Fits the KeplerLMS Integration Direction

The Kepler integration assessment in [keplerlms-merge-evaluation.md](keplerlms-merge-evaluation.md) introduces course-delivery distinctions that are structurally relevant at the repository level, especially:

- `course_model`
- `folder_path`
- `revoke_access_on_completion`

Most notably, `course_model` distinguishes:

- `catalog`
- `simple`
- `advanced`
- `cohort`

That is a good example of the boundary between LSApp data and GitHub governance metadata.

The **authoritative operational value** of `course_model` belongs in LSApp because LSApp drives the application behavior. But a **mirrored, GitHub-side classification** such as `delivery_model` can still be useful if it helps GitHub apply the right policy to the right set of repositories.

For example:

- active cohort-based course repos may require stricter review rules
- catalog-only repos may need lighter controls
- legacy repos may need archival treatment rather than active workflow rules

## What Custom Properties Would Be Good For Here

In the `PSA-Corporate-Learning-Branch` organization, custom properties would be most useful for answering questions like:

- Which repositories are course repositories versus platform repositories?
- Which repositories are active versus legacy?
- Which repositories are part of the Kepler/LSApp delivery model?
- Which repositories are public-facing or carry greater governance risk?
- Which repositories should receive stricter branch protection or review rules?
- Which repositories are migration candidates?
- Which repositories are archival but must remain searchable?

This becomes more valuable as the organization grows beyond a handful of hand-curated repositories and into a large inventory that cannot be managed reliably by memory alone.

## What They Would Not Be Good For

Custom properties should **not** become a shadow copy of LSApp.

They are a poor fit for:

- learner data
- enrollment state
- class scheduling
- approvals
- issue-level workflow
- detailed course team membership
- nuanced operational status that changes frequently

Those are all better handled in LSApp, where the application can enforce workflow, maintain history, and connect the data to change requests, notifications, ELM sync, cohorts, and reporting.

If too much information is duplicated into GitHub properties, the organization creates two competing systems of record and reintroduces the ambiguity it is trying to eliminate.

## Recommended Conceptual Split

### LSApp / KeplerLMS remains the source of truth for:

- course records
- repository URL linkage
- course team roles such as Course Steward and Developer
- change requests
- approval states
- classes, cohorts, enrollments, completions
- ELM integration state
- delivery behavior and runtime configuration

### GitHub custom properties should hold only the smaller set of repository facts needed by GitHub itself for:

- grouping
- filtering
- search
- policy targeting
- portfolio visibility

This division is consistent with the broader direction in [the-story.md](../../reference/the-story.md): GitHub as the central content repository, LSApp as the operational harness that provides structure, guardrails, and visibility.

## Suggested Property Set

If the organization adopts custom properties, a reasonable initial schema would be small and opinionated.

### 1. `repo_kind`

Purpose: distinguish course repositories from everything else.

Suggested values:

- `course`
- `platform`
- `integration`
- `plugin`
- `theme`
- `archive`

This is probably the single most important field.

### 2. `course_id`

Purpose: store the LSApp course identifier for repositories that correspond to a specific course.

This creates an obvious cross-reference between GitHub and LSApp. It should be stable and machine-readable.

### 3. `delivery_model`

Purpose: mirror the broad course delivery classification in a GitHub-usable form.

Suggested values:

- `catalog`
- `simple`
- `advanced`
- `cohort`

This should be treated as a governance mirror of LSApp's course model, not the authoritative runtime field.

### 4. `lifecycle`

Purpose: distinguish active work from historical content.

Suggested values:

- `active`
- `pilot`
- `legacy`
- `migration`
- `archived`

This would be especially useful once there is a substantial long tail of retired or transition-state course repos.

### 5. `elm_integration`

Purpose: identify repos associated with courses that participate in ELM/Kepler workflows.

Suggested values:

- `yes`
- `no`

This is simple, but valuable when the organization needs to identify the subset of repositories tied to more sensitive operational pathways.

### 6. `public_surface`

Purpose: distinguish exposure profile.

Suggested values:

- `internal`
- `public`
- `mixed`

This helps separate internal-only course content from assets with external visibility or mixed constraints.

### 7. `content_system`

Purpose: capture where the course currently lives in operational terms.

Suggested values:

- `moodle`
- `kepler`
- `external`
- `static`

This is useful during transition, especially if the branch is simultaneously operating legacy Moodle-era content, newer Kepler delivery patterns, and standalone static assets.

### 8. `criticality`

Purpose: rough governance/risk tiering.

Suggested values:

- `high`
- `medium`
- `low`

This can be used to target stronger review or protection rules without overcomplicating the model.

## Why This Helps With a Repo-Per-Course Model

If every course gets its own repository, GitHub repository names alone will not be enough.

Names drift. Human memory does not scale. New staff will not know which repos are:

- live
- legacy
- tied to ELM workflows
- safe to archive
- subject to stricter review expectations

Custom properties provide a standardized, queryable layer that lets the organization manage repositories as a **coherent fleet** instead of a pile of unrelated boxes.

That makes them a good complement to the repo-per-course pattern.

## Where the Real Value Appears: Rulesets and Governance

The strongest case for custom properties is not aesthetics or categorization. It is policy application at scale.

Examples:

- apply stricter branch protection to all repos where `repo_kind=course` and `lifecycle=active`
- require pull request review for all repos where `elm_integration=yes`
- apply lighter controls to repos marked `archived`
- filter the organization view to all repos where `delivery_model=cohort`
- isolate all migration-state repos during a cleanup effort

This maps directly to the guardrails theme in [the-story.md](../../reference/the-story.md) and to the governance failures described in [development-challenges.md](development-challenges.md).

The organization is trying to move from informal, memory-driven operation to explicit, enforced standards. Custom properties support that transition on the GitHub side.

## Relationship to Course Stewardship and Team Roles

Custom properties are probably **not** the right place to store ownership in a detailed human sense.

For example, "who is the Course Steward?" is better represented through:

- LSApp course-team relationships
- GitHub teams
- `CODEOWNERS`
- linked operational workflow in LSApp

This is especially relevant because LSApp already has course-team role structures and documented interest in better formalizing Course Steward resolution in workflow. That belongs in the application and team model, not as an isolated repository property string.

## Main Caution

The main implementation risk is overreach.

If custom properties are used narrowly, they help GitHub understand the repository portfolio.

If they are used too broadly, the organization creates:

- duplicated metadata
- synchronization drift
- ambiguity over which system is authoritative
- more governance overhead rather than less

The right approach is to keep the property schema:

- small
- stable
- low-churn
- governance-oriented

## Conclusion

The underlying instinct is correct.

For `PSA-Corporate-Learning-Branch`, GitHub custom properties would likely be useful if the branch moves toward a repo-per-course model, because they would help manage those repositories **as a governed group**.

They are not meant to replace LSApp's operational data model, and they would be a poor fit for detailed workflow or runtime course information.

Their best use in this environment is as a **GitHub-side classification and policy layer** that supports:

- repository portfolio visibility
- filtering and discovery
- lifecycle management
- targeted rulesets
- stronger organizational guardrails

That makes them a good complement to the broader strategy already described in:

- [the-story.md](../../reference/the-story.md)
- [development-challenges.md](development-challenges.md)
- [keplerlms-merge-evaluation.md](keplerlms-merge-evaluation.md)

## Recommendation

If this is pursued, start with a very small first version:

1. Define `repo_kind`, `course_id`, `delivery_model`, and `lifecycle`.
2. Apply them only to repositories that are clearly in scope.
3. Use them first for filtering and visibility.
4. Add ruleset targeting only after the fields prove stable and useful.
5. Keep LSApp as the authoritative system for operational course data.

That approach captures most of the benefit without turning custom properties into an accidental second application.
