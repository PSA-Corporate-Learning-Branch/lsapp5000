<?php

/**
 * Course Role Service
 *
 * Shared read-only queries for course-team role coverage.
 */

const COURSE_STEWARD_ROLE = 'Course Steward';
const COURSE_STEWARD_PARTNER_NAME = 'PSA Corporate Learning Branch';

/**
 * Course Steward coverage is owned by the Corporate Learning Branch. Other
 * course-team roles continue to cover the full catalog.
 */
function courseRoleRequiresCorporatePartner(string $role): bool
{
    return strcasecmp(trim($role), COURSE_STEWARD_ROLE) === 0;
}

/**
 * Count courses with no current assignment for a role, grouped by status.
 *
 * @return array{active: int, inactive: int}
 */
function courseRoleUnassignedCounts(PDO $db, string $role): array
{
    $sql = "SELECT COUNT(CASE WHEN c.status = 'Active' THEN 1 END) AS active,
                   COUNT(CASE WHEN c.status != 'Active' THEN 1 END) AS inactive
            FROM courses c
            WHERE NOT EXISTS (
                SELECT 1 FROM courses_people cp
                WHERE cp.course_id = c.course_id
                  AND cp.role = :role
                  AND cp.ended_at IS NULL
            )";
    $params = [':role' => $role];

    if (courseRoleRequiresCorporatePartner($role)) {
        $sql .= " AND c.status = 'Active'
                  AND EXISTS (
                    SELECT 1 FROM partners pt
                    WHERE pt.id = c.learninghub_partner_id
                      AND pt.name = :partner_name COLLATE NOCASE
                  )";
        $params[':partner_name'] = COURSE_STEWARD_PARTNER_NAME;
    }

    $stmt = $db->prepare($sql);
    $stmt->execute($params);
    $row = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];

    return [
        'active' => (int)($row['active'] ?? 0),
        'inactive' => (int)($row['inactive'] ?? 0),
    ];
}

/**
 * List courses with no current assignment for a role and status.
 *
 * @return list<array<string, mixed>>
 */
function courseRoleUnassignedCourses(PDO $db, string $role, string $status, int $limit = 0): array
{
    if (courseRoleRequiresCorporatePartner($role)) {
        $status = 'Active';
    }

    $sql = "SELECT c.course_id, c.course_name, c.status, c.modified_at
            FROM courses c
            WHERE c.status = :status
              AND NOT EXISTS (
                  SELECT 1 FROM courses_people cp
                  WHERE cp.course_id = c.course_id
                    AND cp.role = :role
                    AND cp.ended_at IS NULL
              )";
    $params = [
        ':status' => $status,
        ':role' => $role,
    ];

    if (courseRoleRequiresCorporatePartner($role)) {
        $sql .= " AND EXISTS (
                    SELECT 1 FROM partners pt
                    WHERE pt.id = c.learninghub_partner_id
                      AND pt.name = :partner_name COLLATE NOCASE
                  )";
        $params[':partner_name'] = COURSE_STEWARD_PARTNER_NAME;
    }

    $sql .= ' ORDER BY c.course_name COLLATE NOCASE';
    if ($limit > 0) {
        $sql .= ' LIMIT :limit';
    }

    $stmt = $db->prepare($sql);
    foreach ($params as $name => $value) {
        $stmt->bindValue($name, $value, PDO::PARAM_STR);
    }
    if ($limit > 0) {
        $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
    }
    $stmt->execute();

    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}
