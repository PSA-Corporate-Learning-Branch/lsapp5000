<?php

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();

/**
 * Phase 1 hygiene for partner_contacts (#453 phase 1, closes #69).
 *
 * partner_contacts predates the app and carries legacy import artefacts that
 * have to go before the table can act as an identity source:
 *
 *   1. Placeholder contacts. The legacy structure gave every partner a contact,
 *      defaulting to 'unknown' / 'unknown@gov.bc.ca' where none was known. These
 *      cannot become `people` rows — `people` has a UNIQUE index on
 *      idir COLLATE NOCASE and 'unknown' appears as an IDIR 14 times — and they
 *      render as a mailto: link to unknown@gov.bc.ca in the partners admin. A
 *      partner with no contact is more useful than a partner with a fake one:
 *      it is visibly missing and can be chased.
 *   2. Mixed-case IDIRs. Harmless to the person_id lookup, which is
 *      COLLATE NOCASE throughout — this is NOT the cause of the access problem
 *      in #445 — but they make the column awkward to read and to join on by eye.
 *   3. Mixed added_at formats. The column holds both `Y-m-d H:i:s` and ISO-8601
 *      with a trailing Z, so ORDER BY added_at does not sort chronologically
 *      across the boundary.
 *
 * Placeholders are DELETED, not retired. Retiring is for a real person who has
 * moved on; these rows never referred to anyone, and leaving them retired would
 * keep them in the history views for no benefit. partner_contacts carries audit
 * triggers, so each deletion is recorded in audit_log with its full prior state
 * and is reconstructible.
 *
 * Dry run by default — it only writes with --apply.
 *
 *   php tools/partner_contacts_hygiene.php            # report only
 *   php tools/partner_contacts_hygiene.php --apply    # write
 *   php tools/partner_contacts_hygiene.php --apply --keep-placeholders
 */

require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/db_connection.php';
require_once __DIR__ . '/../includes/partner_service.php';

$apply = in_array('--apply', $argv, true);
$keepPlaceholders = in_array('--keep-placeholders', $argv, true);

if (!$apply) {
    echo "DRY RUN — nothing will be written. Re-run with --apply to commit.\n\n";
}

$contacts = $db->query("
    SELECT pc.id, pc.partner_id, pc.idir, pc.name, pc.email, pc.added_at, pc.person_id, pc.retired_at,
           p.name AS partner_name
    FROM partner_contacts pc
    LEFT JOIN partners p ON p.id = pc.partner_id
    ORDER BY pc.partner_id, pc.id
")->fetchAll(PDO::FETCH_ASSOC);

echo "Scanning " . count($contacts) . " partner contact row(s).\n\n";

$placeholders = [];
$idirFixes = [];
$dateFixes = [];

foreach ($contacts as $contact) {
    if (isPlaceholderPartnerContact($contact)) {
        $placeholders[] = $contact;
        // A placeholder that is about to be deleted needs no other repair.
        continue;
    }

    $idir = (string)$contact['idir'];
    if ($idir !== strtolower($idir)) {
        $idirFixes[] = $contact;
    }

    $normalized = normalizePartnerContactAddedAt($contact['added_at']);
    if ($normalized !== $contact['added_at']) {
        $dateFixes[] = $contact + ['normalized_added_at' => $normalized];
    }
}

// ---- 1. Placeholders -------------------------------------------------------
echo "[1/3] Placeholder contacts (legacy 'unknown' rows)\n";
echo str_repeat('-', 60) . "\n";
if (!$placeholders) {
    echo "  None found.\n";
} else {
    foreach ($placeholders as $row) {
        printf(
            "  id=%-4d %-40s idir=%-12s email=%s%s\n",
            $row['id'],
            substr((string)($row['partner_name'] ?? '?'), 0, 40),
            $row['idir'],
            $row['email'],
            $row['person_id'] ? '  [HAS person_id — NOT deleted]' : ''
        );
    }
    // A linked row is a real person however junk-looking its display fields, so
    // it is reported and left alone rather than deleted.
    $deletable = array_values(array_filter($placeholders, static fn (array $r): bool => empty($r['person_id'])));
    $protected = count($placeholders) - count($deletable);
    if ($protected > 0) {
        echo "  ($protected row(s) have a person_id and will be left alone.)\n";
    }

    if ($keepPlaceholders) {
        echo "  --keep-placeholders given; leaving all of them in place.\n";
    } elseif ($apply && $deletable) {
        $del = $db->prepare("DELETE FROM partner_contacts WHERE id = ? AND person_id IS NULL");
        $db->beginTransaction();
        try {
            foreach ($deletable as $row) {
                $del->execute([(int)$row['id']]);
            }
            $db->commit();
            echo "  Deleted " . count($deletable) . " placeholder row(s). Audit triggers recorded each one.\n";
        } catch (PDOException $e) {
            $db->rollBack();
            echo "  FAILED — nothing deleted: " . $e->getMessage() . "\n";
        }
    } else {
        echo "  Would delete " . count($deletable) . " row(s).\n";
    }
}

// ---- 2. IDIR case ----------------------------------------------------------
echo "\n[2/3] Mixed-case IDIRs\n";
echo str_repeat('-', 60) . "\n";
if (!$idirFixes) {
    echo "  None found.\n";
} else {
    foreach ($idirFixes as $row) {
        printf("  id=%-4d %s -> %s\n", $row['id'], $row['idir'], strtolower((string)$row['idir']));
    }
    if ($apply) {
        $upd = $db->prepare("UPDATE partner_contacts SET idir = ? WHERE id = ?");
        foreach ($idirFixes as $row) {
            $upd->execute([strtolower((string)$row['idir']), (int)$row['id']]);
        }
        echo "  Lowercased " . count($idirFixes) . " row(s).\n";
    } else {
        echo "  Would lowercase " . count($idirFixes) . " row(s).\n";
    }
}

// ---- 3. added_at format ----------------------------------------------------
echo "\n[3/3] Inconsistent added_at values\n";
echo str_repeat('-', 60) . "\n";
if (!$dateFixes) {
    echo "  None found.\n";
} else {
    foreach ($dateFixes as $row) {
        printf("  id=%-4d %-24s -> %s\n", $row['id'], (string)$row['added_at'], (string)$row['normalized_added_at']);
    }
    if ($apply) {
        $upd = $db->prepare("UPDATE partner_contacts SET added_at = ? WHERE id = ?");
        foreach ($dateFixes as $row) {
            $upd->execute([$row['normalized_added_at'], (int)$row['id']]);
        }
        echo "  Normalized " . count($dateFixes) . " row(s).\n";
    } else {
        echo "  Would normalize " . count($dateFixes) . " row(s).\n";
    }
}

echo "\n" . ($apply ? "Hygiene pass complete.\n" : "Dry run complete — nothing written.\n");
printf("  placeholders   : %d\n", count($placeholders));
printf("  idir case      : %d\n", count($idirFixes));
printf("  added_at format: %d\n", count($dateFixes));

if (!$apply) {
    echo "\nRe-run with --apply to commit. Then run tools/backfill_partner_contact_people.php.\n";
}
