<?php

/**
 * Shared tab navigation for the partners admin area (super-only pages).
 *
 * Expects in scope:
 *   $db                PDO      main database connection
 *   $base              string   APP_BASE_PATH
 *   $activePartnersTab string   'partners' | 'courses' | 'requests' | 'aliases'
 *
 * Badge counts are queried here so every page in the area shows the same
 * numbers regardless of what data it loads for its own content.
 */

$tabPendingCourseCount = (int)$db->query("
    SELECT COUNT(*)
    FROM courses c
    JOIN partners p ON c.learninghub_partner_id = p.id
    WHERE c.status IN ('Request', 'Requested')
      AND c.platform != 'PSA Learning System'
      AND p.name != 'PSA Corporate Learning Branch'
")->fetchColumn();

$tabPendingRequestCount = (int)$db->query("SELECT COUNT(*) FROM partners WHERE status = 'requested'")->fetchColumn();

$tabContactRequestCount = 0;
$tabContactRequestsFile = STORAGE_DIR . 'partner_contact_requests.json';
if (is_file($tabContactRequestsFile)) {
    $tabContactRequestsDecoded = json_decode((string)file_get_contents($tabContactRequestsFile), true);
    $tabContactRequestCount = is_array($tabContactRequestsDecoded) ? count($tabContactRequestsDecoded) : 0;
}
$tabRequestBadge = $tabPendingRequestCount + $tabContactRequestCount;
?>
<ul class="nav nav-tabs mb-4">
    <li class="nav-item">
        <a class="nav-link <?= $activePartnersTab === 'partners' ? 'active' : '' ?>" href="<?= $base ?>/partners/?tab=partners">Partners</a>
    </li>
    <li class="nav-item">
        <a class="nav-link <?= $activePartnersTab === 'courses' ? 'active' : '' ?>" href="<?= $base ?>/partners/?tab=courses">
            Course Submissions
            <?php if ($tabPendingCourseCount > 0) : ?>
                <span class="badge bg-warning-subtle text-warning-emphasis"><?= $tabPendingCourseCount ?></span>
            <?php endif; ?>
        </a>
    </li>
    <li class="nav-item">
        <a class="nav-link <?= $activePartnersTab === 'requests' ? 'active' : '' ?>" href="<?= $base ?>/partners/?tab=requests">
            Requests
            <?php if ($tabRequestBadge > 0) : ?>
                <span class="badge bg-warning-subtle text-warning-emphasis"><?= $tabRequestBadge ?></span>
            <?php endif; ?>
        </a>
    </li>
    <li class="nav-item">
        <a class="nav-link <?= $activePartnersTab === 'aliases' ? 'active' : '' ?>" href="<?= $base ?>/partners/aliases.php">Aliases</a>
    </li>
</ul>
