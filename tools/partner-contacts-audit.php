<?php

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();

/**
 * Partner Contacts Audit Tool
 *
 * Resolves unlinked partner_contacts rows (person_id IS NULL) against the
 * PSA demographic API. Conservative mode only: writes canonical IDIR, name,
 * email, and title back to partner_contacts but does NOT touch person_id or
 * the people table.
 *
 * Resolution order per row:
 *   1. Email lookup (queryDemographicAPIByEmailWithFallback) if @gov.bc.ca
 *   2. Forward IDIR lookup (queryDemographicAPI) if idir ≠ 'unknown'
 *   3. Flag for manual triage
 *
 * Usage:
 *   php tools/partner-contacts-audit.php                  # Dry run (default)
 *   php tools/partner-contacts-audit.php --apply          # Write changes
 *   php tools/partner-contacts-audit.php --delay=2        # Override delay (seconds)
 *   php tools/partner-contacts-audit.php --apply --delay=1
 */

// ----- Configuration defaults -----
$delaySeconds = 1.5;

// ----- Parse CLI arguments -----
$options = getopt('', ['delay:', 'apply']);
if (isset($options['delay'])) {
    $delaySeconds = max(0.5, (float)$options['delay']);
}
$dryRun = !isset($options['apply']);

// ----- Bootstrap -----
require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/db_connection.php';
require_once __DIR__ . '/../includes/demographic_client.php';

$timestamp = date('Y-m-d H:i:s');
echo "=== Partner Contacts Audit - $timestamp ===\n";
echo "Delay: {$delaySeconds}s";
echo $dryRun ? " | DRY RUN (pass --apply to write changes)\n" : " | APPLYING CHANGES\n";

// Check API is configured
$apiUrl = getAppSetting('demographic_api_url');
$apiToken = getAppSetting('demographic_api_token_encrypted');
if (!$apiUrl || !$apiToken) {
    echo "ERROR: Demographic API not configured. Set URL and token in Settings.\n";
    exit(1);
}

// ----- Select unresolved contacts -----
// ----- Helper functions -----

function queryDemographicAPIByName(string $firstName, string $lastName): array
{
    $apiUrl = getAppSetting('demographic_api_url');
    $apiToken = getAppSetting('demographic_api_token_encrypted');

    $url = rtrim($apiUrl, '/') . '?' . http_build_query([
        '$filter' => "last_name eq '$lastName' and first_name eq '$firstName'"
    ]);

    $ch = curl_init();
    curl_setopt_array($ch, [
        CURLOPT_URL => $url,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 15,
        CURLOPT_HTTPHEADER => [
            'x-cdata-authtoken: ' . $apiToken,
            'Accept: application/json',
        ],
    ]);

    $response = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);

    if (curl_errno($ch) || $httpCode !== 200) {
        curl_close($ch);
        return [];
    }
    curl_close($ch);

    $data = json_decode($response, true);
    if (!is_array($data)) {
        return [];
    }

    if (isset($data['value']) && is_array($data['value'])) {
        return $data['value'];
    }

    return $data;
}

// ----- Select unresolved contacts -----
$stmt = $db->query("
    SELECT pc.id, pc.partner_id, pc.idir, pc.email, pc.name, pc.title, pc.role,
           p.name AS partner_name
    FROM partner_contacts pc
    LEFT JOIN partners p ON p.id = pc.partner_id
    WHERE pc.person_id IS NULL
      AND (pc.idir IS NULL OR pc.idir = '' OR lower(pc.idir) = 'unknown')
    ORDER BY pc.id
");
$contacts = $stmt->fetchAll(PDO::FETCH_ASSOC);

if (empty($contacts)) {
    echo "No unresolved partner contacts found (all rows have person_id).\n";
    exit(0);
}

echo "Found " . count($contacts) . " unresolved partner contacts.\n\n";

// ----- Prepare update statement -----
$updateContact = $db->prepare("
    UPDATE partner_contacts
    SET idir = :idir, name = :name, email = :email, title = :title
    WHERE id = :id
");

// ----- Counters -----
$stats = [
    'total' => count($contacts),
    'resolved_by_email' => 0,
    'resolved_by_idir' => 0,
    'resolved_by_name' => 0,
    'ambiguous' => 0,
    'unresolved' => 0,
    'resolved_ids' => [],
    'already_canonical' => 0,
    'api_errors' => 0,
];

// ----- Process all contacts -----
foreach ($contacts as $i => $contact) {
    $id = $contact['id'];
    $rawIdir = $contact['idir'];
    $rawEmail = strtolower(trim($contact['email'] ?? ''));
    $partnerName = $contact['partner_name'] ?? '(unknown partner)';

    echo sprintf(
        "  [%d/%d] #%d %s — %s (%s)... ",
        $i + 1,
        count($contacts),
        $id,
        $contact['name'] ?? '(no name)',
        $partnerName,
        $rawIdir
    );

    $record = null;
    $resolvedVia = null;

    // Strategy 1: Email lookup if we have a real @gov.bc.ca address
    $isUsableEmail = $rawEmail && str_ends_with($rawEmail, '@gov.bc.ca') && $rawEmail !== 'unknown@gov.bc.ca';
    if ($isUsableEmail) {
        $record = queryDemographicAPIByEmailWithFallback($rawEmail, $db);
        if ($record !== null) {
            $resolvedVia = 'email';
        }
    }

    // Strategy 2: Forward IDIR lookup if idir is not 'unknown' and email didn't resolve
    if ($record === null && $rawIdir && strtolower($rawIdir) !== 'unknown') {
        $record = queryDemographicAPI($rawIdir);
        if ($record !== null) {
            $resolvedVia = 'idir';
        }
    }

    // Strategy 3: Query API by first/last name — use if exactly one match, punt if multiple
    if ($record === null) {
        $contactName = trim($contact['name'] ?? '');
        $nameParts = preg_split('/\s+/', $contactName);
        if ($contactName && strtolower($contactName) !== 'unknown' && count($nameParts) >= 2) {
            $firstName = $nameParts[0];
            $lastName = end($nameParts);
            $matches = queryDemographicAPIByName($firstName, $lastName);

            if (count($matches) === 1) {
                $record = $matches[0];
                $resolvedVia = 'name';
            } elseif (count($matches) > 1) {
                echo "AMBIGUOUS — " . count($matches) . " API results for \"$firstName $lastName\"\n";
                $stats['ambiguous']++;
                if ($i < count($contacts) - 1) {
                    usleep((int)($delaySeconds * 1_000_000));
                }
                continue;
            }
        }
    }

    // ----- Handle result -----
    if ($record === null) {
        echo "UNRESOLVED";
        if ($isUsableEmail) {
            echo " (has email, API returned nothing)";
            $stats['api_errors']++;
        } else {
            echo " (no usable email or IDIR)";
        }
        echo "\n";
        $stats['unresolved']++;

        if ($i < count($contacts) - 1 && $isUsableEmail) {
            usleep((int)($delaySeconds * 1_000_000));
        }
        continue;
    }

    // Extract canonical fields from API
    $apiIdir = $record['IDIR'] ?? $rawIdir;
    $apiName = extractDisplayName($record);
    $apiEmail = extractEmail($record);
    $apiTitle = $record['position_title'] ?? '';

    // Detect changes
    $changes = [];
    if ($apiIdir && strtolower($apiIdir) !== strtolower($rawIdir)) {
        $changes['idir'] = ['old' => $rawIdir, 'new' => $apiIdir];
    }
    if ($apiName && $apiName !== ($contact['name'] ?? '')) {
        $changes['name'] = ['old' => $contact['name'], 'new' => $apiName];
    }
    if ($apiEmail && strtolower($apiEmail) !== $rawEmail) {
        $changes['email'] = ['old' => $contact['email'], 'new' => $apiEmail];
    }
    if ($apiTitle && $apiTitle !== ($contact['title'] ?? '')) {
        $changes['title'] = ['old' => $contact['title'], 'new' => $apiTitle];
    }

    if (!empty($changes)) {
        if (!$dryRun) {
            $updateContact->execute([
                ':id' => $id,
                ':idir' => $apiIdir ?: $rawIdir,
                ':name' => $apiName ?: $contact['name'],
                ':email' => $apiEmail ?: $contact['email'],
                ':title' => $apiTitle ?: $contact['title'],
            ]);
        }

        $changedFields = implode(', ', array_keys($changes));
        echo "RESOLVED via $resolvedVia ($changedFields)\n";
        foreach ($changes as $field => $vals) {
            echo "           $field: \"{$vals['old']}\" → \"{$vals['new']}\"\n";
        }
    } else {
        echo "RESOLVED via $resolvedVia (already canonical)\n";
        $stats['already_canonical']++;
    }

    $stats['resolved_ids'][] = $id;
    if ($resolvedVia === 'email') {
        $stats['resolved_by_email']++;
    } elseif ($resolvedVia === 'name') {
        $stats['resolved_by_name']++;
    } else {
        $stats['resolved_by_idir']++;
    }

    // Polite delay between API calls (skip after last one)
    if ($i < count($contacts) - 1) {
        usleep((int)($delaySeconds * 1_000_000));
    }
}

// ----- Summary -----
echo "\n=== Summary ===\n";
echo "  Total:              {$stats['total']}\n";
echo "  Resolved by email:  {$stats['resolved_by_email']}\n";
echo "  Resolved by IDIR:   {$stats['resolved_by_idir']}\n";
echo "  Resolved by name:   {$stats['resolved_by_name']}\n";
echo "  Ambiguous (name):   {$stats['ambiguous']}\n";
echo "  Already canonical:  {$stats['already_canonical']} (of resolved)\n";
echo "  Unresolved:         {$stats['unresolved']}\n";
echo "  API no-results:     {$stats['api_errors']}\n";
if ($dryRun) {
    echo "  (DRY RUN — no changes written. Pass --apply to write.)\n";
}

// List unresolved rows for manual triage
if ($stats['unresolved'] > 0) {
    echo "\n=== Rows Needing Manual Triage ===\n";
    foreach ($contacts as $contact) {
        if (in_array($contact['id'], $stats['resolved_ids'])) {
            continue;
        }
        echo sprintf(
            "  #%d %s — %s | email: %s | idir: %s\n",
            $contact['id'],
            $contact['name'] ?? '(no name)',
            $contact['partner_name'] ?? '(unknown partner)',
            $contact['email'] ?: '(none)',
            $contact['idir']
        );
    }
}
