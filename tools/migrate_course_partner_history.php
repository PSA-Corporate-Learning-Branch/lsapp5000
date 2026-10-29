<?php

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();
require_once __DIR__ . '/../includes/config.php';

// Idempotent, additive migration. Does not reassign courses or invent past history.
if (!is_file(DATABASE_PATH)) {
    fwrite(STDERR, "Database not found: " . DATABASE_PATH . "\n");
    exit(1);
}
$schema = file_get_contents(__DIR__ . '/../database/schema.sql');
if ($schema === false || !preg_match('/-- BEGIN course partner assignment history\R(.*?)-- END course partner assignment history/s', $schema, $match)) {
    fwrite(STDERR, "Partner history definitions missing from schema.sql.\n");
    exit(1);
}
$db = new PDO('sqlite:' . DATABASE_PATH, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$db->exec('PRAGMA foreign_keys = ON');
$db->exec('PRAGMA busy_timeout = 5000');
try {
    $db->beginTransaction();
    $db->exec($match[1]);
    $db->commit();
    echo "Course partner assignment history installed. No course assignments changed.\n";
} catch (Throwable $e) {
    if ($db->inTransaction()) {
        $db->rollBack();
    }
    fwrite(STDERR, 'Migration failed: ' . $e->getMessage() . "\n");
    exit(1);
}
