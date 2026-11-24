<?php

/**
 * Course Request service.
 *
 * Persists a submitted New Course Request wizard draft. Extracted from the
 * step-7 handler in course_request.php so the write path lives in one testable
 * place (mirroring course_edit_service.php::saveCourse()) rather than inline in
 * the page — which is how it silently diverged from the edit path and shipped
 * the blank-FK bug. The page stays a thin dispatcher: it calls this, then does
 * the post-commit side effects (repo scaffold, email) and the redirect.
 */

require_once __DIR__ . '/people_picker_service.php';    // resolvePersonId()
require_once __DIR__ . '/hosting_platform_service.php';  // setHostingPlatformsForCourse()
require_once __DIR__ . '/course_technology_service.php'; // setCourseTechnologiesForCourse()
require_once __DIR__ . '/validation.php';                // validateUrl()
require_once __DIR__ . '/course_service.php';            // validateCourseLinkValue()

/**
 * Persist a course request from a wizard draft, inside a single transaction.
 *
 * Inserts the course (status 'Requested'), its hosting-platform and
 * course-technology junction rows, team members, and links. Optional FK id
 * fields ('' when a dropdown is left blank) are coerced to NULL so they don't
 * violate the topic/audience/delivery/partner foreign keys.
 *
 * @param array<string,mixed> $draft         The wizard draft (session state).
 * @param string              $requesterIdir Authenticated requester IDIR.
 * @return array{course_id:string, team_emails:list<string>} New course id and
 *         the notifiable team-member emails (for the caller's email step).
 * @throws \PDOException on failure — the transaction is rolled back first.
 */
function saveCourseRequest(PDO $db, array $draft, string $requesterIdir): array
{
    $courseId = date('YmdHis') . rand(100, 999);
    $teamEmails = [];

    $db->beginTransaction();
    try {
        // Resolve the registration platform's display name for the legacy text
        // column (platforms.id is a text slug, e.g. 'psa-learning-system').
        $platformName = null;
        if (!empty($draft['platform_id'])) {
            $ps = $db->prepare("SELECT name FROM platforms WHERE id = ?");
            $ps->execute([(string) $draft['platform_id']]);
            $platformName = $ps->fetchColumn() ?: null;
        }

        $stmt = $db->prepare("
            INSERT INTO courses (
                course_id, status, course_name, course_short, course_description, course_abstract,
                topic_id, audience_id, delivery_method_id,
                prerequisites, keywords,
                requested_by_person_id, min_enroll, max_enroll, class_days,
                start_time, end_time, requested, course_notes, platform, registration_link, learninghub_partner_id,
                effective_date, repository_url, legacy_content_folder,
                legacy_content_source, elm_course_id, chefs_form_id, completion_model,
                hub_include_sync
            ) VALUES (
                :course_id, 'Requested', :course_name, :course_short, :course_description, :course_abstract,
                :topic_id, :audience_id, :delivery_method_id,
                :prerequisites, :keywords,
                (SELECT id FROM people WHERE idir = :requested_by COLLATE NOCASE),
                :min_enroll, :max_enroll, :class_days,
                :start_time, :end_time, datetime('now', 'localtime'), :course_notes, :platform, :registration_link, :partner_id,
                :effective_date, :repository_url, :content_folder,
                :content_source, :elm_course_id, :chefs_form_id, :completion_model,
                1 -- in the ELM sync unless a person excludes it (#575)
            )
        ");
        $stmt->execute([
            ':course_id' => $courseId,
            ':course_name' => $draft['course_name'],
            ':course_short' => $draft['course_short'],
            ':course_description' => $draft['course_description'] ?? '',
            ':course_abstract' => $draft['course_abstract'] ?? '',
            // FK id fields: an unselected dropdown submits '' (not null), and
            // '' ?? null stays '' — which the topic/audience/delivery/partner FKs
            // reject as an orphan. Use ?: to coerce blanks to NULL.
            ':topic_id' => ($draft['topic_id'] ?? '') ?: null,
            ':audience_id' => ($draft['audience_id'] ?? '') ?: null,
            ':delivery_method_id' => ($draft['delivery_method_id'] ?? '') ?: null,
            ':prerequisites' => null,
            ':keywords' => $draft['keywords'] ?? null,
            ':requested_by' => $requesterIdir,
            ':min_enroll' => $draft['min_enroll'] ?? 5,
            ':max_enroll' => $draft['max_enroll'] ?? 20,
            ':class_days' => $draft['class_days'] ?? 1,
            ':start_time' => $draft['start_time'] ?? null,
            ':end_time' => $draft['end_time'] ?? null,
            ':course_notes' => $draft['notes'] ?? null,
            ':platform' => $platformName ?: null,
            // validateUrl() = http(s) + host only, else null — a low-privilege
            // requester must not be able to plant a javascript: URL that later
            // renders into an href an admin reviewer clicks (stored XSS).
            ':registration_link' => validateUrl((string)($draft['registration_link'] ?? '')),
            ':partner_id' => ($draft['partner_id'] ?? '') ?: null,
            ':effective_date' => ($draft['effective_date'] ?? '') ?: null,
            ':repository_url' => validateUrl((string)($draft['repository_url'] ?? '')),
            ':content_folder' => ($draft['content_folder'] ?? '') ?: null,
            ':content_source' => ($draft['content_source'] ?? '') ?: 'learning',
            ':elm_course_id' => ($draft['elm_course_id'] ?? '') ?: null,
            ':chefs_form_id' => ($draft['chefs_form_id'] ?? '') ?: null,
            ':completion_model' => $draft['completion_model'] ?? 'undefined',
        ]);

        // Selected hosting platforms / course technologies (junctions), keyed by
        // the generated course id — only when any were picked.
        if (!empty($draft['hosting_platforms']) && is_array($draft['hosting_platforms'])) {
            setHostingPlatformsForCourse($db, $courseId, $draft['hosting_platforms']);
        }
        if (!empty($draft['course_technologies']) && is_array($draft['course_technologies'])) {
            setCourseTechnologiesForCourse($db, $courseId, $draft['course_technologies']);
        }

        // Team members. The picker submits a people.id; resolvePersonId() also
        // accepts a legacy idir from an older draft. Collect notifiable emails in
        // the same pass so the caller can trigger the team notification. (#108)
        $teamStmt = $db->prepare("INSERT OR IGNORE INTO courses_people (course_id, role, person_id, date) VALUES (?, ?, ?, date('now'))");
        $emailStmt = $db->prepare("SELECT email FROM people WHERE id = ? AND email IS NOT NULL AND email != ''");
        foreach ($draft['team_members'] ?? [] as $i => $token) {
            $role = $draft['team_roles'][$i] ?? '';
            $personId = resolvePersonId($db, (string) $token);
            if ($personId && $role) {
                $teamStmt->execute([$courseId, $role, $personId]);
                $emailStmt->execute([$personId]);
                $te = $emailStmt->fetchColumn();
                if ($te) {
                    $teamEmails[] = $te;
                }
            }
        }

        // Additional links (created_by resolves the requester to a people.id).
        if (!empty($draft['links'])) {
            $personIdStmt = $db->prepare("SELECT id FROM people WHERE idir = ? COLLATE NOCASE");
            $personIdStmt->execute([$requesterIdir]);
            $personIdResult = $personIdStmt->fetchColumn();
            $createdById = $personIdResult !== false ? (int) $personIdResult : null;
            $linkStmt = $db->prepare("
                INSERT INTO courses_links (course_id, url, link_type_id, created_by_id)
                VALUES (?, ?, ?, ?)
            ");
            foreach ($draft['links'] as $lnk) {
                $linkTypeId = isset($lnk['link_type_id']) ? (int) $lnk['link_type_id'] : 0;
                // Validate each URL against its link type (http(s) for url types,
                // UNC/drive for path types) — the same gate the course editor
                // uses. Drops unsafe schemes (javascript:, data:) rather than
                // storing them to render later as an href.
                $safeUrl = $linkTypeId > 0
                    ? validateCourseLinkValue($db, $linkTypeId, (string)($lnk['url'] ?? ''))
                    : null;
                if ($safeUrl === null) {
                    continue;
                }
                $linkStmt->execute([$courseId, $safeUrl, $linkTypeId, $createdById]);
            }
        }

        $db->commit();
    } catch (\Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        throw $e;
    }

    return ['course_id' => $courseId, 'team_emails' => $teamEmails];
}
