<?php

/**
 * Sync API Endpoint
 *
 * Superadmin only. GET only (read-only).
 *
 * GET                 — List sync runs (paginated)
 * GET ?id=X           — Single sync run with changes
 * GET ?action=status  — File existence info for sync dashboard
 */

require_once __DIR__ . '/bootstrap.php';

apiRequireMethod('GET');
apiRequireAuth(true); // superadmin only

$method = apiMethod();
$id = apiId();
$action = $_GET['action'] ?? '';

if ($action === 'status') {
    getSyncStatus();
} elseif ($id) {
    getSyncRun($id);
} else {
    listSyncRuns();
}

// ── Handlers ────────────────────────────────────────────────────────────────

function listSyncRuns(): void
{
    global $db;

    $pagination = apiPagination();

    $countStmt = $db->query("SELECT COUNT(*) FROM sync_runs");
    $total = (int) $countStmt->fetchColumn();

    $sql = "
        SELECT sync_id, started_at, completed_at, status,
               feed_courses_processed, database_courses_checked,
               new_courses, updated_courses, reactivated_courses,
               unchanged_courses, removed_from_hub, error_message
        FROM sync_runs
        ORDER BY started_at DESC
        LIMIT :limit OFFSET :offset
    ";
    $stmt = $db->prepare($sql);
    $stmt->bindValue(':limit', $pagination['limit'], PDO::PARAM_INT);
    $stmt->bindValue(':offset', $pagination['offset'], PDO::PARAM_INT);
    $stmt->execute();

    apiList($stmt->fetchAll(PDO::FETCH_ASSOC), $total, $pagination['page'], $pagination['per_page']);
}

function getSyncRun(string $id): void
{
    global $db;

    $stmt = $db->prepare("SELECT * FROM sync_runs WHERE sync_id = :id");
    $stmt->execute([':id' => $id]);
    $run = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$run) {
        apiError('Sync run not found', 404);
    }

    // Changes for this run
    $changesStmt = $db->prepare("
        SELECT change_id, course_id, elm_course_id, course_name, change_type,
               field_name, old_value, new_value, change_reason, created_at
        FROM course_changes
        WHERE sync_id = :id
        ORDER BY created_at
    ");
    $changesStmt->execute([':id' => $id]);
    $run['changes'] = $changesStmt->fetchAll(PDO::FETCH_ASSOC);

    apiSuccess($run);
}

function getSyncStatus(): void
{
    $syncDir = defined('STORAGE_DIR') ? STORAGE_DIR . 'sync/' : __DIR__ . '/../storage/sync/';

    $files = [
        'elm_course_export' => $syncDir . 'elm_course_export.csv',
        'elm_enrolment_export' => $syncDir . 'elm_enrolment_export.csv',
    ];

    $status = [];
    foreach ($files as $name => $path) {
        $status[$name] = [
            'exists' => file_exists($path),
            'size' => file_exists($path) ? filesize($path) : null,
            'modified' => file_exists($path) ? date('Y-m-d H:i:s', filemtime($path)) : null,
        ];
    }

    // Latest sync run
    global $db;
    $latest = $db->query("SELECT * FROM sync_runs ORDER BY started_at DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);

    apiSuccess([
        'files' => $status,
        'latest_run' => $latest ?: null,
    ]);
}
