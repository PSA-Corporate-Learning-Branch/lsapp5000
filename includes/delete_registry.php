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
