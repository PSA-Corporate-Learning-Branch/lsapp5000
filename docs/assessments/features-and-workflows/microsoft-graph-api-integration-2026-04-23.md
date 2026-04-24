# Microsoft Graph API Integration Assessment

**Date**: 2026-04-23
**Status**: Exploratory / not approved
**Context**: Evaluating whether Microsoft Graph API can supplement the existing PSA demographic API integration for validating user accounts and enriching person records.

## Background

The application currently uses two primary integrations to establish and maintain person records:

- **Authentication**: Web-server-provided `REMOTE_USER` (IWA / Kerberos via the IDIR domain). Handled by `includes/auth.php`.
- **Demographic enrichment**: CData-wrapped PSA Analytics OData endpoint (`Datamart_ELM_peoplesoft_employee_demographic`), authenticated with an `x-cdata-authtoken` header and queried with `$filter` expressions on IDIR or email. Handled by `includes/demographic_client.php`. Used during onboarding pre-fill, the batch people audit (`tools/people-audit.php`), per-person refresh on `person.php`, LearningHUB partner contact pre-fill, and team assignment via `level3_branch`.

The application is **not** integrated with BC Gov Common Single Sign-On (CSS). CSS-connected apps (e.g., the Moodle installation on OpenShift) receive OIDC tokens from CSS that are federated to Entra ID and already include Graph scopes — those apps can call Graph **as the signed-in user** (delegated flow) without additional auth plumbing. This app does not have that path available.

## What Graph adds beyond the PSA demographic API

The PSA API is authoritative for **HR record truth**. Graph is authoritative for **directory / authentication truth**. The two overlap but do not duplicate:

| Signal | PSA API | Microsoft Graph |
|---|---|---|
| Name, email, title, phone | Yes | Yes (sometimes fresher) |
| `level3_branch` / PeopleSoft org hierarchy | Yes | No (BCPS-specific) |
| EMPL_STATUS (A / P / leave codes) | Yes | No |
| `accountEnabled` (can the account sign in?) | No | Yes |
| Manager chain (`/users/{id}/manager`, recursive) | Partial | Yes |
| Last sign-in / dormant account detection | No | Yes (requires Entra P1) |
| M365 profile photo | No | Yes (`/users/{id}/photo/$value`) |
| Group membership (security groups) | No | Yes |

The two most valuable complementary signals for "validating user accounts" are **`accountEnabled`** and **`signInActivity.lastSignInDateTime`**. These would catch cases where PSA still reports `EMPL_STATUS = A` but the underlying AD account is disabled or dormant — a gap the current people audit cannot detect.

## Auth path (the core integration question)

With CSS unavailable, the realistic path for a server-side app is the **client-credentials (app-only) flow**:

1. Register an app in the BC Gov Entra tenant. Obtain `tenant_id`, `client_id`, and a `client_secret` (or certificate).
2. Request **Application permissions** — candidates in descending order of scope:
   - `User.ReadBasic.All` — displayName, mail, UPN, jobTitle, department. Easiest to get approved.
   - `User.Read.All` — full user profile including `accountEnabled`, `signInActivity`, manager.
   - `Directory.Read.All` — broad directory read. Hardest to get approved.
   - `User-PhotoRead.All` — profile photos.
3. Acquire a token from `https://login.microsoftonline.com/{tenant_id}/oauth2/v2.0/token` with `grant_type=client_credentials` and `scope=https://graph.microsoft.com/.default`. Cache the token in `app_settings` (typically 60-minute TTL).
4. Call `https://graph.microsoft.com/v1.0/users/{upn}` with `Authorization: Bearer <token>`.

Credentials slot into `app_settings` the same way the demographic token does today. Implementation would be a `includes/graph_client.php` sibling of `includes/demographic_client.php`.

### The real gating issue

**This is not a code problem; it is an approval problem.** Application permissions like `User.Read.All` read every user in the directory without any signed-in user context. Tenant admins (OCIO / identity team) apply higher scrutiny to these grants than to delegated-permission apps. Expect a security review and a justified, narrow scope.

Recommended starting point: **`User.ReadBasic.All` only**, justified as "dormant / disabled account flagging in the people audit." Expand scope later once the integration has a track record.

### Alternative paths considered

- **Delegated flow (on-behalf-of)**: Requires user sign-in through an OIDC broker. Would mean adding CSS (or another broker) to this app, which is a much larger change than just Graph itself.
- **Managed identity**: Not applicable — the app is not hosted in Azure.
- **Hybrid**: Keep IWA for auth, add CSS only for Graph token acquisition. Possible but awkward dual-auth; not recommended.

## Concrete integration points

If approval landed, the highest-value places Graph would plug into this codebase:

1. **`tools/people-audit.php`** — add a Graph pass that sets an additional audit flag when `accountEnabled = false` or `lastSignInDateTime` is >90 days ago. Complements (does not replace) EMPL_STATUS. The flag would be surfaced on `people.php` alongside existing `empl_status_*` flags.
2. **`onboarding.php`** — cross-check the IDIR being onboarded against Graph to confirm a live enabled account before trusting PSA's pre-fill. Mitigates the edge case where a new hire's PSA record lags behind AD provisioning.
3. **Profile photos** — on first onboarding, fetch `/users/{upn}/photo/$value` and persist through `includes/profile_image_service.php`. Users can still override manually via the existing upload flow.
4. **LearningHUB partner contact lookup** (`learninghub/lookup-contact.php`, `learninghub/lookup-person.php`) — adds a liveness check on top of the PSA lookup. Catches people who left government but are still in a cached PSA snapshot.
5. **Org hierarchy / teams** — `/users/{upn}/manager` recursively could seed or validate the `teams` / `functions_people` graph, which is currently manually maintained.

## Tradeoffs

- **Additive, not substitutive.** Graph does not replace PSA: `level3_branch`, EMPL_STATUS, and PS reporting structure are not in Entra. The app ends up with *two* external dependencies instead of one.
- **OCIO paperwork cost is real.** Tenant admin consent for Application permissions is non-trivial to secure.
- **Dormant-account detection is the load-bearing justification.** If that is not a real operational pain point, the integration is probably not worth the approval effort just for nicer profile photos or manager-chain seeding.
- **Entra P1 dependency for `signInActivity`.** Confirm the tenant has the licensing required before committing to this as a justification.

## Recommended next steps

1. Confirm whether dormant / disabled-account detection is a real operational need (ask the people who run the current people audit).
2. Confirm tenant licensing for `signInActivity`.
3. If yes to both, draft a scoped app-registration request (`User.ReadBasic.All` only, with `User.Read.All` as a follow-up if needed) and open the conversation with the identity team.
4. Build `includes/graph_client.php` as a thin sibling of `includes/demographic_client.php` behind an `app_settings` feature flag, and prototype the audit-pass enhancement in `tools/people-audit.php` against a single test IDIR before batch rollout.

## Related files

- `includes/demographic_client.php` — pattern to mirror for `graph_client.php`
- `includes/auth.php` — current auth path; confirms no OIDC / CSS integration
- `includes/app_settings.php` — where Graph credentials would be stored (encrypted)
- `tools/people-audit.php` — primary integration target
- `settings/` — where a Graph config page would live, alongside demographic API and CHES config
