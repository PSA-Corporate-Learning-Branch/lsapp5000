<?php

/** Bulk learning-partner reassignment, including import aliases and development credit. */

require_once __DIR__ . '/actor.php';
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/partner_migration_report.php';
require_once __DIR__ . '/partner_migration_notifications.php';

function partnerHistoryReady(PDO $db): bool
{
    return (int)$db->query(
        "SELECT COUNT(*) FROM sqlite_master
          WHERE (type = 'table' AND name = 'course_partner_history')
             OR (type = 'trigger' AND name = 'course_partner_assignment_history')"
    )->fetchColumn() === 2;
}

function partnerDecommissionAccessReady(PDO $db): bool
{
    return (int)$db->query(
        "SELECT COUNT(*) FROM sqlite_master WHERE type = 'trigger' AND name IN (
            'partner_decommission_retire_contacts',
            'partner_contacts_reject_inactive_insert',
            'partner_contacts_reject_inactive_restore'
        )"
    )->fetchColumn() === 3;
}

/** @return list<array<string, mixed>> */
function partnerMigrationOptions(PDO $db, bool $includeNonActive = false): array
{
    return $db->query(
        "SELECT p.*, COUNT(c.course_id) AS course_count,
                SUM(CASE WHEN c.platform = 'PSA Learning System' THEN 1 ELSE 0 END) AS psals_count
           FROM partners p
           LEFT JOIN courses c ON c.learninghub_partner_id = p.id
          " . ($includeNonActive ? '' : "WHERE p.status = 'active'") . "
          GROUP BY p.id ORDER BY p.name COLLATE NOCASE, p.id"
    )->fetchAll(PDO::FETCH_ASSOC);
}

/**
 * @param array<mixed> $values
 * @return list<int>
 */
function partnerMigrationIds(array $values): array
{
    $ids = [];
    foreach ($values as $value) {
        $id = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($id === false) {
            throw new InvalidArgumentException('Choose valid partners from the list.');
        }
        $ids[] = $id;
    }
    $ids = array_values(array_unique($ids));
    sort($ids);
    return $ids;
}

/**
 * Read-only review, also rebuilt inside the write transaction before applying.
 * Includes the actual course identities, not only counts, so an incoming course
 * or an edit after review requires another review. No preview is stored in a URL.
 *
 * @param array<mixed> $sourceIds
 * @param array<mixed> $developmentIds Source partners to retain as development partners.
 * @return array<string, mixed>
 */
function previewPartnerMigration(PDO $db, array $sourceIds, int $targetId, array $developmentIds, bool $notifyAdmins = false): array
{
    if (!partnerHistoryReady($db)) {
        throw new RuntimeException('Partner assignment history must be installed before migrating courses.');
    }
    if (!partnerDecommissionAccessReady($db)) {
        throw new RuntimeException('Partner contact retirement must be installed before migrating courses.');
    }
    $sourceIds = partnerMigrationIds($sourceIds);
    $developmentIds = partnerMigrationIds($developmentIds);
    if ($sourceIds === []) {
        throw new InvalidArgumentException('Select at least one partner to move courses from.');
    }
    if (in_array($targetId, $sourceIds, true)) {
        throw new InvalidArgumentException('The destination cannot also be a source partner.');
    }
    if (array_diff($developmentIds, $sourceIds) !== []) {
        throw new InvalidArgumentException('Select the source partner before keeping it as a development partner.');
    }

    $partners = [];
    foreach (partnerMigrationOptions($db, true) as $partner) {
        $partners[(int)$partner['id']] = $partner;
    }
    $target = $partners[$targetId] ?? null;
    if ($target === null || $target['status'] !== 'active') {
        throw new InvalidArgumentException('Choose an active destination partner.');
    }
    foreach ($sourceIds as $id) {
        if (!isset($partners[$id])) {
            throw new InvalidArgumentException('A selected partner no longer exists. Review your selection.');
        }
    }

    $normalize = static fn (string $name): string => mb_strtolower(trim($name));
    $aliases = $db->query('SELECT * FROM partner_aliases ORDER BY alias')->fetchAll(PDO::FETCH_ASSOC);
    $aliasNames = [];
    foreach ($aliases as $alias) {
        if (in_array((int)$alias['partner_id'], $sourceIds, true)) {
            $aliasNames[] = (string)$alias['alias'];
        }
    }
    foreach ($sourceIds as $id) {
        $aliasNames[] = (string)$partners[$id]['name'];
    }
    $aliasNames = array_values(array_unique($aliasNames));
    sort($aliasNames);
    $normalizedAliases = array_map($normalize, $aliasNames);
    $allowedIds = [...$sourceIds, $targetId];
    $affectedAliases = [];
    foreach ($aliases as $alias) {
        if (in_array($normalize((string)$alias['alias']), $normalizedAliases, true)) {
            if (!in_array((int)$alias['partner_id'], $allowedIds, true)) {
                throw new InvalidArgumentException('The alias "' . $alias['alias'] . '" belongs to another partner. Resolve it in Aliases first.');
            }
            $affectedAliases[] = $alias;
            $aliasNames[] = (string)$alias['alias'];
        }
    }
    foreach ($partners as $id => $partner) {
        if (!in_array($id, $allowedIds, true) && in_array($normalize((string)$partner['name']), $normalizedAliases, true)) {
            throw new InvalidArgumentException('The name "' . $partner['name'] . '" would redirect another partner. Resolve the duplicate name first.');
        }
    }
    $aliasNames = array_values(array_unique($aliasNames));
    sort($aliasNames);

    $developmentPartners = $db->query('SELECT * FROM development_partners ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
    $courseQuery = $db->prepare(
        "SELECT course_id, course_name, status, hub_published, modified_at,
                platform, item_code, elm_course_id, hub_include_sync,
                CASE WHEN status = 'Active' AND hub_published = 1
                     AND (hub_expires_at IS NULL OR hub_expires_at = '' OR DATE(hub_expires_at) > DATE('now'))
                     AND (effective_date IS NULL OR effective_date = '' OR DATE(effective_date) IS NULL OR DATE(effective_date) <= DATE('now'))
                     THEN 1 ELSE 0 END AS on_hub
           FROM courses WHERE learninghub_partner_id = ? ORDER BY course_id"
    );
    $sources = [];
    $courseCount = 0;
    $hubCount = 0;
    $contactCount = 0;
    $psalsCourses = [];
    $contactQuery = $db->prepare(
        'SELECT pc.id, pc.person_id, pc.role, pe.name, pe.preferred_name, pe.last_name, pe.idir, pe.email
           FROM partner_contacts pc LEFT JOIN people pe ON pe.id = pc.person_id
          WHERE pc.partner_id = ? AND pc.retired_at IS NULL ORDER BY pc.id'
    );
    foreach ($sourceIds as $id) {
        $partner = $partners[$id];
        $courseQuery->execute([$id]);
        $courses = $courseQuery->fetchAll(PDO::FETCH_ASSOC);
        foreach ($courses as $course) {
            if ($course['platform'] === 'PSA Learning System') {
                $psalsCourses[] = [
                    'course_id' => $course['course_id'],
                    'course_name' => $course['course_name'],
                    'status' => $course['status'],
                    'item_code' => $course['item_code'],
                    'elm_course_id' => $course['elm_course_id'],
                    'hub_include_sync' => (int)$course['hub_include_sync'],
                    'source_partner_id' => $id,
                    'source_partner_name' => $partner['name'],
                ];
            }
        }
        $contactQuery->execute([$id]);
        $contacts = $contactQuery->fetchAll(PDO::FETCH_ASSOC);
        $keepDevelopment = in_array($id, $developmentIds, true);
        $developmentPartner = null;
        if ($keepDevelopment) {
            $matches = array_values(array_filter(
                $developmentPartners,
                static fn (array $dp): bool => $normalize((string)$dp['name']) === $normalize((string)$partner['name'])
            ));
            if (count($matches) > 1) {
                throw new InvalidArgumentException('More than one development partner is named "' . $partner['name'] . '". Resolve the duplicate first.');
            }
            $developmentPartner = $matches[0] ?? null;
        }
        $sourceHubCount = array_sum(array_column($courses, 'on_hub'));
        $sources[] = [
            'partner' => $partner,
            'courses' => $courses,
            'contacts' => $contacts,
            'hub_count' => $sourceHubCount,
            'keep_development' => $keepDevelopment,
            'development_partner' => $developmentPartner,
        ];
        $courseCount += count($courses);
        $hubCount += $sourceHubCount;
        $contactCount += count($contacts);
    }

    return [
        'target' => $target,
        'source_ids' => $sourceIds,
        'development_ids' => $developmentIds,
        'sources' => $sources,
        'aliases' => $affectedAliases,
        'alias_names' => $aliasNames,
        'course_count' => $courseCount,
        'hub_count' => $hubCount,
        'contact_count' => $contactCount,
        'psals_courses' => $psalsCourses,
        'admin_notifications' => partnerMigrationNotifications($sources, $targetId, $notifyAdmins),
    ];
}

/** @param array<string, mixed> $plan */
function partnerMigrationReviewToken(array $plan, string $sessionKey): string
{
    return hash_hmac('sha256', json_encode($plan, JSON_THROW_ON_ERROR), $sessionKey);
}

/**
 * Apply a reviewed migration atomically. Source contacts are retired by the
 * partner lifecycle trigger; no access is granted on the destination.
 *
 * @param array<mixed> $sourceIds
 * @param array<mixed> $developmentIds
 * @return array{message: string, type: string, report_id?: int}
 */
function migratePartnerCourses(
    PDO $db,
    Actor $actor,
    array $sourceIds,
    int $targetId,
    array $developmentIds,
    string $reviewToken,
    string $sessionKey,
    bool $notifyAdmins = false
): array {
    if (!$actor->isAdmin()) {
        return ['message' => 'Only administrators can migrate partner courses.', 'type' => 'danger'];
    }
    // This operation owns its transaction, including its review and history.
    if ($db->inTransaction()) {
        throw new LogicException('Partner migration requires its own transaction.');
    }
    try {
        $db->beginTransaction();
        $plan = previewPartnerMigration($db, $sourceIds, $targetId, $developmentIds, $notifyAdmins);
        if (!hash_equals(partnerMigrationReviewToken($plan, $sessionKey), $reviewToken)) {
            throw new InvalidArgumentException('The selection or its data changed since review. Review the migration again before moving courses.');
        }

        $move = $db->prepare(
            "UPDATE courses SET learninghub_partner_id = ?, modified_at = datetime('now', 'localtime'), modified_by_person_id = ?
              WHERE learninghub_partner_id = ?"
        );
        $retire = $db->prepare("UPDATE partners SET status = 'inactive' WHERE id = ?");
        $recordDecommission = $db->prepare(
            "INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
             VALUES ('partners.decommissioned', 'partners', ?, 'decommission', ?, audit_ip(), ?)"
        );
        $linkDevelopment = $db->prepare(
            'INSERT INTO courses_development_partners (course_id, development_partner_id)
             SELECT course_id, ? FROM courses WHERE learninghub_partner_id = ?
             ON CONFLICT(course_id, development_partner_id) DO NOTHING'
        );
        foreach ($plan['sources'] as $source) {
            $partner = $source['partner'];
            if ($source['keep_development']) {
                if ($source['development_partner'] !== null) {
                    $developmentId = (int)$source['development_partner']['id'];
                    $db->prepare("UPDATE development_partners SET status = 'active' WHERE id = ?")->execute([$developmentId]);
                } else {
                    $db->prepare(
                        "INSERT INTO development_partners (name, description, url, status, type)
                         VALUES (?, ?, ?, 'active', 'development')"
                    )->execute([
                        sanitizeText((string)$partner['name']),
                        sanitizeText((string)($partner['description'] ?? '')),
                        $partner['link'],
                    ]);
                    $developmentId = (int)$db->lastInsertId();
                }
                $linkDevelopment->execute([$developmentId, $partner['id']]);
            }
            // The assignment-history trigger records every course's old/new partner.
            $move->execute([$targetId, $actor->personId, $partner['id']]);
            $retire->execute([$partner['id']]);
            // Record the partner transition explicitly, even when it has no courses.
            $recordDecommission->execute([
                (string)$partner['id'],
                $actor->idir,
                json_encode([
                    'partner_name' => $partner['name'],
                    'successor_partner_id' => $targetId,
                    'successor_partner_name' => $plan['target']['name'],
                    'courses_moved' => count($source['courses']),
                    'contacts_retired' => count($source['contacts']),
                ], JSON_THROW_ON_ERROR),
            ]);
        }

        $alias = $db->prepare(
            "INSERT INTO partner_aliases (alias, partner_id, source)
             VALUES (?, ?, 'partner_migration')
             ON CONFLICT(alias) DO UPDATE SET partner_id = excluded.partner_id"
        );
        foreach ($plan['alias_names'] as $name) {
            $alias->execute([$name, $targetId]);
        }
        $emailsQueued = queuePartnerMigrationNotifications($db, $plan, $actor);
        // Keep the ELM handoff available after ownership has moved. This
        // snapshot belongs to the same transaction as the migration itself.
        $db->prepare(
            "INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
             VALUES ('partners.courses_migrated', 'partners', ?, 'migrate', ?, audit_ip(), ?)"
        )->execute([
            (string)$targetId,
            $actor->idir,
            json_encode(partnerMigrationChecklist($plan), JSON_THROW_ON_ERROR),
        ]);
        $reportId = (int)$db->lastInsertId();
        $db->commit();
        unset($GLOBALS['__partner_resolver_cache']);

        return [
            'message' => $plan['course_count'] . ' courses moved to ' . $plan['target']['name'] . '. '
                . count($plan['sources']) . ' source partners decommissioned. Partner history saved. '
                . $plan['contact_count'] . ' contact memberships retired; administrators must request access to the destination. '
                . ($notifyAdmins ? $emailsQueued . ' admin emails queued. '
                    . (count($plan['admin_notifications']['skipped']) > 0
                        ? count($plan['admin_notifications']['skipped']) . ' people could not be emailed; see the migration receipt. ' : '') : '')
                . 'LearningHUB will reflect the changes after the next feed publish and WordPress sync.',
            'type' => 'success',
            'report_id' => $reportId,
        ];
    } catch (Throwable $e) {
        // PDO state changed after the guard above; PHPStan caches the earlier result.
        if ($db->inTransaction()) { // @phpstan-ignore if.alwaysFalse
            $db->rollBack();
        }
        if ($e instanceof InvalidArgumentException) {
            return ['message' => $e->getMessage(), 'type' => 'warning'];
        }
        app_log('error', 'Partner migration failed', ['error' => $e->getMessage()]);
        return ['message' => 'The migration could not be completed. Nothing was changed. Please review and try again.', 'type' => 'danger'];
    }
}
