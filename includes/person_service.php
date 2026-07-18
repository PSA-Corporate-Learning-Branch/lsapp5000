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

    $stmt = $db->prepare("SELECT idir FROM people WHERE id = ?");
    $stmt->execute([$personId]);
    $oldIdir = $stmt->fetchColumn();
    if ($oldIdir === false) {
        return ['message' => 'Person not found.', 'type' => 'danger'];
    }

    if (strcasecmp((string)$oldIdir, $newIdir) === 0) {
        return ['message' => 'New IDIR is the same as the current one.', 'type' => 'danger'];
    }

    $dupStmt = $db->prepare("SELECT id FROM people WHERE idir = ? COLLATE NOCASE AND id <> ?");
    $dupStmt->execute([$newIdir, $personId]);
    if ($dupStmt->fetchColumn() !== false) {
        return ['message' => 'That IDIR is already in use.', 'type' => 'danger'];
    }

    $db->beginTransaction();
    try {
        $update = $db->prepare("UPDATE people SET idir = ? WHERE id = ?");
        $update->execute([$newIdir, $personId]);

        // All courses/classes person columns are now *_person_id FKs (rename-immune
        // by design). partner_contacts.idir is the only remaining denormalized IDIR
        // copy; it's gated on issue #78 phase 5.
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

/**
 * Create a person record directly — the admin "Add Person" flow (#281).
 *
 * LSApp is self-serve (onboarding creates people on first login), so this
 * covers the people who haven't logged in yet: new hires being set up ahead
 * of time, facilitators, and external partners.
 *
 * Modes:
 *  - internal: IDIR-keyed BCPS staff. The form is the state — submitted
 *    name/email/title win — but a fresh server-side directory lookup fills any
 *    blanks and always owns the structural columns (first/last, levels, team,
 *    guid). last_audited_at is stamped only when the directory answered, so a
 *    person added ahead of the directory stays unaudited until the nightly
 *    people-audit reconciles them. Queues the account.created emails
 *    (welcome + admin notify), matching the access-approval flow.
 *  - external: name+email shell via the picker's findOrCreateExternalPerson()
 *    (email-deduped, generated ext- IDIR). No account.created email — there is
 *    no IDIR login story to welcome them to.
 *
 * @param array{mode?:string, idir?:string, name?:string, email?:string, title?:string} $input
 * @param callable(string):(array<string,mixed>|null)|null $lookup demographic lookup, injectable for tests (defaults to queryDemographicAPI)
 * @return array{type:string, message:string, person_id?:int, idir?:string, existing?:bool}
 */
function createPerson(PDO $db, array $input, string $createdBy, ?callable $lookup = null): array
{
    $mode = ($input['mode'] ?? 'internal') === 'external' ? 'external' : 'internal';
    $name = sanitizeText((string)($input['name'] ?? ''));
    $emailInput = trim((string)($input['email'] ?? ''));
    $title = sanitizeText((string)($input['title'] ?? ''));

    if ($mode === 'external') {
        if (!function_exists('findOrCreateExternalPerson')) {
            require_once __DIR__ . '/people_picker_service.php';
        }
        $email = validateEmail($emailInput);
        if ($name === '' || $email === null) {
            return ['message' => 'External people need a name and a valid email address.', 'type' => 'danger'];
        }

        $existingStmt = $db->prepare("SELECT id FROM people WHERE email = ? COLLATE NOCASE ORDER BY is_external, id LIMIT 1");
        $existingStmt->execute([$email]);
        $existingId = $existingStmt->fetchColumn();

        try {
            $personId = findOrCreateExternalPerson($db, $name, $email, $createdBy);
        } catch (InvalidArgumentException $e) {
            return ['message' => $e->getMessage(), 'type' => 'danger'];
        }

        $idirStmt = $db->prepare("SELECT idir FROM people WHERE id = ?");
        $idirStmt->execute([$personId]);
        $idir = (string)$idirStmt->fetchColumn();

        if ($existingId !== false) {
            return [
                'message' => "A person with that email already exists — showing their profile.",
                'type' => 'warning',
                'person_id' => (int)$existingId,
                'idir' => $idir,
                'existing' => true,
            ];
        }
        return [
            'message' => htmlspecialchars($name) . ' added as an external person.',
            'type' => 'success',
            'person_id' => $personId,
            'idir' => $idir,
        ];
    }

    // ----- Internal (IDIR-keyed) -----

    $idir = trim((string)($input['idir'] ?? ''));
    if ($idir === '' || !preg_match('/^[A-Za-z0-9._-]+$/', $idir)) {
        return ['message' => 'A valid IDIR is required (letters, digits, dot, underscore, or hyphen).', 'type' => 'danger'];
    }

    $dupStmt = $db->prepare("SELECT id, idir, name FROM people WHERE idir = ? COLLATE NOCASE LIMIT 1");
    $dupStmt->execute([$idir]);
    $existing = $dupStmt->fetch(PDO::FETCH_ASSOC);
    if ($existing) {
        return [
            'message' => htmlspecialchars((string)$existing['name']) . " ({$existing['idir']}) already exists — showing their profile.",
            'type' => 'warning',
            'person_id' => (int)$existing['id'],
            'idir' => (string)$existing['idir'],
            'existing' => true,
        ];
    }

    if (!function_exists('queryDemographicAPI')) {
        require_once __DIR__ . '/demographic_client.php';
    }
    if (!function_exists('buildOnboardingProfile')) {
        require_once __DIR__ . '/onboarding_helpers.php';
    }

    $lookup ??= 'queryDemographicAPI';
    $record = $lookup($idir);
    $profile = $record !== null ? buildOnboardingProfile($idir, $record) : null;

    // Form values win; the directory fills blanks (covers the no-JS path where
    // the admin never pressed "Look up") and owns the structural columns.
    if ($profile !== null) {
        $name = $name !== '' ? $name : $profile['name'];
        $emailInput = $emailInput !== '' ? $emailInput : $profile['email'];
        $title = $title !== '' ? $title : $profile['title'];
    }

    if ($name === '') {
        return [
            'message' => $record === null
                ? 'The employee directory has no record for that IDIR yet — enter at least a name to add them manually.'
                : 'Name is required.',
            'type' => 'danger',
        ];
    }

    $email = '';
    if ($emailInput !== '') {
        $validEmail = validateEmail($emailInput);
        if ($validEmail === null) {
            return ['message' => 'That email address is not valid.', 'type' => 'danger'];
        }
        $email = $validEmail;
    }

    $branch = $profile['branch'] ?? '';
    $role = $branch !== '' ? resolveTeamFromBranch($branch, null, $db) : null;

    try {
        $stmt = $db->prepare("
            INSERT INTO people (idir, name, first_name, last_name, email, title, status, super, role, level1_program, level2_division, level3_branch, guid, last_audited_at)
            VALUES (:idir, :name, :first_name, :last_name, :email, :title, 'Active', '0', :role, :l1_program, :l2_division, :branch, :guid, :audited_at)
        ");
        $stmt->execute([
            ':idir' => $idir,
            ':name' => $name,
            ':first_name' => $profile['first_name'] ?? null,
            ':last_name' => $profile['last_name'] ?? null,
            ':email' => $email !== '' ? $email : null,
            ':title' => $title !== '' ? $title : null,
            ':role' => $role,
            ':l1_program' => $profile['level1_program'] ?? null,
            ':l2_division' => $profile['division'] ?? null,
            ':branch' => $branch !== '' ? $branch : null,
            ':guid' => ($profile['guid'] ?? '') !== '' ? $profile['guid'] : null,
            ':audited_at' => $profile !== null ? date('Y-m-d H:i:s') : null,
        ]);
        $personId = (int)$db->lastInsertId();
    } catch (Throwable $e) {
        return ['message' => 'Failed to add the person: ' . $e->getMessage(), 'type' => 'danger'];
    }

    // account.created — same event the access-approval flow fires. The welcome
    // template targets the submitter, so with no email it skips gracefully;
    // the admin-notify template still goes. Email is a side-effect, never a
    // blocker: failures are logged by the email service, not surfaced here.
    if (!function_exists('triggerEmailEvent')) {
        require_once __DIR__ . '/email_service.php';
    }
    $appUrl = appAbsoluteBaseUrl();
    triggerEmailEvent('account.created', [
        'user_name' => $name,
        'user_idir' => $idir,
        'user_email' => $email,
        'user_title' => $title,
        'user_division' => $profile['division'] ?? '',
        'user_branch' => $branch,
        'creation_method' => 'Manually added by ' . $createdBy,
        'submitter_email' => $email,
        'profile_url' => $appUrl . 'person.php?id=' . urlencode($idir),
        'app_url' => $appUrl,
    ], ['corporate.learning.admin@gov.bc.ca'], $db);

    $verifiedNote = $profile !== null
        ? ' Details were verified against the employee directory.'
        : ' The employee directory has no record yet — the nightly audit will reconcile them once it does.';

    return [
        'message' => htmlspecialchars($name) . ' has been added.' . $verifiedNote,
        'type' => 'success',
        'person_id' => $personId,
        'idir' => $idir,
    ];
}
