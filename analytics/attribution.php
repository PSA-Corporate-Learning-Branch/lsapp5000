<?php

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/db_connection.php';
require_once __DIR__ . '/../includes/analytics_pages.php';

requireAuth();

$base = APP_BASE_PATH;
$aDb = getAnalyticsDb();
$state = analyticsPageState($_GET);
$range = $state['range'];
$status = analyticsSourceStatus($aDb, $state['sources']);
$canEdit = isAdmin();
$flash = getFlash();

$courseFilter = trim((string)($_GET['course_id'] ?? ''));
$prefillHost = trim((string)($_GET['host'] ?? ''));
$prefillPrefix = trim((string)($_GET['prefix'] ?? ''));

$rules = analyticsAllRulesWithTraffic($aDb, $range['from'], $range['to']);
$showKeys = ($_GET['show'] ?? '') === 'keys' || $courseFilter !== '';
$hiddenKeyRules = 0;
if ($courseFilter !== '') {
    $rules = array_values(array_filter($rules, fn($r) => $r['course_id'] === $courseFilter));
}
if (!$showKeys) {
    // Every course has an auto beacon key rule; listing 500 of them buries the path rules.
    $hiddenKeyRules = count(array_filter($rules, fn($r) => $r['origin'] === 'auto:site_key' && $r['hits'] === 0));
    $rules = array_values(array_filter($rules, fn($r) => !($r['origin'] === 'auto:site_key' && $r['hits'] === 0)));
}
$courseNames = analyticsCourseNames($db, array_merge(array_column($rules, 'course_id'), [$courseFilter]));
$hostOptions = array_values(array_unique(array_filter(array_map(fn($s) => $s['host'], $state['sources']))));
$allCourses = $canEdit ? $db->query("SELECT course_id, course_name, status FROM courses ORDER BY course_name")->fetchAll(PDO::FETCH_ASSOC) : [];
$overlapCount = count(array_filter($rules, fn($r) => $r['overlaps'] !== []));
$collisionCount = count(array_filter($rules, fn($r) => $r['collides'] !== []));
$returnQs = analyticsQs($state, ['course_id' => $courseFilter !== '' ? $courseFilter : null]);

$page_title = 'Analytics — Attribution rules';
require_once __DIR__ . '/../includes/header.php';
?>

<div class="container-fluid">
    <div class="row">
        <?php analyticsRenderSidebar($base, 'attribution', $state, $status, $base . '/analytics/attribution.php'); ?>

        <div class="col p-4">
            <div class="bg-body-secondary-subtle p-4 rounded-top mb-0">
                <h1 class="h3 mb-1">Attribution rules</h1>
                <p class="text-body-secondary mb-0">
                    A course can include multiple folders and individual files across the configured hosts. File rules match only that page or download;
                    folder rules include their contents. Exact files take priority, then the longest folder match wins. Auto rules are derived from course records on every ingest; manual rules are kept as-is.
                </p>
            </div>
            <div class="card border-top-0 rounded-top-0 mb-3">
                <div class="card-body">
                    <?php if ($flash) : ?>
                    <div class="alert alert-<?= htmlspecialchars($flash['type']) ?> alert-dismissible fade show" role="alert">
                        <?= htmlspecialchars($flash['message']) ?>
                        <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
                    </div>
                    <?php endif; ?>

                    <?php if ($canEdit) : ?>
                    <h2 class="h6" id="add-rule">Add a manual rule</h2>
                    <form method="post" action="<?= $base ?>/analytics/course-paths.php" class="row g-2 align-items-end mb-2">
                        <?= csrfField() ?>
                        <input type="hidden" name="action" value="add">
                        <input type="hidden" name="return" value="<?= htmlspecialchars('analytics/attribution.php?' . $returnQs) ?>">
                        <div class="col-md-4">
                            <label for="a-course" class="form-label small mb-1">Course</label>
                            <combo-picker class="d-block" data-placeholder="Search courses…" data-empty-text="No matching courses.">
                                <div class="input-group input-group-sm">
                                    <select id="a-course" name="course_id" class="form-select" required>
                                        <option value="">Choose a course…</option>
                                        <?php foreach ($allCourses as $c) : ?>
                                        <option value="<?= htmlspecialchars($c['course_id']) ?>" <?= $courseFilter === $c['course_id'] ? 'selected' : '' ?>><?= htmlspecialchars($c['course_name'] . ($c['status'] && $c['status'] !== 'Active' ? ' (' . $c['status'] . ')' : '')) ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>
                            </combo-picker>
                        </div>
                        <div class="col-md-3">
                            <label for="a-host" class="form-label small mb-1">Host</label>
                            <select id="a-host" name="host" class="form-select form-select-sm">
                                <?php foreach ($hostOptions as $h) : ?>
                                <option value="<?= htmlspecialchars($h) ?>" <?= $prefillHost === $h ? 'selected' : '' ?>><?= htmlspecialchars($h) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-3">
                            <label for="a-match" class="form-label small mb-1">Include</label>
                            <select id="a-match" name="match_type" class="form-select form-select-sm mb-2">
                                <option value="prefix">Folder and contents</option>
                                <option value="exact">File only</option>
                            </select>
                            <label for="a-prefix" class="form-label small mb-1">Folder or file path</label>
                            <input type="text" id="a-prefix" name="prefix" value="<?= htmlspecialchars($prefillPrefix) ?>" class="form-control form-control-sm" placeholder="/learning/course/ or /resources/guide.pdf" required>
                        </div>
                        <div class="col-md-2">
                            <button type="submit" class="btn btn-sm btn-primary w-100">Add rule</button>
                        </div>
                    </form>
                    <p class="small text-body-secondary mb-0">
                        Add one rule for each location. Adding a rule updates matching stored hits immediately. Auto rules can't be removed here — fix the
                        course record (Production/NIK path links, Live path, legacy folder, published slug) and they refresh on the next ingest.
                    </p>
                    <p class="small text-body-secondary mt-2 mb-0">A file rule does not narrow other folder rules for this course. Default pages such as index.html share their counts with the folder URL; query strings are ignored.</p>
                    <?php endif; ?>
                </div>
            </div>

            <div class="card">
                <div class="card-header d-flex flex-wrap justify-content-between align-items-center gap-2">
                    <span>
                        <?= count($rules) ?> rule<?= count($rules) === 1 ? '' : 's' ?>
                        <?php if ($courseFilter !== '') : ?>
                        for <strong><?= htmlspecialchars($courseNames[$courseFilter] ?? $courseFilter) ?></strong>
                        · <a href="attribution.php?<?= htmlspecialchars(analyticsQs($state)) ?>" class="small">show all</a>
                        <?php endif; ?>
                        <?php if ($hiddenKeyRules > 0) : ?>
                        <span class="text-body-secondary small">(<?= $hiddenKeyRules ?> unused beacon keys hidden · <a href="attribution.php?<?= htmlspecialchars(analyticsQs($state, ['show' => 'keys'])) ?>">show</a>)</span>
                        <?php endif; ?>
                    </span>
                    <?php if ($overlapCount > 0) : ?>
                    <span class="badge bg-warning-subtle text-warning-emphasis"><?= $overlapCount ?> nested inside another course's prefix</span>
                    <?php endif; ?>
                    <?php if ($collisionCount > 0) : ?>
                    <span class="badge bg-danger-subtle text-danger-emphasis"><?= $collisionCount ?> claiming an identical prefix</span>
                    <?php endif; ?>
                </div>
                <?php if ($rules === []) : ?>
                <div class="card-body text-body-secondary">No rules yet<?= $courseFilter !== '' ? ' for this course' : '' ?>.</div>
                <?php else : ?>
                <div class="table-responsive">
                    <table class="table table-hover table-striped align-middle mb-0" data-sortable>
                        <thead>
                            <tr>
                                <th scope="col" data-sort-key="rule">Host + path</th>
                                <th scope="col" data-sort-key="course">Course</th>
                                <th scope="col" data-sort-key="origin">Origin</th>
                                <th scope="col" class="text-end" data-sort-key="hits">Hits (<?= htmlspecialchars($range['label']) ?>)</th>
                                <th scope="col"><span class="visually-hidden">Actions</span></th>
                            </tr>
                        </thead>
                        <tbody>
                        <?php foreach ($rules as $r) : ?>
                            <tr>
                                <td class="text-break">
                                    <code><?= $r['host'] === '*' ? 'beacon data-site="' . htmlspecialchars($r['path_prefix']) . '"' : htmlspecialchars($r['host'] . $r['path_prefix']) ?></code>
                                    <?php if ($r['host'] !== '*') : ?>
                                    <span class="badge bg-light text-dark"><?= $r['match_type'] === 'exact' ? 'File only' : 'Folder and contents' ?></span>
                                    <?php endif; ?>
                                    <?php if ($r['overlaps'] !== []) : ?>
                                    <div class="small text-warning-emphasis">inside <?= htmlspecialchars(implode(', ', array_map(fn($id) => $courseNames[$id] ?? $id, $r['overlaps']))) ?> — exact file, then longest folder wins</div>
                                    <?php endif; ?>
                                    <?php if ($r['collides'] !== []) : ?>
                                    <div class="small text-danger-emphasis">
                                        same match as <?= htmlspecialchars(implode(', ', array_map(fn($id) => $courseNames[$id] ?? $id, $r['collides']))) ?> —
                                        only one course can be credited, so all this traffic goes to a single one of them.
                                        <?php if ($r['origin'] !== 'manual') :
                                            ?>Add a manual rule to choose which.<?php
                                        endif; ?>
                                    </div>
                                    <?php endif; ?>
                                </td>
                                <td><a href="<?= $base ?>/course.php?id=<?= urlencode($r['course_id']) ?>&tab=stats"><?= htmlspecialchars($courseNames[$r['course_id']] ?? $r['course_id']) ?></a></td>
                                <td><span class="badge <?= $r['origin'] === 'manual' ? 'bg-primary-subtle text-primary-emphasis' : 'bg-secondary-subtle text-secondary-emphasis' ?>"><?= htmlspecialchars($r['origin']) ?></span></td>
                                <td class="text-end" data-sort-value="<?= $r['hits'] ?>"><?= number_format($r['hits']) ?></td>
                                <td class="text-end">
                                    <?php if ($canEdit && $r['origin'] === 'manual') : ?>
                                    <form method="post" action="<?= $base ?>/analytics/course-paths.php" class="d-inline">
                                        <?= csrfField() ?>
                                        <input type="hidden" name="action" value="delete">
                                        <input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
                                        <input type="hidden" name="return" value="<?= htmlspecialchars('analytics/attribution.php?' . $returnQs) ?>">
                                        <button type="submit" class="btn btn-sm btn-link text-danger p-0" aria-label="Remove rule <?= htmlspecialchars($r['host'] . $r['path_prefix']) ?>">Remove</button>
                                    </form>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <?php endif; ?>
            </div>
        </div>
    </div>
</div>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
