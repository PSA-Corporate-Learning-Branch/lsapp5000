function buildAuditPages(openAccessCode) {
    return [
        { path: '/', name: 'Dashboard' },
        // ci_router.php presents an unknown IDIR for this route so it renders the
        // access-request form instead of redirecting an onboarded user away.
        { path: '/onboarding.php', name: 'Onboarding' },

        { path: '/courses.php', name: 'Courses List' },
        { path: '/courses.php?status[]=Active&hub_include=yes', name: 'Courses Filtered List' },
        { path: '/course.php?id=FCON', name: 'Course View' },
        { path: '/course.php?id=FCON&tab=classes', name: 'Course Classes Tab' },
        { path: '/course.php?id=FCON&cl_tab=past', name: 'Course View Past Classes Tab' },
        { path: '/course.php?id=FCON&cl_tab=calendar', name: 'Course View Calendar Tab' },
        { path: '/course.php?id=FCON&tab=survey', name: 'Course Survey Tab' },
        { path: '/course.php?id=FCON&tab=reviews', name: 'Course Reviews Tab' },
        { path: '/course_edit.php?id=FCON', name: 'Course Edit' },
        { path: '/course.php?id=FCON&tab=changes', name: 'Course Changes Tab' },
        { path: '/course.php?id=FCON&tab=changes&ch_tab=completed', name: 'Course Changes Completed Tab' },
        { path: '/course.php?id=FCON&tab=changes&ch_tab=timeline', name: 'Course Changes Timeline Tab' },
        { path: '/course.php?id=FCON&tab=scheduling', name: 'Course Scheduling Tab' },
        { path: '/course_request.php', name: 'Course Request Form' },
        { path: '/requested_courses.php', name: 'Requested Courses' },
        { path: '/requests.php', name: 'Service Requests' },

        { path: '/classes.php', name: 'Classes List' },
        { path: '/classes.php?tab=past', name: 'Classes Past Tab' },
        { path: '/classes.php?tab=calendar', name: 'Classes Calendar Tab' },
        { path: '/class.php?id=CLS-001', name: 'Class Detail' },
        { path: '/class_edit.php?id=CLS-001', name: 'Class Edit' },
        { path: '/class-bulk-insert.php?courseid=FCON', name: 'Request Class Dates' },

        { path: '/people.php', name: 'People List' },
        { path: '/person.php?id=jmoreau', name: 'Person View' },
        { path: '/person.php?id=jmoreau&tab=facilitating', name: 'Person Facilitating Tab' },
        { path: '/person.php?id=jmoreau&tab=facilitating&cl_tab=past', name: 'Person Facilitating Past Tab' },
        { path: '/person.php?id=jmoreau&tab=facilitating&cl_tab=calendar', name: 'Person Facilitating Calendar Tab' },
        { path: '/person.php?id=jmoreau&tab=requests', name: 'Person Requests Tab' },
        { path: '/person_edit.php?id=jmoreau', name: 'Person Edit' },

        { path: '/teams.php?expand', name: 'Teams' },
        { path: '/teams_admin.php', name: 'Teams Admin' },
        { path: '/function-map.php', name: 'Function Map' },

        { path: '/partners/', name: 'Partners List' },
        { path: '/partners/?tab=courses', name: 'Partner Course Submissions' },
        { path: '/partners/?tab=requests', name: 'Partner Requests' },
        { path: '/partners/aliases.php', name: 'Partner Aliases' },
        { path: '/partner_view.php?id=1', name: 'Partner View' },
        { path: '/partners-development/', name: 'Dev Partners List' },
        { path: '/partners-development/create.php', name: 'Dev Partner Create' },
        { path: '/partners-development/view.php?id=1', name: 'Dev Partner View' },
        { path: '/partners-development/edit.php?id=1', name: 'Dev Partner Edit' },

        { path: '/venues/', name: 'Venues List' },
        { path: '/venues/view.php?id=1', name: 'Venue View' },
        { path: '/venues/create.php', name: 'Venue Create' },
        { path: '/venues/edit.php?id=1', name: 'Venue Edit' },

        { path: '/course-changes/', name: 'Change Requests List' },
        { path: '/course-changes/guidance.php', name: 'Change Request Guidance' },
        { path: '/course-changes/create.php?courseid=FCON', name: 'Create Change Request' },
        { path: '/course-changes/create.php?courseid=FCON&step=2&a11y_seed=1', name: 'Create Change Request Step 2' },
        { path: '/course-changes/create.php?courseid=FCON&step=3&a11y_seed=1', name: 'Create Change Request Step 3' },
        { path: '/course-changes/create.php?courseid=FCON&step=4&a11y_seed=1', name: 'Create Change Request Step 4' },
        { path: '/course-changes/create.php?courseid=FCON&step=5&a11y_seed=1', name: 'Create Change Request Step 5' },
        { path: '/course-changes/create.php?courseid=FCON&step=6&a11y_seed=1', name: 'Create Change Request Step 6' },
        { path: '/course-changes/create.php?courseid=FCON&step=7&a11y_seed=1', name: 'Create Change Request Step 7' },
        { path: '/course-changes/create.php?courseid=FCON&step=8&a11y_seed=1', name: 'Create Change Request Step 8' },
        { path: '/course-changes/view.php?id=CHG-TEST-001', name: 'View Change Request' },
        { path: '/course-changes/view.php?id=CHG-TEST-001&new=1', name: 'View Change Request New Modal' },
        { path: '/course-changes/edit.php?id=CHG-TEST-001', name: 'Edit Change Request' },

        { path: '/course_roles.php', name: 'Course Team Roles' },
        { path: '/course_roles.php?role=Course+Steward', name: 'Course Team Roles Steward Filter' },
        { path: '/course_team_roles_admin.php', name: 'Course Team Roles Admin' },

        { path: '/settings/email-notifications.php?tab=templates', name: 'Email Templates' },
        { path: '/settings/email-template-edit.php?slug=partner-request-team-notify', name: 'Email Template Edit' },
        { path: '/settings/email-notifications.php?tab=log', name: 'Email Log' },
        { path: '/settings/email-notifications.php?tab=ches', name: 'Email CHES Settings' },
        { path: '/settings/email-notifications.php?tab=redirect', name: 'Email Redirect Settings' },
        { path: '/settings/email-notifications.php?tab=digest', name: 'Email Digest Settings' },

        { path: '/sync/index.php', name: 'Sync Dashboard' },
        { path: '/sync/index.php?tab=enrolment', name: 'Enrolment Sync' },
        { path: '/sync/history.php', name: 'Sync History' },

        { path: '/admin.php', name: 'Admin Dashboard' },
        { path: '/verify-import.php?tab=import', name: 'Import Verification Import Tab' },
        { path: '/verify-import.php?tab=cross', name: 'Import Verification Cross Tab' },
        { path: '/audit/', name: 'Audit Log' },
        // Activity seeded by seed-lighthouse-data.php: people, a sync, a deletion
        // and link-table rows in the default 14 days; the seed's own import in
        // the 90-day view (long posts); no feedback-thread activity, so the
        // thread filter shows the empty state.
        { path: '/activity.php', name: 'Activity Feed' },
        { path: '/activity.php?days=90', name: 'Activity Feed 90 Days' },
        { path: '/activity.php?filtered=1&kind[]=thread', name: 'Activity Feed No Results' },
        { path: '/taxonomy.php', name: 'Taxonomy' },
        { path: '/taxonomy.php?tab=audiences', name: 'Taxonomy Audiences' },
        { path: '/taxonomy.php?tab=delivery_methods', name: 'Taxonomy Delivery Methods' },
        { path: '/taxonomy.php?tab=platforms', name: 'Taxonomy Platforms' },
        { path: '/settings/', name: 'Settings Hub' },
        { path: '/settings/github.php', name: 'GitHub Settings' },
        { path: '/settings/demographic-api.php', name: 'Demographic API Settings' },
        { path: '/settings/scheduler.php', name: 'Scheduler Settings' },
        { path: '/settings/backup-status.php', name: 'Backup Status' },
        { path: '/settings/data-import.php', name: 'Data Import Settings' },
        { path: '/settings/page-feedback.php', name: 'Page Feedback Settings' },

        { path: '/content-inventory/', name: 'Content Inventory Dashboard' },
        { path: '/content-inventory/files.php', name: 'Content Inventory Files' },
        { path: '/content-inventory/folder-detail.php?path=test-course', name: 'Content Inventory Folder Detail' },
        { path: '/content-inventory/queue.php', name: 'Content Inventory Queue' },

        { path: '/queries/', name: 'Saved Queries List' },
        { path: '/queries/create.php', name: 'Saved Query Create' },
        { path: '/queries/run.php?id=1', name: 'Saved Query Run' },
        { path: '/queries/edit.php?id=1', name: 'Saved Query Edit' },

        { path: '/documentation/', name: 'Documentation Hub' },
        { path: '/documentation/github-doc.php?path=docs/test-guide.md', name: 'Documentation Page View' },
        { path: '/documentation/new.php', name: 'Documentation New Page' },
        { path: '/documentation/ical-subscribe.php', name: 'Documentation iCal Subscribe' },
        { path: '/links/', name: 'Link Manager' },

        { path: '/newsletters/', name: 'Emailer Dashboard' },
        { path: '/newsletters/templates.php', name: 'Newsletter Templates' },
        { path: '/newsletters/newsletter_edit.php?id=1', name: 'Newsletter Edit' },
        { path: '/newsletters/newsletter_dashboard.php?newsletter_id=1', name: 'Newsletter Dashboard' },
        { path: '/newsletters/send_newsletter.php?newsletter_id=1', name: 'Send Newsletter' },
        { path: '/newsletters/import_csv.php?newsletter_id=1', name: 'Newsletter CSV Import' },
        { path: '/newsletters/campaign_view.php?campaign_id=1', name: 'Campaign View' },
        // No &start=1 — that would actually begin sending; the bare page is the pre-send monitor UI.
        { path: '/newsletters/campaign_monitor.php?campaign_id=1', name: 'Campaign Monitor' },
        // Public confirmation page; token is seeded. Visiting consumes the token,
        // so light mode renders "confirmed" and dark mode renders "expired".
        { path: '/newsletters/confirm.php?token=a1b2c3d4a1b2c3d4a1b2c3d4a1b2c3d4a1b2c3d4a1b2c3d4a1b2c3d4a1b2c3d4', name: 'Newsletter Confirm' },

        { path: '/surveys/', name: 'Surveys Dashboard' },
        { path: '/surveys/report.php?id=1', name: 'Survey Report' },
        { path: '/surveys/edit.php?id=1', name: 'Survey Edit' },

        { path: '/open-access-code-manager.php', name: 'Open Access Code Manager' },
        openAccessCode
            ? { path: `/?course=test-oa&accesscode=${encodeURIComponent(openAccessCode)}`, name: 'Open Access Course Page', basePath: '/openaccess' }
            : { path: '/', name: 'Open Access Course Page', basePath: '/openaccess', skipReason: 'No open access code configured for audit' },

        { path: '/scheduling/', name: 'Scheduling Terms' },
        { path: '/scheduling/create-term.php', name: 'Create Scheduling Term' },
        { path: '/scheduling/my-schedule.php', name: 'My Schedule Assignments' },
        { path: '/scheduling/term.php?id=4', name: 'Scheduling Term Week View' },
        { path: '/scheduling/term.php?id=4&view=month', name: 'Scheduling Term Month View' },
        { path: '/scheduling/edit-term.php?id=4', name: 'Scheduling Edit Term' },
        { path: '/scheduling/edit-class.php?id=1', name: 'Scheduling Edit Class' },
        { path: '/scheduling/edit-series.php?series=SER-TEST-001', name: 'Scheduling Edit Series' },
        { path: '/scheduling/frequencies.php', name: 'Scheduling Frequencies' },
        { path: '/scheduling/add-class.php?term_id=4&course=FCON', name: 'Scheduling Add Class' },

        { path: '/timeoff/', name: 'Team Calendar' },
        { path: '/timeoff/my.php', name: 'My Time Off' },
        { path: '/timeoff/admin.php', name: 'Leave Calendar Admin' },
        { path: '/timeoff/admin.php?tab=holidays', name: 'Leave Calendar Holidays' },
        { path: '/timeoff/admin.php?tab=types', name: 'Leave Calendar Types' },

        { path: '/feedback/', name: 'Feedback Kanban' },
        { path: '/feedback/?view=table', name: 'Feedback Table' },
        { path: '/feedback/thread.php?id=1', name: 'Feedback Thread' },

        { path: '/search.php?q=leadership', name: 'Search Results' },

        { path: '/', name: 'Resource Reviews List', basePath: '/resource-review' },
        { path: '/create.php', name: 'Resource Review Create', basePath: '/resource-review' },
        { path: '/view.php?id=RR-001', name: 'Resource Review View', basePath: '/resource-review' },
        { path: '/edit.php?id=RR-001', name: 'Resource Review Edit', basePath: '/resource-review' },

        { path: '/', name: 'LearningHub Landing', basePath: '/learninghub' },
        { path: '/partners/new-partner-form.php', name: 'LearningHub New Partner Form', basePath: '/learninghub' },
        // lighthouse-user is a super, so the hub's admin override grants the full
        // partner dashboard for the seeded partner (id=1).
        { path: '/partners/dashboard.php?partnerid=1', name: 'LearningHub Partner Dashboard', basePath: '/learninghub' },
    ];
}

module.exports = {
    buildAuditPages,
};
