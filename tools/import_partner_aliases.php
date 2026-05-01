<?php

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();

/**
 * Restore partner_aliases from the JSON seed file.
 * Additive (INSERT OR IGNORE on alias PK) — safe to re-run; never overwrites.
 * Re-resolves partner_id by partner_name if the recorded ID no longer matches.
 *
 * Usage:  php tools/import_partner_aliases.php
 */

require_once __DIR__ . '/../includes/config.php';

$seedFile = __DIR__ . '/../import-data/partner_aliases_seed.json';
if (!file_exists($seedFile)) {
    echo "No partner aliases seed file at $seedFile — skipping.\n";
    exit(0);
}

$dbFile = DATABASE_PATH;
if (!file_exists($dbFile)) {
    fwrite(STDERR, "Database not found at $dbFile\n");
    exit(1);
}

$db = new PDO("sqlite:$dbFile");
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

$payload = json_decode(file_get_contents($seedFile), true);
if (!is_array($payload) || !isset($payload['aliases'])) {
    fwrite(STDERR, "Seed file is not valid: $seedFile\n");
    exit(1);
}

$nameToId = [];
$stmt = $db->query("SELECT id, name FROM partners WHERE name IS NOT NULL");
while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
    $nameToId[$row['name']] = (int)$row['id'];
}

$idExists = function (int $id) use ($db): bool {
    static $cache = [];
    if (!isset($cache[$id])) {
        $stmt = $db->prepare("SELECT 1 FROM partners WHERE id = :id");
        $stmt->execute([':id' => $id]);
        $cache[$id] = (bool)$stmt->fetchColumn();
    }
    return $cache[$id];
};

$insert = $db->prepare("
    INSERT OR IGNORE INTO partner_aliases (alias, partner_id, source, notes, created_at)
    VALUES (:alias, :partner_id, :source, :notes, COALESCE(:created_at, datetime('now', 'localtime')))
");

$inserted = 0;
$skipped = [];

foreach ($payload['aliases'] as $row) {
    $alias = $row['alias'] ?? null;
    $partnerId = isset($row['partner_id']) ? (int)$row['partner_id'] : null;
    $partnerName = $row['partner_name'] ?? null;

    if ($alias === null) {
        continue;
    }

    if ($partnerId === null || !$idExists($partnerId)) {
        if ($partnerName !== null && isset($nameToId[$partnerName])) {
            $partnerId = $nameToId[$partnerName];
        } else {
            $skipped[] = "$alias -> partner_id=$partnerId, name='" . ($partnerName ?? '') . "' (not resolvable)";
            continue;
        }
    }

    $insert->execute([
        ':alias' => $alias,
        ':partner_id' => $partnerId,
        ':source' => $row['source'] ?? 'import_partner_aliases',
        ':notes' => $row['notes'] ?? null,
        ':created_at' => $row['created_at'] ?? null,
    ]);
    if ($insert->rowCount() > 0) {
        $inserted++;
    }
}

$total = (int)$db->query("SELECT COUNT(*) FROM partner_aliases")->fetchColumn();
echo "partner_aliases seed import complete.\n";
echo "  Inserted this run: $inserted\n";
echo "  Total rows now:    $total\n";
if (!empty($skipped)) {
    echo "  Skipped (partner not resolvable):\n";
    foreach ($skipped as $s) {
        echo "    - $s\n";
    }
}
