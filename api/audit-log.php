<?php

/**
 * Audit Log API Endpoint
 *
 * GET only (read-only). Paginated audit log with filters.
 *
 * GET — List audit log entries (filters: entity_type, entity_id, actor, action,
 *        date_from, date_to)
 */

require_once __DIR__ . '/bootstrap.php';

apiRequireMethod('GET');
apiRequireAuth(true);

listAuditLog();

// ── Handler ─────────────────────────────────────────────────────────────────

function listAuditLog(): void
{
    global $db;

    $pagination = apiPagination();

    $conditions = ['1=1'];
    $params = [];

    $filters = [
        'entity_type' => 'al.entity_type',
        'entity_id' => 'al.entity_id',
        'actor' => 'al.actor',
        'action' => 'al.action',
    ];
    foreach ($filters as $paramName => $column) {
        $value = $_GET[$paramName] ?? '';
        if ($value !== '') {
            $conditions[] = "$column = :$paramName";
            $params[":$paramName"] = $value;
        }
    }

    $dateFrom = $_GET['date_from'] ?? '';
    if ($dateFrom !== '') {
        $conditions[] = "al.created_at >= :date_from";
        $params[':date_from'] = $dateFrom;
    }

    $dateTo = $_GET['date_to'] ?? '';
    if ($dateTo !== '') {
        $conditions[] = "al.created_at <= :date_to";
        $params[':date_to'] = $dateTo;
    }

    $whereSql = 'WHERE ' . implode(' AND ', $conditions);

    $countStmt = $db->prepare("SELECT COUNT(*) FROM audit_log al $whereSql");
    $countStmt->execute($params);
    $total = (int) $countStmt->fetchColumn();

    $sql = "
        SELECT al.id, al.event_type, al.entity_type, al.entity_id, al.action,
               al.actor, al.ip_address, al.changes_json, al.context_json, al.created_at
        FROM audit_log al
        $whereSql
        ORDER BY al.created_at DESC
        LIMIT :limit OFFSET :offset
    ";
    $stmt = $db->prepare($sql);
    foreach ($params as $k => $v) {
        $stmt->bindValue($k, $v);
    }
    $stmt->bindValue(':limit', $pagination['limit'], PDO::PARAM_INT);
    $stmt->bindValue(':offset', $pagination['offset'], PDO::PARAM_INT);
    $stmt->execute();

    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // Decode JSON fields for convenience
    foreach ($rows as &$row) {
        if ($row['changes_json']) {
            $row['changes'] = json_decode($row['changes_json'], true);
        }
        if ($row['context_json']) {
            $row['context'] = json_decode($row['context_json'], true);
        }
    }
    unset($row);

    apiList($rows, $total, $pagination['page'], $pagination['per_page']);
}
