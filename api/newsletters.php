<?php

/**
 * Newsletters API Endpoint
 *
 * Superadmin only. GET only. Uses the separate newsletter database.
 *
 * GET                      — List newsletters with subscriber counts
 * GET ?id=X                — Single newsletter with subscriber counts
 * GET ?id=X&sub=subscribers — Paginated subscriber list for a newsletter
 */

require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/../includes/newsletter_db.php';

apiRequireMethod('GET');
apiRequireAuth(true); // superadmin only

$id = apiId();
$sub = $_GET['sub'] ?? null;

if ($id) {
    if ($sub === 'subscribers') {
        listSubscribers($id);
    } else {
        getNewsletter($id);
    }
} else {
    listNewsletters();
}

// ── Handlers ────────────────────────────────────────────────────────────────

function listNewsletters(): void
{
    $nlDb = getNewsletterDb();

    $sql = "
        SELECT n.*,
               (SELECT COUNT(*) FROM subscriptions s WHERE s.newsletter_id = n.id AND s.status = 'active') AS active_subscribers,
               (SELECT COUNT(*) FROM subscriptions s WHERE s.newsletter_id = n.id) AS total_subscribers
        FROM newsletters n
        ORDER BY n.name
    ";
    $newsletters = $nlDb->query($sql)->fetchAll(PDO::FETCH_ASSOC);

    apiSuccess($newsletters);
}

function getNewsletter(string $id): void
{
    $nlDb = getNewsletterDb();

    $stmt = $nlDb->prepare("
        SELECT n.*,
               (SELECT COUNT(*) FROM subscriptions s WHERE s.newsletter_id = n.id AND s.status = 'active') AS active_subscribers,
               (SELECT COUNT(*) FROM subscriptions s WHERE s.newsletter_id = n.id) AS total_subscribers
        FROM newsletters n
        WHERE n.id = :id
    ");
    $stmt->execute([':id' => $id]);
    $newsletter = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$newsletter) {
        apiError('Newsletter not found', 404);
    }

    apiSuccess($newsletter);
}

function listSubscribers(string $id): void
{
    $nlDb = getNewsletterDb();

    // Verify newsletter exists
    $exists = $nlDb->prepare("SELECT 1 FROM newsletters WHERE id = :id");
    $exists->execute([':id' => $id]);
    if (!$exists->fetch()) {
        apiError('Newsletter not found', 404);
    }

    $pagination = apiPagination();

    $conditions = ['s.newsletter_id = :id'];
    $params = [':id' => $id];

    $status = $_GET['status'] ?? '';
    if ($status !== '') {
        $conditions[] = "s.status = :status";
        $params[':status'] = $status;
    }

    $whereSql = 'WHERE ' . implode(' AND ', $conditions);

    $countStmt = $nlDb->prepare("SELECT COUNT(*) FROM subscriptions s $whereSql");
    $countStmt->execute($params);
    $total = (int) $countStmt->fetchColumn();

    $sql = "
        SELECT s.id, s.email, s.status, s.source, s.created_at, s.updated_at
        FROM subscriptions s
        $whereSql
        ORDER BY s.email
        LIMIT :limit OFFSET :offset
    ";
    $stmt = $nlDb->prepare($sql);
    foreach ($params as $k => $v) {
        $stmt->bindValue($k, $v);
    }
    $stmt->bindValue(':limit', $pagination['limit'], PDO::PARAM_INT);
    $stmt->bindValue(':offset', $pagination['offset'], PDO::PARAM_INT);
    $stmt->execute();

    apiList($stmt->fetchAll(PDO::FETCH_ASSOC), $total, $pagination['page'], $pagination['per_page']);
}
