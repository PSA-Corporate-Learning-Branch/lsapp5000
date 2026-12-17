<?php

/**
 * Timeline entry markup, shared by every activity view: the activity feed
 * (activity.php and its dashboard widget), the course page's Timeline, and a
 * change request's Timeline.
 *
 * Each view maps its own data onto one entry shape (below) and calls
 * renderActivityEntries(), so they all look and read alike: who (avatar and
 * name), what (a sentence), when (relative, exact on hover), and the detail in
 * a <details> disclosure. Pure presentation: no queries, no session. Native
 * HTML only, so there is nothing for JavaScript to do and nothing to degrade.
 *
 * Entry shape:
 *   id        ?string   DOM id suffix (id="activity-<id>")
 *   actor     array{label: string, url: ?string, image: ?string, initials: string, human: bool, key: string}
 *   headline  list<array{text: string, url?: ?string, strong?: bool}>  the words after the actor's name;
 *             a part with a url is a link
 *   also      ?array{items: list<array{text: string, url: ?string}>, more: int}  one-line list of the subjects
 *             of a multi-subject entry
 *   quote     ?string   words the actor wrote (a comment or note)
 *   icon      string    bi-* icon on the meta line
 *   first_ts  int, last_ts int
 *   links     list<array{url: string, label: string}>  meta-line links
 *   details   ?array{summary: string, groups: list<array{title: ?string, url: ?string, lines: list<array{label: string, count: int}>, more: int}>, more: ?string}
 */

/** Lines listed per subject inside the disclosure before "and N more". */
const ACTIVITY_DETAIL_LINES = 8;

/** Characters of a comment or note shown before it is cut short. */
const ACTIVITY_QUOTE_MAX = 280;

/**
 * Icon for an automated actor's avatar. Names must exist in the vendored
 * Bootstrap Icons (1.10.5); ActivityEntriesTest checks.
 */
function activityActorIcon(string $actorKey): string
{
    if (str_contains($actorKey, 'sync') || $actorKey === 'feed-publish') {
        return 'bi-arrow-repeat';
    }
    if (str_starts_with($actorKey, 'migrate') || str_starts_with($actorKey, 'import')) {
        return 'bi-database';
    }
    if ($actorKey === 'cli' || str_starts_with($actorKey, 'cli:')) {
        return 'bi-code-slash';
    }
    if ($actorKey === 'scheduler' || $actorKey === 'run_task') {
        return 'bi-clock-history';
    }
    return 'bi-gear';
}

/**
 * A feed post (activityFeedLoad()) as a timeline entry.
 *
 * Options:
 *   is_admin      bool  add the "Audit rows" link to the raw audit log
 *   inline        int   subject titles listed on the one-line list of a multi-subject post
 *   detail_limit  int   subjects listed inside the disclosure before "and N more"
 *   this          ?array{id: string, text: string}  the page's own subject: a single-subject
 *                 post about it says "this course" instead of naming and linking it
 *
 * @param array<string, mixed> $post
 * @param array<string, mixed> $opts
 * @return array<string, mixed>
 */
function activityPostEntry(array $post, array $opts = []): array
{
    $kinds = activitySubjectKinds();
    $kind = $kinds[$post['kind']] ?? ['singular' => (string)$post['kind'], 'plural' => (string)$post['kind'], 'icon' => 'bi-circle', 'label' => (string)$post['kind']];
    $subjects = $post['subjects'];
    $count = count($subjects);
    $inline = (int)($opts['inline'] ?? 3);
    $detailLimit = (int)($opts['detail_limit'] ?? 25);
    $here = $opts['this'] ?? null;

    $headline = [];
    if ($post['phrase']['before'] !== '') {
        $headline[] = ['text' => (string)$post['phrase']['before']];
    }
    if ($count === 1 && is_array($here) && (string)$subjects[0]['id'] === (string)$here['id']) {
        $headline[] = ['text' => (string)$here['text']];
    } elseif ($count === 1) {
        if ($post['kind'] !== 'person') {
            $headline[] = ['text' => $kind['singular']];
        }
        $headline[] = ['text' => (string)$subjects[0]['title'], 'url' => $subjects[0]['url'] ?? null];
    } else {
        $headline[] = ['text' => $count . ' ' . $kind['plural'], 'strong' => true];
    }
    if ($post['phrase']['after'] !== '') {
        $headline[] = ['text' => (string)$post['phrase']['after']];
    }

    $also = null;
    if ($count > 1 && $inline > 0) {
        $also = ['items' => [], 'more' => max(0, $count - $inline)];
        foreach (array_slice($subjects, 0, $inline) as $subject) {
            $also['items'][] = ['text' => (string)$subject['title'], 'url' => $subject['url'] ?? null];
        }
    }

    $links = [];
    if (!empty($post['link'])) {
        $links[] = ['url' => (string)$post['link']['url'], 'label' => (string)$post['link']['label']];
    }
    if (!empty($opts['is_admin'])) {
        $links[] = ['url' => (string)$post['audit_url'], 'label' => 'Audit rows'];
    }

    $groups = [];
    foreach (array_slice($subjects, 0, $detailLimit) as $subject) {
        $groups[] = [
            // A single subject is already named in the headline.
            'title' => $count > 1 ? (string)$subject['title'] : null,
            'url'   => $count > 1 ? ($subject['url'] ?? null) : null,
            'lines' => array_slice($subject['events'], 0, ACTIVITY_DETAIL_LINES),
            'more'  => max(0, count($subject['events']) - ACTIVITY_DETAIL_LINES),
        ];
    }
    $changes = (int)$post['change_count'];
    $hidden = $count - $detailLimit;

    return [
        'id'       => (string)$post['id'],
        'actor'    => $post['actor'] + ['human' => (bool)$post['human'], 'key' => (string)$post['actor_key']],
        'headline' => $headline,
        'also'     => $also,
        'quote'    => null,
        'icon'     => $kind['icon'],
        'first_ts' => (int)strtotime((string)$post['first_at']),
        'last_ts'  => (int)strtotime((string)$post['last_at']),
        'links'    => $links,
        'details'  => [
            'summary' => $changes . ' change' . ($changes === 1 ? '' : 's') . ($count > 1 ? ' across ' . $count . ' ' . $kind['plural'] : ''),
            'groups'  => $groups,
            'more'    => $hidden > 0 ? 'and ' . $hidden . ' more ' . ($hidden === 1 ? $kind['singular'] : $kind['plural']) : null,
        ],
    ];
}

/**
 * Render feed posts as <li> items. The caller supplies the surrounding <ul>.
 * Options: those of activityPostEntry(), plus `now` (unix time for relative timestamps).
 *
 * @param list<array<string, mixed>> $posts
 * @param array<string, mixed> $opts
 */
function renderActivityFeedPosts(array $posts, array $opts = []): void
{
    renderActivityEntries(array_map(static fn (array $post): array => activityPostEntry($post, $opts), $posts), $opts);
}

/**
 * Render timeline entries as <li class="list-group-item"> items. The caller
 * supplies the surrounding <ul class="list-group">.
 *
 * Options: now (int) unix time for relative timestamps.
 *
 * @param list<array<string, mixed>> $entries
 * @param array<string, mixed> $opts
 */
function renderActivityEntries(array $entries, array $opts = []): void
{
    $now = (int)($opts['now'] ?? time());
    $h = static fn (?string $s): string => htmlspecialchars((string)$s, ENT_QUOTES);
    $link = static function (array $part) use ($h): string {
        return !empty($part['url'])
            ? '<a href="' . $h($part['url']) . '">' . $h($part['text']) . '</a>'
            : '<span class="fst-italic">' . $h($part['text']) . '</span>';
    };

    foreach ($entries as $entry) {
        $actor = $entry['actor'];
        $firstTs = (int)$entry['first_ts'];
        $lastTs = (int)$entry['last_ts'];
        $sameDay = date('Y-m-d', $firstTs) === date('Y-m-d', $lastTs);
        $when = date('M j, Y g:i A', $firstTs) . ($lastTs - $firstTs >= 60 ? ' – ' . date($sameDay ? 'g:i A' : 'M j, Y g:i A', $lastTs) : '');
        $quote = trim((string)($entry['quote'] ?? ''));
        $details = $entry['details'] ?? null;
        ?>
        <li class="list-group-item py-3"<?= ($entry['id'] ?? null) !== null ? ' id="activity-' . $h($entry['id']) . '"' : '' ?>>
            <div class="d-flex gap-3">
                <div class="flex-shrink-0">
                    <?php if ($actor['human'] && !empty($actor['image'])) : ?>
                        <img src="<?= $h($actor['image']) ?>" alt="" class="rounded-circle" width="40" height="40" style="object-fit: cover;" loading="lazy">
                    <?php elseif ($actor['human']) : ?>
                        <span class="d-inline-flex align-items-center justify-content-center rounded-circle bg-primary-subtle text-primary-emphasis fw-semibold small" style="width: 40px; height: 40px;" aria-hidden="true"><?= $h($actor['initials'] ?: '?') ?></span>
                    <?php else : ?>
                        <span class="d-inline-flex align-items-center justify-content-center rounded-circle bg-secondary-subtle text-secondary-emphasis" style="width: 40px; height: 40px;" aria-hidden="true">
                            <i class="bi <?= $h(activityActorIcon((string)$actor['key'])) ?>"></i>
                        </span>
                    <?php endif; ?>
                </div>
                <div class="flex-grow-1 text-break" style="min-width: 0;">
                    <p class="mb-1">
                        <?php if (!empty($actor['url'])) : ?>
                            <a href="<?= $h($actor['url']) ?>" class="fw-semibold text-body-emphasis"><?= $h($actor['label']) ?></a>
                        <?php else : ?>
                            <span class="fw-semibold text-body-emphasis"><?= $h($actor['label']) ?></span>
                        <?php endif; ?>
                        <?php foreach ($entry['headline'] as $part) : ?>
                            <?php if (array_key_exists('url', $part)) : ?>
                                <?= $link($part) ?>
                            <?php elseif (!empty($part['strong'])) : ?>
                                <strong><?= $h($part['text']) ?></strong>
                            <?php else : ?>
                                <?= $h($part['text']) ?>
                            <?php endif; ?>
                        <?php endforeach; ?>
                    </p>

                    <?php if (!empty($entry['also']['items'])) : ?>
                        <p class="small mb-1 text-truncate">
                            <?php foreach ($entry['also']['items'] as $i => $item) : ?>
                                <?= $i > 0 ? '<span class="text-body-secondary">·</span>' : '' ?>
                                <?= $link($item) ?>
                            <?php endforeach; ?>
                            <?php if ($entry['also']['more'] > 0) : ?>
                                <span class="text-body-secondary">and <?= (int)$entry['also']['more'] ?> more</span>
                            <?php endif; ?>
                        </p>
                    <?php endif; ?>

                    <?php if ($quote !== '') : ?>
                        <p class="small mb-1 ps-2 border-start border-2" style="white-space: pre-line;"><?= $h(mb_strimwidth($quote, 0, ACTIVITY_QUOTE_MAX, '…')) ?></p>
                    <?php endif; ?>

                    <div class="small text-body-secondary">
                        <i class="bi <?= $h($entry['icon']) ?>" aria-hidden="true"></i>
                        <time datetime="<?= $h(date('c', $lastTs)) ?>" title="<?= $h($when) ?>"><?= $h(activityRelativeTime(date('Y-m-d H:i:s', $lastTs), $now)) ?></time>
                        <?php if (!$actor['human']) : ?>
                            · <span>automated</span>
                        <?php endif; ?>
                        <?php foreach ($entry['links'] as $metaLink) : ?>
                            · <a href="<?= $h($metaLink['url']) ?>" class="link-secondary"><?= $h($metaLink['label']) ?></a>
                        <?php endforeach; ?>
                    </div>

                    <?php if (is_array($details)) : ?>
                        <details class="small mt-2">
                            <summary class="text-body-secondary"><?= $h($details['summary']) ?></summary>
                            <ul class="list-unstyled mt-2 mb-0 ps-3 border-start">
                                <?php foreach ($details['groups'] as $group) : ?>
                                    <li class="mb-2">
                                        <?php if ($group['title'] !== null) : ?>
                                            <?= $link(['text' => $group['title'], 'url' => $group['url']]) ?>
                                        <?php endif; ?>
                                        <ul class="list-unstyled mb-0 text-body-secondary<?= $group['title'] !== null ? ' ms-2' : '' ?>">
                                            <?php foreach ($group['lines'] as $line) : ?>
                                                <li><?= $h($line['label']) ?><?php if ($line['count'] > 1) :
                                                    ?> <span class="text-body-tertiary">×<?= (int)$line['count'] ?></span><?php
                                                    endif; ?></li>
                                            <?php endforeach; ?>
                                            <?php if ($group['more'] > 0) : ?>
                                                <li>and <?= (int)$group['more'] ?> more</li>
                                            <?php endif; ?>
                                        </ul>
                                    </li>
                                <?php endforeach; ?>
                                <?php if ($details['more'] !== null) : ?>
                                    <li class="text-body-secondary"><?= $h($details['more']) ?></li>
                                <?php endif; ?>
                            </ul>
                        </details>
                    <?php endif; ?>
                </div>
            </div>
        </li>
        <?php
    }
}
