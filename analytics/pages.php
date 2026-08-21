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

$filters = [
    'source' => $state['source'],
    'host' => trim((string)($_GET['host'] ?? '')),
    'prefix' => trim((string)($_GET['prefix'] ?? '')),
    'type' => in_array($_GET['type'] ?? '', ['page', 'download'], true) ? (string)$_GET['type'] : '',
    'attributed' => in_array($_GET['attributed'] ?? '', ['yes', 'no'], true) ? (string)$_GET['attributed'] : '',
    'course_id' => trim((string)($_GET['course_id'] ?? '')),
];
$sort = in_array($_GET['sort'] ?? '', ['hits', 'visitors', 'path', 'last_hit'], true) ? (string)$_GET['sort'] : 'hits';
$dir = ($_GET['dir'] ?? 'desc') === 'asc' ? 'asc' : 'desc';
$perPage = 50;
$pageNo = max(1, validateInt($_GET['page'] ?? '1', 1, 100000) ?? 1);

$result = analyticsTopPages($aDb, $range['from'], $range['to'], $filters, $sort, $dir, $perPage, ($pageNo - 1) * $perPage, $state['identifiable_from']);
$rows = $result['rows'];
$total = $result['total'];
$pageCount = max(1, (int)ceil($total / $perPage));
$courseNames = analyticsCourseNames($db, array_column($rows, 'course_id'));
$hostOptions = array_values(array_unique(array_filter(array_map(fn($s) => $s['host'], $state['sources']))));

$filterQs = fn(array $over = []) => analyticsQs($state, array_merge([
    'host' => $filters['host'], 'prefix' => $filters['prefix'], 'type' => $filters['type'],
    'attributed' => $filters['attributed'], 'course_id' => $filters['course_id'], 'sort' => $sort, 'dir' => $dir,
], $over));
$sortLink = function (string $col, string $label) use ($sort, $dir, $filterQs): string {
    $nextDir = ($sort === $col && $dir === 'desc') ? 'asc' : 'desc';
    $icon = $sort === $col ? ($dir === 'asc' ? ' <i class="bi bi-chevron-up small" aria-hidden="true"></i>' : ' <i class="bi bi-chevron-down small" aria-hidden="true"></i>') : '';
    return '<a href="pages.php?' . htmlspecialchars($filterQs(['sort' => $col, 'dir' => $nextDir, 'page' => null])) . '" class="text-decoration-none text-reset">' . $label . $icon . '</a>';
};

$page_title = 'Analytics — Pages';
require_once __DIR__ . '/../includes/header.php';
?>

<div class="container-fluid">
    <div class="row">
        <?php analyticsRenderSidebar($base, 'pages', $state, $status, $base . '/analytics/pages.php'); ?>

        <div class="col p-4">
            <div class="bg-body-secondary-subtle p-4 rounded-top mb-0">
                <h1 class="h3 mb-1">Pages</h1>
                <p class="text-body-secondary mb-0"><?= number_format($total) ?> distinct page<?= $total === 1 ? '' : 's' ?> with traffic — <?= htmlspecialchars($range['label']) ?>.</p>
            </div>
            <div class="card border-top-0 rounded-top-0">
                <div class="card-body border-bottom">
                    <form method="get" action="pages.php" class="row g-2 align-items-end">
                        <input type="hidden" name="range" value="<?= htmlspecialchars($range['preset']) ?>">
                        <?php if ($range['preset'] === 'custom') : ?>
                        <input type="hidden" name="from" value="<?= htmlspecialchars($range['from']) ?>">
                        <input type="hidden" name="to" value="<?= htmlspecialchars($range['to']) ?>">
                        <?php endif; ?>
                        <?php if ($state['source'] !== '') : ?>
                        <input type="hidden" name="source" value="<?= htmlspecialchars($state['source']) ?>">
                        <?php endif; ?>
                        <div class="col-md-3">
                            <label for="p-host" class="form-label small mb-1">Host</label>
                            <select id="p-host" name="host" class="form-select form-select-sm">
                                <option value="">Any</option>
                                <?php foreach ($hostOptions as $h) : ?>
                                <option value="<?= htmlspecialchars($h) ?>" <?= $filters['host'] === $h ? 'selected' : '' ?>><?= htmlspecialchars($h) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-3">
                            <label for="p-prefix" class="form-label small mb-1">Path starts with</label>
                            <input type="text" id="p-prefix" name="prefix" value="<?= htmlspecialchars($filters['prefix']) ?>" class="form-control form-control-sm" placeholder="/learning/">
                        </div>
                        <div class="col-md-2">
                            <label for="p-type" class="form-label small mb-1">Type</label>
                            <select id="p-type" name="type" class="form-select form-select-sm">
                                <option value="">Any</option>
                                <option value="page" <?= $filters['type'] === 'page' ? 'selected' : '' ?>>Pages</option>
                                <option value="download" <?= $filters['type'] === 'download' ? 'selected' : '' ?>>Downloads</option>
                            </select>
                        </div>
                        <div class="col-md-2">
                            <label for="p-attributed" class="form-label small mb-1">Attributed</label>
                            <select id="p-attributed" name="attributed" class="form-select form-select-sm">
                                <option value="">Any</option>
                                <option value="yes" <?= $filters['attributed'] === 'yes' ? 'selected' : '' ?>>To a course</option>
                                <option value="no" <?= $filters['attributed'] === 'no' ? 'selected' : '' ?>>Not attributed</option>
                            </select>
                        </div>
                        <?php if ($filters['course_id'] !== '') : ?>
                        <input type="hidden" name="course_id" value="<?= htmlspecialchars($filters['course_id']) ?>">
                        <?php endif; ?>
                        <div class="col-md-2">
                            <button type="submit" class="btn btn-sm btn-primary w-100">Filter</button>
                        </div>
                    </form>
                    <?php if ($filters['course_id'] !== '') : ?>
                    <p class="small mb-0 mt-2">Showing pages attributed to <strong><?= htmlspecialchars($courseNames[$filters['course_id']] ?? $filters['course_id']) ?></strong>
                        · <a href="pages.php?<?= htmlspecialchars($filterQs(['course_id' => null, 'page' => null])) ?>">clear</a></p>
                    <?php endif; ?>
                </div>
                <?php if ($rows === []) : ?>
                <div class="card-body text-body-secondary">No pages match.</div>
                <?php else : ?>
                <div class="table-responsive">
                    <table class="table table-hover table-striped align-middle mb-0">
                        <thead>
                            <tr>
                                <th scope="col"><?= $sortLink('path', 'Page') ?></th>
                                <th scope="col">Course</th>
                                <th scope="col" class="text-end"><?= $sortLink('hits', 'Hits') ?></th>
                                <?php $visitorsApproxMark = $range['from'] < $state['identifiable_from']
                                    ? ' ' . analyticsApproxMark(true, $state['approx_note'])
                                    : ''; ?>
                                <th scope="col" class="text-end"><?= $sortLink('visitors', 'Visitors') ?><?= $visitorsApproxMark ?></th>
                                <th scope="col" class="text-end"><?= $sortLink('last_hit', 'Last hit') ?></th>
                            </tr>
                        </thead>
                        <tbody>
                        <?php foreach ($rows as $r) : ?>
                            <tr>
                                <td class="text-break">
                                    <span class="text-body-secondary small"><?= htmlspecialchars($r['host']) ?></span><br>
                                    <a href="https://<?= htmlspecialchars($r['host'] . $r['path']) ?>" target="_blank" rel="noopener" class="text-decoration-none"><?= htmlspecialchars($r['path']) ?><i class="bi bi-box-arrow-up-right ms-1 small opacity-50" aria-hidden="true"></i></a>
                                    <?php if ($r['hit_type'] === 'download') :
                                        ?><span class="badge bg-secondary-subtle text-secondary-emphasis ms-1">download</span><?php
                                    endif; ?>
                                </td>
                                <td>
                                    <?php if ($r['course_id']) : ?>
                                    <a href="<?= $base ?>/course.php?id=<?= urlencode($r['course_id']) ?>&tab=stats"><?= htmlspecialchars($courseNames[$r['course_id']] ?? $r['course_id']) ?></a>
                                    <?php elseif ((int)($r['course_count'] ?? 0) > 1) : ?>
                                    <abbr title="Several courses are served from this path — beacon URLs omit query strings, so their traffic cannot be told apart here." class="text-decoration-none text-body-secondary"><?= (int)$r['course_count'] ?> courses</abbr>
                                    <?php else : ?>
                                    <span class="text-body-secondary">—</span>
                                    <?php endif; ?>
                                </td>
                                <td class="text-end"><?= number_format((int)$r['hits']) ?></td>
                                <td class="text-end"><?= analyticsVisitorsCell($r, $state['approx_note']) ?></td>
                                <td class="text-end text-nowrap"><?= htmlspecialchars(date('j M Y', strtotime((string)$r['last_hit']))) ?></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                    <?php if ($pageCount > 1) : ?>
                <div class="card-footer d-flex justify-content-between align-items-center small">
                    <span>Page <?= $pageNo ?> of <?= $pageCount ?></span>
                    <nav aria-label="Pages pagination">
                        <ul class="pagination pagination-sm mb-0">
                            <li class="page-item <?= $pageNo <= 1 ? 'disabled' : '' ?>"><a class="page-link" href="pages.php?<?= htmlspecialchars($filterQs(['page' => $pageNo - 1])) ?>">Previous</a></li>
                            <li class="page-item <?= $pageNo >= $pageCount ? 'disabled' : '' ?>"><a class="page-link" href="pages.php?<?= htmlspecialchars($filterQs(['page' => $pageNo + 1])) ?>">Next</a></li>
                        </ul>
                    </nav>
                </div>
                    <?php endif; ?>
                <?php endif; ?>
            </div>
        </div>
    </div>
</div>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
