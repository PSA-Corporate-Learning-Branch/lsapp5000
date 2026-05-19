<?php

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();

/**
 * Restore page feedback threads + comments from the JSON seed file.
 * Idempotent: skips if the seed file is missing or the tables already have data.
 *
 * Usage:  php tools/import_page_feedback.php
 */

require_once __DIR__ . '/../includes/config.php';

$seedFile = __DIR__ . '/../import-data/page_feedback_seed.json';
if (!file_exists($seedFile)) {
    echo "No page feedback seed file at $seedFile — skipping.\n";
    exit(0);
}

$dbFile = DATABASE_PATH;
if (!file_exists($dbFile)) {
    fwrite(STDERR, "Database not found at $dbFile\n");
    exit(1);
}

$db = new PDO("sqlite:$dbFile");
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

$db->sqliteCreateFunction('audit_actor', fn () => 'import', 0);
$db->sqliteCreateFunction('audit_ip', fn () => 'cli', 0);
$db->sqliteCreateFunction('audit_diff', function (?string $oldJson, ?string $newJson): ?string {
    if ($oldJson === null || $newJson === null) {
        return null;
    }
    $old = json_decode($oldJson, true) ?? [];
    $new = json_decode($newJson, true) ?? [];
    $diff = [];
    foreach ($old as $key => $val) {
        $newVal = $new[$key] ?? null;
        if ((string)($val ?? '') !== (string)($newVal ?? '')) {
            $diff[$key] = ['old' => $val, 'new' => $newVal];
        }
    }
    foreach ($new as $key => $val) {
        if (!array_key_exists($key, $old)) {
            $diff[$key] = ['old' => null, 'new' => $val];
        }
    }
    return $diff ? json_encode($diff) : null;
}, 2);

$existing = (int)$db->query('SELECT COUNT(*) FROM page_feedback_threads')->fetchColumn();
if ($existing > 0) {
    echo "page_feedback_threads already has $existing rows — skipping seed import.\n";
    exit(0);
}

$payload = json_decode(file_get_contents($seedFile), true);
if (!is_array($payload)) {
    fwrite(STDERR, "Seed file is not valid JSON: $seedFile\n");
    exit(1);
}

$threads = $payload['threads'] ?? [];
$comments = $payload['comments'] ?? [];
$attachments = $payload['attachments'] ?? [];

$insertRow = function (PDO $db, string $table, array $row): void {
    $cols = array_keys($row);
    $placeholders = array_map(fn ($c) => ':' . $c, $cols);
    $sql = sprintf(
        'INSERT INTO %s (%s) VALUES (%s)',
        $table,
        implode(', ', $cols),
        implode(', ', $placeholders)
    );
    $stmt = $db->prepare($sql);
    foreach ($row as $col => $val) {
        $stmt->bindValue(':' . $col, $val);
    }
    $stmt->execute();
};

// Legacy seed files predate the New/Backlog kanban reshape and may
// still carry 'open' or 'in_review' status values. Remap to 'backlog'
// on the way in so the CHECK constraint doesn't reject the import.
$legacyStatusRemap = ['open' => 'backlog', 'in_review' => 'backlog'];
$remapped = 0;
foreach ($threads as &$t) {
    $current = (string)($t['status'] ?? '');
    if (isset($legacyStatusRemap[$current])) {
        $t['status'] = $legacyStatusRemap[$current];
        $remapped++;
    }
}
unset($t);
if ($remapped > 0) {
    echo "Remapped $remapped legacy status value(s) to 'backlog' on import.\n";
}

$db->beginTransaction();
try {
    foreach ($threads as $t) {
        $insertRow($db, 'page_feedback_threads', $t);
    }
    foreach ($comments as $c) {
        $insertRow($db, 'page_feedback_comments', $c);
    }
    foreach ($attachments as $a) {
        $insertRow($db, 'page_feedback_attachments', $a);
    }
    $db->commit();
} catch (Throwable $e) {
    $db->rollBack();
    fwrite(STDERR, "Import failed: " . $e->getMessage() . "\n");
    exit(1);
}

printf(
    "Restored %d threads, %d comments, %d attachments from %s\n",
    count($threads),
    count($comments),
    count($attachments),
    $seedFile
);
