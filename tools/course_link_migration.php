<?php

/**
 * Legacy course columns that should be normalized into courses_links.
 * Maps column name → link_types.name.
 */
function getLegacyCourseLinkFieldMap(): array
{
    return [
        // NB: registration_link is intentionally NOT mapped — registration is a
        // first-class column (courses.registration_link), not a course link. The
        // 'Registration Link' type has been retired.
        'evaluations_link' => 'Evaluations Link',
        'elm' => 'ELM Direct Link',
        'path_lan' => 'LAN Path',
        'path_staging' => 'Staging Path',
        'path_live' => 'Production Path',
        'path_nik' => 'Kepler (NIK) Path',
        'repository_url' => 'Repository',
    ];
}

/**
 * Copy legacy URL fields from courses into courses_links.
 *
 * Safe to re-run: existing (CourseID, url) pairs are skipped.
 *
 * @return array{migrated:int,skipped_flag:int,skipped_exists:int,per_field:array<string,int>}
 */
function migrateLegacyCourseLinks(PDO $db): array
{
    $fieldMap = getLegacyCourseLinkFieldMap();
    $skipValues = ['yes', 'no', '0', '1', 'testing', 'test', 'n/a', 'na', 'none', 'tbd'];

    $typeIdMap = [];
    foreach ($db->query("SELECT id, name FROM link_types")->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $typeIdMap[$row['name']] = (int)$row['id'];
    }

    $insertStmt = $db->prepare("
        INSERT INTO courses_links (course_id, url, link_type_id, description, sort_order)
        VALUES (:course, :url, :link_type_id, :description, :sort_order)
    ");

    $checkStmt = $db->prepare("
        SELECT COUNT(*) FROM courses_links WHERE course_id = ? AND url = ?
    ");

    $stats = [
        'migrated' => 0,
        'skipped_flag' => 0,
        'skipped_exists' => 0,
        'per_field' => [],
    ];

    $existingCols = array_column(
        $db->query("PRAGMA table_info(courses)")->fetchAll(PDO::FETCH_ASSOC),
        'name'
    );

    $sortOrder = 0;

    foreach ($fieldMap as $column => $typeName) {
        $sortOrder += 10;
        if (!in_array($column, $existingCols, true)) {
            continue;
        }
        $linkTypeId = $typeIdMap[$typeName] ?? null;
        if ($linkTypeId === null) {
            continue;
        }
        $rows = $db->query("
            SELECT course_id, $column AS link_value
            FROM courses
            WHERE $column IS NOT NULL AND TRIM($column) <> ''
        ")->fetchAll(PDO::FETCH_ASSOC);

        $fieldCount = 0;
        foreach ($rows as $row) {
            $value = trim((string)($row['link_value'] ?? ''));
            if ($value === '') {
                continue;
            }

            if (in_array(strtolower($value), $skipValues, true)) {
                $stats['skipped_flag']++;
                continue;
            }

            $checkStmt->execute([$row['course_id'], $value]);
            if ((int)$checkStmt->fetchColumn() > 0) {
                $stats['skipped_exists']++;
                continue;
            }

            $insertStmt->execute([
                ':course' => $row['course_id'],
                ':url' => $value,
                ':link_type_id' => $linkTypeId,
                ':description' => "Migrated from $column field",
                ':sort_order' => $sortOrder,
            ]);

            $fieldCount++;
            $stats['migrated']++;
        }

        $stats['per_field'][$column] = $fieldCount;
    }

    return $stats;
}
