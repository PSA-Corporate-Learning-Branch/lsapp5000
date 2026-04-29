<?php

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();

require_once __DIR__ . '/../includes/config.php';

/**
 * One-time migration: introduces the partner_aliases table and seeds it from
 * the previously-hardcoded mapPartnerCode() / $partnerMapping arrays in the
 * sync stages. Idempotent — safe to re-run.
 *
 * Aliases that reference a partner whose canonical name is not present in
 * the partners table are skipped and reported, not failed; rerun after the
 * partner is added if you need that alias resolved.
 */

$dbPath = DATABASE_PATH;
if (!file_exists($dbPath)) {
    fwrite(STDERR, "Database not found at: $dbPath\n");
    exit(1);
}

$db = new PDO("sqlite:$dbPath");
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

$db->exec("
    CREATE TABLE IF NOT EXISTS partner_aliases (
        alias TEXT PRIMARY KEY,
        partner_id INTEGER NOT NULL,
        source TEXT,
        notes TEXT,
        created_at TEXT DEFAULT (datetime('now', 'localtime')),
        FOREIGN KEY (partner_id) REFERENCES partners(id)
    )
");
$db->exec("CREATE INDEX IF NOT EXISTS idx_partner_aliases_partner ON partner_aliases(partner_id)");

// Consolidated map: alias → canonical partner name. Resolved against the
// partners table at runtime. Both ELM short codes and historical
// full-name entries are kept here so any value Stage 1 has ever seen will
// resolve.
$aliasToName = [
    // ELM keyword (Keyword Type ID 1039) short codes
    'EMCR'                            => 'Emergency Management and Climate Readiness',
    'PSA'                             => 'PSA Corporate Learning Branch',
    'CLB'                             => 'PSA Corporate Learning Branch',
    'WHS'                             => 'Workplace Health and Safety',
    'WHSB'                            => 'Workplace Health and Safety',
    'HOIL'                            => 'House of Indigenous Learning',
    'HoIL'                            => 'House of Indigenous Learning',
    'BIG'                             => 'Behavioural Insights',
    'CIRMO'                           => 'Corporate Information and Records Management Office',
    'OCG'                             => 'Office of the Compt General',
    'LR'                              => 'Labour Relations',
    'SBC'                             => 'Service BC - Web Services Branch',
    'DWCS'                            => 'Digital Workplace and Collaboration Services Branch',

    // Historical full-name aliases (kept for Stage 1 inputs that already
    // arrive in canonical form or in slight variants)
    'Priorities & Innovation'         => 'Leadership, Engagement and Priority Initiatives',
    'Procurement Strategy Gov'        => 'Procurement Strategy and Governance Branch',
    'Service BC Web Services Branch'  => 'Service BC - Web Services Branch',
];

$nameToId = [];
$stmt = $db->query("SELECT id, name FROM partners WHERE name IS NOT NULL");
while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
    $nameToId[$row['name']] = (int)$row['id'];
}

$insertStmt = $db->prepare("
    INSERT OR IGNORE INTO partner_aliases (alias, partner_id, source)
    VALUES (:alias, :partner_id, :source)
");

$inserted = 0;
$skipped  = [];

foreach ($aliasToName as $alias => $canonicalName) {
    if (!isset($nameToId[$canonicalName])) {
        $skipped[] = "$alias -> '$canonicalName' (partner not in DB)";
        continue;
    }
    $insertStmt->execute([
        ':alias'      => $alias,
        ':partner_id' => $nameToId[$canonicalName],
        ':source'     => 'migrate_add_partner_aliases',
    ]);
    if ($insertStmt->rowCount() > 0) {
        $inserted++;
    }
}

$existing = (int)$db->query("SELECT COUNT(*) FROM partner_aliases")->fetchColumn();

echo "partner_aliases migration complete.\n";
echo "  Inserted this run: $inserted\n";
echo "  Total rows now:    $existing\n";

if (!empty($skipped)) {
    echo "  Skipped (partner not in DB; rerun after seeding):\n";
    foreach ($skipped as $s) {
        echo "    - $s\n";
    }
}
