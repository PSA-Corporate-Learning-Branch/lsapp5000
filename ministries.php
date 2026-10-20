<?php

require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/ministry_service.php';

requireAuth();

$ministries = getMinistries($db, true);
$ministriesBySector = [];
foreach ($ministries as $ministry) {
    $ministriesBySector[$ministry['sector']][] = $ministry;
}
ksort($ministriesBySector, SORT_NATURAL | SORT_FLAG_CASE);

$page_title = 'Ministries';
require __DIR__ . '/includes/header.php';
?>

<style>
    .ministries-table thead {
        --bs-table-bg: var(--bs-tertiary-bg);
        --bs-table-color: var(--bs-body-color);
    }
</style>

<div class="container py-4">
    <h1 class="mb-2">Ministries</h1>
    <p class="text-body-secondary mb-4">
        Updated weekly from the
        <a href="https://github.com/bcgov/ministry-org-names">BC government ministry directory</a>.
        Inactive ministries are retained for historical reference.
    </p>

    <?php if ($ministries === []) : ?>
        <div class="alert alert-info" role="status">
            No ministries have been synced yet. The directory will appear after the first scheduled sync.
        </div>
    <?php else : ?>
        <p class="text-body-secondary">
            <?= count($ministries) ?> <?= count($ministries) === 1 ? 'ministry' : 'ministries' ?>
            across <?= count($ministriesBySector) ?> <?= count($ministriesBySector) === 1 ? 'sector' : 'sectors' ?>
        </p>
        <?php foreach ($ministriesBySector as $sector => $sectorMinistries) : ?>
            <section class="card mb-4">
                <div class="card-header d-flex align-items-center justify-content-between gap-3">
                    <h2 class="h5 mb-0"><?= htmlspecialchars($sector) ?></h2>
                    <span class="badge bg-secondary-subtle text-secondary-emphasis">
                        <?= count($sectorMinistries) ?> <?= count($sectorMinistries) === 1 ? 'ministry' : 'ministries' ?>
                    </span>
                </div>
                <div class="table-responsive">
                    <table class="table table-striped table-hover align-middle mb-0 ministries-table">
                        <caption class="visually-hidden">Ministries in <?= htmlspecialchars($sector) ?></caption>
                        <thead>
                            <tr>
                                <th scope="col" class="ps-3 w-75">Ministry</th>
                                <th scope="col">Acronym</th>
                                <th scope="col" class="pe-3">Status</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($sectorMinistries as $ministry) : ?>
                                <tr>
                                    <th scope="row" class="ps-3 fw-normal">
                                        <?= htmlspecialchars($ministry['name']) ?>
                                    </th>
                                    <td><?= htmlspecialchars($ministry['acronym']) ?></td>
                                    <td class="pe-3">
                                        <?php if ((int)$ministry['is_active'] === 1) : ?>
                                            <span class="badge bg-success-subtle text-success-emphasis">Active</span>
                                        <?php else : ?>
                                            <span class="badge bg-secondary-subtle text-secondary-emphasis">Inactive</span>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </section>
        <?php endforeach; ?>
    <?php endif; ?>
</div>

<?php require __DIR__ . '/includes/footer.php'; ?>
