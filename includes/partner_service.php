<?php

/**
 * Partner service — partner contact CRUD (create, update, retire, restore,
 * delete) with ownership scoping and role normalization.
 *
 * Contacts belong to a partner and always point to a person. A supplied IDIR is
 * resolved case-insensitively; a real IDIR absent from the demographic API gets
 * a flagged partner person, while a no-IDIR contact gets an email-keyed external
 * shell. `retired_at` soft-retires a contact: NULL means active, a timestamp
 * means retired. Retired contacts are hidden from active
 * listings (course.php, partner_view.php, search.php, the LearningHUB partner
 * dashboard, the curriculum dashboard, and partner approval email recipients)
 * but preserved for history and restorable from the partner admin edit view.
 *
 * Each function returns a result array — ['message' => ..., 'type' => ...] —
 * and never redirects or exits. Callers (partners/index.php) dispatch on `type`.
 */

require_once __DIR__ . '/text_sanitizer.php';
require_once __DIR__ . '/logger.php';
require_once __DIR__ . '/validation.php';
require_once __DIR__ . '/people_picker_service.php';

/**
 * Canonical partner-contact roles. Anything else submitted from the Role
 * dropdown is normalized away (stored as an empty string) by design.
 */
const PARTNER_CONTACT_ROLES = ['CLP Admin', 'CLP Committee member'];

function partnerIsDecommissioned(PDO $db, int $partnerId): bool
{
    $stmt = $db->prepare('SELECT status FROM partners WHERE id = ?');
    $stmt->execute([$partnerId]);
    return $stmt->fetchColumn() === 'inactive';
}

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
 * Apply the app's preferred-name convention to a person-shaped row.
 *
 * Kept local to this service rather than loading auth.php (which opens the
 * application database and starts a session). This mirrors displayName():
 * preferred name + last name when both are available, otherwise the directory
 * name, with IDIR as the final fallback.
 *
 * @param array<string, mixed> $person
 */
function partnerContactDisplayName(array $person): string
{
    $preferred = trim((string)($person['preferred_name'] ?? ''));
    $lastName = trim((string)($person['last_name'] ?? ''));
    $fullName = trim((string)($person['name'] ?? ''));

    if ($lastName === '' && str_contains($fullName, ' ')) {
        $parts = explode(' ', $fullName);
        $lastName = (string)array_pop($parts);
    }

    if ($preferred !== '' && $lastName !== '') {
        return $preferred . ' ' . $lastName;
    }

    return $fullName !== '' ? $fullName : (string)($person['idir'] ?? '');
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
 * Active contacts for one partner, with identity resolved from `people`.
 *
 * Shared by course.php, partner_view.php and the partners admin (#453 phase 3b).
 * Each of those carried its own near-identical query plus its own join back to
 * people, which is how `partner_contacts` kept a second copy of name/email/title
 * alive long after `people` became the source of truth.
 *
 * The join is INNER on purpose: after phase 3b every contact has a person_id,
 * and a row without one grants nothing anyway — LearningHUB authorization joins
 * through the same column. Surfacing such a row would advertise a contact who
 * cannot actually act.
 *
 * @return list<array<string, mixed>>
 */
function partnerContactsForDisplay(PDO $db, int $partnerId): array
{
    $stmt = $db->prepare(
        "SELECT pc.id, pc.partner_id, pc.person_id, pc.role, pc.added_at,
                pe.idir, pe.name, pe.preferred_name, pe.last_name, pe.email,
                pe.title, pe.profile_image, pe.account_type
           FROM partner_contacts pc
           INNER JOIN people pe ON pe.id = pc.person_id
          WHERE pc.partner_id = ? AND pc.retired_at IS NULL
          ORDER BY pe.name COLLATE NOCASE"
    );
    $stmt->execute([$partnerId]);

    $out = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $row['name'] = partnerContactDisplayName($row);
        $row['role_label'] = normalizePartnerContactRole((string)($row['role'] ?? ''));
        $out[] = $row;
    }

    usort($out, static function (array $left, array $right): int {
        return strcasecmp((string)$left['name'], (string)$right['name'])
            ?: ((int)$left['person_id'] <=> (int)$right['person_id']);
    });

    return $out;
}

/**
 * Identity of a current or former contact, found by IDIR across any partner.
 *
 * Used by the LearningHUB to pre-fill a request form without an API round trip.
 * Resolves through `people` rather than the copy that used to sit on
 * partner_contacts (#453 phase 3b). Retired contacts can reuse their directory
 * identity when requesting access to a new partner. Prefilling grants no access.
 *
 * @return array{name:string,email:string,title:string,idir:string}|null
 */
function partnerContactIdentityByIdir(PDO $db, string $idir): ?array
{
    $idir = trim($idir);
    if ($idir === '') {
        return null;
    }

    $stmt = $db->prepare(
        "SELECT pe.name, pe.preferred_name, pe.last_name, pe.email, pe.title, pe.idir
           FROM partner_contacts pc
           INNER JOIN people pe ON pe.id = pc.person_id
          WHERE pe.idir = ? COLLATE NOCASE
          LIMIT 1"
    );
    $stmt->execute([$idir]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if ($row === false) {
        return null;
    }

    return [
        'name' => partnerContactDisplayName($row),
        'email' => (string)($row['email'] ?? ''),
        'title' => (string)($row['title'] ?? ''),
        'idir' => (string)($row['idir'] ?? ''),
    ];
}

/**
 * Active contact email addresses for a partner, for notification recipients.
 *
 * Reads the directory address rather than the copy that used to sit on
 * partner_contacts (#453 phase 3b), so approval emails follow the person even
 * when their address changes.
 *
 * @return list<string>
 */
function partnerContactEmails(PDO $db, int $partnerId): array
{
    $stmt = $db->prepare(
        "SELECT pe.email
           FROM partner_contacts pc
           INNER JOIN people pe ON pe.id = pc.person_id
          WHERE pc.partner_id = ? AND pc.retired_at IS NULL
            AND pe.email IS NOT NULL AND TRIM(pe.email) != ''"
    );
    $stmt->execute([$partnerId]);

    return array_values(array_unique($stmt->fetchAll(PDO::FETCH_COLUMN)));
}

/**
 * Every contact for a partner including retired ones, for the admin edit view.
 *
 * partnerContactsForDisplay() deliberately hides retired contacts; this is the
 * one caller that needs them, to offer a restore.
 *
 * @return list<array<string, mixed>>
 */
function partnerContactsForAdmin(PDO $db, int $partnerId): array
{
    $stmt = $db->prepare(
        "SELECT pc.id, pc.partner_id, pc.person_id, pc.role, pc.added_at, pc.retired_at,
                pe.idir, pe.name, pe.preferred_name, pe.last_name, pe.email,
                pe.title, pe.profile_image, pe.account_type
           FROM partner_contacts pc
           INNER JOIN people pe ON pe.id = pc.person_id
          WHERE pc.partner_id = ?
          ORDER BY (pc.retired_at IS NOT NULL), pe.name COLLATE NOCASE"
    );
    $stmt->execute([$partnerId]);

    $out = $stmt->fetchAll(PDO::FETCH_ASSOC);
    foreach ($out as &$row) {
        $row['name'] = partnerContactDisplayName($row);
    }
    unset($row);

    usort($out, static function (array $left, array $right): int {
        $retiredOrder = ($left['retired_at'] !== null) <=> ($right['retired_at'] !== null);
        return $retiredOrder !== 0
            ? $retiredOrder
            : strcasecmp((string)$left['name'], (string)$right['name']);
    });

    return $out;
}

/**
 * Partner contacts matching a search term, for search.php.
 *
 * Matches the directory identity rather than the copy that used to live on
 * partner_contacts — so someone is found by their current name and title, not by
 * whatever was typed when the contact was created. One row per affiliation: a
 * person contacting several partners should appear under each.
 *
 * @return list<array<string, mixed>>
 */
function searchPartnerContacts(PDO $db, string $term, int $limit = 50): array
{
    $term = trim($term);
    if ($term === '') {
        return [];
    }

    $stmt = $db->prepare(
        "SELECT pe.name, pe.preferred_name, pe.last_name, pe.email, pe.title, pe.idir,
                pc.person_id, pc.role,
                p.name AS partner_name, p.id AS partner_id
           FROM partner_contacts pc
           INNER JOIN partners p ON p.id = pc.partner_id
           INNER JOIN people pe ON pe.id = pc.person_id
          WHERE pc.retired_at IS NULL
            AND (pe.name LIKE :q OR pe.preferred_name LIKE :q OR pe.last_name LIKE :q
                 OR (COALESCE(pe.preferred_name, '') || ' ' || COALESCE(pe.last_name, '')) LIKE :q
                 OR pe.email LIKE :q OR pe.title LIKE :q)
          ORDER BY CASE
                       WHEN TRIM(COALESCE(pe.preferred_name, '')) != ''
                        AND TRIM(COALESCE(pe.last_name, '')) != ''
                       THEN pe.preferred_name || ' ' || pe.last_name
                       ELSE pe.name
                   END COLLATE NOCASE
          LIMIT :lim"
    );
    $stmt->bindValue(':q', '%' . $term . '%', PDO::PARAM_STR);
    $stmt->bindValue(':lim', max(1, $limit), PDO::PARAM_INT);
    $stmt->execute();

    $out = $stmt->fetchAll(PDO::FETCH_ASSOC);
    foreach ($out as &$row) {
        $row['name'] = partnerContactDisplayName($row);
    }
    unset($row);

    usort($out, static function (array $left, array $right): int {
        return strcasecmp((string)$left['name'], (string)$right['name'])
            ?: ((int)$left['partner_id'] <=> (int)$right['partner_id']);
    });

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
 * The pre-normalization data gave every partner a contact, defaulting every
 * identity field to "unknown" where none was known (#69). A missing IDIR by
 * itself is not a placeholder: external partner contacts may legitimately have
 * only a name and email, and they become email-keyed external person shells.
 * Likewise, an API-unresolvable IDIR can still identify a real partner account.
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
    $hasUsableIdir = $idir !== '' && $idir !== 'unknown';
    $hasUsableEmail = $email !== 'unknown@gov.bc.ca' && validateEmail($email) !== null;

    return $name === ''
        || $name === 'unknown'
        || (!$hasUsableIdir && !$hasUsableEmail);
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
 * Partner contact requests — the queue a prospective CLPA files from the
 * LearningHUB, reviewed on the partners admin Requests tab.
 *
 * These lived in storage/partner_contact_requests.json until #453 phase 4. That
 * file was approved by ARRAY INDEX (`req_index` + `array_splice`), so two
 * reviewers acting at once spliced the wrong row, dismissed requests vanished
 * without trace, and nothing was audited.
 *
 * They now share `access_requests` with staff onboarding, separated by `kind`.
 * That separation is load-bearing: approving a 'staff' request grants an
 * internal LSApp account, so a 'partner_contact' row surfacing in the staff
 * queue on people.php would let an admin grant internal access by mistake.
 * Every read filters on kind — there is no unfiltered accessor here on purpose.
 *
 * @param array{idir?:string,name?:string,email?:string,title?:string} $data
 * `queued` reports whether the pending queue actually changed. Callers must
 * only notify administrators when it did — otherwise a re-submission by an
 * already-reviewed applicant sends a ghost request with nothing to review.
 *
 * @return array{message:string,type:string,queued?:bool,request_id?:int}
 */
function createPartnerContactRequest(PDO $db, int $partnerId, array $data): array
{
    if (partnerIsDecommissioned($db, $partnerId)) {
        return ['message' => 'This learning partner is inactive. Request access to an active partner instead.', 'type' => 'danger', 'queued' => false];
    }

    $idir = strtolower(trim((string)($data['idir'] ?? '')));
    $name = sanitizeText(trim((string)($data['name'] ?? '')));
    $email = trim((string)($data['email'] ?? ''));

    if ($name === '' || ($idir === '' && validateEmail($email) === null)) {
        return [
            'message' => 'A name and either an IDIR or an email address are required.',
            'type' => 'danger',
            'queued' => false,
        ];
    }

    $title = sanitizeText(trim((string)($data['title'] ?? '')));

    $existing = $db->prepare(
        "SELECT id, status FROM access_requests
          WHERE kind = 'partner_contact' AND partner_id = ? AND idir = ? COLLATE NOCASE"
    );
    $existing->execute([$partnerId, $idir]);
    $row = $existing->fetch(PDO::FETCH_ASSOC);

    if ($row !== false) {
        // A denial is not permanent — circumstances change and people reapply.
        // Reopen the row rather than leaving the applicant stuck: the dashboard
        // only hides the form for Pending, so a Denied person sees it again, and
        // before this they could submit into a void while the caller still
        // notified administrators about a request that was not in the queue.
        if ($row['status'] === 'Denied') {
            $db->prepare(
                "UPDATE access_requests
                    SET status = 'Pending', name = ?, email = ?, title = ?,
                        reviewed_by = NULL, reviewed_at = NULL,
                        created_at = datetime('now', 'localtime')
                  WHERE id = ?"
            )->execute([$name, $email, $title, (int)$row['id']]);

            return [
                'message' => 'Request submitted.',
                'type' => 'success',
                'queued' => true,
                'request_id' => (int)$row['id'],
            ];
        }

        // Already Pending, or already Approved. Neither changes the queue, so the
        // caller must not send a "new request" notification. An Approved person
        // who still cannot get in has a broken grant, which is worth surfacing
        // rather than burying under a fresh request.
        return [
            'message' => $row['status'] === 'Pending'
                ? 'A request for this person and partner is already waiting for review.'
                : 'This person has already been approved for this partner. '
                    . 'If they still cannot access it, contact the Corporate Learning team.',
            'type' => 'warning',
            'queued' => false,
            'request_id' => (int)$row['id'],
        ];
    }

    $db->prepare(
        "INSERT INTO access_requests (idir, kind, partner_id, name, email, title, status)
         VALUES (?, 'partner_contact', ?, ?, ?, ?, 'Pending')"
    )->execute([$idir, $partnerId, $name, $email, $title]);

    return [
        'message' => 'Request submitted.',
        'type' => 'success',
        'queued' => true,
        'request_id' => (int)$db->lastInsertId(),
    ];
}

/**
 * Pending partner contact requests, oldest first, with the partner name resolved
 * for display. Never returns staff onboarding requests.
 *
 * @return list<array<string, mixed>>
 */
function listPendingPartnerContactRequests(PDO $db): array
{
    return $db->query(
        "SELECT ar.*, p.name AS partner_name
           FROM access_requests ar
           LEFT JOIN partners p ON p.id = ar.partner_id
          WHERE ar.kind = 'partner_contact' AND ar.status = 'Pending'
          ORDER BY ar.created_at, ar.id"
    )->fetchAll(PDO::FETCH_ASSOC);
}

/**
 * Approve one request by id, creating the person and the contact together.
 *
 * The request is only marked Approved once the grant actually exists. The JSON
 * queue spliced the entry out unconditionally, so a failed approval lost the
 * request AND granted nothing, with no way to retry.
 *
 * @return array{message:string,type:string}
 */
function approvePartnerContactRequest(PDO $db, int $requestId, string $reviewedBy): array
{
    // The grant and the queue transition are one unit. createLinkedPartnerContact()
    // opens its own transaction only when none is active, so taking the write
    // transaction here keeps the contact and the status change atomic. Without it
    // the contact committed first and the UPDATE that followed checked neither
    // kind nor status — so a reviewer who denied the request in between had their
    // denial silently overwritten, and two simultaneous approvals each granted a
    // contact.
    $ownTransaction = !$db->inTransaction();
    if ($ownTransaction) {
        $db->beginTransaction();
    }

    try {
        $stmt = $db->prepare(
            "SELECT * FROM access_requests
              WHERE id = ? AND kind = 'partner_contact' AND status = 'Pending'"
        );
        $stmt->execute([$requestId]);
        $request = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($request === false) {
            if ($ownTransaction) {
                $db->rollBack();
            }
            return [
                'message' => 'That request is no longer pending — someone may have reviewed it already.',
                'type' => 'warning',
            ];
        }

        $link = createLinkedPartnerContact($db, (int)$request['partner_id'], [
            'idir' => $request['idir'],
            'name' => $request['name'],
            'email' => $request['email'],
            'title' => $request['title'],
        ]);

        if ($link['type'] !== 'success') {
            if ($ownTransaction) {
                $db->rollBack();
            }
            return $link;
        }

        // Transition only a request that is STILL pending, and insist on exactly
        // one row. Anything else means someone else reviewed it first.
        $transition = $db->prepare(
            "UPDATE access_requests
                SET status = 'Approved', reviewed_by = ?, reviewed_at = datetime('now', 'localtime')
              WHERE id = ? AND kind = 'partner_contact' AND status = 'Pending'"
        );
        $transition->execute([$reviewedBy, $requestId]);

        if ($transition->rowCount() !== 1) {
            if ($ownTransaction) {
                $db->rollBack();
            }
            return [
                'message' => 'That request was reviewed by someone else while you were approving it. Nothing was changed.',
                'type' => 'warning',
            ];
        }

        if ($ownTransaction) {
            $db->commit();
        }

        return ['message' => 'Contact approved.', 'type' => 'success'];
    } catch (PDOException $e) {
        if ($ownTransaction && $db->inTransaction()) {
            $db->rollBack();
        }
        app_log('error', 'Partner contact approval failed', [
            'request_id' => $requestId,
            'error' => $e->getMessage(),
        ]);
        return ['message' => 'Could not approve that request — nothing was changed.', 'type' => 'danger'];
    }
}

/**
 * Deny one request by id. Marked Denied rather than deleted — the JSON queue
 * simply lost dismissed requests, so there was no record that anyone had asked.
 *
 * @return array{message:string,type:string}
 */
function dismissPartnerContactRequest(PDO $db, int $requestId, string $reviewedBy): array
{
    $stmt = $db->prepare(
        "UPDATE access_requests
            SET status = 'Denied', reviewed_by = ?, reviewed_at = datetime('now', 'localtime')
          WHERE id = ? AND kind = 'partner_contact' AND status = 'Pending'"
    );
    $stmt->execute([$reviewedBy, $requestId]);

    if ($stmt->rowCount() === 0) {
        return ['message' => 'That request is no longer pending.', 'type' => 'warning'];
    }

    return ['message' => 'Request dismissed.', 'type' => 'success'];
}

/**
 * Resolve an IDIR to a `people` row id, creating a partner account if there is
 * none. Returns null when the IDIR is unusable.
 *
 * Shared by createLinkedPartnerContact() and updatePartnerContact() so both
 * halves of "a contact always points at a person" use the same rule. An existing
 * person is returned untouched — never rewritten, never demoted (#453 phase 4).
 *
 * @param array{name?:string,email?:string,title?:string} $profile Used only when creating.
 */
function resolveOrCreatePartnerPerson(PDO $db, string $idir, array $profile): ?int
{
    $idir = strtolower(trim($idir));
    $name = sanitizeText(trim((string)($profile['name'] ?? '')));
    $email = trim((string)($profile['email'] ?? ''));
    if (strcasecmp($email, 'unknown@gov.bc.ca') === 0) {
        $email = '';
    }

    if ($name === '') {
        return null;
    }

    // No IDIR means a non-employee contact — a case the schema has always
    // supported (display-only: shown on course.php and partner_view.php, never
    // signs in). Give them an external shell row rather than refusing, so the
    // capability survives AND person_id is still never NULL. A shell has no real
    // IDIR to match REMOTE_USER against, so it grants no access by construction.
    if ($idir === '' || $idir === 'unknown') {
        if (validateEmail($email) === null) {
            return null;
        }
        try {
            return findOrCreateExternalPerson($db, $name, $email, 'partner-contact');
        } catch (\Throwable $e) {
            return null;
        }
    }

    $find = $db->prepare("SELECT id FROM people WHERE idir = ? COLLATE NOCASE");
    $find->execute([$idir]);
    $existing = $find->fetchColumn();
    if ($existing !== false) {
        return (int)$existing;
    }

    $db->prepare(
        "INSERT INTO people (idir, name, email, title, status, role_level, account_type)
         VALUES (?, ?, ?, ?, 'Active', 0, 'partner')"
    )->execute([
        $idir,
        $name,
        $email,
        sanitizeText(trim((string)($profile['title'] ?? ''))),
    ]);

    return (int)$db->lastInsertId();
}

/**
 * Create a partner contact together with the `people` row it points at, in one
 * transaction — or create nothing.
 *
 * This is the fix for the defect that stranded 48 contacts (#453 phase 4). Every
 * writer used to resolve the link with
 *     person_id = (SELECT id FROM people WHERE idir = ? COLLATE NOCASE)
 * which yields NULL when the person is not in `people`. Partner administrators
 * are by definition not Branch staff, so approving one produced a contact row
 * that looked right and granted nothing: LearningHUB authorization INNER JOINs
 * people on person_id, so a NULL is simply no access. The INSERT succeeded and
 * the UI said "Contact added", which is why it went unnoticed for so long.
 *
 * Rules, in priority order:
 *  1. An EXISTING person is linked, never rewritten. Several partner contacts
 *     are Branch staff and one is a super user who contacts three partners —
 *     stamping account_type='partner' over them would demote them out of their
 *     own app.
 *  2. A person who does not exist is created as account_type='partner',
 *     role_level 0, with a lowercased idir.
 *  3. Anything without a usable identity is refused outright. A half-created
 *     row is the exact failure mode this exists to prevent, so it fails loudly
 *     rather than writing a contact that grants nothing.
 *
 * Callers that already hold a resolved person id do not need this.
 *
 * @param array{idir?:string,name?:string,email?:string,title?:string,role?:string} $data
 * @return array{message:string,type:string,contact_id?:int,person_id?:int}
 */
function createLinkedPartnerContact(PDO $db, int $partnerId, array $data): array
{
    if (partnerIsDecommissioned($db, $partnerId)) {
        return ['message' => 'This partner is decommissioned. Administrators must request access to an active partner.', 'type' => 'danger'];
    }

    $idir = strtolower(trim((string)($data['idir'] ?? '')));
    $name = sanitizeText(trim((string)($data['name'] ?? '')));
    $email = trim((string)($data['email'] ?? ''));

    if ($name === '') {
        return ['message' => 'Contact name is required.', 'type' => 'danger'];
    }
    // A placeholder identity is refused outright — those are the legacy import
    // artefacts (#69) that cannot become people rows. A missing IDIR is NOT a
    // placeholder: it means a non-employee contact, handled below via a shell.
    if (isPlaceholderPartnerContact(['idir' => $idir, 'name' => $name, 'email' => $email])) {
        return [
            'message' => 'That looks like a placeholder rather than a real person. Enter a genuine name and email.',
            'type' => 'danger',
        ];
    }
    if ($idir === '' && validateEmail($email) === null) {
        return [
            'message' => 'Enter an IDIR, or an email address for a non-employee contact — '
                . 'without one the contact cannot be linked to a person and would have no access.',
            'type' => 'danger',
        ];
    }

    $ownTransaction = !$db->inTransaction();
    if ($ownTransaction) {
        $db->beginTransaction();
    }

    try {
        $personId = resolveOrCreatePartnerPerson($db, $idir, [
            'name' => $name,
            'email' => $email,
            'title' => $data['title'] ?? '',
        ]);
        if ($personId === null) {
            throw new PDOException('Could not resolve or create a person for IDIR ' . $idir);
        }

        // The edge carries only the relationship: identity is the person's
        // (#453 phase 3b). Any name/email/title supplied here has already been
        // used to create or match that person above.
        $insert = $db->prepare(
            "INSERT INTO partner_contacts (partner_id, person_id, role, added_at)
             VALUES (?, ?, ?, datetime('now', 'localtime'))"
        );
        $insert->execute([
            $partnerId,
            $personId,
            normalizePartnerContactRole($data['role'] ?? ''),
        ]);
        $contactId = (int)$db->lastInsertId();

        if ($ownTransaction) {
            $db->commit();
        }

        return [
            'message' => 'Contact added.',
            'type' => 'success',
            'contact_id' => $contactId,
            'person_id' => $personId,
        ];
    } catch (PDOException $e) {
        if ($ownTransaction && $db->inTransaction()) {
            $db->rollBack();
        }
        app_log('error', 'Linked partner contact create failed', [
            'partner_id' => $partnerId,
            'idir' => $idir,
            'error' => $e->getMessage(),
        ]);
        return [
            'message' => 'Could not add that contact — nothing was saved. Check the IDIR and try again.',
            'type' => 'danger',
        ];
    }
}

/**
 * Insert a new contact for a partner.
 *
 * @param array{name?:string,email?:string,title?:string,role?:string,idir?:string} $data
 * @return array{message:string,type:string}
 */
function addPartnerContact(PDO $db, int $partnerId, array $data): array
{
    // Delegates so there is exactly one path that creates a contact, and it is
    // the one that cannot leave person_id NULL (#453 phase 4).
    return createLinkedPartnerContact($db, $partnerId, $data);
}

/**
 * Update a contact's partner-scoped role.
 *
 * Since #453 phase 3b this edits the RELATIONSHIP only. Name, email, title and
 * IDIR are the person's, live on `people`, and are edited on person_edit.php —
 * writing them through here would let an edit to one partner's contact list
 * rewrite somebody's directory record, including a staff member's.
 *
 * Changing WHO the contact is is retire-then-add, not an update: the two are
 * different relationships and the history should show that.
 *
 * Scoped by partner, so an id from another partner cannot be edited.
 *
 * @param array{role?:string} $data
 * @return array{message:string,type:string}
 */
function updatePartnerContact(PDO $db, int $partnerId, int $contactId, array $data): array
{
    $stmt = $db->prepare(
        "UPDATE partner_contacts SET role = ? WHERE id = ? AND partner_id = ?"
    );
    $stmt->execute([
        normalizePartnerContactRole($data['role'] ?? ''),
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
    if (partnerIsDecommissioned($db, $partnerId)) {
        return ['message' => 'This partner is decommissioned. Administrators must request access to an active partner.', 'type' => 'danger'];
    }

    $stmt = $db->prepare(
        "UPDATE partner_contacts SET retired_at = NULL
          WHERE id = ? AND partner_id = ? AND retired_at IS NOT NULL
            AND NOT EXISTS (SELECT 1 FROM partners WHERE id = partner_contacts.partner_id AND status = 'inactive')
            AND NOT EXISTS (
                SELECT 1 FROM partner_contacts active
                 WHERE active.partner_id = partner_contacts.partner_id
                   AND active.person_id = partner_contacts.person_id
                   AND active.id <> partner_contacts.id
                   AND active.retired_at IS NULL
            )"
    );
    $stmt->execute([$contactId, $partnerId]);

    if ($stmt->rowCount() === 1) {
        return ['message' => 'Contact restored.', 'type' => 'success'];
    }

    $check = $db->prepare(
        "SELECT retired_at,
                EXISTS (
                    SELECT 1 FROM partner_contacts active
                     WHERE active.partner_id = partner_contacts.partner_id
                       AND active.person_id = partner_contacts.person_id
                       AND active.id <> partner_contacts.id
                       AND active.retired_at IS NULL
                ) AS has_active_replacement
           FROM partner_contacts WHERE id = ? AND partner_id = ?"
    );
    $check->execute([$contactId, $partnerId]);
    $contact = $check->fetch(PDO::FETCH_ASSOC);

    if ($contact === false) {
        return ['message' => 'Contact not found.', 'type' => 'danger'];
    }
    if ($contact['retired_at'] === null) {
        return ['message' => 'That contact is already active.', 'type' => 'warning'];
    }
    if ((int)$contact['has_active_replacement'] === 1) {
        return [
            'message' => 'This person already has an active contact record for this partner.',
            'type' => 'warning',
        ];
    }

    return ['message' => 'Contact could not be restored.', 'type' => 'danger'];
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
        // access_requests.partner_id became a foreign key in #453 phase 4, so any
        // request history — Pending, Approved or Denied — blocks the partner
        // delete with "FOREIGN KEY constraint failed" unless it goes first.
        // Scoped to partner_contact rows: staff onboarding requests carry a NULL
        // partner_id and are nothing to do with this partner.
        $db->prepare("DELETE FROM access_requests WHERE kind = 'partner_contact' AND partner_id = ?")
           ->execute([$id]);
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

/**
 * Latest recorded decommissioning, used on inactive partner detail pages.
 * Prefer the explicit migration event. For migrations predating that event,
 * recover the successor only from course changes matching the actual inactive
 * audit event's timestamp and actor. Never guess from today's alias mapping.
 *
 * @return array<string, mixed>|null
 */
function partnerDecommissionDetails(PDO $db, int $partnerId): ?array
{
    $stmt = $db->prepare(
        "SELECT id, created_at, actor, context_json, event_type
           FROM audit_log
          WHERE entity_type = 'partners' AND entity_id = ?
            AND (event_type = 'partners.decommissioned'
                 OR json_extract(CASE WHEN json_valid(changes_json) THEN changes_json ELSE '{}' END, '$.status.new') = 'inactive')
          ORDER BY id DESC LIMIT 1"
    );
    $stmt->execute([(string)$partnerId]);
    $event = $stmt->fetch(PDO::FETCH_ASSOC);
    if ($event === false) {
        return null;
    }

    $context = json_decode((string)($event['context_json'] ?? '{}'), true) ?: [];
    $successorId = $context['successor_partner_id'] ?? null;
    $successorName = $context['successor_partner_name'] ?? null;
    $coursesMoved = $context['courses_moved'] ?? null;
    $recovered = false;
    if ($event['event_type'] !== 'partners.decommissioned'
        && $db->query("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = 'course_partner_history'")->fetchColumn()
    ) {
        $history = $db->prepare(
            'SELECT to_partner_id, to_partner_name, COUNT(*) AS courses_moved
               FROM course_partner_history
              WHERE from_partner_id = ? AND changed_at = ? AND changed_by = ?
                AND NOT EXISTS (
                    SELECT 1 FROM audit_log
                     WHERE entity_type = \'partners\' AND entity_id = ? AND event_type = \'partners.decommissioned\'
                )
              GROUP BY to_partner_id, to_partner_name'
        );
        $history->execute([$partnerId, $event['created_at'], $event['actor'], (string)$partnerId]);
        $matches = $history->fetchAll(PDO::FETCH_ASSOC);
        if (count($matches) === 1) {
            $successorId = $matches[0]['to_partner_id'];
            $successorName = $matches[0]['to_partner_name'];
            $coursesMoved = (int)$matches[0]['courses_moved'];
            $recovered = true;
        }
    }

    $successor = $db->prepare('SELECT id FROM partners WHERE id = ?');
    $successor->execute([$successorId]);
    $successorExists = $successor->fetchColumn() !== false;
    $person = $db->prepare('SELECT idir, name, preferred_name, last_name FROM people WHERE idir = ? COLLATE NOCASE');
    $person->execute([$event['actor']]);
    $actor = $person->fetch(PDO::FETCH_ASSOC);

    return [
        'decommissioned_at' => $event['created_at'],
        'actor' => $event['actor'],
        'actor_name' => $actor === false ? null : partnerContactDisplayName($actor),
        'actor_idir' => $actor === false ? null : $actor['idir'],
        'successor_id' => $successorExists ? (int)$successorId : null,
        'successor_name' => $successorName,
        'courses_moved' => $coursesMoved,
        'recovered_from_course_history' => $recovered,
    ];
}
