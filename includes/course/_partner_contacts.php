<?php

/**
 * Partner Contacts panel — shown in the Course Team slot of the course.php
 * sidebar when an external learning partner manages the course (#509).
 *
 * Display only. The lookup used to run from inside the markup; identity
 * resolves from `people` (partner_contacts is an edge table, #453 phase 3b),
 * so every contact links to a profile.
 */

require_once __DIR__ . '/../partner_service.php';

/**
 * @return array{partnerName: string, contacts: list<array<string, mixed>>}
 */
function coursePartnerContactsLoad(PDO $db, int $partnerId, string $partnerName): array
{
    return ['partnerName' => $partnerName, 'contacts' => partnerContactsForDisplay($db, $partnerId)];
}

/**
 * @param array{partnerName: string, contacts: list<array<string, mixed>>} $data
 * @param array{base: string} $ctx
 */
function coursePartnerContactsRender(array $data, array $ctx): void
{
    $base = $ctx['base'];
    $e = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES);
    ?>
<div data-pf-anchor="course-partner-contacts">
<h3 class="h6 text-body-secondary mt-3 mb-2">Partner Contacts<?= docInfoIcon('docs/guides/partners.md', 'About Learning Partners') ?></h3>
<p class="text-body-secondary small mb-2">This course is managed by <?= $e($data['partnerName']) ?>, not directly by the Corporate Learning Branch.</p>
    <?php if ($data['contacts']) : ?>
        <?php foreach ($data['contacts'] as $contact) :
            $name = (string)$contact['name'];
            $title = (string)($contact['title'] ?? '');
            $idir = (string)($contact['idir'] ?? '');
            $hasPersonLink = $idir !== '';
            $profileUrl = $e($base . '/person.php?id=' . urlencode($idir));
            ?>
    <div class="mb-2 p-2 bg-body-secondary rounded">
        <div class="d-flex align-items-center gap-2">
            <?php if ($hasPersonLink) : ?>
            <a href="<?= $profileUrl ?>" class="flex-shrink-0" aria-hidden="true" tabindex="-1">
            <?php else : ?>
            <span class="flex-shrink-0">
            <?php endif; ?>
                <?php if (!empty($contact['profile_image'])) : ?>
                    <img src="<?= $e($base . '/profile-image.php?id=' . urlencode($idir)) ?>" alt="" class="rounded-circle" width="36" height="36" style="object-fit: cover;">
                <?php else : ?>
                    <?= profilePlaceholder($name, 36) ?>
                <?php endif; ?>
            <?php if ($hasPersonLink) : ?>
            </a>
            <?php else : ?>
            </span>
            <?php endif; ?>
            <div style="min-width: 0;">
                <?php if ($hasPersonLink) : ?>
                    <a href="<?= $profileUrl ?>" class="text-decoration-none fw-semibold small d-block text-truncate"><?= $e($name) ?></a>
                <?php else : ?>
                    <span class="fw-semibold small d-block text-truncate"><?= $e($name) ?></span>
                <?php endif; ?>
                <?php if ($title !== '') : ?>
                    <div class="text-body-secondary text-truncate" style="font-size: 0.75rem;"><?= $e($title) ?></div>
                <?php endif; ?>
            </div>
        </div>
    </div>
        <?php endforeach; ?>
    <?php else : ?>
    <p class="text-body-secondary small">No contacts listed for this partner.</p>
    <?php endif; ?>
</div><!-- /[data-pf-anchor="course-partner-contacts"] -->
    <?php
}
