# Open Access

This guide covers LSApp’s public open-access course flow:

- the public course page at `/openaccess/`
- the admin code management page at `/open-access-code-manager.php`

## What Open Access Means Here

Open Access is not anonymous public browsing of the full system. It is a tightly limited public course view gated by a single shared access code.

The public page:

- shows only courses explicitly opted in
- requires the shared access code in the URL
- can show upcoming offerings and day-of-class webinar links

## Access

- `/openaccess/` — public, but code-gated
- `/open-access-code-manager.php` — admin only

## How It Works

An open-access URL looks like:

`/openaccess/?course=<slug>&accesscode=<shared-code>`

The page validates:

1. the shared access code from app settings
2. the course slug
3. the course’s open-access opt-in flag

If any of those checks fail, access is denied.

## Managing the Shared Code

Use **Open Access Code Manager** to:

- view the current shared code
- rotate it
- restore a previously archived code
- review the list of open-access-enabled courses
- copy example URLs for distribution

## Important Operational Warning

Rotating the code invalidates all previously distributed open-access links immediately.

Only rotate the code when:

- you believe it has been over-shared
- access needs to be cut off
- you are prepared to redistribute updated links

## Course Requirements

A course must be explicitly opted into open access before the public page will display it. If a course is not opted in, the public endpoint returns a not-found style response even if the slug is correct.

## Troubleshooting

### A partner says the link no longer works

Check:

- whether the shared code was rotated
- whether the course is still opted into open access
- whether the slug in the URL matches the course short-name slug

### The page says no upcoming offerings

The open-access page only shows future active classes. It does not expose the full internal class list.

## Related

- [Courses and Classes](courses-and-classes.md)
- [Permission Levels](permission-levels.md)
