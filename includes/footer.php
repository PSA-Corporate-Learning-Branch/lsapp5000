    </main>

<?php
// Load footer links (graceful if tables don't exist yet)
$footerCategories = [];
$footerLinks = [];
try {
    if (isset($db)) {
        $footerCategories = $db->query("SELECT * FROM link_categories ORDER BY sort_order, name")->fetchAll(PDO::FETCH_ASSOC);
        $footerLinks = $db->query("SELECT * FROM links ORDER BY sort_order, title")->fetchAll(PDO::FETCH_ASSOC);
    }
} catch (PDOException $e) {
    // Tables may not exist yet — skip footer links
}

$footerHasLinks = !empty($footerCategories) && !empty($footerLinks);

if ($footerHasLinks) {
    // Build tree: top-level categories with children and links
    $topCats = [];
    $childCats = [];
    $linksByCat = [];

    foreach ($footerLinks as $link) {
        $linksByCat[$link['category_id']][] = $link;
    }
    foreach ($footerCategories as $cat) {
        if ($cat['parent_id']) {
            $childCats[$cat['parent_id']][] = $cat;
        } else {
            $topCats[] = $cat;
        }
    }

    // Calculate column class based on number of top-level categories
    $colCount = count($topCats);
    $colClass = match (true) {
        $colCount <= 2 => 'col-md-6',
        $colCount === 3 => 'col-md-4',
        $colCount === 4 => 'col-md-3',
        default => 'col-lg-3 col-md-4',
    };

    $isSuper = function_exists('isAdmin') && isAdmin();
    $footerBase = defined('APP_BASE_PATH') ? APP_BASE_PATH : '';
}

$footerNav = [
    'Courses' => [
        ['Course Catalog', '/courses.php'],
        ['Course Changes', '/course-changes/'],
        ['Course Team Roles', '/course_roles.php'],
        ['Classes', '/classes.php'],
    ],
    'Colleagues' => [
        ['All People', '/people.php'],
        ['CLB Teams', '/teams.php'],
        ['Corporate Partners', '/partners/'],
        ['Development Partners', '/partners-development/'],
    ],
    'More' => [
        ['Functions', '/function-map.php'],
        ['Emailer', '/newsletters/'],
        ['Taxonomy', '/taxonomy.php'],
        ['Venues', '/venues.php']
    ],
];
$footerBase = defined('APP_BASE_PATH') ? APP_BASE_PATH : '';
$footerIsSuper = function_exists('isAdmin') && isAdmin();
?>

<footer class="border-top mt-5 pt-4 pb-3 bg-body-tertiary">
    <div class="container-fluid px-4">
        <div class="row g-4">
            <!-- Branding -->
            <div class="col-lg-3 col-md-4 mb-3 mb-md-0 text-center">
                <img src="<?= $footerBase ?>/assets/img/wiw.svg" alt="BC Public Service" class="mb-3" style="height: 80px;">
                <div class="fs-5 fw-semibold text-body">Corporate Learning Branch</div>
                <div class="fs-6 text-body-secondary">Leadership, Learning &amp; Culture</div>
                <div class="fs-6 text-body-secondary mb-3">BC Public Service Agency</div>
                <address class="text-body-secondary mb-0" style="font-style: normal;">
                    King&rsquo;s Printer Building<br>
                    563 Superior Street<br>
                    Victoria, BC&ensp;V8V 0C5
                </address>
            </div>

            <!-- Links -->
            <div class="col-lg-9 col-md-8">
                <!-- Navigation -->
                <div class="row g-4 mb-4">
                    <?php foreach ($footerNav as $section => $items) : ?>
                    <div class="col-md-4 col-6">
                        <h2 class="h6 fw-semibold mb-2"><?= $section ?></h2>
                        <ul class="list-unstyled small">
                            <?php foreach ($items as [$label, $path]) : ?>
                            <li class="mb-1"><a href="<?= $footerBase . $path ?>" class="text-body-secondary text-decoration-none"><?= $label ?></a></li>
                            <?php endforeach; ?>
                        </ul>
                    </div>
                    <?php endforeach; ?>
                </div>

                <?php if ($footerHasLinks) : ?>
                <!-- Managed Links -->
                <h2 class="h6 fw-semibold mb-2">External Resources</h2>
                <div class="row g-4">
                    <?php foreach ($topCats as $cat) :
                        $catLinks = $linksByCat[$cat['id']] ?? [];
                        $children = $childCats[$cat['id']] ?? [];
                        ?>
                    <div class="<?= $colClass ?>">
                        <div class="bg-dark-subtle p-3 rounded">
                            <h2 class="h6 fw-semibold mb-2"><?= htmlspecialchars($cat['name']) ?></h2>
                            <?php if (!empty($catLinks)) : ?>
                            <ul class="list-unstyled small mb-2">
                                <?php foreach ($catLinks as $link) : ?>
                                <li class="mb-1">
                                    <a href="<?= htmlspecialchars($link['url']) ?>" class="text-body-secondary text-decoration-none" target="_blank" rel="noopener"><?= htmlspecialchars($link['title']) ?></a>
                                    <?php if ($link['description']) : ?>
                                        <span class="text-body-tertiary d-none d-lg-inline"> &mdash; <?= htmlspecialchars($link['description']) ?></span>
                                    <?php endif; ?>
                                </li>
                                <?php endforeach; ?>
                            </ul>
                            <?php endif; ?>

                            <?php foreach ($children as $child) :
                                $childLinks = $linksByCat[$child['id']] ?? [];
                                if (empty($childLinks)) {
                                    continue;
                                }
                                ?>
                            <details class="mb-2">
                                <summary class="small text-body-secondary fw-semibold" style="cursor: pointer;"><?= htmlspecialchars($child['name']) ?></summary>
                                <ul class="list-unstyled small mt-1 ps-2">
                                    <?php foreach ($childLinks as $link) : ?>
                                    <li class="mb-1">
                                        <a href="<?= htmlspecialchars($link['url']) ?>" class="text-body-secondary text-decoration-none" target="_blank" rel="noopener"><?= htmlspecialchars($link['title']) ?></a>
                                    </li>
                                    <?php endforeach; ?>
                                </ul>
                            </details>
                            <?php endforeach; ?>
                        </div>
                    </div>
                    <?php endforeach; ?>
                </div>
                <?php endif; ?>
            </div>
        </div>

        <div class="border-top mt-3 pt-3 d-flex justify-content-end align-items-center gap-3">
            <?php if ($footerIsSuper) : ?>
                <a href="<?= $footerBase ?>/links/" class="small text-body-secondary text-decoration-none"><i class="bi bi-pencil-square me-1" aria-hidden="true"></i>Manage Links</a>
            <?php endif; ?>
            <a href="<?= $footerBase ?>/documentation/" class="small text-body-secondary text-decoration-none"><i class="bi bi-book me-1" aria-hidden="true"></i>Documentation</a>
        </div>
    </div>
</footer>

<script>document.querySelectorAll('[data-bs-toggle="tooltip"]').forEach(function(el){new bootstrap.Tooltip(el)})</script>
<script type="text/javascript" src="https://app.pageproofer.com/embed/922fd2b2-ff54-51b4-8d89-4a03e5e590ec" async="true"></script>
</body>
</html>
