<?php
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/db_connection.php';
require_once __DIR__ . '/includes/app_settings.php';

requireAuth(true); // superadmin only
requireCSRFToken();

$base = APP_BASE_PATH;
$authUser = getCurrentUser();
$authIdir = $authUser['IDIR'] ?? 'unknown';

// --- POST actions ---
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';

    if ($action === 'rotate') {
        // Archive current code
        $currentCode = getAppSetting('open_access_code');
        $currentCreated = getAppSetting('open_access_code_created');
        $currentCreatedBy = getAppSetting('open_access_code_created_by');

        if ($currentCode) {
            $history = json_decode(getAppSetting('open_access_code_history') ?? '[]', true);
            $history[] = [
                'code' => $currentCode,
                'created' => $currentCreated,
                'createdby' => $currentCreatedBy,
            ];
            setAppSetting('open_access_code_history', json_encode($history));
        }

        // Generate new code
        $newCode = substr(str_shuffle('abcdefghjkmnpqrstuvwxyz23456789'), 0, 10);
        setAppSetting('open_access_code', $newCode);
        setAppSetting('open_access_code_created', date('Y-m-d H:i:s'));
        setAppSetting('open_access_code_created_by', $authIdir);

        $_SESSION['oa_flash_type'] = 'success';
        $_SESSION['oa_flash_message'] = 'Access code rotated. New code: ' . $newCode;
    } elseif ($action === 'restore') {
        $index = (int) ($_POST['index'] ?? -1);
        $history = json_decode(getAppSetting('open_access_code_history') ?? '[]', true);

        if (isset($history[$index])) {
            // Archive current code first
            $currentCode = getAppSetting('open_access_code');
            $currentCreated = getAppSetting('open_access_code_created');
            $currentCreatedBy = getAppSetting('open_access_code_created_by');

            $restored = $history[$index];
            unset($history[$index]);
            $history = array_values($history);

            if ($currentCode) {
                $history[] = [
                    'code' => $currentCode,
                    'created' => $currentCreated,
                    'createdby' => $currentCreatedBy,
                ];
            }

            setAppSetting('open_access_code', $restored['code']);
            setAppSetting('open_access_code_created', $restored['created']);
            setAppSetting('open_access_code_created_by', $restored['createdby']);
            setAppSetting('open_access_code_history', json_encode($history));

            $_SESSION['oa_flash_type'] = 'success';
            $_SESSION['oa_flash_message'] = 'Restored code: ' . $restored['code'];
        } else {
            $_SESSION['oa_flash_type'] = 'danger';
            $_SESSION['oa_flash_message'] = 'Could not restore: invalid history entry.';
        }
    }

    header('Location: ' . $base . '/open-access-code-manager.php');
    exit;
}

// --- Load data for display ---
$currentCode = getAppSetting('open_access_code');
$currentCreated = getAppSetting('open_access_code_created') ?? '';
$currentCreatedBy = getAppSetting('open_access_code_created_by') ?? '';
$history = json_decode(getAppSetting('open_access_code_history') ?? '[]', true);

// Build the public URL for open access links
$openAccessUrl = OPEN_ACCESS_PUBLIC_URL;
if (!$openAccessUrl) {
    // Fallback: construct from current host
    $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
    $host = $_SERVER['HTTP_HOST'] ?? 'localhost:8383';
    $openAccessUrl = $scheme . '://' . $host . OPEN_ACCESS_BASE_PATH;
}
$openAccessUrl = rtrim($openAccessUrl, '/');

// Courses opted into open access
$courses = $db->query("
    SELECT CourseID, CourseName, CourseShort, CourseNameSlug, Status
    FROM courses
    WHERE LOWER(OpenAccessOptin) IN ('yes', 'on', '1', 'true')
    ORDER BY CourseName
")->fetchAll(PDO::FETCH_ASSOC);

// Flash messages
$flashMessage = $_SESSION['oa_flash_message'] ?? '';
$flashType = $_SESSION['oa_flash_type'] ?? 'info';
unset($_SESSION['oa_flash_message'], $_SESSION['oa_flash_type']);

$page_title = 'Open Access Code Manager';
include 'includes/header.php';
?>

<div class="container-fluid mt-4">
    <nav aria-label="breadcrumb">
        <ol class="breadcrumb">
            <li class="breadcrumb-item"><a href="<?= $base ?>/">Dashboard</a></li>
            <li class="breadcrumb-item active">Open Access Code Manager</li>
        </ol>
    </nav>

    <h1 class="mb-4">Open Access Code Manager</h1>

    <?php if ($flashMessage) : ?>
        <div class="alert alert-<?= htmlspecialchars($flashType) ?> alert-dismissible fade show">
            <?= htmlspecialchars($flashMessage) ?>
            <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
        </div>
    <?php endif; ?>

    <?php if (!$currentCode) : ?>
        <div class="alert alert-warning">
            No access code configured. Run the migration first:
            <code>php tools/migrate_open_access_code.php</code>
        </div>
    <?php endif; ?>

    <div class="row g-4">
        <!-- Current Code -->
        <div class="col-lg-6">
            <div class="card">
                <div class="card-header">
                    <h2 class="h5 mb-0">Current Access Code</h2>
                </div>
                <div class="card-body">
                    <?php if ($currentCode) : ?>
                        <p class="display-4 font-monospace"><?= htmlspecialchars($currentCode) ?></p>
                        <p>
                            <strong>Created:</strong> <?= htmlspecialchars($currentCreated) ?>
                            <br><strong>By:</strong> <?= htmlspecialchars($currentCreatedBy) ?>
                        </p>
                    <?php else : ?>
                        <p class="text-body-secondary">No code set.</p>
                    <?php endif; ?>

                    <p>This is a global code shared by all Open Access courses. Every URL provided
                        to partners has this code embedded. Partners distribute these links to their learners.</p>

                    <details class="mb-3">
                        <summary class="text-body-secondary">Example link</summary>
                        <code class="d-block mt-2 text-break"><?= htmlspecialchars($openAccessUrl) ?>/?course=example&amp;accesscode=<?= htmlspecialchars($currentCode ?? 'XXXXX') ?></code>
                    </details>

                    <div class="alert alert-danger-subtle border-danger-subtle">
                        <strong>Warning:</strong> Rotating the code immediately cuts off access to
                        <strong>all</strong> Open Access courses until partners receive the updated links.
                    </div>

                    <form method="post" onsubmit="return confirm('Are you sure? This will invalidate ALL existing Open Access links immediately.')">
                        <?= csrfField() ?>
                        <input type="hidden" name="action" value="rotate">
                        <button type="submit" class="btn btn-danger">
                            <i class="bi bi-arrow-repeat" aria-hidden="true"></i>
                            Invalidate and Generate New Code
                        </button>
                    </form>
                </div>
            </div>

            <?php if (!empty($history)) : ?>
            <div class="card mt-4">
                <div class="card-header">
                    <h2 class="h5 mb-0">Archived Codes</h2>
                </div>
                <ul class="list-group list-group-flush">
                    <?php foreach (array_reverse($history, true) as $i => $entry) : ?>
                        <li class="list-group-item d-flex justify-content-between align-items-start">
                            <div>
                                <span class="font-monospace fw-bold"><?= htmlspecialchars($entry['code']) ?></span>
                                <br>
                                <small class="text-body-secondary">
                                    <?= htmlspecialchars($entry['created'] ?? '') ?>
                                    &mdash; <?= htmlspecialchars($entry['createdby'] ?? '') ?>
                                </small>
                            </div>
                            <form method="post" class="ms-3"
                                  onsubmit="return confirm('Restore this code? The current code will be archived.')">
                                <?= csrfField() ?>
                                <input type="hidden" name="action" value="restore">
                                <input type="hidden" name="index" value="<?= $i ?>">
                                <button type="submit" class="btn btn-sm btn-outline-secondary">Restore</button>
                            </form>
                        </li>
                    <?php endforeach; ?>
                </ul>
            </div>
            <?php endif; ?>
        </div>

        <!-- Open Access Courses -->
        <div class="col-lg-6">
            <div class="card">
                <div class="card-header d-flex justify-content-between align-items-center">
                    <h2 class="h5 mb-0">Open Access Courses</h2>
                    <span class="badge text-bg-secondary"><?= count($courses) ?></span>
                </div>
                <?php if (empty($courses)) : ?>
                    <div class="card-body">
                        <p class="text-body-secondary mb-0">No courses have opted into Open Access.</p>
                    </div>
                <?php else : ?>
                    <ul class="list-group list-group-flush">
                        <?php foreach ($courses as $course) :
                            $slug = strtolower(str_replace(' ', '-', $course['CourseShort'] ?? ''));
                            $previewUrl = $openAccessUrl . '/?course=' . urlencode($slug) . '&accesscode=' . urlencode($currentCode ?? '');
                            ?>
                            <li class="list-group-item">
                                <div class="fw-bold"><?= htmlspecialchars($course['CourseName']) ?></div>
                                <div class="mt-1">
                                    <a href="<?= $base ?>/course.php?courseid=<?= urlencode($course['CourseID']) ?>">
                                        Course Page
                                    </a>
                                    <?php if ($currentCode && $slug) : ?>
                                        <span class="text-body-secondary mx-1">|</span>
                                        <a href="<?= htmlspecialchars($previewUrl) ?>" target="_blank" rel="noopener">
                                            Open Access Preview
                                            <i class="bi bi-box-arrow-up-right" aria-hidden="true"></i>
                                        </a>
                                    <?php endif; ?>
                                </div>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                <?php endif; ?>
            </div>

            <div class="card mt-4">
                <div class="card-header">
                    <h2 class="h5 mb-0">How It Works</h2>
                </div>
                <div class="card-body">
                    <ol class="mb-0">
                        <li>A course is opted into Open Access via its course record
                            (<code>OpenAccessOptin</code> field).</li>
                        <li>A link is generated with the global access code embedded as a
                            query parameter.</li>
                        <li>Partners distribute these links to their learners, who can view
                            course details and upcoming class schedules without IDIR authentication.</li>
                        <li>Rotating the code immediately invalidates all existing links.
                            New links must be shared with partners.</li>
                    </ol>
                </div>
            </div>
        </div>
    </div>
</div>

<?php include 'includes/footer.php'; ?>
