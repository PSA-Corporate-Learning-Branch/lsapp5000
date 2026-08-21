<?php

/**
 * Partner service — partner contact CRUD (create, update, retire, restore,
 * delete) with ownership scoping and role normalization.
 *
 * Contacts belong to a partner. `person_id` is resolved (case-insensitively)
 * from the supplied IDIR so internal staff contacts link to their people row;
 * external contacts stay NULL. `retired_at` soft-retires a contact: NULL means
 * active, a timestamp means retired. Retired contacts are hidden from active
 * listings (course.php, partner_view.php, search.php, the LearningHUB partner
 * dashboard, the curriculum dashboard, and partner approval email recipients)
 * but preserved for history and restorable from the partner admin edit view.
 *
 * Each function returns a result array — ['message' => ..., 'type' => ...] —
 * and never redirects or exits. Callers (partners/index.php) dispatch on `type`.
 */

require_once __DIR__ . '/text_sanitizer.php';
require_once __DIR__ . '/logger.php';

/**
 * Canonical partner-contact roles. Anything else submitted from the Role
 * dropdown is normalized away (stored as an empty string) by design.
 */
const PARTNER_CONTACT_ROLES = ['CLP Admin', 'CLP Committee member'];

/**
 * Normalize a submitted role to one of the canonical values, or '' if it is
 * not a recognized role.
 */
function normalizePartnerContactRole(?string $role): string
{
    $role = trim((string)$role);
    return in_array($role, PARTNER_CONTACT_ROLES, true) ? $role : '';
}

/**
 * Every active partner a person administers or sits on a committee for.
 *
 * Partner administrators hold `people` rows (#453), so they surface throughout
 * the app with nothing distinguishing them from staff. This is the shared
 * resolution behind showing that on person.php and people.php, and behind
 * course.php / partner_view.php once phase 3b narrows partner_contacts to an
 * edge table.
 *
 * A person can hold more than one affiliation — several real ones do — so this
 * always returns a list, ordered by organization name.
 *
 * `role_label` is the display-safe value and is deliberately NOT the raw column.
 * Two thirds of the real rows are blank or 'Unknown', and the rest include free
 * text plus a genuine 'CLP Committee member'. Rendering those verbatim would
 * either leak import noise into the UI or assert "administrator" for someone who
 * is not one, so anything outside PARTNER_CONTACT_ROLES resolves to ''. The raw
 * value stays on `role` for callers that need it.
 *
 * Affiliations to an inactive partner are still returned: the organization still
 * explains who the person is, and hiding it would make them read as staff again.
 *
 * @return list<array{partner_id:int, partner_name:string, partner_slug:?string,
 *                    role:string, role_label:string, is_admin:bool}>
 */
function personPartnerAffiliations(PDO $db, int $personId): array
{
    $stmt = $db->prepare(
        "SELECT p.id AS partner_id, p.name AS partner_name, p.slug AS partner_slug,
                COALESCE(pc.role, '') AS role
           FROM partner_contacts pc
           INNER JOIN partners p ON p.id = pc.partner_id
          WHERE pc.person_id = ? AND pc.retired_at IS NULL
          ORDER BY p.name COLLATE NOCASE"
    );
    $stmt->execute([$personId]);

    $out = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $role = (string)$row['role'];
        $label = normalizePartnerContactRole($role);
        $out[] = [
            'partner_id' => (int)$row['partner_id'],
            'partner_name' => (string)$row['partner_name'],
            'partner_slug' => $row['partner_slug'] !== null ? (string)$row['partner_slug'] : null,
            'role' => $role,
            'role_label' => $label,
            'is_admin' => $label === 'CLP Admin',
        ];
    }

    return $out;
}

/**
 * Every active partner affiliation in the app, keyed by person id.
 *
 * The list form of personPartnerAffiliations() for callers rendering many people
 * at once — people.php would otherwise issue a query per row. There are only a
 * few dozen contact rows in total, so this loads them all rather than taking an
 * id list and building a variable IN clause.
 *
 * People with no affiliation are absent from the map rather than present with an
 * empty list, so callers can test with isset().
 *
 * @return array<int, list<array{partner_id:int, partner_name:string, partner_slug:?string,
 *                               role:string, role_label:string, is_admin:bool}>>
 */
function partnerAffiliationsByPerson(PDO $db): array
{
    $rows = $db->query(
        "SELECT pc.person_id, p.id AS partner_id, p.name AS partner_name, p.slug AS partner_slug,
                COALESCE(pc.role, '') AS role
           FROM partner_contacts pc
           INNER JOIN partners p ON p.id = pc.partner_id
          WHERE pc.person_id IS NOT NULL AND pc.retired_at IS NULL
          ORDER BY p.name COLLATE NOCASE"
    )->fetchAll(PDO::FETCH_ASSOC);

    $map = [];
    foreach ($rows as $row) {
        $role = (string)$row['role'];
        $label = normalizePartnerContactRole($role);
        $map[(int)$row['person_id']][] = [
            'partner_id' => (int)$row['partner_id'],
            'partner_name' => (string)$row['partner_name'],
            'partner_slug' => $row['partner_slug'] !== null ? (string)$row['partner_slug'] : null,
            'role' => $role,
            'role_label' => $label,
            'is_admin' => $label === 'CLP Admin',
        ];
    }

    return $map;
}

/**
 * Is this contact row a legacy import placeholder rather than a real person?
 *
 * The pre-normalization data gave every partner a contact, defaulting to
 * 'unknown' / 'unknown@gov.bc.ca' where none was known (#69). Those rows cannot
 * become `people` rows: `people` has a UNIQUE index on idir COLLATE NOCASE and
 * 'unknown' appears as an IDIR 14 times, so the second one would collide.
 *
 * An UPPERCASE idir is deliberately NOT a placeholder. That was #445's
 * misdiagnosis of the person_id problem, and treating those rows as junk would
 * delete real partner administrators.
 *
 * @param array<string, mixed> $contact A partner_contacts row, or any subset.
 */
function isPlaceholderPartnerContact(array $contact): bool
{
    $idir = strtolower(trim((string)($contact['idir'] ?? '')));
    $email = strtolower(trim((string)($contact['email'] ?? '')));
    $name = strtolower(trim((string)($contact['name'] ?? '')));

    return $idir === ''
        || $idir === 'unknown'
        || $email === 'unknown@gov.bc.ca'
        || $name === ''
        || $name === 'unknown';
}

/**
 * Normalize added_at to the app's `Y-m-d H:i:s` form.
 *
 * The legacy import left three shapes in this column, including ISO-8601 with a
 * trailing Z. The wall-clock reading is preserved rather than converted: these
 * are import artefacts whose stated offset is not trustworthy, and shifting them
 * would silently move every historical timestamp.
 *
 * Anything unrecognized is returned untouched — a hygiene pass must not destroy
 * a value it does not understand.
 */
function normalizePartnerContactAddedAt(?string $addedAt): ?string
{
    $addedAt = trim((string)$addedAt);
    if ($addedAt === '') {
        return null;
    }

    if (preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $addedAt)) {
        return $addedAt;
    }

    if (preg_match('/^(\d{4}-\d{2}-\d{2})[T ](\d{2}:\d{2}:\d{2})/', $addedAt, $m)) {
        return $m[1] . ' ' . $m[2];
    }

    return $addedAt;
}

/**
 * Insert a new contact for a partner.
 *
 * @param array{name?:string,email?:string,title?:string,role?:string,idir?:string} $data
 * @return array{message:string,type:string}
 */
function addPartnerContact(PDO $db, int $partnerId, array $data): array
{
    $name = sanitizeText(trim($data['name'] ?? ''));
    if ($name === '') {
        return ['message' => 'Contact name is required.', 'type' => 'danger'];
    }

    $idir = trim($data['idir'] ?? '');
    $stmt = $db->prepare(
        "INSERT INTO partner_contacts (partner_id, name, email, title, role, idir, person_id, added_at)
         VALUES (?, ?, ?, ?, ?, ?, (SELECT id FROM people WHERE idir = ? COLLATE NOCASE), datetime('now', 'localtime'))"
    );
    $stmt->execute([
        $partnerId,
        $name,
        trim($data['email'] ?? ''),
        sanitizeText(trim($data['title'] ?? '')),
        normalizePartnerContactRole($data['role'] ?? ''),
        $idir,
        $idir,
    ]);

    return ['message' => 'Contact added.', 'type' => 'success'];
}

/**
 * Update an existing contact. Scoped by partner: the update only applies when
 * the contact belongs to $partnerId. person_id is recomputed from the IDIR.
 *
 * @param array{name?:string,email?:string,title?:string,role?:string,idir?:string} $data
 * @return array{message:string,type:string}
 */
function updatePartnerContact(PDO $db, int $partnerId, int $contactId, array $data): array
{
    $name = sanitizeText(trim($data['name'] ?? ''));
    if ($name === '') {
        return ['message' => 'Contact name is required.', 'type' => 'danger'];
    }

    $idir = trim($data['idir'] ?? '');
    $stmt = $db->prepare(
        "UPDATE partner_contacts
            SET name = ?, email = ?, title = ?, role = ?, idir = ?,
                person_id = (SELECT id FROM people WHERE idir = ? COLLATE NOCASE)
          WHERE id = ? AND partner_id = ?"
    );
    $stmt->execute([
        $name,
        trim($data['email'] ?? ''),
        sanitizeText(trim($data['title'] ?? '')),
        normalizePartnerContactRole($data['role'] ?? ''),
        $idir,
        $idir,
        $contactId,
        $partnerId,
    ]);

    if ($stmt->rowCount() === 0) {
        return ['message' => 'Contact not found.', 'type' => 'danger'];
    }

    return ['message' => 'Contact updated.', 'type' => 'success'];
}

/**
 * Soft-retire a contact (hide from active listings, keep for history).
 * Scoped by partner; only acts on a currently-active contact.
 *
 * @return array{message:string,type:string}
 */
function retirePartnerContact(PDO $db, int $partnerId, int $contactId): array
{
    $stmt = $db->prepare(
        "UPDATE partner_contacts SET retired_at = datetime('now', 'localtime')
          WHERE id = ? AND partner_id = ? AND retired_at IS NULL"
    );
    $stmt->execute([$contactId, $partnerId]);

    return ['message' => 'Contact retired.', 'type' => 'success'];
}

/**
 * Restore a retired contact back to active. Scoped by partner.
 *
 * @return array{message:string,type:string}
 */
function restorePartnerContact(PDO $db, int $partnerId, int $contactId): array
{
    $stmt = $db->prepare(
        "UPDATE partner_contacts SET retired_at = NULL
          WHERE id = ? AND partner_id = ?"
    );
    $stmt->execute([$contactId, $partnerId]);

    return ['message' => 'Contact restored.', 'type' => 'success'];
}

/**
 * Hard-delete a contact. Scoped by partner. Use retire for reversible removal;
 * this is for genuine mistakes.
 *
 * @return array{message:string,type:string}
 */
function deletePartnerContact(PDO $db, int $partnerId, int $contactId): array
{
    $stmt = $db->prepare("DELETE FROM partner_contacts WHERE id = ? AND partner_id = ?");
    $stmt->execute([$contactId, $partnerId]);

    return ['message' => 'Contact removed.', 'type' => 'success'];
}

/**
 * Hard-delete a partner and everything that hangs off it.
 *
 * Both child tables carry a NO ACTION foreign key to partners(id) and
 * `PRAGMA foreign_keys = ON` (db_connection.php), so the teardown order is not
 * cosmetic: aliases and contacts must go before the partner or SQLite raises
 * "FOREIGN KEY constraint failed". The whole teardown runs in one transaction —
 * before #271 it did not, so a partner with alias rows lost its contacts and
 * then threw, leaving no way back.
 *
 * Courses are a hard block rather than a cascade: a course outlives its
 * partner, and re-pointing it is a decision for a human.
 *
 * @return array{message:string,type:string}
 */
function deletePartner(PDO $db, int $id): array
{
    $stmt = $db->prepare("SELECT name FROM partners WHERE id = ?");
    $stmt->execute([$id]);
    $name = $stmt->fetchColumn();
    if ($name === false) {
        return ['message' => 'Partner not found.', 'type' => 'danger'];
    }

    $stmt = $db->prepare("SELECT COUNT(*) FROM courses WHERE learninghub_partner_id = ?");
    $stmt->execute([$id]);
    $linkedCourses = (int)$stmt->fetchColumn();
    if ($linkedCourses > 0) {
        return [
            'message' => "Cannot delete \"{$name}\": it is linked to {$linkedCourses} course"
                . ($linkedCourses === 1 ? '' : 's') . '. Unlink the courses first.',
            'type' => 'danger',
        ];
    }

    try {
        $db->beginTransaction();
        $db->prepare("DELETE FROM partner_aliases WHERE partner_id = ?")->execute([$id]);
        $db->prepare("DELETE FROM partner_contacts WHERE partner_id = ?")->execute([$id]);
        $db->prepare("DELETE FROM partners WHERE id = ?")->execute([$id]);
        $db->commit();
    } catch (PDOException $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        app_log('error', 'Partner delete failed', ['partner_id' => $id, 'error' => $e->getMessage()]);
        return [
            'message' => "Could not delete \"{$name}\": something still references it. Nothing was removed.",
            'type' => 'danger',
        ];
    }

    return ['message' => "Partner \"{$name}\" deleted.", 'type' => 'success'];
}
