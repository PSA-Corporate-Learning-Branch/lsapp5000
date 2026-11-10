<?php

/** Optional notices to people whose partner access is retired by a migration. */

require_once __DIR__ . '/partner_service.php';

/**
 * Capture recipients before contact memberships are retired. Every active
 * membership grants dashboard access, regardless of its legacy role label.
 *
 * @param list<array<string, mixed>> $sources
 * @return array<string, mixed>
 */
function partnerMigrationNotifications(array $sources, int $targetId, bool $enabled): array
{
    $notifications = [
        'enabled' => $enabled,
        'dashboard_url' => absoluteUrl(LEARNINGHUB_BASE_PATH . '/partners/dashboard.php?partnerid=' . $targetId),
        'recipients' => [],
        'skipped' => [],
    ];
    if (!$enabled) {
        return $notifications;
    }

    $people = [];
    foreach ($sources as $source) {
        foreach ($source['contacts'] as $contact) {
            $key = $contact['person_id'] !== null ? 'person-' . $contact['person_id'] : 'contact-' . $contact['id'];
            if (!isset($people[$key])) {
                $people[$key] = [
                    'person_id' => $contact['person_id'],
                    'name' => partnerContactDisplayName($contact) ?: 'Contact #' . $contact['id'],
                    'email' => trim((string)($contact['email'] ?? '')),
                    'source_partners' => [],
                ];
            }
            $people[$key]['source_partners'][(int)$source['partner']['id']] = [
                'id' => (int)$source['partner']['id'],
                'name' => $source['partner']['name'],
            ];
        }
    }

    foreach ($people as $person) {
        $person['source_partners'] = array_values($person['source_partners']);
        if (filter_var($person['email'], FILTER_VALIDATE_EMAIL) === false) {
            $person['reason'] = $person['email'] === '' ? 'No email address recorded' : 'Invalid email address';
            $notifications['skipped'][] = $person;
        } else {
            $notifications['recipients'][] = $person;
        }
    }

    return $notifications;
}

/**
 * Render the same personalized message for review and for queued delivery.
 *
 * @param array<string, mixed> $recipient
 * @return array{subject: string, body_text: string, body_html: string}
 */
function partnerMigrationAdminEmail(array $recipient, string $targetName, string $dashboardUrl): array
{
    $partnerNames = implode('; ', array_column($recipient['source_partners'], 'name'));
    $multiple = count($recipient['source_partners']) > 1;
    $partnerLabel = $multiple ? 'Corporate Learning Partners' : 'Corporate Learning Partner';
    $verb = $multiple ? 'have' : 'has';
    $greeting = 'Hello, ' . $recipient['name'] . ',';
    $announcement = "The {$partnerLabel} {$partnerNames} that you were associated with {$verb} been merged with {$targetName}.";
    $access = 'Your admin access has been turned off.';
    $thanks = 'Thank you for your service.';
    $e = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

    return [
        'subject' => 'Your Corporate Learning Partner has merged with ' . $targetName,
        'body_text' => $greeting . "\n\n" . $announcement . "\n\n" . $access . "\n\n"
            . 'If you are an admin for the new partner, please visit its dashboard and re-request access: '
            . $dashboardUrl . "\n\n" . $thanks . "\n\nSincerely,\nCorporate Learning Branch",
        'body_html' => '<p>' . $e($greeting) . "</p>\n"
            . '<p>' . $e($announcement) . "</p>\n"
            . '<p>' . $e($access) . "</p>\n"
            . '<p>If you are an admin for the new partner, please <a href="' . $e($dashboardUrl)
            . '">visit its dashboard</a> and re-request access.</p>' . "\n"
            . '<p>' . $e($thanks) . "</p>\n"
            . "<p>Sincerely,<br>\nCorporate Learning Branch</p>",
    ];
}

/**
 * Queue inside the migration transaction so a failed migration leaves no mail
 * to deliver. Queue errors propagate to roll back the complete operation.
 *
 * @param array<string, mixed> $plan
 */
function queuePartnerMigrationNotifications(PDO $migrationDb, array $plan, Actor $actor): int
{
    $notifications = $plan['admin_notifications'];
    if (!$notifications['enabled'] || $notifications['recipients'] === []) {
        return 0;
    }
    require_once __DIR__ . '/email_service.php';
    foreach ($notifications['recipients'] as $recipient) {
        $message = partnerMigrationAdminEmail($recipient, $plan['target']['name'], $notifications['dashboard_url']);
        queueEmail($migrationDb, $recipient['email'], $recipient['name'], $message['subject'], $message['body_text'], $message['body_html'], json_encode([
            'event_trigger' => 'partners.admin_retired',
            'person_id' => $recipient['person_id'],
            'source_partner_ids' => array_column($recipient['source_partners'], 'id'),
            'target_partner_id' => (int)$plan['target']['id'],
            'initiated_by' => $actor->idir,
        ], JSON_THROW_ON_ERROR));
    }
    return count($notifications['recipients']);
}
