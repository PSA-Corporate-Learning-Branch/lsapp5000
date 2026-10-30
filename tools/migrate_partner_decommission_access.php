<?php

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();
require_once __DIR__ . '/../includes/config.php';

// Install the lifecycle rules and retire existing inactive-partner memberships.
// The retirement is audited at the time it actually happens, never backdated.
if (!is_file(DATABASE_PATH)) {
    fwrite(STDERR, 'Database not found: ' . DATABASE_PATH . "\n");
    exit(1);
}
$schema = file_get_contents(__DIR__ . '/../database/schema.sql');
if ($schema === false || !preg_match('/-- BEGIN decommissioned partner access\R(.*?)-- END decommissioned partner access/s', $schema, $match)) {
    fwrite(STDERR, "Partner access definitions missing from schema.sql.\n");
    exit(1);
}
require_once __DIR__ . '/../includes/db_connection.php';

try {
    $db->beginTransaction();
    $db->exec($match[1]);
    $retired = $db->exec(
        "UPDATE partner_contacts SET retired_at = datetime('now', 'localtime')
          WHERE retired_at IS NULL AND partner_id IN (SELECT id FROM partners WHERE status = 'inactive')"
    );
    $db->commit();
    echo "Decommissioned partner access rules installed. Retired {$retired} active contact memberships.\n";
} catch (Throwable $e) {
    if ($db->inTransaction()) {
        $db->rollBack();
    }
    fwrite(STDERR, 'Migration failed: ' . $e->getMessage() . "\n");
    exit(1);
}
