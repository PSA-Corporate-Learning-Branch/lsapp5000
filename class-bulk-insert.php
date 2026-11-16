<?php
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/db_connection.php';
require_once __DIR__ . '/includes/class_service.php';
require_once __DIR__ . '/includes/email_service.php';

requireAuth();

$base = APP_BASE_PATH;
$courseId = $_GET['courseid'] ?? '';

if (!$courseId) {
    header('Location: ' . $base . '/requests.php');
    exit;
}

$courseStmt = $db->prepare("
    SELECT c.course_id, c.course_name, dm.name AS method, c.min_enroll, c.max_enroll,
           c.start_time, c.end_time, c.class_days
    FROM courses c
    LEFT JOIN delivery_methods dm ON dm.id = c.delivery_method_id
    WHERE c.course_id = ?
");
$courseStmt->execute([$courseId]);
$course = $courseStmt->fetch();

if (!$course) {
    header('Location: ' . $base . '/requests.php');
    exit;
}

$authUser = getCurrentUser();
$userIdir = $authUser['idir'] ?? '';

$deliveryMethod = $course['method'] ?? '';
$isClassroom = $deliveryMethod === 'Classroom' || str_starts_with($deliveryMethod, 'Blended Classroom');
$isOnline = $deliveryMethod !== 'Classroom';
$isElearning = $deliveryMethod === 'eLearning' || $deliveryMethod === 'Curated Pathway';

// Normalize the course's stored default times to canonical HH:MM so a legacy
// value (e.g. "8:30" or "9:00 AM") can't pre-fill an unsubmittable time input or
// trip the strict time validation. Falls back to the standard business day.
$courseStartTime = parseClassTime($course['start_time'] ?? '') ?? '08:30';
$courseEndTime = parseClassTime($course['end_time'] ?? '') ?? '16:30';

// Field/label for the online link, and the conditional-required rules the service
// validates against. The webinar link is required only for a facilitated online
// method (webinar/blended) — NOT self-paced eLearning/Curated Pathway, and not when
// the delivery method is blank/unknown; the venue city is required for in-person.
$webinarLabel = str_starts_with($deliveryMethod, 'Blended') ? 'Webinar' : ($deliveryMethod ?: 'Webinar');
$rules = [
    'require_times' => !$isElearning,
    'require_webinar_link' => $isOnline && !$isElearning && $deliveryMethod !== '',
    'require_venue_city' => $isClassroom,
    'webinar_label' => $webinarLabel,
];
$courseDefaults = [
    'start_time' => $courseStartTime,
    'end_time' => $courseEndTime,
    'min_enroll' => $course['min_enroll'] ?? 0,
    'max_enroll' => $course['max_enroll'] ?? 0,
];

$selfUrl = $base . '/class-bulk-insert.php?courseid=' . urlencode($courseId);
$stage = $_GET['stage'] ?? '';
$errors = [];
$draftRows = null;

// ── POST: two-phase submit ────────────────────────────────────────────────
// action=review → validate + stash a draft, then show the read-only summary.
// action=commit → re-validate the stashed draft, insert, email, then show summary.
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';

    if (!verifyCSRFToken($_POST['csrf_token'] ?? '')) {
        // Don't silently drop the submission — bounce back to the editable form
        // with the entered values preserved and a clear message.
        $_SESSION['bulk_insert_draft'] = [
            'course_id' => $courseId,
            'rows' => parseBulkClassRequestRows($_POST, $courseDefaults),
            'errors' => ['Your session token was missing or expired. Please review the dates and submit again.'],
        ];
        header('Location: ' . $selfUrl . '&stage=edit');
        exit;
    }

    if ($action === 'review') {
        $rows = parseBulkClassRequestRows($_POST, $courseDefaults);
        $validation = validateBulkClassRequests($rows, $rules);

        if (!empty($validation['errors'])) {
            $_SESSION['bulk_insert_draft'] = [
                'course_id' => $courseId,
                'rows' => $rows,
                'errors' => $validation['errors'],
            ];
            header('Location: ' . $selfUrl . '&stage=edit');
            exit;
        }

        $_SESSION['bulk_insert_draft'] = [
            'course_id' => $courseId,
            'rows' => $rows,
            'errors' => [],
            // Binds this exact draft to the review page's confirm button, so a
            // newer draft (e.g. a second tab re-submitting for the same course)
            // can't be committed in place of what the user actually reviewed.
            'nonce' => bin2hex(random_bytes(16)),
        ];
        header('Location: ' . $selfUrl . '&stage=review');
        exit;
    }

    if ($action === 'commit') {
        $draft = $_SESSION['bulk_insert_draft'] ?? null;
        if (!$draft || ($draft['course_id'] ?? '') !== $courseId) {
            redirectWithFlash($selfUrl, 'Your request draft was not found. Please re-enter the class dates.', 'warning');
        }

        // Fail closed if the draft was replaced since it was reviewed — the user
        // must confirm exactly what the review page showed them.
        if (!hash_equals((string)($draft['nonce'] ?? ''), (string)($_POST['draft_nonce'] ?? ''))) {
            redirectWithFlash(
                $selfUrl . '&stage=review',
                'This request changed since you last reviewed it. Please review and confirm again.',
                'warning'
            );
        }

        // Re-validate defensively — the draft could be stale or tampered with.
        $validation = validateBulkClassRequests($draft['rows'] ?? [], $rules);
        if (!empty($validation['errors'])) {
            $_SESSION['bulk_insert_draft']['errors'] = $validation['errors'];
            header('Location: ' . $selfUrl . '&stage=edit');
            exit;
        }

        $result = createBulkClassRequests($db, $courseId, $course, $validation['valid'], $userIdir, $deliveryMethod);

        // Requestor confirmation email — best-effort; never blocks the request.
        $emailedTo = '';
        if ($result['count'] > 0) {
            try {
                $requestorEmail = trim((string)($authUser['email'] ?? ''));
                $context = [
                    'requestor_name' => (string)($authUser['name'] ?? $userIdir),
                    'course_name' => (string)$course['course_name'],
                    'course_id' => $courseId,
                    'course_url' => absoluteUrl($base . '/course.php?id=' . urlencode($courseId)),
                    'request_count' => (string)$result['count'],
                    'request_summary' => buildBulkRequestEmailHtmlTable($result['created']),
                    'request_list' => buildBulkRequestEmailTextList($result['created']),
                    'submitted_at' => date('M j, Y g:i A'),
                    'submitter_email' => $requestorEmail,
                ];
                triggerEmailEvent('class.bulk_requested', $context, [], $db);
                $emailedTo = $requestorEmail;
            } catch (\Throwable $e) {
                // The request itself succeeded; a failed notification must not block it.
            }
        }

        $_SESSION['bulk_insert_result'] = [
            'course_id' => $courseId,
            'result' => $result,
            'emailed_to' => $emailedTo,
        ];
        unset($_SESSION['bulk_insert_draft']);
        header('Location: ' . $selfUrl . '&stage=done');
        exit;
    }

    // Unknown action — fall through to render the editable form.
}

// ── Stage: done (completion summary) ──────────────────────────────────────
$doneData = null;
if ($stage === 'done') {
    $doneData = $_SESSION['bulk_insert_result'] ?? null;
    if (!$doneData || ($doneData['course_id'] ?? '') !== $courseId) {
        header('Location: ' . $selfUrl);
        exit;
    }
    unset($_SESSION['bulk_insert_result']); // one-shot — only after ownership matches
}

// ── Stage: review (double-confirmation) ───────────────────────────────────
$reviewRows = null;
$reviewNonce = '';
if ($stage === 'review') {
    $draft = $_SESSION['bulk_insert_draft'] ?? null;
    if (!$draft || ($draft['course_id'] ?? '') !== $courseId) {
        header('Location: ' . $selfUrl);
        exit;
    }
    $reviewValidation = validateBulkClassRequests($draft['rows'] ?? [], $rules);
    if (!empty($reviewValidation['errors'])) {
        $_SESSION['bulk_insert_draft']['errors'] = $reviewValidation['errors'];
        header('Location: ' . $selfUrl . '&stage=edit');
        exit;
    }
    $reviewRows = $reviewValidation['valid'];
    $reviewNonce = (string)($draft['nonce'] ?? '');
}

// ── Stage: edit (default) — repopulate only when explicitly returning ──────
if ($stage !== 'done' && $stage !== 'review') {
    if ($stage === 'edit') {
        $draft = $_SESSION['bulk_insert_draft'] ?? null;
        if ($draft && ($draft['course_id'] ?? '') === $courseId) {
            $draftRows = $draft['rows'] ?? null;
            $errors = $draft['errors'] ?? [];
        }
    } else {
        // Bare visit — a fresh request; discard any leftover draft.
        unset($_SESSION['bulk_insert_draft']);
    }
}

$flash = getFlash();

// A display helper shared by the review and done summary tables. $rows are either
// validated draft rows or created-class records; $withLinks adds a link per class.
$renderSummaryTable = function (array $rows, bool $withLinks) use ($db, $isElearning, $base): string {
    $e = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES);
    ob_start(); ?>
    <div class="table-responsive">
        <table class="table table-sm align-middle">
            <thead>
                <tr>
                    <th scope="col">#</th>
                    <th scope="col">Date</th>
                    <th scope="col">Time</th>
                    <th scope="col">Location</th>
                    <th scope="col">Type</th>
                    <th scope="col">Enrollment</th>
                    <th scope="col">Facilitators</th>
                    <th scope="col">Notes</th>
                </tr>
            </thead>
            <tbody>
            <?php foreach ($rows as $n => $r) :
                $startDate = (string)($r['start_date'] ?? '');
                $dow = $startDate ? date('D M j, Y', strtotime($startDate)) : 'TBD';
                $times = $isElearning ? 'Self-paced'
                    : (string)($r['times'] ?? (($r['start_time'] ?? '') . ' - ' . ($r['end_time'] ?? '')));
                $city = trim((string)($r['venue_city'] ?? ''));
                $link = trim((string)($r['webinar_link'] ?? ''));
                $loc = $city !== '' ? $city : ($link !== '' ? 'Online' : '—');
                $type = ($r['dedicated'] ?? '') === 'Dedicated' ? 'Dedicated' : 'ELM';
                $enroll = $isElearning ? '—' : ((int)($r['min_enroll'] ?? 0) . '–' . (int)($r['max_enroll'] ?? 0));
                $facNames = array_key_exists('facilitator_names', $r)
                    ? (array)$r['facilitator_names']
                    : resolveFacilitatorDisplayNames($db, (array)($r['facilitators'] ?? []));
                $facs = $facNames ? implode(', ', array_map('strval', $facNames)) : '—';
                ?>
                <tr>
                    <td class="text-body-secondary"><?= (int)$n + 1 ?></td>
                    <td>
                        <?php if ($withLinks && !empty($r['class_id'])) : ?>
                            <a href="<?= $base ?>/class.php?id=<?= urlencode((string)$r['class_id']) ?>"><?= $e($dow) ?></a>
                        <?php else : ?>
                            <?= $e($dow) ?>
                        <?php endif; ?>
                    </td>
                    <td><?= $e($times) ?></td>
                    <td><?= $e($loc) ?></td>
                    <td>
                        <?php if ($type === 'Dedicated') : ?>
                            <span class="badge bg-info-subtle text-info-emphasis">Dedicated</span>
                        <?php else : ?>
                            <span class="text-body-secondary">ELM</span>
                        <?php endif; ?>
                    </td>
                    <td><?= $e($enroll) ?></td>
                    <td><?= $e($facs) ?></td>
                    <td class="small text-body-secondary"><?= $e((string)($r['notes'] ?? '')) ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <?php return ob_get_clean();
};

$page_title = 'Request New Class Dates';
include 'includes/header.php';
?>
    <div class="container-fluid">
        <div class="row">
            <!-- Sidebar — Upcoming Classes -->
            <div class="col-md-3 bg-body-tertiary border-end p-4" style="min-height: 100vh;">
                <?php
                $classesStmt = $db->prepare("
                    SELECT class_id, status, start_date, end_date, times, venue_city, dedicated
                    FROM classes
                    WHERE course_id = ?
                      AND (end_date >= date('now') OR status = 'Requested')
                    ORDER BY start_date
                ");
                $classesStmt->execute([$courseId]);
                $upcomingClasses = $classesStmt->fetchAll();
                ?>
                <h2 class="h5 mb-3"><?= count($upcomingClasses) ?> Upcoming Classes</h2>
                <p class="text-body-secondary small mb-3">Existing and requested classes for this course.</p>
                <?php if (count($upcomingClasses) === 0) : ?>
                <p class="text-body-secondary">No upcoming classes.</p>
                <?php endif; ?>
                <?php foreach ($upcomingClasses as $uc) : ?>
                <div class="my-1 p-2 bg-body-secondary rounded-3">
                    <?php if ($uc['status'] === 'Inactive') : ?>
                        <span class="badge bg-warning text-dark">CANCELLED</span>
                    <?php else : ?>
                        <span class="badge bg-secondary-subtle text-secondary-emphasis"><?= htmlspecialchars($uc['status']) ?></span>
                    <?php endif; ?>
                    <a href="<?= $base ?>/class.php?id=<?= urlencode($uc['class_id']) ?>">
                        <?php if ($uc['start_date']) : ?>
                            <?= date('D M j, Y', strtotime($uc['start_date'])) ?>
                        <?php else : ?>
                            <span class="text-warning-emphasis">TBD</span>
                        <?php endif; ?>
                    </a>
                    <?php if ($uc['dedicated'] === 'Dedicated') : ?>
                        <span class="badge bg-info-subtle text-info-emphasis">Dedicated</span>
                    <?php endif; ?>
                    <?php if ($uc['venue_city']) : ?>
                        <br><small class="text-body-secondary"><?= htmlspecialchars($uc['venue_city']) ?></small>
                    <?php endif; ?>
                </div>
                <?php endforeach; ?>
            </div>

            <!-- Main Content -->
            <div class="col p-4">
                <?php if ($flash) : ?>
                <div class="alert alert-<?= htmlspecialchars($flash['type']) ?> mb-3" role="alert">
                    <?= htmlspecialchars($flash['message']) ?>
                </div>
                <?php endif; ?>

                <nav aria-label="breadcrumb" class="mb-2">
                    <ol class="breadcrumb mb-0">
                        <li class="breadcrumb-item"><a href="<?= $base ?>/requests.php" class="text-decoration-none">Service Requests</a></li>
                        <li class="breadcrumb-item active" aria-current="page">New Class Dates</li>
                    </ol>
                </nav>
                <h1>Request New Class Dates<?= docInfoIcon('docs/guides/request-class-offerings.md', 'About requesting a new class offering') ?></h1>
                <h2 class="h4">
                    <a href="<?= $base ?>/course.php?id=<?= urlencode($course['course_id']) ?>"><?= htmlspecialchars($course['course_name']) ?></a>
                </h2>
                <p class="text-body-secondary mb-4">
                    Delivery method: <?= htmlspecialchars($deliveryMethod ?: 'N/A') ?>
                </p>

                <?php if ($stage === 'done' && $doneData) :
                    $result = $doneData['result'];
                    $created = $result['created'] ?? [];
                    $emailedTo = trim((string)($doneData['emailed_to'] ?? ''));
                    ?>
                    <!-- ══ Completion summary ══ -->
                    <div class="alert alert-success" role="alert">
                        <h2 class="h5 alert-heading mb-1"><i class="bi bi-check-circle-fill"></i>
                            <?= (int)$result['count'] ?> class <?= $result['count'] === 1 ? 'date' : 'dates' ?> requested
                        </h2>
                        <p class="mb-0">
                            The Learning Support Team (LST) will process
                            <?= $result['count'] === 1 ? 'this request' : 'these requests' ?>.
                            <?php if ($emailedTo !== '') : ?>
                                A confirmation was emailed to <strong><?= htmlspecialchars($emailedTo) ?></strong>.
                            <?php endif; ?>
                        </p>
                    </div>

                    <?= $renderSummaryTable($created, true) ?>

                    <div class="d-flex flex-wrap gap-2 mt-3">
                        <a href="<?= $selfUrl ?>" class="btn btn-primary">
                            <i class="bi bi-plus-circle"></i> Request more dates
                        </a>
                        <a href="<?= $base ?>/course.php?id=<?= urlencode($courseId) ?>" class="btn btn-outline-secondary">
                            Back to course
                        </a>
                        <a href="<?= $base ?>/requests.php" class="btn btn-outline-secondary">
                            Service Requests
                        </a>
                    </div>

                <?php elseif ($stage === 'review' && $reviewRows !== null) : ?>
                    <!-- ══ Review before submit (double-confirmation) ══ -->
                    <div class="alert alert-warning" role="alert">
                        <i class="bi bi-exclamation-triangle-fill"></i>
                        Please review the
                        <strong><?= count($reviewRows) ?> class <?= count($reviewRows) === 1 ? 'date' : 'dates' ?></strong>
                        below. Nothing is submitted until you confirm.
                    </div>

                    <?= $renderSummaryTable($reviewRows, false) ?>

                    <form method="post" action="<?= $selfUrl ?>" class="mt-3">
                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(generateCSRFToken()) ?>">
                        <input type="hidden" name="action" value="commit">
                        <input type="hidden" name="draft_nonce" value="<?= htmlspecialchars($reviewNonce) ?>">
                        <div class="d-flex flex-wrap gap-2 align-items-center">
                            <button type="submit" class="btn btn-lg btn-success text-uppercase">
                                <i class="bi bi-check2-circle"></i>
                                Confirm &amp; submit <?= count($reviewRows) ?> <?= count($reviewRows) === 1 ? 'request' : 'requests' ?>
                            </button>
                            <a href="<?= $selfUrl ?>&amp;stage=edit" class="btn btn-outline-secondary btn-lg">
                                <i class="bi bi-arrow-left"></i> Back to edit
                            </a>
                        </div>
                        <p class="text-body-secondary small mt-2 mb-0">
                            Submitting sends the request to the Learning Support Team and emails you a confirmation.
                        </p>
                    </form>

                <?php else : ?>
                    <!-- ══ Editable form ══ -->
                    <?php if (!empty($errors)) : ?>
                    <div class="alert alert-danger" role="alert">
                        <strong>Please fix the following before submitting:</strong>
                        <ul class="mb-0 mt-1">
                            <?php foreach ($errors as $err) : ?>
                            <li><?= htmlspecialchars($err) ?></li>
                            <?php endforeach; ?>
                        </ul>
                    </div>
                    <?php endif; ?>

                    <p class="text-body-secondary mb-3">
                        Add one or more class dates, then <strong>Review &amp; submit</strong> to see a summary and confirm.
                    </p>

                <form method="post" action="<?= $selfUrl ?>">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(generateCSRFToken()) ?>">
                    <input type="hidden" name="action" value="review">

                    <?php
                    // City options for in-person deliveries — a shared list so the row
                    // renderer can mark the previously chosen city as selected on a
                    // validation bounce.
                    $cityOptions = [
                        'TBD - Other (see notes)', 'TBD - Abbotsford', 'TBD - Burnaby', 'TBD - Burns Lake',
                        'TBD - Campbell River', 'TBD - Castlegar', 'TBD - Chilliwack', 'TBD - Coquitlam',
                        'TBD - Cranbrook', 'TBD - Dawson Creek', 'TBD - Fort St. John', 'TBD - Kamloops',
                        'TBD - Kelowna', 'TBD - Langley', 'TBD - Mackenzie', 'TBD - Merritt', 'TBD - Nanaimo',
                        'TBD - Nelson', 'TBD - New Westminster', 'TBD - Penticton', 'TBD - Powell River',
                        'TBD - Prince George', 'TBD - Quesnel', 'TBD - Smithers', 'TBD - Squamish',
                        'TBD - Surrey', 'TBD - Terrace', 'TBD - Vancouver', 'TBD - Vernon', 'TBD - Victoria',
                        'TBD - Williams Lake', 'TBD - Haida Gwaii',
                    ];

                    // Render one class-date row, keyed by $key (Facilitating[$key][] stays
                    // grouped with its date). $data pre-fills the row after a validation
                    // bounce; the pristine #classdate-template renders blank (__ROW__). (#108)
                    $renderDateRow = function (
                        string $key,
                        ?array $data = null
                    ) use (
                        $db,
                        $course,
                        $courseStartTime,
                        $courseEndTime,
                        $isElearning,
                        $isOnline,
                        $isClassroom,
                        $webinarLabel,
                        $rules,
                        $cityOptions
                    ): string {
                        $e = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES);
                        $has = $data !== null;

                        $dedicatedChecked = $has && ($data['dedicated'] ?? '') === 'Dedicated';
                        $startDateVal = $has ? (string)($data['start_date'] ?? '') : date('Y-m-d');
                        $startTimeVal = $has ? (string)($data['start_time'] ?? '') : $courseStartTime;
                        $endTimeVal = $has ? (string)($data['end_time'] ?? '') : $courseEndTime;
                        $minVal = $has ? (int)($data['min_enroll'] ?? 0) : (int)($course['min_enroll'] ?: 1);
                        $maxVal = $has ? (int)($data['max_enroll'] ?? 0) : (int)($course['max_enroll'] ?: 30);
                        $webinarVal = $has ? (string)($data['webinar_link'] ?? '') : '';
                        $cityVal = $has ? (string)($data['venue_city'] ?? '') : '';
                        $notesVal = $has ? (string)($data['notes'] ?? '') : '';
                        $facIds = $has
                            ? array_values(array_filter(array_map('strval', (array)($data['facilitators'] ?? [])), fn($s) => $s !== ''))
                            : [];

                        $reqLink = !empty($rules['require_webinar_link']);
                        $reqCity = !empty($rules['require_venue_city']);

                        ob_start(); ?>
                        <div class="row my-3 p-3 bg-body-tertiary border rounded-3 shadow-sm <?= $dedicatedChecked ? 'border-2 border-warning' : '' ?>" id="classdate-<?= $e($key) ?>">
                            <input type="hidden" name="RowKey[]" value="<?= $e($key) ?>">
                            <div class="row mb-1 position-relative">
                                <div id="removeClass-<?= $e($key) ?>" class="d-inline"></div>
                                <div class="col-lg-3">
                                    <div class="form-check">
                                        <label for="Dedicated-<?= $e($key) ?>" class="form-check-label">Dedicated</label>
                                        <input class="form-check-input" id="Dedicated-<?= $e($key) ?>" type="checkbox"
                                               name="Dedicated[<?= $e($key) ?>]" value="Dedicated" <?= $dedicatedChecked ? 'checked' : '' ?>>
                                    </div>
                                </div>
                            </div>

                            <div class="row mb-1">
                                <div class="col-lg-3">
                                    <label for="sd-<?= $e($key) ?>" class="form-label sessionlabel mb-0">Start Date</label>
                                    <input class="form-control" id="sd-<?= $e($key) ?>" type="date"
                                           name="StartDate[]" value="<?= $e($startDateVal) ?>" required>
                                </div>
                                <?php if (!$isElearning) : ?>
                                <div class="col-lg-3">
                                    <label for="st-<?= $e($key) ?>" class="form-label mb-0">Start time</label>
                                    <input class="form-control" id="st-<?= $e($key) ?>" type="time"
                                           name="StartTime[]" value="<?= $e($startTimeVal) ?>" step="900">
                                </div>
                                <div class="col-lg-3">
                                    <label for="et-<?= $e($key) ?>" class="form-label mb-0">End time</label>
                                    <input class="form-control" id="et-<?= $e($key) ?>" type="time"
                                           name="EndTime[]" value="<?= $e($endTimeVal) ?>" step="900">
                                </div>
                                <?php endif; ?>
                            </div>

                            <div class="row mb-1">
                                <?php if (!$isElearning) : ?>
                                <div class="col-lg-2">
                                    <label for="MinEnroll-<?= $e($key) ?>" class="form-label mb-0">Min</label>
                                    <input class="form-control" id="MinEnroll-<?= $e($key) ?>" type="number" min="0"
                                           name="MinEnroll[]" value="<?= $minVal ?>">
                                </div>
                                <div class="col-lg-2">
                                    <label for="MaxEnroll-<?= $e($key) ?>" class="form-label mb-0">Max</label>
                                    <input class="form-control" id="MaxEnroll-<?= $e($key) ?>" type="number" min="0"
                                           name="MaxEnroll[]" value="<?= $maxVal ?>">
                                </div>
                                <?php endif; ?>
                                <?php if ($isOnline) : ?>
                                <div class="col-md-6">
                                    <label for="WebinarLink-<?= $e($key) ?>" class="form-label mb-0">
                                        <?= $e($webinarLabel) ?> Link<?= $reqLink ? ' <span class="text-danger">*</span>' : '' ?>
                                    </label>
                                    <span class="link-secondary" tabindex="0" role="img" aria-label="Link format help"
                                          data-bs-toggle="tooltip" data-bs-html="true"
                                          data-bs-title="<small>Please enter a valid URL<?= $reqLink ? ' (required for this delivery method)' : ' — or leave blank' ?>.</small>">
                                        <i class="bi bi-info-circle"></i>
                                    </span>
                                    <input class="form-control WebinarLink" id="WebinarLink-<?= $e($key) ?>" type="url"
                                           name="WebinarLink[]" value="<?= $e($webinarVal) ?>" <?= $reqLink ? 'required' : '' ?>>
                                </div>
                                <?php endif; ?>
                                <?php if ($isClassroom) : ?>
                                <div class="col-md-6">
                                    <label for="VenueCity-<?= $e($key) ?>" class="form-label">City<?= $reqCity ? ' <span class="text-danger">*</span>' : '' ?></label>
                                    <select name="VenueCity[]" id="VenueCity-<?= $e($key) ?>" class="form-select mb-0" <?= $reqCity ? 'required' : '' ?>>
                                        <option value="">Choose a City</option>
                                        <?php foreach ($cityOptions as $cityOpt) : ?>
                                        <option<?= $cityVal === $cityOpt ? ' selected' : '' ?>><?= $e($cityOpt) ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>
                                <?php endif; ?>
                            </div>

                            <div class="row mx-0 mb-1">
                                <div class="col-md-7 px-0">
                                    <?= peopleMultiPickerField($db, [
                                        'name' => "Facilitating[$key]",
                                        'scope' => 'active',
                                        'label' => 'Facilitators',
                                        'row_label' => 'Facilitator',
                                        'add_label' => 'Add facilitator',
                                        'blank_rows' => 1,
                                        'selected_ids' => $facIds,
                                    ]) ?>
                                </div>
                                <div class="col">
                                    <label for="RequestNotes-<?= $e($key) ?>" class="form-label mb-0">Notes</label>
                                    <textarea class="form-control RequestNotes" id="RequestNotes-<?= $e($key) ?>"
                                              name="RequestNotes[]"><?= $e($notesVal) ?></textarea>
                                </div>
                            </div>
                        </div>
                        <?php return ob_get_clean();
                    };
    ?>

                    <div id="datecontainer"><?php
                    if (!empty($draftRows)) {
                        $rk = 1;
                        foreach ($draftRows as $dr) {
                            echo $renderDateRow((string)($dr['row_key'] ?? $rk), $dr);
                            $rk++;
                        }
                    } else {
                        echo $renderDateRow('1');
                    }
                    ?></div>

                    <!-- Pristine row for the clone JS: a custom element inside <template>
                         is inert until cloned into the live DOM, so each added row's
                         facilitators picker enhances fresh. __ROW__ is swapped for a fresh
                         unique key on clone (keeps Facilitating[key] grouped per row). -->
                    <template id="classdate-template"><?= $renderDateRow('__ROW__') ?></template>

                    <div class="my-3 d-flex justify-content-center">
                        <button id="clone" class="btn btn-primary" type="button">
                            <i class="bi bi-plus-circle"></i> Add new class
                        </button>
                    </div>
                    <hr class="border">
                    <div class="my-3 d-flex justify-content-center">
                        <button type="submit" class="btn btn-lg btn-success text-uppercase">Review &amp; submit</button>
                    </div>
                </form>
                <?php endif; ?>
            </div>
        </div>
    </div>
    <?php if ($stage !== 'done' && $stage !== 'review') : ?>
    <!--
        Progressive enhancement: cloning class-date rows for bulk submission.
        Without JS the form submits the rows present; the server then shows a
        read-only review page to confirm before anything is created.
    -->
    <script>
    // Add Class — duplicate the LAST date row (its values + facilitators) into a
    // fresh, correctly-keyed row. We build from the pristine template (so the new
    // row's ids and Facilitating[key][] are uniquely keyed and the custom elements
    // enhance cleanly on insert), then copy the last row's values across — rather
    // than cloning the enhanced row, which would copy dead (listener-less) picker
    // DOM and the wrong key.
    const button = document.getElementById('clone');
    const datecontainer = document.getElementById('datecontainer');
    const rowTemplate = document.getElementById('classdate-template');
    // Seed the counter past the HIGHEST server-rendered key so every clone gets a
    // unique key — even when the form was repopulated with several (possibly
    // non-sequential) rows after a validation bounce. A colliding key would merge
    // two rows' Dedicated[key]/Facilitating[key][] onto one class. (#108)
    let rowCounter = 1;
    if (datecontainer) {
        datecontainer.querySelectorAll('[name="RowKey[]"]').forEach(i => {
            const n = parseInt(i.value, 10);
            if (!isNaN(n) && n > rowCounter) { rowCounter = n; }
        });
    }

    // Plain per-row fields (each posts name="X[]"); copied by name from last row.
    // Dedicated is excluded: it's now keyed (name="Dedicated[<key>]") and copied
    // separately by id-prefix below.
    const ROW_FIELDS = ['StartDate[]', 'StartTime[]', 'EndTime[]',
        'MinEnroll[]', 'MaxEnroll[]', 'WebinarLink[]', 'VenueCity[]', 'RequestNotes[]'];

    button.addEventListener('click', () => {
        rowCounter += 1;
        const key = String(rowCounter);
        const lastRow = datecontainer.lastElementChild;

        const wrapper = document.createElement('div');
        wrapper.innerHTML = rowTemplate.innerHTML.replace(/__ROW__/g, key).trim();
        const row = wrapper.firstElementChild;

        if (lastRow) {
            ROW_FIELDS.forEach(name => {
                const src = lastRow.querySelector('[name="' + name + '"]');
                const dst = row.querySelector('[name="' + name + '"]');
                if (!src || !dst) { return; }
                if (src.type === 'checkbox') { dst.checked = src.checked; } else { dst.value = src.value; }
            });
            // Dedicated has a per-row keyed name now, so match it by id-prefix.
            const srcDedicated = lastRow.querySelector('[id^="Dedicated-"]');
            const dstDedicated = row.querySelector('[id^="Dedicated-"]');
            if (srcDedicated && dstDedicated) { dstDedicated.checked = srcDedicated.checked; }
            copyFacilitators(lastRow, row);
        }

        datecontainer.appendChild(row);
        toggleDedicated(key);
        enableTooltips();
        addCloseButton(key);
    });

    // Carry the last row's chosen facilitators into the fresh row: one pre-selected
    // picker row per facilitator (the native <select> holds the people.id, which the
    // <people-picker> reflects into its combobox when it enhances on insert).
    function copyFacilitators(lastRow, row) {
        const pm = row.querySelector('people-multi');
        if (!pm) { return; }
        const pmRows = pm.querySelector('.pm-rows');
        const pmTemplate = pm.querySelector('template.pm-template');
        if (!pmRows || !pmTemplate) { return; }

        const ids = [...lastRow.querySelectorAll('people-multi .pm-row select')]
            .map(sel => sel.value).filter(Boolean);
        const seed = ids.length ? ids : ['']; // always keep at least one (blank) row

        pmRows.innerHTML = '';
        seed.forEach((id, i) => {
            const frag = pmTemplate.content.cloneNode(true);
            const sel = frag.querySelector('select');
            if (sel) { sel.value = id; }
            // keep element ids unique within the new row
            frag.querySelectorAll('[id]').forEach(el => { el.id = el.id + '-c' + i; });
            frag.querySelectorAll('label[for]').forEach(l => { l.htmlFor = l.htmlFor + '-c' + i; });
            pmRows.appendChild(frag);
        });
    }

    // Add close button (only for cloned rows, not the first)
    function addCloseButton(count) {
        const closeArea = document.getElementById('removeClass-' + count);
        closeArea.innerHTML = '';
        const classDate = document.getElementById('classdate-' + count);

        const closeButton = document.createElement('button');
        closeButton.className = 'btn-close position-absolute top-0 end-0';
        closeButton.type = 'button';
        closeButton.setAttribute('aria-label', 'Close');

        closeButton.addEventListener('click', () => {
            if (window.confirm('Are you sure you want to remove this offering?')) {
                classDate.remove();
            }
        });

        closeArea.appendChild(closeButton);
    }

    // Enable Bootstrap tooltips (re-called after cloning)
    function enableTooltips() {
        const tooltipTriggerList = document.querySelectorAll('[data-bs-toggle="tooltip"]');
        [...tooltipTriggerList].map(el => new bootstrap.Tooltip(el));
    }

    // Toggle warning border on dedicated offerings
    function toggleDedicated(key) {
        const dedicatedCheckbox = document.getElementById('Dedicated-' + key);
        const classDate = document.getElementById('classdate-' + key);
        if (!dedicatedCheckbox || !classDate) { return; }

        dedicatedCheckbox.addEventListener('change', () => {
            classDate.classList.toggle('border-2');
            classDate.classList.toggle('border-warning');
        });
    }

    // Initialize any server-rendered rows (the first row, plus any repopulated after
    // a validation bounce): wire the Dedicated toggle for each, and give every row
    // after the first a remove button — just like JS-added rows.
    if (datecontainer) {
        [...datecontainer.querySelectorAll('[name="RowKey[]"]')].forEach((input, idx) => {
            toggleDedicated(input.value);
            if (idx > 0) { addCloseButton(input.value); }
        });
    }
    enableTooltips();
    </script>
    <?php endif; ?>
<?php include 'includes/footer.php'; ?>
