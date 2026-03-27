<?php

/**
 * Search API Endpoint
 *
 * GET only. Cross-entity search across courses (FTS5), people (LIKE), and classes (LIKE).
 * Requires ?q=term query parameter.
 */

require_once __DIR__ . '/bootstrap.php';

apiRequireMethod('GET');
apiRequireAuth();

$q = trim($_GET['q'] ?? '');
if ($q === '') {
    apiError('Search query is required (?q=term)', 422);
}

$limit = min(25, max(1, (int) ($_GET['limit'] ?? 10)));

searchAll($q, $limit);

// ── Handler ─────────────────────────────────────────────────────────────────

function searchAll(string $q, int $limit): void
{
    global $db;

    $results = [
        'query' => $q,
        'courses' => searchCourses($db, $q, $limit),
        'people' => searchPeople($db, $q, $limit),
        'classes' => searchClasses($db, $q, $limit),
    ];

    $results['counts'] = [
        'courses' => count($results['courses']),
        'people' => count($results['people']),
        'classes' => count($results['classes']),
        'total' => count($results['courses']) + count($results['people']) + count($results['classes']),
    ];

    apiSuccess($results);
}

function searchCourses(PDO $db, string $q, int $limit): array
{
    // Try FTS5 first
    try {
        $stmt = $db->prepare("
            SELECT c.CourseID, c.CourseName, c.CourseShort, c.Status, c.Platform
            FROM courses c
            INNER JOIN courses_fts ON courses_fts.CourseID = c.CourseID
            WHERE courses_fts MATCH :q
            LIMIT :limit
        ");
        $stmt->bindValue(':q', $q);
        $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
        $stmt->execute();
        $results = $stmt->fetchAll(PDO::FETCH_ASSOC);

        if (!empty($results)) {
            return $results;
        }
    } catch (PDOException $e) {
        // FTS5 syntax error — fall through to LIKE
    }

    // Fallback to LIKE
    $stmt = $db->prepare("
        SELECT CourseID, CourseName, CourseShort, Status, Platform
        FROM courses
        WHERE CourseName LIKE :q OR CourseShort LIKE :q OR CourseDescription LIKE :q
              OR Keywords LIKE :q OR CourseID LIKE :q
        LIMIT :limit
    ");
    $stmt->bindValue(':q', "%$q%");
    $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
    $stmt->execute();

    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

function searchPeople(PDO $db, string $q, int $limit): array
{
    $stmt = $db->prepare("
        SELECT IDIR, Name, preferred_name, Email, Title, Status, Role
        FROM people
        WHERE Name LIKE :q OR IDIR LIKE :q OR Email LIKE :q OR Title LIKE :q
              OR preferred_name LIKE :q
        LIMIT :limit
    ");
    $stmt->bindValue(':q', "%$q%");
    $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
    $stmt->execute();

    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

function searchClasses(PDO $db, string $q, int $limit): array
{
    $stmt = $db->prepare("
        SELECT ClassID, CourseID, CourseName, StartDate, EndDate, Status,
               VenueName, VenueCity
        FROM classes
        WHERE ClassID LIKE :q OR CourseName LIKE :q OR VenueName LIKE :q
              OR VenueCity LIKE :q
        LIMIT :limit
    ");
    $stmt->bindValue(':q', "%$q%");
    $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
    $stmt->execute();

    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}
