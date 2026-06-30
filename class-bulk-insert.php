<?php
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/db_connection.php';
require_once __DIR__ . '/includes/class_service.php';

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
$flashMessage = '';
$flashType = '';

$deliveryMethod = $course['method'] ?? '';
$isClassroom = $deliveryMethod === 'Classroom' || str_starts_with($deliveryMethod, 'Blended');
$isOnline = $deliveryMethod !== 'Classroom';
$isElearning = $deliveryMethod === 'eLearning' || $deliveryMethod === 'Curated Pathway';


// Handle form submission — loop over array fields for bulk insert
if ($_SERVER['REQUEST_METHOD'] === 'POST' && verifyCSRFToken($_POST['csrf_token'] ?? '')) {
    $dates = $_POST['StartDate'] ?? [];
    $insertedCount = 0;

    if (is_array($dates)) {
        $idPrefix = date('YmdHis');
        $timestamp = date('Y-m-d H:i:s');
        // Each date row carries a flat RowKey[] tag (in submission order, like the
        // other fields) and its own facilitators under Facilitating[rowKey][] =
        // people.ids — so a removed middle row never shifts facilitators onto the
        // wrong class. (#108)
        $rowKeys = (array)($_POST['RowKey'] ?? []);
        $facilitatorsByKey = (array)($_POST['Facilitating'] ?? []);
        // Dedicated is a checkbox, so unchecked rows are omitted from the POST.
        // Key it by RowKey (like Facilitating) so a positional read can't flag the
        // wrong class when an earlier row is unchecked. (#108 review)
        $dedicatedByKey = (array)($_POST['Dedicated'] ?? []);

        foreach ($dates as $i => $startDate) {
            $startDate = trim($startDate);
            if (!$startDate) {
                continue;
            }

            // This row's stable key tags its keyed fields (Dedicated, Facilitating),
            // so a removed/unchecked earlier row never shifts them onto another class.
            $rowKey = $rowKeys[$i] ?? null;

            $startTime = $_POST['StartTime'][$i] ?? ($course['start_time'] ?: '08:30');
            $endTime = $_POST['EndTime'][$i] ?? ($course['end_time'] ?: '16:30');
            $minEnroll = (int)($_POST['MinEnroll'][$i] ?? ($course['min_enroll'] ?: 1));
            $maxEnroll = (int)($_POST['MaxEnroll'][$i] ?? ($course['max_enroll'] ?: 1000));
            $dedicated = ($rowKey !== null && ($dedicatedByKey[$rowKey] ?? '') === 'Dedicated')
                ? 'Dedicated' : 'ELM';
            $webinarLink = trim($_POST['WebinarLink'][$i] ?? '');
            $venueCity = sanitizeText($_POST['VenueCity'][$i] ?? '');
            $requestNotes = sanitizeText($_POST['RequestNotes'][$i] ?? '');

            $classIdNew = $idPrefix . '-' . $i;
            $combinedTimes = $startTime . ' - ' . $endTime;

            $shipDate = '';
            $shippingStatus = 'No Ship';

            $stmt = $db->prepare("
                INSERT INTO classes
                    (class_id, status, requested, requested_by_person_id, dedicated, course_id, course_name,
                     item_code, start_date, end_date, times, min_enroll, max_enroll, ship_date,
                     webinar_link, webinar_date, course_days, enrolled, reserved_seats,
                     pending_approval, waitlisted, dropped, venue_id, venue_name, venue_city,
                     venue_address, venue_postal_code, venue_contact_name, venue_phone, venue_email,
                     venue_attention, request_notes, modified, modified_by_person_id, delivery_method,
                     shipping_status, start_time, end_time)
                VALUES (?, 'Requested', ?, (SELECT id FROM people WHERE idir = ? COLLATE NOCASE), ?, ?, ?,
                        '', ?, ?, ?, ?, ?, ?,
                        ?, ?, ?, 0, 0,
                        0, 0, 0, NULL, '', ?,
                        '', '', '', '', '',
                        '', ?, ?, (SELECT id FROM people WHERE idir = ? COLLATE NOCASE), ?,
                        ?, ?, ?)
            ");
            $stmt->execute([
                $classIdNew, $timestamp, $userIdir, $dedicated, $courseId, $course['course_name'],
                $startDate, $startDate, $combinedTimes, $minEnroll, $maxEnroll, $shipDate,
                $webinarLink, $startDate, $course['class_days'] ?: '1',
                $venueCity,
                $requestNotes, $timestamp, $userIdir, $deliveryMethod,
                $shippingStatus, $startTime, $endTime,
            ]);

            // Map this ordered row to its own facilitators via its RowKey tag.
            $facilitators = ($rowKey !== null && isset($facilitatorsByKey[$rowKey]))
                ? (array)$facilitatorsByKey[$rowKey]
                : [];
            setClassFacilitators($db, $classIdNew, $facilitators);
            $insertedCount++;
        }
    }

    if ($insertedCount > 0) {
        $noun = $insertedCount === 1 ? 'class date' : 'class dates';
        $flashMessage = "$insertedCount $noun requested successfully.";
        $flashType = 'success';
    }

    header('Location: ' . $base . '/class-bulk-insert.php?courseid=' . urlencode($courseId)
        . '&msg=' . urlencode($flashMessage) . '&msgtype=' . urlencode($flashType));
    exit;
}

// Pick up flash message from redirect
if (isset($_GET['msg'])) {
    $flashMessage = $_GET['msg'];
    $flashType = $_GET['msgtype'] ?? 'info';
}

// Get upcoming classes for this course
$classesStmt = $db->prepare("
    SELECT class_id, status, start_date, end_date, times, venue_city, dedicated
    FROM classes
    WHERE course_id = ?
      AND (end_date >= date('now') OR status = 'Requested')
    ORDER BY start_date
");
$classesStmt->execute([$courseId]);
$upcomingClasses = $classesStmt->fetchAll();

$page_title = 'Request New Class Dates';
include 'includes/header.php';
?>
    <div class="container-fluid">
        <div class="row">
            <!-- Sidebar — Upcoming Classes -->
            <div class="col-md-3 bg-body-tertiary border-end p-4" style="min-height: 100vh;">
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
                <?php if ($flashMessage) : ?>
                <div class="alert alert-<?= htmlspecialchars($flashType) ?> mb-3" role="alert">
                    <?= htmlspecialchars($flashMessage) ?>
                </div>
                <?php endif; ?>

                <nav aria-label="breadcrumb" class="mb-2">
                    <ol class="breadcrumb mb-0">
                        <li class="breadcrumb-item"><a href="<?= $base ?>/requests.php" class="text-decoration-none">Service Requests</a></li>
                        <li class="breadcrumb-item active" aria-current="page">New Class Dates</li>
                    </ol>
                </nav>
                <h1>Request New Class Dates<?= docInfoIcon('docs/guides/classes.md', 'About classes') ?></h1>
                <h2 class="h4">
                    <a href="<?= $base ?>/course.php?id=<?= urlencode($course['course_id']) ?>"><?= htmlspecialchars($course['course_name']) ?></a>
                </h2>
                <p class="text-body-secondary mb-4">
                    Delivery method: <?= htmlspecialchars($deliveryMethod ?: 'N/A') ?>
                </p>

                <form method="post" action="<?= $base ?>/class-bulk-insert.php?courseid=<?= htmlspecialchars(urlencode($courseId)) ?>">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(generateCSRFToken()) ?>">

                    <?php
                    // Render one class-date row, keyed by $key so the row's per-row
                    // facilitators picker (Facilitating[$key][]) stays grouped with its
                    // date. A flat RowKey[] tags each row in submission order, so the
                    // server maps each ordered row to its own facilitators even after a
                    // middle row is removed. The first row uses a real key;
                    // #classdate-template uses the __ROW__ placeholder the clone JS
                    // swaps for a fresh key. (#108)
                    $renderDateRow = function (string $key) use (
                        $db,
                        $course,
                        $isElearning,
                        $isOnline,
                        $isClassroom,
                        $deliveryMethod
                    ): string {
                        $e = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES);
                        ob_start(); ?>
                        <div class="row my-3 p-3 bg-body-tertiary border rounded-3 shadow-sm" id="classdate-<?= $e($key) ?>">
                            <input type="hidden" name="RowKey[]" value="<?= $e($key) ?>">
                            <div class="row mb-1 position-relative">
                                <div id="removeClass-<?= $e($key) ?>" class="d-inline"></div>
                                <div class="col-lg-3">
                                    <div class="form-check">
                                        <label for="Dedicated-<?= $e($key) ?>" class="form-check-label">Dedicated</label>
                                        <input class="form-check-input" id="Dedicated-<?= $e($key) ?>" type="checkbox"
                                               name="Dedicated[<?= $e($key) ?>]" value="Dedicated">
                                    </div>
                                </div>
                            </div>

                            <div class="row mb-1">
                                <div class="col-lg-3">
                                    <label for="sd-<?= $e($key) ?>" class="form-label sessionlabel mb-0">Start Date</label>
                                    <input class="form-control" id="sd-<?= $e($key) ?>" type="date"
                                           name="StartDate[]" value="<?= date('Y-m-d') ?>">
                                </div>
                                <?php if (!$isElearning) : ?>
                                <div class="col-lg-3">
                                    <label for="st-<?= $e($key) ?>" class="form-label mb-0">Start time</label>
                                    <input class="form-control" id="st-<?= $e($key) ?>" type="time"
                                           name="StartTime[]" value="<?= $e($course['start_time'] ?: '08:30') ?>" step="900">
                                </div>
                                <div class="col-lg-3">
                                    <label for="et-<?= $e($key) ?>" class="form-label mb-0">End time</label>
                                    <input class="form-control" id="et-<?= $e($key) ?>" type="time"
                                           name="EndTime[]" value="<?= $e($course['end_time'] ?: '16:30') ?>" step="900">
                                </div>
                                <?php endif; ?>
                            </div>

                            <div class="row mb-1">
                                <?php if (!$isElearning) : ?>
                                <div class="col-lg-2">
                                    <label for="MinEnroll-<?= $e($key) ?>" class="form-label mb-0">Min</label>
                                    <input class="form-control" id="MinEnroll-<?= $e($key) ?>" type="number"
                                           name="MinEnroll[]" value="<?= (int)($course['min_enroll'] ?: 1) ?>">
                                </div>
                                <div class="col-lg-2">
                                    <label for="MaxEnroll-<?= $e($key) ?>" class="form-label mb-0">Max</label>
                                    <input class="form-control" id="MaxEnroll-<?= $e($key) ?>" type="number"
                                           name="MaxEnroll[]" value="<?= (int)($course['max_enroll'] ?: 30) ?>">
                                </div>
                                <?php endif; ?>
                                <?php if ($isOnline) : ?>
                                <div class="col-md-6">
                                    <label for="WebinarLink-<?= $e($key) ?>" class="form-label mb-0">
                                        <?= str_starts_with($deliveryMethod, 'Blended') ? 'Webinar' : $e($deliveryMethod) ?> Link
                                    </label>
                                    <span class="link-secondary" tabindex="0" role="img" aria-label="Link format help"
                                          data-bs-toggle="tooltip" data-bs-html="true"
                                          data-bs-title="<small>Please enter a valid url.<br>Alternatively, you can leave the field blank.</small>">
                                        <i class="bi bi-info-circle"></i>
                                    </span>
                                    <input class="form-control WebinarLink" id="WebinarLink-<?= $e($key) ?>" type="url"
                                           name="WebinarLink[]" value="">
                                </div>
                                <?php endif; ?>
                                <?php if ($isClassroom) : ?>
                                <div class="col-md-6">
                                    <label for="VenueCity-<?= $e($key) ?>" class="form-label">City</label>
                                    <select name="VenueCity[]" id="VenueCity-<?= $e($key) ?>" class="form-select mb-0">
                                        <option value="">Choose a City</option>
                                        <option>TBD - Other (see notes)</option>
                                        <option>TBD - Abbotsford</option>
                                        <option>TBD - Burnaby</option>
                                        <option>TBD - Burns Lake</option>
                                        <option>TBD - Campbell River</option>
                                        <option>TBD - Castlegar</option>
                                        <option>TBD - Chilliwack</option>
                                        <option>TBD - Coquitlam</option>
                                        <option>TBD - Cranbrook</option>
                                        <option>TBD - Dawson Creek</option>
                                        <option>TBD - Fort St. John</option>
                                        <option>TBD - Kamloops</option>
                                        <option>TBD - Kelowna</option>
                                        <option>TBD - Langley</option>
                                        <option>TBD - Mackenzie</option>
                                        <option>TBD - Merritt</option>
                                        <option>TBD - Nanaimo</option>
                                        <option>TBD - Nelson</option>
                                        <option>TBD - New Westminster</option>
                                        <option>TBD - Penticton</option>
                                        <option>TBD - Powell River</option>
                                        <option>TBD - Prince George</option>
                                        <option>TBD - Quesnel</option>
                                        <option>TBD - Smithers</option>
                                        <option>TBD - Squamish</option>
                                        <option>TBD - Surrey</option>
                                        <option>TBD - Terrace</option>
                                        <option>TBD - Vancouver</option>
                                        <option>TBD - Vernon</option>
                                        <option>TBD - Victoria</option>
                                        <option>TBD - Williams Lake</option>
                                        <option>TBD - Haida Gwaii</option>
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
                                    ]) ?>
                                </div>
                                <div class="col">
                                    <label for="RequestNotes-<?= $e($key) ?>" class="form-label mb-0">Notes</label>
                                    <textarea class="form-control RequestNotes" id="RequestNotes-<?= $e($key) ?>"
                                              name="RequestNotes[]"></textarea>
                                </div>
                            </div>
                        </div>
                        <?php return ob_get_clean();
                    };
                    ?>

                    <div id="datecontainer"><?= $renderDateRow('1') ?></div>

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
                        <button type="submit" class="btn btn-lg btn-success text-uppercase">Submit Service Requests</button>
                    </div>
                </form>
            </div>
        </div>
    </div>
    <!--
        Progressive enhancement: cloning class-date rows for bulk submission.
        Without JS the form submits one class; user is redirected back to add more.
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
    let rowCounter = 1; // the first server-rendered row is key "1"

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

    // Initialize for the first row
    toggleDedicated('1');
    enableTooltips();
    </script>
<?php include 'includes/footer.php'; ?>
