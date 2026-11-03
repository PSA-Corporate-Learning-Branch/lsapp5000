<?php

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/db_connection.php';
require_once __DIR__ . '/../includes/partner_migration_service.php';

requireAuth(1);

$base = APP_BASE_PATH;
$sourceIds = [];
$developmentIds = [];
$targetId = 0;
$plan = null;
$showAll = ($_POST['show_all'] ?? $_GET['show_all'] ?? '') === '1';
$notifyAdmins = ($_POST['notify_admins'] ?? '') === '1';
$savedReport = null;
$message = getFlash();
$ready = partnerHistoryReady($db) && partnerDecommissionAccessReady($db);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    requireCSRFToken();
    try {
        if (!is_array($_POST['source_ids'] ?? []) || !is_array($_POST['development_ids'] ?? [])) {
            throw new InvalidArgumentException('Choose partners from the list.');
        }
        $sourceIds = partnerMigrationIds($_POST['source_ids'] ?? []);
        $developmentIds = partnerMigrationIds($_POST['development_ids'] ?? []);
        $targetId = (int)filter_var($_POST['target_id'] ?? 0, FILTER_VALIDATE_INT);
        $action = $_POST['action'] ?? '';
        if ($action === 'migrate') {
            $result = migratePartnerCourses(
                $db,
                Actor::fromUserRow($_SESSION['user_data']),
                $sourceIds,
                $targetId,
                $developmentIds,
                is_string($_POST['review_token'] ?? null) ? $_POST['review_token'] : '',
                generateCSRFToken(),
                $notifyAdmins
            );
            if ($result['type'] === 'success') {
                redirectWithFlash($base . '/partners/migrate.php?report=' . $result['report_id'], $result['message'], 'success');
            }
            $message = $result;
        } elseif ($action === 'preview') {
            $plan = previewPartnerMigration($db, $sourceIds, $targetId, $developmentIds, $notifyAdmins);
        } elseif ($action === 'download_psals') {
            $plan = previewPartnerMigration($db, $sourceIds, $targetId, $developmentIds, $notifyAdmins);
            if (!is_string($_POST['review_token'] ?? null)
                || !hash_equals(partnerMigrationReviewToken($plan, generateCSRFToken()), $_POST['review_token'])) {
                throw new InvalidArgumentException('The selection or its data changed since review. Review it again before downloading.');
            }
            downloadPartnerMigrationChecklist(partnerMigrationChecklist($plan));
        } elseif ($action !== 'edit') {
            throw new InvalidArgumentException('Choose Review migration to continue.');
        }
    } catch (InvalidArgumentException | RuntimeException $e) {
        $message = ['message' => $e instanceof PDOException ? 'Could not load the migration. Please try again.' : $e->getMessage(), 'type' => 'danger'];
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'GET' && isset($_GET['report'])) {
    $savedReport = partnerMigrationReport($db, (int)filter_var($_GET['report'], FILTER_VALIDATE_INT));
    if ($savedReport === null) {
        http_response_code(404);
        $message = ['message' => 'Migration checklist not found.', 'type' => 'danger'];
    } elseif (($_GET['download'] ?? '') === 'psals') {
        downloadPartnerMigrationChecklist($savedReport['checklist'], $savedReport['id']);
    }
}

$partners = partnerMigrationOptions($db, $showAll);
$recentReports = recentPartnerMigrationReports($db);
$e = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES);
$page_title = 'Migrate Partner Courses';
include __DIR__ . '/../includes/header.php';
?>
<div class="container-fluid p-4">
    <div class="bg-body-secondary-subtle p-4 mb-4 rounded">
        <h1 class="mb-2">Migrate Partner Courses</h1>
        <p class="text-body-secondary mb-0">Combine learning partners by moving all their courses to one destination.</p>
    </div>
    <?php $activePartnersTab = 'migrate';
    include __DIR__ . '/includes/tabs.php'; ?>

    <?php if ($message !== null) : ?>
        <div class="alert alert-<?= $e($message['type']) ?>" role="status"><?= $e($message['message']) ?></div>
    <?php endif; ?>

    <?php if ($savedReport !== null) : ?>
        <?php $elmChecklist = $savedReport['checklist']; ?>
        <h2 class="h4">Migration completed</h2>
        <p>
            <?= (int)$elmChecklist['course_count'] ?> courses moved to <strong><?= $e((string)$elmChecklist['target']['name']) ?></strong>
            on <?= $e((string)$savedReport['created_at']) ?> by <?= $e((string)$savedReport['actor']) ?>.
            This checklist records the courses and identifiers at the time of migration.
        </p>
        <?php $migrationChecklist = $elmChecklist;
        $migrationCompleted = true;
        include __DIR__ . '/includes/migration_notifications.php'; ?>
        <?php if ($elmChecklist['psals_courses'] !== []) : ?>
            <a class="btn btn-outline-primary mb-3" href="<?= $base ?>/partners/migrate.php?report=<?= $savedReport['id'] ?>&amp;download=psals">Download ELM checklist (CSV)</a>
        <?php endif; ?>
        <?php include __DIR__ . '/includes/migration_psals.php'; ?>
        <p><a href="<?= $base ?>/partners/migrate.php">Start another migration</a></p>
    <?php elseif (!$ready) : ?>
        <div class="alert alert-warning">
            Partner migration setup needs to be installed before courses can be migrated.
            Run <code>php tools/migrate_course_partner_history.php</code> and
            <code>php tools/migrate_partner_decommission_access.php</code> during deployment, then reload this page.
        </div>
    <?php elseif ($plan !== null) : ?>
        <h2 class="h4">Review migration</h2>
        <p class="fs-5">
            Move <strong><?= $plan['course_count'] ?> courses</strong> from <?= count($plan['sources']) ?> partners to
            <strong><?= $e((string)$plan['target']['name']) ?></strong> (ID <?= (int)$plan['target']['id'] ?>).
        </p>
        <p><?= $plan['hub_count'] ?> of these courses currently qualify for the LearningHUB feed.</p>
        <div class="table-responsive">
            <table class="table align-middle">
                <thead>
                    <tr><th scope="col">Source partner</th><th scope="col">Courses</th><th scope="col">PSALS</th><th scope="col">After migration</th></tr>
                </thead>
                <tbody>
                    <?php foreach ($plan['sources'] as $source) : ?>
                    <tr>
                        <th scope="row"><?= $e((string)$source['partner']['name']) ?></th>
                        <td><?= count($source['courses']) ?></td>
                        <td><?= (int)$source['partner']['psals_count'] ?></td>
                        <td>
                            Learning partner decommissioned; <?= count($source['contacts']) ?> contact memberships retired.
                            <?php if ($source['keep_development']) : ?>
                                <?php if ($source['development_partner'] === null) : ?>
                                    Create a development partner with the same name and credit it on these courses.
                                <?php else : ?>
                                    <?= $source['development_partner']['status'] === 'active' ? 'Use' : 'Reactivate' ?>
                                    existing development partner #<?= (int)$source['development_partner']['id'] ?> and credit it on these courses.
                                <?php endif; ?>
                            <?php endif; ?>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <ul>
            <li>All course statuses are included. Course IDs, links, publication settings, and existing development credits stay the same.</li>
            <li>Source partners become inactive and remain available for history. Each course records its previous and new partner, date, and actor.</li>
            <li>Old partner names and <?= count($plan['aliases']) ?> existing import aliases will resolve to the destination.</li>
            <li>All <?= $plan['contact_count'] ?> active contact memberships on the source partners will be retired. Their administrators must request access to the destination through LearningHUB.</li>
            <li>LearningHUB changes appear after the next feed publish and WordPress sync.</li>
        </ul>
        <?php $migrationChecklist = partnerMigrationChecklist($plan);
        $migrationCompleted = false;
        include __DIR__ . '/includes/migration_notifications.php'; ?>
        <?php if ($plan['psals_courses'] !== []) : ?>
            <button type="submit" form="migration-review" name="action" value="download_psals" class="btn btn-outline-primary mb-3">Download ELM checklist (CSV)</button>
        <?php endif; ?>
        <?php $elmChecklist = partnerMigrationChecklist($plan);
        include __DIR__ . '/includes/migration_psals.php'; ?>
        <details class="mb-4">
            <summary>View all <?= $plan['course_count'] ?> courses</summary>
            <?php foreach ($plan['sources'] as $source) : ?>
                <h3 class="h6 mt-3"><?= $e((string)$source['partner']['name']) ?></h3>
                <?php if ($source['courses'] === []) : ?>
                    <p class="text-body-secondary">No courses. The partner will still be decommissioned.</p>
                <?php else : ?>
                    <ul>
                        <?php foreach ($source['courses'] as $course) : ?>
                            <li>
                                <a href="<?= $base ?>/course.php?id=<?= urlencode((string)$course['course_id']) ?>"><?= $e((string)$course['course_name']) ?></a>
                                <span class="text-body-secondary">(<?= $e((string)$course['status']) ?>; <?= $e((string)$course['course_id']) ?>)</span>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                <?php endif; ?>
            <?php endforeach; ?>
        </details>
        <form id="migration-review" method="post" action="<?= $base ?>/partners/migrate.php" class="d-flex flex-wrap gap-2">
            <?= csrfField() ?>
            <input type="hidden" name="notify_admins" value="<?= $notifyAdmins ? '1' : '0' ?>">
            <input type="hidden" name="show_all" value="<?= $showAll ? '1' : '0' ?>">
            <input type="hidden" name="target_id" value="<?= $targetId ?>">
            <input type="hidden" name="review_token" value="<?= $e(partnerMigrationReviewToken($plan, generateCSRFToken())) ?>">
            <?php foreach ($sourceIds as $id) : ?>
                <input type="hidden" name="source_ids[]" value="<?= $id ?>">
            <?php endforeach; ?>
            <?php foreach ($developmentIds as $id) : ?>
                <input type="hidden" name="development_ids[]" value="<?= $id ?>">
            <?php endforeach; ?>
            <button type="submit" name="action" value="migrate" class="btn btn-primary">Move <?= $plan['course_count'] ?> courses</button>
            <button type="submit" name="action" value="edit" class="btn btn-outline-secondary">Change selection</button>
        </form>
    <?php else : ?>
        <?php if ($recentReports !== []) : ?>
            <details class="mb-4">
                <summary>Recent migration checklists</summary>
                <ul class="mt-2">
                    <?php foreach ($recentReports as $report) : ?>
                        <li><a href="<?= $base ?>/partners/migrate.php?report=<?= (int)$report['id'] ?>"><?= $e((string)$report['created_at']) ?> — <?= $e((string)$report['actor']) ?></a></li>
                    <?php endforeach; ?>
                </ul>
            </details>
        <?php endif; ?>
        <form method="get" action="<?= $base ?>/partners/migrate.php" class="d-flex flex-wrap align-items-end gap-2 mb-4">
            <div>
                <label for="show_all" class="form-label">Source partner status</label>
                <select id="show_all" name="show_all" class="form-select">
                    <option value="0" <?= !$showAll ? 'selected' : '' ?>>Active partners only</option>
                    <option value="1" <?= $showAll ? 'selected' : '' ?>>All statuses</option>
                </select>
            </div>
            <button type="submit" class="btn btn-outline-secondary">Apply filter</button>
        </form>
        <form method="post" action="<?= $base ?>/partners/migrate.php">
            <?= csrfField() ?>
            <input type="hidden" name="show_all" value="<?= $showAll ? '1' : '0' ?>">
            <div class="card mb-4">
                <div class="card-body">
                    <h2 class="h5">1. Choose the destination</h2>
                    <label for="target_id" class="form-label">Move all selected partners’ courses to</label>
                    <select class="form-select" id="target_id" name="target_id" required>
                        <option value="">Choose an active learning partner</option>
                        <?php foreach ($partners as $partner) : ?>
                            <?php if ($partner['status'] === 'active') : ?>
                                <option value="<?= (int)$partner['id'] ?>" <?= $targetId === (int)$partner['id'] ? 'selected' : '' ?>>
                                    <?= $e((string)$partner['name']) ?> (ID <?= (int)$partner['id'] ?>)
                                </option>
                            <?php endif; ?>
                        <?php endforeach; ?>
                    </select>
                </div>
            </div>
            <fieldset>
                <legend class="h5">2. Select the partners to move courses from</legend>
                <p id="source-help">
                    Selected partners will become inactive. To preserve a partner’s development contribution,
                    also select “Keep as development partner”; it will be credited on all its moved courses.
                </p>
                <div class="table-responsive position-relative">
                    <table class="table table-hover align-middle" aria-describedby="source-help">
                        <thead>
                            <tr>
                                <th scope="col">Move courses</th>
                                <th scope="col">Partner</th>
                                <th scope="col">Status</th>
                                <th scope="col">Courses</th>
                                <th scope="col">PSALS</th>
                                <th scope="col">Keep as development partner</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($partners as $partner) :
                                $id = (int)$partner['id']; ?>
                            <tr>
                                <td>
                                    <input type="checkbox" class="form-check-input" name="source_ids[]" value="<?= $id ?>" id="source-<?= $id ?>"
                                           <?= in_array($id, $sourceIds, true) ? 'checked' : '' ?>>
                                </td>
                                <th scope="row">
                                    <label for="source-<?= $id ?>"><?= $e((string)$partner['name']) ?></label>
                                    <span class="text-body-secondary small fw-normal">#<?= $id ?></span>
                                </th>
                                <td><?= $e(ucfirst((string)$partner['status'])) ?></td>
                                <td><?= (int)$partner['course_count'] ?></td>
                                <td><?= (int)$partner['psals_count'] ?></td>
                                <td>
                                    <input type="checkbox" class="form-check-input" name="development_ids[]" value="<?= $id ?>" id="development-<?= $id ?>"
                                           <?= in_array($id, $developmentIds, true) ? 'checked' : '' ?>>
                                    <label class="visually-hidden" for="development-<?= $id ?>">Keep <?= $e((string)$partner['name']) ?> as a development partner</label>
                                </td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </fieldset>
            <p class="text-body-secondary">All courses move together, including drafts and inactive courses. Source partner contacts are retired; administrators must request access to the destination.</p>
            <div class="card mb-4">
                <div class="card-body">
                    <h2 class="h5">3. Notify retired admins (optional)</h2>
                    <div class="form-check">
                        <input type="checkbox" class="form-check-input" id="notify_admins" name="notify_admins" value="1"
                               aria-describedby="notify-admins-help" <?= $notifyAdmins ? 'checked' : '' ?>>
                        <label class="form-check-label" for="notify_admins">Email retired admins about the merge</label>
                    </div>
                    <p id="notify-admins-help" class="text-body-secondary mt-2 mb-0">
                        Tell each person their previous partner has merged and their admin access has been turned off.
                        Include the new partner’s dashboard link so they can re-request access.
                        You can review recipients and an example email before moving the courses.
                    </p>
                </div>
            </div>
            <button type="submit" name="action" value="preview" class="btn btn-primary">Review migration</button>
        </form>
    <?php endif; ?>
</div>
<?php include __DIR__ . '/../includes/footer.php'; ?>
