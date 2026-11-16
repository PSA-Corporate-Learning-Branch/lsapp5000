<?php

/**
 * Delete registry — the code-owned allowlist of entity types a super user may
 * hard-delete through the shared delete harness (delete.php + delete_service.php).
 *
 * This file is PURE: no database, no session, no output. That is deliberate —
 * DeleteRegistryTest exercises it with no fixture, exactly like
 * dashboard_widgets.php / course_columns.php. The per-entity behaviour (label
 * text, dependent counts, side-effect cleanup) lives in delete_service.php and
 * is referenced here by FUNCTION NAME (a string), never as a closure, so this
 * file never needs to pull in db_connection.php.
 *
 * Each entry:
 *   label            Human name shown on the confirm page.
 *   table            Parent table the row lives in.
 *   pk               Primary-key column on `table`.
 *   min_role         Minimum role_level allowed to delete (2 = super for all
 *                    Phase 0 entities). Forward-looking: the endpoint hard-gates
 *                    super today; a future admin-deletable entity would make the
 *                    endpoint read this.
 *   describe         fn(PDO,string $id): ?array — {exists,title,subtitle}. Null
 *                    or exists=false means "not found".
 *   counts           fn(PDO,string $id): array<string,int> — dependent counts
 *                    shown on the confirm page ("3 comments, 1 attachment…").
 *   pre_collect      fn(PDO,string $id): array|null — data captured BEFORE the
 *                    delete that the after_commit hook needs (e.g. on-disk file
 *                    names, gone from the DB once the cascade runs). '' = none.
 *   after_commit     fn(PDO $db, array $collected): array|null — best-effort side
 *                    effects run AFTER the transaction commits (unlink files,
 *                    republish a feed). Receives $db because some hooks need it.
 *                    Must never be able to undo the committed delete. '' = none.
 *   cascade_children Tables SQLite removes automatically via ON DELETE CASCADE.
 *                    Documentation only — the DB does the work — but surfaced so
 *                    the confirm page and reviewers can see the blast radius.
 *   manual_teardown  Ordered list of ['sql'=>..., 'bind'=>fn($id)=>array] specs
 *                    for children that do NOT cascade and must be deleted by
 *                    hand, in order, before the parent. Empty when every child
 *                    cascades (as for the change-request canary).
 *   confirm_token    What the super must type to confirm. 'pk' = the record's
 *                    own primary key (see delete_service.php for why the changeid
 *                    is the right token for a change request).
 *   list_url         Base-relative path (NO APP_BASE_PATH — the endpoint prepends
 *                    it) to return to after a successful delete: the record is
 *                    gone, so go to its list.
 *   record_url       Base-relative path the record lives at, ending so the
 *                    url-encoded id can be appended. Used as the return target
 *                    when a delete is refused (bad token) or fails.
 */

/**
 * @return array<string, array<string, mixed>> entity type => registry entry
 */
function deleteRegistry(): array
{
    return [
        'course_change_request' => [
            'label'            => 'Course Change Request',
            'table'            => 'courses_changes',
            'pk'               => 'changeid',
            'min_role'         => 2,
            'describe'         => 'deleteDescribeCourseChangeRequest',
            'counts'           => 'deleteCountsCourseChangeRequest',
            'pre_collect'      => 'deleteCollectFilesCourseChangeRequest',
            'after_commit'     => 'deleteUnlinkFilesCourseChangeRequest',
            // All four reference courses_changes(changeid) ON DELETE CASCADE
            // (schema.sql:839,851,861,872). SQLite removes them inside the
            // parent DELETE and each fires its own audit _del trigger.
            'cascade_children' => [
                'courses_changes_comments',
                'courses_changes_timeline',
                'courses_changes_links',
                'courses_changes_files',
            ],
            'manual_teardown'  => [],
            'confirm_token'    => 'pk',
            'list_url'         => '/course-changes/index.php',
            'record_url'       => '/course-changes/view.php?id=',
        ],
        'class' => [
            'label'            => 'Class',
            'table'            => 'classes',
            'pk'               => 'class_id',
            'min_role'         => 2,
            'describe'         => 'deleteDescribeClass',
            'counts'           => 'deleteCountsClass',
            'pre_collect'      => '',
            'after_commit'     => 'deleteAfterCommitClass',
            // classes_changes and classes_notes are ON DELETE CASCADE
            // (schema.sql:363,373); classes_people is NO ACTION (schema.sql:436)
            // and so must be torn down by hand first — see manual_teardown.
            'cascade_children' => [
                'classes_changes',
                'classes_notes',
            ],
            'manual_teardown'  => [
                ['sql' => 'DELETE FROM classes_people WHERE class_id = ?'],
            ],
            'confirm_token'    => 'pk',
            'list_url'         => '/classes.php',
            'record_url'       => '/class.php?id=',
        ],
        'course' => [
            'label'            => 'Course',
            'table'            => 'courses',
            'pk'               => 'course_id',
            'min_role'         => 2,
            'describe'         => 'deleteDescribeCourse',
            'counts'           => 'deleteCountsCourse',
            'pre_collect'      => 'deleteCollectCourse',
            'after_commit'     => 'deleteAfterCommitCourse',
            // Direct ON DELETE CASCADE children of courses (courses_related_courses
            // cascades on BOTH its course_id and related_course_id sides).
            'cascade_children' => [
                'courses_related_courses',
                'courses_course_technologies',
                'courses_hosting_platforms',
                'courses_learning_outcomes',
                'course_partner_history',
            ],
            // Leaves-first. Order is load-bearing: every NO ACTION descendant must
            // go before its parent (foreign_keys is ON), and the no-FK orphan
            // (course_repo_conversion_jobs) must be swept explicitly. Tables that
            // cascade from a parent already deleted here are omitted — deleting
            // classes cascades classes_changes/notes; deleting courses_changes
            // cascades its comments/timeline/links/files; deleting
            // scheduling_classes cascades scheduling_assignments. See #272 Phase 2.
            'manual_teardown'  => [
                ['sql' => 'DELETE FROM session_attendance WHERE session_id IN (SELECT id FROM cohort_sessions WHERE cohort_id IN (SELECT id FROM cohorts WHERE course_id = ?))'],
                ['sql' => 'DELETE FROM cohort_completions WHERE cohort_enrollment_id IN (SELECT id FROM cohort_enrollments WHERE cohort_id IN (SELECT id FROM cohorts WHERE course_id = ?))'],
                ['sql' => 'DELETE FROM cohort_sessions WHERE cohort_id IN (SELECT id FROM cohorts WHERE course_id = ?)'],
                ['sql' => 'DELETE FROM cohort_enrollments WHERE cohort_id IN (SELECT id FROM cohorts WHERE course_id = ?)'],
                ['sql' => 'DELETE FROM facilitators WHERE cohort_id IN (SELECT id FROM cohorts WHERE course_id = ?)'],
                ['sql' => 'DELETE FROM cohorts WHERE course_id = ?'],
                ['sql' => 'DELETE FROM completions WHERE enrollment_id IN (SELECT id FROM enrollments WHERE course_id = ?)'],
                ['sql' => 'DELETE FROM scorm_data WHERE enrollment_id IN (SELECT id FROM enrollments WHERE course_id = ?)'],
                ['sql' => 'DELETE FROM enrollments WHERE course_id = ?'],
                ['sql' => 'DELETE FROM classes_people WHERE class_id IN (SELECT class_id FROM classes WHERE course_id = ?)'],
                ['sql' => 'DELETE FROM classes WHERE course_id = ?'],
                // courses_changes keys on `courseid` (no underscore); cascades its children.
                ['sql' => 'DELETE FROM courses_changes WHERE courseid = ?'],
                ['sql' => 'DELETE FROM course_changes WHERE course_id = ?'],
                ['sql' => 'DELETE FROM scheduling_classes WHERE course_id = ?'],
                ['sql' => 'DELETE FROM course_scheduling_config WHERE course_id = ?'],
                ['sql' => 'DELETE FROM course_scheduling_notes WHERE course_id = ?'],
                ['sql' => 'DELETE FROM courses_links WHERE course_id = ?'],
                ['sql' => 'DELETE FROM courses_notes WHERE course_id = ?'],
                ['sql' => 'DELETE FROM courses_people WHERE course_id = ?'],
                ['sql' => 'DELETE FROM courses_development_partners WHERE course_id = ?'],
                ['sql' => 'DELETE FROM resource_reviews WHERE course_id = ?'],
                // No FK — orphaned if not swept explicitly.
                ['sql' => 'DELETE FROM course_repo_conversion_jobs WHERE course_id = ?'],
            ],
            'confirm_token'    => 'pk',
            'list_url'         => '/courses.php',
            'record_url'       => '/course.php?id=',
            'warnings'         => [
                'The GitHub repository will NOT be deleted — the repo and its content remain on GitHub. Remove it there separately if you want it gone.',
                'Published course-site folders (private and public) and the open-access page will be removed, and the calendar feed republished.',
            ],
        ],
        // ── Phase 3: cheap wins (leaves / block-if-in-use) ──
        'access_request' => [
            'label'            => 'Access Request',
            'table'            => 'access_requests',
            'pk'               => 'id',
            'min_role'         => 2,
            'describe'         => 'deleteDescribeAccessRequest',
            'counts'           => 'deleteNoDependentCounts',
            'pre_collect'      => '',
            'after_commit'     => '',
            'cascade_children' => [],
            'manual_teardown'  => [],
            'confirm_token'    => 'pk',
            // No per-record page; return to the Requests tab. The id appended to
            // record_url lands in a harmless query param.
            'list_url'         => '/people.php?tab=requests',
            'record_url'       => '/people.php?tab=requests&req=',
        ],
        'resource_review' => [
            'label'            => 'Resource Review',
            'table'            => 'resource_reviews',
            'pk'               => 'review_id',
            'min_role'         => 2,
            'describe'         => 'deleteDescribeResourceReview',
            'counts'           => 'deleteNoDependentCounts',
            'pre_collect'      => '',
            'after_commit'     => '',
            'cascade_children' => [],
            'manual_teardown'  => [],
            'confirm_token'    => 'pk',
            'list_url'         => '/resource-review/index.php',
            'record_url'       => '/resource-review/view.php?id=',
        ],
        'venue' => [
            'label'            => 'Venue',
            'table'            => 'venues',
            'pk'               => 'venue_id',
            'min_role'         => 2,
            'describe'         => 'deleteDescribeVenue',
            'counts'           => 'deleteNoDependentCounts',
            'pre_collect'      => '',
            'after_commit'     => '',
            'cascade_children' => [],
            'manual_teardown'  => [],
            // Refuse while any class references the venue (classes carry a
            // denormalized venue_name snapshot, so the venue row is safe to keep).
            'blockers'         => 'deleteBlockersVenue',
            'confirm_token'    => 'pk',
            'list_url'         => '/venues/',
            'record_url'       => '/venues/view.php?id=',
        ],
        'development_partner' => [
            'label'            => 'Development Partner',
            'table'            => 'development_partners',
            'pk'               => 'id',
            'min_role'         => 2,
            'describe'         => 'deleteDescribeDevelopmentPartner',
            'counts'           => 'deleteCountsDevelopmentPartner',
            'pre_collect'      => '',
            'after_commit'     => '',
            // The course links cascade away (the courses themselves are untouched,
            // they just lose the development-partner association).
            'cascade_children' => ['courses_development_partners'],
            'manual_teardown'  => [],
            'confirm_token'    => 'pk',
            'list_url'         => '/partners-development/index.php',
            'record_url'       => '/partners-development/edit.php?id=',
        ],
    ];
}

/**
 * Look up one registry entry, or null if the type is not a known deletable
 * entity. The single choke point that turns a request-supplied `type` string
 * into a trusted entry — callers must treat a null return as "reject".
 *
 * @return array<string, mixed>|null
 */
function deleteRegistryEntry(string $type): ?array
{
    return deleteRegistry()[$type] ?? null;
}
