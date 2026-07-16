<?php

/**
 * Course categorization widget (#264).
 *
 * Extracted from index.php: the four taxonomy queries (69-75 topics, 78-84
 * audiences, 87-93 delivery methods, 106-113 platforms), the active-course count
 * (21), the $taxonomies tab table (741-750), and the card (756-799).
 *
 * The `?tax=` fragment path targets #dashboard-taxonomy with hx-swap="outerHTML",
 * so that div is the widget's outermost element and cannot move inside the card
 * — swapping in a fragment without it would strip the target on the first click
 * and leave the pills dead. The ob_end_clean()/exit that bracketed the card
 * (751-753, 800-802) are gone: index.php now serves the fragment by dispatching
 * this widget alone, so there is no surrounding page output to discard.
 *
 * All four lists load even though only one tab renders its items — the pills
 * show every tab's count (`count($tax['items'])`), so a per-tab query would show
 * three zeroes.
 *
 * Deliberate changes from the original:
 *   - The card's mb-5 is gone; the dispatcher's row supplies g-4 gutters.
 *   - The active tab reads $ctx['tax'] rather than $_GET directly, so the widget
 *     has one input surface. Unknown keys still fall back to 'audiences'.
 *   - The original reused $tax for both the pill loop var and the active tab
 *     (764/777). Split into $pill and $active — same output, but the loop no
 *     longer leaks its last iteration into the branch below it.
 *   - $partnersList (96-103) is NOT carried over: it was queried on every request
 *     and rendered nowhere.
 *   - No empty guard: the card renders unconditionally today, header count and
 *     all, and an extraction is not the place to change that.
 */

/**
 * @param array{base: string, user: array<string, mixed>, weekOffset: int, tax: string} $ctx
 * @return array{
 *     activeCoursesCount: int,
 *     audiences: list<array<string, mixed>>,
 *     delivery: list<array<string, mixed>>,
 *     platforms: list<array<string, mixed>>,
 *     topics: list<array<string, mixed>>
 * }
 */
function dashboardLoadCourseTaxonomy(PDO $db, array $ctx): array
{
    $activeCoursesCount = (int)$db->query("SELECT COUNT(*) FROM courses WHERE status = 'Active'")->fetchColumn();

    // Audiences with active course counts
    $audiencesList = $db->query("
        SELECT a.name, a.description, COUNT(c.course_id) as course_count
        FROM audiences a
        LEFT JOIN courses c ON c.audience_id = a.id AND c.status = 'Active'
        GROUP BY a.id, a.name
        ORDER BY a.display_order, a.name
    ")->fetchAll();

    // Delivery methods with active course counts
    $deliveryMethodsList = $db->query("
        SELECT dm.name, dm.description, COUNT(c.course_id) as course_count
        FROM delivery_methods dm
        LEFT JOIN courses c ON c.delivery_method_id = dm.id AND c.status = 'Active'
        GROUP BY dm.id, dm.name
        ORDER BY dm.display_order, dm.name
    ")->fetchAll();

    // Platforms with active course counts (courses.platform stores name, not id).
    // p.link is not selected: it fed the dead per-tab 'link' branch removed in
    // #264 (see dashboardRenderCourseTaxonomy) and nothing else ever read it.
    $platformsList = $db->query("
        SELECT p.id, p.name, p.description, COUNT(c.course_id) as course_count
        FROM platforms p
        INNER JOIN courses c ON c.platform = p.name AND c.status = 'Active'
        GROUP BY p.id, p.name
        HAVING course_count > 0
        ORDER BY course_count DESC, p.name
    ")->fetchAll();

    // Topics with active course counts
    $topicsList = $db->query("
        SELECT t.name, t.description, COUNT(c.course_id) as course_count
        FROM topics t
        LEFT JOIN courses c ON c.topic_id = t.id AND c.status = 'Active'
        GROUP BY t.id, t.name
        ORDER BY t.display_order, t.name
    ")->fetchAll();

    return [
        'activeCoursesCount' => $activeCoursesCount,
        'audiences'          => $audiencesList,
        'delivery'           => $deliveryMethodsList,
        'platforms'          => $platformsList,
        'topics'             => $topicsList,
    ];
}

/**
 * @param array{
 *     activeCoursesCount: int,
 *     audiences: list<array<string, mixed>>,
 *     delivery: list<array<string, mixed>>,
 *     platforms: list<array<string, mixed>>,
 *     topics: list<array<string, mixed>>
 * } $data
 * @param array{base: string, user: array<string, mixed>, weekOffset: int, tax: string} $ctx
 */
function dashboardRenderCourseTaxonomy(array $data, array $ctx): void
{
    // Every tab links its items to a courses.php filter. Pre-#264 each tab also
    // carried a 'link' key with a per-tab destination — but it was null on all
    // four, so the branch that used it (and the (int)$item['id'] href it built)
    // was unreachable. Dropped rather than carried over: under includes/'s
    // stricter PHPStan config it is a hard `if.alwaysFalse` error, and the honest
    // fix for dead code is to delete it. Restore from git if a tab ever needs its
    // own destination.
    $taxonomies = [
        'audiences' => ['label' => 'Audiences', 'icon' => 'bi-people-fill', 'desc' => 'Who the courses are designed for.', 'items' => $data['audiences'], 'param' => 'audiences[]'],
        'delivery' => ['label' => 'Delivery Methods', 'icon' => 'bi-laptop-fill', 'desc' => 'How courses are delivered to learners.', 'items' => $data['delivery'], 'param' => 'delivery[]'],
        'platforms' => ['label' => 'Platforms', 'icon' => 'bi-grid-3x3-gap-fill', 'desc' => 'Systems and tools where courses are hosted or delivered.', 'items' => $data['platforms'], 'param' => 'platforms[]'],
        'topics' => ['label' => 'Topics', 'icon' => 'bi-diagram-3-fill', 'desc' => 'Learning topics that courses are organized under.', 'items' => $data['topics'], 'param' => 'topics[]'],
    ];
    $activeTax = $ctx['tax'];
    if (!isset($taxonomies[$activeTax])) {
        $activeTax = 'audiences';
    }
    ?>
    <div id="dashboard-taxonomy">
    <div class="card">
        <div class="card-header">
            <h2 class="h5 mb-0"><a href="<?= $ctx['base'] ?>/courses.php" class="text-decoration-none text-reset">Course Categorization</a> <span class="badge bg-secondary-subtle text-body-emphasis fs-5"><?= number_format($data['activeCoursesCount']) ?> active courses</span><?= docInfoIcon('docs/guides/admin/taxonomy.md', 'About Course Taxonomies') ?></h2>
        </div>
        <div class="row g-0">
            <div class="col-md-3 border-end">
                <div class="nav flex-column nav-pills p-3">
                    <?php foreach ($taxonomies as $key => $pill) : ?>
                    <a href="?tax=<?= $key ?>" class="nav-link text-start <?= $key === $activeTax ? 'active' : '' ?>"
                       hx-get="?tax=<?= $key ?>" hx-target="#dashboard-taxonomy" hx-swap="outerHTML">
                        <i class="bi <?= $pill['icon'] ?> me-2" aria-hidden="true"></i><?= $pill['label'] ?>
                        <span class="badge bg-secondary-subtle text-secondary-emphasis rounded-pill ms-1"><?= count($pill['items']) ?></span>
                        <div class="small fw-normal mt-1"><?= $pill['desc'] ?></div>
                    </a>
                    <?php endforeach; ?>
                </div>
            </div>
            <div class="col-md-9">
                <div class="p-3">
                    <?php
                    $active = $taxonomies[$activeTax];
                    ?>
                    <div class="list-group list-group-flush">
                        <?php foreach ($active['items'] as $item) :
                            $href = $ctx['base'] . '/courses.php?' . $active['param'] . '=' . urlencode($item['name']);
                            ?>
                        <a href="<?= $href ?>" class="list-group-item list-group-item-action">
                            <div class="fw-medium"><?= htmlspecialchars($item['name']) ?> <span class="badge bg-secondary-subtle text-body-emphasis rounded-pill"><?= (int)$item['course_count'] ?></span></div>
                            <?php if (!empty($item['description'])) : ?>
                            <div class="small text-body-secondary"><?= htmlspecialchars($item['description']) ?></div>
                            <?php endif; ?>
                        </a>
                        <?php endforeach; ?>
                    </div>
                </div>
            </div>
        </div>
    </div>
    </div>
    <?php
}
