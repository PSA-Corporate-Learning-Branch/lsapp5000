<?php

/**
 * Activity feed — the audit log read as social-style "posts".
 *
 * audit_log is written by triggers on every business table, so it is complete
 * and very noisy: on a prod copy, 14 days held 1,895 rows, of which the ELM
 * enrolment sync alone wrote 47 per run and the login stamp wrote an empty-diff
 * `people` row on every sign-in. This file turns that into something a person
 * can read — "lmgood scheduled 3 classes", "ELM enrolment sync updated
 * enrolment on 47 classes" — in three stages:
 *
 *   1. FILTER (activityRowIsFeedWorthy)
 *      An ALLOWLIST of tables (activityEntityRegistry). The feed is visible to
 *      every authenticated user, and audit_log also records leave entries,
 *      people-record edits, settings and saved queries — so nothing appears
 *      until it is deliberately registered here. Then noise is dropped: no-op
 *      updates, bookkeeping-only diffs (modified stamps), read/export
 *      `access` events, and re-saves (activityDropResaves): a form save that
 *      deletes a link row and inserts the identical row again.
 *
 *   2. ROOT (activityRootOf)
 *      Every row is attributed to the thing a person would say they worked on:
 *      a class session `X-3` and its facilitator row `X-3:112` both belong to
 *      class `X`; a comment belongs to its change request. Inserts and deletes
 *      carry the parent in their snapshot; UPDATE triggers store only the diff,
 *      so child updates are resolved by one batched lookup in the loader.
 *
 *   3. GROUP (activityGroupRows)
 *      One post per (actor, subject kind) session: rows join the open post
 *      until the actor goes quiet for ACTIVITY_HUMAN_SESSION_GAP (people) or
 *      ACTIVITY_SYSTEM_BURST_GAP (syncs, CLI, migrations). Grouping is a single
 *      ordered pass, so it is deterministic and APPEND-STABLE: rows arriving
 *      later can only extend the newest post or open another, never change an
 *      existing post's first row — which is what its id is derived from. RSS
 *      guids (phase 2) rely on that.
 *
 * Nothing is materialised: posts are computed per request over a bounded
 * window. The stages above are pure functions (tested without a database);
 * activityFeedLoad() is the only part that queries.
 */

/** Default look-back for the widget and the feed page. */
const ACTIVITY_FEED_DEFAULT_DAYS = 14;

/** Upper bound for the ?days= filter on the feed page. */
const ACTIVITY_FEED_MAX_DAYS = 90;

/**
 * Safety cap on rows read per request. A bulk migration can write thousands of
 * rows in one go; this keeps a request bounded whatever lands in the window.
 * The oldest post at the cap edge may be partial, which is harmless.
 */
const ACTIVITY_FEED_ROW_CAP = 5000;

/** A person is "still in the same session" while their rows are this close. */
const ACTIVITY_HUMAN_SESSION_GAP = 1800;

/** A sync/CLI/migration "burst" ends after this much quiet. */
const ACTIVITY_SYSTEM_BURST_GAP = 900;

/**
 * Fields that change as a side effect of any edit. A diff containing only
 * these is not activity; in a diff with real changes they are just not shown.
 */
const ACTIVITY_BOOKKEEPING_FIELDS = [
    'modified', 'modified_at', 'date_modified', 'updated_at', 'last_accessed_at',
    'modified_by_person_id', 'modified_by_id', 'last_audited_at',
    'synced_at', 'sha', 'size',
    'github_last_synced_at', 'sync_status', 'sync_error',
];

/** classes columns the ELM enrolment sync maintains. */
const ACTIVITY_ENROLMENT_FIELDS = ['enrolled', 'pending_approval', 'waitlisted', 'dropped', 'reserved_seats'];

/** Columns holding a people.id — rendered as the person's name. */
const ACTIVITY_PERSON_FIELDS = [
    'assigned_person_id', 'completed_by_person_id', 'requested_by_person_id',
    'noted_by_person_id', 'assign_to_id', 'created_by_id', 'person_id',
];

/** 0/1 columns — rendered Yes/No. */
const ACTIVITY_BOOLEAN_FIELDS = ['hub_published', 'hub_include_sync', 'urgent', 'dedicated'];

/** Longer values (or any multi-line value) are summarised as "Edited <field>". */
const ACTIVITY_VALUE_MAX_LENGTH = 60;

/**
 * Course link tables whose triggers log under entity_type 'courses' with the
 * course's id: only event_type ("<table>.inserted") names the table. Their
 * rows are edits to the course, never its creation or deletion.
 * Labels: [insert, delete].
 */
const ACTIVITY_COURSE_LINK_TABLES = [
    'courses_hosting_platforms'   => ['Added a hosting platform', 'Removed a hosting platform'],
    'courses_course_technologies' => ['Added a technology', 'Removed a technology'],
    'courses_learning_outcomes'   => ['Added a learning outcome', 'Removed a learning outcome'],
    'courses_related_courses'     => ['Linked a related course', 'Unlinked a related course'],
];

/**
 * Seconds within which a delete and an identical re-insert by the same actor
 * count as one re-save. Saving the course form re-inserts the hosting
 * platform, and saving a class re-inserts its facilitators, whether or not
 * anything changed.
 */
const ACTIVITY_RESAVE_WINDOW = 5;

/**
 * Headline verbs, most significant first. A post's headline uses the highest
 * verb any of its rows earned: opening a change request and then commenting on
 * it reads as "opened", not "commented on".
 */
const ACTIVITY_VERB_PRIORITY = [
    'created', 'deleted', 'cancelled', 'closed',
    'service-completed', 'service-request',
    'progress', 'approval', 'status', 'assigned',
    'facilitator', 'team', 'team-removed',
    'commented', 'note', 'link', 'file', 'owner', 'function',
    'enrolment', 'updated',
];

/**
 * The allowlist: every audit_log entity_type the feed may show, and how each
 * maps to the subject a person would say they worked on.
 *
 *   kind     the subject kind (activitySubjectKinds())
 *   actions  which audit actions count; anything else (rename_idir,
 *            notifications_suppressed, …) is dropped
 *   parent   absent = the row IS the subject (entity_id is its id). Otherwise:
 *              from=id-before  entity_id is "<parent>:<x>" (link tables)
 *              from=id-after   entity_id is "<x>:<parent>"
 *              from=context    the parent is context_json[column] on insert and
 *                              delete; updates carry no snapshot, so the loader
 *                              looks it up: SELECT column FROM <table> WHERE id = ?
 *
 * Deliberately ABSENT — pinned by ActivityFeedServiceTest:
 *   leave_entries (the team sees only out-of-office, never the leave itself),
 *   people updates (identity/HR fields; only "added to the directory" shows),
 *   app_settings, saved_queries, api/calendar tokens, access_requests,
 *   email_templates, partner_contacts, and the derivative courses_changes_timeline
 *   and page_feedback_comment_mentions (each duplicates a row already shown).
 *
 * @return array<string, array{kind: string, actions: list<string>, parent?: array{from: string, column?: string}}>
 */
function activityEntityRegistry(): array
{
    $crud = ['insert', 'update', 'delete'];

    return [
        'courses'                   => ['kind' => 'course', 'actions' => $crud],
        'courses_people'            => ['kind' => 'course', 'actions' => $crud, 'parent' => ['from' => 'id-before']],
        'courses_notes'             => ['kind' => 'course', 'actions' => $crud, 'parent' => ['from' => 'context', 'column' => 'course_id']],
        'courses_links'             => ['kind' => 'course', 'actions' => $crud, 'parent' => ['from' => 'context', 'column' => 'course_id']],

        'classes'                   => ['kind' => 'class', 'actions' => $crud],
        'classes_people'            => ['kind' => 'class', 'actions' => $crud, 'parent' => ['from' => 'id-before']],
        'classes_notes'             => ['kind' => 'class', 'actions' => $crud, 'parent' => ['from' => 'context', 'column' => 'class_id']],
        'classes_changes'           => ['kind' => 'class', 'actions' => $crud, 'parent' => ['from' => 'context', 'column' => 'class_id']],

        'courses_changes'           => ['kind' => 'change', 'actions' => $crud],
        'courses_changes_comments'  => ['kind' => 'change', 'actions' => $crud, 'parent' => ['from' => 'context', 'column' => 'changeid']],
        'courses_changes_links'     => ['kind' => 'change', 'actions' => $crud, 'parent' => ['from' => 'context', 'column' => 'changeid']],
        'courses_changes_files'     => ['kind' => 'change', 'actions' => $crud, 'parent' => ['from' => 'context', 'column' => 'changeid']],

        'page_feedback_threads'     => ['kind' => 'thread', 'actions' => $crud],
        'page_feedback_comments'    => ['kind' => 'thread', 'actions' => $crud, 'parent' => ['from' => 'context', 'column' => 'thread_id']],

        'github_docs'               => ['kind' => 'doc', 'actions' => $crud],
        'documentation_page_owners' => ['kind' => 'doc', 'actions' => $crud],
        'functions_documentation'   => ['kind' => 'doc', 'actions' => $crud, 'parent' => ['from' => 'id-after']],

        'people'                    => ['kind' => 'person', 'actions' => ['insert']],
    ];
}

/**
 * How each subject kind is named and drawn.
 *
 * @return array<string, array{singular: string, plural: string, icon: string, label: string}>
 */
function activitySubjectKinds(): array
{
    return [
        'course' => ['singular' => 'course', 'plural' => 'courses', 'icon' => 'bi-journal-text', 'label' => 'Courses'],
        'class'  => ['singular' => 'class', 'plural' => 'classes', 'icon' => 'bi-calendar-event', 'label' => 'Classes'],
        'change' => ['singular' => 'change request', 'plural' => 'change requests', 'icon' => 'bi-pencil-square', 'label' => 'Change requests'],
        'thread' => ['singular' => 'feedback thread', 'plural' => 'feedback threads', 'icon' => 'bi-chat-square-text', 'label' => 'Page feedback'],
        'doc'    => ['singular' => 'doc page', 'plural' => 'doc pages', 'icon' => 'bi-file-earmark-text', 'label' => 'Documentation'],
        'person' => ['singular' => 'person', 'plural' => 'people', 'icon' => 'bi-person-plus', 'label' => 'New people'],
    ];
}

/**
 * A multi-session class is stored as one `classes` row per session, ids
 * `<base>-0`, `<base>-1`, … where the base is an ELM timestamp id. Only a
 * numeric suffix on a numeric base is a session: legacy ids have no suffix, at
 * least one real id ends in a hex tag (`…-e14b`), and an id in another shape
 * (`CLS-013`) is a class of its own, not session 13 of a class `CLS`.
 */
function activityClassBaseId(string $classId): string
{
    return (string)preg_replace('/^(\d+)-\d+$/', '$1', $classId);
}

/**
 * The real changes in an update's diff, with bookkeeping fields removed.
 *
 * @return array<string, array{old: mixed, new: mixed}>
 */
function activityMeaningfulChanges(?string $changesJson): array
{
    if ($changesJson === null || $changesJson === '') {
        return [];
    }
    $changes = json_decode($changesJson, true);
    if (!is_array($changes)) {
        return [];
    }

    $meaningful = [];
    foreach ($changes as $field => $pair) {
        if (!is_string($field) || in_array($field, ACTIVITY_BOOKKEEPING_FIELDS, true) || !is_array($pair)) {
            continue;
        }
        $meaningful[$field] = ['old' => $pair['old'] ?? null, 'new' => $pair['new'] ?? null];
    }
    return $meaningful;
}

/**
 * Does this audit row belong in the feed at all?
 *
 * @param array<string, mixed> $row An audit_log row
 */
function activityRowIsFeedWorthy(array $row): bool
{
    if (($row['event_type'] ?? '') === 'access') {
        return false;
    }

    $def = activityEntityRegistry()[(string)($row['entity_type'] ?? '')] ?? null;
    if ($def === null || !in_array((string)($row['action'] ?? ''), $def['actions'], true)) {
        return false;
    }

    if (($row['action'] ?? '') === 'update' && activityMeaningfulChanges($row['changes_json'] ?? null) === []) {
        return false;
    }

    return true;
}

/**
 * The subject a row belongs to: ['kind', 'id'], or ['kind', 'lookup'] when the
 * parent is not in the row (a child UPDATE). Null for unregistered tables or a
 * row with no usable id.
 *
 * @param array<string, mixed> $row
 * @return array{kind: string, id: string}|array{kind: string, lookup: array{table: string, pk: string, column: string, id: string}}|null
 */
function activityRootOf(array $row): ?array
{
    $table = (string)($row['entity_type'] ?? '');
    $def = activityEntityRegistry()[$table] ?? null;
    if ($def === null) {
        return null;
    }

    $kind = $def['kind'];
    $entityId = (string)($row['entity_id'] ?? '');
    $parent = $def['parent'] ?? null;

    if ($parent === null) {
        $rootId = $entityId;
    } elseif ($parent['from'] === 'id-before') {
        $rootId = explode(':', $entityId, 2)[0];
    } elseif ($parent['from'] === 'id-after') {
        $rootId = str_contains($entityId, ':') ? explode(':', $entityId, 2)[1] : $entityId;
    } else {
        $column = (string)($parent['column'] ?? '');
        $context = json_decode((string)($row['context_json'] ?? ''), true);
        $value = is_array($context) ? ($context[$column] ?? null) : null;
        if ($value === null || $value === '') {
            if ($entityId === '') {
                return null;
            }
            return ['kind' => $kind, 'lookup' => ['table' => $table, 'pk' => 'id', 'column' => $column, 'id' => $entityId]];
        }
        $rootId = (string)$value;
    }

    if ($rootId === '') {
        return null;
    }
    if ($kind === 'class') {
        $rootId = activityClassBaseId($rootId);
    }

    return ['kind' => $kind, 'id' => $rootId];
}

/**
 * Normalise an audit actor to a comparison key. Actors are IDIRs for people
 * (in inconsistent case — both `LREIMER` and `lreimer` occur) or a job name
 * (`elm-enrolment-sync`, `cli`, `migrate_*`) for everything else.
 */
function activityActorKey(?string $actor): string
{
    $actor = strtolower(trim((string)$actor));
    $actor = (string)preg_replace('/^idir\\\\/', '', $actor);
    return $actor === '' ? 'system' : $actor;
}

/**
 * The table a row was really written for. Usually its entity_type; for the
 * course link tables (ACTIVITY_COURSE_LINK_TABLES) the table named by
 * event_type, which entity_type does not carry.
 *
 * @param array<string, mixed> $row
 */
function activityLoggedTable(array $row): string
{
    $table = (string)($row['entity_type'] ?? '');
    $event = (string)($row['event_type'] ?? '');
    $logged = str_contains($event, '.') ? explode('.', $event, 2)[0] : '';
    return ($logged !== '' && str_starts_with($logged, $table . '_')) ? $logged : $table;
}

/**
 * Drop re-saves: a delete followed, within ACTIVITY_RESAVE_WINDOW seconds, by
 * an insert of the identical row (same table, id and snapshot) by the same
 * actor. Both rows go; nothing changed. A changed row (a different snapshot)
 * or a re-add later on is real and kept.
 *
 * @param list<array<string, mixed>> $rows Prepared rows (actor_key and ts set), any order
 * @return list<array<string, mixed>> The kept rows, in their original order
 */
function activityDropResaves(array $rows): array
{
    $order = array_keys($rows);
    usort($order, static fn (int $a, int $b): int => (int)$rows[$a]['id'] <=> (int)$rows[$b]['id']);

    $open = [];
    $drop = [];
    foreach ($order as $i) {
        $row = $rows[$i];
        $snapshot = (string)($row['context_json'] ?? '');
        if ($snapshot === '' || !in_array($row['action'] ?? '', ['insert', 'delete'], true)) {
            continue;
        }
        $key = implode("\x1f", [$row['actor_key'], activityLoggedTable($row), (string)$row['entity_id'], $snapshot]);
        if ($row['action'] === 'delete') {
            $open[$key][] = $i;
            continue;
        }
        foreach ($open[$key] ?? [] as $n => $d) {
            $gap = (int)$row['ts'] - (int)$rows[$d]['ts'];
            if ($gap >= 0 && $gap <= ACTIVITY_RESAVE_WINDOW) {
                $drop[$d] = true;
                $drop[$i] = true;
                unset($open[$key][$n]);
                break;
            }
        }
    }

    return array_values(array_filter($rows, static fn (int $i): bool => !isset($drop[$i]), ARRAY_FILTER_USE_KEY));
}

/**
 * Filter and annotate raw audit rows for grouping. Adds actor_key, human, kind,
 * ts, and either root_id or root_lookup (resolved by the loader).
 *
 * @param list<array<string, mixed>> $rows audit_log rows, any order
 * @param array<string, bool> $humanIdirs lowercase IDIR => true for known people
 * @return list<array<string, mixed>>
 */
function activityPrepareRows(array $rows, array $humanIdirs): array
{
    $prepared = [];
    foreach ($rows as $row) {
        if (!activityRowIsFeedWorthy($row)) {
            continue;
        }
        $root = activityRootOf($row);
        if ($root === null) {
            continue;
        }

        $actorKey = activityActorKey($row['actor'] ?? null);
        $row['actor_key'] = $actorKey;
        $row['human'] = isset($humanIdirs[$actorKey]);
        $row['kind'] = $root['kind'];
        $row['root_id'] = $root['id'] ?? null;
        $row['root_lookup'] = $root['lookup'] ?? null;
        $row['ts'] = (int)strtotime((string)$row['created_at']);
        $prepared[] = $row;
    }
    return activityDropResaves($prepared);
}

/**
 * Stable, attribute-safe post id: actor + kind + the post's first audit row.
 */
function activityPostId(string $actorKey, string $kind, int $firstAuditId): string
{
    $actor = trim((string)preg_replace('/[^a-z0-9]+/', '-', strtolower($actorKey)), '-');
    return sprintf('%s-%s-%d', $actor === '' ? 'system' : $actor, $kind, $firstAuditId);
}

/**
 * Group prepared rows into posts, most recent first.
 *
 * One ordered pass by audit id: a row joins its (actor, kind) post while that
 * post's last row is within the gap, else opens a new one. Rows without a
 * resolved root_id are skipped.
 *
 * @param list<array<string, mixed>> $rows Output of activityPrepareRows()
 * @return list<array<string, mixed>>
 */
function activityGroupRows(array $rows): array
{
    usort($rows, static fn (array $a, array $b): int => (int)$a['id'] <=> (int)$b['id']);

    $posts = [];
    $open = [];
    foreach ($rows as $row) {
        if (!isset($row['root_id']) || $row['root_id'] === '') {
            continue;
        }

        $key = $row['actor_key'] . '|' . $row['kind'];
        $gap = $row['human'] ? ACTIVITY_HUMAN_SESSION_GAP : ACTIVITY_SYSTEM_BURST_GAP;

        if (isset($open[$key]) && $row['ts'] - $posts[$open[$key]]['last_ts'] <= $gap) {
            $i = $open[$key];
        } else {
            $posts[] = [
                'id'        => activityPostId((string)$row['actor_key'], (string)$row['kind'], (int)$row['id']),
                'actor_key' => $row['actor_key'],
                'actor_raw' => (string)($row['actor'] ?? ''),
                'human'     => (bool)$row['human'],
                'kind'      => $row['kind'],
                'first_id'  => (int)$row['id'],
                'first_at'  => (string)$row['created_at'],
                'first_ts'  => (int)$row['ts'],
                'subjects'  => [],
            ];
            $i = array_key_last($posts);
            $open[$key] = $i;
        }

        $posts[$i]['last_id'] = (int)$row['id'];
        $posts[$i]['last_at'] = (string)$row['created_at'];
        $posts[$i]['last_ts'] = (int)$row['ts'];

        // Prefix keeps numeric ids from becoming integer keys; order is insertion.
        $subjectKey = 's' . $row['root_id'];
        if (!isset($posts[$i]['subjects'][$subjectKey])) {
            $posts[$i]['subjects'][$subjectKey] = ['id' => (string)$row['root_id'], 'rows' => []];
        }
        $posts[$i]['subjects'][$subjectKey]['rows'][] = $row;
    }

    foreach ($posts as &$post) {
        $post['subjects'] = array_values($post['subjects']);
    }
    unset($post);

    usort($posts, static fn (array $a, array $b): int => [$b['last_ts'], $b['last_id']] <=> [$a['last_ts'], $a['last_id']]);

    return $posts;
}

/**
 * Human label for a column name.
 */
function activityFieldLabel(string $field): string
{
    $overrides = [
        'assigned_person_id'     => 'Assigned to',
        'assign_to_id'           => 'Assigned to',
        'completed_by_person_id' => 'Completed by',
        'requested_by_person_id' => 'Requested by',
        'pending_approval'       => 'Pending approval',
        'hub_published'          => 'Published on LearningHUB',
        'hub_include_sync'       => 'LearningHUB sync',
        'approval_status'        => 'Approval',
        'course_name'            => 'Name',
        'note_title'             => 'Title',
        'note_body'              => 'Note',
        'elm_course_code'        => 'ELM course code',
    ];
    if (isset($overrides[$field])) {
        return $overrides[$field];
    }

    $label = (string)preg_replace('/_(person_)?id$/', '', $field);
    return ucfirst(str_replace('_', ' ', $label));
}

/**
 * Display form of one side of a change, or null when it is too long to show
 * inline (long text is summarised as "Edited <field>" instead).
 *
 * @param array<int, string> $peopleNames people.id => display name
 */
function activityFieldValue(string $field, mixed $value, array $peopleNames): ?string
{
    if ($value === null || $value === '') {
        return '—';
    }
    if (in_array($field, ACTIVITY_PERSON_FIELDS, true)) {
        return $peopleNames[(int)$value] ?? ('#' . $value);
    }
    if (in_array($field, ACTIVITY_BOOLEAN_FIELDS, true)) {
        return (int)$value ? 'Yes' : 'No';
    }

    $text = is_scalar($value) ? (string)$value : (string)json_encode($value);
    if (mb_strlen($text) > ACTIVITY_VALUE_MAX_LENGTH || str_contains($text, "\n")) {
        return null;
    }
    return $text;
}

/**
 * The verb a single row earns and its detail-line label.
 *
 * @param array<string, mixed> $row A prepared (or raw) audit row
 * @param array<int, string> $peopleNames people.id => display name
 * @return array{verb: string, value: string|null, label: string}
 */
function activityDescribeRow(array $row, array $peopleNames = []): array
{
    $table = (string)($row['entity_type'] ?? '');
    $action = (string)($row['action'] ?? '');
    $context = json_decode((string)($row['context_json'] ?? ''), true);
    $context = is_array($context) ? $context : [];
    $isRoot = !isset(activityEntityRegistry()[$table]['parent']) && $table !== 'documentation_page_owners';

    $personName = static function (mixed $id) use ($peopleNames): ?string {
        return ($id !== null && $id !== '') ? ($peopleNames[(int)$id] ?? null) : null;
    };

    // A course link table row is an edit to the course, not its creation or deletion.
    $logged = activityLoggedTable($row);
    if ($logged !== $table && in_array($action, ['insert', 'delete'], true)) {
        $labels = ACTIVITY_COURSE_LINK_TABLES[$logged] ?? ['Added a linked item', 'Removed a linked item'];
        return ['verb' => 'updated', 'value' => null, 'label' => $action === 'insert' ? $labels[0] : $labels[1]];
    }

    if ($action === 'insert') {
        switch ($table) {
            case 'courses':
                return ['verb' => 'created', 'value' => null, 'label' => 'Created'];
            case 'classes':
                return ['verb' => 'created', 'value' => null, 'label' => 'Scheduled'];
            case 'courses_changes':
            case 'page_feedback_threads':
                return ['verb' => 'created', 'value' => null, 'label' => 'Opened'];
            case 'github_docs':
                return ['verb' => 'created', 'value' => null, 'label' => 'Added'];
            case 'people':
                return ['verb' => 'created', 'value' => null, 'label' => 'Added to the directory'];
            case 'courses_people':
                $who = $personName($context['person_id'] ?? null) ?? 'a team member';
                $role = trim((string)($context['role'] ?? ''));
                return ['verb' => 'team', 'value' => null, 'label' => 'Added ' . $who . ($role !== '' ? ' as ' . $role : '')];
            case 'classes_people':
                $parts = explode(':', (string)($row['entity_id'] ?? ''), 2);
                $who = $personName($parts[1] ?? null) ?? 'a facilitator';
                return ['verb' => 'facilitator', 'value' => null, 'label' => 'Added facilitator ' . $who];
            case 'courses_notes':
            case 'classes_notes':
                return ['verb' => 'note', 'value' => null, 'label' => 'Added a note'];
            case 'classes_changes':
                return ['verb' => 'service-request', 'value' => null, 'label' => 'Requested service'];
            case 'courses_changes_comments':
            case 'page_feedback_comments':
                return ['verb' => 'commented', 'value' => null, 'label' => 'Commented'];
            case 'courses_links':
            case 'courses_changes_links':
                return ['verb' => 'link', 'value' => null, 'label' => 'Added a link'];
            case 'courses_changes_files':
                return ['verb' => 'file', 'value' => null, 'label' => 'Attached a file'];
            case 'documentation_page_owners':
                return ['verb' => 'owner', 'value' => null, 'label' => 'Added an owner'];
            case 'functions_documentation':
                return ['verb' => 'function', 'value' => null, 'label' => 'Mapped to a function'];
        }
        return ['verb' => 'updated', 'value' => null, 'label' => 'Added'];
    }

    if ($action === 'delete') {
        if ($isRoot) {
            return ['verb' => 'deleted', 'value' => null, 'label' => 'Deleted'];
        }
        $what = [
            'courses_notes' => 'a note', 'classes_notes' => 'a note',
            'courses_links' => 'a link', 'courses_changes_links' => 'a link',
            'courses_changes_files' => 'a file', 'classes_changes' => 'a service request',
            'courses_changes_comments' => 'a comment', 'page_feedback_comments' => 'a comment',
            'documentation_page_owners' => 'an owner', 'functions_documentation' => 'a function mapping',
        ];
        if ($table === 'courses_people') {
            $who = $personName($context['person_id'] ?? null) ?? 'a team member';
            $role = trim((string)($context['role'] ?? ''));
            return ['verb' => 'team-removed', 'value' => null, 'label' => 'Removed ' . $who . ($role !== '' ? ' (' . $role . ')' : '')];
        }
        if ($table === 'classes_people') {
            $parts = explode(':', (string)($row['entity_id'] ?? ''), 2);
            $who = $personName($parts[1] ?? null) ?? 'a facilitator';
            return ['verb' => 'updated', 'value' => null, 'label' => 'Removed facilitator ' . $who];
        }
        return ['verb' => 'updated', 'value' => null, 'label' => 'Removed ' . ($what[$table] ?? 'an item')];
    }

    // update
    $changes = activityMeaningfulChanges($row['changes_json'] ?? null);
    $labels = [];
    foreach ($changes as $field => $pair) {
        $label = activityFieldLabel($field);
        $old = activityFieldValue($field, $pair['old'], $peopleNames);
        $new = activityFieldValue($field, $pair['new'], $peopleNames);
        if ($old === null || $new === null) {
            $labels[] = 'Edited ' . (preg_match('/^[A-Z][a-z]/', $label) ? lcfirst($label) : $label);
        } else {
            $labels[] = $label . ': ' . $old . ' → ' . $new;
        }
    }
    $label = $labels === [] ? 'Updated' : implode('; ', $labels);

    $newOf = static fn (string $f): ?string => isset($changes[$f]) && $changes[$f]['new'] !== null ? (string)$changes[$f]['new'] : null;
    $candidates = [];

    if ($table === 'classes') {
        if (isset($changes['status'])) {
            $candidates[] = $newOf('status') === 'Cancelled'
                ? ['cancelled', null]
                : ['status', $newOf('status')];
        }
        if (isset($changes['assigned_person_id'])) {
            $candidates[] = ['assigned', $personName($changes['assigned_person_id']['new'])];
        }
        if ($changes !== [] && array_diff(array_keys($changes), ACTIVITY_ENROLMENT_FIELDS) === []) {
            $candidates[] = ['enrolment', null];
        }
    } elseif ($table === 'courses' && isset($changes['status'])) {
        $candidates[] = ['status', $newOf('status')];
    } elseif ($table === 'courses_changes') {
        if (isset($changes['progress'])) {
            $candidates[] = $newOf('progress') === 'Closed' ? ['closed', null] : ['progress', $newOf('progress')];
        }
        if (isset($changes['approval_status'])) {
            $candidates[] = ['approval', $newOf('approval_status')];
        }
        if (isset($changes['assign_to_id'])) {
            $candidates[] = ['assigned', $personName($changes['assign_to_id']['new'])];
        }
    } elseif ($table === 'page_feedback_threads' && isset($changes['status'])) {
        $candidates[] = in_array($newOf('status'), ['closed', 'archived'], true)
            ? ['closed', null]
            : ['status', $newOf('status')];
    } elseif ($table === 'classes_changes' && $newOf('status') === 'Completed') {
        $candidates[] = ['service-completed', null];
    }

    $best = ['updated', null];
    foreach ($candidates as $candidate) {
        if (activityVerbRank($candidate[0]) < activityVerbRank($best[0])) {
            $best = $candidate;
        }
    }

    return ['verb' => $best[0], 'value' => $best[1], 'label' => $label];
}

/**
 * Position in ACTIVITY_VERB_PRIORITY (lower = more significant).
 */
function activityVerbRank(string $verb): int
{
    $rank = array_search($verb, ACTIVITY_VERB_PRIORITY, true);
    return $rank === false ? count(ACTIVITY_VERB_PRIORITY) : (int)$rank;
}

/**
 * The headline verb for a post.
 *
 * Each subject earns its most significant verb. A one-subject post uses it
 * (with its value, e.g. the progress it was moved to). A many-subject post uses
 * it only if every subject earned the same verb — "scheduled 3 classes" must
 * not claim creation for a class that was merely edited — and otherwise falls
 * back to "updated".
 *
 * @param array<string, mixed> $post
 * @param array<int, string> $peopleNames
 * @return array{verb: string, value: string|null}
 */
function activityPostVerb(array $post, array $peopleNames = []): array
{
    $perSubject = [];
    foreach ($post['subjects'] as $subject) {
        $best = ['verb' => 'updated', 'value' => null];
        foreach ($subject['rows'] as $row) {
            $described = activityDescribeRow($row, $peopleNames);
            $rank = activityVerbRank($described['verb']);
            $bestRank = activityVerbRank($best['verb']);
            // `<=` so a repeated verb keeps the LATEST value (moved twice → last move).
            if ($rank < $bestRank || ($rank === $bestRank && $described['verb'] === $best['verb'])) {
                $best = ['verb' => $described['verb'], 'value' => $described['value']];
            }
        }
        $perSubject[] = $best;
    }

    if ($perSubject === []) {
        return ['verb' => 'updated', 'value' => null];
    }
    if (count($perSubject) === 1) {
        return $perSubject[0];
    }

    $verbs = array_unique(array_column($perSubject, 'verb'));
    if (count($verbs) === 1) {
        $values = array_unique(array_map('strval', array_column($perSubject, 'value')));
        return ['verb' => $perSubject[0]['verb'], 'value' => count($values) === 1 ? $perSubject[0]['value'] : null];
    }
    return ['verb' => 'updated', 'value' => null];
}

/**
 * Headline phrase around the object: "<actor> <before> <object> <after>".
 * The object is "<singular> <title>" for one subject or "<n> <plural>".
 *
 * @return array{before: string, after: string}
 */
function activityVerbPhrase(string $verb, string $kind, ?string $value, int $subjectCount): array
{
    $many = $subjectCount > 1;
    $one = !$many && $value !== null && $value !== '';

    switch ($verb) {
        case 'created':
            $created = ['course' => 'created', 'class' => 'scheduled', 'change' => 'opened', 'thread' => 'opened', 'doc' => 'added', 'person' => 'added'];
            return ['before' => $created[$kind] ?? 'created', 'after' => ''];
        case 'deleted':
        case 'cancelled':
        case 'closed':
            return ['before' => $verb, 'after' => ''];
        case 'service-completed':
            return ['before' => $many ? 'completed service requests on' : 'completed a service request on', 'after' => ''];
        case 'service-request':
            return ['before' => 'requested service on', 'after' => ''];
        case 'progress':
            return $one ? ['before' => 'moved', 'after' => 'to ' . $value] : ['before' => 'updated the progress of', 'after' => ''];
        case 'approval':
            return $one ? ['before' => 'set approval on', 'after' => 'to ' . $value] : ['before' => 'updated approval on', 'after' => ''];
        case 'status':
            return ['before' => 'changed the status of', 'after' => $one ? 'to ' . $value : ''];
        case 'assigned':
            return ['before' => 'assigned', 'after' => $one ? 'to ' . $value : ''];
        case 'facilitator':
            return ['before' => $many ? 'added facilitators to' : 'added a facilitator to', 'after' => ''];
        case 'team':
            return ['before' => $many ? 'added team members to' : 'added a team member to', 'after' => ''];
        case 'team-removed':
            return ['before' => 'removed a team member from', 'after' => ''];
        case 'commented':
            return ['before' => 'commented on', 'after' => ''];
        case 'note':
            return ['before' => $many ? 'added notes to' : 'added a note to', 'after' => ''];
        case 'link':
            return ['before' => $many ? 'added links to' : 'added a link to', 'after' => ''];
        case 'file':
            return ['before' => $many ? 'attached files to' : 'attached a file to', 'after' => ''];
        case 'owner':
            return ['before' => 'updated the owners of', 'after' => ''];
        case 'function':
            return ['before' => 'updated the function mapping of', 'after' => ''];
        case 'enrolment':
            return ['before' => 'updated enrolment on', 'after' => ''];
        // Change-request timeline only (courses_changes_timeline events).
        case 'notified':
            return ['before' => 'sent a notification about', 'after' => ''];
        case 'comment-deleted':
            return ['before' => 'deleted a comment on', 'after' => ''];
    }
    return ['before' => 'updated', 'after' => ''];
}

/**
 * Display name for a non-person actor.
 */
function activityActorLabel(string $actorKey): string
{
    $known = [
        'elm-enrolment-sync'  => 'ELM enrolment sync',
        'elm-course-sync'     => 'ELM course sync',
        'feed-publish'        => 'LearningHUB feed publisher',
        'scheduler'           => 'Scheduled task',
        'run_task'            => 'Scheduled task',
        'content-folder-scan' => 'Content folder scan',
        'cli'                 => 'Command-line task',
        'import'              => 'Data import',
        'schema-doc'          => 'Schema doc generator',
        'anonymous'           => 'Anonymous',
        'system'              => 'System',
    ];
    if (isset($known[$actorKey])) {
        return $known[$actorKey];
    }
    if (preg_match('/^migrate[_-](.+)$/', $actorKey, $m) === 1) {
        return 'Data migration: ' . str_replace(['_', '-'], ' ', $m[1]);
    }
    if (preg_match('/^(cli|import):(.+)$/', $actorKey, $m) === 1) {
        return ($m[1] === 'cli' ? 'Command-line task' : 'Data import') . ': ' . str_replace(['_', '-'], ' ', $m[2]);
    }
    return $actorKey;
}

/**
 * "just now" / "5 min ago" / "3 h ago" / "yesterday" / "Nov 20" / "Nov 20, 2025".
 */
function activityRelativeTime(string $timestamp, int $now): string
{
    $ts = strtotime($timestamp);
    if ($ts === false) {
        return $timestamp;
    }
    $delta = $now - $ts;

    if ($delta < 60) {
        return 'just now';
    }
    if ($delta < 3600) {
        return intdiv($delta, 60) . ' min ago';
    }
    if (date('Y-m-d', $ts) === date('Y-m-d', $now)) {
        return intdiv($delta, 3600) . ' h ago';
    }
    if (date('Y-m-d', $ts) === date('Y-m-d', (int)strtotime('-1 day', $now))) {
        return 'yesterday';
    }
    return date('Y', $ts) === date('Y', $now) ? date('M j', $ts) : date('M j, Y', $ts);
}

// ---------------------------------------------------------------------------
// Loader — the only part of the feed that touches the database.
// ---------------------------------------------------------------------------

/**
 * Run `SELECT ... WHERE <column> IN (...)` in chunks under SQLite's variable limit.
 *
 * @param list<string> $ids
 * @return list<array<string, mixed>>
 */
function activityQueryIn(PDO $db, string $sqlWithIn, array $ids): array
{
    $rows = [];
    foreach (array_chunk(array_values(array_unique($ids)), 500) as $chunk) {
        $sql = str_replace('(?)', '(' . implode(',', array_fill(0, count($chunk), '?')) . ')', $sqlWithIn);
        $stmt = $db->prepare($sql);
        $stmt->execute($chunk);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $rows[] = $row;
        }
    }
    return $rows;
}

/**
 * A person's display name, via auth.php's displayName() when it is loaded.
 *
 * @param array<string, mixed> $person
 */
function activityPersonName(array $person): string
{
    if (function_exists('displayName')) {
        return displayName($person);
    }
    $preferred = trim((string)($person['preferred_name'] ?? ''));
    $last = trim((string)($person['last_name'] ?? ''));
    if ($preferred !== '' && $last !== '') {
        return $preferred . ' ' . $last;
    }
    return (string)($person['name'] ?? '') ?: (string)($person['idir'] ?? '');
}

/**
 * Who an entry is by: a person (name, profile link, photo, initials), or an
 * automated actor named by activityActorLabel(). Null $person = automated.
 *
 * @param array<string, mixed>|null $person A people row: idir, name, preferred_name, last_name, profile_image
 * @return array{label: string, idir: ?string, url: ?string, image: ?string, initials: string, human: bool, key: string}
 */
function activityActor(?array $person, string $actorKey, string $base): array
{
    if ($person === null || trim((string)($person['idir'] ?? '')) === '') {
        return ['label' => activityActorLabel($actorKey), 'idir' => null, 'url' => null, 'image' => null, 'initials' => '', 'human' => false, 'key' => $actorKey];
    }

    $label = activityPersonName($person);
    $initials = '';
    foreach (array_slice(preg_split('/\s+/', trim($label)) ?: [], 0, 2) as $part) {
        $initials .= mb_strtoupper(mb_substr($part, 0, 1));
    }
    $idir = (string)$person['idir'];

    return [
        'label'    => $label,
        'idir'     => $idir,
        'url'      => $base . '/person.php?id=' . rawurlencode($idir),
        // profile-image.php 404s for people without a photo, so only link it
        // when there is one; the renderer falls back to initials.
        'image'    => trim((string)($person['profile_image'] ?? '')) !== ''
            ? $base . '/profile-image.php?id=' . rawurlencode($idir)
            : null,
        'initials' => $initials,
        'human'    => true,
        'key'      => $actorKey,
    ];
}

/**
 * Resolve root_lookup rows (child UPDATEs) to their parent, in one query per
 * child table. Rows whose parent can no longer be found are dropped.
 *
 * @param list<array<string, mixed>> $rows
 * @return list<array<string, mixed>>
 */
function activityResolveLookups(PDO $db, array $rows): array
{
    $wanted = [];
    foreach ($rows as $row) {
        if (is_array($row['root_lookup'] ?? null)) {
            $l = $row['root_lookup'];
            $wanted[$l['table'] . '|' . $l['pk'] . '|' . $l['column']][] = (string)$l['id'];
        }
    }

    $found = [];
    foreach ($wanted as $key => $ids) {
        // Table/column names come from activityEntityRegistry(), never from input.
        [$table, $pk, $column] = explode('|', $key);
        foreach (activityQueryIn($db, "SELECT \"$pk\" AS k, \"$column\" AS v FROM \"$table\" WHERE \"$pk\" IN (?)", $ids) as $hit) {
            $found[$key][(string)$hit['k']] = (string)$hit['v'];
        }
    }

    $resolved = [];
    foreach ($rows as $row) {
        if (is_array($row['root_lookup'] ?? null)) {
            $l = $row['root_lookup'];
            $parent = $found[$l['table'] . '|' . $l['pk'] . '|' . $l['column']][(string)$l['id']] ?? '';
            if ($parent === '') {
                continue;
            }
            $row['root_id'] = $row['kind'] === 'class' ? activityClassBaseId($parent) : $parent;
            $row['root_raw'] = $parent;
            $row['root_lookup'] = null;
        }
        $resolved[] = $row;
    }
    return $resolved;
}

/**
 * The un-collapsed parent id a row points at — for classes, the actual session
 * id, which is what class.php?id= takes.
 *
 * @param array<string, mixed> $row
 */
function activityRawParentId(array $row): string
{
    if (isset($row['root_raw'])) {
        return (string)$row['root_raw'];
    }
    $table = (string)$row['entity_type'];
    $id = (string)$row['entity_id'];
    $parent = activityEntityRegistry()[$table]['parent'] ?? null;
    if ($parent === null) {
        return $id;
    }
    if ($parent['from'] === 'id-before') {
        return explode(':', $id, 2)[0];
    }
    if ($parent['from'] === 'context') {
        $context = json_decode((string)($row['context_json'] ?? ''), true);
        return is_array($context) ? (string)($context[$parent['column'] ?? ''] ?? '') : '';
    }
    return (string)($row['root_id'] ?? $id);
}

/**
 * Titles, links and visibility for every subject, one query per kind.
 * Subjects that must not be shown (non-internal feedback, unknown threads)
 * come back absent.
 *
 * @param list<array<string, mixed>> $posts
 * @param array<string, array<string, mixed>> $peopleByIdir
 * @return array<string, array<string, array{title: string, url: string|null}>> kind => id => info
 */
function activityResolveSubjects(PDO $db, array $posts, array $peopleByIdir, string $base): array
{
    $ids = [];
    $rawClassIds = [];
    $snapshots = [];
    foreach ($posts as $post) {
        foreach ($post['subjects'] as $subject) {
            $ids[$post['kind']][] = $subject['id'];
            foreach ($subject['rows'] as $row) {
                if ($post['kind'] === 'class') {
                    $raw = activityRawParentId($row);
                    if ($raw !== '') {
                        $rawClassIds[] = $raw;
                    }
                }
                $context = json_decode((string)($row['context_json'] ?? ''), true);
                if (is_array($context)) {
                    $snapshots[$post['kind']][$subject['id']] = $context + ($snapshots[$post['kind']][$subject['id']] ?? []);
                }
            }
        }
    }

    $info = [];

    if (!empty($ids['course'])) {
        foreach (activityQueryIn($db, 'SELECT course_id, course_name FROM courses WHERE course_id IN (?)', $ids['course']) as $r) {
            $info['course'][(string)$r['course_id']] = [
                'title' => (string)$r['course_name'],
                'url'   => $base . '/course.php?id=' . rawurlencode((string)$r['course_id']),
            ];
        }
    }

    if ($rawClassIds !== []) {
        $rows = activityQueryIn($db, '
            SELECT cl.class_id, COALESCE(NULLIF(cl.course_name, \'\'), c.course_name) AS course_name, cl.start_date
            FROM classes cl LEFT JOIN courses c ON c.course_id = cl.course_id
            WHERE cl.class_id IN (?)
            ORDER BY cl.start_date, cl.class_id
        ', $rawClassIds);
        foreach ($rows as $r) {
            $baseId = activityClassBaseId((string)$r['class_id']);
            if (isset($info['class'][$baseId])) {
                continue; // earliest session wins (ORDER BY start_date)
            }
            $date = $r['start_date'] ? date('M j, Y', (int)strtotime((string)$r['start_date'])) : '';
            $info['class'][$baseId] = [
                'title' => trim((string)$r['course_name'] . ($date !== '' ? ' · ' . $date : '')) ?: 'Class ' . $baseId,
                'url'   => $base . '/class.php?id=' . rawurlencode((string)$r['class_id']),
            ];
        }
    }

    if (!empty($ids['change'])) {
        $rows = activityQueryIn($db, '
            SELECT cc.changeid, cc.category, c.course_name
            FROM courses_changes cc LEFT JOIN courses c ON c.course_id = cc.courseid
            WHERE cc.changeid IN (?)
        ', $ids['change']);
        foreach ($rows as $r) {
            $title = (string)($r['course_name'] ?? '');
            $category = trim((string)($r['category'] ?? ''));
            $info['change'][(string)$r['changeid']] = [
                'title' => ($title !== '' ? $title : (string)$r['changeid']) . ($category !== '' ? ' — ' . $category : ''),
                'url'   => $base . '/course-changes/view.php?id=' . rawurlencode((string)$r['changeid']),
            ];
        }
    }

    if (!empty($ids['thread'])) {
        $rows = activityQueryIn($db, '
            SELECT id, note_title, page_title, visibility FROM page_feedback_threads WHERE CAST(id AS TEXT) IN (?)
        ', $ids['thread']);
        foreach ($rows as $r) {
            // Fail closed: only threads visible to everyone internal are shown.
            // A thread that no longer exists has unknown visibility, so it is
            // left out too.
            if (($r['visibility'] ?? '') !== 'internal') {
                continue;
            }
            $title = trim((string)($r['note_title'] ?? '')) ?: trim((string)($r['page_title'] ?? ''));
            $info['thread'][(string)$r['id']] = [
                'title' => $title !== '' ? $title : 'Feedback #' . $r['id'],
                'url'   => $base . '/feedback/thread.php?id=' . rawurlencode((string)$r['id']),
            ];
        }
    }

    if (!empty($ids['doc'])) {
        $titles = [];
        foreach (activityQueryIn($db, 'SELECT path, title FROM github_docs WHERE path IN (?)', $ids['doc']) as $r) {
            $titles[(string)$r['path']] = trim((string)($r['title'] ?? ''));
        }
        foreach (array_unique($ids['doc']) as $path) {
            $fallback = ucfirst(str_replace(['-', '_'], ' ', pathinfo($path, PATHINFO_FILENAME)));
            $info['doc'][$path] = [
                'title' => ($titles[$path] ?? '') !== '' ? $titles[$path] : $fallback,
                'url'   => $base . '/documentation/github-doc.php?path=' . rawurlencode($path),
            ];
        }
    }

    if (!empty($ids['person'])) {
        foreach (array_unique($ids['person']) as $idir) {
            $person = $peopleByIdir[activityActorKey($idir)] ?? null;
            $info['person'][$idir] = [
                'title' => $person ? activityPersonName($person) : $idir,
                'url'   => $person ? $base . '/person.php?id=' . rawurlencode((string)$person['idir']) : null,
            ];
        }
    }

    // Deleted courses/classes/change requests: no row left to look up, but the
    // delete snapshot often names it. Threads are excluded above — fail closed.
    foreach (['course' => 'course_name', 'class' => 'course_name', 'change' => 'description'] as $kind => $field) {
        foreach (array_unique($ids[$kind] ?? []) as $id) {
            if (isset($info[$kind][$id])) {
                continue;
            }
            $snap = trim((string)($snapshots[$kind][$id][$field] ?? ''));
            if ($snap !== '' && mb_strlen($snap) > ACTIVITY_VALUE_MAX_LENGTH) {
                $snap = mb_substr($snap, 0, ACTIVITY_VALUE_MAX_LENGTH) . '…';
            }
            $info[$kind][$id] = [
                'title' => $snap !== '' ? $snap : activitySubjectKinds()[$kind]['singular'] . ' ' . $id,
                'url'   => null,
            ];
        }
    }

    return $info;
}

/**
 * WHERE clause selecting every audit row that can roll up to one subject:
 * the subject's own rows plus each registered child table's, found the way
 * activityRootOf() finds their parent. It may over-select (class sessions
 * share a prefix); the loader keeps only rows whose root resolves to the id.
 * Returns ['', []] for an unknown kind.
 *
 * @return array{0: string, 1: list<string>}
 */
function activitySubjectScopeSql(string $kind, string $id): array
{
    // A class's rows are its sessions <id>-N and their children <id>-N:<x>.
    $prefix = $kind === 'class' ? $id : $id . ':';
    $parts = [];
    $params = [];
    foreach (activityEntityRegistry() as $table => $def) {
        if ($def['kind'] !== $kind) {
            continue;
        }
        $parent = $def['parent'] ?? null;
        if ($parent === null) {
            $parts[] = $kind === 'class'
                ? '(entity_type = ? AND substr(entity_id, 1, length(?)) = ?)'
                : '(entity_type = ? AND entity_id = ?)';
            array_push($params, ...($kind === 'class' ? [$table, $id, $id] : [$table, $id]));
        } elseif ($parent['from'] === 'id-before') {
            $parts[] = '(entity_type = ? AND substr(entity_id, 1, length(?)) = ?)';
            array_push($params, $table, $prefix, $prefix);
        } elseif ($parent['from'] === 'id-after') {
            $parts[] = "(entity_type = ? AND (entity_id = ? OR substr(entity_id, -length(?)) = ?))";
            array_push($params, $table, $id, ':' . $id, ':' . $id);
        } else {
            // Inserts and deletes carry the parent in their snapshot; updates
            // only name the child row, so match it through the child table.
            $column = (string)$parent['column'];
            $parts[] = "(entity_type = ? AND (CAST(json_extract(context_json, '$.{$column}') AS TEXT) = ?"
                . " OR entity_id IN (SELECT CAST(id AS TEXT) FROM {$table} WHERE {$column} = ?)))";
            array_push($params, $table, $id, $id);
        }
    }

    return $parts === [] ? ['', []] : ['(' . implode(' OR ', $parts) . ')', $params];
}

/**
 * Load the activity feed: recent audit rows → posts ready to render.
 *
 * Options:
 *   days            look-back window (default ACTIVITY_FEED_DEFAULT_DAYS, max ACTIVITY_FEED_MAX_DAYS)
 *   actor           only this actor (IDIR or job name; case-insensitive)
 *   kinds           only these subject kinds
 *   include_system  false = people only (default true)
 *   now             unix time to treat as "now" (tests)
 *   cap             row cap (default ACTIVITY_FEED_ROW_CAP)
 *   subject         ['kind' => …, 'id' => …]: that one subject's whole history,
 *                   ignoring the time window (the course page's timeline)
 *
 * Each post: id, kind, human, actor{label,idir,url,image,initials,human,key},
 * first_at/last_at, verb, verb_value, phrase{before,after}, change_count,
 * subjects[{id,title,url,events[{label,count}]}], link{url,label}|null, audit_url.
 *
 * @param array<string, mixed> $opts
 * @return list<array<string, mixed>>
 */
function activityFeedLoad(PDO $db, array $opts = []): array
{
    $now = (int)($opts['now'] ?? time());
    $days = max(1, min(ACTIVITY_FEED_MAX_DAYS, (int)($opts['days'] ?? ACTIVITY_FEED_DEFAULT_DAYS)));
    $cap = max(1, (int)($opts['cap'] ?? ACTIVITY_FEED_ROW_CAP));
    $base = defined('APP_BASE_PATH') ? (string)APP_BASE_PATH : '';

    $subject = is_array($opts['subject'] ?? null) ? $opts['subject'] : null;
    if ($subject !== null) {
        [$where, $params] = activitySubjectScopeSql((string)($subject['kind'] ?? ''), (string)($subject['id'] ?? ''));
        if ($where === '') {
            return [];
        }
    } else {
        $types = array_keys(activityEntityRegistry());
        $where = 'created_at >= ? AND created_at <= ? AND entity_type IN (' . implode(',', array_fill(0, count($types), '?')) . ')';
        $params = array_merge([date('Y-m-d H:i:s', $now - $days * 86400), date('Y-m-d H:i:s', $now)], $types);
    }

    // The empty-diff exclusion is also enforced by activityRowIsFeedWorthy();
    // repeating it here keeps the login-stamp rows out of the row cap.
    $stmt = $db->prepare('
        SELECT id, event_type, entity_type, entity_id, action, actor, changes_json, context_json, created_at
        FROM audit_log
        WHERE ' . $where . "
          AND event_type != 'access'
          AND NOT (action = 'update' AND (changes_json IS NULL OR changes_json IN ('', '{}', '[]', 'null')))
        ORDER BY id DESC
        LIMIT " . $cap);
    $stmt->execute($params);
    $rows = array_reverse($stmt->fetchAll(PDO::FETCH_ASSOC));

    $peopleByIdir = [];
    $peopleNames = [];
    $everyone = $db->query('SELECT id, idir, name, preferred_name, last_name, profile_image FROM people')->fetchAll(PDO::FETCH_ASSOC);
    foreach ($everyone as $p) {
        $peopleByIdir[activityActorKey((string)$p['idir'])] = $p;
        $peopleNames[(int)$p['id']] = activityPersonName($p);
    }

    $prepared = activityResolveLookups($db, activityPrepareRows($rows, array_fill_keys(array_keys($peopleByIdir), true)));

    if ($subject !== null) {
        $kind = (string)$subject['kind'];
        $id = (string)$subject['id'];
        $prepared = array_values(array_filter(
            $prepared,
            static fn (array $r): bool => $r['kind'] === $kind && (string)($r['root_id'] ?? '') === $id
        ));
    }
    if (($opts['include_system'] ?? true) === false) {
        $prepared = array_values(array_filter($prepared, static fn (array $r): bool => $r['human']));
    }
    if (isset($opts['actor']) && $opts['actor'] !== '') {
        $actor = activityActorKey((string)$opts['actor']);
        $prepared = array_values(array_filter($prepared, static fn (array $r): bool => $r['actor_key'] === $actor));
    }
    if (!empty($opts['kinds']) && is_array($opts['kinds'])) {
        $kinds = $opts['kinds'];
        $prepared = array_values(array_filter($prepared, static fn (array $r): bool => in_array($r['kind'], $kinds, true)));
    }

    $posts = activityGroupRows($prepared);
    $subjectInfo = activityResolveSubjects($db, $posts, $peopleByIdir, $base);

    $out = [];
    foreach ($posts as $post) {
        $kind = $post['kind'];

        // Drop subjects that resolved to nothing (non-internal feedback).
        $post['subjects'] = array_values(array_filter(
            $post['subjects'],
            static fn (array $s): bool => isset($subjectInfo[$kind][$s['id']])
        ));
        if ($post['subjects'] === []) {
            continue;
        }

        // Before the rows are folded into event labels below.
        $verb = activityPostVerb($post, $peopleNames);

        $changeCount = 0;
        foreach ($post['subjects'] as &$subject) {
            $events = [];
            foreach ($subject['rows'] as $row) {
                $label = activityDescribeRow($row, $peopleNames)['label'];
                $events[$label] = ($events[$label] ?? 0) + 1;
                $changeCount++;
            }
            $subject['title'] = $subjectInfo[$kind][$subject['id']]['title'];
            $subject['url'] = $subjectInfo[$kind][$subject['id']]['url'];
            $subject['events'] = [];
            foreach ($events as $label => $count) {
                $subject['events'][] = ['label' => (string)$label, 'count' => $count];
            }
            unset($subject['rows']);
        }
        unset($subject);

        $person = $post['human'] ? ($peopleByIdir[$post['actor_key']] ?? null) : null;
        $actor = activityActor($person, (string)$post['actor_key'], $base);

        // "Sandra Flynn assigned … to Sandra Flynn" → "… to themselves".
        if ($verb['verb'] === 'assigned' && $person && $verb['value'] === $actor['label']) {
            $verb['value'] = 'themselves';
        }

        $link = null;
        if ($post['actor_key'] === 'elm-enrolment-sync') {
            $link = ['url' => $base . '/sync/history.php?tab=enrolment', 'label' => 'Sync history'];
        } elseif ($post['actor_key'] === 'elm-course-sync') {
            $link = ['url' => $base . '/sync/history.php?tab=courses', 'label' => 'Sync history'];
        }

        $out[] = [
            'id'           => $post['id'],
            'kind'         => $kind,
            'human'        => $post['human'],
            'actor_key'    => $post['actor_key'],
            'actor'        => $actor,
            'first_at'     => $post['first_at'],
            'last_at'      => $post['last_at'],
            'verb'         => $verb['verb'],
            'verb_value'   => $verb['value'],
            'phrase'       => activityVerbPhrase($verb['verb'], $kind, $verb['value'], count($post['subjects'])),
            'change_count' => $changeCount,
            'subjects'     => $post['subjects'],
            'link'         => $link,
            'audit_url'    => $base . '/audit/index.php?' . http_build_query([
                'actor' => $post['actor_raw'],
                'from'  => substr($post['first_at'], 0, 10),
                'to'    => substr($post['last_at'], 0, 10),
            ]),
        ];
    }

    return $out;
}

/**
 * Actors with feed-worthy activity in the window, for the feed page's filter:
 * people first (by name), then automated actors.
 *
 * @return list<array{key: string, label: string, human: bool}>
 */
function activityFeedActors(PDO $db, int $days = ACTIVITY_FEED_DEFAULT_DAYS, ?int $now = null): array
{
    $now = $now ?? time();
    $days = max(1, min(ACTIVITY_FEED_MAX_DAYS, $days));
    $types = array_keys(activityEntityRegistry());

    $stmt = $db->prepare('
        SELECT DISTINCT LOWER(actor) FROM audit_log
        WHERE created_at >= ? AND created_at <= ?
          AND entity_type IN (' . implode(',', array_fill(0, count($types), '?')) . ")
          AND event_type != 'access'
          AND NOT (action = 'update' AND (changes_json IS NULL OR changes_json IN ('', '{}', '[]', 'null')))
    ");
    $stmt->execute(array_merge([date('Y-m-d H:i:s', $now - $days * 86400), date('Y-m-d H:i:s', $now)], $types));

    $people = [];
    $everyone = $db->query('SELECT idir, name, preferred_name, last_name FROM people')->fetchAll(PDO::FETCH_ASSOC);
    foreach ($everyone as $p) {
        $people[activityActorKey((string)$p['idir'])] = $p;
    }

    $humans = [];
    $systems = [];
    foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $actor) {
        $key = activityActorKey((string)$actor);
        if (isset($people[$key])) {
            $humans[$key] = ['key' => $key, 'label' => activityPersonName($people[$key]), 'human' => true];
        } else {
            $systems[$key] = ['key' => $key, 'label' => activityActorLabel($key), 'human' => false];
        }
    }

    $byLabel = static fn (array $a, array $b): int => strcasecmp($a['label'], $b['label']);
    usort($humans, $byLabel);
    usort($systems, $byLabel);
    return array_merge($humans, $systems);
}
