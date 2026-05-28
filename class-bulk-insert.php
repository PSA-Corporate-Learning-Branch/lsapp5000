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

// Get active people for facilitator datalist
$peopleStmt = $db->query("
    SELECT idir, name FROM people
    WHERE role IS NOT NULL AND role != ''
    ORDER BY name
");
$allPeople = $peopleStmt->fetchAll();
$idirs = array_column($allPeople, 'idir');

// Handle form submission — loop over array fields for bulk insert
if ($_SERVER['REQUEST_METHOD'] === 'POST' && verifyCSRFToken($_POST['csrf_token'] ?? '')) {
    $dates = $_POST['StartDate'] ?? [];
    $insertedCount = 0;

    if (is_array($dates)) {
        $idPrefix = date('YmdHis');
        $timestamp = date('Y-m-d H:i:s');

        foreach ($dates as $i => $startDate) {
            $startDate = trim($startDate);
            if (!$startDate) {
                continue;
            }

            $startTime = $_POST['StartTime'][$i] ?? ($course['start_time'] ?: '08:30');
            $endTime = $_POST['EndTime'][$i] ?? ($course['end_time'] ?: '16:30');
            $minEnroll = (int)($_POST['MinEnroll'][$i] ?? ($course['min_enroll'] ?: 1));
            $maxEnroll = (int)($_POST['MaxEnroll'][$i] ?? ($course['max_enroll'] ?: 1000));
            $dedicated = ($_POST['Dedicated'][$i] ?? '') === 'Dedicated' ? 'Dedicated' : 'ELM';
            $webinarLink = trim($_POST['WebinarLink'][$i] ?? '');
            $venueCity = sanitizeText($_POST['VenueCity'][$i] ?? '');
            $requestNotes = sanitizeText($_POST['RequestNotes'][$i] ?? '');

            // Facilitators: combine hidden Facilitating[] and visible AddFacilitating[]
            $facilitatorsClean = '';
            $facilitatorsAdded = trim($_POST['Facilitating'][$i] ?? '');
            $facilitatorsInput = trim($_POST['AddFacilitating'][$i] ?? '');
            if ($facilitatorsAdded) {
                $facilitatorsClean .= str_replace(',', ' ', strip_tags($facilitatorsAdded));
            }
            if ($facilitatorsInput) {
                $facilitatorsClean = trim($facilitatorsClean . ' ' . str_replace(',', ' ', strip_tags($facilitatorsInput)));
            }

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
            setClassFacilitators($db, $classIdNew, $facilitatorsClean);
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
                <h1>Request New Class Dates<?= docInfoIcon('docs/guides/courses-and-classes.md', 'About Courses and Classes') ?></h1>
                <h2 class="h4">
                    <a href="<?= $base ?>/course.php?id=<?= urlencode($course['course_id']) ?>"><?= htmlspecialchars($course['course_name']) ?></a>
                </h2>
                <p class="text-body-secondary mb-4">
                    Delivery method: <?= htmlspecialchars($deliveryMethod ?: 'N/A') ?>
                </p>

                <form method="post" action="<?= $base ?>/class-bulk-insert.php?courseid=<?= htmlspecialchars(urlencode($courseId)) ?>">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(generateCSRFToken()) ?>">

                    <div id="datecontainer">
                        <div class="row my-3 p-3 bg-body-tertiary border rounded-3 shadow-sm" id="classdate-1">
                            <div class="row mb-1 position-relative">
                                <div id="removeClass-1" class="d-inline"></div>
                                <div class="col-lg-3">
                                    <div class="form-check">
                                        <label for="Dedicated-1" class="form-check-label">Dedicated</label>
                                        <input class="form-check-input" id="Dedicated-1" type="checkbox"
                                               name="Dedicated[]" value="Dedicated">
                                    </div>
                                </div>
                            </div>

                            <div class="row mb-1">
                                <div class="col-lg-3">
                                    <label for="sd-1" class="form-label sessionlabel mb-0">Start Date</label>
                                    <input class="form-control" id="sd-1" type="date"
                                           name="StartDate[]" value="<?= date('Y-m-d') ?>">
                                </div>
                                <?php if (!$isElearning) : ?>
                                <div class="col-lg-3">
                                    <label for="st-1" class="form-label mb-0">Start time</label>
                                    <input class="form-control" id="st-1" type="time"
                                           name="StartTime[]" value="<?= htmlspecialchars($course['start_time'] ?: '08:30') ?>" step="900">
                                </div>
                                <div class="col-lg-3">
                                    <label for="et-1" class="form-label mb-0">End time</label>
                                    <input class="form-control" id="et-1" type="time"
                                           name="EndTime[]" value="<?= htmlspecialchars($course['end_time'] ?: '16:30') ?>" step="900">
                                </div>
                                <?php endif; ?>
                            </div>

                            <div class="row mb-1">
                                <?php if (!$isElearning) : ?>
                                <div class="col-lg-2">
                                    <label for="MinEnroll-1" class="form-label mb-0">Min</label>
                                    <input class="form-control" id="MinEnroll-1" type="number"
                                           name="MinEnroll[]" value="<?= (int)($course['min_enroll'] ?: 1) ?>">
                                </div>
                                <div class="col-lg-2">
                                    <label for="MaxEnroll-1" class="form-label mb-0">Max</label>
                                    <input class="form-control" id="MaxEnroll-1" type="number"
                                           name="MaxEnroll[]" value="<?= (int)($course['max_enroll'] ?: 30) ?>">
                                </div>
                                <?php endif; ?>
                                <?php if ($isOnline) : ?>
                                <div class="col-md-6">
                                    <label for="WebinarLink-1" class="form-label mb-0">
                                        <?= str_starts_with($deliveryMethod, 'Blended') ? 'Webinar' : htmlspecialchars($deliveryMethod) ?> Link
                                    </label>
                                    <span class="link-secondary" tabindex="0" role="img" aria-label="Link format help"
                                          data-bs-toggle="tooltip" data-bs-html="true"
                                          data-bs-title="<small>Please enter a valid url.<br>Alternatively, you can leave the field blank.</small>">
                                        <i class="bi bi-info-circle"></i>
                                    </span>
                                    <input class="form-control WebinarLink" id="WebinarLink-1" type="url"
                                           name="WebinarLink[]" value="">
                                </div>
                                <?php endif; ?>
                                <?php if ($isClassroom) : ?>
                                <div class="col-md-6">
                                    <label for="VenueCity-1" class="form-label">City</label>
                                    <select name="VenueCity[]" id="VenueCity-1" class="form-select mb-0">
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
                                <div class="col px-0">
                                    <label for="AddFacilitating-1" class="form-label mb-0">Facilitating</label>
                                    <span class="link-secondary" tabindex="0" role="img" aria-label="Facilitator help"
                                          data-bs-toggle="tooltip" data-bs-html="true"
                                          data-bs-title="<small>Enter or search facilitator from the dropdown, then select Add.<br>Add facilitators one at a time.</small>">
                                        <i class="bi bi-info-circle"></i>
                                    </span>
                                    <div class="input-group mb-1">
                                        <input class="form-control" list="people-list" id="AddFacilitating-1"
                                               name="AddFacilitating[]" value="">
                                        <button id="AddButton-1" type="button" class="btn btn-secondary">Add</button>
                                    </div>
                                    <datalist id="people-list">
                                        <?php foreach ($allPeople as $p) : ?>
                                        <option value="<?= htmlspecialchars($p['idir']) ?>"><?= htmlspecialchars($p['name']) ?></option>
                                        <?php endforeach; ?>
                                    </datalist>
                                    <input type="hidden" id="Facilitating-1" name="Facilitating[]" value="">
                                    <div id="BadgeContainer-1"></div>
                                </div>
                                <div class="col">
                                    <label for="RequestNotes-1" class="form-label mb-0">Notes</label>
                                    <textarea class="form-control RequestNotes" id="RequestNotes-1"
                                              name="RequestNotes[]"></textarea>
                                </div>
                            </div>
                        </div>
                    </div>

                    <div class="my-3 d-flex justify-content-center">
                        <button id="clone" class="btn btn-primary" type="button" data-count="1" data-cloneid="classdate-1">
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
    // Add Class — clone button
    const button = document.getElementById('clone');

    // Create an array of active user IDIRs for auto-add on input match
    const userIDIRs = JSON.parse('<?= json_encode($idirs) ?>');

    button.addEventListener('click', (event) => {
        let count = button.getAttribute('data-count');
        let newcount = parseInt(count);
        newcount++;
        let newid = 'classdate-' + newcount;
        let datecontainer = document.getElementById('datecontainer');
        let lastDiv = datecontainer.lastElementChild;
        let divClone = lastDiv.cloneNode(true);
        divClone.id = newid;

        // Update form element ids (split on hyphen, replace suffix)
        divClone.querySelectorAll('[id]').forEach(element => {
            element.id = element.id.split('-')[0] + '-' + newcount;
        });

        // Update form labels
        divClone.querySelectorAll('label').forEach(element => {
            if (element.htmlFor) {
                element.htmlFor = element.htmlFor.split('-')[0] + '-' + newcount;
            }
        });

        // Clear any copied badges
        divClone.querySelector('#BadgeContainer-' + newcount).innerHTML = '';

        // Clear the hidden Facilitating value
        let facHidden = divClone.querySelector('#Facilitating-' + newcount);
        if (facHidden) facHidden.value = '';

        // Clear text inputs (AddFacilitating, RequestNotes, WebinarLink)
        divClone.querySelectorAll('input[type="text"], input[type="url"], textarea').forEach(el => {
            el.value = '';
        });

        // Uncheck dedicated checkbox
        divClone.querySelectorAll('input[type="checkbox"]').forEach(el => {
            el.checked = false;
        });

        // Reset select to first option
        divClone.querySelectorAll('select').forEach(el => {
            el.selectedIndex = 0;
        });

        datecontainer.appendChild(divClone);
        button.setAttribute('data-cloneid', newid);
        button.setAttribute('data-count', newcount);

        // Add functionality to the cloned node
        AddFacilitation(newcount);
        toggleDedicated(newcount);
        enableTooltips();
        addCloseButton(newcount);
    });

    // Add Facilitator — badge system with hidden field
    function AddFacilitation(count) {
        const addFacilitatorButton = document.getElementById('AddButton-' + count);
        const addFacilitatorInput = document.getElementById('AddFacilitating-' + count);
        const facilitating = document.getElementById('Facilitating-' + count);
        const facilitatingBadges = document.getElementById('BadgeContainer-' + count);

        let selectedValues = [];

        function addValue(value) {
            if (value && !selectedValues.includes(value)) {
                selectedValues.push(value);
                facilitating.value = selectedValues.join(',');

                const badge = document.createElement('span');
                badge.className = 'badge text-bg-secondary m-1';
                badge.textContent = value;

                const removeBtn = document.createElement('button');
                removeBtn.type = 'button';
                removeBtn.className = 'btn-close btn-close-white ms-2';
                removeBtn.style.fontSize = '0.6rem';

                removeBtn.addEventListener('click', () => {
                    selectedValues = selectedValues.filter(item => item !== value);
                    facilitating.value = selectedValues.join(',');
                    badge.remove();
                });

                badge.appendChild(removeBtn);
                facilitatingBadges.appendChild(badge);
                addFacilitatorInput.value = '';
            }
        }

        addFacilitatorButton.addEventListener('click', () => {
            addValue(addFacilitatorInput.value.trim());
        });

        // Auto-add when a valid IDIR is typed/selected from datalist
        addFacilitatorInput.addEventListener('input', () => {
            const value = addFacilitatorInput.value.trim();
            if (value && !selectedValues.includes(value) && userIDIRs.includes(value)) {
                addValue(value);
            }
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
    function toggleDedicated(count) {
        const dedicatedCheckbox = document.getElementById('Dedicated-' + count);
        const classDate = document.getElementById('classdate-' + count);

        dedicatedCheckbox.addEventListener('change', () => {
            classDate.classList.toggle('border-2');
            classDate.classList.toggle('border-warning');
        });
    }

    // Initialize for the first row
    toggleDedicated(1);
    AddFacilitation(1);
    enableTooltips();
    </script>
<?php include 'includes/footer.php'; ?>
