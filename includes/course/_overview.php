<?php

/**
 * Course Info text panels (#509): description, abstract, prerequisites,
 * pre-work, keywords, and the Request Notes card.
 *
 * courseOverview() is a pure function of the course row: it decides what
 * each panel shows (an abstract identical to the description is not
 * repeated; only real links count as pre-work; keywords are split and
 * trimmed) — logic that used to sit in the markup. The renderers follow the
 * page layout: the intro (description, abstract) and the details
 * (prerequisites, pre-work, keywords) sit either side of the Learning
 * Outcomes panel; Request Notes sits atop the right-hand column.
 */

require_once __DIR__ . '/../helpers.php'; // isSafeExternalUrl()
require_once __DIR__ . '/../Parsedown.php';

/**
 * @param array<string, mixed> $course
 * @return array{description: string, abstract: string, prerequisites: string, preWork: string, postWork: string, keywords: list<string>, requestNotes: string}
 */
function courseOverview(array $course): array
{
    $text = static fn (string $field): string => (string)($course[$field] ?? '');
    // Pre-work/post-work are stored as URLs; imported junk is skipped.
    $link = static function (string $field) use ($text): string {
        $url = trim($text($field));
        return isSafeExternalUrl($url) ? $url : '';
    };
    $description = $text('course_description');
    $abstract = $text('course_abstract');

    return [
        'description' => $description,
        'abstract' => $abstract !== $description ? $abstract : '',
        'prerequisites' => $text('prerequisites'),
        'preWork' => $link('pre_work'),
        'postWork' => $link('post_work'),
        'keywords' => array_values(array_filter(
            array_map('trim', preg_split('/[,;]+/', $text('keywords')) ?: []),
            static fn (string $keyword): bool => $keyword !== ''
        )),
        'requestNotes' => $text('course_notes'),
    ];
}

function courseOverviewMarkdown(string $markdown): string
{
    static $parsedown = null;
    if ($parsedown === null) {
        $parsedown = new Parsedown();
        $parsedown->setSafeMode(true);
    }
    return $parsedown->text($markdown);
}

/**
 * Description and abstract.
 *
 * @param array{description: string, abstract: string} $overview
 */
function courseOverviewIntroRender(array $overview): void
{
    ?>
    <?php if ($overview['description'] !== '') : ?>
<div class="card mb-3">
    <div class="card-header"><h2 class="h6 mb-0">Description</h2></div>
    <div class="card-body" style="font-size: 1.05rem; line-height: 1.7;"><?= courseOverviewMarkdown($overview['description']) ?></div>
</div>
    <?php endif; ?>
    <?php if ($overview['abstract'] !== '') : ?>
<div class="card mb-3">
    <div class="card-header"><h2 class="h6 mb-0">Abstract</h2></div>
    <div class="card-body" data-show>
        <?= courseOverviewMarkdown($overview['abstract']) ?>
    </div>
</div>
    <?php endif; ?>
    <?php
}

/**
 * Prerequisites, pre-work and keywords.
 *
 * @param array{prerequisites: string, preWork: string, postWork: string, keywords: list<string>} $overview
 * @param array{base: string} $ctx
 */
function courseOverviewDetailsRender(array $overview, array $ctx): void
{
    $e = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES);
    ?>
    <?php if ($overview['prerequisites'] !== '') : ?>
<div class="card mb-3 border-warning-subtle">
    <div class="card-header bg-warning-subtle"><h2 class="h6 mb-0"><i class="bi bi-exclamation-triangle me-1" aria-hidden="true"></i>Prerequisites</h2></div>
    <div class="card-body"><?= $e($overview['prerequisites']) ?></div>
</div>
    <?php endif; ?>
    <?php if ($overview['preWork'] !== '' || $overview['postWork'] !== '') : ?>
<div class="card mb-3">
    <div class="card-header"><h2 class="h6 mb-0">Pre-work</h2></div>
    <div class="card-body d-flex flex-wrap gap-2">
        <?php if ($overview['preWork'] !== '') : ?>
        <a href="<?= $e($overview['preWork']) ?>" target="_blank" rel="noopener" class="btn btn-primary btn-sm">
            <i class="bi bi-journal-arrow-up me-1" aria-hidden="true"></i>Pre-work
        </a>
        <?php endif; ?>
        <?php if ($overview['postWork'] !== '') : ?>
        <a href="<?= $e($overview['postWork']) ?>" target="_blank" rel="noopener" class="btn btn-primary btn-sm">
            <i class="bi bi-journal-check me-1" aria-hidden="true"></i>Post-work
        </a>
        <?php endif; ?>
    </div>
</div>
    <?php endif; ?>
    <?php if ($overview['keywords']) : ?>
<div class="card mb-3">
    <div class="card-header"><h2 class="h6 mb-0">Keywords</h2></div>
    <div class="card-body">
        <?php foreach ($overview['keywords'] as $keyword) : ?>
            <a href="<?= $e($ctx['base'] . '/courses.php?search=' . urlencode($keyword)) ?>" class="badge bg-secondary-subtle text-secondary-emphasis text-decoration-none me-1 mb-1"><?= $e($keyword) ?></a>
        <?php endforeach; ?>
    </div>
</div>
    <?php endif; ?>
    <?php
}

/**
 * The notes captured with the original course request.
 *
 * @param array{requestNotes: string} $overview
 */
function courseRequestNotesRender(array $overview): void
{
    if ($overview['requestNotes'] === '') {
        return;
    }
    ?>
<div class="card mb-3">
    <div class="card-header">
        <h2 class="h6 mb-0">Request Notes</h2>
        <div class="text-body-secondary small">Notes from initial submission.</div>
    </div>
    <div class="card-body small">
        <div id="request-notes" data-show>
            <?= courseOverviewMarkdown($overview['requestNotes']) ?>
        </div>
    </div>
</div>
    <?php
}
