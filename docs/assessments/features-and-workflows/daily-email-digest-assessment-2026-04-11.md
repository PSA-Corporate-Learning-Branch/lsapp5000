# Daily Email Digest Assessment

**Date:** 2026-04-11
**Status:** Recommended design

## Goal

Add a person profile-level option for daily digest delivery of internal notification emails so opted-in staff receive one summary email at the end of the day instead of one email per triggering action.

This assessment covers the main application notification system only. It does **not** apply to the separate newsletter/campaign emailer.

## Current State

LSApp currently has two separate outbound email paths:

- newsletter campaigns use the separate newsletters database and queue
- application notifications use the main database tables `email_templates`, `email_log`, and `email_queue`

The main notification flow is:

1. Application code calls `triggerEmailEvent()`
2. Active templates for that event are loaded
3. Recipients are resolved
4. Subject and body are rendered immediately
5. One `email_queue` row is inserted per recipient
6. `tools/process_email_queue.php` sends queued rows via CHES every minute

Key implementation points:

- Main event entrypoint: [`includes/email_service.php`](../../includes/email_service.php)
- Queue processor: [`tools/process_email_queue.php`](../../tools/process_email_queue.php)
- Main email schema: [`database/schema.sql`](../../database/schema.sql)
- Profile edit UI: [`person_edit.php`](../../person_edit.php)

## What the Existing Queue Is Good At

The current `email_queue` is a transport queue. It handles:

- asynchronous delivery
- retry behavior
- rate limiting
- CHES transaction tracking

It is **not** a good place to implement daily digests directly because it stores already-rendered one-email-per-recipient messages intended for immediate delivery. Reusing it as the digest store would mix two different responsibilities:

- "deliver this email"
- "hold this notification item until the daily summary is built"

Those should remain separate.

## Main Constraint

The desired setting is person profile-level, but most notification code currently passes recipients around as raw email addresses rather than person IDs.

Examples:

- course request team notifications
- course change creator/assignee/team notifications
- course update team notifications

That means the clean implementation path is not to rewrite every caller first. Instead, digest handling should be centralized in the email service and resolve recipient emails back to internal `people` rows when possible.

## Recommended Design

### 1. Add a Profile-Level Delivery Preference

Add a new field to `people`, for example:

`email_notification_mode TEXT NOT NULL DEFAULT 'instant'`

Suggested initial values:

- `instant`
- `daily_digest`

This keeps the preference exactly where it belongs: on the person profile.

### 2. Add a Separate Digest Staging Table

Introduce a new main-database table for deferred notification items, for example:

`notification_digest_items`

Suggested columns:

- `id`
- `person_idir`
- `recipient_email`
- `template_id`
- `template_slug`
- `event_trigger`
- `source_subject`
- `source_body_text`
- `source_body_html`
- `context_json`
- `digest_date`
- `created_at`
- `batched_at`
- `email_queue_id`
- `status`
- `last_error`

Purpose:

- store one deferred notification item per recipient
- preserve enough information to render a useful digest later
- keep digest behavior separate from immediate transport delivery

### 3. Add a Template-Level Digest Eligibility Flag

Not every automated email should be digestible.

Add a field on `email_templates`, for example:

`allow_daily_digest INTEGER NOT NULL DEFAULT 0`

This keeps control close to the template and avoids hard-coding too much policy in PHP.

Recommended day-one policy:

- keep confirmations and external-facing emails immediate
- allow digests only for internal FYI/update templates

Examples that are strong digest candidates:

- `course.change.comment`
- `course.change.progress`
- `course.change.closed`
- `course.updated`
- possibly `course.requested.team`

Examples that should remain immediate:

- submitter confirmations
- partner contact emails
- account/access confirmations
- assignment/claim emails if they are intended to prompt action quickly

### 4. Branch in `triggerEmailEvent()`

`triggerEmailEvent()` is the correct interception point.

For each resolved recipient:

1. Attempt to resolve the email to an active internal person
2. If no internal person matches, queue immediately
3. If the template is not digest-eligible, queue immediately
4. If the person preference is `instant`, queue immediately
5. If the person preference is `daily_digest`, insert a digest item instead of an `email_queue` row

This keeps the decision centralized and avoids touching every event caller.

### 5. Add a Daily Digest Processor

Create a new CLI task, for example:

`tools/process_daily_notification_digests.php`

Responsibilities:

- find unsent digest items for the target date
- group by person
- build one digest email per person
- queue that digest email into `email_queue`
- mark those digest items as batched/sent

This preserves the current CHES delivery path. The daily digest processor should not call CHES directly; it should feed the existing transport queue.

### 6. Add a Dedicated Digest Template

Seed a digest template or render it in code.

A template-based approach is preferable because it stays consistent with the existing email architecture. For example:

- slug: `daily-notification-digest`
- event: `notifications.daily_digest`

The digest body should group items in a scan-friendly way, likely by event or template name, with links back into LSApp from the stored context.

## Why This Is the Best Path

This design works with the current architecture instead of fighting it.

Benefits:

- minimal disruption to existing event callers
- keeps immediate delivery behavior intact for non-digest traffic
- keeps newsletter logic completely separate
- preserves the current CHES queue processor
- allows gradual rollout by template
- supports mixed recipient sets where one person gets a digest and another gets an immediate email from the same event

## What Not to Do

### Do Not Turn `email_queue` Into the Digest Store

That would overload one table with two jobs and make it harder to reason about retries, scheduling, and delivery state.

### Do Not Make Digesting a Global On/Off Switch Per Event

The requirement is profile-level opt-in. A single event can target:

- internal staff with profiles
- external submitters
- partner contacts
- dynamic ad hoc recipient lists

Some recipients should digest, others should still receive immediate delivery.

### Do Not Rewrite All Notification Callers Up Front

Most callers do not need to change if digest routing is done centrally in the email service. Large-scale caller rewrites would add risk without much benefit for the initial implementation.

## Scope Boundaries

### In Scope

- profile-level preference for internal people
- daily summary of selected internal notification templates
- new digest staging table
- daily scheduled processor
- digest rendering and queueing through existing infrastructure

### Out of Scope for Phase 1

- newsletters/campaign emailer
- per-template user-level opt-outs
- user-configurable digest send times
- weekly digest mode
- admin analytics/reporting UI for digest items

## Proposed Implementation Plan

### Phase 1: Foundation

1. Add `people.email_notification_mode`
2. Add `email_templates.allow_daily_digest`
3. Create `notification_digest_items`
4. Seed or define the daily digest template

### Phase 2: Profile UI

1. Add the preference control to `person_edit.php`
2. Persist it through `includes/person_edit_helpers.php`
3. Show current value on profile/edit screens as needed

### Phase 3: Service Layer

1. Add helper to resolve recipient email to internal person
2. Add helper to decide immediate vs digest routing
3. Update `triggerEmailEvent()` to route per recipient
4. Log digest deferrals clearly in `email_log` or a related audit path

### Phase 4: Daily Processor

1. Build `tools/process_daily_notification_digests.php`
2. Group unsent items by person and date
3. Queue one digest email per person into `email_queue`
4. Mark digest items as processed
5. Add scheduled task entry

### Phase 5: Template Rollout

Start with noisy internal notifications only. Recommended first set:

- course change comments
- course change progress updates
- course change closed notifications
- course updated notifications

Leave action-oriented or external notifications immediate until the behavior is proven in production.

## Testing Requirements

At minimum, add coverage for:

- opted-in internal recipient receives a digest item instead of an immediate queue row
- instant-mode internal recipient still gets immediate queueing
- external recipient still gets immediate queueing
- mixed recipient list splits correctly by recipient
- non-digest-eligible template bypasses digest preference
- daily processor creates one queued digest email from multiple digest items
- processed digest items are not re-batched on the next run

## Risks

### 1. Email-to-Person Resolution Ambiguity

The current code often identifies recipients by email only. If multiple `people` rows ever share an email, or if stale emails exist, preference routing could be wrong.

Mitigation:

- require exact match to one active person row
- if ambiguous or unmatched, fall back to immediate delivery

### 2. Digesting the Wrong Notifications

If action-oriented notifications are digest-enabled too early, users may miss time-sensitive work.

Mitigation:

- start with low-risk FYI/update templates only
- keep assignment/approval-style notifications immediate initially

### 3. Loss of Visibility Into Deferred Items

Immediate emails are easy to inspect via `email_queue` and `email_log`. Deferred items need equivalent visibility.

Mitigation:

- keep clear status fields in `notification_digest_items`
- optionally add `email_log` entries for deferred events

## Recommended Next Step

Implement this only after converting the assessment into a concrete build spec with:

- exact schema columns
- migration names
- the initial template allowlist
- the digest email layout
- the scheduled send time

The architecture above is the right path forward. It fits the current LSApp design, limits regression risk, and allows phased rollout rather than a system-wide notification rewrite.
