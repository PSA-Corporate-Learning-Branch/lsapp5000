<?php

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();

/**
 * Migration: reset all course effective_date values to yesterday.
 *
 * Historically effective_date was free-text and meaningless — a bulk legacy
 * default of '2016-04-01' on ~550 rows, plus junk like "asap", "Yesterday! :)",
 * and "September 25, 2020" that cannot be parsed as a real date. We are giving
 * the field meaning (it now gates activation and HUB publishing), so reset every
 * existing course to a clean ISO date in the past (yesterday). That keeps all
 * current courses "effective" — no behavior change for them — while new/edited
 * courses can carry a real future effective date.
 *
 * Run once:  php tools/migrate_reset_effective_dates.php
 */

require_once __DIR__ . '/../includes/db_connection.php';

$yesterday = date('Y-m-d', strtotime('-1 day'));

$stmt = $db->prepare("UPDATE courses SET effective_date = :d");
$stmt->execute([':d' => $yesterday]);

echo "Reset effective_date to {$yesterday} on {$stmt->rowCount()} course(s).\n";
