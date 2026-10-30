<?php
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/db_connection.php';
require_once __DIR__ . '/includes/partner_service.php';
require_once __DIR__ . '/includes/Parsedown.php';
require_once __DIR__ . '/includes/person_profile_service.php';


requireAuth();

$base = APP_BASE_PATH;
$partner_id = $_GET['id'] ?? null;

if (!$partner_id) {
    header('Location: ' . $base . '/partners/');
    exit;
}

$stmt = $db->prepare("SELECT * FROM partners WHERE id = ?");
$stmt->execute([$partner_id]);
$partner = $stmt->fetch();

if (!$partner) {
    header('Location: ' . $base . '/partners/');
    exit;
}

if (!isAdmin() && ($partner['status'] ?? '') !== 'active') {
    http_response_code(404);
    exit('Partner not found');
}

$isDecommissioned = $partner['status'] === 'inactive';
$decommission = $isDecommissioned ? partnerDecommissionDetails($db, (int)$partner_id) : null;

// Partner contacts, identity resolved from `people` (#453 phase 3b).
$contacts = partnerContactsForDisplay($db, (int)$partner_id);

// Get associated courses
$courseStmt = $db->prepare("
    SELECT c.course_id, c.course_name, c.course_short, c.course_name_slug, c.status, dm.name AS method, c.platform,
           c.registration_link, c.hub_published, c.elm_course_id
    FROM courses c
    LEFT JOIN delivery_methods dm ON dm.id = c.delivery_method_id
    WHERE c.learninghub_partner_id = ?
    ORDER BY c.course_name
");
$courseStmt->execute([$partner_id]);
$allCourses = $courseStmt->fetchAll();

$activeCourses = array_filter($allCourses, fn($c) => $c['status'] === 'Active');
$inactiveCourses = array_filter($allCourses, fn($c) => $c['status'] === 'Inactive');
$draftCourses = array_filter($allCourses, fn($c) => in_array($c['status'], ['Draft', 'Request', 'Requested']));

// Group active courses by platform
$coursesByPlatform = [];
foreach ($activeCourses as $course) {
    $platform = $course['platform'] ?: 'No Platform';
    $coursesByPlatform[$platform][] = $course;
}
ksort($coursesByPlatform);
if (isset($coursesByPlatform['No Platform'])) {
    $noPlatform = $coursesByPlatform['No Platform'];
    unset($coursesByPlatform['No Platform']);
    $coursesByPlatform['No Platform'] = $noPlatform;
}

$parsedown = new Parsedown();
$parsedown->setSafeMode(true);

$page_title = htmlspecialchars($partner['name']);
include 'includes/header.php';
?>
    <div class="container-fluid">
        <div class="row">
            <!-- Sidebar -->
            <div class="col-md-3 bg-body-tertiary border-end p-4" style="min-height: 100vh;">
                <div data-pf-anchor="partner-identity">
                <div class="text-center mb-3">
                    <i class="bi bi-building fs-1"></i>
                </div>
                <h1 class="h5 text-center mb-1"><?= htmlspecialchars($partner['name']) ?><?= docInfoIcon('docs/guides/partners.md', 'About Learning Partners') ?></h1>
                <p class="text-center">
                    <span class="badge bg-<?= $partner['status'] === 'active' ? 'success' : 'secondary' ?>">
                        <?= $isDecommissioned ? 'Decommissioned' : htmlspecialchars(ucfirst($partner['status'] ?? '')) ?>
                    </span>
                </p>
                </div><!-- /[data-pf-anchor="partner-identity"] -->

                <!-- Actions (hoisted to top-of-sidebar — #60) -->
                <div data-pf-anchor="partner-actions">
                    <?php if ($partner['status'] === 'active' && !empty($partner['slug'])) : ?>
                        <a href="https://corporatelearning.gww.gov.bc.ca/learninghub/learning_partner/<?= urlencode($partner['slug']) ?>/" target="_blank" rel="noopener" class="btn btn-primary btn-sm w-100 mb-2">
                            <i class="bi bi-box-arrow-up-right me-1"></i> View on Hub
                        </a>
                    <?php endif; ?>
                    <?php if ($partner['link']) : ?>
                        <a href="<?= htmlspecialchars($partner['link']) ?>" target="_blank" rel="noopener" class="btn btn-outline-primary btn-sm w-100 mb-2">
                            <i class="bi bi-box-arrow-up-right me-1"></i> Partner Website
                        </a>
                    <?php endif; ?>
                    <?php if (isAdmin()) : ?>
                        <a href="<?= $base ?>/partners/?edit=<?= (int)$partner_id ?>" class="btn btn-outline-secondary btn-sm w-100 mb-2">
                            <i class="bi bi-pencil me-1"></i> Edit Partner
                        </a>
                    <?php endif; ?>
                    <a href="<?= $base ?>/partners/" class="btn btn-outline-secondary btn-sm w-100">
                        <i class="bi bi-arrow-left me-1"></i> All Partners
                    </a>
                </div><!-- /[data-pf-anchor="partner-actions"] -->

                <hr>

                <!-- Stats -->
                <ul class="list-group list-group-flush mb-3" data-pf-anchor="partner-stats">
                    <li class="list-group-item d-flex justify-content-between align-items-center px-2">
                        Active Courses <span class="badge bg-success rounded-pill"><?= count($activeCourses) ?></span>
                    </li>
                    <?php if (count($draftCourses) > 0) : ?>
                    <li class="list-group-item d-flex justify-content-between align-items-center px-2">
                        Drafts / Pending <span class="badge bg-warning-subtle text-warning-emphasis rounded-pill"><?= count($draftCourses) ?></span>
                    </li>
                    <?php endif; ?>
                    <?php if (count($inactiveCourses) > 0) : ?>
                    <li class="list-group-item d-flex justify-content-between align-items-center px-2">
                        Inactive <span class="badge bg-secondary rounded-pill"><?= count($inactiveCourses) ?></span>
                    </li>
                    <?php endif; ?>
                    <li class="list-group-item d-flex justify-content-between align-items-center px-2">
                        Total <span class="badge bg-primary rounded-pill"><?= count($allCourses) ?></span>
                    </li>
                </ul>

                <?php if ($partner['employee_facing_contact']) : ?>
                <div data-pf-anchor="partner-employee-contact">
                <h2 class="h6 text-body-secondary text-uppercase mb-2">Employee Contact</h2>
                <p class="small">
                    <?php if (filter_var($partner['employee_facing_contact'], FILTER_VALIDATE_EMAIL)) : ?>
                        <a href="mailto:<?= htmlspecialchars($partner['employee_facing_contact']) ?>">
                            <?= htmlspecialchars($partner['employee_facing_contact']) ?>
                        </a>
                    <?php else : ?>
                        <?= htmlspecialchars($partner['employee_facing_contact']) ?>
                    <?php endif; ?>
                </p>
                </div><!-- /[data-pf-anchor="partner-employee-contact"] -->
                <?php endif; ?>

                <?php if (!empty($contacts)) : ?>
                <hr>
                <div data-pf-anchor="partner-contacts">
                    <h2 class="h6 text-body-secondary text-uppercase mb-2">Partner Contacts</h2>
                    <div class="list-group list-group-flush d-flex mt-2">
                        <?php foreach ($contacts as $contact) :
                            // Identity is the directory's now — no second copy to
                            // fall back to, and the 'Unknown'/'unknown@gov.bc.ca'
                            // placeholders were deleted in phase 1 (#453 phase 3b).
                            $contactName = $contact['name'];
                            $contactTitle = $contact['title'] ?? '';
                            $hasPersonEmail = !empty($contact['email']);
                            $contactEmail = $hasPersonEmail ? $contact['email'] : '';
                            ?>

                            <?= createPersonProfile(
                                $contactName,
                                $contactTitle,
                                $contactEmail,
                                $contact['idir'],
                                $contact['profile_image']
                            ); ?>
                            
                        <?php endforeach; ?>
                    </div>
                </div><!-- /[data-pf-anchor="partner-contacts"] -->
                <?php endif; ?>
            </div>

            <!-- Main Content -->
            <div class="col-md-9 p-4">
                <div class="bg-body-secondary-subtle p-4 mb-4 rounded">
                    <nav aria-label="breadcrumb" class="mb-1">
                        <ol class="breadcrumb mb-0 small">
                            <li class="breadcrumb-item"><a href="<?= $base ?>/partners/">Partners</a></li>
                            <li class="breadcrumb-item active"><?= htmlspecialchars($partner['name']) ?></li>
                        </ol>
                    </nav>
                    <h2 class="h4 mb-1"><?= htmlspecialchars($partner['name']) ?></h2>
                    <p class="text-body-secondary mb-0"><?= count($activeCourses) ?> active course<?= count($activeCourses) !== 1 ? 's' : '' ?> across <?= count($coursesByPlatform) ?> platform<?= count($coursesByPlatform) !== 1 ? 's' : '' ?></p>
                </div>

                <?php if ($isDecommissioned) : ?>
                <section class="alert alert-secondary mb-4" aria-labelledby="decommission-heading" data-pf-anchor="partner-decommission">
                    <h2 class="h5" id="decommission-heading">This learning partner has been decommissioned</h2>
                    <dl class="row mb-0">
                        <dt class="col-sm-3">When</dt>
                        <dd class="col-sm-9"><?= htmlspecialchars((string)($decommission['decommissioned_at'] ?? 'Not recorded')) ?></dd>
                        <dt class="col-sm-3">By</dt>
                        <dd class="col-sm-9">
                            <?php if (!empty($decommission['actor_idir'])) : ?>
                                <a href="<?= $base ?>/person.php?id=<?= urlencode($decommission['actor_idir']) ?>"><?= htmlspecialchars($decommission['actor_name']) ?></a>
                                (<?= htmlspecialchars($decommission['actor']) ?>)
                            <?php else : ?>
                                <?= htmlspecialchars((string)($decommission['actor'] ?? 'Not recorded')) ?>
                            <?php endif; ?>
                        </dd>
                        <dt class="col-sm-3">Successor partner</dt>
                        <dd class="col-sm-9">
                            <?php if (!empty($decommission['successor_id'])) : ?>
                                <a href="<?= $base ?>/partner_view.php?id=<?= (int)$decommission['successor_id'] ?>"><?= htmlspecialchars($decommission['successor_name']) ?></a>
                            <?php elseif (!empty($decommission['successor_name'])) : ?>
                                <?= htmlspecialchars($decommission['successor_name']) ?> (partner record removed)
                            <?php else : ?>
                                No successor partner recorded.
                            <?php endif; ?>
                        </dd>
                        <?php if (isset($decommission['courses_moved'])) : ?>
                            <dt class="col-sm-3">Courses transferred</dt>
                            <dd class="col-sm-9"><?= (int)$decommission['courses_moved'] ?></dd>
                        <?php endif; ?>
                    </dl>
                    <p class="mb-0 mt-2">
                        Administrator access for this partner is retired.
                        <?php if (!empty($decommission['successor_id'])) : ?>
                            Administrators must <a href="<?= LEARNINGHUB_BASE_PATH ?>/partners/dashboard.php?partnerid=<?= (int)$decommission['successor_id'] ?>">request access to the successor partner</a>.
                        <?php else : ?>
                            Administrators must request access to an active learning partner.
                        <?php endif; ?>
                    </p>
                    <?php if (!empty($decommission['recovered_from_course_history'])) : ?>
                        <p class="small mb-0 mt-2">Transfer details recovered from the recorded course assignment history.</p>
                    <?php endif; ?>
                </section>
                <?php endif; ?>

                <?php if ($partner['description']) : ?>
                <div class="card mb-4">
                    <div class="card-body">
                        <?= $parsedown->text($partner['description']) ?>
                    </div>
                </div>
                <?php endif; ?>

                <?php if (!empty($draftCourses)) : ?>
                <div class="card mb-4">
                    <div class="card-header d-flex justify-content-between align-items-center">
                        <h2 class="h6 mb-0">Drafts &amp; Pending</h2>
                        <span class="badge bg-secondary-subtle text-body-emphasis"><?= count($draftCourses) ?></span>
                    </div>
                    <div class="card-body p-0">
                        <div class="table-responsive">
                            <table class="table table-hover mb-0">
                                <thead class="table-dark-subtle">
                                    <tr>
                                        <th scope="col">Course</th>
                                        <th scope="col">Status</th>
                                        <th scope="col">Platform</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($draftCourses as $course) :
                                        $statusBadge = match ($course['status']) {
                                            'Draft' => 'bg-secondary-subtle text-body-emphasis',
                                            'Request', 'Requested' => 'bg-warning-subtle text-warning-emphasis',
                                            default => 'bg-secondary-subtle text-body-emphasis',
                                        }; ?>
                                    <tr>
                                        <td>
                                            <a href="<?= $base ?>/course.php?id=<?= urlencode($course['course_id']) ?>">
                                                <?= htmlspecialchars($course['course_name']) ?>
                                            </a>
                                        </td>
                                        <td><span class="badge <?= $statusBadge ?>"><?= htmlspecialchars($course['status']) ?></span></td>
                                        <td class="text-body-secondary"><?= htmlspecialchars($course['platform'] ?: '—') ?></td>
                                    </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>
                <?php endif; ?>

                <?php if (empty($coursesByPlatform) && empty($draftCourses) && empty($inactiveCourses)) : ?>
                <div class="card mb-4">
                    <div class="card-body">
                        <p class="text-body-secondary mb-0"><?= $isDecommissioned ? 'No courses remain assigned to this decommissioned partner.' : 'No courses associated with this partner.' ?></p>
                    </div>
                </div>
                <?php endif; ?>

                <?php foreach ($coursesByPlatform as $platform => $courses) : ?>
                <div class="card mb-4">
                    <div class="card-header d-flex justify-content-between align-items-center">
                        <h2 class="h6 mb-0"><?= htmlspecialchars($platform) ?></h2>
                        <span class="badge bg-secondary-subtle text-body-emphasis"><?= count($courses) ?></span>
                    </div>
                    <div class="card-body p-0">
                        <div class="table-responsive">
                            <table class="table table-hover align-middle mb-0">
                                <colgroup>
                                    <col>
                                    <col style="width: 180px;">
                                    <col style="width: 50px;">
                                </colgroup>
                                <thead class="table-dark-subtle">
                                    <tr>
                                        <th scope="col">Course</th>
                                        <th scope="col">Delivery</th>
                                        <th scope="col"><span class="visually-hidden">LearningHUB link</span></th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($courses as $course) :
                                        $hubUrl = (!empty($course['course_name_slug']) && (int)($course['hub_published'] ?? 0) === 1)
                                            ? 'https://corporatelearning.gww.gov.bc.ca/learninghub/course/' . htmlspecialchars($course['course_name_slug']) . '/'
                                            : '';
                                        ?>
                                    <tr>
                                        <td>
                                            <a href="<?= $base ?>/course.php?id=<?= urlencode($course['course_id']) ?>">
                                                <?= htmlspecialchars($course['course_name']) ?>
                                            </a>
                                            <?php if ($hubUrl) : ?>
                                                <span class="badge bg-success-subtle text-success-emphasis ms-1">HUB</span>
                                            <?php endif; ?>
                                        </td>
                                        <td class="text-body-secondary"><?= htmlspecialchars($course['method'] ?: '—') ?></td>
                                        <td class="text-end">
                                            <?php if ($hubUrl) : ?>
                                                <a href="<?= $hubUrl ?>" target="_blank" rel="noopener" class="btn btn-sm btn-outline-secondary" title="View on LearningHUB"><i class="bi bi-box-arrow-up-right"></i></a>
                                            <?php endif; ?>
                                        </td>
                                    </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>
                <?php endforeach; ?>

                <?php if (!empty($inactiveCourses)) : ?>
                <details>
                    <summary class="mb-3 text-body-secondary small"><?= count($inactiveCourses) ?> inactive course<?= count($inactiveCourses) !== 1 ? 's' : '' ?></summary>
                    <div class="card bg-secondary-subtle mb-4">
                        <div class="card-body p-0">
                            <div class="table-responsive">
                                <table class="table table-hover align-middle mb-0">
                                    <thead class="table-dark-subtle">
                                        <tr>
                                            <th scope="col">Course</th>
                                            <th scope="col">Platform</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php foreach ($inactiveCourses as $course) : ?>
                                        <tr>
                                            <td>
                                                <a href="<?= $base ?>/course.php?id=<?= urlencode($course['course_id']) ?>">
                                                    <?= htmlspecialchars($course['course_name']) ?>
                                                </a>
                                            </td>
                                            <td class="text-body-secondary"><?= htmlspecialchars($course['platform'] ?: '—') ?></td>
                                        </tr>
                                        <?php endforeach; ?>
                                    </tbody>
                                </table>
                            </div>
                        </div>
                    </div>
                </details>
                <?php endif; ?>
            </div>
        </div>
    </div>
<?php include 'includes/footer.php'; ?>
