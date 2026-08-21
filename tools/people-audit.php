<?php

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();


/**
 * People Audit Tool
 *
 * Audits people records against the PSA demographic API to keep profiles
 * current and flag records that no longer match or are missing from the API.
 *
 * Designed to be run on a schedule (e.g., daily cron). Each run processes a
 * small batch with delays between requests to be respectful of the API.
 *
 * Usage:
 *   php tools/people-audit.php                     # Audit next batch
 *   php tools/people-audit.php --batch=5           # Override batch size
 *   php tools/people-audit.php --delay=2           # Override delay (seconds)
 *   php tools/people-audit.php --stale-days=14     # Override re-audit interval
 *   php tools/people-audit.php --dry-run           # Preview without writing changes
 *
 * Cron example (daily at 6am, 10 people per run):
 *   0 6 * * * cd /path/to/lsapp5000 && php tools/people-audit.php >> storage/sync/logs/people-audit.log 2>&1
 *
 * At 10 people/day with ~1 second delay each, a team of 300 people would
 * be fully audited every 30 days with minimal API impact (~10 requests/day).
 */

// ----- Configuration defaults -----
$batchSize = 10;       // People to audit per run
$delaySeconds = 1.5;   // Seconds to sleep between API calls
$staleDays = 30;       // Re-audit people not checked in this many days

// ----- Parse CLI arguments -----
$options = getopt('', ['batch:', 'delay:', 'stale-days:', 'dry-run']);
if (isset($options['batch'])) {
    $batchSize = max(1, min(50, (int)$options['batch']));
}
if (isset($options['delay'])) {
    $delaySeconds = max(0.5, (float)$options['delay']);
}
if (isset($options['stale-days'])) {
    $staleDays = max(1, (int)$options['stale-days']);
}
$dryRun = isset($options['dry-run']);

// ----- Bootstrap -----
require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/db_connection.php';
require_once __DIR__ . '/../includes/demographic_client.php';
require_once __DIR__ . '/../includes/github_client.php';

$timestamp = date('Y-m-d H:i:s');
echo "=== People Audit - $timestamp ===\n";
echo "Batch: $batchSize | Delay: {$delaySeconds}s | Stale: {$staleDays} days";
echo $dryRun ? " | DRY RUN\n" : "\n";

// Check API is configured
$apiUrl = getAppSetting('demographic_api_url');
$apiToken = getAppSetting('demographic_api_token_encrypted');
if (!$apiUrl || !$apiToken) {
    echo "ERROR: Demographic API not configured. Set URL and token in Settings.\n";
    exit(1);
}

// ----- Select batch -----
// Priority: never-audited first (NULL), then oldest audited
$cutoff = date('Y-m-d H:i:s', strtotime("-{$staleDays} days"));
$stmt = $db->prepare("
    SELECT idir, name, first_name, last_name, email, title, phone, status, role, level1_program, level2_division, level3_branch, jobcode_desc, guid, last_audited_at, audit_flag, account_type
    FROM people
    WHERE status IN ('Active', 'On Hold') AND contractor_org IS NULL AND is_external = 0 AND (last_audited_at IS NULL OR last_audited_at < :cutoff)
    ORDER BY
        CASE WHEN last_audited_at IS NULL THEN 0 ELSE 1 END,
        last_audited_at ASC
    LIMIT :limit
");
$stmt->bindValue(':cutoff', $cutoff, PDO::PARAM_STR);
$stmt->bindValue(':limit', $batchSize, PDO::PARAM_INT);
$stmt->execute();
$people = $stmt->fetchAll(PDO::FETCH_ASSOC);

if (empty($people)) {
    echo "No people due for audit. All records audited within the last $staleDays days.\n";
    exit(0);
}

echo "Found " . count($people) . " people to audit.\n\n";

// ----- Prepare update statements -----
$updateFields = $db->prepare("
    UPDATE people
    SET name = :name, first_name = :first_name, last_name = :last_name,
        email = :email, title = :title, status = :status,
        level1_program = :l1_program, level2_division = :l2_division,
        level3_branch = :branch, jobcode_desc = :jobcode, guid = COALESCE(:guid, guid),
        role = COALESCE(:role, role),
        last_audited_at = datetime('now', 'localtime'), audit_flag = :flag
    WHERE idir = :idir
");

$updateAuditOnly = $db->prepare("
    UPDATE people
    SET last_audited_at = datetime('now', 'localtime'), audit_flag = :flag
    WHERE idir = :idir
");

// ----- Counters -----
$stats = [
    'audited' => 0,
    'updated' => 0,
    'flagged' => 0,
    'unchanged' => 0,
    'api_errors' => 0,
];

// ----- Process batch -----
foreach ($people as $i => $person) {
    $idir = $person['idir'];
    echo sprintf("  [%d/%d] %s (%s)... ", $i + 1, count($people), $person['name'] ?? 'Unknown', $idir);

    // Query the API
    $record = queryDemographicAPI($idir);

    if ($record === null) {
        // API returned nothing — could be a network error or person not found
        // Don't immediately flag on a single failure; only flag if they were
        // previously clean (gives transient errors a pass)
        $flag = $person['audit_flag'] === null ? 'not_found' : $person['audit_flag'];

        if (!$dryRun) {
            $updateAuditOnly->execute([':idir' => $idir, ':flag' => $flag]);
        }

        echo "NOT FOUND";
        if ($flag === 'not_found' && $person['audit_flag'] === null) {
            echo " (newly flagged)";
            $stats['flagged']++;
        }
        echo "\n";
        $stats['api_errors']++;
        $stats['audited']++;

        if ($i < count($people) - 1) {
            usleep((int)($delaySeconds * 1_000_000));
        }
        continue;
    }

    // Extract comparable fields from API
    $apiName = extractDisplayName($record);
    $apiFirstName = extractFirstName($record);
    $apiLastName = extractLastName($record);
    $apiEmail = extractEmail($record);
    $apiTitle = $record['position_title'] ?? '';
    $apiL1Program = $record['level1_program'] ?? '';
    $apiL2Division = $record['level2_division'] ?? '';
    $apiBranch = $record['level3_branch'] ?? '';
    $apiJobcode = $record['jobcode_desc'] ?? '';
    $apiGuid = $record['GUID'] ?? '';

    // Resolve team assignment from branch. Partner administrators are audited so
    // their name, email, and title stay current from the directory — they are
    // real BC Gov employees — but they are not CLB staff, so branch-to-team
    // resolution must not file them into a Corporate Learning team (#453).
    $isPartnerAccount = ($person['account_type'] ?? 'staff') === 'partner';
    $resolvedRole = ($apiBranch && !$isPartnerAccount)
        ? resolveTeamFromBranch($apiBranch, $person['role'] ?? null)
        : null;
    $emplStatus = resolveEmplStatus($record['EMPL_STATUS'] ?? 'A');

    // Compare and detect changes
    $changes = [];
    if ($apiName && $apiName !== ($person['name'] ?? '')) {
        $changes['name'] = ['old' => $person['name'], 'new' => $apiName];
    }
    if ($apiFirstName && $apiFirstName !== ($person['first_name'] ?? '')) {
        $changes['first_name'] = ['old' => $person['first_name'], 'new' => $apiFirstName];
    }
    if ($apiLastName && $apiLastName !== ($person['last_name'] ?? '')) {
        $changes['last_name'] = ['old' => $person['last_name'], 'new' => $apiLastName];
    }
    if ($apiEmail && $apiEmail !== ($person['email'] ?? '')) {
        $changes['email'] = ['old' => $person['email'], 'new' => $apiEmail];
    }
    if ($apiTitle && $apiTitle !== ($person['title'] ?? '')) {
        $changes['title'] = ['old' => $person['title'], 'new' => $apiTitle];
    }
    if ($apiL1Program && $apiL1Program !== ($person['level1_program'] ?? '')) {
        $changes['level1_program'] = ['old' => $person['level1_program'], 'new' => $apiL1Program];
    }
    if ($apiL2Division && $apiL2Division !== ($person['level2_division'] ?? '')) {
        $changes['level2_division'] = ['old' => $person['level2_division'], 'new' => $apiL2Division];
    }
    if ($apiBranch && $apiBranch !== ($person['level3_branch'] ?? '')) {
        $changes['level3_branch'] = ['old' => $person['level3_branch'], 'new' => $apiBranch];
    }
    if ($apiJobcode && $apiJobcode !== ($person['jobcode_desc'] ?? '')) {
        $changes['jobcode_desc'] = ['old' => $person['jobcode_desc'], 'new' => $apiJobcode];
    }
    if ($apiGuid && $apiGuid !== ($person['guid'] ?? '')) {
        $changes['guid'] = ['old' => $person['guid'], 'new' => $apiGuid];
    }
    if ($resolvedRole && $resolvedRole !== ($person['role'] ?? '')) {
        $changes['role'] = ['old' => $person['role'], 'new' => $resolvedRole];
    }
    if ($emplStatus['status'] !== ($person['status'] ?? 'Active')) {
        $changes['status'] = ['old' => $person['status'], 'new' => $emplStatus['status']];
    }

    // Use EMPL_STATUS-derived flag (null if clean, or e.g. "empl_status_T")
    $flag = $emplStatus['flag'];

    if (!empty($changes) || $flag !== null) {
        if (!$dryRun) {
            $updateFields->execute([
                ':idir' => $idir,
                ':name' => $apiName ?: $person['name'],
                ':first_name' => $apiFirstName ?: $person['first_name'],
                ':last_name' => $apiLastName ?: $person['last_name'],
                ':email' => $apiEmail ?: $person['email'],
                ':title' => $apiTitle ?: $person['title'],
                ':status' => $emplStatus['status'],
                ':l1_program' => $apiL1Program ?: $person['level1_program'],
                ':l2_division' => $apiL2Division ?: $person['level2_division'],
                ':branch' => $apiBranch ?: $person['level3_branch'],
                ':jobcode' => $apiJobcode ?: $person['jobcode_desc'],
                ':guid' => $apiGuid ?: null,
                ':role' => $resolvedRole,
                ':flag' => $flag,
            ]);
        }

        $changedFields = implode(', ', array_keys($changes));
        echo "UPDATED ($changedFields)\n";
        foreach ($changes as $field => $vals) {
            echo "           $field: \"{$vals['old']}\" → \"{$vals['new']}\"\n";
        }
        $stats['updated']++;
    } else {
        if (!$dryRun) {
            $updateAuditOnly->execute([':idir' => $idir, ':flag' => $flag]);
        }
        echo "OK (no changes)\n";
        $stats['unchanged']++;
    }

    $stats['audited']++;

    // Sync GitHub stats if person has a handle
    if (!empty($person['github_handle']) && !$dryRun) {
        $ghResult = syncGitHubUserStats($db, $idir, $person['github_handle']);
        if ($ghResult) {
            echo "           GitHub: {$ghResult['commits']} commits, {$ghResult['pull_requests']} PRs, {$ghResult['issues']} issues\n";
        }
    }

    // Polite delay between requests (skip after last one)
    if ($i < count($people) - 1) {
        usleep((int)($delaySeconds * 1_000_000));
    }
}

// ----- Summary -----
echo "\n=== Summary ===\n";
echo "  Audited:    {$stats['audited']}\n";
echo "  Updated:    {$stats['updated']}\n";
echo "  Unchanged:  {$stats['unchanged']}\n";
echo "  Flagged:    {$stats['flagged']}\n";
echo "  API errors: {$stats['api_errors']}\n";
if ($dryRun) {
    echo "  (DRY RUN — no changes written)\n";
}

// Report overall audit coverage
$totalPeople = $db->query("SELECT COUNT(*) FROM people")->fetchColumn();
$auditedPeople = $db->query("SELECT COUNT(*) FROM people WHERE last_audited_at IS NOT NULL")->fetchColumn();
$flaggedPeople = $db->query("SELECT COUNT(*) FROM people WHERE audit_flag IS NOT NULL")->fetchColumn();
echo "\n  Coverage: $auditedPeople / $totalPeople people audited";
if ($flaggedPeople > 0) {
    echo " ($flaggedPeople flagged)";
}
echo "\n";

// Report inactive access (6+ months since last app access)
$inactiveAccess = $db->query("
    SELECT COUNT(*) FROM people
    WHERE status = 'Active'
    AND (last_accessed_at IS NULL OR last_accessed_at < datetime('now', '-6 months'))
")->fetchColumn();
$neverAccessed = $db->query("
    SELECT COUNT(*) FROM people
    WHERE status = 'Active' AND last_accessed_at IS NULL
")->fetchColumn();
if ($inactiveAccess > 0) {
    echo "\n=== Access Activity ===\n";
    echo "  Inactive (6+ months): $inactiveAccess";
    if ($neverAccessed > 0) {
        echo " ($neverAccessed never accessed)";
    }
    echo "\n";

    if (!$dryRun) {
        // List the inactive users for review
        $inactiveStmt = $db->query("
            SELECT idir, name, last_accessed_at FROM people
            WHERE status = 'Active'
            AND (last_accessed_at IS NULL OR last_accessed_at < datetime('now', '-6 months'))
            ORDER BY last_accessed_at ASC NULLS FIRST
            LIMIT 20
        ");
        foreach ($inactiveStmt as $inactive) {
            $lastAccess = $inactive['last_accessed_at'] ? date('M j, Y', strtotime($inactive['last_accessed_at'])) : 'never';
            echo "    {$inactive['idir']} ({$inactive['name']}) — last access: $lastAccess\n";
        }
        if ($inactiveAccess > 20) {
            echo "    ... and " . ($inactiveAccess - 20) . " more\n";
        }
    }
}
