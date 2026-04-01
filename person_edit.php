<?php
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/db_connection.php';
require_once __DIR__ . '/includes/person_edit_helpers.php';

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

// Handle form submission
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    requireCSRFToken();

    $currentPersonStmt = $db->prepare("
        SELECT Name, Email, Title, profile_image
        FROM people
        WHERE IDIR = ?
    ");
    $currentPersonStmt->execute([$idir]);
    $currentPerson = $currentPersonStmt->fetch(PDO::FETCH_ASSOC);
    if (!$currentPerson) {
        header('Location: people.php');
        exit;
    }

    $resolvedFields = resolveEditablePersonFields($_POST, $currentPerson, isAdmin(), isSuperUser());
    $name = $resolvedFields['Name'];
    $preferredName = $resolvedFields['preferred_name'];
    $email = $resolvedFields['Email'];
    $title = $resolvedFields['Title'];
    $phone = $resolvedFields['Phone'];
    $pronouns = $resolvedFields['Pronouns'];
    $githubHandle = $resolvedFields['github_handle'];
    $status = $resolvedFields['Status'];
    $role = $resolvedFields['Role'];
    $director = $resolvedFields['Director'];
    $roleLevel = $resolvedFields['role_level'];
    $contractorOrg = $resolvedFields['contractor_org'];

    if (empty($name)) {
        $message = 'Name is required.';
        $messageType = 'danger';
    } else {
        // Load current person for old profile_image
        $oldImage = $currentPerson['profile_image'] ?? null;

        $newProfileImage = $oldImage; // default: keep existing

        // Handle photo removal
        if (isset($_POST['remove_photo']) && $_POST['remove_photo'] === '1') {
            if ($oldImage) {
                $oldPath = $profileImageDir . $oldImage;
                if (is_file($oldPath)) {
                    unlink($oldPath);
                }
            }
            $newProfileImage = null;
        }

        // Handle photo upload (overrides removal if both submitted)
        if (isset($_FILES['profile_photo']) && $_FILES['profile_photo']['error'] === UPLOAD_ERR_OK) {
            $uploadError = null;
            $file = $_FILES['profile_photo'];

            // Validate size (5 MB)
            if ($file['size'] > 5 * 1024 * 1024) {
                $uploadError = 'Photo must be under 5 MB.';
            }

            // Validate MIME type via finfo
            $finfo = new finfo(FILEINFO_MIME_TYPE);
            $mime = $finfo->file($file['tmp_name']);
            if (!$uploadError) {
                $allowedMimes = ['image/jpeg', 'image/png', 'image/webp'];
                if (!in_array($mime, $allowedMimes, true)) {
                    $uploadError = 'Photo must be a JPEG, PNG, or WebP image.';
                }
            }

            if (!$uploadError) {
                $uploadError = validateProfilePhotoDimensions(@getimagesize($file['tmp_name']));
            }

            if (!$uploadError) {
                // Load source image
                $srcImage = match ($mime) {
                    'image/jpeg' => imagecreatefromjpeg($file['tmp_name']),
                    'image/png' => imagecreatefrompng($file['tmp_name']),
                    'image/webp' => imagecreatefromwebp($file['tmp_name']),
                    default => false,
                };

                if ($srcImage) {
                    // Handle EXIF rotation for JPEG
                    if ($mime === 'image/jpeg' && function_exists('exif_read_data')) {
                        $exif = @exif_read_data($file['tmp_name']);
                        if ($exif && isset($exif['Orientation'])) {
                            $srcImage = match ((int)$exif['Orientation']) {
                                3 => imagerotate($srcImage, 180, 0),
                                6 => imagerotate($srcImage, -90, 0),
                                8 => imagerotate($srcImage, 90, 0),
                                default => $srcImage,
                            };
                        }
                    }

                    $srcW = imagesx($srcImage);
                    $srcH = imagesy($srcImage);

                    // Read crop coordinates from POST (set by JS crop UI)
                    $cropX = max(0, (int)($_POST['crop_x'] ?? 0));
                    $cropY = max(0, (int)($_POST['crop_y'] ?? 0));
                    $cropW = (int)($_POST['crop_w'] ?? 0);
                    $cropH = (int)($_POST['crop_h'] ?? 0);

                    // Fallback: center-crop the largest square if no valid crop
                    if ($cropW <= 0 || $cropH <= 0) {
                        $side = min($srcW, $srcH);
                        $cropX = (int)(($srcW - $side) / 2);
                        $cropY = (int)(($srcH - $side) / 2);
                        $cropW = $side;
                        $cropH = $side;
                    }

                    // Clamp crop to source bounds
                    $cropX = min($cropX, $srcW - 1);
                    $cropY = min($cropY, $srcH - 1);
                    $cropW = min($cropW, $srcW - $cropX);
                    $cropH = min($cropH, $srcH - $cropY);

                    // Resize to 420x420
                    $dest = imagecreatetruecolor(420, 420);
                    imagecopyresampled($dest, $srcImage, 0, 0, $cropX, $cropY, 420, 420, $cropW, $cropH);

                    // Save as JPEG
                    $filename = strtoupper($idir) . '_' . bin2hex(random_bytes(8)) . '.jpg';
                    ensureDirectoryExists($profileImageDir);
                    imagejpeg($dest, $profileImageDir . $filename, 85);

                    imagedestroy($srcImage);
                    imagedestroy($dest);

                    // Delete old photo
                    if ($oldImage) {
                        $oldPath = $profileImageDir . $oldImage;
                        if (is_file($oldPath)) {
                            unlink($oldPath);
                        }
                    }

                    $newProfileImage = $filename;
                } else {
                    $uploadError = 'Could not read image file.';
                }
            }

            if ($uploadError) {
                $message = $uploadError;
                $messageType = 'danger';
            }
        }

        // Only proceed with DB update if no upload error
        if (!$message) {
            $sql = "UPDATE people SET Name = :name, preferred_name = :preferred_name,
                        Email = :email, Title = :title,
                        Phone = :phone, Pronouns = :pronouns,
                        profile_image = :profile_image,
                        github_handle = :github_handle";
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
            ];

            if (isAdmin()) {
                $sql .= ", Status = :status, Role = :role, Director = :director, contractor_org = :contractor_org";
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
                $sql .= ", role_level = :role_level, Super = :super";
                $params[':role_level'] = $roleLevel;
                $params[':super'] = $roleLevel >= 2 ? '1' : '0';
            }

            $sql .= " WHERE IDIR = :idir";

            $stmt = $db->prepare($sql);
            $stmt->execute($params);

            // Update session cache so header shows new photo immediately
            if (isset($_SESSION['user_data']) && ($_SESSION['user_idir'] ?? '') === $idir) {
                $_SESSION['user_data']['profile_image'] = $newProfileImage;
                $_SESSION['user_data']['github_handle'] = $githubHandle ?: null;
            }

            $_SESSION['settings_message'] = 'Profile updated.';
            $_SESSION['settings_message_type'] = 'success';
            header('Location: ' . APP_BASE_PATH . '/person.php?id=' . urlencode($idir));
            exit;
        }
    }
}

// Load person
$stmt = $db->prepare("SELECT * FROM people WHERE IDIR = ?");
$stmt->execute([$idir]);
$person = $stmt->fetch();

if (!$person) {
    header('Location: people.php');
    exit;
}

$page_title = 'Edit ' . htmlspecialchars($person['Name']);
include 'includes/header.php';
$base = APP_BASE_PATH;
?>

<div class="container-fluid mt-4">
    <nav aria-label="breadcrumb">
        <ol class="breadcrumb">
            <li class="breadcrumb-item"><a href="<?= $base ?>/people.php">People</a></li>
            <li class="breadcrumb-item"><a href="<?= $base ?>/person.php?id=<?= htmlspecialchars(urlencode($idir)) ?>"><?= htmlspecialchars($person['Name']) ?></a></li>
            <li class="breadcrumb-item active">Edit</li>
        </ol>
    </nav>

    <div class="row justify-content-center">
        <div class="col-md-8 col-lg-6">
            <div class="card">
                <div class="card-header">
                    <h1 class="h5 mb-0">Edit Profile — <?= htmlspecialchars($person['Name']) ?></h1>
                </div>
                <div class="card-body">
                    <?php if ($message) : ?>
                        <div class="alert alert-<?= htmlspecialchars($messageType) ?>" role="alert">
                            <?= htmlspecialchars($message) ?>
                        </div>
                    <?php endif; ?>

                    <form method="post" enctype="multipart/form-data">
                        <?= csrfField() ?>

                        <!-- Profile Photo -->
                        <div class="mb-3">
                            <label class="form-label">Profile Photo</label>
                            <div class="row g-3">
                                <div class="col-auto">
                                    <?php if (!empty($person['profile_image'])) : ?>
                                        <img src="<?= $base ?>/profile-image.php?id=<?= urlencode($idir) ?>"
                                             alt="Current profile photo" class="rounded-circle"
                                             width="80" height="80" style="object-fit: cover;"
                                             id="currentPhoto">
                                    <?php else : ?>
                                        <?= profilePlaceholder(displayName($person), 80) ?>
                                    <?php endif; ?>
                                </div>
                                <div class="col">
                                    <input type="file" class="form-control mb-2" id="profile_photo" name="profile_photo"
                                           accept="image/jpeg,image/png,image/webp">
                                    <div class="form-text">JPEG, PNG, or WebP. Max 5 MB. Will be cropped to a square and resized to 420 &times; 420.</div>
                                    <?php if (!empty($person['profile_image'])) : ?>
                                        <div class="form-check mt-1">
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

                        <div class="mb-3">
                            <label class="form-label">IDIR</label>
                            <input type="text" class="form-control" value="<?= htmlspecialchars($person['IDIR']) ?>" disabled>
                        </div>

                        <div class="mb-3">
                            <label for="name" class="form-label">Legal Name <span class="text-danger">*</span></label>
                            <input type="text" class="form-control" id="name" name="name"
                                   value="<?= htmlspecialchars($person['Name'] ?? '') ?>" <?= isAdmin() ? 'required' : 'readonly aria-readonly="true"' ?>>
                            <div class="form-text"><?= isAdmin() ? 'Official name from the employee directory.' : 'Directory-managed. Contact an admin to correct it.' ?></div>
                        </div>

                        <div class="mb-3">
                            <label for="preferred_name" class="form-label">Preferred Name</label>
                            <input type="text" class="form-control" id="preferred_name" name="preferred_name"
                                   value="<?= htmlspecialchars($person['preferred_name'] ?? '') ?>"
                                   placeholder="Leave blank to use legal name">
                            <div class="form-text">If you go by a different first name, enter it here. It will replace your first name throughout the app (e.g., "Alex Smith" instead of "Alexander Smith").</div>
                        </div>

                        <div class="mb-3">
                            <label for="email" class="form-label">Email</label>
                            <input type="email" class="form-control" id="email" name="email"
                                   value="<?= htmlspecialchars($person['Email'] ?? '') ?>" <?= isAdmin() ? '' : 'readonly aria-readonly="true"' ?>>
                            <?php if (!isAdmin()) : ?>
                                <div class="form-text">Directory-managed. Contact an admin to correct it.</div>
                            <?php endif; ?>
                        </div>

                        <div class="mb-3">
                            <label for="title" class="form-label">Title</label>
                            <input type="text" class="form-control" id="title" name="title"
                                   value="<?= htmlspecialchars($person['Title'] ?? '') ?>" <?= isAdmin() ? '' : 'readonly aria-readonly="true"' ?>>
                            <?php if (!isAdmin()) : ?>
                                <div class="form-text">Directory-managed. Contact an admin to correct it.</div>
                            <?php endif; ?>
                        </div>

                        <div class="mb-3">
                            <label for="phone" class="form-label">Phone</label>
                            <input type="text" class="form-control" id="phone" name="phone"
                                   value="<?= htmlspecialchars($person['Phone'] ?? '') ?>">
                        </div>

                        <div class="mb-3">
                            <label for="pronouns" class="form-label">Pronouns</label>
                            <input type="text" class="form-control" id="pronouns" name="pronouns"
                                   value="<?= htmlspecialchars($person['Pronouns'] ?? '') ?>">
                        </div>

                        <div class="mb-3">
                            <label for="github_handle" class="form-label">GitHub</label>
                            <div class="input-group">
                                <span class="input-group-text">@</span>
                                <input type="text" class="form-control" id="github_handle" name="github_handle"
                                       value="<?= htmlspecialchars($person['github_handle'] ?? '') ?>"
                                       placeholder="username">
                            </div>
                            <div class="form-text">Your GitHub username. Shown on your profile with a link to your GitHub page.</div>
                        </div>

                        <?php if (isAdmin()) : ?>
                            <hr>
                            <p class="text-body-secondary small">Admin fields</p>

                            <div class="mb-3">
                                <label for="status" class="form-label">Status</label>
                                <select class="form-select" id="status" name="status">
                                    <?php foreach (['Active', 'Inactive', 'On Hold', 'Requested'] as $s) : ?>
                                        <option value="<?= $s ?>" <?= ($person['Status'] ?? '') === $s ? 'selected' : '' ?>>
                                            <?= $s ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>

                            <div class="mb-3">
                                <label for="role" class="form-label">Team</label>
                                <select class="form-select" id="role" name="role">
                                    <option value="">— None —</option>
                                    <?php foreach ($teams as $team) : ?>
                                        <option value="<?= htmlspecialchars($team['id']) ?>"
                                                <?= ($person['Role'] ?? '') === $team['id'] ? 'selected' : '' ?>>
                                            <?= htmlspecialchars($team['name']) ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>

                            <div class="mb-3">
                                <label for="director" class="form-label">Director</label>
                                <input type="text" class="form-control" id="director" name="director"
                                       value="<?= htmlspecialchars($person['Director'] ?? '') ?>">
                            </div>

                            <div class="mb-3">
                                <label for="contractor_org" class="form-label">Contractor Organization</label>
                                <input type="text" class="form-control" id="contractor_org" name="contractor_org"
                                       value="<?= htmlspecialchars($person['contractor_org'] ?? '') ?>"
                                       placeholder="e.g. TES (leave blank for regular employees)">
                                <div class="form-text">Contractors are excluded from demographic API audits.</div>
                            </div>
                        <?php endif; ?>

                        <?php if (isSuperUser()) : ?>
                            <hr>
                            <p class="text-body-secondary small">Super admin fields</p>

                            <div class="mb-3">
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
                        <?php endif; ?>

                        <div class="d-flex gap-2">
                            <button type="submit" class="btn btn-primary">Save Changes</button>
                            <a href="<?= $base ?>/person.php?id=<?= htmlspecialchars(urlencode($idir)) ?>" class="btn btn-outline-secondary">Cancel</a>
                        </div>
                    </form>
                </div>
            </div>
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
