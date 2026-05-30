<?php

/**
 * Diagnostic: dump the latest course→repo conversion job, the course's current
 * repository_url, the requestor's person record, and recent email_queue rows.
 *
 * Run:  php tools/conversion_status.php
 *
 * Avoids the PowerShell `-r` quote-mangling problem by living in a file.
 */

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();

ini_set('display_errors', '1');
error_reporting(E_ALL);

require_once __DIR__ . '/../includes/config.php';

try {
    echo "DBPATH = " . DATABASE_PATH . "\n";
    $db = new PDO('sqlite:' . DATABASE_PATH);
    $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);

    $job = $db->query("SELECT * FROM course_repo_conversion_jobs ORDER BY id DESC LIMIT 1")->fetch();
    if (!$job) {
        echo "No conversion jobs found.\n";
        exit(0);
    }

    echo "\n== LATEST JOB ==\n";
    foreach (['id', 'course_id', 'repo_name', 'status', 'requested_by', 'created_at', 'started_at', 'finished_at', 'repo_url', 'message'] as $k) {
        echo str_pad($k, 14) . ": " . ($job[$k] ?? '') . "\n";
    }

    $cu = $db->prepare("SELECT repository_url FROM courses WHERE course_id = ?");
    $cu->execute([$job['course_id']]);
    $repoUrl = $cu->fetchColumn();
    echo "\n== COURSE ==\n";
    echo "repository_url: [" . ($repoUrl === false ? '<no row>' : $repoUrl) . "]\n";

    echo "\n== REQUESTOR ==\n";
    $idir = (string)($job['requested_by'] ?? '');
    if ($idir === '') {
        echo "Job has no requested_by — no email would be sent.\n";
    } else {
        $p = $db->prepare("SELECT idir, name, email, status FROM people WHERE idir = ?");
        $p->execute([$idir]);
        $person = $p->fetch();
        echo $person ? json_encode($person, JSON_UNESCAPED_SLASHES) . "\n" : "No people row matches idir '{$idir}'.\n";
    }

    echo "\n== RECENT email_queue ==\n";
    $rows = $db->query("SELECT id, recipient_email, status, attempts, substr(subject,1,50) AS subject, created_at FROM email_queue ORDER BY id DESC LIMIT 5")->fetchAll();
    if (!$rows) {
        echo "(email_queue is empty)\n";
    } else {
        foreach ($rows as $e) {
            echo json_encode($e, JSON_UNESCAPED_SLASHES) . "\n";
        }
    }
} catch (\Throwable $e) {
    echo "ERROR: " . $e->getMessage() . "\n";
    echo $e->getTraceAsString() . "\n";
}
