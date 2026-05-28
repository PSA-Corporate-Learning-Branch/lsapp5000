# BC Gov Teams Meeting Automation Feasibility Assessment

Date: 2026-05-23

## Executive Summary

LSApp can likely automate the creation of Microsoft Teams meeting links for scheduler-created classes, but only if BC Gov approves a narrow Microsoft Graph integration path.

The technically clean solution is not to generate ad hoc Teams links in isolation. It is to create a real Outlook calendar event through Microsoft Graph, enable it as a Teams meeting, and store the returned join URL back into LSApp. That gives the application both artifacts the workflow actually needs:

- a calendar entry
- a meeting link

This is feasible with present-day Microsoft APIs. The core blocker is not API capability. The blocker is BC Gov tenant, identity, and Exchange approval because LSApp is not currently authenticated through an OIDC flow that naturally carries Graph user scopes.

The recommended path is:

1. register an Entra app in the BC Gov tenant
2. grant app-only Graph calendar permission
3. scope that access to one dedicated mailbox/calendar used for scheduled classes
4. create Teams-enabled calendar events from LSApp at class-submission time
5. persist the returned join URL into `classes.WebinarLink`

If BC Gov will not approve app registration plus mailbox-scoped calendar access, this feature is effectively a no-go in the current architecture.

## Scope Of Review

This assessment is based on:

- inspection of the current LSApp scheduler and auth code
- inspection of the prior in-repo Microsoft Graph assessment
- review of current Microsoft Graph documentation for calendar-backed and standalone online meetings
- review of public BC Gov identity and SSO context relevant to IDIR and OIDC-based application integration

Relevant LSApp references reviewed:

- [`includes/auth.php`](../../includes/auth.php)
- [`includes/scheduling_service.php`](../../includes/scheduling_service.php)
- [`scheduling/add-class.php`](../../scheduling/add-class.php)
- [`scheduling/term.php`](../../scheduling/term.php)
- [`includes/helpers.php`](../../includes/helpers.php)
- [`docs/assessments/features-and-workflows/microsoft-graph-api-integration-2026-04-23.md`](./microsoft-graph-api-integration-2026-04-23.md)

External references reviewed:

- Microsoft Graph create event: <https://learn.microsoft.com/en-us/graph/api/calendar-post-events?view=graph-rest-1.0>
- Microsoft Graph online meetings in Outlook calendar: <https://learn.microsoft.com/en-us/graph/outlook-calendar-online-meetings>
- Microsoft Graph API choice guidance: <https://learn.microsoft.com/en-us/graph/choose-online-meeting-api>
- Microsoft Graph create onlineMeeting: <https://learn.microsoft.com/en-us/graph/api/application-post-onlinemeetings?view=graph-rest-1.0>
- Microsoft Graph onlineMeeting createOrGet: <https://learn.microsoft.com/en-us/graph/api/onlinemeeting-createorget?view=graph-rest-1.0>
- Microsoft Graph application access policy for online meetings: <https://learn.microsoft.com/en-us/graph/cloud-communication-online-meeting-application-access-policy>
- Exchange Online RBAC for Applications: <https://learn.microsoft.com/en-us/exchange/permissions-exo/application-rbac>
- Exchange Online application access policies: <https://learn.microsoft.com/en-us/exchange/permissions-exo/application-access-policies>
- Microsoft Graph recurring events: <https://learn.microsoft.com/en-us/graph/outlook-schedule-recurring-events>
- BC Gov IDIR overview: <https://www2.gov.bc.ca/gov/content/governments/services-for-government/information-management-technology/id-services/idir>
- BC Gov SSO / Keycloak appendix: <https://www2.gov.bc.ca/assets/gov/british-columbians-our-governments/services-policies-for-government/information-management-technology/information-privacy/privacy-impact-assessments/corporate/keycloak_appendix_a.pdf>

## Current LSApp State

### Authentication Model

LSApp currently authenticates users through web-server-provided `REMOTE_USER` using IDIR / IWA semantics, not through a modern OIDC sign-in flow.

This is explicit in [`includes/auth.php`](../../includes/auth.php), which expects `REMOTE_USER` in the format `IDIR\\username` and treats that as the authoritative authenticated user context.

This matters because most public Microsoft 365 examples assume delegated Graph calls such as:

- `POST /me/calendar/events`
- `GET /me/calendar`
- `POST /me/onlineMeetings`

Those examples are not directly applicable here. LSApp does not currently receive an OIDC access token that can be forwarded to Microsoft Graph on behalf of the signed-in user.

### Scheduler Lifecycle

The scheduler sub-app already has the right data shape for this feature.

Observed behavior in the current code:

- tentative scheduling classes accept a `webinar_link` field during creation in [`scheduling/add-class.php`](../../scheduling/add-class.php)
- finalized tentative classes are converted into real `classes` rows in `submitTerm()` in [`includes/scheduling_service.php`](../../includes/scheduling_service.php)
- the tentative `webinar_link` is copied into `classes.WebinarLink` during that submission
- webinar links are already surfaced as part of class location and webinar display logic in [`includes/helpers.php`](../../includes/helpers.php)

This means the application already has a natural field and workflow destination for an auto-created Teams meeting URL.

### Correct Integration Point

The correct integration point is not when a tentative slot is first drafted.

The correct integration point is when a finalized term is submitted as real requested classes in `submitTerm()`. At that stage LSApp knows:

- the actual class date
- the start and end time
- the course
- the delivery method
- the facilitator assignments
- whether the class is truly going ahead

That minimizes wasted meeting creation and best matches the current workflow boundary where tentative scheduling becomes operational class data.

## What Microsoft Supports Today

Microsoft Graph currently supports two relevant patterns for Teams meeting creation.

### Option 1: Calendar-Backed Event Creation

This is the best fit for LSApp.

Graph allows an app to create an Outlook calendar event and mark it as an online meeting. The event can be created with:

- `isOnlineMeeting = true`
- `onlineMeetingProvider = teamsForBusiness`

When that succeeds, the returned event includes online meeting information including the Teams join URL.

Why this is the right fit:

- it creates the actual calendar event
- it creates the Teams meeting link at the same time
- it matches the user expectation of a normal Outlook / Teams meeting artifact
- it avoids maintaining one meeting object and one separate calendar object

Important caveat from Microsoft:

- this assumes the mailbox calendar supports online meeting providers
- the tenant and mailbox must be configured so Outlook calendars can create Teams meetings

### Option 2: Standalone Online Meeting Creation

Graph also allows an app to create an `onlineMeeting` directly, or create/reuse one with `createOrGet`.

This returns a Teams join URL, but it does not create a calendar event.

Why this is weaker for LSApp:

- it gives a link without a corresponding Outlook event
- if LSApp also wants a calendar entry, a second API object has to be created and kept in sync
- it introduces needless two-object complexity for a workflow that fundamentally wants a scheduled calendar class

This pattern is only preferable if the real requirement is "just give me a Teams room link" and the calendar entry is irrelevant. That is not the workflow described here.

## Why Generic M365 Docs Mislead In BC Gov

Public Microsoft documentation is mostly written for one of these cases:

- a cloud-native app with delegated user consent
- an app running in a commercial Microsoft 365 tenant with straightforward app registration and consent patterns
- an app where Exchange and Entra administration are already aligned with application integration

LSApp is not in that posture.

This app currently sits in a BC Gov environment where:

- user auth is IDIR / web-server mediated
- the app is not presently CSS / OIDC integrated
- tenant admin consent is centrally controlled
- mailbox access must be justified and tightly scoped

So the technical answer from Microsoft is only half the answer. The other half is whether BC Gov will allow this app to impersonate or act on a mailbox calendar through approved tenant configuration.

## Feasible Integration Paths

### Path A: App-Only Graph Against A Dedicated Mailbox

This is the recommended path.

Design:

- register an Entra application in the BC Gov tenant
- give it `Calendars.ReadWrite` application permission
- scope the app to one dedicated service mailbox or branch mailbox calendar
- have LSApp create class events in that mailbox
- retrieve the returned Teams join URL
- save that link back into `classes.WebinarLink`

Why this is the best fit:

- no change to LSApp sign-in is required
- the app can operate server-to-server
- one mailbox acts as the consistent organizer
- access can be kept narrow and auditable
- it directly supports the "create calendar event and get link back" use case

What must be approved:

- Entra app registration
- Graph application permission consent
- Exchange mailbox scoping
- use of a designated organizer mailbox

### Path B: Replatform LSApp Auth To OIDC / Delegated Graph

This is possible in theory, but much larger in scope.

Design:

- move LSApp to an approved BC Gov OIDC / SSO flow
- obtain user-delegated Graph tokens
- create meetings as the signed-in organizer via `/me/calendar/events`

Why this is not the preferred first path:

- it is an auth-platform project, not just a scheduling feature
- it affects the whole application
- it introduces a much larger test and change surface
- it is disproportionate if the only business goal is automating Teams link creation

### Path C: Standalone OnlineMeeting Creation

This is technically feasible, but only conditionally useful.

Design:

- create `onlineMeeting` or `createOrGet`
- save the returned `joinWebUrl`
- optionally create a separate calendar record elsewhere

This path is only sensible if the actual requirement is a meeting link without strong calendar semantics. That does not appear to be the case.

## Permission And Approval Reality

This is primarily an approval problem, not a coding problem.

### Calendar Permissions

For calendar-backed event creation, Microsoft documents `Calendars.ReadWrite` as the application permission needed to create events in a user calendar.

That is powerful enough to need careful scoping. In BC Gov, the acceptable version of this request is likely:

- app-only access
- one dedicated mailbox
- one narrow scheduling purpose

### Mailbox Scoping

The right control objective is not "LSApp can write to user calendars broadly."

The right control objective is:

- LSApp can write only to the scheduler mailbox calendar used for branch-run classes

Microsoft now steers Exchange mailbox scoping toward Application RBAC, though legacy application access policies still exist in the documentation and may still appear in existing tenant operations. Exact tenant practice in BC Gov needs confirmation from the M365 / Exchange administrators.

### Standalone Meeting Permissions

For `POST /users/{userId}/onlineMeetings`, Microsoft documents `OnlineMeetings.ReadWrite.All` for application access plus an application access policy that authorizes the app to create meetings on behalf of that user.

That is an additional reason not to prefer standalone online meetings for this feature unless calendar-backed creation is blocked.

## Recurrence And Series Handling

LSApp already supports recurring scheduling patterns when creating tentative classes. But those are materialized as multiple `scheduling_classes` rows, not as one durable recurrence object.

Microsoft Graph does support recurring events, but mapping LSApp rows into one Outlook recurring series introduces extra interpretation logic:

- which rows truly belong to one series
- whether exceptions exist
- what happens when only one occurrence changes
- how reschedules are represented after initial creation

For a first implementation, the safer design is:

- create one Teams-enabled calendar event per class row

That is less elegant than a single recurring Outlook series, but it aligns better with the current LSApp data model and avoids fragile recurrence synchronization.

Recurring-series creation could be a later optimization if the branch strongly wants Outlook-side recurrence grouping and the scheduler data model is made more explicit about series semantics.

## Recommended Technical Design For LSApp

### Trigger Point

Create meetings inside `submitTerm()` in [`includes/scheduling_service.php`](../../includes/scheduling_service.php), immediately before or during insertion into `classes`.

### Suggested Flow

For each submitted virtual class:

1. detect whether the delivery method is virtual enough to require a Teams meeting
2. build the event payload from class date, time, course title, and organizer mailbox
3. call Graph to create a calendar event with Teams enabled
4. read back:
   - external event ID
   - join URL
   - any useful conference metadata
5. insert the LSApp class row with `WebinarLink` populated from the returned join URL
6. persist external IDs for later update, cancellation, or drift handling

### Data Additions Worth Considering

The current system can function with only `WebinarLink`, but a durable integration would benefit from storing:

- provider name
- external calendar event ID
- organizer mailbox
- creation timestamp
- sync status
- last sync error

Without that metadata, future edits or cancellations become much harder to reconcile safely.

### Failure Handling

Decide explicitly whether class submission should:

- fail hard if meeting creation fails, or
- succeed and mark the class as needing manual webinar-link completion

Operationally, the second option is probably safer because it prevents the scheduler from being held hostage by transient Graph outages. But it needs visible admin reporting so failed meeting creation does not disappear silently.

## Risks And Constraints

### Approval Risk

The feature can be blocked outright if BC Gov will not approve:

- app registration
- Graph application permission consent
- mailbox-scoped Exchange write access

### Platform Configuration Risk

Even with permission approval, the mailbox used by the app must actually support Teams online meeting creation through Outlook calendar APIs.

### Operational Ownership Risk

Someone must own:

- the service mailbox
- app secret or certificate rotation
- meeting organizer semantics
- troubleshooting failed event creation

### Data Model Risk

If LSApp wants later support for:

- reschedule
- cancellation
- single-occurrence recurrence changes
- organizer handoff

then storing only the URL is insufficient.

## Decision Memo

### Decision Statement

LSApp should proceed only if BC Gov approves a narrow app-only Graph integration against a dedicated scheduler mailbox calendar. It should not begin by replatforming auth or by using standalone online meetings unless the calendar-backed path is specifically blocked.

### Decision Matrix

| Option | Decision | Why |
|---|---|---|
| App-only Graph with dedicated mailbox calendar and Teams-enabled event creation | Go | Best fit for current architecture; no full auth replatform required; produces both calendar event and join URL; can be narrowly scoped |
| Delegated Graph by reworking LSApp onto OIDC / CSS-style auth | Depends on OCIO | Technically valid, but this is a broader identity-platform project and likely disproportionate to the feature |
| Standalone `onlineMeeting` / `createOrGet` as the primary design | No-Go for primary path | Produces a link but not the calendar artifact the workflow actually wants; creates unnecessary sync complexity |
| Broad app access to many user calendars | No-Go | Over-scoped, hard to justify, higher approval risk, poor security posture |
| No Microsoft integration, continue manual link creation | Go as fallback only | Always possible operationally, but does not solve the workflow problem |

### Go / No-Go / Depends On OCIO Matrix

| Question | Go | No-Go | Depends On OCIO |
|---|---|---|---|
| Can LSApp automate Teams meeting creation in principle? | Yes, through Graph calendar APIs | No, if Microsoft integration is disallowed entirely | No |
| Can it do so with the current IDIR / `REMOTE_USER` auth alone? | No | Yes, if "alone" means no extra Microsoft platform work | No |
| Can it do so without changing end-user sign-in? | Yes, via app-only server-to-server integration | No, if BC Gov rejects app-only mailbox access | Yes, because tenant approval is required |
| Can it create both the calendar event and the join link in one API flow? | Yes, with calendar-backed event creation | No, if forced onto standalone `onlineMeeting` only | No |
| Is a full LSApp auth replatform required? | No, not for the recommended path | No | Yes, if BC Gov only permits delegated-user Graph access |
| Is this worth implementing before approval discussions? | No | Yes, as a hard stop on build work | No |

### Recommended Decision

Proceed to approval discovery, not implementation.

The immediate next move should be an architecture and access conversation with BC Gov identity / M365 administrators framed as a narrow mailbox-scoped scheduling integration, not as a general Teams or Graph integration request.

## Recommended Next Steps

1. Confirm whether the business wants one dedicated scheduler mailbox to act as meeting organizer.
2. Ask BC Gov M365 / OCIO whether an Entra app with app-only `Calendars.ReadWrite` scoped to that mailbox is approvable.
3. Confirm whether the target mailbox calendar supports Teams as an online meeting provider.
4. If approved, design the LSApp persistence model for external event IDs and sync state, not just the join URL.
5. Implement the integration at class submission time in `submitTerm()`, with visible failure handling and admin reporting.

## Final Assessment

This feature is possible.

It is not possible purely from the app’s current authentication posture with no Microsoft-side changes. But it is realistically achievable if BC Gov allows a narrow app-only Graph integration against a dedicated mailbox calendar.

That is the load-bearing distinction:

- **possible in Microsoft**: yes
- **possible in LSApp with current code alone**: no
- **possible in BC Gov with targeted OCIO / M365 approval**: likely yes
