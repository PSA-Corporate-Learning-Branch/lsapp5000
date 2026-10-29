<?php

require_once __DIR__ . '/../partner_migration_service.php';

/** @return list<array<string, mixed>> */
function coursePartnerHistoryLoad(PDO $db, string $courseId): array
{
    // Course pages remain available during a rolling deployment of the schema.
    if (!partnerHistoryReady($db)) {
        return [];
    }
    $stmt = $db->prepare('SELECT * FROM course_partner_history WHERE course_id = ? ORDER BY id DESC');
    $stmt->execute([$courseId]);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

/** @param list<array<string, mixed>> $history */
function coursePartnerHistoryRender(array $history, string $base): void
{
    if ($history === []) {
        return;
    }
    $e = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES);
    ?>
<details class="border rounded p-2 mb-3 small" data-pf-anchor="course-partner-history">
    <summary class="fw-semibold">Partner assignment history (<?= count($history) ?>)</summary>
    <p class="text-body-secondary mt-2">Recorded assignment changes, newest first. Names reflect the time of each change.</p>
    <ol class="list-unstyled mb-0">
        <?php foreach ($history as $entry) : ?>
        <li class="border-top py-2">
            <div>
                <?php if ($entry['from_partner_id'] !== null) : ?>
                    <a href="<?= $base ?>/partner_view.php?id=<?= (int)$entry['from_partner_id'] ?>"><?= $e((string)$entry['from_partner_name']) ?></a>
                <?php else : ?>
                    <?= $e((string)($entry['from_partner_name'] ?? 'Unassigned')) ?>
                <?php endif; ?>
                <span class="text-body-secondary">&rarr;</span>
                <?php if ($entry['to_partner_id'] !== null) : ?>
                    <a href="<?= $base ?>/partner_view.php?id=<?= (int)$entry['to_partner_id'] ?>"><?= $e((string)$entry['to_partner_name']) ?></a>
                <?php else : ?>
                    <?= $e((string)($entry['to_partner_name'] ?? 'Unassigned')) ?>
                <?php endif; ?>
            </div>
            <div class="text-body-secondary mt-1">
                <?= $e((string)$entry['changed_at']) ?> &middot; <?= $e((string)$entry['changed_by']) ?>
            </div>
        </li>
        <?php endforeach; ?>
    </ol>
</details>
    <?php
}
