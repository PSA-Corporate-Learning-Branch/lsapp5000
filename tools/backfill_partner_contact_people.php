<?php

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();

/**
 * Backfill: give every active partner contact a real `people` row and link it.
 *
 * Issue #453 phase 3 (first increment). partner_contacts has always carried its
 * own copy of a person's identity, but LearningHUB authorization has only ever
 * worked through partner_contacts.person_id — hubGetUserPartners() and
 * hubCanManagePartner() INNER JOIN people on it. A contact row whose person_id
 * is NULL therefore grants nothing at all, which is why approving a partner
 * admin appears to succeed and then denies them access.
 *
 * Both writers of that column resolve it with
 *   person_id = (SELECT id FROM people WHERE idir = ? COLLATE NOCASE)
 * — a scalar subquery that yields NULL when the person is not in `people`, and
 * partner admins are by definition not CLB staff. This tool closes the gap for
 * the rows already stranded; making the approval path atomic is phase 4.
 *
 * Safety rules, in order of importance:
 *  1. An EXISTING people row is never modified. Some contacts are CLB staff who
 *     already hold accounts — one of them is a super user, and a contact for
 *     three partners. Those rows are linked, never rewritten and never demoted
 *     to account_type='partner'.
 *  2. Placeholder rows are skipped, not migrated. Legacy imports left contacts
 *     whose entire identity was 'unknown' (#69); those are reported for human
 *     review rather than turned into people.
 *  3. The demographic API enriches identity; it does not decide whether a real
 *     partner contact may exist. An IDIR the API cannot resolve is created from
 *     the stored contact identity with audit_flag='not_found'.
 *  4. A real contact without an IDIR is linked by email to an existing person or
 *     receives an external person shell. They remain display-only because an
 *     external shell cannot match an authenticated REMOTE_USER.
 *
 * Dry run by default — it only writes with --apply.
 *
 *   php tools/backfill_partner_contact_people.php            # report only
 *   php tools/backfill_partner_contact_people.php --apply    # write
 *   php tools/backfill_partner_contact_people.php --apply --limit=5
 */

require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/db_connection.php';
require_once __DIR__ . '/../includes/demographic_client.php';
require_once __DIR__ . '/../includes/partner_service.php';

$apply = in_array('--apply', $argv, true);
$limit = 0;
$delaySeconds = 1.0;
foreach ($argv as $arg) {
    if (str_starts_with($arg, '--limit=')) {
        $limit = max(0, (int)substr($arg, strlen('--limit=')));
    }
    if (str_starts_with($arg, '--delay=')) {
        $delaySeconds = max(0.0, (float)substr($arg, strlen('--delay=')));
    }
}

if (!$apply) {
    echo "DRY RUN — nothing will be written. Re-run with --apply to commit.\n\n";
}

$sql = "
    SELECT pc.id, pc.partner_id, pc.idir, pc.name, pc.email, pc.title, pc.role,
           p.name AS partner_name
    FROM partner_contacts pc
    LEFT JOIN partners p ON p.id = pc.partner_id
    WHERE pc.person_id IS NULL AND pc.retired_at IS NULL
    ORDER BY pc.partner_id, pc.id
";
if ($limit > 0) {
    $sql .= " LIMIT " . (int)$limit;
}
$contacts = $db->query($sql)->fetchAll(PDO::FETCH_ASSOC);

if (!$contacts) {
    echo "No active partner contacts are missing a people link. Nothing to do.\n";
    exit(0);
}

echo "Found " . count($contacts) . " active contact(s) with no people link.\n\n";

$findPerson = $db->prepare("SELECT id, name, account_type, role_level FROM people WHERE idir = ? COLLATE NOCASE");
$findPersonByEmail = $db->prepare(
    "SELECT id, name, account_type, role_level FROM people
      WHERE email = ? COLLATE NOCASE ORDER BY is_external, id LIMIT 1"
);
$linkContact = $db->prepare("UPDATE partner_contacts SET person_id = ? WHERE id = ?");
$createPerson = $db->prepare("
    INSERT INTO people (idir, name, first_name, last_name, email, title, status, role_level,
                        account_type, level1_program, level2_division, level3_branch, guid,
                        last_audited_at, audit_flag)
    VALUES (:idir, :name, :first_name, :last_name, :email, :title, 'Active', 0,
            'partner', :l1_program, :l2_division, :branch, :guid,
            datetime('now', 'localtime'), :audit_flag)
");

$stats = [
    'linked_existing' => 0,
    'created' => 0,
    'created_flagged' => 0,
    'created_external' => 0,
    'skipped_placeholder' => 0,
    'unresolved' => 0,
];
/** IDIRs this run has already decided to create, so a dry run does not double-count. */
$plannedPeople = [];
$plannedExternalPeople = [];
$placeholders = [];
$unresolved = [];

foreach ($contacts as $i => $contact) {
    $label = sprintf(
        '  [%d/%d] %s (%s) @ %s... ',
        $i + 1,
        count($contacts),
        $contact['name'] ?: '(no name)',
        $contact['idir'] ?: '(no idir)',
        $contact['partner_name'] ?: ('partner ' . $contact['partner_id'])
    );
    echo $label;

    if (isPlaceholderPartnerContact($contact)) {
        echo "SKIP (placeholder — review or delete this row)\n";
        $stats['skipped_placeholder']++;
        $placeholders[] = $contact;
        continue;
    }

    $idir = trim((string)$contact['idir']);

    // A missing/legacy "unknown" IDIR does not make a real contact invalid.
    // Email is the stable identity for a display-only external person shell.
    if ($idir === '' || strcasecmp($idir, 'unknown') === 0) {
        $email = validateEmail((string)$contact['email']);
        if ($email === null) {
            echo "UNRESOLVED (no IDIR or valid email)\n";
            $stats['unresolved']++;
            $unresolved[] = $contact;
            continue;
        }

        $findPersonByEmail->execute([$email]);
        $existing = $findPersonByEmail->fetch(PDO::FETCH_ASSOC);
        if ($existing) {
            if ($apply) {
                $linkContact->execute([(int)$existing['id'], (int)$contact['id']]);
            }
            printf(
                "LINK existing person #%d by email (%s, account_type=%s, role_level=%d) — left untouched\n",
                $existing['id'],
                $existing['name'],
                $existing['account_type'],
                (int)$existing['role_level']
            );
            $stats['linked_existing']++;
            continue;
        }

        $emailKey = strtolower($email);
        if (!$apply && isset($plannedExternalPeople[$emailKey])) {
            echo "LINK external person planned earlier in this run (same email, another partner)\n";
            $stats['linked_existing']++;
            continue;
        }

        if ($apply) {
            $db->beginTransaction();
            try {
                $personId = findOrCreateExternalPerson(
                    $db,
                    (string)$contact['name'],
                    $email,
                    'partner-contact-backfill'
                );
                $linkContact->execute([$personId, (int)$contact['id']]);
                $db->commit();
            } catch (Throwable $e) {
                if ($db->inTransaction()) {
                    $db->rollBack();
                }
                echo "FAILED (" . $e->getMessage() . ")\n";
                $stats['unresolved']++;
                $unresolved[] = $contact;
                continue;
            }
        }

        echo "CREATE external person shell for {$contact['name']} <{$email}> (no IDIR)\n";
        $plannedExternalPeople[$emailKey] = true;
        $stats['created_external']++;
        continue;
    }

    // Two contact rows can name the same person across different partners. Under
    // --apply the second finds the row the first just created; in a dry run
    // nothing was written, so track it here or the dry run reports a CREATE that
    // the real run will not perform — and a dry run whose counts do not match
    // the apply is worse than none.
    if (!$apply && isset($plannedPeople[strtolower($idir)])) {
        echo "LINK person planned earlier in this run (same IDIR, another partner)\n";
        $stats['linked_existing']++;
        continue;
    }

    // Rule 1: an existing person is linked, never rewritten. Their account_type
    // stays whatever it is — several partner contacts are CLB staff, and one is
    // a super user who would otherwise be demoted out of their own app.
    $findPerson->execute([$idir]);
    $existing = $findPerson->fetch(PDO::FETCH_ASSOC);
    if ($existing) {
        if ($apply) {
            $linkContact->execute([(int)$existing['id'], (int)$contact['id']]);
        }
        printf(
            "LINK existing person #%d (%s, account_type=%s, role_level=%d) — left untouched\n",
            $existing['id'],
            $existing['name'],
            $existing['account_type'],
            (int)$existing['role_level']
        );
        $stats['linked_existing']++;
        continue;
    }

    // The directory enriches a partner identity, but absence is not rejection:
    // TES and other partner colleagues may have a valid IDIR that is outside the
    // demographic API's population. Preserve the submitted identity and flag it.
    $record = queryDemographicAPI($idir);
    $directoryResolved = $record !== null;
    $storedEmail = strcasecmp(trim((string)$contact['email']), 'unknown@gov.bc.ca') === 0
        ? ''
        : (string)$contact['email'];
    $name = $directoryResolved
        ? (extractDisplayName($record) ?: (string)$contact['name'])
        : (string)$contact['name'];
    $email = $directoryResolved
        ? (extractEmail($record) ?: $storedEmail)
        : $storedEmail;

    if ($apply) {
        $db->beginTransaction();
        try {
            $createPerson->execute([
                ':idir' => strtolower($idir),
                ':name' => $name,
                ':first_name' => $directoryResolved ? extractFirstName($record) : null,
                ':last_name' => $directoryResolved ? extractLastName($record) : null,
                ':email' => $email,
                ':title' => $directoryResolved
                    ? ($record['position_title'] ?? (string)$contact['title'])
                    : (string)$contact['title'],
                ':l1_program' => $directoryResolved ? ($record['level1_program'] ?? '') : '',
                ':l2_division' => $directoryResolved ? ($record['level2_division'] ?? '') : '',
                ':branch' => $directoryResolved ? ($record['level3_branch'] ?? '') : '',
                ':guid' => $directoryResolved ? ($record['GUID'] ?? '') : '',
                ':audit_flag' => $directoryResolved ? null : 'not_found',
            ]);
            $linkContact->execute([(int)$db->lastInsertId(), (int)$contact['id']]);
            $db->commit();
        } catch (PDOException $e) {
            $db->rollBack();
            echo "FAILED (" . $e->getMessage() . ")\n";
            $stats['unresolved']++;
            $unresolved[] = $contact;
            continue;
        }
    }

    if ($directoryResolved) {
        echo "CREATE directory-verified partner account for {$name} <{$email}>\n";
    } else {
        echo "CREATE flagged partner account for {$name} <{$email}> (not found in demographic API)\n";
        $stats['created_flagged']++;
    }
    $plannedPeople[strtolower($idir)] = true;
    $stats['created']++;

    if ($i < count($contacts) - 1 && $delaySeconds > 0) {
        usleep((int)($delaySeconds * 1_000_000));
    }
}

echo "\n" . ($apply ? "Backfill complete.\n" : "Dry run complete — nothing written.\n");
printf("  linked to existing people : %d\n", $stats['linked_existing']);
printf("  partner accounts created  : %d\n", $stats['created']);
printf("    flagged as not_found     : %d\n", $stats['created_flagged']);
printf("  external shells created   : %d\n", $stats['created_external']);
printf("  placeholders skipped      : %d\n", $stats['skipped_placeholder']);
printf("  unresolved                : %d\n", $stats['unresolved']);

if ($placeholders) {
    echo "\nPlaceholder rows to review or delete (legacy import artefacts, #69):\n";
    foreach ($placeholders as $row) {
        printf("  partner_contacts.id=%d  partner=%s  idir=%s  email=%s\n", $row['id'], $row['partner_name'] ?: '?', $row['idir'], $row['email']);
    }
}

if ($unresolved) {
    echo "\nUnresolved contacts — these lack enough identity to create a person safely:\n";
    foreach ($unresolved as $row) {
        printf("  partner_contacts.id=%d  partner=%s  idir=%s  name=%s\n", $row['id'], $row['partner_name'] ?: '?', $row['idir'], $row['name']);
    }
}
