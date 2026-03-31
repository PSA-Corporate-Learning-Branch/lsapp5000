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

    $isSuper = function_exists('isSuperUser') && isSuperUser();
    $footerBase = defined('APP_BASE_PATH') ? APP_BASE_PATH : '';
}

$footerNav = [
    'Courses' => [
        ['Course Catalog', '/courses.php'],
        ['Course Changes', '/course-changes/'],
        ['Course Team Roles', '/course_roles.php'],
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
        ['Venues', '/venues.php'],
        ['Documentation', '/documentation/'],
    ],
];
$footerBase = defined('APP_BASE_PATH') ? APP_BASE_PATH : '';
$footerIsSuper = function_exists('isSuperUser') && isSuperUser();
?>

<?php if ($footerHasLinks) : ?>
<footer class="border-top mt-5 pt-4 pb-3 bg-body-tertiary">
    <div class="container-fluid px-4">
        <!-- Navigation -->
        <div class="row g-4 mb-4">
            <?php foreach ($footerNav as $section => $items) : ?>
            <div class="col-md-3 col-6">
                <h2 class="h6 fw-semibold mb-2"><?= $section ?></h2>
                <ul class="list-unstyled small">
                    <?php foreach ($items as [$label, $path]) : ?>
                    <li class="mb-1"><a href="<?= $footerBase . $path ?>" class="text-body-secondary text-decoration-none"><?= $label ?></a></li>
                    <?php endforeach; ?>
                </ul>
            </div>
            <?php endforeach; ?>
            <div class="col-md-3 col-6">
                <h2 class="h6 fw-semibold mb-2">Classes</h2>
                <ul class="list-unstyled small">
                    <li class="mb-1"><a href="<?= $footerBase ?>/classes.php" class="text-body-secondary text-decoration-none">All Classes</a></li>
                    <li class="mb-1"><a href="<?= $footerBase ?>/upcoming_classes.php" class="text-body-secondary text-decoration-none">Upcoming Classes</a></li>
                    <li class="mb-1"><a href="<?= $footerBase ?>/search.php" class="text-body-secondary text-decoration-none">Search</a></li>
                </ul>
            </div>
        </div>

        <!-- Managed Links -->
        <div class="row g-4">
            <?php foreach ($topCats as $cat) :
                $catLinks = $linksByCat[$cat['id']] ?? [];
                $children = $childCats[$cat['id']] ?? [];
                ?>
            <div class="<?= $colClass ?>">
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
            <?php endforeach; ?>
        </div>

        <div class="border-top mt-3 pt-3 d-flex justify-content-between align-items-center">
            <div class="small text-body-tertiary">
                Corporate Learning Branch &middot; BC Public Service Agency
            </div>
            <div class="d-flex align-items-center gap-3">
                <?php if ($isSuper) : ?>
                    <a href="<?= $footerBase ?>/links/" class="small text-body-tertiary text-decoration-none"><i class="bi bi-pencil-square me-1" aria-hidden="true"></i>Manage Links</a>
                <?php endif; ?>
                <a href="<?= $footerBase ?>/documentation/" class="small text-body-tertiary text-decoration-none"><i class="bi bi-book me-1" aria-hidden="true"></i>Documentation</a>
            </div>
        </div>
    </div>
</footer>
<?php else : ?>
<footer class="border-top mt-5 pt-4 pb-3 bg-body-tertiary">
    <div class="container-fluid px-4">
        <div class="row g-4 mb-4">
            <?php foreach ($footerNav as $section => $items) : ?>
            <div class="col-md-3 col-6">
                <h2 class="h6 fw-semibold mb-2"><?= $section ?></h2>
                <ul class="list-unstyled small">
                    <?php foreach ($items as [$label, $path]) : ?>
                    <li class="mb-1"><a href="<?= $footerBase . $path ?>" class="text-body-secondary text-decoration-none"><?= $label ?></a></li>
                    <?php endforeach; ?>
                </ul>
            </div>
            <?php endforeach; ?>
            <div class="col-md-3 col-6">
                <h2 class="h6 fw-semibold mb-2">Classes</h2>
                <ul class="list-unstyled small">
                    <li class="mb-1"><a href="<?= $footerBase ?>/classes.php" class="text-body-secondary text-decoration-none">All Classes</a></li>
                    <li class="mb-1"><a href="<?= $footerBase ?>/upcoming_classes.php" class="text-body-secondary text-decoration-none">Upcoming Classes</a></li>
                    <li class="mb-1"><a href="<?= $footerBase ?>/search.php" class="text-body-secondary text-decoration-none">Search</a></li>
                </ul>
            </div>
        </div>
        <div class="border-top pt-3 d-flex justify-content-between align-items-center">
            <div class="small text-body-tertiary">
                Corporate Learning Branch &middot; BC Public Service Agency
            </div>
            <div class="d-flex align-items-center gap-3">
                <?php if ($footerIsSuper) : ?>
                    <a href="<?= $footerBase ?>/links/" class="small text-body-tertiary text-decoration-none"><i class="bi bi-pencil-square me-1" aria-hidden="true"></i>Manage Links</a>
                <?php endif; ?>
                <a href="<?= $footerBase ?>/documentation/" class="small text-body-tertiary text-decoration-none"><i class="bi bi-book me-1" aria-hidden="true"></i>Documentation</a>
            </div>
        </div>
    </div>
</footer>
<?php endif; ?>

<script>document.querySelectorAll('[data-bs-toggle="tooltip"]').forEach(function(el){new bootstrap.Tooltip(el)})</script>
</body>
</html>
