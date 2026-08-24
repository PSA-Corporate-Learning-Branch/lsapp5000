<?php

/**
 * Curriculum Dashboard Service
 *
 * Read-only data providers for the Catalog Manager dashboard
 * (catalog-manager.php). Every function takes a PDO connection and returns
 * plain arrays for the page to render — no output, no redirects, no writes.
 *
 * The dashboard surfaces catalog gaps and curation work: courses missing
 * taxonomy/stewards/repos, pending course requests, recent writes (audit log)
 * vs. change requests (the CR workflow), partner/admin churn, and open
 * resource reviews.
 */

require_once __DIR__ . '/course_role_service.php';
require_once __DIR__ . '/partner_service.php';

/**
 * Canonical progress lifecycle for course change requests, in display order.
 *
 * @var list<string>
 */
const CM_CR_PROGRESS_ORDER = ['Not Started', 'In Progress', 'In Review', 'Ready to Publish', 'Closed'];

/**
 * Headline counts for the KPI strip.
 *
 * @return array<string, int>
 */
function cmDashboardStats(PDO $db): array
{
    $stats = [];

    $stats['active_courses'] = (int)$db->query(
        "SELECT COUNT(*) FROM courses WHERE status = 'Active'"
    )->fetchColumn();

    $stats['needing_review'] = (int)$db->query(
        "SELECT COUNT(*) FROM courses WHERE status = 'Requested'"
    )->fetchColumn();

    $stats['draft_courses'] = (int)$db->query(
        "SELECT COUNT(*) FROM courses WHERE status = 'Draft'"
    )->fetchColumn();

    $stats['missing_taxonomy'] = (int)$db->query(
        "SELECT COUNT(*) FROM courses
         WHERE status = 'Active'
           AND (topic_id IS NULL OR audience_id IS NULL OR delivery_method_id IS NULL
                OR platform IS NULL OR platform = '')"
    )->fetchColumn();

    $stewardCounts = courseRoleUnassignedCounts($db, COURSE_STEWARD_ROLE);
    $stats['missing_steward'] = $stewardCounts['active'];

    $stats['without_repo'] = (int)$db->query(
        "SELECT COUNT(*) FROM courses
         WHERE status = 'Active' AND (repository_url IS NULL OR repository_url = '')"
    )->fetchColumn();

    $stats['missing_description'] = (int)$db->query(
        "SELECT COUNT(*) FROM courses
         WHERE status = 'Active' AND (course_description IS NULL OR TRIM(course_description) = '')"
    )->fetchColumn();

    $stats['stale'] = (int)$db->query(
        "SELECT COUNT(*) FROM courses
         WHERE status = 'Active'
           AND (modified_at IS NULL OR modified_at = '' OR modified_at < date('now', '-12 months'))"
    )->fetchColumn();

    $stats['open_change_requests'] = (int)$db->query(
        "SELECT COUNT(*) FROM courses_changes WHERE progress <> 'Closed'"
    )->fetchColumn();

    $stats['urgent_change_requests'] = (int)$db->query(
        "SELECT COUNT(*) FROM courses_changes WHERE progress <> 'Closed' AND urgent = 1"
    )->fetchColumn();

    $stats['open_resource_reviews'] = (int)$db->query(
        "SELECT COUNT(*) FROM resource_reviews WHERE status = 'Draft'"
    )->fetchColumn();

    return $stats;
}

/**
 * Canonical taxonomy dimensions surfaced on the catalog-gaps coverage, in display
 * order. Each carries SQL fragments aliased to `c` (the courses table):
 *   - missing:  true when the term is absent on the course.
 *   - expected: true when the term is expected on this course. Always true for the
 *     core dimensions; the optional ones are context-dependent — hosting platform
 *     and course technology are both expected for any NON-classroom course (a
 *     classroom, in-person course has no digital content to host or build), matching
 *     the neutral state on the course page's Key Details.
 *   - url: which page fixes the gap — 'edit' (the course edit form) for the
 *     form-backed terms, 'course' for learning outcomes, whose create-on-add
 *     picker lives on the course page.
 *
 * Fragments are static (no user input), so they are safe to interpolate into the
 * coverage / drill-down queries below.
 *
 * @return list<array{key: string, label: string, optional: bool, missing: string, expected: string, url: string}>
 */
function cmTaxonomyDimensions(): array
{
    $noTech = "NOT EXISTS (SELECT 1 FROM courses_course_technologies j WHERE j.course_id = c.course_id)";
    $noHosting = "NOT EXISTS (SELECT 1 FROM courses_hosting_platforms j WHERE j.course_id = c.course_id)";
    $noOutcomes = "NOT EXISTS (SELECT 1 FROM courses_learning_outcomes j WHERE j.course_id = c.course_id)";
    // Both build-time taxonomies apply to any course that isn't purely classroom.
    $nonClassroom = "EXISTS (SELECT 1 FROM delivery_methods dm WHERE dm.id = c.delivery_method_id AND dm.slug <> 'classroom')";

    return [
        ['key' => 'topic',      'label' => 'Topic',                 'optional' => false, 'missing' => 'c.topic_id IS NULL',           'expected' => '1', 'url' => 'edit'],
        ['key' => 'audience',   'label' => 'Audience',              'optional' => false, 'missing' => 'c.audience_id IS NULL',        'expected' => '1', 'url' => 'edit'],
        ['key' => 'delivery',   'label' => 'Delivery method',       'optional' => false, 'missing' => 'c.delivery_method_id IS NULL', 'expected' => '1', 'url' => 'edit'],
        ['key' => 'platform',   'label' => 'Registration platform', 'optional' => false, 'missing' => "c.platform IS NULL OR c.platform = ''", 'expected' => '1', 'url' => 'edit'],
        ['key' => 'completion', 'label' => 'Completion model',      'optional' => false, 'missing' => "c.completion_model IS NULL OR c.completion_model = '' OR c.completion_model = 'undefined'", 'expected' => '1', 'url' => 'edit'],
        ['key' => 'outcomes',   'label' => 'Learning outcomes',     'optional' => false, 'missing' => $noOutcomes, 'expected' => '1', 'url' => 'course'],
        ['key' => 'hosting',    'label' => 'Hosting platform',      'optional' => true,  'missing' => $noHosting, 'expected' => $nonClassroom, 'url' => 'edit'],
        ['key' => 'technology', 'label' => 'Course technology',     'optional' => true,  'missing' => $noTech,    'expected' => $nonClassroom, 'url' => 'edit'],
    ];
}

/**
 * Coverage summary across every taxonomy dimension for active courses: how many
 * *applicable* courses are missing each term. "Applicable" = active courses where
 * the term is expected (all of them for core dimensions; the context-dependent
 * subset for the optional ones — see cmTaxonomyDimensions()).
 *
 * @return list<array{key: string, label: string, optional: bool, missing: int, applicable: int, url: string}>
 */
function cmTaxonomyCoverage(PDO $db): array
{
    $out = [];
    foreach (cmTaxonomyDimensions() as $dim) {
        $applicable = (int)$db->query(
            "SELECT COUNT(*) FROM courses c WHERE c.status = 'Active' AND ({$dim['expected']})"
        )->fetchColumn();
        $missing = (int)$db->query(
            "SELECT COUNT(*) FROM courses c
             WHERE c.status = 'Active' AND ({$dim['expected']}) AND ({$dim['missing']})"
        )->fetchColumn();
        $out[] = [
            'key' => $dim['key'],
            'label' => $dim['label'],
            'optional' => $dim['optional'],
            'missing' => $missing,
            'applicable' => $applicable,
            'url' => $dim['url'],
        ];
    }

    return $out;
}

/**
 * Active courses missing a single taxonomy term, for the drill-down list. $term is a
 * dimension key from cmTaxonomyDimensions(); an unknown key returns []. Respects the
 * same "expected" rules as the coverage summary.
 *
 * @return list<array<string, mixed>>
 */
function cmCoursesMissingTaxonomyTerm(PDO $db, string $term, int $limit = 100): array
{
    $dim = null;
    foreach (cmTaxonomyDimensions() as $d) {
        if ($d['key'] === $term) {
            $dim = $d;
            break;
        }
    }
    if ($dim === null) {
        return [];
    }

    $stmt = $db->prepare(
        "SELECT c.course_id, c.course_name, c.status
         FROM courses c
         WHERE c.status = 'Active' AND ({$dim['expected']}) AND ({$dim['missing']})
         ORDER BY c.course_name COLLATE NOCASE
         LIMIT :limit"
    );
    $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
    $stmt->execute();

    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

/**
 * Newly requested courses awaiting review/approval (status = 'Requested').
 *
 * @return list<array<string, mixed>>
 */
function cmCoursesNeedingReview(PDO $db, int $limit = 50): array
{
    $stmt = $db->prepare(
        "SELECT c.course_id, c.course_name, c.requested, c.effective_date,
                p.name AS requested_by_name, p.preferred_name AS requested_by_preferred,
                p.last_name AS requested_by_last, p.idir AS requested_by_idir
         FROM courses c
         LEFT JOIN people p ON p.id = c.requested_by_person_id
         WHERE c.status = 'Requested'
         ORDER BY (c.requested IS NULL), c.requested DESC, c.course_name COLLATE NOCASE
         LIMIT :limit"
    );
    $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
    $stmt->execute();

    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

/**
 * Most recently edited courses, by the courses.modified_at watermark that
 * saveCourse() stamps on every write.
 *
 * @return list<array<string, mixed>>
 */
function cmRecentlyChangedCourses(PDO $db, int $limit = 10): array
{
    $stmt = $db->prepare(
        "SELECT c.course_id, c.course_name, c.status, c.modified_at,
                p.name AS modified_by_name, p.preferred_name AS modified_by_preferred,
                p.last_name AS modified_by_last, p.idir AS modified_by_idir
         FROM courses c
         LEFT JOIN people p ON p.id = c.modified_by_person_id
         WHERE c.modified_at IS NOT NULL AND c.modified_at <> ''
         ORDER BY c.modified_at DESC
         LIMIT :limit"
    );
    $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
    $stmt->execute();

    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

/**
 * Most recently added LearningHUB partners. The partners table has no created
 * timestamp, so creation order is inferred from the id and the insert audit
 * row supplies a date when one exists.
 *
 * @return list<array<string, mixed>>
 */
function cmRecentPartners(PDO $db, int $limit = 10): array
{
    $stmt = $db->prepare(
        "SELECT pt.id, pt.name, pt.slug, pt.status,
                (SELECT al.created_at FROM audit_log al
                 WHERE al.entity_type = 'partners' AND al.action = 'insert'
                   AND al.entity_id = CAST(pt.id AS TEXT)
                 ORDER BY al.created_at DESC LIMIT 1) AS created_at,
                (SELECT COUNT(*) FROM courses c WHERE c.learninghub_partner_id = pt.id) AS course_count
         FROM partners pt
         ORDER BY pt.id DESC
         LIMIT :limit"
    );
    $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
    $stmt->execute();

    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

/**
 * Most recently added partner administrators (partner_contacts rows), newest
 * first by added_at.
 *
 * @return list<array<string, mixed>>
 */
function cmRecentPartnerAdmins(PDO $db, int $limit = 10): array
{
    $stmt = $db->prepare(
        // Identity resolves from `people` — partner_contacts is an edge table
        // since #453 phase 3b and no longer carries name/email/title/idir.
        "SELECT pc.id, pc.role, pc.added_at, pc.person_id,
                pe.name, pe.preferred_name, pe.last_name, pe.email, pe.title, pe.idir,
                pt.id AS partner_id, pt.name AS partner_name
         FROM partner_contacts pc
         INNER JOIN people pe ON pe.id = pc.person_id
         LEFT JOIN partners pt ON pt.id = pc.partner_id
         WHERE pc.retired_at IS NULL
         ORDER BY (pc.added_at IS NULL), pc.added_at DESC, pc.id DESC
         LIMIT :limit"
    );
    $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
    $stmt->execute();

    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    foreach ($rows as &$row) {
        $row['name'] = partnerContactDisplayName($row);
    }
    unset($row);

    return $rows;
}

/**
 * Recently retired (deleted) partner administrators, reconstructed from the
 * partner_contacts delete audit rows. Partner name resolves from the snapshot's
 * partner_id where the partner still exists.
 *
 * @return list<array<string, mixed>>
 */
function cmRetiredPartnerAdmins(PDO $db, int $limit = 10): array
{
    $stmt = $db->prepare(
        // The delete snapshot holds person_id, not a name: identity came off
        // partner_contacts in #453 phase 3b, so the trigger records the link and
        // the person is resolved here. That is strictly better — a removed
        // contact now shows the person's CURRENT name rather than whatever was
        // copied onto the row when it was created.
        "SELECT al.id, al.created_at, al.actor,
                pe.name AS name,
                pe.preferred_name AS preferred_name,
                pe.last_name AS last_name,
                pe.email AS email,
                pe.idir AS idir,
                json_extract(al.context_json, '$.role') AS role,
                json_extract(al.context_json, '$.partner_id') AS partner_id,
                pt.name AS partner_name
         FROM audit_log al
         LEFT JOIN partners pt ON pt.id = json_extract(al.context_json, '$.partner_id')
         LEFT JOIN people pe ON pe.id = json_extract(al.context_json, '$.person_id')
         WHERE al.entity_type = 'partner_contacts' AND al.action = 'delete'
         ORDER BY al.created_at DESC
         LIMIT :limit"
    );
    $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
    $stmt->execute();

    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    foreach ($rows as &$row) {
        $row['name'] = partnerContactDisplayName($row);
    }
    unset($row);

    return $rows;
}

/**
 * Recent actual writes to course records, straight from the audit log — these
 * are committed database changes, distinct from the change-request workflow.
 * Actor and course name are resolved for display.
 *
 * @return list<array<string, mixed>>
 */
function cmRecentCourseWrites(PDO $db, int $limit = 15): array
{
    $stmt = $db->prepare(
        "SELECT al.id, al.created_at, al.action, al.event_type, al.actor, al.entity_id,
                c.course_name,
                p.name AS actor_name, p.preferred_name AS actor_preferred, p.last_name AS actor_last
         FROM audit_log al
         LEFT JOIN courses c ON c.course_id = al.entity_id
         LEFT JOIN people p ON p.idir = al.actor COLLATE NOCASE
         WHERE al.entity_type = 'courses'
         ORDER BY al.created_at DESC, al.id DESC
         LIMIT :limit"
    );
    $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
    $stmt->execute();

    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

/**
 * Summary of the course change-request workload: counts per progress state
 * (in lifecycle order), open/closed totals, urgent open count, and a breakdown
 * of open CRs by approval status.
 *
 * @return array{
 *     progress: array<string, int>,
 *     open_total: int,
 *     closed_total: int,
 *     urgent_open: int,
 *     approval: array<string, int>
 * }
 */
function cmChangeRequestSummary(PDO $db): array
{
    $progress = array_fill_keys(CM_CR_PROGRESS_ORDER, 0);
    $rows = $db->query("SELECT progress, COUNT(*) AS n FROM courses_changes GROUP BY progress")
        ->fetchAll(PDO::FETCH_ASSOC);
    foreach ($rows as $row) {
        $key = (string)$row['progress'];
        $progress[$key] = ($progress[$key] ?? 0) + (int)$row['n'];
    }

    $closed = (int)($progress['Closed'] ?? 0);
    $openTotal = array_sum($progress) - $closed;

    $urgentOpen = (int)$db->query(
        "SELECT COUNT(*) FROM courses_changes WHERE progress <> 'Closed' AND urgent = 1"
    )->fetchColumn();

    $approval = [];
    $appRows = $db->query(
        "SELECT COALESCE(NULLIF(approval_status, ''), '(none)') AS approval_status, COUNT(*) AS n
         FROM courses_changes
         WHERE progress <> 'Closed'
         GROUP BY approval_status
         ORDER BY n DESC"
    )->fetchAll(PDO::FETCH_ASSOC);
    foreach ($appRows as $row) {
        $approval[(string)$row['approval_status']] = (int)$row['n'];
    }

    return [
        'progress' => $progress,
        'open_total' => $openTotal,
        'closed_total' => $closed,
        'urgent_open' => $urgentOpen,
        'approval' => $approval,
    ];
}

/**
 * Open course change requests (progress <> 'Closed'), urgent first then most
 * recently touched.
 *
 * @return list<array<string, mixed>>
 */
function cmRecentChangeRequests(PDO $db, int $limit = 10): array
{
    $stmt = $db->prepare(
        "SELECT cc.changeid, cc.courseid, cc.category, cc.scope, cc.progress,
                cc.approval_status, cc.urgent, assignee.name AS assign_to, cc.date_created, cc.date_modified,
                c.course_name
         FROM courses_changes cc
         LEFT JOIN courses c ON c.course_id = cc.courseid
         LEFT JOIN people assignee ON assignee.id = cc.assign_to_id
         WHERE cc.progress <> 'Closed'
         ORDER BY cc.urgent DESC, cc.date_modified DESC
         LIMIT :limit"
    );
    $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
    $stmt->execute();

    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

/**
 * Open change requests grouped by assignee (unassigned bucketed together).
 *
 * @return list<array{assignee: string, n: int}>
 */
function cmChangeRequestsByAssignee(PDO $db): array
{
    $rows = $db->query(
        "SELECT COALESCE(p.name, '(unassigned)') AS assignee, COUNT(*) AS n
         FROM courses_changes cc
         LEFT JOIN people p ON p.id = cc.assign_to_id
         WHERE cc.progress <> 'Closed'
         GROUP BY assignee
         ORDER BY n DESC, assignee COLLATE NOCASE"
    )->fetchAll(PDO::FETCH_ASSOC);

    return array_map(
        static fn (array $r): array => ['assignee' => (string)$r['assignee'], 'n' => (int)$r['n']],
        $rows
    );
}

/**
 * Corporate Learning Branch active courses with no current Course Steward.
 *
 * @return list<array<string, mixed>>
 */
function cmCoursesMissingSteward(PDO $db, int $limit = 50): array
{
    return courseRoleUnassignedCourses($db, COURSE_STEWARD_ROLE, 'Active', $limit);
}

/**
 * Open (Draft) resource reviews, newest first, with the linked course name.
 *
 * @return list<array<string, mixed>>
 */
function cmOpenResourceReviews(PDO $db, int $limit = 10): array
{
    $stmt = $db->prepare(
        "SELECT r.review_id, r.resource_name, r.resource_type, r.course_id,
                r.created_by, r.created_at, r.updated_at,
                c.course_name
         FROM resource_reviews r
         LEFT JOIN courses c ON c.course_id = r.course_id
         WHERE r.status = 'Draft'
         ORDER BY r.created_at DESC
         LIMIT :limit"
    );
    $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
    $stmt->execute();

    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

/**
 * Active courses with no GitHub repository URL set.
 *
 * @return list<array<string, mixed>>
 */
function cmCoursesWithoutRepo(PDO $db, int $limit = 50): array
{
    $stmt = $db->prepare(
        "SELECT c.course_id, c.course_name, c.status, c.completion_model
         FROM courses c
         WHERE c.status = 'Active'
           AND (c.repository_url IS NULL OR c.repository_url = '')
         ORDER BY c.course_name COLLATE NOCASE
         LIMIT :limit"
    );
    $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
    $stmt->execute();

    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

/**
 * Active courses not edited within the given number of months (or never
 * stamped), oldest/never first — overdue for a curation pass.
 *
 * @return list<array<string, mixed>>
 */
function cmStaleCourses(PDO $db, int $months = 12, int $limit = 10): array
{
    $interval = '-' . max(1, $months) . ' months';
    $stmt = $db->prepare(
        "SELECT c.course_id, c.course_name, c.modified_at
         FROM courses c
         WHERE c.status = 'Active'
           AND (c.modified_at IS NULL OR c.modified_at = '' OR c.modified_at < date('now', :interval))
         ORDER BY (c.modified_at IS NULL OR c.modified_at = '') DESC, c.modified_at ASC
         LIMIT :limit"
    );
    $stmt->bindValue(':interval', $interval, PDO::PARAM_STR);
    $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
    $stmt->execute();

    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

/**
 * Active courses with an empty description — a learner-facing content gap.
 *
 * @return list<array<string, mixed>>
 */
function cmCoursesMissingDescription(PDO $db, int $limit = 10): array
{
    $stmt = $db->prepare(
        "SELECT c.course_id, c.course_name
         FROM courses c
         WHERE c.status = 'Active'
           AND (c.course_description IS NULL OR TRIM(c.course_description) = '')
         ORDER BY c.course_name COLLATE NOCASE
         LIMIT :limit"
    );
    $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
    $stmt->execute();

    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}
