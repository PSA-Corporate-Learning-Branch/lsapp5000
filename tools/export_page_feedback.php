<?php

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();

/**
 * Export page feedback threads + comments to a JSON seed file.
 * Run this before wiping the database to preserve manually-entered feedback.
 *
 * Usage:  php tools/export_page_feedback.php
 */

require_once __DIR__ . '/../includes/config.php';

$dbFile = DATABASE_PATH;
if (!file_exists($dbFile)) {
    fwrite(STDERR, "Database not found at $dbFile\n");
    exit(1);
}

$db = new PDO("sqlite:$dbFile");
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

$threads = $db->query('SELECT * FROM page_feedback_threads ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
$comments = $db->query('SELECT * FROM page_feedback_comments ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
$attachments = $db->query('SELECT * FROM page_feedback_attachments ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);

$payload = [
    'exported_at' => date('c'),
    'threads' => $threads,
    'comments' => $comments,
    'attachments' => $attachments,
];

$outFile = __DIR__ . '/../import-data/page_feedback_seed.json';
$outDir = dirname($outFile);
if (!is_dir($outDir) && !mkdir($outDir, 0775, true) && !is_dir($outDir)) {
    fwrite(STDERR, "Failed to create output directory: $outDir\n");
    exit(1);
}

$bytes = file_put_contents($outFile, json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
if ($bytes === false) {
    fwrite(STDERR, "Failed to write $outFile\n");
    exit(1);
}

printf(
    "Exported %d threads, %d comments, %d attachments to %s\n",
    count($threads),
    count($comments),
    count($attachments),
    $outFile
);
