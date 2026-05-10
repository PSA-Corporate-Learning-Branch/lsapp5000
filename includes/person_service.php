<?php

/**
 * Person Service
 *
 * Admin operations on people records that can't be expressed as plain
 * column edits — currently just the IDIR rename workflow.
 */

/**
 * Rename a person's IDIR.
 *
 * Updates people.IDIR by surrogate id, then cascades to denormalized IDIR
 * string columns left un-migrated by issue #78 (locked decision: leave
 * historical attribution like audit_log.actor untouched).
 *
 * @return array{message: string, type: string, old_idir?: string, new_idir?: string}
 */
function renamePersonIdir(PDO $db, int $personId, string $newIdir, string $actorIdir): array
{
    $newIdir = trim($newIdir);

    if ($newIdir === '') {
        return ['message' => 'New IDIR is required.', 'type' => 'danger'];
    }
    if (!preg_match('/^[A-Za-z0-9._-]+$/', $newIdir)) {
        return ['message' => 'IDIR may only contain letters, digits, dot, underscore, or hyphen.', 'type' => 'danger'];
    }

    $stmt = $db->prepare("SELECT IDIR FROM people WHERE id = ?");
    $stmt->execute([$personId]);
    $oldIdir = $stmt->fetchColumn();
    if ($oldIdir === false) {
        return ['message' => 'Person not found.', 'type' => 'danger'];
    }

    if (strcasecmp((string)$oldIdir, $newIdir) === 0) {
        return ['message' => 'New IDIR is the same as the current one.', 'type' => 'danger'];
    }

    $dupStmt = $db->prepare("SELECT id FROM people WHERE IDIR = ? COLLATE NOCASE AND id <> ?");
    $dupStmt->execute([$newIdir, $personId]);
    if ($dupStmt->fetchColumn() !== false) {
        return ['message' => 'That IDIR is already in use.', 'type' => 'danger'];
    }

    $db->beginTransaction();
    try {
        $update = $db->prepare("UPDATE people SET IDIR = ? WHERE id = ?");
        $update->execute([$newIdir, $personId]);

        $cascadeByIdir = [
            ['courses', 'CourseOwner'],
            ['courses', 'RequestedBy'],
            ['classes', 'RequestedBy'],
            ['classes', 'Shipper'],
        ];
        foreach ($cascadeByIdir as [$table, $column]) {
            $sql = "UPDATE {$table} SET {$column} = ? WHERE {$column} = ? COLLATE NOCASE";
            $stmt = $db->prepare($sql);
            $stmt->execute([$newIdir, $oldIdir]);
        }

        $stmt = $db->prepare("UPDATE partner_contacts SET idir = ? WHERE person_id = ?");
        $stmt->execute([$newIdir, $personId]);

        $audit = $db->prepare("
            INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
            VALUES ('change', 'people', :id, 'rename_idir', :actor, :ip, :ctx)
        ");
        $audit->execute([
            ':id' => (string)$personId,
            ':actor' => $actorIdir,
            ':ip' => $_SERVER['REMOTE_ADDR'] ?? ((php_sapi_name() === 'cli') ? 'cli' : 'unknown'),
            ':ctx' => json_encode(['old' => $oldIdir, 'new' => $newIdir], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        ]);

        $db->commit();
    } catch (Throwable $e) {
        $db->rollBack();
        return ['message' => 'Rename failed: ' . $e->getMessage(), 'type' => 'danger'];
    }

    return [
        'message' => "IDIR renamed from {$oldIdir} to {$newIdir}.",
        'type' => 'success',
        'old_idir' => (string)$oldIdir,
        'new_idir' => $newIdir,
    ];
}
