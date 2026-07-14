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
