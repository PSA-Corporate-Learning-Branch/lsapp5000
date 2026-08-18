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
$depth = validateInt($_GET['depth'] ?? '3', 1, 6) ?? 3;
$folders = analyticsUnattributedFolders($aDb, $range['from'], $range['to'], $depth, 150, $state['source'] !== '' ? $state['source'] : null);
$canEdit = isAdmin();

$page_title = 'Analytics — Unattributed';
require_once __DIR__ . '/../includes/header.php';
?>

<div class="container-fluid">
    <div class="row">
        <?php analyticsRenderSidebar($base, 'unattributed', $state, $status, $base . '/analytics/unattributed.php'); ?>

        <div class="col p-4">
            <div class="bg-body-secondary-subtle p-4 rounded-top mb-0">
                <h1 class="h3 mb-1">Unattributed traffic</h1>
                <p class="text-body-secondary mb-0">Folders with hits that no course claims — <?= htmlspecialchars($range['label']) ?>. The worklist for attribution rules; also where non-course content (hub pages, shared resources) shows up.</p>
            </div>
            <div class="card border-top-0 rounded-top-0">
                <div class="card-body border-bottom">
                    <form method="get" action="unattributed.php" class="d-flex flex-wrap align-items-end gap-2">
                        <input type="hidden" name="range" value="<?= htmlspecialchars($range['preset']) ?>">
                        <?php if ($range['preset'] === 'custom') : ?>
                        <input type="hidden" name="from" value="<?= htmlspecialchars($range['from']) ?>">
                        <input type="hidden" name="to" value="<?= htmlspecialchars($range['to']) ?>">
                        <?php endif; ?>
                        <?php if ($state['source'] !== '') : ?>
                        <input type="hidden" name="source" value="<?= htmlspecialchars($state['source']) ?>">
                        <?php endif; ?>
                        <div>
                            <label for="u-depth" class="form-label small mb-1">Group by folder depth</label>
                            <select id="u-depth" name="depth" class="form-select form-select-sm">
                                <?php for ($d = 1; $d <= 6; $d++) : ?>
                                <option value="<?= $d ?>" <?= $depth === $d ? 'selected' : '' ?>><?= $d ?> segment<?= $d === 1 ? '' : 's' ?></option>
                                <?php endfor; ?>
                            </select>
                        </div>
                        <button type="submit" class="btn btn-sm btn-primary">Apply</button>
                        <span class="small text-body-secondary ms-2">Deeper groups isolate individual course folders; shallower ones show whole areas.</span>
                    </form>
                </div>
                <?php if ($folders === []) : ?>
                <div class="card-body text-body-secondary">Everything in this range is attributed to a course (or there is no traffic yet).</div>
                <?php else : ?>
                <div class="table-responsive">
                    <table class="table table-hover table-striped align-middle mb-0" data-sortable>
                        <thead>
                            <tr>
                                <th scope="col" data-sort-key="folder">Folder</th>
                                <th scope="col" class="text-end" data-sort-key="hits">Hits</th>
                                <th scope="col" class="text-end" data-sort-key="visitors">Visitors</th>
                                <th scope="col" class="text-end" data-sort-key="pages">Pages</th>
                                <th scope="col"><span class="visually-hidden">Actions</span></th>
                            </tr>
                        </thead>
                        <tbody>
                        <?php foreach ($folders as $f) : ?>
                            <tr>
                                <td class="text-break">
                                    <span class="text-body-secondary small"><?= htmlspecialchars($f['host']) ?></span><br>
                                    <a href="pages.php?<?= htmlspecialchars(analyticsQs($state, ['host' => $f['host'], 'prefix' => $f['prefix'], 'attributed' => 'no'])) ?>" class="text-decoration-none"><?= htmlspecialchars($f['prefix']) ?></a>
                                </td>
                                <td class="text-end" data-sort-value="<?= htmlspecialchars((string)(int)$f['hits']) ?>"><?= htmlspecialchars(number_format((int)$f['hits'])) ?></td>
                                <td class="text-end" data-sort-value="<?= htmlspecialchars((string)(int)$f['visitors']) ?>"><?= htmlspecialchars(number_format((int)$f['visitors'])) ?></td>
                                <td class="text-end" data-sort-value="<?= htmlspecialchars((string)(int)$f['pages']) ?>"><?= htmlspecialchars(number_format((int)$f['pages'])) ?></td>
                                <td class="text-end text-nowrap">
                                    <?php if ($canEdit) : ?>
                                    <a href="attribution.php?<?= htmlspecialchars(analyticsQs($state, ['host' => $f['host'], 'prefix' => $f['prefix']])) ?>#add-rule" class="btn btn-sm btn-outline-primary">Assign to course</a>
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
