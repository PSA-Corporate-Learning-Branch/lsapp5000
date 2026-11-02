<?php

/** @var array<string, mixed> $elmChecklist */
/** @var string $base */
/** @var Closure(string): string $e */
$psalsCourses = $elmChecklist['psals_courses'];
$syncCount = count(array_filter($psalsCourses, static fn (array $course): bool => (int)$course['hub_include_sync'] === 1));
?>
<section class="card mb-4" aria-labelledby="psals-heading">
    <div class="card-header">
        <h2 id="psals-heading" class="h5 mb-0">PSA Learning System (PSALS): ELM follow-up</h2>
    </div>
    <div class="card-body">
        <?php if ($psalsCourses === []) : ?>
            <p class="mb-0">No PSA Learning System courses are included in this migration.</p>
        <?php else : ?>
            <p>
                <strong><?= count($psalsCourses) ?> PSALS courses need their Learning Partner keyword reviewed in ELM.</strong>
                <?= $syncCount ?> have “Include in sync” enabled; <?= count($psalsCourses) - $syncCount ?> have it disabled.
                All course statuses are listed. Migration preserves these settings.
            </p>
            <p class="alert alert-warning">
                Moving courses in LSApp does not update ELM. A course without a Learning Partner keyword
                (keyword type <strong>1039</strong>) is excluded from the catalog import and may be removed from the LearningHUB feed.
                Give this checklist to the ELM administrator responsible for these courses.
            </p>
            <ol>
                <li>
                    Confirm the destination Learning Partner keyword in ELM. In
                    <a href="<?= $base ?>/partners/aliases.php">Partner Aliases</a>, map its exact text to
                    <strong><?= $e((string)$elmChecklist['target']['name']) ?></strong> (partner #<?= (int)$elmChecklist['target']['id'] ?>).
                    Add the mapping before changing the ELM keyword if it does not already exist.
                </li>
                <li>
                    Open each course below in ELM using its Item Code or ELM Course ID. Replace the old
                    <strong>Learning Partner keyword (type 1039)</strong> with the destination keyword and save.
                    Leave exactly one Learning Partner keyword on the course; keep its other keyword types,
                    Item Code, and ELM Course ID unchanged. Confirm missing identifiers before editing.
                </li>
                <li>
                    Keep the old aliases mapped to the destination while ELM is being updated. The migration redirects these aliases,
                    so old keyword values can still resolve during the transition. This does not add a missing keyword in ELM.
                </li>
                <li>
                    Re-export <code>GBC_ATWORK_CATALOG_KEYWORDS</code> and <code>GBC_LEARNINGHUB_SYNC2</code>, then run
                    <a href="<?= $base ?>/sync/index.php?tab=courses">Course Catalog Sync</a> with both fresh files.
                    Check unresolved alias warnings and confirm the expected courses still sync to the destination.
                    Retain existing sync exclusions; review inactive courses before reactivating them.
                </li>
            </ol>
            <details class="mb-3">
                <summary>Partner names and aliases redirected by this migration</summary>
                <ul class="mt-2">
                    <?php foreach ($elmChecklist['alias_names'] as $alias) : ?>
                        <li><?= $e((string)$alias) ?> → <?= $e((string)$elmChecklist['target']['name']) ?></li>
                    <?php endforeach; ?>
                </ul>
                <p class="small text-body-secondary">These are LSApp mappings, not a live list of the keywords currently assigned in ELM.</p>
            </details>
            <div class="table-responsive position-relative">
                <table class="table align-middle">
                    <caption>PSALS courses in this migration, including inactive courses and courses with Include in sync disabled.</caption>
                    <thead>
                        <tr>
                            <th scope="col">Course</th>
                            <th scope="col">Previous partner</th>
                            <th scope="col">Status</th>
                            <th scope="col">ELM Item Code</th>
                            <th scope="col">ELM Course ID</th>
                            <th scope="col">Include in sync</th>
                            <th scope="col">ELM</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($psalsCourses as $course) :
                            $elmUrl = partnerMigrationElmEditUrl($course['elm_course_id']); ?>
                            <tr>
                                <th scope="row">
                                    <a href="<?= $base ?>/course.php?id=<?= urlencode((string)$course['course_id']) ?>"><?= $e((string)$course['course_name']) ?></a>
                                    <span class="small text-body-secondary fw-normal d-block">LSApp <?= $e((string)$course['course_id']) ?></span>
                                </th>
                                <td><?= $e((string)$course['source_partner_name']) ?></td>
                                <td><?= $e((string)$course['status']) ?></td>
                                <td><?= $e(trim((string)$course['item_code']) ?: 'Not recorded — confirm in ELM') ?></td>
                                <td><?= $e(trim((string)$course['elm_course_id']) ?: 'Not recorded — confirm in ELM') ?></td>
                                <td><?= (int)$course['hub_include_sync'] ? 'Yes' : 'No' ?></td>
                                <td>
                                    <?php if ($elmUrl !== null) : ?>
                                        <a href="<?= $e($elmUrl) ?>" target="_blank" rel="noopener">Edit in ELM<span class="visually-hidden">: <?= $e((string)$course['course_name']) ?> (opens in a new tab)</span></a>
                                    <?php else : ?>
                                        Search by Item Code or name
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </div>
</section>
