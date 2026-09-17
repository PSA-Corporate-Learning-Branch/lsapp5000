<?php
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/db_connection.php';
require_once __DIR__ . '/includes/person_edit_helpers.php';
require_once __DIR__ . '/includes/person_service.php';
require_once __DIR__ . '/includes/profile_image_service.php';

requireAuth();

$idir = $_GET['id'] ?? '';
if (empty($idir)) {
    header('Location: people.php');
    exit;
}

// Only superadmins or the person themselves can edit
$currentUser = getAuthenticatedUser();
if (!isAdmin() && $currentUser !== $idir) {
    showAccessDenied('Insufficient Privileges', 'You can only edit your own profile.');
    exit;
}

$message = '';
$messageType = '';

// Load teams for the Role dropdown
$teams = $db->query("SELECT id, name FROM teams ORDER BY sort_order")->fetchAll(PDO::FETCH_ASSOC);

$profileImageDir = UPLOADS_DIR . 'profile-images' . DIRECTORY_SEPARATOR;

// Handle IDIR rename (super-only, separate form)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'rename_idir') {
    requireCSRFToken();
    if (!isSuperUser()) {
        showAccessDenied('Insufficient Privileges', 'Only superadmins can rename an IDIR.');
        exit;
    }

    $personIdStmt = $db->prepare("SELECT id FROM people WHERE idir = ?");
    $personIdStmt->execute([$idir]);
    $personId = $personIdStmt->fetchColumn();
    if ($personId === false) {
        header('Location: people.php');
        exit;
    }

    $newIdirInput = trim((string)($_POST['new_idir'] ?? ''));
    $confirmed = !empty($_POST['rename_confirm']);

    if (!$confirmed) {
        redirectWithFlash(
            APP_BASE_PATH . '/person_edit.php?id=' . urlencode($idir),
            'You must check the confirmation box to rename an IDIR.',
            'danger'
        );
    }

    $result = renamePersonIdir($db, (int)$personId, $newIdirInput, $currentUser);
    $targetIdir = ($result['type'] === 'success') ? $result['new_idir'] : $idir;
    redirectWithFlash(
        APP_BASE_PATH . '/person_edit.php?id=' . urlencode($targetIdir),
        $result['message'],
        $result['type']
    );
}

// Handle form submission
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    requireCSRFToken();

    $currentPersonStmt = $db->prepare("
        SELECT name, email, title, profile_image
        FROM people
        WHERE idir = ?
    ");
    $currentPersonStmt->execute([$idir]);
    $currentPerson = $currentPersonStmt->fetch(PDO::FETCH_ASSOC);
    if (!$currentPerson) {
        header('Location: people.php');
        exit;
    }

    $resolvedFields = resolveEditablePersonFields($_POST, $currentPerson, isAdmin(), isSuperUser());
    $name = $resolvedFields['name'];
    $preferredName = $resolvedFields['preferred_name'];
    $email = $resolvedFields['email'];
    $title = $resolvedFields['title'];
    $phone = $resolvedFields['phone'];
    $pronouns = $resolvedFields['pronouns'];
    $githubHandle = $resolvedFields['github_handle'];
    $status = $resolvedFields['status'];
    $role = $resolvedFields['role'];
    $director = $resolvedFields['director'];
    $roleLevel = $resolvedFields['role_level'];
    $contractorOrg = $resolvedFields['contractor_org'];
    $notificationMode = $resolvedFields['email_notification_mode'];

    if (empty($name)) {
        $message = 'Name is required.';
        $messageType = 'danger';
    } else {
        // Load current person for old profile_image
        $oldImage = $currentPerson['profile_image'] ?? null;

        $newProfileImage = $oldImage; // default: keep existing

        // Handle photo removal
        if (isset($_POST['remove_photo']) && $_POST['remove_photo'] === '1') {
            removeProfilePhoto($profileImageDir, $oldImage);
            $newProfileImage = null;
        }

        // Handle photo upload (overrides removal if both submitted)
        if (isset($_FILES['profile_photo']) && $_FILES['profile_photo']['error'] === UPLOAD_ERR_OK) {
            $cropCoords = [
                'x' => (int)($_POST['crop_x'] ?? 0),
                'y' => (int)($_POST['crop_y'] ?? 0),
                'w' => (int)($_POST['crop_w'] ?? 0),
                'h' => (int)($_POST['crop_h'] ?? 0),
            ];
            $uploadResult = processProfilePhotoUpload($idir, $_FILES['profile_photo'], $cropCoords, $profileImageDir, $oldImage);
            if ($uploadResult['error']) {
                $message = $uploadResult['error'];
                $messageType = 'danger';
            } else {
                $newProfileImage = $uploadResult['filename'];
            }
        }

        // Only proceed with DB update if no upload error
        if (!$message) {
            $sql = "UPDATE people SET name = :name, preferred_name = :preferred_name,
                        email = :email, title = :title,
                        phone = :phone, pronouns = :pronouns,
                        profile_image = :profile_image,
                        github_handle = :github_handle,
                        email_notification_mode = :email_notification_mode";
            $params = [
                ':idir' => $idir,
                ':name' => $name,
                ':preferred_name' => $preferredName ?: null,
                ':email' => $email,
                ':title' => $title,
                ':phone' => $phone,
                ':pronouns' => $pronouns,
                ':profile_image' => $newProfileImage,
                ':github_handle' => $githubHandle ?: null,
                ':email_notification_mode' => $notificationMode,
            ];

            if (isAdmin()) {
                $sql .= ", status = :status, role = :role, director = :director, contractor_org = :contractor_org";
                $params[':status'] = $status;
                $params[':role'] = $role ?: null;
                $params[':director'] = $director ?: null;
                $params[':contractor_org'] = $contractorOrg ?: null;

                // Clear audit flag when marking as contractor (they won't be in the API)
                if ($contractorOrg) {
                    $sql .= ", audit_flag = NULL";
                }
            }
            if (isSuperUser() && $roleLevel !== null) {
                $sql .= ", role_level = :role_level, super = :super";
                $params[':role_level'] = $roleLevel;
                $params[':super'] = $roleLevel >= 2 ? '1' : '0';
            }

            $sql .= " WHERE idir = :idir";

            $stmt = $db->prepare($sql);
            $stmt->execute($params);

            // Update session cache so header shows new photo immediately
            if (isset($_SESSION['user_data']) && ($_SESSION['user_idir'] ?? '') === $idir) {
                $_SESSION['user_data']['profile_image'] = $newProfileImage;
                $_SESSION['user_data']['github_handle'] = $githubHandle ?: null;
            }

            redirectWithFlash(APP_BASE_PATH . '/person.php?id=' . urlencode($idir), 'Profile updated.', 'success');
        }
    }
}

// Pick up flash from rename redirect
$flash = getFlash();
if ($flash && !$message) {
    $message = $flash['message'];
    $messageType = $flash['type'];
}

// Load person
$stmt = $db->prepare("SELECT * FROM people WHERE idir = ?");
$stmt->execute([$idir]);
$person = $stmt->fetch();

if (!$person) {
    header('Location: people.php');
    exit;
}

$page_title = 'Edit ' . htmlspecialchars($person['name']);
include 'includes/header.php';
$base = APP_BASE_PATH;
?>

<div class="container-fluid mt-4">
    <nav aria-label="breadcrumb">
        <ol class="breadcrumb">
            <li class="breadcrumb-item"><a href="<?= $base ?>/people.php">People</a></li>
            <li class="breadcrumb-item"><a href="<?= $base ?>/person.php?id=<?= htmlspecialchars(urlencode($idir)) ?>"><?= htmlspecialchars($person['name']) ?></a></li>
            <li class="breadcrumb-item active">Edit</li>
        </ol>
    </nav>

    <?php
    require_once __DIR__ . '/includes/app_settings.php';
    $digestSendTime = getAppSetting('digest_send_time') ?: '16:30';
    $digestSendDisplay = date('g:ia', strtotime($digestSendTime));
    $mode = $person['email_notification_mode'] ?? 'instant';
    $directoryNote = isAdmin() ? '' : 'Directory-managed. Contact an admin to correct it.';
    ?>

    <div class="row justify-content-center">
        <div class="col-xl-10 col-lg-11">
            <?php if ($message) : ?>
                <div class="alert alert-<?= htmlspecialchars($messageType) ?>" role="alert">
                    <?= htmlspecialchars($message) ?>
                </div>
            <?php endif; ?>

            <form method="post" enctype="multipart/form-data">
                <?= csrfField() ?>

                <div class="d-flex justify-content-between align-items-center mb-3">
                    <h1 class="h4 mb-0">Edit Profile — <?= htmlspecialchars($person['name']) ?><?= docInfoIcon('docs/guides/people-and-teams.md', 'About People and Teams') ?></h1>
                </div>

                <!-- Profile Photo -->
                <div class="card mb-3">
                    <div class="card-header"><h2 class="h6 mb-0">Profile Photo</h2></div>
                    <div class="card-body">
                        <div class="row g-3 align-items-start">
                            <div class="col-auto">
                                <?php if (!empty($person['profile_image'])) : ?>
                                    <img src="<?= $base ?>/profile-image.php?id=<?= htmlspecialchars(urlencode($idir)) ?>"
                                         alt="Current profile photo" class="rounded-circle"
                                         width="96" height="96" style="object-fit: cover;"
                                         id="currentPhoto">
                                <?php else : ?>
                                    <?= profilePlaceholder(displayName($person), 96) ?>
                                <?php endif; ?>
                            </div>
                            <div class="col">
                                <label for="profile_photo" class="form-label">Upload a new profile photo</label>
                                <input type="file" class="form-control mb-2" id="profile_photo" name="profile_photo"
                                       accept="image/jpeg,image/png,image/webp">
                                <div class="form-text">JPEG, PNG, or WebP. Max 5 MB. Cropped to a square and resized to 420 &times; 420.</div>
                                <?php if (!empty($person['profile_image'])) : ?>
                                    <div class="form-check mt-2">
                                        <input type="checkbox" class="form-check-input" id="remove_photo" name="remove_photo" value="1">
                                        <label class="form-check-label small" for="remove_photo">Remove current photo</label>
                                    </div>
                                <?php endif; ?>
                            </div>
                        </div>

                        <!-- Crop UI (shown by JS after file selection) -->
                        <div id="cropUI" class="mt-3 d-none">
                            <div class="card bg-body-tertiary">
                                <div class="card-body">
                                    <p class="small text-body-secondary mb-2">Drag to reposition. Scroll or use the slider to zoom.</p>
                                    <div class="row g-3 align-items-start">
                                        <div class="col">
                                            <div id="cropContainer" style="position: relative; overflow: hidden; width: 100%; max-width: 400px; aspect-ratio: 1; border: 2px solid var(--bs-border-color); border-radius: var(--bs-border-radius); cursor: grab; touch-action: none;">
                                                <img id="cropSource" alt="Crop preview" style="position: absolute; user-select: none; -webkit-user-drag: none;">
                                            </div>
                                            <input type="range" class="form-range mt-2" id="cropZoom" min="100" max="300" value="100" style="max-width: 400px;" aria-label="Zoom">
                                        </div>
                                        <div class="col-auto text-center">
                                            <canvas id="cropPreview" width="120" height="120" class="rounded-circle" style="border: 2px solid var(--bs-border-color);"></canvas>
                                            <div class="small text-body-secondary mt-1">Preview</div>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </div>

                        <input type="hidden" name="crop_x" id="crop_x" value="0">
                        <input type="hidden" name="crop_y" id="crop_y" value="0">
                        <input type="hidden" name="crop_w" id="crop_w" value="0">
                        <input type="hidden" name="crop_h" id="crop_h" value="0">
                    </div>
                </div>

                <!-- Identity -->
                <div class="card mb-3">
                    <div class="card-header"><h2 class="h6 mb-0">Identity</h2></div>
                    <div class="card-body">
                        <div class="row g-3">
                            <div class="col-md-4">
                                <label for="idir" class="form-label">IDIR</label>
                                <input type="text" class="form-control" id="idir" value="<?= htmlspecialchars($person['idir']) ?>" disabled>
                            </div>
                            <div class="col-md-4">
                                <label for="name" class="form-label">Legal Name <span class="text-danger">*</span></label>
                                <input type="text" class="form-control" id="name" name="name"
                                       value="<?= htmlspecialchars($person['name'] ?? '') ?>" <?= isAdmin() ? 'required' : 'readonly aria-readonly="true"' ?>>
                                <div class="form-text"><?= isAdmin() ? 'Official name from the employee directory.' : $directoryNote ?></div>
                            </div>
                            <div class="col-md-4">
                                <label for="preferred_name" class="form-label">Preferred Name</label>
                                <input type="text" class="form-control" id="preferred_name" name="preferred_name"
                                       value="<?= htmlspecialchars($person['preferred_name'] ?? '') ?>"
                                       placeholder="Leave blank to use legal name">
                                <div class="form-text">Replaces your first name throughout the app.</div>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Contact -->
                <div class="card mb-3">
                    <div class="card-header"><h2 class="h6 mb-0">Contact</h2></div>
                    <div class="card-body">
                        <div class="row g-3">
                            <div class="col-md-6">
                                <label for="email" class="form-label">Email</label>
                                <input type="email" class="form-control" id="email" name="email"
                                       value="<?= htmlspecialchars($person['email'] ?? '') ?>" <?= isAdmin() ? '' : 'readonly aria-readonly="true"' ?>>
                                <?php if (!isAdmin()) : ?>
                                    <div class="form-text"><?= $directoryNote ?></div>
                                <?php endif; ?>
                            </div>
                            <div class="col-md-6">
                                <label for="phone" class="form-label">Phone</label>
                                <input type="text" class="form-control" id="phone" name="phone"
                                       value="<?= htmlspecialchars($person['phone'] ?? '') ?>">
                            </div>
                            <div class="col-md-6">
                                <label for="title" class="form-label">Title</label>
                                <input type="text" class="form-control" id="title" name="title"
                                       value="<?= htmlspecialchars($person['title'] ?? '') ?>" <?= isAdmin() ? '' : 'readonly aria-readonly="true"' ?>>
                                <?php if (!isAdmin()) : ?>
                                    <div class="form-text"><?= $directoryNote ?></div>
                                <?php endif; ?>
                            </div>
                            <div class="col-md-6">
                                <label for="pronouns" class="form-label">Pronouns</label>
                                <input type="text" class="form-control" id="pronouns" name="pronouns"
                                       value="<?= htmlspecialchars($person['pronouns'] ?? '') ?>">
                            </div>
                            <div class="col-md-6">
                                <label for="github_handle" class="form-label">GitHub</label>
                                <div class="input-group">
                                    <span class="input-group-text">@</span>
                                    <input type="text" class="form-control" id="github_handle" name="github_handle"
                                           value="<?= htmlspecialchars($person['github_handle'] ?? '') ?>"
                                           placeholder="username">
                                </div>
                                <div class="form-text">Shown on your profile with a link to your GitHub page. Also credits documentation edits and course-repo imports you make through LSApp to your GitHub account.</div>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Preferences -->
                <div class="card mb-3">
                    <div class="card-header"><h2 class="h6 mb-0">Preferences</h2></div>
                    <div class="card-body">
                        <fieldset>
                            <legend class="form-label">Email notifications<?= docInfoIcon('docs/guides/email/daily-digest.md', 'About the daily digest') ?></legend>
                            <div class="form-check">
                                <input type="radio" class="form-check-input" id="notify_instant"
                                       name="email_notification_mode" value="instant"
                                       <?= $mode === 'instant' ? 'checked' : '' ?>>
                                <label class="form-check-label" for="notify_instant">
                                    Batched — about 10 minutes for change requests (default)
                                </label>
                            </div>
                            <div class="form-check">
                                <input type="radio" class="form-check-input" id="notify_digest"
                                       name="email_notification_mode" value="daily_digest"
                                       <?= $mode === 'daily_digest' ? 'checked' : '' ?>>
                                <label class="form-check-label" for="notify_digest">
                                    Send me one daily digest at <?= htmlspecialchars($digestSendDisplay) ?>
                                </label>
                            </div>
                            <div class="form-text">
                                Change request activity is combined into one summary per request.
                                Other notifications keep their existing timing; eligible internal updates
                                join your daily digest when selected. Other confirmations and action-required emails stay immediate.
                            </div>
                        </fieldset>
                    </div>
                </div>

                <?php if (isAdmin()) : ?>
                <!-- Admin -->
                <div class="card mb-3 border-warning-subtle">
                    <div class="card-header bg-warning-subtle">
                        <h2 class="h6 mb-0">Admin <span class="badge bg-warning-subtle text-warning-emphasis">admin only</span></h2>
                    </div>
                    <div class="card-body">
                        <div class="row g-3">
                            <div class="col-md-3">
                                <label for="status" class="form-label">Status</label>
                                <select class="form-select" id="status" name="status">
                                    <?php foreach (['Active', 'Inactive', 'On Hold', 'Requested'] as $s) : ?>
                                        <option value="<?= $s ?>" <?= ($person['status'] ?? '') === $s ? 'selected' : '' ?>><?= $s ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="col-md-3">
                                <label for="role" class="form-label">Team</label>
                                <select class="form-select" id="role" name="role">
                                    <option value="">— None —</option>
                                    <?php foreach ($teams as $team) : ?>
                                        <option value="<?= htmlspecialchars($team['id']) ?>"
                                                <?= ($person['role'] ?? '') === $team['id'] ? 'selected' : '' ?>>
                                            <?= htmlspecialchars($team['name']) ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="col-md-3">
                                <label for="director" class="form-label">Director</label>
                                <input type="text" class="form-control" id="director" name="director"
                                       value="<?= htmlspecialchars($person['director'] ?? '') ?>">
                            </div>
                            <div class="col-md-3">
                                <label for="contractor_org" class="form-label">Contractor Org</label>
                                <input type="text" class="form-control" id="contractor_org" name="contractor_org"
                                       value="<?= htmlspecialchars($person['contractor_org'] ?? '') ?>"
                                       placeholder="e.g. TES">
                                <div class="form-text">Excluded from demographic audits.</div>
                            </div>
                        </div>
                    </div>
                </div>
                <?php endif; ?>

                <?php if (isSuperUser()) : ?>
                <!-- Super -->
                <div class="card mb-3 border-danger-subtle">
                    <div class="card-header bg-danger-subtle">
                        <h2 class="h6 mb-0">Access Control <span class="badge bg-danger-subtle text-danger-emphasis">super only</span><?= docInfoIcon('docs/guides/permission-levels.md', 'About permission levels') ?></h2>
                    </div>
                    <div class="card-body">
                        <div class="row g-3">
                            <div class="col-md-4">
                                <label for="role_level" class="form-label">Permission Level</label>
                                <select class="form-select" id="role_level" name="role_level">
                                    <?php
                                    $currentLevel = (int)($person['role_level'] ?? 0);
                                    foreach ([0 => 'User', 1 => 'Admin', 2 => 'Super'] as $lvl => $label) : ?>
                                        <option value="<?= $lvl ?>" <?= $currentLevel === $lvl ? 'selected' : '' ?>><?= $label ?></option>
                                    <?php endforeach; ?>
                                </select>
                                <div class="form-text">User = view only. Admin = manage courses, people, partners. Super = full system access.</div>
                            </div>
                        </div>
                    </div>
                </div>
                <?php endif; ?>

                <div class="d-flex gap-2 mb-4">
                    <button type="submit" class="btn btn-primary">Save Changes</button>
                    <a href="<?= $base ?>/person.php?id=<?= htmlspecialchars(urlencode($idir)) ?>" class="btn btn-outline-secondary">Cancel</a>
                </div>
            </form>

            <?php if (isSuperUser()) : ?>
                <div class="card mb-4 border-danger-subtle">
                    <div class="card-header bg-danger-subtle">
                        <h2 class="h6 mb-0">Rename IDIR</h2>
                    </div>
                    <div class="card-body">
                        <p class="small text-body-secondary mb-3">
                            Use this when the directory has changed this person's IDIR. Updates <code>people.IDIR</code>
                            and cascades to denormalized references in <code>courses</code>, <code>classes</code>,
                            and <code>partner_contacts</code>. Audit history is preserved with the original IDIR.
                        </p>
                        <form method="post" class="row g-3 align-items-end">
                            <?= csrfField() ?>
                            <input type="hidden" name="action" value="rename_idir">
                            <div class="col-md-4">
                                <label for="current_idir" class="form-label">Current IDIR</label>
                                <input type="text" class="form-control" id="current_idir"
                                       value="<?= htmlspecialchars($person['idir']) ?>" disabled>
                            </div>
                            <div class="col-md-4">
                                <label for="new_idir" class="form-label">New IDIR <span class="text-danger">*</span></label>
                                <input type="text" class="form-control" id="new_idir" name="new_idir"
                                       pattern="[A-Za-z0-9._\-]+" required>
                            </div>
                            <div class="col-md-4">
                                <button type="submit" class="btn btn-danger">Rename</button>
                            </div>
                            <div class="col-12">
                                <div class="form-check">
                                    <input class="form-check-input" type="checkbox" id="rename_confirm" name="rename_confirm" value="1" required>
                                    <label class="form-check-label" for="rename_confirm">
                                        I understand this rewrites the IDIR for <strong><?= htmlspecialchars($person['name']) ?></strong>
                                        across the application.
                                    </label>
                                </div>
                            </div>
                        </form>
                    </div>
                </div>
            <?php endif; ?>
        </div>
    </div>
</div>

<!--
    Profile photo crop UI.
    JavaScript is required here because there is no HTML/CSS-only way to let a
    user select and preview a crop region on an image. The implementation is
    dependency-free vanilla JS using FileReader, <canvas>, and pointer events.
-->
<script>
(function () {
    var fileInput = document.getElementById('profile_photo');
    var cropUI = document.getElementById('cropUI');
    var container = document.getElementById('cropContainer');
    var img = document.getElementById('cropSource');
    var zoomSlider = document.getElementById('cropZoom');
    var preview = document.getElementById('cropPreview');
    var ctx = preview.getContext('2d');
    var cropX = document.getElementById('crop_x');
    var cropY = document.getElementById('crop_y');
    var cropW = document.getElementById('crop_w');
    var cropH = document.getElementById('crop_h');

    var naturalW = 0, naturalH = 0;
    var scale = 1, offsetX = 0, offsetY = 0;
    var dragging = false, startPX = 0, startPY = 0, startOX = 0, startOY = 0;

    fileInput.addEventListener('change', function () {
        var file = this.files[0];
        if (!file || !file.type.match(/^image\/(jpeg|png|webp)$/)) return;

        var reader = new FileReader();
        reader.onload = function (e) {
            img.onload = function () {
                naturalW = img.naturalWidth;
                naturalH = img.naturalHeight;
                scale = 1;
                zoomSlider.value = 100;
                offsetX = 0;
                offsetY = 0;
                fitImage();
                cropUI.classList.remove('d-none');
            };
            img.src = e.target.result;
        };
        reader.readAsDataURL(file);
    });

    function fitImage() {
        // The container is square. Fit so the shorter side fills the container.
        var boxW = container.clientWidth;
        var boxH = container.clientHeight;
        var baseScale = Math.max(boxW / naturalW, boxH / naturalH);
        var displayW = naturalW * baseScale * (scale / 100);
        var displayH = naturalH * baseScale * (scale / 100);

        // Clamp offset so image always covers the container
        var maxOX = 0, minOX = boxW - displayW;
        var maxOY = 0, minOY = boxH - displayH;
        offsetX = Math.min(maxOX, Math.max(minOX, offsetX));
        offsetY = Math.min(maxOY, Math.max(minOY, offsetY));

        img.style.width = displayW + 'px';
        img.style.height = displayH + 'px';
        img.style.left = offsetX + 'px';
        img.style.top = offsetY + 'px';

        updateCropValues(boxW, boxH, displayW, displayH);
        drawPreview();
    }

    function updateCropValues(boxW, boxH, displayW, displayH) {
        // Map the visible container square back to source pixel coordinates
        var scaleToNatural = naturalW / displayW;
        var sx = (-offsetX) * scaleToNatural;
        var sy = (-offsetY) * scaleToNatural;
        var sw = boxW * scaleToNatural;
        var sh = boxH * scaleToNatural;

        cropX.value = Math.round(Math.max(0, sx));
        cropY.value = Math.round(Math.max(0, sy));
        cropW.value = Math.round(Math.min(sw, naturalW - sx));
        cropH.value = Math.round(Math.min(sh, naturalH - sy));
    }

    function drawPreview() {
        var cx = parseInt(cropX.value) || 0;
        var cy = parseInt(cropY.value) || 0;
        var cw = parseInt(cropW.value) || naturalW;
        var ch = parseInt(cropH.value) || naturalH;
        ctx.clearRect(0, 0, 120, 120);
        if (img.complete && naturalW > 0) {
            ctx.drawImage(img, cx, cy, cw, ch, 0, 0, 120, 120);
        }
    }

    // Zoom
    zoomSlider.addEventListener('input', function () {
        var oldScale = scale;
        scale = parseInt(this.value);
        // Zoom towards center
        var boxW = container.clientWidth;
        var boxH = container.clientHeight;
        var ratio = scale / oldScale;
        offsetX = boxW / 2 - ratio * (boxW / 2 - offsetX);
        offsetY = boxH / 2 - ratio * (boxH / 2 - offsetY);
        fitImage();
    });

    // Mouse wheel zoom
    container.addEventListener('wheel', function (e) {
        e.preventDefault();
        var delta = e.deltaY > 0 ? -10 : 10;
        var newVal = Math.min(300, Math.max(100, parseInt(zoomSlider.value) + delta));
        zoomSlider.value = newVal;
        zoomSlider.dispatchEvent(new Event('input'));
    }, { passive: false });

    // Drag
    container.addEventListener('pointerdown', function (e) {
        dragging = true;
        startPX = e.clientX;
        startPY = e.clientY;
        startOX = offsetX;
        startOY = offsetY;
        container.setPointerCapture(e.pointerId);
        container.style.cursor = 'grabbing';
    });

    container.addEventListener('pointermove', function (e) {
        if (!dragging) return;
        offsetX = startOX + (e.clientX - startPX);
        offsetY = startOY + (e.clientY - startPY);
        fitImage();
    });

    container.addEventListener('pointerup', function () {
        dragging = false;
        container.style.cursor = 'grab';
    });
})();
</script>

<?php require_once 'includes/footer.php'; ?>
