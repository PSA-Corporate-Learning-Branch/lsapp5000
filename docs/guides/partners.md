# Partners

This guide covers the **Corporate Partners** area at `/partners/`. It is used to review partner requests submitted through the LearningHUB partner-facing flow and to maintain approved partner records.

## What This Area Is For

Use the Partners area to:

- review new partner requests
- approve or reject submissions
- maintain partner details after approval
- manage partner contacts
- trigger partner approval emails automatically

This area is distinct from [Development Partners](development-partners.md), which tracks organizations involved in building course content.

## Access

- browse partner records: authenticated users
- approve, reject, create, edit, delete: admin-level actions

## Common Tasks

### Review a new partner request

1. Open `/partners/`
2. Filter to pending or newly submitted records
3. Review the partner details and contact information
4. Approve or reject the request

Approving a partner updates its status and triggers the configured partner approval emails.

### Edit an existing partner

Admins can update:

- name and slug
- description
- partner link
- employee-facing contact text
- status
- contact records

### Manage partner contacts

Contacts are used both for record-keeping and for approval-related email delivery. Keep contact email addresses current if partner-facing notifications matter operationally.

## Related Workflows

- partner requests originate in the LearningHUB partner flow
- approved partners can be linked to courses
- partner approvals feed the event-driven email system

See:

- [Newsletter Emailer](newsletter-emailer.md)
- [Auto Email System](auto-email-system.md)
- [Courses and Classes](courses-and-classes.md)

## Troubleshooting

### Approval email did not send

Check:

- CHES configuration
- active email templates for `partner.approved`
- the email log and queue

See:

- [Application Settings](admin/settings.md)
- [Auto Email System](auto-email-system.md)

### Partner cannot be found in course editing

Confirm the partner exists and is in the expected status. Then re-open the course edit form.

## Related

- [Development Partners](development-partners.md)
- [Auto Email System](auto-email-system.md)
