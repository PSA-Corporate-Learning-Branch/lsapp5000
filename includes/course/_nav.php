<?php

/**
 * Course page navigation (#509).
 *
 * Two levels instead of one long row of tabs: at most five main sections, with
 * a lighter sub-row for the views inside a section (Classes → Upcoming / Past /
 * Calendar, Feedback → Survey / Reviews, Course Changes → Active / Completed /
 * Timeline). A long single row wraps or scrolls and hides sections; grouping
 * keeps every option visible.
 *
 * Both levels are navigation — links with real URLs and aria-current — not the
 * ARIA tabs pattern: each view is its own addressable page that htmx swaps in.
 */

/**
 * The main section the request asks for, falling back to Course Info for
 * anything this course does not offer.
 *
 * @param array<string, mixed> $get
 * @param array{classes: bool, survey: bool, scheduling: bool} $avail
 */
function courseResolveTab(array $get, array $avail): string
{
    $valid = ['info', 'reviews', 'changes'];
    foreach (['classes', 'survey', 'scheduling'] as $optional) {
        if ($avail[$optional]) {
            $valid[] = $optional;
        }
    }

    $tab = $get['tab'] ?? null;
    if (is_string($tab) && in_array($tab, $valid, true)) {
        return $tab;
    }
    // The class views used to sit under Course Info, addressed by cl_tab alone.
    if ($tab === null && isset($get['cl_tab']) && $avail['classes']) {
        return 'classes';
    }
    return 'info';
}

/**
 * The main row. `tab` is where the item links; `current` is its aria-current
 * value — "page" when the item is the page itself, "true" when the page is one
 * of its sub-row views.
 *
 * @param array{classes: bool, survey: bool, scheduling: bool} $avail
 * @param array{classes: int, reviews: int, activeChanges: int} $counts
 * @return list<array{key: string, label: string, icon: string, tab: string, active: bool, current: ?string, badge: ?int, badgeClass: string}>
 */
function courseNavItems(string $mainTab, array $avail, array $counts): array
{
    $defs = [
        ['info', 'Course Info', '', 'info', ['info'], false, null, ''],
    ];
    if ($avail['classes']) {
        $defs[] = ['classes', 'Classes', 'bi-easel', 'classes', ['classes'], true, $counts['classes'], 'bg-secondary-subtle text-secondary-emphasis'];
    }
    $defs[] = [
        'feedback', 'Feedback', 'bi-chat-square-text',
        $avail['survey'] ? 'survey' : 'reviews', ['survey', 'reviews'], $avail['survey'],
        $counts['reviews'], 'bg-secondary-subtle text-secondary-emphasis',
    ];
    if ($avail['scheduling']) {
        $defs[] = ['scheduling', 'Scheduling', 'bi-calendar3', 'scheduling', ['scheduling'], false, null, ''];
    }
    $defs[] = ['changes', 'Course Changes', '', 'changes', ['changes'], true, $counts['activeChanges'], 'text-bg-warning'];

    $items = [];
    foreach ($defs as [$key, $label, $icon, $tab, $covers, $hasSubRow, $badge, $badgeClass]) {
        $active = in_array($mainTab, $covers, true);
        $items[] = [
            'key' => $key,
            'label' => $label,
            'icon' => $icon,
            'tab' => $tab,
            'active' => $active,
            'current' => $active ? ($hasSubRow ? 'true' : 'page') : null,
            'badge' => $badge ?: null,
            'badgeClass' => $badgeClass,
        ];
    }
    return $items;
}

/**
 * @param list<array{key: string, label: string, icon: string, tab: string, active: bool, current: ?string, badge: ?int, badgeClass: string}> $items
 */
function courseNavRender(array $items, string $courseId): void
{
    ?>
<nav aria-label="Course sections">
    <ul class="nav nav-tabs mb-3">
        <?php foreach ($items as $item) :
            $href = '?id=' . urlencode($courseId) . '&tab=' . $item['tab'];
            ?>
        <li class="nav-item">
            <a id="course-tab-<?= $item['key'] ?>" class="nav-link<?= $item['active'] ? ' active' : '' ?>"<?= $item['current'] !== null ? ' aria-current="' . $item['current'] . '"' : '' ?>
               href="<?= htmlspecialchars($href) ?>"
               hx-get="<?= htmlspecialchars($href) ?>" hx-target="#course-main-tabs" hx-swap="outerHTML" hx-push-url="true">
                <?php if ($item['icon'] !== '') :
                    ?><i class="bi <?= $item['icon'] ?> me-1" aria-hidden="true"></i><?php
                endif; ?><?= htmlspecialchars($item['label']) ?>
                <?php if ($item['badge'] !== null) : ?>
                    <span class="badge <?= $item['badgeClass'] ?> rounded-pill ms-1"><?= $item['badge'] ?></span>
                <?php endif; ?>
            </a>
        </li>
        <?php endforeach; ?>
    </ul>
</nav>
    <?php
}

/**
 * A section's sub-row of views. `hxTarget` is the element id the views swap.
 *
 * @param list<array{id: string, label: string, href: string, active: bool, badge?: int, badgeClass?: string}> $items
 */
function courseSubNavRender(string $label, array $items, string $hxTarget): void
{
    ?>
<nav aria-label="<?= htmlspecialchars($label) ?>">
    <ul class="nav nav-underline small mb-3">
        <?php foreach ($items as $item) : ?>
        <li class="nav-item">
            <a id="<?= htmlspecialchars($item['id']) ?>" class="nav-link<?= $item['active'] ? ' active' : '' ?>"<?= $item['active'] ? ' aria-current="page"' : '' ?>
               href="<?= htmlspecialchars($item['href']) ?>"
               hx-get="<?= htmlspecialchars($item['href']) ?>" hx-target="#<?= htmlspecialchars($hxTarget) ?>" hx-swap="outerHTML" hx-push-url="true">
                <?= htmlspecialchars($item['label']) ?>
                <?php if (!empty($item['badge'])) : ?>
                    <span class="badge <?= $item['badgeClass'] ?? 'bg-secondary-subtle text-secondary-emphasis' ?> rounded-pill ms-1"><?= (int)$item['badge'] ?></span>
                <?php endif; ?>
            </a>
        </li>
        <?php endforeach; ?>
    </ul>
</nav>
    <?php
}
